<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Service;

use OCA\ExternalStoragePcloud\AppInfo\Application;
use OCP\Files\StorageNotAvailableException;
use OCP\IAppConfig;

final class Connections {
	private const APP = Application::APP_ID;
	private const PREFIX = 'account_';

	/** @psalm-api */
	public function __construct(private IAppConfig $config) {
	}

	/** @return array<string,array{label:string,region:int}> */
	public function all(): array {
		$accounts = [];
		foreach ($this->config->searchKeys(self::APP, self::PREFIX, true) as $key) {
			$id = substr($key, strlen(self::PREFIX));
			$data = $this->get($id);
			$accounts[$id] = ['label' => $data['label'], 'region' => $data['region']];
		}
		return $accounts;
	}

	/** @return array{token:string,region:int,label:string} */
	public function get(string $id): array {
		$data = $this->config->getValueArray(self::APP, self::PREFIX . $id, [], true);
		if (!isset($data['token'], $data['label'], $data['region']) || !is_string($data['token']) || $data['token'] === '' || !is_string($data['label'])
			|| !in_array($data['region'], [1, 2], true)) {
			throw new StorageNotAvailableException('Reconnect this pCloud account');
		}
		return ['label' => $data['label'], 'token' => $data['token'], 'region' => $data['region']];
	}

	/** @psalm-api Returns the stable mount account ID. */
	public function save(#[\SensitiveParameter] string $token, int $region, array $info, string $expected = ''): string {
		if (empty($info['userid']) || (!is_int($info['userid']) && !is_string($info['userid'])) || $token === '' || !in_array($region, [1, 2], true)) {
			throw new \UnexpectedValueException('Invalid pCloud profile');
		}
		$id = substr(hash('sha256', $region . '/' . $info['userid']), 0, 24);
		if ($expected !== '' && $id !== $expected) {
			throw new \UnexpectedValueException('Different pCloud account');
		}
		$label = (string)($info['email'] ?? $info['userid']);
		$this->config->setValueArray(self::APP, self::PREFIX . $id, compact('token', 'region', 'label'), lazy: true, sensitive: true);
		return $id;
	}

	public function disconnect(string $id): void {
		$this->get($id);
		$this->config->deleteKey(self::APP, self::PREFIX . $id);
	}
}
