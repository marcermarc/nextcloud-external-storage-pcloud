<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Service;

use OCP\Files\NotEnoughSpaceException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\Http\Client\IClient;

final class PcloudClient {
	public function __construct(private IClient $http) {
	}

	/**
	 * @param array<string,int|string> $params
	 * @param resource|null $upload
	 */
	public function request(int $region, #[\SensitiveParameter] string $token, string $method, #[\SensitiveParameter] array $params = [], $upload = null): array {
		$base = match ($region) {
			1 => 'https://api.pcloud.com/',
			2 => 'https://eapi.pcloud.com/',
			default => throw new \InvalidArgumentException('Invalid pCloud region'),
		};
		$options = [
			'allow_redirects' => false,
			'connect_timeout' => 10,
			'timeout' => $upload === null ? 30 : 3600,
			'headers' => $token === '' ? [] : ['Authorization' => 'Bearer ' . $token],
		];
		$params['timeformat'] = 'timestamp';
		if ($upload === null) {
			$options['body'] = $params;
		} else {
			// pCloud requires the form fields to precede the file.
			$name = $params['filename'];
			unset($params['filename']);
			foreach ($params as $key => $value) {
				$options['multipart'][] = ['name' => $key, 'contents' => (string)$value];
			}
			$options['multipart'][] = ['name' => 'file', 'filename' => $name, 'contents' => $upload];
		}
		try {
			$response = $this->http->post($base . $method, $options);
			if ($response->getStatusCode() !== 200) {
				throw new \UnexpectedValueException();
			}
			$body = $response->getBody();
			if (!is_string($body)) {
				throw new \UnexpectedValueException();
			}
			/** @var mixed $data */
			$data = json_decode($body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
		} catch (\Exception) {
			// Transport exceptions may include signed URLs or request data.
			throw new StorageNotAvailableException("pCloud $method request failed");
		}
		if (!is_array($data) || !isset($data['result']) || !is_int($data['result'])) {
			throw new StorageNotAvailableException("Invalid pCloud $method response");
		}
		$code = $data['result'];
		return match ($code) {
			0 => $data,
			2003 => throw new NotPermittedException('pCloud access denied', $code),
			2008 => throw new NotEnoughSpaceException('pCloud quota exceeded', $code),
			1000, 2000, 2094 => throw new StorageNotAvailableException("pCloud authentication failed ($code)", StorageNotAvailableException::STATUS_UNAUTHORIZED),
			default => throw new StorageNotAvailableException("pCloud $method failed ($code)", StorageNotAvailableException::STATUS_ERROR, new \RuntimeException('pCloud API error', $code)),
		};
	}

	public function download(array $link, string $path, int $size): void {
		if (!isset($link['hosts'], $link['path']) || !is_array($link['hosts']) || !isset($link['hosts'][0])
			|| !is_string($link['hosts'][0]) || !is_string($link['path'])) {
			throw new StorageNotAvailableException('Incomplete pCloud download link');
		}
		$host = $link['hosts'][0];
		$suffix = $link['path'];
		if (!preg_match('/^[a-z0-9.-]+$/iD', $host) || !str_starts_with($suffix, '/')) {
			throw new StorageNotAvailableException('Invalid pCloud download link');
		}
		try {
			$response = $this->http->get('https://' . $host . $suffix, [
				'allow_redirects' => false, 'sink' => $path, 'connect_timeout' => 10,
				'timeout' => 3600, 'headers' => ['Accept-Encoding' => 'identity'],
			]);
			clearstatcache(true, $path);
			if ($response->getStatusCode() !== 200 || filesize($path) !== $size) {
				throw new \UnexpectedValueException();
			}
		} catch (\Exception) {
			throw new StorageNotAvailableException('Incomplete pCloud download');
		}
	}
}
