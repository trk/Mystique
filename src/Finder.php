<?php

declare(strict_types=1);

namespace Totoglu\Mystique;

/**
 * Portable brace-expanding file glob helper for Mystique resource discovery.
 */
final class Finder
{
	/**
	 * Glob files with cross-platform brace expansion support and deterministic sorting.
	 *
	 * @param string $pattern
	 * @param int $flags
	 * @return list<string>
	 */
	public static function glob(string $pattern, int $flags = 0): array
	{
		$files = [];

		if (defined('GLOB_BRACE') && !self::startsWith($pattern, '{')) {
			$matched = glob($pattern, $flags | GLOB_BRACE | GLOB_NOSORT);
			$files = is_array($matched) ? $matched : [];
		} else {
			foreach (self::expandBraces($pattern) as $expandedPattern) {
				$matched = glob($expandedPattern, $flags | GLOB_NOSORT);
				if (is_array($matched)) {
					foreach ($matched as $file) {
						$files[] = $file;
					}
				}
			}
		}

		$files = array_values(array_unique($files));
		sort($files, SORT_STRING);

		return $files;
	}

	/**
	 * Check if string starts with one of the given substrings.
	 *
	 * @param string $haystack
	 * @param string|list<string> $needles
	 */
	public static function startsWith(string $haystack, string|array $needles): bool
	{
		foreach ((array) $needles as $needle) {
			if ($needle !== '' && str_starts_with($haystack, $needle)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Expand brace expressions in a glob pattern into flat pattern strings.
	 *
	 * @param string $pattern
	 * @return list<string>
	 */
	public static function expandBraces(string $pattern): array
	{
		$braces = [];
		$expanded = [];
		$regex = '/\{((?:[^{}]+|(?R))*)\}/';

		$callback = static function (array $matches) use (&$braces): string {
			$index = '{' . count($braces) . '}';
			$braces[$index] = (string) $matches[0];

			return $index;
		};

		if (preg_match($regex, $pattern, $matches, PREG_OFFSET_CAPTURE) === 1) {
			$fullMatch = $matches[0];
			$innerMatch = $matches[1];
			$replaced = preg_replace_callback($regex, $callback, (string) $innerMatch[0]);
			$parts = explode(',', $replaced ?? (string) $innerMatch[0]);

			foreach ($parts as $part) {
				$candidate = substr_replace(
					$pattern,
					strtr($part, $braces),
					(int) $fullMatch[1],
					strlen((string) $fullMatch[0])
				);

				foreach (self::expandBraces($candidate) as $item) {
					$expanded[] = $item;
				}
			}
		}

		return $expanded !== [] ? $expanded : [$pattern];
	}
}
