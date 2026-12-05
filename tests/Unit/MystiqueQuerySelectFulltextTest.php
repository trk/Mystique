<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\DatabaseQuerySelect;
use ProcessWire\WireException;
use Totoglu\Mystique\MystiqueQuerySelectFulltext;

use function ProcessWire\wire;

test('MystiqueQuerySelectFulltext generates parameterized JSON_EXTRACT SQL with LIKE fallbacks', function (): void {
	/** @var DatabaseQuerySelect $query */
	$query = wire()->wire(new DatabaseQuerySelect());
	/** @var MystiqueQuerySelectFulltext $matcher */
	$matcher = wire()->wire(new MystiqueQuerySelectFulltext($query));

	$matcher->match('field_my_mystique', 'seo-title', '=', 'Hello');
	$sql = $query->getQuery();

	expect($sql)->toContain("JSON_UNQUOTE(JSON_EXTRACT(`field_my_mystique`.`data`, '$.\"seo-title\"'))=")
		->and($query->bindValues)->toContain('Hello');

	/** @var DatabaseQuerySelect $likeQuery */
	$likeQuery = wire()->wire(new DatabaseQuerySelect());
	/** @var MystiqueQuerySelectFulltext $likeMatcher */
	$likeMatcher = wire()->wire(new MystiqueQuerySelectFulltext($likeQuery));
	$likeMatcher->match('field_my_mystique', 'summary', '*=', 'dynamic');

	expect($likeQuery->getQuery())->toContain('LIKE')
		->and($likeQuery->getQuery())->not->toContain('MATCH(');

	/** @var DatabaseQuerySelect $startQuery */
	$startQuery = wire()->wire(new DatabaseQuerySelect());
	/** @var MystiqueQuerySelectFulltext $startMatcher */
	$startMatcher = wire()->wire(new MystiqueQuerySelectFulltext($startQuery));
	$startMatcher->match('field_my_mystique', 'headline', '^=', 'Intro');

	expect($startQuery->getQuery())->toContain('LIKE')
		->and($startQuery->getQuery())->not->toContain('MATCH(');

	/** @var DatabaseQuerySelect $topLevelQuery */
	$topLevelQuery = wire()->wire(new DatabaseQuerySelect());
	/** @var MystiqueQuerySelectFulltext $topLevelMatcher */
	$topLevelMatcher = wire()->wire(new MystiqueQuerySelectFulltext($topLevelQuery));
	$topLevelMatcher->match('field_my_mystique', 'data', '%=', 'anything');

	expect($topLevelQuery->getQuery())->toContain('`field_my_mystique`.`data` LIKE')
		->and($topLevelQuery->getQuery())->not->toContain('JSON_EXTRACT');
});

test('MystiqueQuerySelectFulltext rejects invalid or SQL-injection subfield names', function (): void {
	$maliciousNames = [
		"title') OR 1=1--",
		'title" OR "1"="1',
		'a.b',
		'../secret',
		'field name',
	];

	foreach ($maliciousNames as $badSubfield) {
		/** @var DatabaseQuerySelect $query */
		$query = wire()->wire(new DatabaseQuerySelect());
		/** @var MystiqueQuerySelectFulltext $matcher */
		$matcher = wire()->wire(new MystiqueQuerySelectFulltext($query));

		expect(static fn() => $matcher->match('field_my_mystique', $badSubfield, '=', 'x'))
			->toThrow(WireException::class);
	}
});
