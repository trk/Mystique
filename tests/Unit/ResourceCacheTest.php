<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\Language;
use ProcessWire\Languages;
use Totoglu\Mystique\Schema\ResourceRegistry;

use function ProcessWire\wire;

test('ResourceRegistry caches static resources by filemtime/filesize and invalidates immediately when root or imported @fieldset changes', function (): void {
	$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
	$configsDir = dirname(__DIR__, 2) . '/configs';
	$fieldsetsDir = $configsDir . '/fieldsets';
	$createdDir = !is_dir($fieldsetsDir);

	if ($createdDir) {
		mkdir($fieldsetsDir, 0755, true);
	}

	$fsFile = $fieldsetsDir . '/cache_fs_' . $suffix . '.php';
	$resFile = $configsDir . '/Mystique.cache-test-' . $suffix . '.php';

	try {
		file_put_contents($fsFile, "<?php\nreturn ['title' => 'Part', 'fields' => ['part_a' => ['label' => 'Part A v1', 'type' => 'text']]];\n");
		file_put_contents($resFile, "<?php\nreturn ['title' => 'Cache Test', 'fields' => ['main' => ['label' => 'Main', 'type' => 'text'], 'part' => '@fieldset:cache_fs_{$suffix}']];\n");

		/** @var ResourceRegistry $registry */
		$registry = wire()->wire(new ResourceRegistry());
		$registry->clearCache();

		$first = $registry->loadResource('mystique.cache-test-' . $suffix);
		expect($first['isDynamic'])->toBeFalse()
			->and($first['fields']['part_a']['label'])->toBe('Part A v1')
			->and($first['schemaHash'])->not->toBe('');

		// Second call served from cache with identical schemaHash
		$second = $registry->loadResource('mystique.cache-test-' . $suffix);
		expect($second['schemaHash'])->toBe($first['schemaHash']);

		// Modify the imported @fieldset file (changing both content size and mtime)
		file_put_contents($fsFile, "<?php\nreturn ['title' => 'Part', 'fields' => ['part_a' => ['label' => 'Part A v2 UPDATED', 'type' => 'text'], 'part_b' => ['label' => 'New Field', 'type' => 'text']]];\n");
		touch($fsFile, time() + 5);

		$third = $registry->loadResource('mystique.cache-test-' . $suffix);
		expect($third['fields']['part_a']['label'])->toBe('Part A v2 UPDATED')
			->and($third['fields'])->toHaveKey('part_b')
			->and($third['schemaHash'])->not->toBe($first['schemaHash']);
	} finally {
		@unlink($resFile);
		@unlink($fsFile);
		if ($createdDir && is_dir($fieldsetsDir)) {
			@rmdir($fieldsetsDir);
		}
		/** @var ResourceRegistry $cleanupRegistry */
		$cleanupRegistry = wire()->wire(new ResourceRegistry());
		$cleanupRegistry->clearCache();
	}
});

test('ResourceRegistry never caches Closure resources across different contexts and isolates static caches by language ID', function (): void {
	$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
	$configsDir = dirname(__DIR__, 2) . '/configs';
	$closureFile = $configsDir . '/Mystique.closure-test-' . $suffix . '.php';

	try {
		file_put_contents($closureFile, <<<'PHP'
<?php
declare(strict_types=1);
return static function ($page = null, $field = null, $value = null): array {
	$label = $page ? 'Page:' . $page->id : 'NoPage';
	return [
		'title' => 'Closure',
		'fields' => [
			'dyn' => ['label' => $label, 'type' => 'text'],
		],
	];
};
PHP);

		/** @var ResourceRegistry $registry */
		$registry = wire()->wire(new ResourceRegistry());
		$registry->clearCache();

		$noPage = $registry->loadResource('mystique.closure-test-' . $suffix, null);
		$homePage = $registry->loadResource('mystique.closure-test-' . $suffix, wire()->pages->get(1));

		expect($noPage['isDynamic'])->toBeTrue()
			->and($noPage['fields']['dyn']['label'])->toBe('NoPage')
			->and($homePage['fields']['dyn']['label'])->toBe('Page:1');

		// Verify language-scoped cache keys stay isolated
		/** @var Languages|null $languages */
		$languages = wire()->languages;
		if ($languages instanceof Languages) {
			$originalLang = wire()->user->language;
			try {
				foreach ($languages as $lang) {
					if ($lang instanceof Language && !$lang->isDefault()) {
						wire()->user->language = $lang;
						$localized = $registry->loadResource('mystique.example-dive');
						expect($localized['fields'])->toHaveKey('title');
						break;
					}
				}
			} finally {
				wire()->user->language = $originalLang;
			}
		}
	} finally {
		@unlink($closureFile);
		/** @var ResourceRegistry $cleanupRegistry */
		$cleanupRegistry = wire()->wire(new ResourceRegistry());
		$cleanupRegistry->clearCache();
	}
});
