<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\Field;
use ProcessWire\Fieldgroup;
use ProcessWire\FieldtypeMystique;
use ProcessWire\Mystique;
use ProcessWire\Page;
use ProcessWire\Pagefile;
use ProcessWire\Pagefiles;
use ProcessWire\Pageimage;
use ProcessWire\Pageimages;
use ProcessWire\Template;
use ProcessWire\WireInputData;
use Totoglu\Mystique\Files\MystiqueFileAjaxHandler;
use Totoglu\Mystique\Files\MystiqueFilesManager;
use Totoglu\Mystique\MystiqueValue;

use function ProcessWire\wire;

test('HostPage Mystique::IMAGE and Mystique::FILE return native Pageimage/Pageimages and Pagefile/Pagefiles with variations, cloning, and delete cleanup', function (): void {
	$pw = wire();
	$modules = $pw->modules;
	$fields = $pw->fields;
	$templates = $pw->templates;
	$fieldgroups = $pw->fieldgroups;
	$pages = $pw->pages;

	$wasInstalled = $modules->isInstalled('Mystique');
	$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
	$fieldName = 'mystique_media_' . $suffix;
	$templateName = 'mystique_mtpl_' . $suffix;

	$createdPages = [];
	$createdTemplate = null;
	$createdFieldgroup = null;
	$createdField = null;

	try {
		if (!$wasInstalled) {
			$modules->refresh();
			$modules->install('Mystique');
		}

		/** @var FieldtypeMystique $fieldtype */
		$fieldtype = $modules->get('FieldtypeMystique');

		$field = $fields->makeItem(['type' => 'FieldtypeMystique', 'id' => 0, 'flags' => 0]);
		$field->name = $fieldName;
		$field->label = 'Media Test';
		$field->set('useJson', true);
		$field->set('jsonString', json_encode([
			'title' => 'Media Schema',
			'fields' => [
				'hero' => [
					'label' => 'Hero Image',
					'type' => Mystique::IMAGE,
					'maxFiles' => 1,
					'extensions' => 'png jpg jpeg webp',
				],
				'gallery' => [
					'label' => 'Gallery',
					'type' => Mystique::IMAGE,
					'maxFiles' => 0,
				],
				'brochure' => [
					'label' => 'Brochure',
					'type' => Mystique::FILE,
					'maxFiles' => 1,
					'extensions' => 'pdf txt',
				],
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

		$page = $pages->new([
			'template' => $tpl,
			'parent' => $pages->get(1),
			'title' => 'Media Page ' . $suffix,
			'name' => 'media-page-' . $suffix,
		]);
		$createdPages[] = $page;

		// Create a real 20x20 PNG image and a real PDF file inside isolated Mystique host directories
		$heroHost = MystiqueFilesManager::forTarget((int) $page->id, $fieldName, 'hero', $fieldtype);
		$heroDir = $heroHost->filesManager()->path();
		$pw->files->mkdir($heroDir, true);
		$heroPath = $heroDir . 'banner.png';
		$imgResource = imagecreatetruecolor(20, 20);
		expect($imgResource)->not->toBeFalse();
		imagepng($imgResource, $heroPath);

		$docHost = MystiqueFilesManager::forTarget((int) $page->id, $fieldName, 'brochure', $fieldtype);
		$docDir = $docHost->filesManager()->path();
		$pw->files->mkdir($docDir, true);
		$docPath = $docDir . 'spec.pdf';
		$pw->files->filePutContents($docPath, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");

		$page->of(false);
		$page->setAndSave($fieldName, [
			'hero' => [['name' => 'banner.png', 'description' => 'Hero Banner']],
			'brochure' => [['name' => 'spec.pdf', 'description' => 'Product Spec']],
		]);

		// Reload and verify native ProcessWire types with of(false) vs of(true)
		$pages->uncacheAll();
		$reloaded = $pages->get($page->id);

		// of(false): returns Pageimages and Pagefiles collections even when maxFiles=1
		$reloaded->of(false);
		/** @var MystiqueValue $unformatted */
		$unformatted = $reloaded->get($fieldName);
		expect($unformatted->get('hero'))->toBeInstanceOf(Pageimages::class)
			->and($unformatted->get('hero')->count())->toBe(1)
			->and($unformatted->get('brochure'))->toBeInstanceOf(Pagefiles::class)
			->and($unformatted->get('brochure')->count())->toBe(1);

		// of(true): maxFiles=1 returns single Pageimage and Pagefile; maxFiles=0 returns Pageimages
		$reloaded->of(true);
		/** @var MystiqueValue $formatted */
		$formatted = $reloaded->get($fieldName);
		$heroImg = $formatted->get('hero');
		$brochureFile = $formatted->get('brochure');
		expect($heroImg)->toBeInstanceOf(Pageimage::class)
			->and($heroImg->basename)->toBe('banner.png')
			->and($heroImg->description)->toBe('Hero Banner')
			->and($heroImg->url)->toContain('/mystique/' . $page->id . '/' . $fieldName . '/hero/banner.png')
			->and($brochureFile)->toBeInstanceOf(Pagefile::class)
			->and($brochureFile->basename)->toBe('spec.pdf')
			->and($formatted->get('gallery'))->toBeInstanceOf(Pageimages::class);

		// Native Pageimage::size() variation resolves cleanly under HostPage storage
		$thumb = $heroImg->size(10, 10);
		expect($thumb)->toBeInstanceOf(Pageimage::class)
			->and($thumb->url)->toContain('/mystique/' . $page->id . '/' . $fieldName . '/hero/banner.10x10');

		// Pages::cloned copies Mystique media files to cloned page's isolated directory
		$cloned = $pages->clone($reloaded);
		$createdPages[] = $cloned;
		$clonedHeroFile = MystiqueFilesManager::mystiqueRootPath($fieldtype) . $cloned->id . '/' . $fieldName . '/hero/banner.png';
		expect(is_file($clonedHeroFile))->toBeTrue();

		// Removing image from Mystique value cleans up file + variations on disk
		$reloaded->of(false);
		$reloaded->setAndSave($fieldName, ['hero' => []]);
		expect(is_file($heroPath))->toBeFalse();

		// Pages::deleted cleans up entire page media directory
		$clonedDir = MystiqueFilesManager::mystiqueRootPath($fieldtype) . $cloned->id . '/';
		$pages->delete($cloned, true);
		$createdPages = array_values(array_filter($createdPages, static fn(Page $p): bool => $p->id !== $cloned->id));
		expect(is_dir($clonedDir))->toBeFalse();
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
		if (!$wasInstalled) {
			foreach (['InputfieldMystique', 'FieldtypeMystique', 'Mystique'] as $modName) {
				if ($modules->isInstalled($modName)) {
					$modules->uninstall($modName);
				}
			}
		}
	}
});

test('MystiqueFileAjaxHandler enforces authentication, demo mode, and CSRF guards', function (): void {
	$pw = wire();
	$originalUser = $pw->user;
	$originalDemo = $pw->config->demo;

	try {
		/** @var MystiqueFileAjaxHandler $handler */
		$handler = $pw->wire(new MystiqueFileAjaxHandler());

		$getArr = ['mystique_upload_page' => '1', 'mystique_upload_field' => 'test', 'mystique_upload_subfield' => 'hero'];
		$postArr = [];
		$get = new WireInputData($getArr);
		$post = new WireInputData($postArr);

		// 1. Guest user -> 403
		$pw->users->setCurrentUser($pw->users->getGuestUser());
		$guestRes = $handler->handleUploadRequest($get, $post);
		expect($guestRes['status'])->toBe(403)
			->and($guestRes['payload'][0]['error'])->toBeTrue();

		// 2. Superuser in demo mode -> 403
		$super = $pw->users->get('roles=superuser, limit=1');
		if ($super->id > 0) {
			$pw->users->setCurrentUser($super);
			$pw->config->demo = true;
			$demoRes = $handler->handleUploadRequest($get, $post);
			expect($demoRes['status'])->toBe(403);

			// 3. Superuser without valid CSRF token -> 403
			$pw->config->demo = false;
			$csrfRes = $handler->handleUploadRequest($get, $post);
			expect($csrfRes['status'])->toBe(403);

			// 4. Logged-in superuser with valid CSRF targeting a page that does NOT own the field -> 404
			if ($pw->modules->isInstalled('FieldtypeMystique')) {
				$tokenName = $pw->session->CSRF->getTokenName();
				$tokenValue = $pw->session->CSRF->getTokenValue();
				$pw->input->post->set($tokenName, $tokenValue);

				$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
				$orphanFieldName = 'mystique_orphan_' . $suffix;
				$orphanField = $pw->fields->makeItem(['type' => 'FieldtypeMystique', 'id' => 0, 'flags' => 0]);
				$orphanField->name = $orphanFieldName;
				$orphanField->label = 'Orphan Field';
				$orphanField->set('useJson', true);
				$orphanField->set('jsonString', json_encode([
					'title' => 'Orphan',
					'fields' => ['hero' => ['label' => 'Hero', 'type' => Mystique::IMAGE, 'maxFiles' => 1]],
				], JSON_THROW_ON_ERROR));
				$orphanField->save();
				$savedOrphan = $pw->fields->get($orphanFieldName);

				try {
					$mismatchArr = [
						'mystique_upload_page' => '1',
						'mystique_upload_field' => $orphanFieldName,
						'mystique_upload_subfield' => 'hero',
					];
					$mismatchGet = new WireInputData($mismatchArr);
					$mismatchRes = $handler->handleUploadRequest($mismatchGet, $post);
					expect($mismatchRes['status'])->toBe(404);

					// 5. Repeater AJAX target resolution must resolve the repeater item page ID, not the parent page ID
					$resolver = new \ReflectionMethod($handler, 'resolveRepeaterAjaxTarget');
					$repeaterArr = [
						'id' => '1',
						'field' => $orphanFieldName . '_repeater9876_hero',
					];
					$repeaterGet = new WireInputData($repeaterArr);
					$resolvedTarget = $resolver->invoke($handler, $repeaterGet);
					expect($resolvedTarget)->toBeArray()
						->and($resolvedTarget['mystique_upload_page'])->toBe('9876')
						->and($resolvedTarget['mystique_upload_field'])->toBe($orphanFieldName)
						->and($resolvedTarget['mystique_upload_subfield'])->toBe('hero')
						->and($resolvedTarget['mystique_upload_prefix'])->toBe($orphanFieldName . '_repeater9876_');
				} finally {
					unset($pw->input->post[$tokenName]);
					if ($savedOrphan instanceof Field && $savedOrphan->id > 0) {
						$pw->fields->delete($savedOrphan);
					}
				}
			}
		}
	} finally {
		$pw->config->demo = $originalDemo;
		$pw->users->setCurrentUser($originalUser);
	}
});
