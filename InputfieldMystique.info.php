<?php

declare(strict_types=1);

namespace ProcessWire;

$info = [
	'title' => 'Mystique',
	'version' => 103,
	'summary' => 'Provides dynamic config-driven form inputs for FieldtypeMystique in ProcessWire.',
	'href' => 'https://github.com/trk/Mystique',
	'author' => 'Iskender TOTOGLU @trk @ukyo',
	'requires' => [
		'PHP>=8.4',
		'ProcessWire>=3.0.210',
		'Mystique',
		'FieldtypeMystique',
	],
	'icon' => 'cogs',
	'singular' => false,
	'autoload' => false,
];

return $info;
