<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\Field;
use ProcessWire\Language;
use ProcessWire\Languages;
use ProcessWire\NullPage;
use ProcessWire\Page;
use ProcessWire\PageArray;
use Totoglu\Mystique\MystiqueValue;

use function ProcessWire\wire;

test('MystiqueValue constructs from array or JSON string, preserves zero values, and exposes rich helpers', function (): void {
	/** @var MystiqueValue $fromArray */
	$fromArray = wire()->wire(new MystiqueValue([
		'title' => 'Hello',
		'count' => '0',
		'zero_int' => 0,
		'status' => 'published',
		'empty_str' => '',
	], [
		'inputFields' => ['title', 'count', 'zero_int', 'status', 'empty_str'],
		'fieldLabels' => ['title' => 'Main Title', 'status' => 'Status'],
		'selectOptions' => ['status' => ['draft' => 'Draft', 'published' => 'Published']],
	]));

	expect($fromArray->get('title'))->toBe('Hello')
		->and($fromArray->get('count'))->toBe('0')
		->and($fromArray->get('zero_int'))->toBe(0)
		->and($fromArray->hasValue('title'))->toBeTrue()
		->and($fromArray->hasValue('empty_str'))->toBeFalse()
		->and($fromArray->hasValue('missing'))->toBeFalse()
		->and($fromArray->label('title'))->toBe('Main Title')
		->and($fromArray->label('status', 'published'))->toBe('Published')
		->and($fromArray->optionLabel('status', 'draft'))->toBe('Draft')
		->and($fromArray->optionLabels('status'))->toBe(['draft' => 'Draft', 'published' => 'Published'])
		->and($fromArray->toArray())->toBe($fromArray->getDataArray())
		->and(json_decode($fromArray->toJson(), true))->toBe($fromArray->getDataArray())
		->and((string) $fromArray)->toContain('title=Hello');

	/** @var MystiqueValue $fromJson */
	$fromJson = wire()->wire(new MystiqueValue('{"title":"From JSON","enabled":1}'));
	expect($fromJson->get('title'))->toBe('From JSON')
		->and($fromJson->get('enabled'))->toBe(1);

	/** @var MystiqueValue $invalidJson */
	$invalidJson = wire()->wire(new MystiqueValue('{invalid json'));
	expect($invalidJson->getDataArray())->toBe([]);
});

test('MystiqueValue respects useEntityEncode with output formatting while preserving HTML subfields and formatting datetimes', function (): void {
	$home = wire()->pages->get(1);
	$prevOf = $home->of();
	$home->of(true);

	try {
		/** @var Field $field */
		$field = wire()->wire(new Field());
		$field->set('useEntityEncode', true);

		/** @var MystiqueValue $value */
		$value = wire()->wire(new MystiqueValue([
			'plain' => '<script>alert(1)</script>',
			'rich' => '<p><strong>Safe HTML</strong></p>',
			'event_date' => '2026-05-15',
		], [
			'inputFields' => ['plain', 'rich', 'event_date'],
			'htmlFields' => ['rich'],
			'datetimeFields' => [
				'event_date' => ['useTime' => false, 'dateOutputFormat' => 'd.m.Y'],
			],
		]));
		$value->setPage($home)->setField($field);

		expect($value->get('plain'))->toBe('&lt;script&gt;alert(1)&lt;/script&gt;')
			->and($value->get('rich'))->toBe('<p><strong>Safe HTML</strong></p>')
			->and($value->get('event_date'))->toBe('15.05.2026');

		// When output formatting is off, raw values are returned
		$home->of(false);
		expect($value->get('plain'))->toBe('<script>alert(1)</script>')
			->and($value->get('event_date'))->toBe('2026-05-15');
	} finally {
		$home->of($prevOf);
	}
});

test('MystiqueValue resolves language values with fallback to default language', function (): void {
	/** @var Languages|null $languages */
	$languages = wire()->languages;
	expect($languages)->toBeInstanceOf(Languages::class);

	$secondary = null;
	foreach ($languages as $lang) {
		if ($lang instanceof Language && !$lang->isDefault()) {
			$secondary = $lang;
			break;
		}
	}

	expect($secondary)->toBeInstanceOf(Language::class);
	/** @var Language $secondary */

	/** @var MystiqueValue $value */
	$value = wire()->wire(new MystiqueValue([
		'title' => 'Default Title',
		'title' . $secondary->id => 'Translated Title',
		'summary' => 'Default Summary',
		'summary' . $secondary->id => '',
	], [
		'inputFields' => ['title', 'summary'],
		'languageFields' => ['title', 'summary'],
	]));

	expect($value->getLanguageValue('title', $languages->getDefault()))->toBe('Default Title')
		->and($value->getLanguageValue('title', $secondary))->toBe('Translated Title')
		->and($value->getLanguageValue('summary', $secondary))->toBe('Default Summary');
});

test('MystiqueValue hydrates page fields safely, supports pageFieldsAsPage alias, and rejects selector-injection payloads', function (): void {
	/** @var MystiqueValue $value */
	$value = wire()->wire(new MystiqueValue([
		'multi_pages' => [1, '1, include=all', 'invalid', -5, 0],
		'single_page_false' => '1, include=all',
		'single_page_null' => 'not-an-id',
		'single_page_valid' => 1,
	], [
		'inputFields' => ['multi_pages', 'single_page_false', 'single_page_null', 'single_page_valid'],
		'pageFields' => ['multi_pages', 'single_page_false', 'single_page_null', 'single_page_valid'],
		'pageFieldsAsPage' => [
			'multi_pages' => 0,
			'single_page_false' => 1,
			'single_page_null' => 2,
			'single_page_valid' => 1,
		],
	]));

	$multi = $value->get('multi_pages');
	expect($multi)->toBeInstanceOf(PageArray::class)
		->and($multi->count())->toBe(1)
		->and($multi->first()->id)->toBe(1);

	expect($value->get('single_page_false'))->toBeFalse()
		->and($value->get('single_page_null'))->toBeInstanceOf(NullPage::class)
		->and($value->get('single_page_valid'))->toBeInstanceOf(Page::class)
		->and($value->get('single_page_valid')->id)->toBe(1)
		->and($value->getPageFieldsAsPage())->toBe($value->pageFieldsAsPage());
});
