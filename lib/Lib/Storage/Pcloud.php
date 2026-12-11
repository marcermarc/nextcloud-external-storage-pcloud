<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Lib\Storage;

use OC\Files\Storage\Common;
use OCP\Constants;
use OCP\Files\FileInfo;
use OCP\Files\StorageNotAvailableException;
use pCloud\Sdk\App;
use pCloud\Sdk\File;
use pCloud\Sdk\Folder;

class Pcloud extends Common {
	private App $app;
	private Folder $folders;
	private File $files;
	private int $rootId;
	private string $storageId;

	public function __construct(array $parameters) {
		parent::__construct($parameters);
		$token = trim((string)($parameters['access_token'] ?? ''));
		if ($token === '') {
			throw new \InvalidArgumentException('Missing required pCloud setting: access_token');
		}

		$this->rootId = max(0, (int)($parameters['root'] ?? 0));
		$this->storageId = (string)($parameters['client_id'] ?? hash('sha256', $token));
		$this->app = new App();
		$this->app->setAccessToken($token);
		$this->app->setLocationId((int)($parameters['locationid'] ?? 1));
		$this->folders = new Folder($this->app);
		$this->files = new File($this->app);
	}

	public function getId(): string {
		return 'pcloud::' . $this->storageId . '/' . $this->rootId;
	}

	/** @return array{0: int, 1: object|null} Parent folder id and item, if found. */
	private function resolve(string $path): array {
		$path = trim($path, '/');
		$folderId = $this->rootId;
		if ($path === '') {
			return [$folderId, null];
		}

		$parts = explode('/', $path);
		$name = array_pop($parts);
		foreach ($parts as $part) {
			$found = null;
			foreach ($this->folders->getContent($folderId) as $item) {
				if (!empty($item->isfolder) && $item->name === $part) {
					$found = (int)$item->folderid;
					break;
				}
			}
			if ($found === null) {
				return [-1, null];
			}
			$folderId = $found;
		}

		foreach ($this->folders->getContent($folderId) as $item) {
			if ($item->name === $name) {
				return [$folderId, $item];
			}
		}
		return [$folderId, null];
	}

	private function entries(string $path): array|false {
		if (trim($path, '/') === '') {
			return $this->folders->getContent($this->rootId);
		}
		[$parentId, $item] = $this->resolve($path);
		if ($parentId < 0 || $item === null || empty($item->isfolder)) {
			return false;
		}
		return $this->folders->getContent((int)$item->folderid);
	}

	private function metadata(object $item): array {
		$isDir = !empty($item->isfolder);
		$mtime = (int)($item->modified ?? 0);
		return [
			'fileid' => $isDir ? (int)$item->folderid : (int)$item->fileid,
			'permissions' => Constants::PERMISSION_ALL,
			'path' => (string)$item->name,
			'size' => (int)($item->size ?? 0),
			'mtime' => $mtime,
			'mimetype' => $isDir ? FileInfo::MIMETYPE_FOLDER : (string)($item->contenttype ?? 'application/octet-stream'),
			'etag' => (string)($item->hash ?? ''),
			'storage_mtime' => $mtime,
		];
	}

	public function file_exists(string $path): bool {
		if (trim($path, '/') === '') {
			return true;
		}
		try {
			return $this->resolve($path)[1] !== null;
		} catch (\Throwable) {
			return false;
		}
	}

	public function is_dir(string $path): bool {
		if (trim($path, '/') === '') {
			return $this->file_exists($path);
		}
		try {
			$item = $this->resolve($path)[1];
			return $item !== null && !empty($item->isfolder);
		} catch (\Throwable) {
			return false;
		}
	}

	public function is_file(string $path): bool {
		if (trim($path, '/') === '') {
			return false;
		}
		try {
			$item = $this->resolve($path)[1];
			return $item !== null && empty($item->isfolder);
		} catch (\Throwable) {
			return false;
		}
	}

	public function stat(string $path): array|false {
		if (trim($path, '/') === '') {
			return [
				'fileid' => $this->rootId,
				'permissions' => Constants::PERMISSION_ALL,
				'path' => '',
				'size' => 0,
				'mtime' => 0,
				'mimetype' => FileInfo::MIMETYPE_FOLDER,
				'etag' => (string)$this->rootId,
				'storage_mtime' => 0,
			];
		}
		try {
			$item = $this->resolve($path)[1];
			return $item === null ? false : $this->metadata($item);
		} catch (\Throwable) {
			return false;
		}
	}

	public function getPermissions(string $path): int {
		return $this->file_exists($path) ? Constants::PERMISSION_ALL : 0;
	}

	public function mkdir(string $path): bool {
		[$parentId, $item] = $this->resolve($path);
		if ($parentId < 0 || $item !== null || trim($path, '/') === '') {
			return false;
		}
		try {
			$this->folders->create(basename($path), $parentId);
			return true;
		} catch (\Throwable $e) {
			throw new StorageNotAvailableException('pCloud folder creation failed', 0, $e);
		}
	}

	public function rmdir(string $path): bool {
		[$parentId, $item] = $this->resolve($path);
		if ($parentId < 0 || $item === null || empty($item->isfolder)) {
			return false;
		}
		try {
			$result = $this->folders->delete((int)$item->folderid);
			return !is_object($result) || !property_exists($result, 'result') || (int)$result->result === 0;
		} catch (\Throwable $e) {
			throw new StorageNotAvailableException('pCloud folder deletion failed', 0, $e);
		}
	}

	public function opendir(string $path) {
		try {
			$entries = $this->entries($path);
			if ($entries === false) {
				return false;
			}
			return PcloudDirectory::open(array_map(static fn (object $item): string => (string)$item->name, $entries));
		} catch (\Throwable $e) {
			throw new StorageNotAvailableException('pCloud directory listing failed', 0, $e);
		}
	}

	public function fopen(string $path, string $mode) {
		[$parentId, $item] = $this->resolve($path);
		if (in_array($mode, ['r', 'rb'], true)) {
			if ($item === null || !empty($item->isfolder)) {
				return false;
			}
			$tempFile = tempnam(sys_get_temp_dir(), 'pcloud-');
			if ($tempFile === false) {
				throw new StorageNotAvailableException('Could not allocate local temporary file for pCloud download');
			}
			try {
				// The SDK's download() treats its destination as a directory, not a file.
				$source = fopen($this->files->getLink((int)$item->fileid), 'rb');
				$destination = fopen($tempFile, 'wb');
				if ($source === false || $destination === false) {
					throw new \RuntimeException('Unable to open temporary download streams');
				}
				try {
					if (stream_copy_to_stream($source, $destination) === false) {
						throw new \RuntimeException('Unable to download file contents from pCloud');
					}
				} finally {
					fclose($source);
					fclose($destination);
				}
				return PcloudStream::openRead($tempFile);
			} catch (\Throwable $e) {
				@unlink($tempFile);
				throw new StorageNotAvailableException('pCloud download failed', 0, $e);
			}
		}

		if (!in_array($mode, ['w', 'wb', 'a', 'ab', 'x', 'xb', 'c', 'cb'], true) || $parentId < 0) {
			return false;
		}
		if ($item !== null && !empty($item->isfolder)) {
			return false;
		}
		if (str_starts_with($mode, 'x') && $item !== null) {
			return false;
		}
		$stream = PcloudStream::openWrite();
		if ($stream === false) {
			return false;
		}
		if (str_starts_with($mode, 'a') || str_starts_with($mode, 'c')) {
			$contents = $this->readFileContents($item);
			if ($contents === false || fwrite($stream, $contents) !== strlen($contents)) {
				fclose($stream);
				return false;
			}
			if (str_starts_with($mode, 'a')) {
				fseek($stream, 0, SEEK_END);
			}
		}
		PcloudStream::setOnClose($stream, function (string $tempFile) use ($parentId, $path, $item): void {
			try {
				$this->uploadFile($tempFile, $parentId, $path, $item);
			} catch (\Throwable $e) {
				throw new StorageNotAvailableException('pCloud upload failed', 0, $e);
			}
		});
		return $stream;
	}

	private function readFileContents(?object $item): string|false {
		if ($item === null) {
			return '';
		}
		$tempFile = tempnam(sys_get_temp_dir(), 'pcloud-');
		if ($tempFile === false) {
			return false;
		}
		try {
			$source = fopen($this->files->getLink((int)$item->fileid), 'rb');
			$destination = fopen($tempFile, 'wb');
			if ($source === false || $destination === false) {
				return false;
			}
			try {
				if (stream_copy_to_stream($source, $destination) === false) {
					return false;
				}
			} finally {
				fclose($source);
				fclose($destination);
			}
			return file_get_contents($tempFile);
		} finally {
			@unlink($tempFile);
		}
	}

	public function touch(string $path, ?int $mtime = null): bool {
		return false;
	}

	public function file_put_contents(string $path, mixed $data): int|float|false {
		[$parentId, $item] = $this->resolve($path);
		if ($parentId < 0 || ($item !== null && !empty($item->isfolder))) {
			return false;
		}
		$tempFile = tempnam(sys_get_temp_dir(), 'pcloud-');
		if ($tempFile === false) {
			return false;
		}
		try {
			$written = file_put_contents($tempFile, $data);
			if ($written === false) {
				return false;
			}
			$this->uploadFile($tempFile, $parentId, $path, $item);
			return $written;
		} catch (\Throwable $e) {
			throw new StorageNotAvailableException('pCloud upload failed', 0, $e);
		} finally {
			@unlink($tempFile);
		}
	}

	private function uploadFile(string $tempFile, int $parentId, string $path, ?object $existingItem): void {
		$result = $this->files->upload($tempFile, $parentId, basename($path));
		if (property_exists($result, 'result') && (int)$result->result !== 0) {
			throw new \RuntimeException((string)($result->error ?? 'pCloud upload failed'));
		}
	}

	public function unlink(string $path): bool {
		[$parentId, $item] = $this->resolve($path);
		if ($parentId < 0 || $item === null || !empty($item->isfolder)) {
			return false;
		}
		try {
			$result = $this->files->delete((int)$item->fileid);
			return !is_object($result) || !property_exists($result, 'result') || (int)$result->result === 0;
		} catch (\Throwable $e) {
			throw new StorageNotAvailableException('pCloud file deletion failed', 0, $e);
		}
	}

	public function rename(string $source, string $target): bool {
		[$oldParentId, $item] = $this->resolve($source);
		[$newParentId, $targetItem] = $this->resolve($target);
		if ($oldParentId < 0 || $newParentId < 0 || $item === null || $targetItem !== null || $oldParentId !== $newParentId) {
			return false;
		}
		try {
			$result = !empty($item->isfolder)
				? $this->folders->rename((int)$item->folderid, basename($target))
				: $this->files->rename((int)$item->fileid, basename($target));
			if (is_object($result) && property_exists($result, 'result') && (int)$result->result !== 0) {
				return false;
			}
			return true;
		} catch (\Throwable $e) {
			throw new StorageNotAvailableException('pCloud rename failed', 0, $e);
		}
	}

	public function rmdirRecursive(string $path): bool {
		[$parentId, $item] = $this->resolve($path);
		if ($parentId < 0 || $item === null || empty($item->isfolder)) {
			return false;
		}
		try {
			$this->folders->deleteRecursive((int)$item->folderid);
			return true;
		} catch (\Throwable $e) {
			throw new StorageNotAvailableException('pCloud recursive folder deletion failed', 0, $e);
		}
	}

	public function free_space(string $path): int|float|false {
		return FileInfo::SPACE_UNKNOWN;
	}
}

/** Provides an actual PHP directory resource for Nextcloud's readdir-based storage API. */
class PcloudDirectory {
	private static bool $registered = false;
	private static int $nextId = 0;
	private static array $contents = [];
	public $context;
	private array $entries = [];
	private int $position = 0;
	private string $id = '';

	public static function open(array $entries) {
		if (!self::$registered) {
			if (!in_array('pclouddir', stream_get_wrappers(), true)) {
				stream_wrapper_register('pclouddir', self::class);
			}
			self::$registered = true;
		}
		$id = (string)++self::$nextId;
		self::$contents[$id] = array_merge(['.', '..'], $entries);
		return opendir('pclouddir://' . $id);
	}

	public function dir_opendir(string $path, int $options): bool {
		$this->id = basename($path);
		$this->entries = self::$contents[$this->id] ?? [];
		return isset(self::$contents[$this->id]);
	}

	public function dir_readdir(): string|false {
		return $this->entries[$this->position++] ?? false;
	}

	public function dir_rewinddir(): bool {
		$this->position = 0;
		return true;
	}

	public function dir_closedir(): bool {
		unset(self::$contents[$this->id]);
		return true;
	}
}

/** Stream wrapper that keeps temporary content alive and uploads writable streams on close. */
class PcloudStream {
	private static bool $registered = false;
	private static int $nextId = 0;
	private static array $callbacks = [];
	public $context;
	private mixed $handle = null;
	private string $id = '';
	private bool $removeOnClose = false;

	private static function register(): void {
		if (!self::$registered) {
			if (!in_array('pcloudstream', stream_get_wrappers(), true)) {
				stream_wrapper_register('pcloudstream', self::class);
			}
			self::$registered = true;
		}
	}

	public static function openRead(string $path) {
		self::register();
		$id = (string)++self::$nextId;
		self::$callbacks[$id] = ['path' => $path, 'write' => false, 'callback' => null];
		return fopen('pcloudstream://' . $id, 'rb');
	}

	public static function openWrite() {
		self::register();
		$id = (string)++self::$nextId;
		$path = tempnam(sys_get_temp_dir(), 'pcloud-');
		if ($path === false) {
			return false;
		}
		self::$callbacks[$id] = ['path' => $path, 'write' => true, 'callback' => null];
		return fopen('pcloudstream://' . $id, 'w+b');
	}

	public static function setOnClose($stream, callable $callback): void {
		$meta = stream_get_meta_data($stream);
		$id = basename((string)($meta['uri'] ?? ''));
		if (isset(self::$callbacks[$id])) {
			self::$callbacks[$id]['callback'] = $callback;
		}
	}

	public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
		$this->id = basename($path);
		if (!isset(self::$callbacks[$this->id])) {
			return false;
		}
		$record = self::$callbacks[$this->id];
		$this->handle = fopen($record['path'], $mode);
		$this->removeOnClose = !$record['write'];
		return $this->handle !== false;
	}

	public function stream_read(int $count): string|false { return fread($this->handle, $count); }
	public function stream_write(string $data): int|false { return fwrite($this->handle, $data); }
	public function stream_tell(): int|false { return ftell($this->handle); }
	public function stream_eof(): bool { return feof($this->handle); }
	public function stream_seek(int $offset, int $whence = SEEK_SET): bool { return fseek($this->handle, $offset, $whence) === 0; }
	public function stream_flush(): bool { return fflush($this->handle); }
	public function stream_stat(): array|false { return fstat($this->handle); }
	public function stream_truncate(int $newSize): bool { return ftruncate($this->handle, $newSize); }
	public function stream_lock(int $operation): bool { return flock($this->handle, $operation); }
	public function stream_set_option(int $option, int $arg1, int $arg2): bool { return false; }

	public function stream_close(): void {
		if (is_resource($this->handle)) {
			fflush($this->handle);
			fclose($this->handle);
		}
		$record = self::$callbacks[$this->id] ?? null;
		unset(self::$callbacks[$this->id]);
		if ($record === null) {
			return;
		}
		if ($record['write']) {
			try {
				if (is_callable($record['callback'])) {
					($record['callback'])($record['path']);
				}
			} catch (\Throwable $e) {
				trigger_error('pCloud upload on stream close failed: ' . $e->getMessage(), E_USER_WARNING);
			} finally {
				@unlink($record['path']);
			}
		} elseif ($this->removeOnClose) {
			@unlink($record['path']);
		}
	}

	public function url_stat(string $path, int $flags): array|false {
		$id = basename($path);
		$record = self::$callbacks[$id] ?? null;
		return $record === null ? false : @stat($record['path']);
	}
}
