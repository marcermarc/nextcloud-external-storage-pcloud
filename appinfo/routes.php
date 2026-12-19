<?php

declare(strict_types=1);

return [
	'routes' => [
		['name' => 'oauth#start', 'url' => '/oauth/start', 'verb' => 'POST'],
		['name' => 'oauth#poll', 'url' => '/oauth/poll', 'verb' => 'POST'],
		['name' => 'oauth#cancel', 'url' => '/oauth/cancel', 'verb' => 'POST'],
		['name' => 'oauth#callback', 'url' => '/oauth/callback', 'verb' => 'GET'],
		['name' => 'oauth#disconnect', 'url' => '/oauth/disconnect', 'verb' => 'POST'],
		['name' => 'oauth#verify', 'url' => '/oauth/verify', 'verb' => 'POST'],
		['name' => 'oauth#migrate', 'url' => '/oauth/migrate', 'verb' => 'POST'],
		['name' => 'settings#save', 'url' => '/settings/save', 'verb' => 'POST'],
		['name' => 'settings#worker', 'url' => '/settings/worker', 'verb' => 'POST'],
	],
];
