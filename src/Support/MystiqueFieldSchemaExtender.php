<?php

declare(strict_types=1);

namespace Totoglu\Mystique\Support;

use ProcessWire\Field;
use ProcessWire\FieldtypeMystique;
use Totoglu\Console\Boost\Schema\FieldSchemaExtender;
use Totoglu\Mystique\FormManager;

/**
 * Exposes `FieldtypeMystique` configuration and expanded `@fieldset:` dynamic subfields
 * to `processwire-boost` schema maps (`pw_schema_read` / `.agents/map.json`).
 */
final class MystiqueFieldSchemaExtender implements FieldSchemaExtender
{
	public function supports(Field $field): bool
	{
		return $field->type instanceof FieldtypeMystique;
	}

	/**
	 * @param array{id:int,type:string,label:string} $base
	 * @return array<string, mixed>
	 */
	public function extend(Field $field, array $base): array
	{
		unset($base);

		$fieldtype = $field->type;
		$subfields = [];

		if ($fieldtype instanceof FieldtypeMystique) {
			$resource = $fieldtype->resolveFieldResource($field);
			$subfields = self::flattenSubfields($resource['fields']);
		}

		return [
			'resource' => (string) ($field->get('resource') ?? ''),
			'useJson' => (bool) ($field->get('useJson') ?? false),
			'hideWrap' => (bool) ($field->get('hideWrap') ?? false),
			'useEntityEncode' => (bool) ($field->get('useEntityEncode') ?? false),
			'dataType' => SubfieldMigrationTools::normalizeDataType($field->get('dataType')),
			'allowImport' => (bool) ($field->get('allowImport') ?? false),
			'allowExport' => (bool) ($field->get('allowExport') ?? false),
			'subfields' => $subfields,
		];
	}

	/**
	 * Flatten nested fieldset/tab definitions into a summary list of value-bearing subfields.
	 *
	 * @param array<string|int, mixed> $fields
	 * @return list<array{name: string, type: string, useLanguages: bool, required: bool}>
	 */
	private static function flattenSubfields(array $fields): array
	{
		$result = [];

		foreach ($fields as $key => $spec) {
			if (!is_array($spec)) {
				continue;
			}

			$name = is_string($spec['name'] ?? null) && $spec['name'] !== ''
				? $spec['name']
				: (string) $key;
			$rawType = is_string($spec['type'] ?? null) && $spec['type'] !== ''
				? $spec['type']
				: 'text';
			$type = FormManager::normalizeInputfieldType($rawType);

			if (!in_array($type, ['InputfieldFieldset', 'InputfieldMarkup', 'InputfieldButton', 'InputfieldForm', 'InputfieldFieldsetTabOpen', 'InputfieldFieldsetTabClose', 'tab'], true)) {
				$result[] = [
					'name' => $name,
					'type' => $type,
					'useLanguages' => !empty($spec['useLanguages']),
					'required' => !empty($spec['required']),
				];
			}

			if (isset($spec['children']) && is_array($spec['children'])) {
				foreach (self::flattenSubfields($spec['children']) as $child) {
					$result[] = $child;
				}
			}
		}

		return $result;
	}
}
