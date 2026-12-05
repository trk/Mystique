<?php

declare(strict_types=1);

namespace ProcessWire;

/**
 * Resource: Example Dive
 */
return [
	'title' => __('Example: Dive', __FILE__),
	'fields' => [
		'title' => [
			'label' => __('Title', __FILE__),
			'type' => Mystique::TEXT,
			'useLanguages' => true,
		],
		'checkbox' => [
			'label' => __('Checkbox test', __FILE__),
			'type' => Mystique::CHECKBOX,
			'value' => true,
		],
		'headline' => [
			'label' => __('Headline', __FILE__),
			'type' => Mystique::TEXT,
			'useLanguages' => true,
			'defaultValue' => 'headline',
		],
		'summary' => [
			'label' => __('Summary', __FILE__),
			'type' => Mystique::TEXTAREA,
			'useLanguages' => true,
		],
		'fieldset' => [
			'label' => __('Fieldset', __FILE__),
			'type' => Mystique::FIELDSET,
			'children' => [
				'fieldset_title' => [
					'label' => __('Title', __FILE__),
					'type' => Mystique::TEXT,
				],
				'fieldset_description' => [
					'label' => __('Fieldset Description', __FILE__),
					'type' => Mystique::TEXTAREA,
				],
				'another_fieldset' => [
					'type' => Mystique::FIELDSET,
					'label' => __('Another Fieldset', __FILE__),
					'showIf' => [
						'fieldset_title' => "!=''",
					],
					'children' => [
						'another_fieldset_title' => [
							'label' => __('Title', __FILE__),
							'type' => Mystique::TEXT,
						],
						'another_fieldset_description' => [
							'label' => __('Fieldset Description', __FILE__),
							'type' => Mystique::TEXTAREA,
						],
					],
				],
			],
		],
		'content' => [
			'label' => __('Content', __FILE__),
			'type' => Mystique::TEXTAREA,
			'useLanguages' => true,
		],
	],
];
