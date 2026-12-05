<?php

declare(strict_types=1);

namespace Totoglu\Mystique\Schema;

use ProcessWire\Field;
use ProcessWire\Page;
use ProcessWire\WireException;
use Totoglu\Mystique\MystiqueValue;

/**
 * Expands `@fieldset:<name>` imports, prefixed `_<name>` clones, `exclude`/`overrides`,
 * and nested container references inside Mystique resource field definitions.
 */
final class FieldsetExpander
{
	private const int MAX_DEPTH = 12;

	public function __construct(
		private readonly ResourceRegistry $registry,
	) {
	}

	/**
	 * Expand all `@fieldset:` imports and nested container `children`/`fields` references.
	 *
	 * @param array<string|int, mixed> $rawFields
	 * @param list<string> $resolvingStack
	 * @param array<string, array{mtime: int, size: int}> $dependencies
	 * @return array<string, array<string, mixed>>
	 * @throws WireException When circular `@fieldset:` imports or excessive nesting occur
	 */
	public function expand(
		array $rawFields,
		?Page $page = null,
		?Field $field = null,
		?MystiqueValue $value = null,
		array $resolvingStack = [],
		array &$dependencies = [],
	): array {
		if (count($resolvingStack) > self::MAX_DEPTH) {
			throw new WireException(sprintf(
				'Maximum @fieldset nesting depth (%d) exceeded: %s',
				self::MAX_DEPTH,
				implode(' -> ', $resolvingStack)
			));
		}

		$expanded = [];

		foreach ($rawFields as $key => $spec) {
			$fieldName = is_string($key) && $key !== '' ? $key : (is_int($key) ? (string) $key : '');
			if ($fieldName === '') {
				continue;
			}

			// Form 1: Direct string shorthand `'seo' => '@fieldset:seo'` or `'billing' => '@fieldset:_address'`
			if (is_string($spec) && str_starts_with(trim($spec), '@fieldset:')) {
				$rawTarget = trim(substr(trim($spec), strlen('@fieldset:')));
				$autoPrefix = str_starts_with($rawTarget, '_');
				$targetName = $autoPrefix ? ltrim($rawTarget, '_') : $rawTarget;
				$prefix = $autoPrefix ? $fieldName . '_' : '';

				$imported = $this->loadAndExpandFieldset(
					$targetName,
					$prefix,
					[],
					[],
					$page,
					$field,
					$value,
					$resolvingStack,
					$dependencies
				);

				foreach ($imported['fields'] as $childName => $childSpec) {
					$expanded[$childName] = $childSpec;
				}
				continue;
			}

			if (!is_array($spec)) {
				continue;
			}

			// Form 2: Map import `['import' => '@fieldset:address'|'address', 'type' => 'fieldset'|'tab'|'inline', ...]`
			if (isset($spec['import']) && is_string($spec['import']) && trim($spec['import']) !== '') {
				$importRaw = trim($spec['import']);
				$rawTarget = str_starts_with($importRaw, '@fieldset:')
					? trim(substr($importRaw, strlen('@fieldset:')))
					: $importRaw;
				$startsWithUnderscore = str_starts_with($rawTarget, '_');
				$targetName = $startsWithUnderscore ? ltrim($rawTarget, '_') : $rawTarget;
				$prefix = self::resolvePrefix($spec['prefix'] ?? null, $fieldName, $startsWithUnderscore);
				$exclude = self::normalizeStringList($spec['exclude'] ?? []);
				$overrides = self::normalizeOverrides($spec['overrides'] ?? []);

				$imported = $this->loadAndExpandFieldset(
					$targetName,
					$prefix,
					$exclude,
					$overrides,
					$page,
					$field,
					$value,
					$resolvingStack,
					$dependencies
				);

				$rawType = strtolower(is_string($spec['type'] ?? null) ? $spec['type'] : '');
				$rawDisplay = strtolower(is_string($spec['display'] ?? null) ? $spec['display'] : '');

				$asTab = $rawType === 'tab' || $rawDisplay === 'tab';
				$asInline = !$asTab && ($rawType === 'inline' || $rawDisplay === 'inline');

				if ($asInline) {
					foreach ($imported['fields'] as $childName => $childSpec) {
						$expanded[$childName] = $childSpec;
					}
					continue;
				}

				$container = $spec;
				unset($container['import'], $container['prefix'], $container['display'], $container['exclude'], $container['overrides'], $container['fields']);
				$container['name'] = $fieldName;
				$container['type'] = $asTab ? 'tab' : 'InputfieldFieldset';
				if (!isset($container['label']) || !is_string($container['label']) || $container['label'] === '') {
					$container['label'] = $imported['title'] !== ''
						? $imported['title']
						: ucwords(str_replace(['_', '-'], ' ', $fieldName));
				}
				$container['children'] = $imported['fields'];
				$expanded[$fieldName] = $container;
				continue;
			}

			// Form 3: Container with `children` or `fields` (inline array OR `@fieldset:` string reference)
			$hasChildrenKey = array_key_exists('children', $spec);
			$hasFieldsKey = !$hasChildrenKey && array_key_exists('fields', $spec);

			if ($hasChildrenKey || $hasFieldsKey) {
				$rawChildren = $hasChildrenKey ? $spec['children'] : $spec['fields'];
				unset($spec['fields']);

				if (is_string($rawChildren) && str_starts_with(trim($rawChildren), '@fieldset:')) {
					$rawTarget = trim(substr(trim($rawChildren), strlen('@fieldset:')));
					$startsWithUnderscore = str_starts_with($rawTarget, '_');
					$targetName = $startsWithUnderscore ? ltrim($rawTarget, '_') : $rawTarget;
					$prefix = self::resolvePrefix($spec['prefix'] ?? null, $fieldName, $startsWithUnderscore);
					$exclude = self::normalizeStringList($spec['exclude'] ?? []);
					$overrides = self::normalizeOverrides($spec['overrides'] ?? []);
					unset($spec['prefix'], $spec['exclude'], $spec['overrides']);

					$imported = $this->loadAndExpandFieldset(
						$targetName,
						$prefix,
						$exclude,
						$overrides,
						$page,
						$field,
						$value,
						$resolvingStack,
						$dependencies
					);

					$spec['children'] = $imported['fields'];
				} elseif (is_array($rawChildren)) {
					$spec['children'] = $this->expand(
						$rawChildren,
						$page,
						$field,
						$value,
						$resolvingStack,
						$dependencies
					);
				}
			}

			$expanded[$fieldName] = $spec;
		}

		return $expanded;
	}

	/**
	 * Load a fieldset definition, detect cycles, recursively expand it, and apply exclude/overrides/prefix.
	 *
	 * @param list<string> $exclude
	 * @param array<string, array<string, mixed>> $overrides
	 * @param list<string> $resolvingStack
	 * @param array<string, array{mtime: int, size: int}> $dependencies
	 * @return array{title: string, fields: array<string, array<string, mixed>>}
	 * @throws WireException
	 */
	private function loadAndExpandFieldset(
		string $targetName,
		string $prefix,
		array $exclude,
		array $overrides,
		?Page $page,
		?Field $field,
		?MystiqueValue $value,
		array $resolvingStack,
		array &$dependencies,
	): array {
		$normalizedTarget = strtolower(trim($targetName));
		if ($normalizedTarget === '') {
			throw new WireException('Empty @fieldset import target.');
		}

		if (in_array($normalizedTarget, $resolvingStack, true)) {
			$cycleChain = implode(' -> ', [...$resolvingStack, $normalizedTarget]);
			throw new WireException("Circular @fieldset import detected: {$cycleChain}");
		}

		$loaded = $this->registry->loadFieldsetRaw($normalizedTarget, $page, $field, $value, $dependencies);
		if ($loaded === null) {
			throw new WireException(sprintf('Mystique @fieldset "%s" could not be found.', $targetName));
		}

		$nextStack = [...$resolvingStack, $normalizedTarget];
		$expandedChildren = $this->expand(
			$loaded['fields'],
			$page,
			$field,
			$value,
			$nextStack,
			$dependencies
		);

		if ($exclude !== [] || $overrides !== []) {
			$expandedChildren = self::applyExcludeAndOverrides($expandedChildren, $exclude, $overrides);
		}

		if ($prefix !== '') {
			$localNames = self::collectFieldNames($expandedChildren);
			$expandedChildren = self::applyPrefix($expandedChildren, $prefix, $localNames);
		}

		return [
			'title' => $loaded['title'],
			'fields' => $expandedChildren,
		];
	}

	/**
	 * @param array<string, array<string, mixed>> $fields
	 * @param list<string> $exclude
	 * @param array<string, array<string, mixed>> $overrides
	 * @return array<string, array<string, mixed>>
	 */
	private static function applyExcludeAndOverrides(array $fields, array $exclude, array $overrides): array
	{
		$result = [];

		foreach ($fields as $name => $spec) {
			if (in_array($name, $exclude, true)) {
				continue;
			}

			if (isset($overrides[$name])) {
				$spec = array_replace_recursive($spec, $overrides[$name]);
			}

			if (isset($spec['children']) && is_array($spec['children'])) {
				$spec['children'] = self::applyExcludeAndOverrides($spec['children'], $exclude, $overrides);
			}

			$result[$name] = $spec;
		}

		return $result;
	}

	/**
	 * Collect all field names recursively within a fieldset tree for prefix-aware dependency rewriting.
	 *
	 * @param array<string, array<string, mixed>> $fields
	 * @return list<string>
	 */
	private static function collectFieldNames(array $fields): array
	{
		$names = [];
		foreach ($fields as $name => $spec) {
			$effective = isset($spec['name']) && is_string($spec['name']) && $spec['name'] !== ''
				? $spec['name']
				: $name;
			$names[] = $effective;

			if (isset($spec['children']) && is_array($spec['children'])) {
				foreach (self::collectFieldNames($spec['children']) as $childName) {
					$names[] = $childName;
				}
			}
		}

		return array_values(array_unique($names));
	}

	/**
	 * Apply a field name prefix recursively and rewrite internal `showIf`/`requiredIf` sibling references.
	 *
	 * @param array<string, array<string, mixed>> $fields
	 * @param list<string> $localNames
	 * @return array<string, array<string, mixed>>
	 */
	private static function applyPrefix(array $fields, string $prefix, array $localNames): array
	{
		$prefixed = [];

		foreach ($fields as $name => $spec) {
			$baseName = isset($spec['name']) && is_string($spec['name']) && $spec['name'] !== ''
				? $spec['name']
				: $name;
			$newName = $prefix . $baseName;
			$spec['name'] = $newName;

			foreach (['showIf', 'requiredIf'] as $depKey) {
				if (!array_key_exists($depKey, $spec)) {
					continue;
				}
				$spec[$depKey] = self::rewriteDependencyWithPrefix($spec[$depKey], $prefix, $localNames);
			}

			if (isset($spec['children']) && is_array($spec['children'])) {
				$spec['children'] = self::applyPrefix($spec['children'], $prefix, $localNames);
			}

			$prefixed[$newName] = $spec;
		}

		return $prefixed;
	}

	/**
	 * @param list<string> $localNames
	 */
	private static function rewriteDependencyWithPrefix(mixed $dependency, string $prefix, array $localNames): mixed
	{
		if (is_array($dependency)) {
			$rewritten = [];
			foreach ($dependency as $target => $condition) {
				$targetStr = (string) $target;
				$newTarget = in_array($targetStr, $localNames, true) ? $prefix . $targetStr : $targetStr;
				$rewritten[$newTarget] = $condition;
			}

			return $rewritten;
		}

		if (is_string($dependency) && $dependency !== '') {
			$result = $dependency;
			// Sort longest names first so overlapping prefixes do not partially match
			$sorted = $localNames;
			usort($sorted, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

			foreach ($sorted as $localName) {
				$quoted = preg_quote($localName, '/');
				$updated = preg_replace('/(?<![A-Za-z0-9_])' . $quoted . '(?=[!=^$<>~*%.])/', $prefix . $localName, $result);
				if (is_string($updated)) {
					$result = $updated;
				}
			}

			return $result;
		}

		return $dependency;
	}

	private static function resolvePrefix(mixed $explicitPrefix, string $fieldName, bool $startsWithUnderscore): string
	{
		if ($explicitPrefix === true) {
			return $fieldName . '_';
		}
		if ($explicitPrefix === false) {
			return '';
		}
		if (is_string($explicitPrefix) && $explicitPrefix !== '') {
			return str_ends_with($explicitPrefix, '_') ? $explicitPrefix : $explicitPrefix . '_';
		}

		return $startsWithUnderscore ? $fieldName . '_' : '';
	}

	/**
	 * @return list<string>
	 */
	private static function normalizeStringList(mixed $items): array
	{
		if (!is_array($items)) {
			return [];
		}

		$result = [];
		foreach ($items as $item) {
			if (is_string($item) && $item !== '') {
				$result[] = $item;
			}
		}

		return array_values(array_unique($result));
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private static function normalizeOverrides(mixed $overrides): array
	{
		if (!is_array($overrides)) {
			return [];
		}

		$result = [];
		foreach ($overrides as $key => $spec) {
			if (is_string($key) && $key !== '' && is_array($spec)) {
				$result[$key] = $spec;
			}
		}

		return $result;
	}
}
