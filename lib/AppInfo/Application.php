<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\AppInfo;

use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCA\ExternalStoragePcloud\Listener\LoadAdditionalBackendsListener;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

class Application extends App implements IBootstrap {
	public const APP_ID = 'externalstoragepcloud';

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct() {
		parent::__construct(self::APP_ID);
		// Load the bundled third-party libraries (pCloud SDK, see composer.json).
		if (is_file(__DIR__ . '/../../vendor/autoload.php')) {
			require_once __DIR__ . '/../../vendor/autoload.php';
		}
	}

	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(
			'OCA\\Files_External::loadAdditionalBackends',
			LoadAdditionalBackendsListener::class,
		);
		// Admin settings section (lib/Settings/Admin.php) is discovered automatically by Nextcloud.
	}

	public function boot(IBootContext $context): void {
		// Backend registration is deferred to files_external's backend-load event.
	}
}
