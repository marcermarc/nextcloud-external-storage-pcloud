<?php

declare(strict_types=1);

namespace Unit\Storage;

use OCA\ExternalStoragePcloud\Lib\Storage\Pcloud;
use OCP\Files\FileInfo;
use PHPUnit\Framework\TestCase;

final class PcloudTest extends TestCase {
	public function testRequiresAccessToken(): void {
		$this->expectException(\InvalidArgumentException::class);
		new Pcloud([]);
	}

	public function testRootMetadataDoesNotNeedNetworkAccess(): void {
		$storage = new Pcloud(['access_token' => 'test-token']);

		self::assertSame('pcloud::' . hash('sha256', 'test-token') . '/0', $storage->getId());
		self::assertTrue($storage->file_exists(''));
		self::assertTrue($storage->is_dir(''));
		self::assertFalse($storage->is_file(''));
		self::assertSame(FileInfo::MIMETYPE_FOLDER, $storage->stat('')['mimetype']);
	}

	public function testRootFolderCanBeConfigured(): void {
		$storage = new Pcloud(['access_token' => 'test-token', 'client_id' => 'client', 'root' => 123, 'locationid' => 2]);

		self::assertSame('pcloud::client/123', $storage->getId());
		self::assertSame(123, $storage->stat('')['fileid']);
	}
}
