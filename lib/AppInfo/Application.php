<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\AppInfo;

use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCA\Files_External\Lib\Config\IBackendProvider;
use OCA\Files_External\Service\BackendService;
use OCA\ExternalStoragePcloud\Lib\Backend\Pcloud;

class Application extends App implements IBootstrap, IBackendProvider {
	public const APP_ID = 'externalstoragepcloud';

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void {
	}

	public function boot(IBootContext $context): void {
		if (!$context->getServerContainer()->getAppManager()->isEnabledForUser('files_external')) {
			return;
		}
		$context->injectFn(function (BackendService $backendService): void {
			$backendService->registerBackendProvider($this);
		});
	}

	public function getBackends(): array {
		return [$this->getContainer()->get(Pcloud::class)];
	}
}
