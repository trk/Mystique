<?php // __(file-not-translatable)

declare(strict_types=1);

namespace ProcessWire;

/**
 * Reusable @fieldset:charter-pricing partial for Aegean Voyages yacht specs.
 */
return [
	'title' => __('Charter Pricing', __FILE__),
	'fields' => [
		'weekly_rate' => [
			'label' => __('Weekly Rate', __FILE__),
			'type' => Mystique::FLOAT,
			'columnWidth' => 34,
			'required' => true,
		],
		'currency_code' => [
			'label' => __('Currency', __FILE__),
			'type' => Mystique::SELECT,
			'options' => [
				'EUR' => 'EUR (€)',
				'USD' => 'USD ($)',
				'GBP' => 'GBP (£)',
			],
			'defaultValue' => 'EUR',
			'columnWidth' => 33,
		],
		'deposit_percent' => [
			'label' => __('Deposit (%)', __FILE__),
			'type' => Mystique::INTEGER,
			'defaultValue' => 50,
			'columnWidth' => 33,
		],
		'vat_included' => [
			'label' => __('VAT Included', __FILE__),
			'type' => Mystique::CHECKBOX,
		],
	],
];
