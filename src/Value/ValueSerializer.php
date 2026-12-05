<?php

declare(strict_types=1);

namespace Totoglu\Mystique\Value;

use ProcessWire\Field;
use ProcessWire\Language;
use ProcessWire\Languages;
use ProcessWire\Page;
use ProcessWire\PageArray;
use ProcessWire\Pagefile;
use ProcessWire\Pagefiles;
use ProcessWire\Wire;
use Totoglu\Mystique\Files\MystiqueFilesManager;
use Totoglu\Mystique\MystiqueValue;

use function ProcessWire\wireDate;

/**
 * Canonical DB-to-Schema serializer and deserializer for `FieldtypeMystique`.
 *
 * Keeps persisted flat JSON rows synchronized with the active schema while
 * remaining 100% compatible with legacy flat Mystique JSON payloads.
 */
final class ValueSerializer extends Wire
{
	/**
	 * Serialize a `MystiqueValue` into a flat JSON-ready array synchronized with active schema keys.
	 *
	 * @param array{
	 *     inputFields?: list<string>,
	 *     languageFields?: list<string>,
	 *     checkboxFields?: list<string>,
	 *     pageFields?: list<string>,
	 *     pageFieldsAsPage?: array<string, int>,
	 *     imageFields?: list<string>,
	 *     fileFields?: list<string>,
	 *     datetimeFields?: array<string, array{useTime: bool, dateOutputFormat: string}>,
	 *     integerFields?: list<string>,
	 *     floatFields?: list<string>
	 * } $fieldMeta
	 * @return array<string, mixed>
	 */
	public function sleep(MystiqueValue $value, array $fieldMeta, ?Page $page = null, ?Field $field = null): array
	{
		$raw = $value->getDataArray();
		$inputFields = $fieldMeta['inputFields'] ?? $value->getInputFields();
		$languageFields = $fieldMeta['languageFields'] ?? $value->getLanguageFields();
		$checkboxFields = $fieldMeta['checkboxFields'] ?? $value->getCheckboxFields();
		$pageFields = $fieldMeta['pageFields'] ?? $value->getPageFields();
		$pageFieldsAsPage = $fieldMeta['pageFieldsAsPage'] ?? $value->getPageFieldsAsPage();
		$imageFields = $fieldMeta['imageFields'] ?? $value->getImageFields();
		$fileFields = $fieldMeta['fileFields'] ?? $value->getFileFields();
		$datetimeFields = $fieldMeta['datetimeFields'] ?? [];
		$integerFields = $fieldMeta['integerFields'] ?? [];
		$floatFields = $fieldMeta['floatFields'] ?? [];

		$languages = $this->wire()->languages;
		$allowedKeys = [];
		foreach ($inputFields as $name) {
			$allowedKeys[$name] = true;
			if (in_array($name, $languageFields, true) && $languages instanceof Languages) {
				foreach ($languages as $lang) {
					if ($lang instanceof Language && !$lang->isDefault()) {
						$allowedKeys[$name . $lang->id] = true;
					}
				}
			}
		}

		// If schema has no active input fields (e.g. standalone MystiqueValue without schema), persist raw keys
		$restrictToSchema = $inputFields !== [];
		$out = [];

		foreach ($raw as $key => $val) {
			if (!is_string($key)) {
				continue;
			}
			if ($key === '__resource') {
				$out[$key] = is_string($val) ? $val : '';
				continue;
			}
			if ($restrictToSchema && !isset($allowedKeys[$key])) {
				continue;
			}

			if (in_array($key, $imageFields, true) || in_array($key, $fileFields, true)) {
				$serializedMedia = $this->serializeMediaValue($val);
				$out[$key] = $serializedMedia;

				if ($page instanceof Page && $page->id > 0 && $field instanceof Field) {
					$activeBasenames = [];
					foreach ($serializedMedia as $item) {
						$name = (string) ($item['name'] ?? $item['data'] ?? '');
						if ($name !== '') {
							$activeBasenames[] = $name;
						}
					}
					MystiqueFilesManager::cleanupOrphanFiles((int) $page->id, $field->name, $key, $activeBasenames, $this);
				}
				continue;
			}

			if (in_array($key, $pageFields, true)) {
				$derefAsPage = $pageFieldsAsPage[$key] ?? 0;
				$ids = MystiqueValue::extractPositivePageIds($val);
				$out[$key] = $derefAsPage === 0 ? $ids : ($ids[0] ?? '');
				continue;
			}

			if (in_array($key, $checkboxFields, true)) {
				$out[$key] = !empty($val) ? 1 : 0;
				continue;
			}

			if (isset($datetimeFields[$key])) {
				$out[$key] = $this->serializeDatetimeValue($val, $datetimeFields[$key]['useTime']);
				continue;
			}

			if (in_array($key, $integerFields, true)) {
				if ($val === '' || $val === null) {
					$out[$key] = '';
				} elseif (is_numeric($val)) {
					$out[$key] = (int) $val;
				} else {
					$out[$key] = '';
				}
				continue;
			}

			if (in_array($key, $floatFields, true)) {
				if ($val === '' || $val === null) {
					$out[$key] = '';
				} elseif (is_numeric($val)) {
					$out[$key] = (float) $val;
				} else {
					$out[$key] = '';
				}
				continue;
			}

			if ($val instanceof Page) {
				$out[$key] = $val->id > 0 ? (int) $val->id : '';
			} elseif ($val instanceof PageArray) {
				$out[$key] = MystiqueValue::extractPositivePageIds($val);
			} elseif ($val instanceof Pagefiles || $val instanceof Pagefile) {
				$out[$key] = MystiqueFilesManager::sleepPagefiles($val);
			} else {
				$out[$key] = $val ?? '';
			}
		}

		return $out;
	}

	/**
	 * Hydrate a `MystiqueValue` from decoded DB JSON aligned against live schema defaults.
	 *
	 * @param array<string, mixed> $rawData
	 * @param array<string, mixed> $defaults
	 * @param array<string, mixed> $fieldMeta
	 */
	public function wakeup(
		array $rawData,
		array $defaults,
		array $fieldMeta,
		?Page $page = null,
		?Field $field = null,
	): MystiqueValue {
		/** @var MystiqueValue $mystiqueValue */
		$mystiqueValue = $this->wire(new MystiqueValue($defaults, $fieldMeta));
		if ($page instanceof Page) {
			$mystiqueValue->setPage($page);
		}
		if ($field instanceof Field) {
			$mystiqueValue->setField($field);
		}

		if ($defaults !== []) {
			foreach ($defaults as $name => $defaultVal) {
				$mystiqueValue->set($name, array_key_exists($name, $rawData) ? $rawData[$name] : $defaultVal);
			}
			if (isset($rawData['__resource']) && is_string($rawData['__resource'])) {
				$mystiqueValue->set('__resource', $rawData['__resource']);
			}
		} else {
			foreach ($rawData as $name => $val) {
				if (is_string($name)) {
					$mystiqueValue->set($name, $val);
				}
			}
		}

		$mystiqueValue->resetTrackChanges(true);

		return $mystiqueValue;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function serializeMediaValue(mixed $val): array
	{
		if ($val instanceof Pagefiles || $val instanceof Pagefile) {
			return MystiqueFilesManager::sleepPagefiles($val);
		}

		if (is_array($val)) {
			$items = [];
			foreach ($val as $entry) {
				if (is_array($entry)) {
					$name = $entry['name'] ?? $entry['data'] ?? '';
					if (is_string($name) && basename($name) !== '') {
						$entry['name'] = basename($name);
						$items[] = $entry;
					}
				} elseif (is_string($entry) && basename($entry) !== '') {
					$items[] = ['name' => basename($entry)];
				}
			}

			return $items;
		}

		return [];
	}

	private function serializeDatetimeValue(mixed $val, bool $useTime): string
	{
		if ($val === null || $val === '' || $val === false) {
			return '';
		}

		$format = $useTime ? 'Y-m-d H:i:s' : 'Y-m-d';

		if (is_int($val) || (is_string($val) && ctype_digit($val))) {
			return (string) wireDate($format, (int) $val);
		}

		if (is_string($val)) {
			$trimmed = trim($val);
			if ($trimmed === '') {
				return '';
			}
			$ts = strtotime($trimmed);
			if ($ts !== false) {
				return (string) wireDate($format, $ts);
			}

			return $trimmed;
		}

		return '';
	}
}
