<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Service;

use OCP\Files\StorageNotAvailableException;

final class PcloudApi {
	public function __construct(
		private PcloudClient $client,
		private int $region,
		#[\SensitiveParameter] private string $token,
	) {
	}

	/** @param array<string,int|string> $params */
	public function call(string $method, array $params = []): array {
		return $this->client->request($this->region, $this->token, $method, $params);
	}

	public function download(array $item, string $path): void {
		if (!isset($item['fileid'], $item['size']) || !is_int($item['fileid']) || !is_int($item['size'])) {
			throw new StorageNotAvailableException('Invalid download metadata');
		}
		$link = $this->call('getfilelink', ['fileid' => $item['fileid']]);
		$this->client->download($link, $path, $item['size']);
	}

	public function upload(string $path, int $parent, string $name, int $size): void {
		$input = fopen($path, 'rb');
		if (!$input) {
			throw new StorageNotAvailableException('Cannot open staged upload');
		}
		try {
			$result = $this->client->request($this->region, $this->token, 'uploadfile', [
				'folderid' => $parent, 'filename' => $name, 'nopartial' => 1,
			], $input);
			if (!isset($result['metadata']) || !is_array($result['metadata'])
				|| !isset($result['metadata'][0]) || !is_array($result['metadata'][0])) {
				throw new StorageNotAvailableException('Missing upload metadata');
			}
			$file = $result['metadata'][0];
			if (($file['size'] ?? null) !== $size || ($file['name'] ?? null) !== $name
				|| ($file['parentfolderid'] ?? null) !== $parent || !isset($file['fileid'])) {
				throw new StorageNotAvailableException('pCloud did not confirm the requested file and size');
			}
		} finally {
			/** @psalm-suppress RedundantCondition Guzzle may have closed the multipart stream. */
			if (is_resource($input)) {
				fclose($input);
			}
		}
	}
}
