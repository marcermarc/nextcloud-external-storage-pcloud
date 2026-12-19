<?php

declare(strict_types=1);

namespace Unit\Storage;

use OCA\ExternalStoragePcloud\Lib\Storage\Pcloud;
use OCA\ExternalStoragePcloud\Service\PcloudApi;
use OCA\ExternalStoragePcloud\Service\PcloudClient;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PcloudTest extends TestCase {
	private array $calls = [];
	private array $uploads = [];
	private array $responses = [];
	private Pcloud $storage;
	private string $download = 'abc';

	protected function setUp(): void {
		$http = $this->createStub(IClient::class);
		$http->method('post')->willReturnCallback(function ($url, $options) {
			self::assertSame('Bearer demo', $options['headers']['Authorization']);
			self::assertStringStartsWith('https://eapi.pcloud.com/', $url);
			$method = basename($url);
			$this->calls[] = [$method, $options['body'] ?? []];
			if ($method === 'uploadfile') {
				$parts = $options['multipart'];
				$part = array_pop($parts);
				self::assertSame('1', array_column($parts, 'contents', 'name')['nopartial']);
				$this->uploads[] = stream_get_contents($part['contents']);
			} else {
				self::assertSame('timestamp', $options['body']['timeformat']);
			}
			$result = array_shift($this->responses);
			self::assertNotNull($result, 'Unexpected API call to ' . $method);
			if ($result instanceof \Exception) {
				throw $result;
			}
			$response = $this->createStub(IResponse::class);
			$response->method('getStatusCode')->willReturn(200);
			$response->method('getBody')->willReturn(json_encode($result + ['result' => 0]));
			return $response;
		});
		$http->method('get')->willReturnCallback(function ($url, $options) {
			self::assertSame('https://cdn.example/test', $url);
			self::assertArrayNotHasKey('Authorization', $options['headers']);
			file_put_contents($options['sink'], $this->download);
			$response = $this->createStub(IResponse::class);
			$response->method('getStatusCode')->willReturn(200);
			return $response;
		});
		$api = new PcloudApi(new PcloudClient($http), 2, 'demo');
		$this->storage = new Pcloud(['access_token' => 'demo', 'locationid' => 2], $api);
	}

	private function file(array $extra = []): array {
		return $extra + ['name' => 'abc', 'size' => 3, 'fileid' => 7, 'parentfolderid' => 0,
			'isfolder' => false, 'ismine' => true, 'modified' => 'Wed, 02 Oct 2013 13:11:53 +0000'];
	}

	private function folder(int $id = 0, array $children = []): array {
		return ['metadata' => ['folderid' => $id, 'name' => 'dir', 'modified' => 100,
			'isfolder' => true, 'ismine' => true, 'contents' => $children]];
	}

	public static function invalidOptions(): array {
		return [[[]], [['access_token' => 'a', 'locationid' => '2x']], [['access_token' => 'a', 'root' => '-1']],
			[['access_token' => 'a', 'root' => 'abc']], [['access_token' => 'a', 'root' => '999999999999999999999']]];
	}

	#[DataProvider('invalidOptions')]
	public function testInvalidMount(array $options): void {
		$this->expectException(\InvalidArgumentException::class);
		new Pcloud($options);
	}

	public function testConnectionAlwaysChecksRoot(): void {
		$this->responses = [$this->folder(), ['result' => 2000], ['result' => 2005], new \RuntimeException()];
		self::assertTrue($this->storage->test());
		self::assertSame(100, $this->storage->filemtime('.'));
		self::assertFalse($this->storage->test());
		self::assertFalse($this->storage->test());
		self::assertFalse($this->storage->test());
	}

	public function testMissingVersusOffline(): void {
		$this->responses = [$this->folder(), new \RuntimeException(), new \RuntimeException()];
		self::assertFalse($this->storage->file_exists('missing'));
		self::assertFalse($this->storage->test());
		$this->expectException(StorageNotAvailableException::class);
		$this->storage->file_exists('abc');
	}

	public function testInvalidListingIsNotCached(): void {
		$this->responses = [
			['metadata' => 'unexpected'],
			$this->folder(0, [$this->file(['name' => []])]),
			$this->folder(0, [$this->file(['size' => -1])]),
			$this->folder(0, [$this->file()]),
		];
		for ($i = 0; $i < 3; $i++) {
			try {
				$this->storage->file_exists('abc');
				self::fail('Malformed listing was accepted');
			} catch (StorageNotAvailableException) {
				self::assertCount($i + 1, $this->calls);
			}
		}
		self::assertTrue($this->storage->file_exists('abc'));
	}

	public function testIncompleteDownloadLink(): void {
		$this->responses = [$this->folder(0, [$this->file()]), ['hosts' => [], 'path' => '/test']];
		$this->expectException(StorageNotAvailableException::class);
		$this->storage->fopen('abc', 'rb');
	}

	public function testCachedDirectoryAndTimestamp(): void {
		$this->responses = [
			$this->folder(0, [$this->folder(1)['metadata']]),
			$this->folder(1, [$this->folder(2)['metadata']]),
			$this->folder(2, [$this->file()]),
		];
		$path = 'dir/dir/abc';
		self::assertTrue($this->storage->file_exists($path));
		self::assertSame(1380719513, $this->storage->stat($path)['mtime']);
		self::assertTrue($this->storage->isUpdatable($path));
		$dir = $this->storage->opendir('dir/dir');
		self::assertSame('abc', readdir($dir));
		closedir($dir);
		self::assertCount(3, $this->calls);
	}

	public function testReadOnlyFile(): void {
		$this->responses = [$this->folder(0, [$this->file(['ismine' => false, 'canread' => true])])];
		self::assertTrue($this->storage->isReadable('abc'));
		self::assertFalse($this->storage->isUpdatable('abc'));
		self::assertFalse($this->storage->isDeletable('abc'));
		$this->expectException(NotPermittedException::class);
		$this->storage->fopen('abc', 'w');
	}

	public function testFileMoveAndInvalidation(): void {
		$this->responses = [$this->folder(0, [$this->file(), $this->folder(1)['metadata']]), $this->folder(1),
			['metadata' => $this->file()], $this->folder()];
		self::assertTrue($this->storage->rename('abc', 'dir/new'));
		self::assertSame(['renamefile', ['fileid' => 7, 'tofolderid' => 1, 'toname' => 'new', 'timeformat' => 'timestamp']], $this->calls[2]);
		self::assertFalse($this->storage->file_exists('abc'));
	}

	public function testFolderMove(): void {
		$dest = $this->folder(2)['metadata'];
		$dest['name'] = 'dest';
		$this->responses = [$this->folder(0, [$this->folder(1)['metadata'], $dest]), $this->folder(2), $this->folder(1)];
		self::assertTrue($this->storage->rename('dir', 'dest/new'));
		self::assertSame('renamefolder', $this->calls[2][0]);
		self::assertSame(2, $this->calls[2][1]['tofolderid']);
	}

	public function testNegativeDeleteAndQuota(): void {
		$this->responses = [$this->folder(0, [$this->file()]), ['metadata' => ['isdeleted' => false]], ['quota' => 1000, 'usedquota' => 350]];
		self::assertFalse($this->storage->unlink('abc'));
		self::assertSame(650, $this->storage->free_space(''));
		self::assertSame(650, $this->storage->free_space(''));
	}

	public function testIncompleteInputDoesNotUpload(): void {
		$this->responses = [$this->folder()];
		$input = fopen('data://text/plain,abc', 'rb');
		try {
			$this->storage->writeStream('abc', $input, 4);
			self::fail('Short input accepted');
		} catch (StorageNotAvailableException) {
			self::assertFalse(is_resource($input));
			self::assertSame([], $this->uploads);
		}
	}

	public function testClosePropagatesUploadFailure(): void {
		$this->responses = [$this->folder(), ['result' => 5001]];
		$stream = $this->storage->fopen('abc', 'wb');
		fwrite($stream, 'abc');
		$this->expectException(StorageNotAvailableException::class);
		fclose($stream);
	}

	public function testUploadSizeMismatch(): void {
		$this->responses = [$this->folder(), ['metadata' => [$this->file(['size' => 1])]]];
		$this->expectException(StorageNotAvailableException::class);
		$this->storage->file_put_contents('abc', 'abc');
	}

	public function testSuccessfulStreamWrite(): void {
		$this->responses = [$this->folder(), ['metadata' => [$this->file()]]];
		$input = fopen('data://text/plain,abc', 'rb');
		self::assertSame(3, $this->storage->writeStream('abc', $input, 3));
		self::assertFalse(is_resource($input));
		self::assertSame(['abc'], $this->uploads);
	}

	public function testReadAndCopy(): void {
		$this->responses = [$this->folder(0, [$this->file()]), ['hosts' => ['cdn.example'], 'path' => '/test'],
			['metadata' => [$this->file(['name' => 'new'])]]];
		self::assertTrue($this->storage->copy('abc', 'new'));
		self::assertSame(['abc'], $this->uploads);
	}

	public function testOverwriteInvalidatesLocalCopy(): void {
		$folder = $this->folder(0, [$this->file()]);
		$link = ['hosts' => ['cdn.example'], 'path' => '/test'];
		$this->responses = [$folder, $link, ['metadata' => [$this->file()]], $folder, $link];
		self::assertSame('abc', file_get_contents($this->storage->getLocalFile('abc')));
		self::assertSame(3, $this->storage->file_put_contents('abc', 'xyz'));
		$this->download = 'xyz';
		self::assertSame('xyz', file_get_contents($this->storage->getLocalFile('abc')));
	}

	public function testExclusiveCreateRejectsExistingFile(): void {
		$this->responses = [$this->folder(0, [$this->file()])];
		self::assertFalse($this->storage->fopen('abc', 'xb'));
	}

	public function testOverwriteByRenameUsesOneOperation(): void {
		$this->responses = [$this->folder(0, [$this->file(), $this->file(['name' => 'part', 'fileid' => 8])]),
			['metadata' => $this->file()]];
		self::assertTrue($this->storage->rename('part', 'abc'));
		self::assertSame(['listfolder', 'renamefile'], array_column($this->calls, 0));
	}

	public function testQuotaExceededIsNotAnOutage(): void {
		$this->responses = [$this->folder(), ['result' => 2008]];
		$this->expectException(\OCP\Files\NotEnoughSpaceException::class);
		$this->storage->file_put_contents('abc', 'abc');
	}

	public function testShortDownloadDoesNotUpload(): void {
		$this->download = 'ab';
		$this->responses = [$this->folder(0, [$this->file()]), ['hosts' => ['cdn.example'], 'path' => '/test']];
		$this->expectException(StorageNotAvailableException::class);
		$this->storage->fopen('abc', 'a');
	}

	public static function modes(): array {
		return [['c', 'Xbc'], ['ab', 'abcX']];
	}

	#[DataProvider('modes')]
	public function testWriteModes(string $mode, string $expected): void {
		$this->responses = [$this->folder(0, [$this->file()]), ['hosts' => ['cdn.example'], 'path' => '/test'],
			['metadata' => [$this->file(['size' => strlen($expected)])]]];
		$stream = $this->storage->fopen('abc', $mode);
		if ($mode === 'ab') {
			fseek($stream, 0);
		}
		fwrite($stream, 'X');
		fclose($stream);
		self::assertSame([$expected], $this->uploads);
	}
}
