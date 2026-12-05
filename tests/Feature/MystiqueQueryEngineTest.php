<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\DatabaseQuerySelect;
use ProcessWire\Field;
use ProcessWire\Fieldgroup;
use ProcessWire\FieldtypeMystique;
use ProcessWire\Page;
use ProcessWire\Template;
use ProcessWire\WireException;
use Totoglu\Mystique\Query\MystiqueQueryEngine;

use function ProcessWire\wire;

test('MystiqueQueryEngine executes type-aware numeric, date, multi-select, page, !=, empty, fulltext, and LIKE selectors accurately', function (): void {
	$pw = wire();
	$modules = $pw->modules;
	$fields = $pw->fields;
	$templates = $pw->templates;
	$fieldgroups = $pw->fieldgroups;
	$pages = $pw->pages;

	$wasInstalled = $modules->isInstalled('Mystique');
	$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
	$fieldName = 'mystique_q_' . $suffix;
	$templateName = 'mystique_qtpl_' . $suffix;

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
		$field->label = 'Query Test';
		$field->set('useJson', true);
		$field->set('jsonString', json_encode([
			'title' => 'Query Schema',
			'fields' => [
				'title' => ['label' => 'Title', 'type' => 'text', 'useLanguages' => true],
				'price' => ['label' => 'Price', 'type' => 'integer'],
				'rating' => ['label' => 'Rating', 'type' => 'float'],
				'event_date' => ['label' => 'Date', 'type' => 'datetime'],
				'status' => [
					'label' => 'Status',
					'type' => 'select',
					'options' => ['draft' => 'Draft', 'published' => 'Published', 'archived' => 'Archived'],
				],
				'tags' => [
					'label' => 'Tags',
					'type' => 'checkboxes',
					'options' => ['alpha' => 'Alpha', 'beta' => 'Beta', 'gamma' => 'Gamma'],
				],
				'related' => [
					'label' => 'Related',
					'type' => 'page',
					'set' => ['derefAsPage' => 0],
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

		// Page 1: price=25, rating=4.5, status=published, tags=[alpha, beta], related=[1]
		$p1 = $pages->new([
			'template' => $tpl,
			'parent' => $pages->get(1),
			'title' => 'Item One ' . $suffix,
			'name' => 'item-one-' . $suffix,
		]);
		$createdPages[] = $p1;
		$p1->of(false);
		$p1->setAndSave($fieldName, [
			'title' => 'Dynamic ProcessWire Guide',
			'price' => 25,
			'rating' => 4.5,
			'event_date' => '2026-03-10',
			'status' => 'published',
			'tags' => ['alpha', 'beta'],
			'related' => [1],
		]);

		// Page 2: price=120, rating=3.2, status=draft, tags=[gamma], related=[]
		$p2 = $pages->new([
			'template' => $tpl,
			'parent' => $pages->get(1),
			'title' => 'Item Two ' . $suffix,
			'name' => 'item-two-' . $suffix,
		]);
		$createdPages[] = $p2;
		$p2->of(false);
		$p2->setAndSave($fieldName, [
			'title' => 'Static Archive Entry',
			'price' => 120,
			'rating' => 3.2,
			'event_date' => '2026-06-20',
			'status' => 'draft',
			'tags' => ['gamma'],
			'related' => [],
		]);

		// Page 3: empty Mystique field (tests != and empty='' LEFT JOIN semantics!)
		$p3 = $pages->new([
			'template' => $tpl,
			'parent' => $pages->get(1),
			'title' => 'Item Three ' . $suffix,
			'name' => 'item-three-' . $suffix,
		]);
		$createdPages[] = $p3;

		// Numeric comparison: price>=100 must return ONLY p2 (120 > 100, NOT string-compared 25 > 100!)
		$expensive = $pages->find("template={$templateName}, {$fieldName}.price>=100, include=all, limit=10");
		expect($expensive->count())->toBe(1)
			->and($expensive->first()->id)->toBe($p2->id);

		// Float comparison: rating>4.0 returns ONLY p1
		$highRated = $pages->find("template={$templateName}, {$fieldName}.rating>4.0, include=all, limit=10");
		expect($highRated->count())->toBe(1)
			->and($highRated->first()->id)->toBe($p1->id);

		// ISO-8601 date range: event_date>=2026-05-01 returns ONLY p2
		$later = $pages->find("template={$templateName}, {$fieldName}.event_date>=2026-05-01, include=all, limit=10");
		expect($later->count())->toBe(1)
			->and($later->first()->id)->toBe($p2->id);

		// Multi-value array JSON_CONTAINS: tags=beta returns ONLY p1
		$beta = $pages->find("template={$templateName}, {$fieldName}.tags=beta, include=all, limit=10");
		expect($beta->count())->toBe(1)
			->and($beta->first()->id)->toBe($p1->id);

		// Page reference by ID: related=1 returns ONLY p1
		$rel = $pages->find("template={$templateName}, {$fieldName}.related=1, include=all, limit=10");
		expect($rel->count())->toBe(1)
			->and($rel->first()->id)->toBe($p1->id);

		// != includes pages where Mystique row/key is missing (p2 + p3 != published)
		$notPublished = $pages->find("template={$templateName}, {$fieldName}.status!=published, include=all, limit=10");
		expect($notPublished->count())->toBe(2)
			->and($notPublished->has($p1))->toBeFalse()
			->and($notPublished->has($p2))->toBeTrue()
			->and($notPublished->has($p3))->toBeTrue();

		// Empty check: title="" returns p3
		$emptyTitle = $pages->find("template={$templateName}, {$fieldName}.title='', include=all, limit=10");
		expect($emptyTitle->count())->toBe(1)
			->and($emptyTitle->first()->id)->toBe($p3->id);

		// Fulltext *= and all-words ~= and prefix ^=
		$phrase = $pages->find("template={$templateName}, {$fieldName}.title*=ProcessWire, include=all, limit=10");
		expect($phrase->count())->toBe(1)
			->and($phrase->first()->id)->toBe($p1->id);

		$words = $pages->find("template={$templateName}, {$fieldName}.title~=Dynamic Guide, include=all, limit=10");
		expect($words->count())->toBe(1)
			->and($words->first()->id)->toBe($p1->id);

		$prefix = $pages->find("template={$templateName}, {$fieldName}.title^=Static, include=all, limit=10");
		expect($prefix->count())->toBe(1)
			->and($prefix->first()->id)->toBe($p2->id);

		// SQL injection subfield name rejected directly by MystiqueQueryEngine
		/** @var DatabaseQuerySelect $badQuery */
		$badQuery = $pw->wire(new DatabaseQuerySelect());
		/** @var MystiqueQueryEngine $engine */
		$engine = $pw->wire(new MystiqueQueryEngine($createdField, $fieldtype));
		expect(static fn() => $engine->getMatchQuery($badQuery, $createdField->getTable(), "bad'sub", '=', '1'))
			->toThrow(WireException::class);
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
