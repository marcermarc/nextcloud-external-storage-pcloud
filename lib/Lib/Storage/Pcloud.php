<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Lib\Storage;

use Icewind\Streams\IteratorDirectory;
use OC\Files\Storage\Common;
use OCA\ExternalStoragePcloud\Service\MountOptions;
use OCA\ExternalStoragePcloud\Service\PathResolver;
use OCA\ExternalStoragePcloud\Service\PcloudApi;
use OCA\ExternalStoragePcloud\Service\PcloudClient;
use OCP\Constants;
use OCP\Files\FileInfo;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\Http\Client\IClientService;
use OCP\Server;

/**
 * @psalm-api Storage callbacks invoked by Nextcloud.
 * @psalm-import-type Entry from PathResolver
 */
class Pcloud extends Common {
	private PcloudApi $api;
	private PathResolver $paths;
	protected string $storageId;
	private ?int $free = null;

	public function __construct(#[\SensitiveParameter] array $parameters, ?PcloudApi $api = null) {
		parent::__construct($parameters);
		$token = trim((string)($parameters['access_token'] ?? ''));
		if ($token === '' || strpbrk($token, "\r\n") !== false) {
			throw new \InvalidArgumentException('Missing required pCloud setting: access_token');
		}
		$root = MountOptions::root($parameters);
		$region = MountOptions::region($parameters);
		// Preserve existing manual mount IDs and their Nextcloud file caches.
		$this->storageId = 'pcloud::' . hash('sha256', $token) . '/' . $root;
		$this->api = $api ?? new PcloudApi(new PcloudClient(Server::get(IClientService::class)->newClient()), $region, $token);
		$this->paths = new PathResolver($this->api, $root);
	}

	public function getId(): string {
		return $this->storageId;
	}

	public function test(): bool {
		$this->invalidate();
		try {
			return $this->isReadable('');
		} catch (StorageNotAvailableException|NotPermittedException) {
			return false;
		}
	}

	private function invalidate(): void {
		$this->paths->clear();
		// Common::getLocalFile also caches temporary copies by path.
		$this->cachedFiles = [];
		$this->free = null;
	}

	private function permissions(array $item): int {
		$owner = !empty($item['ismine']);
		$permissions = 0;
		foreach ([
			'canread' => Constants::PERMISSION_READ,
			'canmodify' => Constants::PERMISSION_UPDATE,
			'candelete' => Constants::PERMISSION_DELETE,
			'cancreate' => Constants::PERMISSION_CREATE,
		] as $key => $flag) {
			if ($key === 'cancreate' && empty($item['isfolder'])) {
				continue;
			}
			if ((bool)($item[$key] ?? $owner)) {
				$permissions |= $flag;
			}
		}
		if ($owner && ($permissions & Constants::PERMISSION_READ)) {
			$permissions |= Constants::PERMISSION_SHARE;
		}
		return $permissions;
	}

	private function requirePermission(array $item, int $flag): void {
		if (($this->permissions($item) & $flag) !== $flag) {
			throw new NotPermittedException('pCloud operation is not permitted');
		}
	}

	public function getPermissions(string $path): int {
		$item = $this->paths->resolve($path)[1];
		return $item === null ? 0 : $this->permissions($item);
	}

	public function isReadable(string $path): bool { return (bool)($this->getPermissions($path) & Constants::PERMISSION_READ); }
	public function isUpdatable(string $path): bool { return (bool)($this->getPermissions($path) & Constants::PERMISSION_UPDATE); }
	public function isCreatable(string $path): bool { return (bool)($this->getPermissions($path) & Constants::PERMISSION_CREATE); }
	public function isDeletable(string $path): bool { return (bool)($this->getPermissions($path) & Constants::PERMISSION_DELETE); }
	public function isSharable(string $path): bool { return (bool)($this->getPermissions($path) & Constants::PERMISSION_SHARE); }

	public function file_exists(string $path): bool {
		return $this->paths->resolve($path)[1] !== null;
	}

	public function filetype(string $path): string|false {
		$item = $this->paths->resolve($path)[1];
		return $item === null ? false : (!empty($item['isfolder']) ? 'dir' : 'file');
	}

	/** @return array{etag:string,...}|false */
	public function stat(string $path): array|false {
		$item = $this->paths->resolve($path)[1];
		if ($item === null) {
			return false;
		}
		$isDir = !empty($item['isfolder']);
		$modified = $item['modified'] ?? null;
		$mtime = is_numeric($modified) ? (int)$modified : strtotime((string)$modified);
		if ($mtime === false) {
			throw new StorageNotAvailableException('Invalid pCloud modification time');
		}
		$id = self::entryId($item, $isDir);
		return [
			'fileid' => $id,
			'permissions' => $this->permissions($item),
			'path' => trim($path, '/'),
			'size' => (int)($item['size'] ?? 0),
			'mtime' => $mtime,
			'mimetype' => $isDir ? FileInfo::MIMETYPE_FOLDER : ($item['contenttype'] ?? 'application/octet-stream'),
			'etag' => (string)($item['hash'] ?? "$id-$mtime"),
			'storage_mtime' => $mtime,
		];
	}

	public function getETag(string $path): string|false {
		return $this->stat($path)['etag'] ?? false;
	}

	private static function entryId(array $item, bool $folder): int {
		$id = $item[$folder ? 'folderid' : 'fileid'] ?? null;
		if (!is_int($id)) {
			throw new StorageNotAvailableException('Missing pCloud entry ID');
		}
		return $id;
	}

	/** @return resource|false */
	public function opendir(string $path) {
		$item = $this->paths->resolve($path)[1];
		if (empty($item['isfolder'])) {
			return false;
		}
		$this->requirePermission($item, Constants::PERMISSION_READ);
		return IteratorDirectory::wrap(array_column($this->paths->listing(self::entryId($item, true))['contents'], 'name'));
	}

	/** @param array<string,int|string> $params */
	private function mutate(string $method, array $params): array {
		try {
			return $this->api->call($method, $params);
		} finally {
			$this->invalidate();
		}
	}

	public function mkdir(string $path): bool {
		[$parent, $item] = $this->paths->resolve($path);
		if ($parent === null || $item !== null) {
			return false;
		}
		$this->requirePermission($this->paths->listing($parent), Constants::PERMISSION_CREATE);
		$result = $this->mutate('createfolder', ['folderid' => $parent, 'name' => basename($path)]);
		return isset($result['metadata']['folderid']);
	}

	private function deleteEntry(string $path, bool $folder, bool $recursive = false): bool {
		[$parent, $item] = $this->paths->resolve($path);
		if ($parent === null || $item === null || !empty($item['isfolder']) !== $folder) {
			return false;
		}
		$this->requirePermission($item, Constants::PERMISSION_DELETE);
		$key = $folder ? 'folderid' : 'fileid';
		$method = $folder ? 'deletefolder' : 'deletefile';
		$result = $this->mutate($method . ($recursive ? 'recursive' : ''), [$key => self::entryId($item, $folder)]);
		return ($result['metadata']['isdeleted'] ?? ($recursive && ($result['result'] ?? null) === 0)) === true;
	}

	public function unlink(string $path): bool { return $this->deleteEntry($path, false); }
	public function rmdir(string $path): bool { return $this->deleteEntry($path, true); }
	public function rmdirRecursive(string $path): bool { return $this->deleteEntry($path, true, true); }

	public function rename(string $source, string $target): bool {
		[$from, $item] = $this->paths->resolve($source);
		[$to, $existing] = $this->paths->resolve($target);
		if ($from === null || $to === null || $item === null) {
			return false;
		}
		if (trim($source, '/') === trim($target, '/')) {
			return true;
		}
		$folder = !empty($item['isfolder']);
		if (($existing !== null && ($folder || !empty($existing['isfolder'])))
			|| ($folder && str_starts_with(trim($target, '/'), trim($source, '/') . '/'))) {
			return false;
		}
		$this->requirePermission($item, Constants::PERMISSION_UPDATE);
		if ($from !== $to) {
			$this->requirePermission($item, Constants::PERMISSION_DELETE);
		}
		if ($existing !== null) {
			$this->requirePermission($existing, Constants::PERMISSION_UPDATE);
		} else {
			$this->requirePermission($this->paths->listing($to), Constants::PERMISSION_CREATE);
		}
		$key = $folder ? 'folderid' : 'fileid';
		$result = $this->mutate($folder ? 'renamefolder' : 'renamefile', [
			$key => self::entryId($item, $folder), 'tofolderid' => $to, 'toname' => basename($target),
		]);
		return isset($result['metadata'][$key]);
	}

	/** @return array{int, Entry|null}|null */
	private function writeTarget(string $path, bool $exclusive = false): ?array {
		if (str_contains(basename($path), '"')) {
			// A quoted filename cannot safely be used as a multipart filename.
			return null;
		}
		[$parent, $item] = $this->paths->resolve($path);
		if ($parent === null || !empty($item['isfolder']) || ($exclusive && $item !== null)) {
			return null;
		}
		if ($item === null) {
			$this->requirePermission($this->paths->listing($parent), Constants::PERMISSION_CREATE);
		} else {
			$this->requirePermission($item, Constants::PERMISSION_UPDATE);
		}
		return [$parent, $item];
	}

	private function stage(): string {
		$file = tempnam(sys_get_temp_dir(), 'pcloud-');
		if ($file === false) {
			throw new StorageNotAvailableException('Cannot allocate pCloud staging file');
		}
		return $file;
	}

	private function commit(string $file, int $size, int $parent, string $path): void {
		try {
			clearstatcache(true, $file);
			if (filesize($file) !== $size) {
				throw new StorageNotAvailableException('Incomplete pCloud staging file');
			}
			$this->api->upload($file, $parent, basename($path), $size);
		} finally {
			$this->invalidate();
		}
	}

	/** @return resource|false */
	public function fopen(string $path, string $mode) {
		if (!preg_match('/^([rwaxc])b?$/D', $mode, $matches)) {
			return false;
		}
		$mode = $matches[1];
		$commit = null;
		if ($mode === 'r') {
			$item = $this->paths->resolve($path)[1];
			if ($item === null || !empty($item['isfolder'])) {
				return false;
			}
		} else {
			$target = $this->writeTarget($path, $mode === 'x');
			if ($target === null) {
				return false;
			}
			[$parent, $item] = $target;
			$commit = function (string $file, int $size) use ($parent, $path): void {
				$this->commit($file, $size, $parent, $path);
			};
		}
		$temp = $this->stage();
		try {
			if ($item !== null && in_array($mode, ['r', 'a', 'c'], true)) {
				$this->requirePermission($item, Constants::PERMISSION_READ);
				$this->api->download($item, $temp);
			}
			return PcloudStream::open($temp, $mode === 'x' ? 'wb' : $mode . 'b', $commit);
		} catch (\Throwable $e) {
			unlink($temp);
			throw $e;
		}
	}

	/** @param resource $stream */
	public function writeStream(string $path, $stream, ?int $size = null): int {
		$file = null;
		try {
			$target = $this->writeTarget($path);
			if ($target === null) {
				throw new NotPermittedException('Invalid pCloud upload destination');
			}
			$file = $this->stage();
			$output = fopen($file, 'wb');
			if ($output === false) {
				throw new StorageNotAvailableException('Cannot open pCloud staging file');
			}
			try {
				$count = stream_copy_to_stream($stream, $output);
				if ($count === false || !feof($stream) || ($size !== null && $size >= 0 && $count !== $size)
					|| !fflush($output)) {
					throw new StorageNotAvailableException('Incomplete pCloud input stream');
				}
			} finally {
				$closed = fclose($output);
			}
			if (!$closed) {
				throw new StorageNotAvailableException('Incomplete pCloud input stream');
			}
			$this->commit($file, $count, $target[0], $path);
			return $count;
		} finally {
			if ($file !== null) {
				unlink($file);
			}
			fclose($stream);
		}
	}

	#[\Override]
	public function copy(string $source, string $target): bool {
		if ($this->is_dir($source)) {
			return parent::copy($source, $target);
		}
		$size = $this->filesize($source);
		if ($size === false || $this->writeTarget($target) === null) {
			return false;
		}
		$input = $this->fopen($source, 'rb');
		return $input !== false && $this->writeStream($target, $input, (int)$size) === $size;
	}

	public function file_put_contents(string $path, mixed $data): int|float|false {
		if (is_resource($data)) {
			return $this->writeStream($path, $data);
		}
		$target = $this->writeTarget($path);
		if ($target === null) {
			return false;
		}
		$bytes = is_array($data) ? implode('', array_map(static fn (mixed $chunk): string => (string)$chunk, $data)) : (string)$data;
		$file = $this->stage();
		try {
			$size = file_put_contents($file, $bytes);
			if ($size === false || $size !== strlen($bytes)) {
				throw new StorageNotAvailableException('Incomplete pCloud staging file');
			}
			$this->commit($file, $size, $target[0], $path);
			return $size;
		} finally {
			unlink($file);
		}
	}

	#[\Override]
	public function touch(string $path, ?int $mtime = null): bool {
		return false;
	}

	#[\Override]
	public function free_space(string $path): int|float|false {
		if ($this->free === null) {
			$info = $this->api->call('userinfo');
			if (!isset($info['quota'], $info['usedquota'])) {
				return FileInfo::SPACE_UNKNOWN;
			}
			$this->free = max(0, (int)$info['quota'] - (int)$info['usedquota']);
		}
		return $this->free;
	}
}
