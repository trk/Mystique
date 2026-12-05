<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\Field;
use ProcessWire\Fieldgroup;
use ProcessWire\FieldtypeMystique;
use ProcessWire\InputfieldMystique;
use ProcessWire\MystiqueField;
use ProcessWire\Page;
use ProcessWire\Template;
use ProcessWire\WireInputData;
use Totoglu\Mystique\MystiqueValue;
use Totoglu\Mystique\Support\MystiqueFieldSchemaExtender;

use function ProcessWire\wire;

test('FieldtypeMystique and InputfieldMystique support full lifecycle, Issue #4 required/requiredIf, Issue #21 renderReady, markupValue, getSelectorInfo, renameSubfieldData, and schema sync', function (): void {
	$pw = wire();
	$modules = $pw->modules;
	$fields = $pw->fields;
	$templates = $pw->templates;
	$fieldgroups = $pw->fieldgroups;
	$pages = $pw->pages;

	$wasInstalled = $modules->isInstalled('Mystique');
	$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
	$fieldName = 'mystique_feat_' . $suffix;
	$templateName = 'mystique_tpl_' . $suffix;
	$tempSymlink = dirname(__DIR__, 2) . '/configs/Mystique.symlink-test-' . $suffix . '.php';

	$createdPages = [];
	$createdTemplate = null;
	$createdFieldgroup = null;
	$createdField = null;

	try {
		if (!$wasInstalled) {
			$modules->refresh();
			$modules->install('Mystique');
		}

		expect($modules->isInstalled('Mystique'))->toBeTrue()
			->and($modules->isInstalled('FieldtypeMystique'))->toBeTrue()
			->and($modules->isInstalled('InputfieldMystique'))->toBeTrue();

		/** @var FieldtypeMystique $fieldtype */
		$fieldtype = $modules->get('FieldtypeMystique');

		// Symlink rejection in resource discovery
		@symlink(dirname(__DIR__, 2) . '/configs/Mystique.example-dive.php', $tempSymlink);
		$fieldtype->resetResources();
		$resources = $fieldtype->getResources();
		expect($resources['mystique'] ?? [])->toHaveKey('example-dive')
			->and($resources['mystique'] ?? [])->toHaveKey('magician')
			->and($resources['mystique'] ?? [])->not->toHaveKey('symlink-test-' . $suffix);

		// Create Mystique field via Fields::makeItem() to verify MystiqueField companion
		$field = $fields->makeItem(['type' => 'FieldtypeMystique', 'id' => 0, 'flags' => 0]);
		$field->name = $fieldName;
		$field->label = 'Mystique Feature';
		$field->set('useJson', true);
		$field->set('allowImport', true);
		$field->set('allowExport', true);
		$field->set('jsonString', json_encode([
			'title' => 'Validation Schema',
			'fields' => [
				'title' => [
					'label' => 'Title',
					'type' => 'text',
					'required' => true,
				],
				'enable_cta' => [
					'label' => 'Enable CTA',
					'type' => 'checkbox',
				],
				'cta_url' => [
					'label' => 'CTA URL',
					'type' => 'text',
					'showIf' => 'enable_cta=1',
					'requiredIf' => 'enable_cta=1',
				],
				'count' => [
					'label' => 'Count',
					'type' => 'integer',
					'defaultValue' => '0',
				],
				'status' => [
					'label' => 'Status',
					'type' => 'select',
					'options' => [
						'draft' => 'Draft',
						'live' => 'Live',
					],
				],
			],
		], JSON_THROW_ON_ERROR));
		$field->save();
		$createdField = $fields->get($fieldName);

		expect($fieldtype->getFieldClass())->toBe('MystiqueField')
			->and($createdField)->toBeInstanceOf(MystiqueField::class);
		expect($fieldtype->getDatabaseSchema($createdField)['data'])->toBe('LONGTEXT NOT NULL');

		// SelectorInfo exposes all subfields for Lister / InputfieldSelector
		$selectorInfo = $fieldtype->getSelectorInfo($createdField);
		expect($selectorInfo['subfields'])->toHaveKeys(['title', 'enable_cta', 'cta_url', 'count', 'status'])
			->and($selectorInfo['subfields']['count']['input'])->toBe('number')
			->and($selectorInfo['subfields']['status']['input'])->toBe('select')
			->and($selectorInfo['subfields']['status']['options'])->toBe(['draft' => 'Draft', 'live' => 'Live']);

		// Create template & page
		$fg = new Fieldgroup();
		$fg->name = $templateName;
		$fg->add($fields->get('title'));
		$fg->add($createdField);
		$fg->save();
		$createdFieldgroup = $fg;

		$tpl = new Template();
		$tpl->name = $templateName;
		$tpl->fieldgroup = $fg;
		$tpl->save();
		$createdTemplate = $tpl;

		$page = $pages->new([
			'template' => $tpl,
			'parent' => $pages->get(1),
			'title' => 'Mystique Feature ' . $suffix,
			'name' => 'mystique-feat-' . $suffix,
		]);
		$createdPages[] = $page;

		/** @var InputfieldMystique $inputfield */
		$inputfield = $fieldtype->getInputfield($page, $createdField);
		$inputfield->attr('name', $fieldName);
		$inputfield->setAttribute('value', $fieldtype->getBlankValue($page, $createdField));
		$inputfield->set('hideWrap', 1);
		$inputfield->renderReady(null, false);
		expect((string) $inputfield->wrapClass)->toContain('InputfieldMystiqueHideWrap');

		$html = $inputfield->render();
		expect($html)->toContain($fieldName . '_title')
			->and($html)->toContain($fieldName . '_import_data_' . $page->id)
			->and($html)->toContain('data-mystique-export="1"');

		// Issue #4: Blank required field + active requiredIf field MUST produce validation errors
		$invalidPostData = [
			$fieldName . '_title' => '',
			$fieldName . '_enable_cta' => '1',
			$fieldName . '_cta_url' => '',
			$fieldName . '_count' => '0',
		];
		$invalidPost = new WireInputData($invalidPostData);
		$inputfield->processInput($invalidPost);
		$errors = $inputfield->getErrors(true);
		expect($errors)->not->toBeEmpty();
		$joinedErrors = implode(' | ', $errors);
		expect($joinedErrors)->toContain('Title')
			->and($joinedErrors)->toContain('CTA URL');

		// Issue #4: Inactive requiredIf (enable_cta unchecked) MUST NOT require cta_url
		$inactiveReqIfData = [
			$fieldName . '_title' => 'Hero Without CTA',
			$fieldName . '_cta_url' => '',
			$fieldName . '_count' => '0',
		];
		$inactiveReqIfPost = new WireInputData($inactiveReqIfData);
		$inputfield->processInput($inactiveReqIfPost);
		expect($inputfield->getErrors(true))->toBe([]);

		// Issue #4: Valid submission passes with zero errors and preserves '0'
		$validPostData = [
			$fieldName . '_title' => 'Hero Banner',
			$fieldName . '_enable_cta' => '1',
			$fieldName . '_cta_url' => 'https://example.com',
			$fieldName . '_count' => '0',
			$fieldName . '_status' => 'live',
		];
		$validPost = new WireInputData($validPostData);
		$inputfield->processInput($validPost);
		expect($inputfield->getErrors(true))->toBe([]);

		/** @var MystiqueValue $afterValid */
		$afterValid = $inputfield->attr('value');
		expect($afterValid->get('title'))->toBe('Hero Banner')
			->and($afterValid->get('enable_cta'))->toBe(1)
			->and($afterValid->get('cta_url'))->toBe('https://example.com')
			->and((string) $afterValid->get('count'))->toBe('0')
			->and($afterValid->get('status'))->toBe('live');

		$page->of(false);
		$page->setAndSave($fieldName, $afterValid);

		// Verify markupValue() & renderValue()
		$markup = $fieldtype->markupValue($page, $createdField);
		expect($markup)->toContain('Hero Banner')
			->and($markup)->toContain('https://example.com');

		// Verify JSON import (valid + invalid)
		$importData = [
			$fieldName . '_import_data_' . $page->id => json_encode([
				'title' => 'Imported Title',
				'enable_cta' => 0,
				'status' => 'draft',
			], JSON_THROW_ON_ERROR),
		];
		$importInput = new WireInputData($importData);
		$inputfield->processInput($importInput);
		/** @var MystiqueValue $afterImport */
		$afterImport = $inputfield->attr('value');
		expect($afterImport->get('title'))->toBe('Imported Title')
			->and($afterImport->get('enable_cta'))->toBe(0)
			->and($afterImport->get('status'))->toBe('draft');

		$badImportData = [$fieldName . '_import_data_' . $page->id => '{invalid'];
		$badImportInput = new WireInputData($badImportData);
		$inputfield->processInput($badImportInput);
		expect($inputfield->getErrors(true))->not->toBeEmpty();

		// Transactional subfield rename in DB
		$renamedRows = $fieldtype->renameSubfieldData($createdField, 'title', 'headline');
		expect($renamedRows)->toBe(1);

		// DB <-> Schema sync: update schema to use 'headline' + new 'subtitle' (dropping 'cta_url')
		$createdField->set('jsonString', json_encode([
			'title' => 'Validation Schema v2',
			'fields' => [
				'headline' => ['label' => 'Headline', 'type' => 'text'],
				'subtitle' => ['label' => 'Subtitle', 'type' => 'text', 'defaultValue' => 'Default Sub'],
			],
		], JSON_THROW_ON_ERROR));
		$createdField->save();

		$pages->uncacheAll();
		$reloaded = $pages->get($page->id);
		/** @var MystiqueValue $syncedVal */
		$syncedVal = $reloaded->get($fieldName);
		expect($syncedVal->get('headline'))->toBe('Hero Banner')
			->and($syncedVal->get('subtitle'))->toBe('Default Sub')
			->and($syncedVal->getInputFields())->toBe(['headline', 'subtitle']);

		// Boost Schema Extender
		$extender = new MystiqueFieldSchemaExtender();
		expect($extender->supports($createdField))->toBeTrue();
		$extended = $extender->extend($createdField, ['id' => $createdField->id, 'type' => 'FieldtypeMystique', 'label' => $createdField->label]);
		expect($extended['dataType'])->toBe('longtext')
			->and($extended['subfields'])->toHaveCount(2);
	} finally {
		if (is_link($tempSymlink) || is_file($tempSymlink)) {
			@unlink($tempSymlink);
		}
		foreach ($createdPages as $p) {
			if ($p instanceof Page && $p->id > 0) {
				$pages->delete($p, true);
			}
		}
		if ($createdTemplate instanceof Template && $createdTemplate->id > 0) {
			$templates->delete($createdTemplate);
		}
		if ($createdFieldgroup instanceof Fieldgroup && $createdFieldgroup->id > 0) {
			$fieldgroups->delete($createdFieldgroup);
		}
		if ($createdField instanceof Field && $createdField->id > 0) {
			$fields->delete($createdField);
		}
		if (!$wasInstalled) {
			foreach (['InputfieldMystique', 'FieldtypeMystique', 'Mystique'] as $modName) {
				if ($modules->isInstalled($modName)) {
					$modules->uninstall($modName);
				}
			}
		}
	}
});
