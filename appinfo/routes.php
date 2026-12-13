<?php

declare(strict_types=1);

return [
	'routes' => [
		[
			'name' => 'oauth#start',
			'url' => '/oauth/start',
			'verb' => 'GET',
		],
		[
			'name' => 'oauth#callback',
			'url' => '/oauth/callback',
			'verb' => 'GET',
		],
		[
			'name' => 'settings#save',
			'url' => '/settings/save',
			'verb' => 'POST',
			'requirements' => [],
		],
	],
];
