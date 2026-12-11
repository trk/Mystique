<?php

declare(strict_types=1);

namespace ProcessWire;

$info = [
	'title' => 'Mystique',
	'version' => 103,
	'summary' => 'Stores config-driven Mystique dynamic subfield values as queryable JSON in ProcessWire.',
	'href' => 'https://github.com/trk/Mystique',
	'author' => 'Iskender TOTOGLU @trk @ukyo',
	'requires' => [
		'PHP>=8.4',
		'ProcessWire>=3.0.210',
		'Mystique',
	],
	'installs' => [
		'InputfieldMystique',
	],
	'icon' => 'cogs',
	'singular' => true,
	'autoload' => false,
];

return $info;
