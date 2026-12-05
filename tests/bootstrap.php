<?php // __(file-not-translatable)

declare(strict_types=1);

namespace ProcessWire;

$moduleRoot = dirname(__DIR__);
$projectRoot = dirname($moduleRoot, 3);
$autoloadPath = $projectRoot . '/vendor/autoload.php';

if (is_file($autoloadPath)) {
	require_once $autoloadPath;
}

if (!function_exists('ProcessWire\\wire') || ProcessWire::getCurrentInstance() === null) {
	require_once $projectRoot . '/index.php';
}

$pw = ProcessWire::getCurrentInstance();
if ($pw !== null) {
	$pw->classLoader->addNamespace('Totoglu\\Mystique', $moduleRoot . '/src/');
}

require_once $moduleRoot . '/Mystique.module.php';
require_once $moduleRoot . '/MystiqueField.php';
require_once $moduleRoot . '/FieldtypeMystique.module.php';
require_once $moduleRoot . '/InputfieldMystique.module.php';
