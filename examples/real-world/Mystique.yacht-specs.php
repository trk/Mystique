<?php // __(file-not-translatable)

declare(strict_types=1);

namespace ProcessWire;

/**
 * Aegean Voyages yacht specifications resource (site/templates/configs/Mystique.yacht-specs.php).
 */
return [
	'name' => 'yacht-specs',
	'title' => __('Yacht Specifications', __FILE__),
	'fields' => [
		'headline' => [
			'label' => __('Marketing Headline', __FILE__),
			'type' => Mystique::TEXT,
			'useLanguages' => true,
			'required' => true,
			'attr' => [
				'placeholder' => __('e.g. Classic Gocek Gulet for 10 Guests', __FILE__),
			],
		],
		'yacht_class' => [
			'label' => __('Yacht Class', __FILE__),
			'type' => Mystique::SELECT,
			'options' => [
				'gulet' => __('Classic Gulet', __FILE__),
				'catamaran' => __('Sailing Catamaran', __FILE__),
				'motoryacht' => __('Motor Yacht', __FILE__),
			],
			'defaultValue' => 'gulet',
			'columnWidth' => 50,
		],
		'cabins' => [
			'label' => __('Guest Cabins', __FILE__),
			'type' => Mystique::INTEGER,
			'defaultValue' => 5,
			'columnWidth' => 50,
		],
		'hero_image' => [
			'label' => __('Hero Photo', __FILE__),
			'type' => Mystique::IMAGE,
			'maxFiles' => 1,
			'extensions' => 'jpg jpeg png webp',
			'columnWidth' => 50,
		],
		'brochure_pdf' => [
			'label' => __('Charter Brochure (PDF)', __FILE__),
			'type' => Mystique::FILE,
			'maxFiles' => 1,
			'extensions' => 'pdf',
			'columnWidth' => 50,
		],
		'home_marina' => [
			'label' => __('Home Marina', __FILE__),
			'type' => Mystique::PAGE,
			'derefAsPage' => 1,
			'findPagesSelector' => 'template=marina, status=1',
			'columnWidth' => 50,
		],
		'available_from' => [
			'label' => __('Season Opening Date', __FILE__),
			'type' => Mystique::DATETIME,
			'dateOutputFormat' => 'Y-m-d',
			'columnWidth' => 50,
		],
		'pricing' => [
			'import' => '@fieldset:charter-pricing',
			'type' => 'tab',
			'label' => __('Charter Pricing', __FILE__),
			'prefix' => true,
		],
	],
];
