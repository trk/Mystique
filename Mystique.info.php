<?php

declare(strict_types=1);

namespace ProcessWire;

$info = [
	'title' => 'Mystique',
	'version' => 102,
	'summary' => 'Config-driven dynamic field builder and JSON-backed storage module for ProcessWire.',
	'href' => 'https://github.com/trk/Mystique',
	'author' => 'Iskender TOTOGLU @trk @ukyo',
	'requires' => [
		'PHP>=8.4',
		'ProcessWire>=3.0.210',
	],
	'installs' => [
		'FieldtypeMystique',
		'InputfieldMystique',
	],
	'permissions' => [],
	'icon' => 'cogs',
	'singular' => true,
	'autoload' => true,
];

return $info;
