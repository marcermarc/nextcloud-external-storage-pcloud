<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Lib\Storage;

use OCA\ExternalStoragePcloud\Service\Connections;
use OCA\ExternalStoragePcloud\Service\MountOptions;
use OCP\Server;

/** @psalm-api Instantiated by files_external for system mounts. */
final class ConnectedStorage extends Pcloud {
	/** @psalm-suppress UnusedParam Psalm misses the mount options read below in this inherited constructor. */
	public function __construct(array $parameters) {
		$id = $parameters['pcloud_account'] ?? '';
		if (!is_string($id) || $id === '') {
			throw new \InvalidArgumentException('Missing pCloud account ID');
		}
		$data = Server::get(Connections::class)->get($id);
		$root = MountOptions::root($parameters);
		parent::__construct(['root' => $root, 'access_token' => $data['token'], 'locationid' => $data['region']]);
		$this->storageId = 'pcloud::oauth-' . $id . '/' . $root;
	}
}
