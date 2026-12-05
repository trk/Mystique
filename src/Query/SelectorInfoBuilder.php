<?php

declare(strict_types=1);

namespace Totoglu\Mystique\Query;

use ProcessWire\Field;
use ProcessWire\FieldtypeMystique;
use ProcessWire\Inputfield;
use ProcessWire\InputfieldCheckbox;
use ProcessWire\InputfieldDatetime;
use ProcessWire\InputfieldInteger;
use ProcessWire\InputfieldPage;
use ProcessWire\InputfieldSelect;
use ProcessWire\InputfieldWrapper;
use ProcessWire\Wire;
use Totoglu\Mystique\FormManager;

/**
 * Builds ProcessWire `___getSelectorInfo()` metadata for `FieldtypeMystique`
 * so Lister, ListerPro, and `InputfieldSelector` expose every dynamic subfield
 * with accurate labels, input types, options, and operators.
 */
final class SelectorInfoBuilder extends Wire
{
	public function __construct(
		private readonly Field $field,
		private readonly FieldtypeMystique $fieldtype,
	) {
		parent::__construct();
	}

	/**
	 * Enrich ProcessWire's base selector info array with resolved Mystique subfields.
	 *
	 * @param array<string, mixed> $baseInfo
	 * @return array<string, mixed>
	 */
	public function build(array $baseInfo): array
	{
		$resource = $this->fieldtype->resolveFieldResource($this->field);
		$subfields = [];
		$labels = [];

		if ($resource['fields'] !== []) {
			/** @var FormManager $formManager */
			$formManager = $this->wire(new FormManager([
				'prefix' => $this->field->name . '_',
				'fields' => $resource['fields'],
			], [], null, $this->field));

			$flatInputfields = $formManager->getFlatInputfields();

			foreach ($flatInputfields as $name => $inputfield) {
				if ($inputfield instanceof InputfieldWrapper) {
					continue;
				}

				$label = $inputfield->label !== '' ? $inputfield->label : $name;
				$labels[$label][$name] = $inputfield;
				$subfields[$name] = $this->buildSubfieldEntry($name, $label, $inputfield);
			}
		}

		// Disambiguate duplicate subfield labels using parent fieldset label or property name
		foreach ($labels as $label => $group) {
			if (count($group) < 2) {
				continue;
			}
			foreach ($group as $name => $inputfield) {
				$parent = $inputfield->getSetting(FormManager::PARENT_INPUTFIELD_SETTING);
				if ($parent instanceof Inputfield && $parent->label !== '') {
					$subfields[$name]['label'] = $parent->label . ' > ' . $label;
				} else {
					$subfields[$name]['label'] = $label . ' (' . $name . ')';
				}
			}
		}

		$baseInfo['subfields'] = $subfields;

		return $baseInfo;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function buildSubfieldEntry(string $name, string $label, Inputfield $inputfield): array
	{
		if ($inputfield instanceof InputfieldCheckbox) {
			return [
				'name' => $name,
				'label' => $label,
				'input' => 'checkbox',
				'operators' => ['=', '!='],
			];
		}

		if ($inputfield instanceof InputfieldInteger) {
			return [
				'name' => $name,
				'label' => $label,
				'input' => 'number',
				'operators' => ['=', '!=', '<', '<=', '>', '>='],
			];
		}

		if ($inputfield instanceof InputfieldDatetime) {
			return [
				'name' => $name,
				'label' => $label,
				'input' => 'date',
				'operators' => ['=', '!=', '<', '<=', '>', '>=', '=""', '!=""'],
			];
		}

		if ($inputfield instanceof InputfieldSelect) {
			return [
				'name' => $name,
				'label' => $label,
				'input' => 'select',
				'options' => $inputfield->getOptions(),
				'operators' => ['@=', '@!=', '=""', '!=""'],
			];
		}

		if ($inputfield instanceof InputfieldPage) {
			return $this->buildPageSubfieldEntry($name, $label, $inputfield);
		}

		return [
			'name' => $name,
			'label' => $label,
			'input' => 'text',
			'operators' => ['%=', '*=', '~=', '~|=', '^=', '$=', '=', '!=', '=""', '!=""'],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function buildPageSubfieldEntry(string $name, string $label, InputfieldPage $inputfield): array
	{
		$labelFieldName = (string) ($inputfield->get('labelFieldName') ?: 'title|name');
		$selectorParts = [];

		foreach (['parent_id', 'template_id', 'findPagesSelector', 'findPagesSelect'] as $setting) {
			$val = (string) $inputfield->get($setting);
			if ($val === '' || $val === '0') {
				continue;
			}
			$key = $setting === 'template_id' ? 'templates_id' : $setting;
			$selectorParts[] = str_contains($key, '_id') ? "{$key}={$val}" : $val;
		}

		$selector = implode(', ', $selectorParts);
		$entry = [
			'name' => $name,
			'label' => $label,
			'input' => 'autocomplete',
			'selector' => $selector,
			'operators' => ['@=', '@!=', '=""', '!=""'],
			'labelFieldName' => $labelFieldName,
		];

		if ($selector !== '') {
			$count = $this->wire()->pages->count($selector);
			if ($count > 0 && $count <= 50) {
				$options = [];
				$selectable = $inputfield->getSelectablePages($this->wire()->pages->newNullPage());
				if ($selectable instanceof \ProcessWire\PageArray) {
					foreach ($selectable as $item) {
						if ($item->id > 0) {
							$options[$item->id] = (string) $inputfield->getPageLabel($item);
						}
					}
				}
				if ($options !== []) {
					$entry['input'] = 'select';
					$entry['options'] = $options;
				}
			}
		}

		return $entry;
	}
}
