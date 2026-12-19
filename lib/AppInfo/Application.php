<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\AppInfo;

use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCA\ExternalStoragePcloud\Listener\LoadAdditionalBackendsListener;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

final class Application extends App implements IBootstrap {
	public const string APP_ID = 'externalstoragepcloud';

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(
			'OCA\\Files_External::loadAdditionalBackends',
			LoadAdditionalBackendsListener::class,
		);
		// Admin settings section (lib/Settings/Admin.php) is discovered automatically by Nextcloud.
	}

	#[\Override]
	public function boot(IBootContext $context): void {
		// Backend registration is deferred to files_external's backend-load event.
	}
}
