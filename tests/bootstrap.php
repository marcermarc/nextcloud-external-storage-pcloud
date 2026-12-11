<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

$nextcloudTestBootstrap = __DIR__ . '/../../../tests/bootstrap.php';
if (is_file($nextcloudTestBootstrap)) {
	require_once $nextcloudTestBootstrap;
	\OC_App::loadApp(OCA\ExternalStoragePcloud\AppInfo\Application::APP_ID);
	OC_Hook::clear();
}
