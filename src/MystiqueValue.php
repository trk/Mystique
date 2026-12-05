<?php

declare(strict_types=1);

namespace Totoglu\Mystique;

use ProcessWire\Field;
use ProcessWire\Language;
use ProcessWire\Languages;
use ProcessWire\NullPage;
use ProcessWire\Page;
use ProcessWire\PageArray;
use ProcessWire\Pagefile;
use ProcessWire\Pagefiles;
use ProcessWire\Pageimage;
use ProcessWire\Pageimages;
use ProcessWire\Wire;
use ProcessWire\WireData;
use Totoglu\Mystique\Files\MystiqueFilesManager;

use function ProcessWire\wireDate;

/**
 * Runtime value object for `FieldtypeMystique`.
 *
 * Returns native ProcessWire types for Page (`Page`/`PageArray`/`NullPage`/`false`),
 * Image (`Pageimage`/`Pageimages`), File (`Pagefile`/`Pagefiles`), multi-language,
 * and formatted text/datetime subfields.
 */
class MystiqueValue extends WireData
{
	protected ?Page $page = null;

	protected ?Field $field = null;

	/** @var list<string> */
	protected array $inputFields = [];

	/** @var list<string> */
	protected array $languageFields = [];

	/** @var list<string> */
	protected array $checkboxFields = [];

	/** @var list<string> */
	protected array $pageFields = [];

	/** @var array<string, int> */
	protected array $pageFieldsAsPage = [];

	/** @var list<string> */
	protected array $imageFields = [];

	/** @var list<string> */
	protected array $fileFields = [];

	/** @var array<string, array<string, mixed>> */
	protected array $mediaFieldSettings = [];

	/** @var array<string, array{useTime: bool, dateOutputFormat: string}> */
	protected array $datetimeFields = [];

	/** @var list<string> */
	protected array $htmlFields = [];

	/** @var array<string, string> */
	protected array $fieldLabels = [];

	/** @var array<string, array<string|int, string>> */
	protected array $selectOptions = [];

	protected string $schemaHash = '';

	/**
	 * @param string|array<string, mixed>|null $values Initial subfield values or JSON string
	 * @param array<string, mixed> $options Field metadata arrays produced by `FormManager::getFieldTypes()`
	 */
	public function __construct(string|array|null $values = null, array $options = [])
	{
		parent::__construct();

		$this->inputFields = self::normalizeStringList($options['inputFields'] ?? []);
		$this->languageFields = self::normalizeStringList($options['languageFields'] ?? []);
		$this->checkboxFields = self::normalizeStringList($options['checkboxFields'] ?? []);
		$this->pageFields = self::normalizeStringList($options['pageFields'] ?? []);
		$this->pageFieldsAsPage = self::normalizeIntMap($options['pageFieldsAsPage'] ?? []);
		$this->imageFields = self::normalizeStringList($options['imageFields'] ?? []);
		$this->fileFields = self::normalizeStringList($options['fileFields'] ?? []);
		$this->htmlFields = self::normalizeStringList($options['htmlFields'] ?? []);
		$this->mediaFieldSettings = self::normalizeNestedMap($options['mediaFieldSettings'] ?? []);
		$this->fieldLabels = self::normalizeStringMap($options['fieldLabels'] ?? []);
		$this->selectOptions = self::normalizeOptionsMap($options['selectOptions'] ?? []);
		$this->schemaHash = is_string($options['schemaHash'] ?? null) ? $options['schemaHash'] : '';

		if (isset($options['datetimeFields']) && is_array($options['datetimeFields'])) {
			foreach ($options['datetimeFields'] as $k => $meta) {
				if (is_string($k) && is_array($meta)) {
					$this->datetimeFields[$k] = [
						'useTime' => (bool) ($meta['useTime'] ?? false),
						'dateOutputFormat' => is_string($meta['dateOutputFormat'] ?? null) ? $meta['dateOutputFormat'] : '',
					];
				}
			}
		}

		if (is_string($values) && $values !== '') {
			$decoded = json_decode($values, true, 64);
			$values = is_array($decoded) ? $decoded : null;
		}

		if (is_array($values)) {
			foreach ($values as $name => $value) {
				if (is_string($name)) {
					$this->set($name, $value);
				}
			}
		}
	}

	public function setPage(?Page $page): self
	{
		$this->page = $page;
		return $this;
	}

	public function getPage(): ?Page
	{
		return $this->page;
	}

	public function setField(?Field $field): self
	{
		$this->field = $field;
		return $this;
	}

	public function getField(): ?Field
	{
		return $this->field;
	}

	public function getSchemaHash(): string
	{
		return $this->schemaHash;
	}

	/**
	 * Retrieve a subfield value as its native ProcessWire runtime type.
	 *
	 * @param string $key
	 * @return mixed
	 */
	public function get($key)
	{
		if (is_string($key) && in_array($key, $this->imageFields, true)) {
			return $this->resolveMediaFieldValue($key, parent::get($key), true);
		}

		if (is_string($key) && in_array($key, $this->fileFields, true)) {
			return $this->resolveMediaFieldValue($key, parent::get($key), false);
		}

		if (is_string($key) && in_array($key, $this->pageFields, true)) {
			return $this->resolvePageFieldValue($key, parent::get($key));
		}

		if (is_string($key) && in_array($key, $this->languageFields, true)) {
			$languages = $this->wire()->languages;
			$userLanguage = $this->wire()->user->language;
			if ($languages instanceof Languages && $userLanguage instanceof Language) {
				$raw = $userLanguage->isDefault()
					? parent::get($key)
					: parent::get($key . $userLanguage->id);

				return $this->applyOutputFormatting($key, $raw);
			}
		}

		$raw = parent::get($key);

		return is_string($key) ? $this->applyOutputFormatting($key, $raw) : $raw;
	}

	/**
	 * Get a subfield value for the current or specified language, falling back to the default language when empty.
	 */
	public function getLanguageValue(string $key, Language|int|string|null $language = null): mixed
	{
		if (!in_array($key, $this->languageFields, true)) {
			return $this->get($key);
		}

		$languages = $this->wire()->languages;
		if (!$languages instanceof Languages) {
			return $this->applyOutputFormatting($key, parent::get($key));
		}

		$targetLanguage = null;
		if ($language instanceof Language) {
			$targetLanguage = $language;
		} elseif (is_int($language) || is_string($language)) {
			$resolved = $languages->get($language);
			if ($resolved instanceof Language && $resolved->id > 0) {
				$targetLanguage = $resolved;
			}
		} else {
			$userLanguage = $this->wire()->user->language;
			if ($userLanguage instanceof Language) {
				$targetLanguage = $userLanguage;
			}
		}

		if (!$targetLanguage instanceof Language || $targetLanguage->isDefault()) {
			return $this->applyOutputFormatting($key, parent::get($key));
		}

		$value = parent::get($key . $targetLanguage->id);
		if ($value === null || $value === '') {
			$value = parent::get($key);
		}

		return $this->applyOutputFormatting($key, $value);
	}

	/**
	 * Whether the given subfield has a non-empty value.
	 */
	public function hasValue(string $property): bool
	{
		if (!array_key_exists($property, $this->data)) {
			return false;
		}

		$val = $this->get($property);
		if ($val === null || $val === '' || $val === false || $val === []) {
			return false;
		}
		if ($val instanceof Page) {
			return $val->id > 0;
		}
		if ($val instanceof PageArray || $val instanceof Pagefiles) {
			return $val->count() > 0;
		}

		return true;
	}

	/**
	 * Return the configured label for a subfield (or for a specific select option value).
	 */
	public function label(string $property, ?string $optionValue = null): string
	{
		if ($optionValue !== null && $optionValue !== '') {
			return $this->optionLabel($property, $optionValue);
		}

		$label = $this->fieldLabels[$property] ?? '';
		if ($label === '') {
			return '';
		}

		return $this->useEntityEncoding() ? $this->wire()->sanitizer->entities($label) : $label;
	}

	/**
	 * Return all option labels for a select-family subfield.
	 *
	 * @return array<string|int, string>
	 */
	public function optionLabels(string $property): array
	{
		$options = $this->selectOptions[$property] ?? [];
		if (!$this->useEntityEncoding()) {
			return $options;
		}

		$sanitizer = $this->wire()->sanitizer;
		$encoded = [];
		foreach ($options as $k => $v) {
			$encoded[$k] = $sanitizer->entities($v);
		}

		return $encoded;
	}

	/**
	 * Return the display label for a specific option value of a select-family subfield.
	 */
	public function optionLabel(string $property, string|int $value): string
	{
		$options = $this->optionLabels($property);

		return $options[$value] ?? ($options[(string) $value] ?? '');
	}

	/**
	 * Return all stored values with page and media subfields hydrated to native ProcessWire objects.
	 *
	 * @return array<string, mixed>
	 */
	public function getArray()
	{
		$data = $this->data;

		foreach ($this->pageFields as $key) {
			$data[$key] = $this->resolvePageFieldValue($key, $this->data[$key] ?? null);
		}
		foreach ($this->imageFields as $key) {
			$data[$key] = $this->resolveMediaFieldValue($key, $this->data[$key] ?? null, true, false);
		}
		foreach ($this->fileFields as $key) {
			$data[$key] = $this->resolveMediaFieldValue($key, $this->data[$key] ?? null, false, false);
		}

		return $data;
	}

	/**
	 * Alias for `getDataArray()` returning raw serializable subfield values.
	 *
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return $this->getDataArray();
	}

	/**
	 * Encode raw serializable subfield values to JSON.
	 */
	public function toJson(bool $pretty = false): string
	{
		$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
		if ($pretty) {
			$flags |= JSON_PRETTY_PRINT;
		}

		$encoded = json_encode($this->getDataArray(), $flags);

		return is_string($encoded) ? $encoded : '{}';
	}

	/**
	 * Return raw serializable subfield values without hydrating page or media objects.
	 *
	 * @return array<string, mixed>
	 */
	public function getDataArray(): array
	{
		return $this->data;
	}

	/**
	 * Return field type metadata arrays.
	 *
	 * @return array{
	 *     inputFields: list<string>,
	 *     languageFields: list<string>,
	 *     checkboxFields: list<string>,
	 *     pageFields: list<string>,
	 *     pageFieldsAsPage: array<string, int>,
	 *     imageFields: list<string>,
	 *     fileFields: list<string>,
	 *     mediaFieldSettings: array<string, array<string, mixed>>,
	 *     datetimeFields: array<string, array{useTime: bool, dateOutputFormat: string}>,
	 *     htmlFields: list<string>,
	 *     fieldLabels: array<string, string>,
	 *     selectOptions: array<string, array<string|int, string>>,
	 *     schemaHash: string
	 * }
	 */
	public function getFieldTypes(): array
	{
		return [
			'inputFields' => $this->inputFields,
			'languageFields' => $this->languageFields,
			'checkboxFields' => $this->checkboxFields,
			'pageFields' => $this->pageFields,
			'pageFieldsAsPage' => $this->pageFieldsAsPage,
			'imageFields' => $this->imageFields,
			'fileFields' => $this->fileFields,
			'mediaFieldSettings' => $this->mediaFieldSettings,
			'datetimeFields' => $this->datetimeFields,
			'htmlFields' => $this->htmlFields,
			'fieldLabels' => $this->fieldLabels,
			'selectOptions' => $this->selectOptions,
			'schemaHash' => $this->schemaHash,
		];
	}

	/**
	 * @return list<string>
	 */
	public function getInputFields(): array
	{
		return $this->inputFields;
	}

	/**
	 * @return list<string>
	 */
	public function getLanguageFields(): array
	{
		return $this->languageFields;
	}

	/**
	 * @return list<string>
	 */
	public function getCheckboxFields(): array
	{
		return $this->checkboxFields;
	}

	/**
	 * @return list<string>
	 */
	public function getPageFields(): array
	{
		return $this->pageFields;
	}

	/**
	 * @return array<string, int>
	 */
	public function getPageFieldsAsPage(): array
	{
		return $this->pageFieldsAsPage;
	}

	/**
	 * Backward-compatible alias for `getPageFieldsAsPage()`.
	 *
	 * @return array<string, int>
	 */
	public function pageFieldsAsPage(): array
	{
		return $this->getPageFieldsAsPage();
	}

	/**
	 * @return list<string>
	 */
	public function getImageFields(): array
	{
		return $this->imageFields;
	}

	/**
	 * @return list<string>
	 */
	public function getFileFields(): array
	{
		return $this->fileFields;
	}

	/**
	 * Readable key=value summary of all stored subfields.
	 */
	public function __toString(): string
	{
		$parts = [];
		foreach ($this->data as $key => $value) {
			if (!is_string($key) || $key === '__resource') {
				continue;
			}
			if ($value instanceof PageArray) {
				$str = implode('|', array_map(static fn(Page $p): string => (string) $p->id, iterator_to_array($value)));
			} elseif ($value instanceof Page) {
				$str = (string) $value->id;
			} elseif ($value instanceof Pagefiles) {
				$names = [];
				foreach ($value as $pf) {
					if ($pf instanceof Pagefile) {
						$names[] = $pf->basename;
					}
				}
				$str = implode('|', $names);
			} elseif ($value instanceof Wire) {
				$str = (string) $value;
			} elseif (is_array($value)) {
				$flat = [];
				foreach ($value as $item) {
					if (is_array($item)) {
						$flat[] = (string) ($item['name'] ?? $item['data'] ?? '');
					} elseif (is_scalar($item)) {
						$flat[] = (string) $item;
					}
				}
				$str = implode('|', array_filter($flat, static fn(string $s): bool => $s !== ''));
			} elseif (is_scalar($value)) {
				$str = (string) $value;
			} else {
				$str = '';
			}
			$parts[] = "{$key}={$str}";
		}

		return implode(', ', $parts);
	}

	/**
	 * Hydrate native `Pageimages`/`Pageimage` or `Pagefiles`/`Pagefile` bound to `MystiqueFileHost`.
	 */
	protected function resolveMediaFieldValue(
		string $key,
		mixed $rawValue,
		bool $isImage,
		bool $respectOutputFormatting = true,
	): Pageimages|Pageimage|Pagefiles|Pagefile|null {
		$settings = $this->mediaFieldSettings[$key] ?? [];
		$maxFiles = isset($settings['maxFiles']) && is_numeric($settings['maxFiles']) ? (int) $settings['maxFiles'] : 0;
		$isFormatted = $respectOutputFormatting && $this->page instanceof Page && $this->page->of();

		if ($isImage && $rawValue instanceof Pageimages) {
			$collection = $rawValue;
		} elseif (!$isImage && $rawValue instanceof Pagefiles) {
			$collection = $rawValue;
		} elseif ($isImage && $rawValue instanceof Pageimage) {
			return $rawValue;
		} elseif (!$isImage && $rawValue instanceof Pagefile) {
			return $rawValue;
		} else {
			$hostPageId = $this->page instanceof Page ? (int) $this->page->id : 0;
			$fieldName = $this->field instanceof Field && $this->field->name !== '' ? $this->field->name : 'mystique';
			$storedItems = [];

			if (is_array($rawValue)) {
				foreach ($rawValue as $item) {
					if (is_array($item)) {
						$storedItems[] = $item;
					} elseif (is_string($item) && $item !== '') {
						$storedItems[] = ['name' => basename($item)];
					}
				}
			} elseif (is_string($rawValue) && $rawValue !== '') {
				$storedItems[] = ['name' => basename($rawValue)];
			}

			$collection = MystiqueFilesManager::createPagefiles(
				$hostPageId,
				$fieldName,
				$key,
				$isImage,
				$settings,
				$storedItems,
				$this
			);
		}

		if ($isFormatted && $maxFiles === 1) {
			$first = $collection->first();
			if ($isImage) {
				return $first instanceof Pageimage ? $first : null;
			}

			return $first instanceof Pagefile ? $first : null;
		}

		return $collection;
	}

	/**
	 * Safely hydrate a stored page reference value using positive integer page IDs only.
	 */
	protected function resolvePageFieldValue(string $key, mixed $rawValue): Page|PageArray|false
	{
		$derefAsPage = $this->pageFieldsAsPage[$key] ?? 0;
		$pages = $this->wire()->pages;

		if ($derefAsPage === 0) {
			if ($rawValue instanceof PageArray) {
				return $rawValue;
			}

			$ids = self::extractPositivePageIds($rawValue);
			if ($ids === []) {
				/** @var PageArray $empty */
				$empty = $this->wire(new PageArray());
				return $empty;
			}

			return $pages->getByIDs($ids);
		}

		$page = null;
		if ($rawValue instanceof Page) {
			$page = $rawValue;
		} else {
			$ids = self::extractPositivePageIds($rawValue);
			if ($ids !== []) {
				$candidate = $pages->get($ids[0]);
				if ($candidate->id > 0) {
					$page = $candidate;
				}
			}
		}

		if ($page instanceof Page && !$page instanceof NullPage && $page->id > 0) {
			return $page;
		}

		if ($derefAsPage === 1) {
			return false;
		}

		return $pages->newNullPage();
	}

	protected function applyOutputFormatting(string $property, mixed $value): mixed
	{
		if ($value === null || $value === '') {
			return $value;
		}

		$isFormattedPage = $this->page instanceof Page && $this->page->id > 0 && $this->page->of();
		if (!$isFormattedPage) {
			return $value;
		}

		// Format ISO-8601 datetime strings when dateOutputFormat is configured
		if (is_string($value) && isset($this->datetimeFields[$property])) {
			$fmt = $this->datetimeFields[$property]['dateOutputFormat'];
			if ($fmt !== '') {
				$ts = strtotime($value);
				if ($ts !== false) {
					return (string) wireDate($fmt, $ts);
				}
			}
		}

		if (!$this->useEntityEncoding()) {
			return $value;
		}

		if (in_array($property, $this->htmlFields, true)) {
			return $value;
		}

		if (is_string($value)) {
			return $this->wire()->sanitizer->entities($value);
		}

		if (is_array($value)) {
			$encoded = [];
			$sanitizer = $this->wire()->sanitizer;
			foreach ($value as $k => $v) {
				$encoded[$k] = is_string($v) ? $sanitizer->entities($v) : $v;
			}

			return $encoded;
		}

		return $value;
	}

	protected function useEntityEncoding(): bool
	{
		return $this->field instanceof Field
			&& (bool) $this->field->get('useEntityEncode')
			&& $this->page instanceof Page
			&& $this->page->id > 0
			&& $this->page->of();
	}

	/**
	 * Extract strictly positive integer page IDs from scalar, CSV, array, Page, or PageArray inputs.
	 *
	 * @return list<int>
	 */
	public static function extractPositivePageIds(mixed $value): array
	{
		if ($value instanceof Page) {
			return $value->id > 0 ? [(int) $value->id] : [];
		}

		if ($value instanceof PageArray) {
			$ids = [];
			foreach ($value as $item) {
				if ($item->id > 0) {
					$ids[] = (int) $item->id;
				}
			}

			return array_values(array_unique($ids));
		}

		if (is_int($value)) {
			return $value > 0 ? [$value] : [];
		}

		if (is_string($value)) {
			$trimmed = trim($value);
			if ($trimmed === '' || preg_match('/^\d+(?:\s*,\s*\d+)*$/', $trimmed) !== 1) {
				return [];
			}

			$ids = [];
			foreach (explode(',', $trimmed) as $part) {
				$id = (int) trim($part);
				if ($id > 0) {
					$ids[] = $id;
				}
			}

			return array_values(array_unique($ids));
		}

		if (is_array($value)) {
			$ids = [];
			foreach ($value as $item) {
				foreach (self::extractPositivePageIds($item) as $id) {
					$ids[] = $id;
				}
			}

			return array_values(array_unique($ids));
		}

		return [];
	}

	/**
	 * @param mixed $items
	 * @return list<string>
	 */
	private static function normalizeStringList(mixed $items): array
	{
		if (!is_array($items)) {
			return [];
		}
		$normalized = [];
		foreach ($items as $item) {
			if (is_string($item) && $item !== '') {
				$normalized[] = $item;
			}
		}

		return array_values(array_unique($normalized));
	}

	/**
	 * @param mixed $items
	 * @return array<string, int>
	 */
	private static function normalizeIntMap(mixed $items): array
	{
		if (!is_array($items)) {
			return [];
		}
		$normalized = [];
		foreach ($items as $key => $value) {
			if (is_string($key) && is_numeric($value)) {
				$normalized[$key] = (int) $value;
			}
		}

		return $normalized;
	}

	/**
	 * @param mixed $items
	 * @return array<string, string>
	 */
	private static function normalizeStringMap(mixed $items): array
	{
		if (!is_array($items)) {
			return [];
		}
		$normalized = [];
		foreach ($items as $key => $value) {
			if (is_string($key) && is_string($value)) {
				$normalized[$key] = $value;
			}
		}

		return $normalized;
	}

	/**
	 * @param mixed $items
	 * @return array<string, array<string, mixed>>
	 */
	private static function normalizeNestedMap(mixed $items): array
	{
		if (!is_array($items)) {
			return [];
		}
		$normalized = [];
		foreach ($items as $key => $value) {
			if (is_string($key) && is_array($value)) {
				$normalized[$key] = $value;
			}
		}

		return $normalized;
	}

	/**
	 * @param mixed $items
	 * @return array<string, array<string|int, string>>
	 */
	private static function normalizeOptionsMap(mixed $items): array
	{
		if (!is_array($items)) {
			return [];
		}
		$normalized = [];
		foreach ($items as $key => $opts) {
			if (!is_string($key) || !is_array($opts)) {
				continue;
			}
			$clean = [];
			foreach ($opts as $ok => $ov) {
				if (is_scalar($ov)) {
					$clean[$ok] = (string) $ov;
				}
			}
			$normalized[$key] = $clean;
		}

		return $normalized;
	}
}
