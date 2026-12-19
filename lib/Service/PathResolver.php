<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Service;

use OCP\Files\StorageNotAvailableException;

/**
 * @psalm-type Entry = array{isfolder:bool, folderid?:int, fileid?:int, modified?:int|string, size?:int|string,
 *     name?:string, ismine?:bool, hash?:int|string, contenttype?:string, contents?:array}
 * @psalm-type Listing = array{isfolder:true, folderid:int, modified?:int|string, ismine?:bool, name?:string, contents:array<array-key,Entry>}
 */
final class PathResolver {
	/** @var array<int, Listing> Folder metadata and children indexed by exact name, local to this mount. */
	private array $folders = [];

	public function __construct(private PcloudApi $api, private int $root) {
	}

	public function clear(): void {
		$this->folders = [];
	}

	/** @return Listing */
	public function listing(int $id): array {
		if (!isset($this->folders[$id])) {
			$folder = $this->api->call('listfolder', ['folderid' => $id])['metadata'] ?? [];
			if (!is_array($folder) || !isset($folder['folderid'], $folder['isfolder'], $folder['contents'])
				|| $folder['folderid'] !== $id || !$folder['isfolder'] || !is_array($folder['contents'])) {
				throw new StorageNotAvailableException('Invalid pCloud folder listing');
			}
			$index = [];
			foreach ($folder['contents'] as $entry) {
				if (!is_array($entry) || !isset($entry['name']) || !is_string($entry['name']) || $entry['name'] === '') {
					throw new StorageNotAvailableException('Invalid pCloud entry name');
				}
				$entry['isfolder'] = !empty($entry['isfolder']);
				if ($entry['isfolder'] ? !is_int($entry['folderid'] ?? null)
					: (!is_int($entry['fileid'] ?? null) || !isset($entry['size']) || !is_int($entry['size']) || $entry['size'] < 0)) {
					throw new StorageNotAvailableException('Invalid pCloud entry');
				}
				$index[$entry['name']] = $entry;
			}
			$folder['isfolder'] = true;
			$folder['contents'] = $index;
			/** @var Listing $listing */
			$listing = $folder;
			$this->folders[$id] = $listing;
		}
		return $this->folders[$id];
	}

	/** @return array{?int, Entry|null} Parent ID and entry. Only confirmed missing paths resolve to null. */
	public function resolve(string $path): array {
		$path = trim($path, '/');
		// Nextcloud's cache updater uses dirname('file') for the mount root.
		if ($path === '' || $path === '.') {
			return [null, $this->listing($this->root)];
		}
		$parts = explode('/', $path);
		foreach ($parts as $part) {
			if ($part === '' || $part === '.' || $part === '..' || strpbrk($part, "\\\0\r\n") !== false) {
				throw new \InvalidArgumentException('Invalid pCloud path component');
			}
		}
		$name = array_pop($parts);
		$id = $this->root;
		foreach ($parts as $part) {
			$child = $this->listing($id)['contents'][$part] ?? null;
			if (empty($child['isfolder']) || !isset($child['folderid'])) {
				return [null, null];
			}
			$id = $child['folderid'];
		}
		return [$id, $this->listing($id)['contents'][$name] ?? null];
	}
}
