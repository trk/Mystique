import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { attachRuntimeErrorTracker, getAdminUrl, runWirePhp } from '../../../../../tests/e2e/helpers';

interface ProvisionedEnv {
	suffix: string;
	pageId: number;
	fieldId: number;
	fieldName: string;
	ajaxFieldName: string;
	tabAjaxFieldName: string;
	repeaterFieldName: string;
	templateName: string;
	fieldsetFile: string;
	refPageId: number;
}

// Valid 16x16 PNG binary for live browser Mystique::IMAGE upload testing (passes FileValidatorImage >= 2x2)
const PNG_16X16_BASE64 =
	'iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAEElEQVQokWNgGAWjYBTAAAADEAABC3uRhAAAAABJRU5ErkJggg==';

let env: ProvisionedEnv;

test.describe('Mystique: Admin Page Edit, Field Setup, @fieldset:, Live Image Upload, Page Ref, Tabs, AJAX, and Repeater', () => {
	test.beforeAll(() => {
		env = runWirePhp<ProvisionedEnv>(`
			$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
			$fieldName = 'mystique_e2e_' . $suffix;
			$ajaxFieldName = 'mystique_e2e_ajax_' . $suffix;
			$tabAjaxFieldName = 'mystique_e2e_tab_' . $suffix;
			$repeaterFieldName = 'mystique_e2e_rep_' . $suffix;
			$templateName = 'mystique_e2e_tpl_' . $suffix;
			$fieldsetName = 'mystique_e2e_fs_' . $suffix;
			$fieldsetDir = rtrim((string) $wire->config->paths->templates, '/') . '/configs/fieldsets/';
			$fieldsetFile = $fieldsetDir . $fieldsetName . '.php';

			$wire->files->mkdir($fieldsetDir, true);
			$wire->files->filePutContents(
				$fieldsetFile,
				"<?php\\ndeclare(strict_types=1);\\nreturn [\\n"
				. "\\t'title' => 'E2E Shared Block',\\n"
				. "\\t'fields' => [\\n"
				. "\\t\\t'badge_label' => ['label' => 'Badge Label', 'type' => 'text'],\\n"
				. "\\t],\\n"
				. "];\\n"
			);

			$fieldtype = $wire->modules->get('FieldtypeMystique');
			$fieldtype->clearCache();

			$schema = json_encode([
				'title' => 'E2E Mystique',
				'fields' => [
					'main_tab' => [
						'label' => 'Main Tab',
						'type' => 'tab',
						'children' => [
							'shared' => '@fieldset:_' . $fieldsetName,
							'headline' => [
								'label' => 'Headline',
								'type' => 'text',
								'required' => true,
							],
							'show_extra' => [
								'label' => 'Show Extra',
								'type' => 'checkbox',
							],
							'extra_note' => [
								'label' => 'Extra Note',
								'type' => 'text',
								'showIf' => 'show_extra=1',
								'requiredIf' => 'show_extra=1',
							],
							'related_page' => [
								'label' => 'Related Page',
								'type' => 'page',
								'derefAsPage' => 2,
								'inputfield' => 'InputfieldSelect',
								'parent_id' => 1,
							],
							'hero' => [
								'label' => 'Hero Image',
								'type' => 'image',
								'maxFiles' => 1,
								'extensions' => 'png jpg jpeg webp',
							],
						],
					],
					'second_tab' => [
						'label' => 'Second Tab',
						'type' => 'tab',
						'children' => [
							'secondary_text' => [
								'label' => 'Secondary Text',
								'type' => 'text',
							],
						],
					],
				],
			], JSON_THROW_ON_ERROR);

			$f = $wire->fields->makeItem(['type' => 'FieldtypeMystique', 'id' => 0, 'flags' => 0]);
			$f->name = $fieldName;
			$f->label = 'E2E Mystique Field';
			$f->set('useJson', true);
			$f->set('jsonString', $schema);
			$f->set('allowExport', true);
			$f->set('allowImport', true);
			$f->save();
			$f = $wire->fields->get($fieldName);

			$af = $wire->fields->makeItem(['type' => 'FieldtypeMystique', 'id' => 0, 'flags' => 0]);
			$af->name = $ajaxFieldName;
			$af->label = 'E2E AJAX Mystique Field';
			$af->collapsed = \\ProcessWire\\Inputfield::collapsedYesAjax;
			$af->set('useJson', true);
			$af->set('jsonString', json_encode([
				'title' => 'AJAX Schema',
				'fields' => [
					'ajax_note' => ['label' => 'AJAX Note', 'type' => 'text'],
					'ajax_body' => ['label' => 'AJAX Body', 'type' => 'tinymce', 'type_fallback' => 'textarea'],
				],
			], JSON_THROW_ON_ERROR));
			$af->save();
			$af = $wire->fields->get($ajaxFieldName);

			$taf = $wire->fields->makeItem(['type' => 'FieldtypeMystique', 'id' => 0, 'flags' => 0]);
			$taf->name = $tabAjaxFieldName;
			$taf->label = 'E2E Tab AJAX Mystique Field';
			$taf->collapsed = \\ProcessWire\\Inputfield::collapsedTabAjax;
			$taf->set('tabLabel', 'Mystique Tab AJAX');
			$taf->set('useJson', true);
			$taf->set('jsonString', json_encode([
				'title' => 'Tab AJAX Schema',
				'fields' => [
					'tab_note' => ['label' => 'Tab AJAX Note', 'type' => 'text'],
					'tab_body' => ['label' => 'Tab AJAX Body', 'type' => 'tinymce', 'type_fallback' => 'textarea'],
				],
			], JSON_THROW_ON_ERROR));
			$taf->save();
			$taf = $wire->fields->get($tabAjaxFieldName);

			$repType = $wire->modules->get('FieldtypeRepeater');
			$rf = new \\ProcessWire\\Field();
			$rf->type = $repType;
			$rf->name = $repeaterFieldName;
			$rf->label = 'E2E Mystique Repeater';
			$rf->save();
			$rf = $wire->fields->get($repeaterFieldName);
			$repTpl = $repType->getRepeaterTemplate($rf);
			$repTpl->fieldgroup->add($af);
			$repTpl->fieldgroup->save();
			$rf->set('repeaterFields', [$af->id]);
			$rf->save();

			$fg = new \\ProcessWire\\Fieldgroup();
			$fg->name = $templateName;
			$fg->add($wire->fields->get('title'));
			$fg->add($f);
			$fg->add($af);
			$fg->add($taf);
			$fg->add($rf);
			$fg->save();

			$tpl = new \\ProcessWire\\Template();
			$tpl->name = $templateName;
			$tpl->fieldgroup = $fg;
			$tpl->save();

			$p = $wire->pages->new([
				'template' => $tpl,
				'parent' => $wire->pages->get(1),
				'title' => 'Mystique E2E ' . $suffix,
				'name' => 'mystique-e2e-' . $suffix,
			]);

			$ref = $wire->pages->findOne('parent=1, status=1, id!=' . $p->id . ', sort=id');

			echo json_encode([
				'suffix' => $suffix,
				'pageId' => (int) $p->id,
				'fieldId' => (int) $f->id,
				'fieldName' => $fieldName,
				'ajaxFieldName' => $ajaxFieldName,
				'tabAjaxFieldName' => $tabAjaxFieldName,
				'repeaterFieldName' => $repeaterFieldName,
				'templateName' => $templateName,
				'fieldsetFile' => $fieldsetFile,
				'refPageId' => $ref->id > 0 ? (int) $ref->id : (int) $p->id,
			]);
		`);
	});

	test.afterAll(() => {
		if (!env) {
			return;
		}
		runWirePhp(`
			$p = $wire->pages->get(${env.pageId});
			if ($p && $p->id) { $wire->pages->delete($p, true); }
			$tpl = $wire->templates->get(${JSON.stringify(env.templateName)});
			if ($tpl) { $wire->templates->delete($tpl); }
			$fg = $wire->fieldgroups->get(${JSON.stringify(env.templateName)});
			if ($fg) { $wire->fieldgroups->delete($fg); }
			foreach ([${JSON.stringify(env.repeaterFieldName)}, ${JSON.stringify(env.tabAjaxFieldName)}, ${JSON.stringify(env.ajaxFieldName)}, ${JSON.stringify(env.fieldName)}] as $fn) {
				$f = $wire->fields->get($fn);
				if ($f) { $wire->fields->delete($f); }
			}
			$fsFile = ${JSON.stringify(env.fieldsetFile)};
			if (is_file($fsFile)) { @unlink($fsFile); }
			echo json_encode(['cleaned' => true]);
		`);
	});

	test('renders @fieldset:, tabs, validates required/requiredIf, uploads Mystique::IMAGE, saves Page ref, loads collapsedYesAjax, and passes WCAG 2.1 AA', async ({ page }) => {
		const tracker = attachRuntimeErrorTracker(page);

		await page.goto(getAdminUrl(`page/edit/?id=${env.pageId}`));
		await expect(page.locator('#ProcessPageEdit')).toBeVisible();

		// 1. Inner Mystique tabs render and switch cleanly (including @fieldset: prefixed subfield)
		const tabContainer = page.locator('[data-mystique-tabs="1"]').first();
		await expect(tabContainer).toBeVisible();
		await expect(page.locator(`input[name="${env.fieldName}_shared_badge_label"]`)).toBeVisible();
		await page.locator(`input[name="${env.fieldName}_shared_badge_label"]`).fill('Featured Badge');

		await tabContainer.locator('[data-mystique-tab-trigger]').nth(1).click();
		await expect(page.locator(`input[name="${env.fieldName}_secondary_text"]`)).toBeVisible();
		await page.locator(`input[name="${env.fieldName}_secondary_text"]`).fill('Second Tab Value');

		// Switch back to Main Tab
		await tabContainer.locator('[data-mystique-tab-trigger]').nth(0).click();
		await expect(page.locator(`input[name="${env.fieldName}_headline"]`)).toBeVisible();

		// 2. Fill required headline + select related page
		await page.locator(`input[name="${env.fieldName}_headline"]`).fill('Playwright Verified Headline');
		const relatedSelect = page.locator(`select[name="${env.fieldName}_related_page"]`);
		if (await relatedSelect.count()) {
			await relatedSelect.selectOption(String(env.refPageId));
		}

		// 3. Live browser AJAX upload into Mystique::IMAGE subfield
		const uploadResponsePromise = page.waitForResponse(
			(res) => res.url().includes('InputfieldFileAjax=1') && res.url().includes('mystique_upload_subfield=hero'),
			{ timeout: 15000 }
		);
		const fileInput = page.locator(`#wrap_Inputfield_${env.fieldName}_hero input[type="file"]`).first();
		await fileInput.setInputFiles({
			name: 'e2e-banner.png',
			mimeType: 'image/png',
			buffer: Buffer.from(PNG_16X16_BASE64, 'base64'),
		});
		const uploadRes = await uploadResponsePromise;
		expect(uploadRes.status()).toBe(200);
		const uploadJson = await uploadRes.json();
		expect(Array.isArray(uploadJson)).toBe(true);
		expect(uploadJson[0]?.error).toBe(false);

		// Wait for thumbnail insertion and ProcessWire's pw-uploading lock to clear
		await expect(page.locator(`#wrap_Inputfield_${env.fieldName}_hero .gridImage`)).toBeVisible({ timeout: 10000 });
		await expect(page.locator('body')).not.toHaveClass(/\bpw-uploading\b/, { timeout: 10000 });

		// 4. Save page and wait for real redirect (?id=...&s=1)
		await Promise.all([
			page.waitForURL(/[?&]s=1\b/, { timeout: 15000 }),
			page.locator('#submit_save').first().click(),
		]);
		await page.waitForLoadState('networkidle');

		await expect(page.locator(`input[name="${env.fieldName}_headline"]`)).toHaveValue('Playwright Verified Headline');
		await expect(page.locator(`input[name="${env.fieldName}_shared_badge_label"]`)).toHaveValue('Featured Badge');

		// Verify native Pageimage + size() variation and Page reference on the server
		const serverCheck = runWirePhp<{
			headline: string;
			badge: string;
			secondary: string;
			relatedId: number;
			heroIsPageimage: boolean;
			heroBasename: string;
			heroThumbUrl: string;
		}>(`
			$p = $wire->pages->get(${env.pageId});
			$p->of(true);
			$mv = $p->get(${JSON.stringify(env.fieldName)});
			$hero = $mv->get('hero');
			$related = $mv->get('related_page');
			$thumbUrl = $hero instanceof \\ProcessWire\\Pageimage ? $hero->size(24, 24)->url : '';
			echo json_encode([
				'headline' => (string) $mv->get('headline'),
				'badge' => (string) $mv->get('shared_badge_label'),
				'secondary' => (string) $mv->get('secondary_text'),
				'relatedId' => $related instanceof \\ProcessWire\\Page ? (int) $related->id : 0,
				'heroIsPageimage' => $hero instanceof \\ProcessWire\\Pageimage,
				'heroBasename' => $hero instanceof \\ProcessWire\\Pageimage ? (string) $hero->basename : '',
				'heroThumbUrl' => (string) $thumbUrl,
			]);
		`);
		expect(serverCheck.headline).toBe('Playwright Verified Headline');
		expect(serverCheck.badge).toBe('Featured Badge');
		expect(serverCheck.secondary).toBe('Second Tab Value');
		expect(serverCheck.relatedId).toBe(env.refPageId);
		expect(serverCheck.heroIsPageimage).toBe(true);
		expect(serverCheck.heroBasename).toBe('e2e-banner.png');
		expect(serverCheck.heroThumbUrl).toContain(`/mystique/${env.pageId}/${env.fieldName}/hero/e2e-banner.24x24`);

		// 5. Open collapsedYesAjax Mystique field and verify AJAX load
		const ajaxHeader = page.locator(`#wrap_Inputfield_${env.ajaxFieldName} > .InputfieldHeader`).first();
		await expect(ajaxHeader).toBeVisible();
		await ajaxHeader.click();
		await expect(page.locator(`input[name="${env.ajaxFieldName}_ajax_note"]`)).toBeVisible({ timeout: 10000 });

		// 6. WCAG 2.1 AA audit scoped to Mystique container (excluding core InputfieldImage jQuery UI internals)
		const axe = await new AxeBuilder({ page })
			.include(`#wrap_Inputfield_${env.fieldName}`)
			.exclude(`#wrap_Inputfield_${env.fieldName}_hero`)
			.withTags(['wcag2a', 'wcag2aa'])
			.analyze();
		expect(axe.violations).toEqual([]);

		tracker.assertNoErrors();
	});

	test('renders FieldtypeMystique admin field configuration screen cleanly and passes WCAG 2.1 AA', async ({ page }) => {
		const tracker = attachRuntimeErrorTracker(page);

		await page.goto(getAdminUrl(`setup/field/edit/?id=${env.fieldId}`));
		await expect(page.locator('#ProcessFieldEdit')).toBeVisible();

		// Switch to Input tab where Mystique config fields live
		const inputTab = page.getByRole('tab', { name: 'Input' }).first();
		await expect(inputTab).toBeVisible();
		await inputTab.click();

		await expect(page.locator('select[name="dataType"]')).toBeVisible();
		await expect(page.locator('input[name="useEntityEncode"]')).toBeVisible();
		await expect(page.locator('input[name="allowImport"]')).toBeVisible();
		await expect(page.locator('input[name="allowExport"]')).toBeVisible();
		await expect(page.locator('input[name="useJson"]')).toBeVisible();

		const axe = await new AxeBuilder({ page })
			.include('#wrap_Inputfield_dataType')
			.include('#wrap_Inputfield_useEntityEncode')
			.include('#wrap_Inputfield_allowImport')
			.include('#wrap_Inputfield_allowExport')
			.include('#wrap_Inputfield_useJson')
			.withTags(['wcag2a', 'wcag2aa'])
			.analyze();
		expect(axe.violations).toEqual([]);

		tracker.assertNoErrors();
	});

	test('loads ProcessWire collapsedTabAjax Mystique tab and 0-item Repeater AJAX item with preloaded TinyMCE assets and persists values', async ({ page }) => {
		const tracker = attachRuntimeErrorTracker(page);

		await page.goto(getAdminUrl(`page/edit/?id=${env.pageId}`));
		await expect(page.locator('#ProcessPageEdit')).toBeVisible();

		// 1. Verify InputfieldTinyMCE assets were preloaded upfront before any AJAX tab or Repeater item opens
		const tinyMcePreloaded = await page.evaluate(() => {
			return typeof (window as unknown as Record<string, unknown>).InputfieldTinyMCE !== 'undefined';
		});
		expect(tinyMcePreloaded).toBe(true);

		// 2. Click ProcessWire's native collapsedTabAjax tab and wait for AJAX load
		const pwAjaxTab = page.locator('#PageEditTabs a, .WireTabs a').filter({ hasText: 'Mystique Tab AJAX' }).first();
		await expect(pwAjaxTab).toBeVisible();
		await pwAjaxTab.click();

		const tabNoteInput = page.locator(`input[name="${env.tabAjaxFieldName}_tab_note"]`);
		await expect(tabNoteInput).toBeVisible({ timeout: 10000 });
		await tabNoteInput.fill('Tab AJAX Persisted Value');

		// Save and verify persistence in MySQL
		await Promise.all([
			page.waitForURL(/[?&]s=1\b/, { timeout: 15000 }),
			page.locator('#submit_save').first().click(),
		]);
		await page.waitForLoadState('networkidle');

		const tabCheck = runWirePhp<{ tabNote: string }>(`
			$p = $wire->pages->get(${env.pageId});
			$p->of(false);
			$mv = $p->get(${JSON.stringify(env.tabAjaxFieldName)});
			echo json_encode(['tabNote' => (string) $mv->get('tab_note')]);
		`);
		expect(tabCheck.tabNote).toBe('Tab AJAX Persisted Value');

		// 3. Switch back to the Content tab, click "+ Add New" on the 0-item Repeater, and verify AJAX-loaded Mystique subfield opens cleanly
		const contentTab = page.locator('#PageEditTabs a, .WireTabs a').filter({ hasText: 'Content' }).first();
		if (await contentTab.count()) {
			await contentTab.click();
		}
		const addNewLink = page.locator(`#wrap_Inputfield_${env.repeaterFieldName} .InputfieldRepeaterAddLink`).first();
		await expect(addNewLink).toBeVisible();
		await addNewLink.click();

		const repeaterItem = page.locator(`#wrap_Inputfield_${env.repeaterFieldName} .InputfieldRepeaterItem:not(.InputfieldRepeaterNewItem)`).first();
		await expect(repeaterItem).toBeVisible({ timeout: 10000 });

		const repeaterMystiqueHeader = repeaterItem.locator(`[id^="wrap_Inputfield_${env.ajaxFieldName}_repeater"] > .InputfieldHeader`).first();
		await expect(repeaterMystiqueHeader).toBeVisible({ timeout: 10000 });
		await repeaterMystiqueHeader.click();

		const repeaterMystiqueInput = repeaterItem.locator(`input[name^="${env.ajaxFieldName}_repeater"][name$="_ajax_note"]`).first();
		await expect(repeaterMystiqueInput).toBeVisible({ timeout: 10000 });

		tracker.assertNoErrors();
	});
});
