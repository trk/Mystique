<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\Field;
use ProcessWire\Fieldgroup;
use ProcessWire\FieldtypeMystique;
use ProcessWire\InputfieldMystique;
use ProcessWire\Language;
use ProcessWire\Languages;
use ProcessWire\Mystique;
use ProcessWire\NullPage;
use ProcessWire\Page;
use ProcessWire\PageArray;
use ProcessWire\Template;
use ProcessWire\WireInputData;
use Totoglu\Mystique\MystiqueValue;

use function ProcessWire\wire;

test('Full Mystique field-type matrix, @fieldset:, multi-language queries, and native Page/Datetime/Zero handling work end-to-end', function (): void {
	$pw = wire();
	$modules = $pw->modules;
	$fields = $pw->fields;
	$templates = $pw->templates;
	$fieldgroups = $pw->fieldgroups;
	$pages = $pw->pages;
	$languages = $pw->languages;
	$originalUser = $pw->user;
	$superuser = $pw->users->get((int) $pw->config->superUserPageID);
	if ($superuser->id > 0) {
		$pw->users->setCurrentUser($superuser);
	}
	$user = $pw->user;
	$originalUserLang = $user->language;

	$wasInstalled = $modules->isInstalled('Mystique');
	$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
	$fieldName = 'mystique_matrix_' . $suffix;
	$templateName = 'mystique_mt_' . $suffix;
	$fieldsetDir = rtrim((string) $pw->config->paths->templates, '/') . '/configs/fieldsets/';
	$fieldsetName = 'mystique_fs_' . $suffix;
	$fieldsetFile = $fieldsetDir . $fieldsetName . '.php';

	$createdPages = [];
	$createdTemplate = null;
	$createdFieldgroup = null;
	$createdField = null;

	try {
		if (!$wasInstalled) {
			$modules->refresh();
			$modules->install('Mystique');
		}

		$pw->files->mkdir($fieldsetDir, true);
		$pw->files->filePutContents(
			$fieldsetFile,
			"<?php\ndeclare(strict_types=1);\nreturn [\n"
			. "\t'title' => 'SEO Block',\n"
			. "\t'fields' => [\n"
			. "\t\t'meta_title' => ['label' => 'Meta Title', 'type' => 'text', 'useLanguages' => true],\n"
			. "\t\t'meta_index' => ['label' => 'Indexable', 'type' => 'checkbox', 'value' => 1],\n"
			. "\t],\n"
			. "];\n"
		);

		/** @var FieldtypeMystique $fieldtype */
		$fieldtype = $modules->get('FieldtypeMystique');
		$fieldtype->clearCache();

		$field = $fields->makeItem(['type' => 'FieldtypeMystique', 'id' => 0, 'flags' => 0]);
		$field->name = $fieldName;
		$field->label = 'Matrix Field';
		$field->set('useJson', true);
		$field->set('useEntityEncode', true);
		$field->set('jsonString', json_encode([
			'title' => 'Full Matrix',
			'fields' => [
				'seo' => '@fieldset:_' . $fieldsetName,
				'headline' => ['label' => 'Headline', 'type' => Mystique::TEXT, 'useLanguages' => true],
				'summary' => ['label' => 'Summary', 'type' => Mystique::TEXTAREA, 'useLanguages' => true],
				'qty' => ['label' => 'Quantity', 'type' => Mystique::INTEGER],
				'delta' => ['label' => 'Delta', 'type' => Mystique::INTEGER],
				'price' => ['label' => 'Price', 'type' => Mystique::FLOAT],
				'publish_date' => ['label' => 'Publish Date', 'type' => Mystique::DATETIME, 'dateOutputFormat' => 'd.m.Y'],
				'event_at' => ['label' => 'Event At', 'type' => Mystique::DATETIME, 'timeInputFormat' => 'H:i', 'dateOutputFormat' => 'Y-m-d H:i'],
				'featured' => ['label' => 'Featured', 'type' => Mystique::TOGGLE],
				'active' => ['label' => 'Active', 'type' => Mystique::CHECKBOX],
				'flags' => ['label' => 'Flags', 'type' => Mystique::CHECKBOXES, 'options' => ['a' => 'Alpha', 'b' => 'Beta', 'c' => 'Gamma']],
				'tags' => ['label' => 'Tags', 'type' => Mystique::ASM_SELECT, 'options' => ['php' => 'PHP', 'pw' => 'ProcessWire', 'sql' => 'SQL']],
				'tier' => ['label' => 'Tier', 'type' => Mystique::RADIOS, 'options' => ['free' => 'Free', 'pro' => 'Pro']],
				'related_many' => ['label' => 'Related Many', 'type' => Mystique::PAGE, 'derefAsPage' => 0, 'inputfield' => 'InputfieldAsmSelect', 'parent_id' => 1],
				'related_single_false' => ['label' => 'Related Single False', 'type' => Mystique::PAGE, 'derefAsPage' => 1, 'inputfield' => 'InputfieldSelect', 'parent_id' => 1],
				'related_single_null' => ['label' => 'Related Single Null', 'type' => Mystique::PAGE, 'derefAsPage' => 2, 'inputfield' => 'InputfieldSelect', 'parent_id' => 1],
			],
		], JSON_THROW_ON_ERROR));
		$field->save();
		$createdField = $fields->get($fieldName);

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

		$refPageA = $pages->new(['template' => $tpl, 'parent' => $pages->get(1), 'title' => 'Ref A ' . $suffix, 'name' => 'ref-a-' . $suffix]);
		$refPageB = $pages->new(['template' => $tpl, 'parent' => $pages->get(1), 'title' => 'Ref B ' . $suffix, 'name' => 'ref-b-' . $suffix]);
		$targetPage = $pages->new(['template' => $tpl, 'parent' => $pages->get(1), 'title' => 'Matrix Target ' . $suffix, 'name' => 'matrix-target-' . $suffix]);
		$createdPages = [$refPageA, $refPageB, $targetPage];

		$trLang = $languages instanceof Languages ? $languages->get('tr') : null;
		$hasTr = $trLang instanceof Language && $trLang->id > 0 && !$trLang->isDefault();

		/** @var InputfieldMystique $inputfield */
		$inputfield = $fieldtype->getInputfield($targetPage, $createdField);
		$inputfield->attr('name', $fieldName);
		$inputfield->setAttribute('value', $fieldtype->getBlankValue($targetPage, $createdField));

		$postData = [
			$fieldName . '_seo_meta_title' => 'SEO Default <Tag>',
			$fieldName . '_seo_meta_index' => '1',
			$fieldName . '_headline' => 'English Headline',
			$fieldName . '_summary' => 'Default Summary',
			$fieldName . '_qty' => '0',
			$fieldName . '_delta' => '-42',
			$fieldName . '_price' => '12.75',
			$fieldName . '_publish_date' => '2026-06-15',
			$fieldName . '_event_at' => '2026-06-15 14:30',
			$fieldName . '_featured' => '1',
			$fieldName . '_active' => '1',
			$fieldName . '_flags' => ['a', 'c'],
			$fieldName . '_tags' => ['php', 'pw'],
			$fieldName . '_tier' => 'pro',
			$fieldName . '_related_many' => [(string) $refPageA->id, (string) $refPageB->id],
			$fieldName . '_related_single_false' => '',
			$fieldName . '_related_single_null' => '',
		];

		if ($hasTr) {
			$postData[$fieldName . '_headline__' . $trLang->id] = 'Turkce Baslik';
			$postData[$fieldName . '_seo_meta_title__' . $trLang->id] = 'Turkce SEO';
		}

		$inputfield->processInput(new WireInputData($postData));
		expect($inputfield->getErrors(true))->toBe([]);

		$targetPage->of(false);
		$targetPage->setAndSave($fieldName, $inputfield->attr('value'));

		// Reload from DB and verify every native type & formatted output
		$pages->uncacheAll();
		$reloaded = $pages->get($targetPage->id);
		$reloaded->of(true);

		/** @var MystiqueValue $val */
		$val = $reloaded->get($fieldName);
		expect($val)->toBeInstanceOf(MystiqueValue::class)
			->and($val->get('seo_meta_title'))->toBe('SEO Default &lt;Tag&gt;')
			->and($val->get('seo_meta_index'))->toBe(1)
			->and($val->get('qty'))->toBe(0)
			->and($val->get('delta'))->toBe(-42)
			->and($val->get('price'))->toBe(12.75)
			->and($val->get('publish_date'))->toBe('15.06.2026')
			->and($val->get('event_at'))->toBe('2026-06-15 14:30')
			->and($val->get('featured'))->toBe(1)
			->and($val->get('active'))->toBe(1)
			->and($val->get('flags'))->toBe(['a', 'c'])
			->and($val->get('tags'))->toBe(['php', 'pw'])
			->and($val->get('tier'))->toBe('pro');

		$many = $val->get('related_many');
		expect($many)->toBeInstanceOf(PageArray::class)
			->and($many->count())->toBe(2)
			->and($val->get('related_single_false'))->toBeFalse()
			->and($val->get('related_single_null'))->toBeInstanceOf(NullPage::class);

		// Multi-language values + fallback + multi-language MystiqueQueryEngine selector
		if ($hasTr) {
			expect($val->getLanguageValue('headline', $trLang))->toBe('Turkce Baslik')
				->and($val->getLanguageValue('summary', $trLang))->toBe('Default Summary');

			$user->language = $trLang;
			$trMatches = $pages->find("template={$templateName}, {$fieldName}.headline*=Turkce, include=all, limit=10");
			expect($trMatches->has($reloaded))->toBeTrue();

			// Fallback to default language when secondary language value is empty
			$fallbackMatches = $pages->find("template={$templateName}, {$fieldName}.summary%=Default Summary, include=all, limit=10");
			expect($fallbackMatches->has($reloaded))->toBeTrue();
		}
	} finally {
		if ($originalUserLang instanceof Language) {
			$user->language = $originalUserLang;
		}
		if ($originalUser->id > 0) {
			$pw->users->setCurrentUser($originalUser);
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
		if (is_file($fieldsetFile)) {
			@unlink($fieldsetFile);
		}
		if (!$wasInstalled && $modules->isInstalled('Mystique')) {
			$modules->uninstall('Mystique');
		}
	}
});

test('Static schema cache accelerates 100-page bulk wakeup and invalidates immediately on filemtime edit', function (): void {
	$pw = wire();
	$modules = $pw->modules;
	$fields = $pw->fields;
	$templates = $pw->templates;
	$fieldgroups = $pw->fieldgroups;
	$pages = $pw->pages;

	$wasInstalled = $modules->isInstalled('Mystique');
	$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
	$fieldName = 'mystique_perf_' . $suffix;
	$templateName = 'mystique_pt_' . $suffix;
	$configDir = rtrim((string) $pw->config->paths->templates, '/') . '/configs/';
	$resourceName = 'perf_' . $suffix;
	$resourceFile = $configDir . 'Mystique.' . $resourceName . '.php';

	$createdPages = [];
	$createdTemplate = null;
	$createdFieldgroup = null;
	$createdField = null;

	try {
		if (!$wasInstalled) {
			$modules->refresh();
			$modules->install('Mystique');
		}

		$pw->files->mkdir($configDir, true);
		$pw->files->filePutContents(
			$resourceFile,
			"<?php\ndeclare(strict_types=1);\nreturn [\n"
			. "\t'title' => 'Perf Schema V1',\n"
			. "\t'fields' => [\n"
			. "\t\t'heading' => ['label' => 'Heading', 'type' => 'text', 'value' => 'Default V1'],\n"
			. "\t\t'rank' => ['label' => 'Rank', 'type' => 'integer', 'value' => 0],\n"
			. "\t],\n"
			. "];\n"
		);

		/** @var FieldtypeMystique $fieldtype */
		$fieldtype = $modules->get('FieldtypeMystique');
		$fieldtype->clearCache();

		$field = $fields->makeItem(['type' => 'FieldtypeMystique', 'id' => 0, 'flags' => 0]);
		$field->name = $fieldName;
		$field->label = 'Perf Field';
		$field->set('useJson', false);
		$field->set('resource', 'templates.' . $resourceName);
		$field->save();
		$createdField = $fields->get($fieldName);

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

		// Seed 100 pages
		for ($i = 1; $i <= 100; $i++) {
			$p = $pages->new([
				'template' => $tpl,
				'parent' => $pages->get(1),
				'title' => "Perf Item {$i} {$suffix}",
				'name' => "perf-item-{$i}-{$suffix}",
			]);
			$p->of(false);
			$p->setAndSave($fieldName, ['heading' => "Item {$i}", 'rank' => $i]);
			$createdPages[] = $p;
		}

		// Measure 100-page uncached wakeup + read
		$pages->uncacheAll();
		$startedAt = hrtime(true);
		$found = $pages->find("template={$templateName}, include=all, sort=id, limit=100");
		$sumRanks = 0;
		foreach ($found as $item) {
			/** @var MystiqueValue $mv */
			$mv = $item->get($fieldName);
			$sumRanks += (int) $mv->get('rank');
		}
		$elapsedMs = (hrtime(true) - $startedAt) / 1_000_000;

		expect($found->count())->toBe(100)
			->and($sumRanks)->toBe(5050)
			->and($elapsedMs)->toBeLessThan(1500.0);

		// Verify filemtime change invalidates cache immediately
		$pw->files->filePutContents(
			$resourceFile,
			"<?php\ndeclare(strict_types=1);\nreturn [\n"
			. "\t'title' => 'Perf Schema V2',\n"
			. "\t'fields' => [\n"
			. "\t\t'heading' => ['label' => 'Heading', 'type' => 'text', 'value' => 'Default V2'],\n"
			. "\t\t'rank' => ['label' => 'Rank', 'type' => 'integer', 'value' => 0],\n"
			. "\t\t'subtitle' => ['label' => 'Subtitle', 'type' => 'text', 'value' => 'Added V2'],\n"
			. "\t],\n"
			. "];\n"
		);
		touch($resourceFile, time() + 5);

		$reloadedResource = $fieldtype->resolveFieldResource($createdField);
		expect($reloadedResource['title'])->toBe('Perf Schema V2')
			->and($reloadedResource['fields'])->toHaveKey('subtitle');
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
		if ($createdField instanceof Field && $createdField->id > 0) {
			$fields->delete($createdField);
		}
		if (is_file($resourceFile)) {
			@unlink($resourceFile);
		}
		if (!$wasInstalled && $modules->isInstalled('Mystique')) {
			$modules->uninstall('Mystique');
		}
	}
});
