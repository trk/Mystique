<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\WireException;
use Totoglu\Mystique\Schema\ResourceRegistry;

use function ProcessWire\wire;

test('FieldsetExpander supports shorthand, _ auto-prefix, map fieldset/tab/inline, exclude, overrides, and prefix-aware showIf/requiredIf', function (): void {
	$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
	$fieldsetsDir = dirname(__DIR__, 2) . '/configs/fieldsets';
	$addressFile = $fieldsetsDir . '/address_' . $suffix . '.php';
	$createdDir = !is_dir($fieldsetsDir);

	if ($createdDir) {
		mkdir($fieldsetsDir, 0755, true);
	}

	try {
		file_put_contents($addressFile, <<<'PHP'
<?php
declare(strict_types=1);
namespace ProcessWire;
return [
	'title' => 'Address',
	'fields' => [
		'country' => [
			'label' => 'Country',
			'type' => 'select',
			'options' => ['TR' => 'Turkey', 'US' => 'United States'],
		],
		'state' => [
			'label' => 'State',
			'type' => 'text',
			'showIf' => ['country' => '=US'],
			'requiredIf' => 'country=US',
		],
		'city' => [
			'label' => 'City',
			'type' => 'text',
		],
		'fax' => [
			'label' => 'Fax',
			'type' => 'text',
		],
	],
];
PHP);

		/** @var ResourceRegistry $registry */
		$registry = wire()->wire(new ResourceRegistry());
		$registry->resetResources();

		$deps = [];
		$expanded = $registry->getExpander()->expand([
			// Form 1: Direct string shorthand with leading "_" auto-prefix
			'billing' => '@fieldset:_address_' . $suffix,
			// Form 2: Map import as tab with exclude + overrides + custom prefix
			'shipping' => [
				'import' => '@fieldset:address_' . $suffix,
				'type' => 'tab',
				'label' => 'Shipping Tab',
				'prefix' => 'ship_',
				'exclude' => ['fax'],
				'overrides' => [
					'city' => ['columnWidth' => 50, 'required' => true],
				],
			],
			// Form 3: Container children reference
			'office' => [
				'type' => 'InputfieldFieldset',
				'label' => 'Office',
				'children' => '@fieldset:_address_' . $suffix,
			],
		], null, null, null, [], $deps);

		// Form 1 assertions: flat keys prefixed with billing_ and rewritten showIf/requiredIf
		expect($expanded)->toHaveKey('billing_country')
			->and($expanded)->toHaveKey('billing_state')
			->and($expanded)->toHaveKey('billing_city')
			->and($expanded['billing_state']['showIf'])->toBe(['billing_country' => '=US'])
			->and($expanded['billing_state']['requiredIf'])->toBe('billing_country=US');

		// Form 2 assertions: tab container with ship_ prefix, fax excluded, city overridden
		expect($expanded['shipping']['type'])->toBe('tab')
			->and($expanded['shipping']['label'])->toBe('Shipping Tab')
			->and($expanded['shipping']['children'])->toHaveKey('ship_city')
			->and($expanded['shipping']['children'])->not->toHaveKey('ship_fax')
			->and($expanded['shipping']['children']['ship_city']['columnWidth'])->toBe(50)
			->and($expanded['shipping']['children']['ship_city']['required'])->toBeTrue()
			->and($expanded['shipping']['children']['ship_state']['showIf'])->toBe(['ship_country' => '=US']);

		// Form 3 assertions: fieldset children prefixed with office_
		expect($expanded['office']['children'])->toHaveKey('office_country')
			->and($expanded['office']['children']['office_state']['requiredIf'])->toBe('office_country=US');

		// Dependency tracking recorded the fieldset file with mtime and size
		$realAddress = realpath($addressFile);
		expect($realAddress)->not->toBeFalse()
			->and($deps)->toHaveKey((string) $realAddress);
	} finally {
		if (is_file($addressFile)) {
			@unlink($addressFile);
		}
		if ($createdDir && is_dir($fieldsetsDir)) {
			@rmdir($fieldsetsDir);
		}
	}
});

test('FieldsetExpander detects circular @fieldset imports and throws WireException', function (): void {
	$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
	$fieldsetsDir = dirname(__DIR__, 2) . '/configs/fieldsets';
	$fileA = $fieldsetsDir . '/cycle_a_' . $suffix . '.php';
	$fileB = $fieldsetsDir . '/cycle_b_' . $suffix . '.php';
	$createdDir = !is_dir($fieldsetsDir);

	if ($createdDir) {
		mkdir($fieldsetsDir, 0755, true);
	}

	try {
		file_put_contents($fileA, "<?php\nreturn ['fields' => ['b' => '@fieldset:cycle_b_{$suffix}']];\n");
		file_put_contents($fileB, "<?php\nreturn ['fields' => ['a' => '@fieldset:cycle_a_{$suffix}']];\n");

		/** @var ResourceRegistry $registry */
		$registry = wire()->wire(new ResourceRegistry());
		$registry->resetResources();

		$deps = [];
		expect(static fn() => $registry->getExpander()->expand(['root' => '@fieldset:cycle_a_' . $suffix], null, null, null, [], $deps))
			->toThrow(WireException::class, 'Circular @fieldset import detected');
	} finally {
		@unlink($fileA);
		@unlink($fileB);
		if ($createdDir && is_dir($fieldsetsDir)) {
			@rmdir($fieldsetsDir);
		}
	}
});
