<?php // __(file-not-translatable)

declare(strict_types=1);

test('all Mystique *.info.php files populate $info for ProcessWire 3.0.210+ and return the same array', function (): void {
	$moduleRoot = dirname(__DIR__, 2);
	$infoFiles = [
		'Mystique.info.php',
		'FieldtypeMystique.info.php',
		'InputfieldMystique.info.php',
	];

	foreach ($infoFiles as $fileName) {
		$path = $moduleRoot . '/' . $fileName;
		expect(is_file($path))->toBeTrue();

		$result = (static function (string $filePath): array {
			$info = [];
			$returned = include $filePath;

			return [
				'info' => $info,
				'returned' => $returned,
			];
		})($path);

		expect($result['info'])->toBeArray()->not->toBeEmpty()
			->and($result['returned'])->toBe($result['info'])
			->and($result['info'])->toHaveKeys(['title', 'version', 'summary', 'requires'])
			->and($result['info']['title'])->toBe('Mystique')
			->and($result['info']['version'])->toBeInt()->toBeGreaterThanOrEqual(100);
	}
});
