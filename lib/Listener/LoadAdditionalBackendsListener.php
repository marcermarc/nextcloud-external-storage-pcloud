<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Listener;

use OCA\Files_External\Service\BackendService;
use OCA\ExternalStoragePcloud\Lib\Backend\Pcloud;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Registers pCloud when files_external asks filesystem apps for backends.
 * This is deferred until files_external has loaded, so its internal API is not
 * resolved while filesystem apps are bootstrapped.
 */
class LoadAdditionalBackendsListener implements IEventListener {
	public function __construct(
		private BackendService $backendService,
		private Pcloud $backend,
	) {
	}

	public function handle(Event $event): void {
		$this->backendService->registerBackend($this->backend);
	}
}
