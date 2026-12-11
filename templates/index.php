<?php

declare(strict_types=1);

use OCP\Util;

Util::addScript(OCA\ExternalStoragePcloud\AppInfo\Application::APP_ID, OCA\ExternalStoragePcloud\AppInfo\Application::APP_ID . '-main');
Util::addStyle(OCA\ExternalStoragePcloud\AppInfo\Application::APP_ID, OCA\ExternalStoragePcloud\AppInfo\Application::APP_ID . '-main');

?>

<div id="externalstoragepcloud"></div>
