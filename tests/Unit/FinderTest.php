<?php // __(file-not-translatable)

declare(strict_types=1);

use Totoglu\Mystique\Finder;

test('expandBraces expands flat and nested brace expressions', function (): void {
	expect(Finder::expandBraces('foo/{a,b}/bar'))->toBe([
		'foo/a/bar',
		'foo/b/bar',
	]);

	expect(Finder::expandBraces('foo/{a,{1,2}}/bar'))->toBe([
		'foo/a/bar',
		'foo/1/bar',
		'foo/2/bar',
	]);

	expect(Finder::expandBraces('plain/path.php'))->toBe([
		'plain/path.php',
	]);
});

test('startsWith matches string and array needles strictly', function (): void {
	expect(Finder::startsWith('Mystique.seo.php', 'Mystique.'))->toBeTrue()
		->and(Finder::startsWith('mystique.seo.php', ['Mystique.', 'mystique.']))->toBeTrue()
		->and(Finder::startsWith('other.seo.php', ['Mystique.', 'mystique.']))->toBeFalse()
		->and(Finder::startsWith('anything', ''))->toBeFalse();
});

test('glob finds Mystique config files deterministically sorted', function (): void {
	$configsDir = dirname(__DIR__, 2) . '/configs/';
	$pattern = "{{$configsDir}}{Mystique.*.php,mystique.*.php}";
	$files = Finder::glob($pattern);

	expect($files)->toBe([
		$configsDir . 'Mystique.example-dive.php',
		$configsDir . 'Mystique.magician.php',
	]);
});
