<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Mystique\MystiqueValue;

/**
 * Resource: Magician dynamic closure example
 */
return static function (?Page $page = null, ?Field $field = null, ?MystiqueValue $value = null): array {
	unset($value);

	$fields = [
		'hello' => [
			'label' => __('Are you ready for a Magic?', __FILE__),
			'type' => 'select',
			'options' => [
				'no' => __('No', __FILE__),
				'yes' => __('Yes', __FILE__),
			],
			'required' => true,
			'defaultValue' => 'no',
		],
	];

	if ($page instanceof Page && $page->id > 0 && $page->template->name === 'page') {
		$fields['current_page'] = [
			'label' => sprintf(__('Current page title: %s', __FILE__), (string) $page->title),
			'value' => (string) $page->title,
			'showIf' => [
				'hello' => '=yes',
			],
			'columnWidth' => 50,
		];
	}

	if ($field instanceof Field) {
		$fields['current_field'] = [
			'label' => sprintf(__('Current field label: %s', __FILE__), (string) $field->label),
			'value' => (string) $field->label,
			'showIf' => [
				'hello' => '=yes',
			],
			'columnWidth' => 50,
		];
	}

	return [
		'name' => 'magician',
		'title' => __('Do a Magic?', __FILE__),
		'fields' => $fields,
	];
};
