<?php // __(file-not-translatable)

declare(strict_types=1);

$projectRoot = dirname(__DIR__, 4);
if (is_file($projectRoot . '/index.php') && (!class_exists(\ProcessWire\ProcessWire::class, false) || !\ProcessWire\ProcessWire::getCurrentInstance())) {
	require_once $projectRoot . '/index.php';
}

$pw = \ProcessWire\ProcessWire::getCurrentInstance();
if ($pw !== null) {
	$pw->classLoader->addNamespace('Totoglu\\Mystique', dirname(__DIR__) . '/src/');
}
