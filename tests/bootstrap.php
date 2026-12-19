<?php

declare(strict_types=1);

if (getenv('PCLOUD_DISPOSABLE_INSTANCE') !== '1') {
	throw new RuntimeException('Run only on a disposable test instance. The tests write temporary app settings.');
}
$base = dirname(__DIR__, 3) . '/lib/base.php';
if (!is_file($base)) {
	throw new RuntimeException('Run the tests in a disposable Nextcloud 35 installation with both apps enabled.');
}
require_once $base;
if (!class_exists(\OCA\ExternalStoragePcloud\AppInfo\Application::class)) {
	throw new RuntimeException('Enable externalstoragepcloud before running PHPUnit.');
}
