<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\Field;
use ProcessWire\Fieldgroup;
use ProcessWire\FieldtypeMystique;
use ProcessWire\FieldtypeRepeater;
use ProcessWire\Inputfield;
use ProcessWire\InputfieldMystique;
use ProcessWire\InputfieldRepeater;
use ProcessWire\Mystique;
use ProcessWire\Page;
use ProcessWire\Template;

use function ProcessWire\wire;

test('Mystique preloads nested Inputfield assets in Repeaters (0 items), collapsedYesAjax fields, and renders inner tabs cleanly', function (): void {
	$pw = wire();
	$modules = $pw->modules;
	$fields = $pw->fields;
	$templates = $pw->templates;
	$fieldgroups = $pw->fieldgroups;
	$pages = $pw->pages;

	$wasInstalled = $modules->isInstalled('Mystique');
	$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
	$mystiqueFieldName = 'mystique_rep_item_' . $suffix;
	$repeaterFieldName = 'mystique_rep_' . $suffix;
	$templateName = 'mystique_rtpl_' . $suffix;

	$createdPages = [];
	$createdTemplate = null;
	$createdFieldgroup = null;
	$createdRepeaterField = null;
	$createdMystiqueField = null;

	try {
		if (!$wasInstalled) {
			$modules->refresh();
			$modules->install('Mystique');
		}

		/** @var FieldtypeMystique $fieldtype */
		$fieldtype = $modules->get('FieldtypeMystique');

		// Mystique field with nested TinyMCE + Image + Inner Tabs
		$mField = $fields->makeItem(['type' => 'FieldtypeMystique', 'id' => 0, 'flags' => 0]);
		$mField->name = $mystiqueFieldName;
		$mField->label = 'Repeater Mystique';
		$mField->set('useJson', true);
		$mField->set('jsonString', json_encode([
			'title' => 'Rich Repeater Schema',
			'fields' => [
				'general_tab' => [
					'label' => 'General',
					'type' => Mystique::TAB,
					'children' => [
						'heading' => ['label' => 'Heading', 'type' => Mystique::TEXT],
						'body' => ['label' => 'Body', 'type' => Mystique::TINYMCE],
					],
				],
				'media_tab' => [
					'label' => 'Media',
					'type' => Mystique::TAB,
					'children' => [
						'photo' => ['label' => 'Photo', 'type' => Mystique::IMAGE, 'maxFiles' => 1],
					],
				],
			],
		], JSON_THROW_ON_ERROR));
		$mField->save();
		$createdMystiqueField = $fields->get($mystiqueFieldName);

		// Create Repeater field containing the Mystique field
		/** @var FieldtypeRepeater $repType */
		$repType = $modules->get('FieldtypeRepeater');
		$repField = new Field();
		$repField->type = $repType;
		$repField->name = $repeaterFieldName;
		$repField->label = 'Mystique Repeater';
		$repField->save();
		$createdRepeaterField = $fields->get($repeaterFieldName);

		$repTemplate = $repType->getRepeaterTemplate($createdRepeaterField);
		$repTemplate->fieldgroup->add($createdMystiqueField);
		$repTemplate->fieldgroup->save();
		$createdRepeaterField->set('repeaterFields', [$createdMystiqueField->id]);
		$createdRepeaterField->save();

		$fg = new Fieldgroup();
		$fg->name = $templateName;
		$fg->add($fields->get('title'));
		$fg->add($createdMystiqueField);
		$fg->add($createdRepeaterField);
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
			'title' => 'Repeater Host ' . $suffix,
			'name' => 'repeater-host-' . $suffix,
		]);
		$createdPages[] = $page;

		// 1. Test RepeaterAssetPreloader with 0 repeater items: scripts must include InputfieldMystique.js and InputfieldTinyMCE
		$pw->config->scripts->removeAll();
		/** @var InputfieldRepeater $repInput */
		$repInput = $createdRepeaterField->getInputfield($page);
		$repInput->renderReady(null, false);

		$loadedScripts = implode("\n", iterator_to_array($pw->config->scripts));
		expect($loadedScripts)->toContain('InputfieldMystique.js')
			->and($loadedScripts)->toContain('InputfieldTinyMCE');

		// 2. Test collapsedYesAjax Mystique field preloads nested assets & JS config on renderReady()
		$pw->config->scripts->removeAll();
		/** @var InputfieldMystique $ajaxInput */
		$ajaxInput = $createdMystiqueField->getInputfield($page);
		$ajaxInput->attr('name', $mystiqueFieldName);
		$ajaxInput->collapsed = Inputfield::collapsedYesAjax;
		$ajaxInput->renderReady(null, false);
		$ajaxScripts = implode("\n", iterator_to_array($pw->config->scripts));
		expect($ajaxScripts)->toContain('InputfieldMystique.js')
			->and($pw->config->js('InputfieldTinyMCE'))->not->toBeNull();

		// 3. Verify inner tab markup renders accessible tablist + panels
		$html = $ajaxInput->render();
		expect($html)->toContain("data-mystique-tabs='1'")
			->and($html)->toContain("role='tablist'")
			->and($html)->toContain('General')
			->and($html)->toContain('Media');

		// 4. Verify multiple Repeater items receive distinct isolated _repeater<id> input names
		$page->of(false);
		$item1 = $page->get($repeaterFieldName)->getNew();
		$item1->set($mystiqueFieldName, ['heading' => 'Item 1 Heading']);
		$item1->save();
		$item2 = $page->get($repeaterFieldName)->getNew();
		$item2->set($mystiqueFieldName, ['heading' => 'Item 2 Heading']);
		$item2->save();
		$page->save($repeaterFieldName);

		$input1 = $fieldtype->getInputfield($item1, $createdMystiqueField);
		$input1->attr('name', $mystiqueFieldName . '_repeater' . $item1->id);
		$input2 = $fieldtype->getInputfield($item2, $createdMystiqueField);
		$input2->attr('name', $mystiqueFieldName . '_repeater' . $item2->id);

		expect($input1->render())->toContain($mystiqueFieldName . '_repeater' . $item1->id . '_heading')
			->and($input2->render())->toContain($mystiqueFieldName . '_repeater' . $item2->id . '_heading');
	} finally {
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
		if ($createdRepeaterField instanceof Field && $createdRepeaterField->id > 0) {
			$fields->delete($createdRepeaterField);
		}
		if ($createdMystiqueField instanceof Field && $createdMystiqueField->id > 0) {
			$fields->delete($createdMystiqueField);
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
