<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Lib\Storage;

use OCP\Files\StorageNotAvailableException;

/**
 * Stage direct fopen writes until the caller closes the stream.
 * @psalm-api PHP invokes the stream_* callbacks.
 */
final class PcloudStream {
	/** @var resource|null */
	public $context;
	/** @var array<string, array{path:string,commit:?\Closure}> */
	private static array $pending = [];
	/** @var resource|null */
	private $file = null;
	private bool $failed = false;
	private ?\Closure $commit = null;

	/** @return resource */
	private function handle() {
		if (!is_resource($this->file)) {
			throw new StorageNotAvailableException('Staging stream is closed');
		}
		return $this->file;
	}

	/** @return resource */
	public static function open(string $path, string $mode, ?\Closure $commit) {
		static $registered = false;
		if (!$registered) {
			if (!stream_wrapper_register('nc-pcloud', self::class)) {
				throw new StorageNotAvailableException('Could not register pCloud stream');
			}
			$registered = true;
		}
		$url = 'nc-pcloud://' . bin2hex(random_bytes(16));
		self::$pending[$url] = compact('path', 'commit');
		try {
			// Native append semantics keep writes at EOF even after a seek.
			$stream = fopen($url, $mode);
		} finally {
			unset(self::$pending[$url]);
		}
		if (!$stream) {
			throw new StorageNotAvailableException('Could not open pCloud staging file');
		}
		return $stream;
	}

	public function stream_open(string $url, string $mode, int $_options, ?string &$_openedPath): bool {
		$record = self::$pending[$url] ?? null;
		if ($record === null) {
			return false;
		}
		$file = fopen($record['path'], $mode);
		if ($file === false) {
			return false;
		}
		$this->file = $file;
		$this->commit = $record['commit'];
		return true;
	}

	public function stream_write(string $data): int|false {
		if ($this->failed) {
			return false;
		}
		$this->failed = true;
		$n = fwrite($this->handle(), $data);
		$this->failed = $n !== strlen($data);
		return $n;
	}

	public function stream_truncate(int $size): bool {
		if (!ftruncate($this->handle(), $size)) {
			$this->failed = true;
			return false;
		}
		return true;
	}

	public function stream_flush(): bool {
		if (!$this->failed && fflush($this->handle())) {
			return true;
		}
		$this->failed = true;
		return false;
	}

	public function stream_close(): void {
		if (!is_resource($this->file)) {
			return;
		}
		$file = $this->file;
		$path = stream_get_meta_data($file)['uri'];
		try {
			$ok = $this->stream_flush();
			$stat = fstat($file);
			if (!fclose($file) || !$ok || $stat === false) {
				throw new StorageNotAvailableException('Incomplete pCloud staging file');
			}
			if ($this->commit !== null) {
				($this->commit)($path, $stat['size']);
			}
		} finally {
			$this->file = null;
			if (is_resource($file)) {
				fclose($file);
			}
			unlink($path);
		}
	}

	public function stream_read(int $count): string|false { return fread($this->handle(), $count); }
	public function stream_tell(): int|false { return ftell($this->handle()); }
	public function stream_eof(): bool { return feof($this->handle()); }
	public function stream_seek(int $offset, int $whence = SEEK_SET): bool { return fseek($this->handle(), $offset, $whence) === 0; }
	public function stream_stat(): array|false { return fstat($this->handle()); }
	public function stream_lock(int $operation): bool { return flock($this->handle(), $operation); }
	public function stream_set_option(int $_option, int $_arg1, ?int $_arg2): bool { return false; }
}
