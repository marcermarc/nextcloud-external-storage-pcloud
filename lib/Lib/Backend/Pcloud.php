<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Lib\Backend;

use OCA\ExternalStoragePcloud\Lib\Storage\ConnectedStorage;
use OCA\ExternalStoragePcloud\Service\MountOptions;
use OCA\Files_External\Lib\Backend\Backend;
use OCA\Files_External\Lib\DefinitionParameter;
use OCA\Files_External\Lib\StorageConfig;
use OCA\Files_External\Service\BackendService;
use OCP\Files\StorageNotAvailableException;
use OCP\IL10N;
use OCP\IUser;

final class Pcloud extends Backend {
	public function __construct(IL10N $l, private ?string $account = null, string $label = '') {
		if ($account === null) {
			$this->setIdentifier('pcloud')
				->setStorageClass(\OCA\ExternalStoragePcloud\Lib\Storage\Pcloud::class)
				->setText($l->t('pCloud (manual token)'))
				->addParameters([
					(new DefinitionParameter('access_token', $l->t('pCloud access token')))->setType(DefinitionParameter::VALUE_PASSWORD),
					(new DefinitionParameter('locationid', $l->t('Region (1 = US, 2 = EU)')))->setFlag(DefinitionParameter::FLAG_OPTIONAL),
				]);
		} else {
			$this->setIdentifier('pcloud_' . $account)
				->setStorageClass(ConnectedStorage::class)
				->setText('pCloud · ' . $label)
				->setAllowedVisibility(BackendService::VISIBILITY_ADMIN);
		}
		$this->addParameter((new DefinitionParameter('root', $l->t('Folder ID (0 for account root)')))->setFlag(DefinitionParameter::FLAG_OPTIONAL));
	}

	#[\Override]
	public function validateStorage(StorageConfig $storage): bool {
		try {
			MountOptions::root($storage->getBackendOptions());
			MountOptions::region($storage->getBackendOptions());
		} catch (\InvalidArgumentException) {
			return false;
		}
		return parent::validateStorage($storage);
	}

	/** @psalm-api Called by files_external when creating a mount. */
	public function manipulateStorageConfig(StorageConfig &$storage, ?IUser $user = null): void {
		if ($this->account === null) {
			return;
		}
		// New system configurations have no type yet during the admin status check.
		if ($storage->getType() !== StorageConfig::MOUNT_TYPE_ADMIN && !($storage->getType() === null && $user === null)) {
			throw new StorageNotAvailableException('Connected pCloud accounts require a system mount');
		}
		$storage->setBackendOption('pcloud_account', $this->account);
	}
}
