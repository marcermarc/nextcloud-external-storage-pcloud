<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Listener;

use OCA\ExternalStoragePcloud\Lib\Backend\Pcloud;
use OCA\ExternalStoragePcloud\Service\Connections;
use OCA\Files_External\Service\BackendService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IL10N;

/**
 * @implements IEventListener<Event>
 * @psalm-api Registered by Application
 */
final class LoadAdditionalBackendsListener implements IEventListener {
	public function __construct(
		private BackendService $backends,
		private Connections $connections,
		private IL10N $l,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		$this->backends->registerBackend(new Pcloud($this->l));
		foreach ($this->connections->all() as $id => $account) {
			$region = $account['region'] === 2 ? 'EU' : 'US';
			$this->backends->registerBackend(new Pcloud($this->l, $id, $account['label'] . ' (' . $region . ')'));
		}
	}
}
