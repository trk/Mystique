<?php

declare(strict_types=1);

namespace Totoglu\Mystique;

use ProcessWire\Field;
use ProcessWire\FieldtypeMystique;
use ProcessWire\FieldtypeTextarea;
use ProcessWire\Inputfield;
use ProcessWire\InputfieldCheckbox;
use ProcessWire\InputfieldDatetime;
use ProcessWire\InputfieldFile;
use ProcessWire\InputfieldFloat;
use ProcessWire\InputfieldImage;
use ProcessWire\InputfieldInteger;
use ProcessWire\InputfieldPage;
use ProcessWire\InputfieldWrapper;
use ProcessWire\Language;
use ProcessWire\Languages;
use ProcessWire\Notice;
use ProcessWire\Page;
use ProcessWire\PageArray;
use ProcessWire\Pagefiles;
use ProcessWire\Pageimages;
use ProcessWire\Wire;
use Totoglu\Mystique\Files\MystiqueFilesManager;
use Totoglu\Mystique\Schema\ResourceRegistry;

/**
 * Builds ProcessWire `Inputfield` trees, expands `@fieldset:` references, rewrites
 * `showIf`/`requiredIf` dependencies, binds HostPage media fields, and extracts
 * typed subfield metadata from Mystique resource definitions.
 */
class FormManager extends Wire
{
	public const string PROPERTY_NAME_SETTING = '_mystique_property_name';

	public const string PARENT_INPUTFIELD_SETTING = '_mystique_parent';

	public const string TAB_MARKER_SETTING = '_mystique_tab';

	/** @var array<string, string> */
	private const array SHORTHAND_TYPE_MAP = [
		'tinymce' => 'InputfieldTinyMCE',
		'ckeditor' => 'InputfieldCKEditor',
		'asmselect' => 'InputfieldAsmSelect',
		'asm_select' => 'InputfieldAsmSelect',
		'pageautocomplete' => 'InputfieldPageAutocomplete',
		'page_autocomplete' => 'InputfieldPageAutocomplete',
		'pagelistselect' => 'InputfieldPageListSelect',
		'page_list_select' => 'InputfieldPageListSelect',
		'pagelistselectmultiple' => 'InputfieldPageListSelectMultiple',
		'page_list_select_multiple' => 'InputfieldPageListSelectMultiple',
		'togglecheckbox' => 'InputfieldToggleCheckbox',
		'toggle_checkbox' => 'InputfieldToggleCheckbox',
		'fonticonpicker' => 'InputfieldFontIconPicker',
		'iconpicker' => 'InputfieldFontIconPicker',
		'icon_picker' => 'InputfieldFontIconPicker',
		'selectmultiple' => 'InputfieldSelectMultiple',
		'select_multiple' => 'InputfieldSelectMultiple',
		'url' => 'InputfieldURL',
		'fieldsettabopen' => 'InputfieldFieldsetTabOpen',
		'fieldsettabclose' => 'InputfieldFieldsetTabClose',
		'fieldsetclose' => 'InputfieldFieldsetClose',
	];

	/**
	 * @var array{
	 *     fields: array<string|int, mixed>,
	 *     prefix: string,
	 *     suffix: string,
	 *     checkboxInputs: list<string>,
	 *     noValueInputs: list<string>,
	 *     schemaHash: string
	 * }
	 */
	protected array $resource = [
		'fields' => [],
		'prefix' => '',
		'suffix' => '',
		'checkboxInputs' => [
			'InputfieldCheckbox',
			'InputfieldToggle',
		],
		'noValueInputs' => [
			'InputfieldFieldset',
			'InputfieldMarkup',
			'InputfieldButton',
			'InputfieldForm',
			'InputfieldFieldsetTabOpen',
			'InputfieldFieldsetTabClose',
			'tab',
		],
		'schemaHash' => '',
	];

	protected ?Page $page = null;

	protected ?Field $field = null;

	protected bool $initialized = false;

	/** @var array<string, array<string, mixed>> */
	protected array $fields = [];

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
	protected array $integerFields = [];

	/** @var list<string> */
	protected array $floatFields = [];

	/** @var list<string> */
	protected array $htmlFields = [];

	/** @var list<string> */
	protected array $requiredFields = [];

	/** @var array<string, array<string|int, string>> */
	protected array $selectOptions = [];

	/** @var array<string, mixed> */
	protected array $values = [];

	/** @var array<string, mixed> */
	protected array $defaults = [];

	/** @var array<string, string> */
	protected array $labels = [];

	/** @var array<string, string> */
	protected array $checkboxLabels = [];

	/** @var array<string, string> */
	protected array $descriptions = [];

	/** @var array<string, string> */
	protected array $notes = [];

	/** @var array<string, string> Map of full input name => property name */
	protected array $inputNameMap = [];

	/** @var array<string, Inputfield>|null */
	protected ?array $flatInputfields = null;

	/**
	 * @param array<string, mixed> $resource Resource configuration ('fields', 'prefix', 'suffix', etc.)
	 * @param array<string, mixed> $values Current subfield values keyed by subfield name
	 */
	public function __construct(
		array $resource = [],
		array $values = [],
		?Page $page = null,
		?Field $field = null,
	) {
		parent::__construct();

		$this->page = $page;
		$this->field = $field;

		if (isset($resource['fields']) && is_array($resource['fields'])) {
			$this->resource['fields'] = $resource['fields'];
		}
		if (isset($resource['prefix']) && is_string($resource['prefix'])) {
			$this->resource['prefix'] = $resource['prefix'];
		}
		if (isset($resource['suffix']) && is_string($resource['suffix'])) {
			$this->resource['suffix'] = $resource['suffix'];
		}
		if (isset($resource['schemaHash']) && is_string($resource['schemaHash'])) {
			$this->resource['schemaHash'] = $resource['schemaHash'];
		}
		if (isset($resource['checkboxInputs']) && is_array($resource['checkboxInputs'])) {
			$this->resource['checkboxInputs'] = array_values(array_filter(
				$resource['checkboxInputs'],
				static fn(mixed $item): bool => is_string($item) && $item !== ''
			));
		}
		if (isset($resource['noValueInputs']) && is_array($resource['noValueInputs'])) {
			$this->resource['noValueInputs'] = array_values(array_filter(
				$resource['noValueInputs'],
				static fn(mixed $item): bool => is_string($item) && $item !== ''
			));
		}

		$this->values = $values;
	}

	/**
	 * Normalize shorthand inputfield types (e.g. "text" -> "InputfieldText", "tinymce" -> "InputfieldTinyMCE").
	 */
	public static function normalizeInputfieldType(string $type): string
	{
		$trimmed = trim($type);
		$lower = strtolower($trimmed);
		if ($lower === 'tab') {
			return 'tab';
		}

		$shortKey = str_starts_with($lower, 'inputfield') ? substr($lower, strlen('inputfield')) : $lower;
		if (isset(self::SHORTHAND_TYPE_MAP[$shortKey])) {
			return self::SHORTHAND_TYPE_MAP[$shortKey];
		}

		if (!str_starts_with($trimmed, 'Inputfield')) {
			return 'Inputfield' . ucfirst($trimmed);
		}

		return $trimmed;
	}

	/**
	 * Lazily prepare fields once wired to ProcessWire.
	 */
	protected function ensureInitialized(): void
	{
		if ($this->initialized) {
			return;
		}

		$this->initialized = true;

		$rawFields = $this->resource['fields'];
		if (self::containsFieldsetReference($rawFields)) {
			/** @var ResourceRegistry $registry */
			$registry = $this->wire(new ResourceRegistry());
			$deps = [];
			$rawFields = $registry->getExpander()->expand($rawFields, $this->page, $this->field, null, [], $deps);
		}

		$this->fields = $this->prepareFields($rawFields);
	}

	/**
	 * Normalize raw resource field definitions and extract typed metadata.
	 *
	 * @param array<string|int, mixed> $fields
	 * @return array<string, array<string, mixed>>
	 */
	protected function prepareFields(array $fields = []): array
	{
		$data = [];
		$modules = $this->wire()->modules;
		$pages = $this->wire()->pages;
		$languages = $this->wire()->languages;

		foreach ($fields as $key => $rawField) {
			if (!is_array($rawField)) {
				continue;
			}

			$field = $rawField;
			$name = isset($field['name']) && is_string($field['name']) && $field['name'] !== ''
				? $field['name']
				: (string) $key;
			$field['name'] = $name;

			$rawType = isset($field['type']) && is_string($field['type']) && $field['type'] !== ''
				? $field['type']
				: 'text';
			$rawFallback = isset($field['type_fallback']) && is_string($field['type_fallback'])
				? $field['type_fallback']
				: '';

			unset($field['type'], $field['type_fallback']);

			$type = self::normalizeInputfieldType($rawType);
			$typeFallback = $rawFallback !== '' ? self::normalizeInputfieldType($rawFallback) : '';

			if ($type === 'tab') {
				$field['type'] = 'tab';
			} elseif ($modules->isInstalled($type)) {
				$field['type'] = $type;
			} elseif ($typeFallback !== '' && $modules->isInstalled($typeFallback)) {
				$field['type'] = $typeFallback;
				$type = $typeFallback;
			} else {
				continue;
			}

			if (isset($field['label']) && is_string($field['label'])) {
				$this->labels[$name] = $field['label'];
			}
			if (isset($field['checkboxLabel']) && is_string($field['checkboxLabel'])) {
				$this->checkboxLabels[$name] = $field['checkboxLabel'];
			}
			if (isset($field['description']) && is_string($field['description'])) {
				$this->descriptions[$name] = $field['description'];
			}
			if (isset($field['notes']) && is_string($field['notes'])) {
				$this->notes[$name] = $field['notes'];
			}

			if (!in_array($type, $this->resource['noValueInputs'], true)) {
				if (!empty($field['required'])) {
					$this->requiredFields[] = $name;
				}

				// Normalize indexed list options (['Red', 'Blue'] -> ['Red' => 'Red', 'Blue' => 'Blue'])
				if (isset($field['options']) && is_array($field['options'])) {
					$normalizedOpts = self::normalizeOptionsList($field['options']);
					$field['options'] = $normalizedOpts;
					$this->selectOptions[$name] = $normalizedOpts;
				}

				$defaultValue = null;
				if (array_key_exists('value', $field)) {
					$defaultValue = $field['value'];
				} elseif (array_key_exists('defaultValue', $field)) {
					$defaultValue = $field['defaultValue'];
				}

				$value = array_key_exists($name, $this->values) ? $this->values[$name] : $defaultValue;

				if ($defaultValue !== null) {
					$this->defaults[$name] = $defaultValue;
				}

				$this->values[$name] = $value ?? '';

				if ($type === 'InputfieldPage') {
					$derefAsPage = 0;
					if (isset($field['set']) && is_array($field['set']) && isset($field['set']['derefAsPage']) && is_numeric($field['set']['derefAsPage'])) {
						$derefAsPage = (int) $field['set']['derefAsPage'];
					} elseif (isset($field['derefAsPage']) && is_numeric($field['derefAsPage'])) {
						$derefAsPage = (int) $field['derefAsPage'];
					}
					$this->pageFields[] = $name;
					$this->pageFieldsAsPage[$name] = $derefAsPage;
					if (!isset($field['set']) || !is_array($field['set'])) {
						$field['set'] = [];
					}
					$field['set']['derefAsPage'] = $derefAsPage;

					$value = $this->resolvePageInputValue($value, $derefAsPage, $pages);
				} elseif ($type === 'InputfieldImage' || $type === 'InputfieldFile') {
					$isImage = $type === 'InputfieldImage';
					if ($isImage) {
						$this->imageFields[] = $name;
					} else {
						$this->fileFields[] = $name;
					}
					$mediaSettings = self::extractMediaSettings($field);
					$this->mediaFieldSettings[$name] = $mediaSettings;
					$value = $this->resolveMediaInputValue($name, $value, $isImage, $mediaSettings);
				} elseif ($type === 'InputfieldDatetime') {
					$useTime = !empty($field['timeInputFormat'])
						|| !empty($field['timeSelectFormat'])
						|| !empty($field['timeInputSelect'])
						|| (($field['htmlType'] ?? '') === 'time');
					$outputFmt = '';
					if (isset($field['dateOutputFormat']) && is_string($field['dateOutputFormat']) && $field['dateOutputFormat'] !== '') {
						$outputFmt = $field['dateOutputFormat'];
					} elseif (isset($field['dateInputFormat']) && is_string($field['dateInputFormat']) && $field['dateInputFormat'] !== '') {
						$outputFmt = $field['dateInputFormat'];
					}
					$this->datetimeFields[$name] = [
						'useTime' => $useTime,
						'dateOutputFormat' => $outputFmt,
					];
				} elseif ($type === 'InputfieldInteger') {
					$this->integerFields[] = $name;
				} elseif ($type === 'InputfieldFloat') {
					$this->floatFields[] = $name;
				}

				if (
					in_array($type, ['InputfieldTinyMCE', 'InputfieldCKEditor'], true)
					|| (isset($field['contentType']) && is_numeric($field['contentType']) && (int) $field['contentType'] >= FieldtypeTextarea::contentTypeHTML)
				) {
					$this->htmlFields[] = $name;
				}

				$field['value'] = $value;

				if (!empty($field['useLanguages'])) {
					$this->languageFields[] = $name;

					if ($languages instanceof Languages) {
						foreach ($languages as $language) {
							if (!$language instanceof Language || $language->isDefault()) {
								continue;
							}

							$langKey = $name . $language->id;
							$langDefault = null;
							if (array_key_exists('value' . $language->id, $field)) {
								$langDefault = $field['value' . $language->id];
							} elseif (array_key_exists('defaultValue' . $language->id, $field)) {
								$langDefault = $field['defaultValue' . $language->id];
							}

							$langValue = array_key_exists($langKey, $this->values)
								? $this->values[$langKey]
								: $langDefault;

							if ($langDefault !== null) {
								$this->defaults[$langKey] = $langDefault;
							}

							$normalizedLangValue = $langValue ?? '';
							$this->values[$langKey] = $normalizedLangValue;
							$field['value' . $language->id] = $normalizedLangValue;
						}
					}
				}

				if (in_array($type, $this->resource['checkboxInputs'], true)) {
					$this->checkboxFields[] = $name;
					if (!empty($field['value'])) {
						if (!isset($field['attrs']) || !is_array($field['attrs'])) {
							$field['attrs'] = [];
						}
						if (!array_key_exists('checked', $field['attrs'])) {
							$field['attrs']['checked'] = 'checked';
						}
					}
				}

				$this->inputFields[] = $name;
				$fullInputName = $this->buildInputName($name);
				$this->inputNameMap[$fullInputName] = $name;
			}

			if (isset($field['children'])) {
				if (is_array($field['children']) && $field['children'] !== []) {
					$field['children'] = $this->prepareFields($field['children']);
				} else {
					unset($field['children']);
				}
			}

			$data[$name] = $field;
		}

		return $data;
	}

	/**
	 * Build the full HTML input name for a subfield using configured prefix/suffix.
	 */
	public function buildInputName(string $propertyName): string
	{
		return $this->resource['prefix'] . $propertyName . $this->resource['suffix'];
	}

	/**
	 * Hydrate `InputfieldPage` values safely using positive integer IDs only.
	 */
	protected function resolvePageInputValue(mixed $value, int $derefAsPage, \ProcessWire\Pages $pages): Page|PageArray|false
	{
		if ($derefAsPage === 0) {
			if ($value instanceof PageArray) {
				return $value;
			}

			$ids = MystiqueValue::extractPositivePageIds($value);
			if ($ids === []) {
				/** @var PageArray $empty */
				$empty = $this->wire(new PageArray());
				return $empty;
			}

			return $pages->getByIDs($ids);
		}

		if ($value instanceof Page && $value->id > 0) {
			return $value;
		}

		$ids = MystiqueValue::extractPositivePageIds($value);
		if ($ids !== []) {
			$page = $pages->get($ids[0]);
			if ($page->id > 0) {
				return $page;
			}
		}

		if ($derefAsPage === 1) {
			return false;
		}

		return $pages->newNullPage();
	}

	/**
	 * Hydrate `InputfieldImage` / `InputfieldFile` values as `Pageimages` / `Pagefiles` bound to `MystiqueFileHost`.
	 *
	 * @param array<string, mixed> $mediaSettings
	 */
	protected function resolveMediaInputValue(
		string $subfieldName,
		mixed $value,
		bool $isImage,
		array $mediaSettings,
	): Pageimages|Pagefiles {
		if ($isImage && $value instanceof Pageimages) {
			return $value;
		}
		if (!$isImage && $value instanceof Pagefiles) {
			return $value;
		}

		$hostPageId = $this->page instanceof Page ? (int) $this->page->id : 0;
		$fieldName = $this->field instanceof Field && $this->field->name !== '' ? $this->field->name : 'mystique';

		$storedItems = [];
		if (is_array($value)) {
			foreach ($value as $item) {
				if (is_array($item)) {
					$storedItems[] = $item;
				} elseif (is_string($item) && $item !== '') {
					$storedItems[] = ['name' => basename($item)];
				}
			}
		} elseif (is_string($value) && $value !== '') {
			$storedItems[] = ['name' => basename($value)];
		}

		return MystiqueFilesManager::createPagefiles(
			$hostPageId,
			$fieldName,
			$subfieldName,
			$isImage,
			$mediaSettings,
			$storedItems,
			$this
		);
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public function getFields(): array
	{
		$this->ensureInitialized();
		return $this->fields;
	}

	/**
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
	 *     integerFields: list<string>,
	 *     floatFields: list<string>,
	 *     htmlFields: list<string>,
	 *     fieldLabels: array<string, string>,
	 *     selectOptions: array<string, array<string|int, string>>,
	 *     schemaHash: string
	 * }
	 */
	public function getFieldTypes(): array
	{
		$this->ensureInitialized();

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
			'integerFields' => $this->integerFields,
			'floatFields' => $this->floatFields,
			'htmlFields' => $this->htmlFields,
			'fieldLabels' => $this->labels,
			'selectOptions' => $this->selectOptions,
			'schemaHash' => $this->resource['schemaHash'],
		];
	}

	/**
	 * @return list<string>
	 */
	public function getInputFields(): array
	{
		$this->ensureInitialized();
		return $this->inputFields;
	}

	/**
	 * @return list<string>
	 */
	public function getLanguageFields(): array
	{
		$this->ensureInitialized();
		return $this->languageFields;
	}

	/**
	 * @return list<string>
	 */
	public function getCheckboxFields(): array
	{
		$this->ensureInitialized();
		return $this->checkboxFields;
	}

	/**
	 * @return list<string>
	 */
	public function getPageFields(): array
	{
		$this->ensureInitialized();
		return $this->pageFields;
	}

	/**
	 * @return array<string, int>
	 */
	public function getPageFieldsAsPage(): array
	{
		$this->ensureInitialized();
		return $this->pageFieldsAsPage;
	}

	/**
	 * @return list<string>
	 */
	public function getImageFields(): array
	{
		$this->ensureInitialized();
		return $this->imageFields;
	}

	/**
	 * @return list<string>
	 */
	public function getFileFields(): array
	{
		$this->ensureInitialized();
		return $this->fileFields;
	}

	/**
	 * @return list<string>
	 */
	public function getRequiredFields(): array
	{
		$this->ensureInitialized();
		return $this->requiredFields;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getValues(): array
	{
		$this->ensureInitialized();
		return $this->values;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getDefaults(): array
	{
		$this->ensureInitialized();
		return $this->defaults;
	}

	/**
	 * @return array<string, string>
	 */
	public function getLabels(): array
	{
		$this->ensureInitialized();
		return $this->labels;
	}

	/**
	 * @return array<string, string>
	 */
	public function getCheckboxLabels(): array
	{
		$this->ensureInitialized();
		return $this->checkboxLabels;
	}

	/**
	 * @return array<string, string>
	 */
	public function getDescriptions(): array
	{
		$this->ensureInitialized();
		return $this->descriptions;
	}

	/**
	 * @return array<string, string>
	 */
	public function getNotes(): array
	{
		$this->ensureInitialized();
		return $this->notes;
	}

	/**
	 * Return all generated leaf/container Inputfields indexed by their original subfield property name.
	 *
	 * @return array<string, Inputfield>
	 */
	public function getFlatInputfields(): array
	{
		if ($this->flatInputfields === null) {
			$this->generateFields();
		}

		return $this->flatInputfields ?? [];
	}

	/**
	 * Return the generated `Inputfield` for a single subfield property name, or null if not found.
	 */
	public function getPropertyInputfield(string $propertyName): ?Inputfield
	{
		$flat = $this->getFlatInputfields();

		return $flat[$propertyName] ?? null;
	}

	/**
	 * Instantiate and configure a ProcessWire `Inputfield` from a normalized field spec.
	 *
	 * @param array<string, mixed> $field
	 */
	protected function generateInput(array $field, ?Inputfield $parentInputfield = null): Inputfield
	{
		$propertyName = is_string($field['name'] ?? null) ? $field['name'] : '';
		$type = is_string($field['type'] ?? null) ? $field['type'] : 'InputfieldText';
		unset($field['type'], $field['children']);

		$isTab = $type === 'tab';
		$moduleType = $isTab ? 'InputfieldFieldset' : $type;

		/** @var Inputfield $input */
		$input = $this->wire()->modules->get($moduleType);

		$fullInputName = $this->buildInputName($propertyName);
		$field['name'] = $fullInputName;

		if ($isTab) {
			$input->set(self::TAB_MARKER_SETTING, true);
		}

		$input->set(self::PROPERTY_NAME_SETTING, $propertyName);
		if ($parentInputfield instanceof Inputfield) {
			$input->set(self::PARENT_INPUTFIELD_SETTING, $parentInputfield);
		}

		if ($this->field instanceof Field) {
			$input->hasField = $this->field;
			if ($this->field->type instanceof FieldtypeMystique) {
				$input->hasFieldtype = $this->field->type;
			}
		}
		if ($this->page instanceof Page) {
			$input->hasPage = $this->page;
		}

		foreach ($field as $property => $value) {
			if ($property === 'showIf' || $property === 'requiredIf') {
				$rewritten = $this->rewriteDependency($value);
				if ($rewritten !== '') {
					$input->set($property, $rewritten);
					if ($property === 'requiredIf') {
						$input->required = true;
					}
				}
			} elseif ($property === 'set' && is_array($value)) {
				foreach ($value as $prop => $val) {
					$input->set((string) $prop, $val);
				}
			} elseif (($property === 'attrs' || $property === 'attr') && is_array($value)) {
				foreach ($value as $prop => $val) {
					$input->attr((string) $prop, $val);
				}
			} elseif (($property === 'wrapAttrs' || $property === 'wrapAttr') && is_array($value)) {
				foreach ($value as $prop => $val) {
					$input->wrapAttr((string) $prop, (string) $val);
				}
			} elseif ($property === 'value') {
				$input->setAttribute('value', $value);
			} elseif (str_starts_with($property, 'value')) {
				$input->attr($property, $value);
			} else {
				$input->set($property, $value);
			}
		}

		if ($input instanceof InputfieldCheckbox) {
			$input->autocheck = 1;
		} elseif ($input instanceof InputfieldPage) {
			$innerClass = (string) $input->get('inputfield');
			if ($innerClass !== '' && stripos($innerClass, 'Inputfield') !== 0) {
				$input->set('inputfield', 'Inputfield' . ucfirst($innerClass));
			}
		} elseif ($input instanceof InputfieldFile) {
			$pagefilesVal = $input->attr('value');
			if ($pagefilesVal instanceof Pagefiles) {
				$hostPage = $pagefilesVal->page;
				$input->hasPage = $hostPage;
				$virtualField = $pagefilesVal->field;
				if ($virtualField instanceof Field) {
					$input->hasField = $virtualField;
					if ($virtualField->type !== null) {
						$input->hasFieldtype = $virtualField->type;
					}
				}
				$input->set('destinationPath', $pagefilesVal->path());
			}
		}

		$cls = $input->getSetting('inputfieldClass');
		if (is_string($cls) && $cls !== '' && !str_starts_with($cls, 'Inputfield')) {
			$input->set('inputfieldClass', 'Inputfield' . ucfirst($cls));
		}

		if ($propertyName !== '') {
			if ($this->flatInputfields === null) {
				$this->flatInputfields = [];
			}
			$this->flatInputfields[$propertyName] = $input;
		}

		$input->resetTrackChanges(true);

		return $input;
	}

	/**
	 * Rewrite `showIf` or `requiredIf` (array or ProcessWire selector string) to use prefixed input names.
	 */
	protected function rewriteDependency(mixed $dependency): string
	{
		if (is_array($dependency)) {
			$conditions = [];
			foreach ($dependency as $condField => $condition) {
				$targetName = $this->buildInputName((string) $condField);
				$conditions[] = $targetName . (string) $condition;
			}

			return implode(',', $conditions);
		}

		if (!is_string($dependency) || trim($dependency) === '') {
			return '';
		}

		$result = $dependency;
		$props = array_values(array_unique($this->inputFields));
		usort($props, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

		foreach ($props as $prop) {
			$fullName = $this->buildInputName($prop);
			if ($fullName === $prop || !str_contains($result, $prop)) {
				continue;
			}
			$quoted = preg_quote($prop, '/');
			$updated = preg_replace('/(?<![A-Za-z0-9_])' . $quoted . '(?=[!=^$<>~*%.])/', $fullName, $result);
			if (is_string($updated)) {
				$result = $updated;
			}
		}

		return $result;
	}

	/**
	 * @param array<string, array<string, mixed>> $fields
	 * @return array<string, Inputfield>
	 */
	protected function generateList(array $fields): array
	{
		$data = [];

		foreach ($fields as $field) {
			$input = $this->generateInput($field);

			if (isset($field['children']) && is_array($field['children']) && $input instanceof InputfieldWrapper) {
				$this->populateContainer($field['children'], $input);
			}

			$name = is_string($field['name'] ?? null) ? $field['name'] : '';
			$data[$name] = $input;
		}

		return $data;
	}

	/**
	 * @param array<string, array<string, mixed>> $fields
	 */
	protected function populateContainer(array $fields, InputfieldWrapper $container): InputfieldWrapper
	{
		foreach ($fields as $field) {
			$input = $this->generateInput($field, $container);

			if (isset($field['children']) && is_array($field['children']) && $input instanceof InputfieldWrapper) {
				$this->populateContainer($field['children'], $input);
			}

			$container->add($input);
		}

		return $container;
	}

	/**
	 * Generate all configured fields inside an `InputfieldWrapper` and detect template field collisions.
	 */
	public function generateFields(?InputfieldWrapper $container = null): InputfieldWrapper
	{
		$this->ensureInitialized();
		$this->flatInputfields = [];

		if ($container === null) {
			/** @var InputfieldWrapper $container */
			$container = $this->wire(new InputfieldWrapper());
		}

		$this->populateContainer($this->fields, $container);

		if ($this->wire()->config->admin && $this->field instanceof Field) {
			$this->detectFieldNameCollisions($container);
		}

		return $container;
	}

	/**
	 * Generate all top-level `Inputfield` instances indexed by subfield name.
	 *
	 * @return array<string, Inputfield>
	 */
	public function generateFieldsArray(): array
	{
		$this->ensureInitialized();
		$this->flatInputfields = [];

		return $this->generateList($this->fields);
	}

	/**
	 * Render all generated Inputfields to HTML.
	 */
	public function render(): string
	{
		$output = '';

		foreach ($this->generateFieldsArray() as $field) {
			$output .= $field->render();
		}

		return $output;
	}

	/**
	 * Warn admins if a generated Mystique subfield input name collides with an existing template field.
	 */
	protected function detectFieldNameCollisions(InputfieldWrapper $wrapper): void
	{
		$fields = $this->wire()->fields;
		$fieldgroup = ($this->page instanceof Page && $this->page->id > 0 && $this->page->template instanceof \ProcessWire\Template)
			? $this->page->template->fieldgroup
			: null;

		foreach ($wrapper->getAll() as $child) {
			if (!$child instanceof Inputfield) {
				continue;
			}
			$inputName = $child->attr('name');
			if (!is_string($inputName) || $inputName === '') {
				continue;
			}
			$collision = $fieldgroup !== null
				? ($fieldgroup->hasField($inputName) ? $fieldgroup->getField($inputName) : null)
				: $fields->get($inputName);

			if ($collision instanceof Field && $this->field instanceof Field && $collision->id !== $this->field->id) {
				$this->warning(sprintf(
					$this->_('Mystique field "%1$s" subfield "%2$s" collides with existing field "%3$s" — please rename one of them.'),
					$this->field->label !== '' ? $this->field->label : $this->field->name,
					$inputName,
					$collision->name
				), Notice::noGroup);
			}
		}
	}

	/**
	 * @param array<string|int, mixed> $fields
	 */
	private static function containsFieldsetReference(array $fields): bool
	{
		foreach ($fields as $spec) {
			if (is_string($spec) && str_starts_with(trim($spec), '@fieldset:')) {
				return true;
			}
			if (!is_array($spec)) {
				continue;
			}
			if (isset($spec['import']) && is_string($spec['import']) && trim($spec['import']) !== '') {
				return true;
			}
			foreach (['children', 'fields'] as $childKey) {
				if (!isset($spec[$childKey])) {
					continue;
				}
				if (is_string($spec[$childKey]) && str_starts_with(trim($spec[$childKey]), '@fieldset:')) {
					return true;
				}
				if (is_array($spec[$childKey]) && self::containsFieldsetReference($spec[$childKey])) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param array<mixed> $options
	 * @return array<string|int, string>
	 */
	private static function normalizeOptionsList(array $options): array
	{
		$isList = array_is_list($options);
		$normalized = [];

		foreach ($options as $k => $v) {
			if (!is_scalar($v)) {
				continue;
			}
			$valStr = (string) $v;
			if ($isList) {
				$normalized[$valStr] = $valStr;
			} else {
				$normalized[$k] = $valStr;
			}
		}

		return $normalized;
	}

	/**
	 * Extract image/file configuration settings from a subfield definition.
	 *
	 * @param array<string, mixed> $field
	 * @return array<string, mixed>
	 */
	private static function extractMediaSettings(array $field): array
	{
		$keys = [
			'extensions',
			'maxFiles',
			'maxFilesize',
			'descriptionRows',
			'useTags',
			'focusMode',
			'defaultGridSize',
			'gridMode',
			'overwrite',
			'noLang',
		];

		$settings = [];
		foreach ($keys as $k) {
			if (array_key_exists($k, $field)) {
				$settings[$k] = $field[$k];
			} elseif (isset($field['set']) && is_array($field['set']) && array_key_exists($k, $field['set'])) {
				$settings[$k] = $field['set'][$k];
			}
		}

		return $settings;
	}
}
