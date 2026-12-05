<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\InputfieldCheckbox;
use ProcessWire\InputfieldCheckboxes;
use ProcessWire\InputfieldFieldset;
use ProcessWire\InputfieldSelect;
use ProcessWire\InputfieldText;
use ProcessWire\InputfieldWrapper;
use ProcessWire\Mystique;
use Totoglu\Mystique\FormManager;

use function ProcessWire\wire;

test('FormManager prepares types, fallbacks, zero defaults, options lists, string/array showIf & requiredIf, and inner tabs', function (): void {
	/** @var FormManager $manager */
	$manager = wire()->wire(new FormManager([
		'prefix' => 'meta_',
		'suffix' => '_100',
		'fields' => [
			'title' => [
				'label' => 'Title',
				'type' => 'text',
				'required' => true,
				'attr' => [
					'placeholder' => 'Enter title',
				],
				'wrapAttr' => [
					'data-custom' => 'yes',
				],
			],
			'zero_value' => [
				'label' => 'Zero',
				'type' => Mystique::INTEGER,
				'defaultValue' => '0',
			],
			'fallback_demo' => [
				'label' => 'Fallback',
				'type' => 'InputfieldNonExistentWidget',
				'type_fallback' => 'text',
			],
			'color_choice' => [
				'label' => 'Color',
				'type' => Mystique::SELECT,
				'options' => ['Red', 'Green', 'Blue'],
			],
			'flag' => [
				'label' => 'Active',
				'type' => Mystique::CHECKBOX,
				'value' => 1,
			],
			'tags' => [
				'label' => 'Tags',
				'type' => 'InputfieldCheckboxes',
				'options' => [
					'a' => 'A',
					'b' => 'B',
				],
			],
			'group' => [
				'label' => 'Group',
				'type' => Mystique::FIELDSET,
				'children' => [
					'child_text' => [
						'label' => 'Child',
						'type' => Mystique::TEXT,
						'showIf' => [
							'flag' => '=1',
						],
						'requiredIf' => 'flag=1, zero_value>=0',
					],
				],
			],
			'details_tab' => [
				'label' => 'Details',
				'type' => Mystique::TAB,
				'children' => [
					'tab_note' => [
						'label' => 'Tab Note',
						'type' => Mystique::TEXT,
					],
				],
			],
		],
	]));

	expect($manager->getInputFields())->toBe(['title', 'zero_value', 'fallback_demo', 'color_choice', 'flag', 'tags', 'child_text', 'tab_note'])
		->and($manager->getCheckboxFields())->toBe(['flag'])
		->and($manager->getCheckboxFields())->not->toContain('tags')
		->and($manager->getRequiredFields())->toBe(['title'])
		->and($manager->getValues()['zero_value'])->toBe('0');

	$wrapper = $manager->generateFields();
	expect($wrapper)->toBeInstanceOf(InputfieldWrapper::class);

	$titleInput = $wrapper->getChildByName('meta_title_100');
	expect($titleInput)->toBeInstanceOf(InputfieldText::class)
		->and($titleInput->attr('placeholder'))->toBe('Enter title')
		->and($titleInput->wrapAttr('data-custom'))->toBe('yes');

	$colorInput = $wrapper->getChildByName('meta_color_choice_100');
	expect($colorInput)->toBeInstanceOf(InputfieldSelect::class)
		->and($colorInput->getOptions())->toBe(['Red' => 'Red', 'Green' => 'Green', 'Blue' => 'Blue']);

	$flagInput = $wrapper->getChildByName('meta_flag_100');
	expect($flagInput)->toBeInstanceOf(InputfieldCheckbox::class)
		->and((bool) $flagInput->autocheck)->toBeTrue()
		->and($flagInput->attr('checked'))->toBe('checked');

	$tagsInput = $wrapper->getChildByName('meta_tags_100');
	expect($tagsInput)->toBeInstanceOf(InputfieldCheckboxes::class);

	$groupInput = $wrapper->getChildByName('meta_group_100');
	expect($groupInput)->toBeInstanceOf(InputfieldFieldset::class);

	$childInput = $groupInput->getChildByName('meta_child_text_100');
	expect($childInput)->toBeInstanceOf(InputfieldText::class)
		->and($childInput->showIf)->toBe('meta_flag_100=1')
		->and($childInput->requiredIf)->toBe('meta_flag_100=1, meta_zero_value_100>=0');

	expect(FormManager::normalizeInputfieldType('tinymce'))->toBe('InputfieldTinyMCE')
		->and(FormManager::normalizeInputfieldType('ckeditor'))->toBe('InputfieldCKEditor')
		->and(FormManager::normalizeInputfieldType('asm_select'))->toBe('InputfieldAsmSelect')
		->and(FormManager::normalizeInputfieldType('url'))->toBe('InputfieldURL')
		->and(FormManager::normalizeInputfieldType('page_autocomplete'))->toBe('InputfieldPageAutocomplete');

	$tabInput = $wrapper->getChildByName('meta_details_tab_100');
	expect($tabInput)->toBeInstanceOf(InputfieldFieldset::class)
		->and((bool) $tabInput->getSetting(FormManager::TAB_MARKER_SETTING))->toBeTrue();

	expect($manager->getPropertyInputfield('tab_note'))->toBeInstanceOf(InputfieldText::class)
		->and($manager->render())->toContain('meta_title_100');
});
