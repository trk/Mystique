<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Mystique\FormManager;
use Totoglu\Mystique\Files\MystiqueFilesManager;
use Totoglu\Mystique\MystiqueValue;

/**
 * Admin Inputfield rendering config-driven dynamic subfields for `FieldtypeMystique`.
 *
 * Delegates rendering, `renderReady()` asset loading, and `processInput()` validation
 * (`required`, `requiredIf`, `showIf`, multi-language, page, media, datetime) to real
 * ProcessWire child `Inputfield` instances inside an `InputfieldWrapper`.
 *
 * @property string $resource
 * @property bool $allowImport
 * @property bool $allowExport
 * @property bool $useJson
 * @property string $jsonString
 * @property int $hideWrap
 * @property bool $useEntityEncode
 * @property string $dataType
 */
class InputfieldMystique extends Inputfield
{
	private const int MAX_IMPORT_BYTES = 1_048_576;

	protected ?FieldtypeMystique $fieldtype = null;

	private ?Field $field = null;

	private ?Page $editedPage = null;

	/**
	 * Per-instance cache of the built form bundle so `renderReady()` and `___render()` share one build.
	 *
	 * @var array{
	 *     resource: array{path: string, caller: string, base: string, name: string, title: string, fields: array<string, array<string, mixed>>, schemaHash: string, isDynamic: bool},
	 *     formManager: FormManager,
	 *     wrapper: InputfieldWrapper,
	 *     value: MystiqueValue
	 * }|null
	 */
	private ?array $cachedBundle = null;

	public function __construct(?FieldtypeMystique $fieldtype = null)
	{
		self::ensureMystiqueLoaded();
		parent::__construct();
		self::ensureMystiqueLoaded($this);

		if ($fieldtype !== null) {
			$this->fieldtype = $fieldtype;
		}

		$this->set('resource', '');
		$this->set('allowImport', false);
		$this->set('allowExport', false);
		$this->set('useJson', false);
		$this->set('jsonString', '');
		$this->set('hideWrap', 0);
		$this->set('useEntityEncode', false);
		$this->set('dataType', 'longtext');
	}

	public function wired(): void
	{
		parent::wired();
		self::ensureMystiqueLoaded($this);
	}

	private static function ensureMystiqueLoaded(?Wire $context = null): void
	{
		$pw = $context !== null ? $context->wire() : ProcessWire::getCurrentInstance();
		if ($pw instanceof ProcessWire && $pw->modules->isInstalled('Mystique')) {
			$pw->modules->getModule('Mystique', ['noPermissionCheck' => true, 'noInstall' => true, 'noThrow' => true]);
		}
	}

	public function setFieldtype(FieldtypeMystique $fieldtype): self
	{
		$this->fieldtype = $fieldtype;
		return $this;
	}

	public function getFieldtype(): FieldtypeMystique
	{
		if ($this->fieldtype === null) {
			/** @var FieldtypeMystique $fieldtype */
			$fieldtype = $this->wire()->modules->get('FieldtypeMystique');
			$this->fieldtype = $fieldtype;
		}

		return $this->fieldtype;
	}

	public function isEmpty(): bool
	{
		$value = $this->attr('value');
		if (!$value instanceof MystiqueValue) {
			return true;
		}

		return $value->getDataArray() === [];
	}

	public function setField(Field $field): void
	{
		$this->field = $field;
		$this->cachedBundle = null;
	}

	public function getField(): ?Field
	{
		return $this->field;
	}

	public function setEditedPage(Page $page): void
	{
		$this->editedPage = $page;
		$this->cachedBundle = null;
	}

	public function getEditedPage(): ?Page
	{
		return $this->editedPage;
	}

	/**
	 * @param array<string, mixed>|string $key
	 * @param mixed $value
	 * @return $this
	 * @throws WireException
	 */
	public function setAttribute($key, $value)
	{
		if ($key === 'value' && $value !== null && !$value instanceof MystiqueValue) {
			throw new WireException('This input only accepts a MystiqueValue for its value');
		}
		if ($key === 'value' || $key === 'name' || $key === 'id+name') {
			$this->cachedBundle = null;
		}

		return parent::setAttribute($key, $value);
	}

	/**
	 * Preload CSS/JS assets and `$config->js()` settings for this Inputfield and every nested subfield.
	 *
	 * Ensures Repeater, RepeaterMatrix, Tabs, and AJAX-collapsed fields (`collapsedYesAjax` / `collapsedTabAjax`)
	 * have all nested Inputfield scripts/styles initialized on the initial page load.
	 *
	 * @param ?Inputfield $parent
	 * @param bool $renderValueMode
	 */
	public function renderReady(?Inputfield $parent = null, $renderValueMode = false): bool
	{
		$result = false;
		$config = $this->wire()->config;
		$moduleUrl = $config->urls->siteModules . 'Mystique/';

		if ((bool) $this->get('hideWrap')) {
			$this->addClass('InputfieldMystiqueHideWrap', 'wrapClass');
			$this->description = '';
			$this->notes = '';
			$this->detail = '';
		}

		$config->styles->add($moduleUrl . 'InputfieldMystique.css');
		$config->scripts->add($moduleUrl . 'InputfieldMystique.js');

		$bundle = $this->buildFormBundle();
		if ($bundle !== null) {
			$wrapper = $bundle['wrapper'];
			if ($wrapper->renderReady($parent, $renderValueMode)) {
				$result = true;
			}
			foreach ($wrapper->getAll() as $child) {
				if ($child instanceof Inputfield && $child->renderReady($wrapper, $renderValueMode)) {
					$result = true;
				}
			}
		}

		if (parent::renderReady($parent, $renderValueMode)) {
			$result = true;
		}

		return $result;
	}

	public function ___render(): string
	{
		$page = $this->getEditedPage();
		$field = $this->getField();

		if (!$field instanceof Field || !$page instanceof Page) {
			return '';
		}

		$bundle = $this->buildFormBundle();
		if ($bundle === null) {
			return '';
		}

		$wrapper = $bundle['wrapper'];
		$value = $bundle['value'];
		$modules = $this->wire()->modules;
		$fieldLabel = $field->label !== '' ? $field->label : $field->name;
		$inputPrefix = $this->resolveBaseInputName($field);

		$isDemo = (bool) $this->wire()->config->demo;
		if (!$isDemo && (bool) $field->get('allowImport')) {
			/** @var InputfieldTextarea $import */
			$import = $modules->get('InputfieldTextarea');
			$import->collapsed = Inputfield::collapsedYes;
			$import->attr('name', $inputPrefix . '_import_data_' . $page->id);
			$import->label = sprintf($this->_('Import %s'), $fieldLabel);
			$import->description = $this->_('Paste in the data from an export.');
			$import->notes = $this->_('Copy the export data from another field then paste into the box above with CTRL-V or CMD-V.');
			$import->icon = 'paste';
			$wrapper->add($import);
		}

		if (!$isDemo && (bool) $field->get('allowExport')) {
			/** @var InputfieldTextarea $export */
			$export = $modules->get('InputfieldTextarea');
			$export->collapsed = Inputfield::collapsedYes;
			$export->attr('id+name', $inputPrefix . '_export_data_' . $page->id);
			$export->label = sprintf($this->_('Export %s'), $fieldLabel);
			$export->description = $this->_('Copy and paste this data into the "Import" box of another installation.');
			$export->notes = $this->_('Click anywhere in the box to select all export data. Once selected, copy the data with CTRL-C or CMD-C.');
			$export->icon = 'copy';
			$export->attr('value', wireEncodeJSON($value->getDataArray(), true, true));
			$export->attr('data-mystique-export', '1');
			$wrapper->add($export);
		}

		return $this->renderWrapperWithOptionalTabs($wrapper);
	}

	/**
	 * Render a clean read-only HTML summary of subfield values (used by `FieldtypeMystique::___markupValue()`).
	 */
	public function ___renderValue(): string
	{
		$bundle = $this->buildFormBundle();
		if ($bundle === null) {
			return '';
		}

		$sanitizer = $this->wire()->sanitizer;
		$items = [];

		foreach ($bundle['wrapper']->getAll() as $child) {
			if (!$child instanceof Inputfield || $child instanceof InputfieldWrapper) {
				continue;
			}
			$rawName = $child->attr('name');
			$fallbackName = is_string($rawName) ? $rawName : '';
			$label = $sanitizer->entities($child->label !== '' ? $child->label : $fallbackName);
			$rendered = (string) $child->renderValue();
			if ($rendered === '') {
				continue;
			}
			$items[] = "<li><strong>{$label}:</strong> {$rendered}</li>";
		}

		if ($items === []) {
			return '';
		}

		return '<ul class="mystique-render-value">' . implode('', $items) . '</ul>';
	}

	/**
	 * Process submitted form input through the real child `InputfieldWrapper` so `required`,
	 * `requiredIf`, `showIf`, multi-language, page, datetime, and media inputs all validate natively.
	 *
	 * @return $this
	 */
	public function ___processInput(WireInputData $input)
	{
		if ((bool) $this->wire()->config->demo) {
			return $this;
		}
		$page = $this->getEditedPage();
		$field = $this->getField();

		if (!$field instanceof Field || !$page instanceof Page) {
			return $this;
		}

		$this->cachedBundle = null;
		$bundle = $this->buildFormBundle();
		if ($bundle === null) {
			return $this;
		}

		$mystiqueValue = $bundle['value'];
		$formManager = $bundle['formManager'];
		$wrapper = $bundle['wrapper'];
		$resource = $bundle['resource'];
		$inputPrefix = $this->resolveBaseInputName($field);
		$languages = $this->wire()->languages;

		$checkboxFields = $formManager->getCheckboxFields();
		$languageFields = $formManager->getLanguageFields();
		$pageFields = $formManager->getPageFields();
		$pageFieldsAsPage = $formManager->getPageFieldsAsPage();
		$imageFields = $formManager->getImageFields();
		$fileFields = $formManager->getFileFields();

		// 1. Check optional JSON import payload first
		$importData = null;
		if ((bool) $field->get('allowImport')) {
			$rawImport = $input->get($inputPrefix . '_import_data_' . $page->id);
			if ($rawImport === null && $inputPrefix !== $field->name) {
				$rawImport = $input->get($field->name . '_import_data_' . $page->id);
			}
			if (is_string($rawImport) && trim($rawImport) !== '') {
				if (strlen($rawImport) > self::MAX_IMPORT_BYTES) {
					$this->error($this->_('Import payload exceeds the maximum allowed size.'));
				} else {
					$decoded = json_decode($rawImport, true, 64);
					if (is_array($decoded)) {
						$importData = $decoded;
					} else {
						$this->error($this->_('Import payload is not valid JSON.'));
					}
				}
			}
		}

		$values = $formManager->getValues();

		if ($importData !== null) {
			foreach ($formManager->getInputFields() as $name) {
				if (!array_key_exists($name, $importData)) {
					continue;
				}

				$imported = $importData[$name];
				if (in_array($name, $checkboxFields, true)) {
					$values[$name] = !empty($imported) ? 1 : 0;
				} elseif (in_array($name, $pageFields, true)) {
					$derefAsPage = $pageFieldsAsPage[$name] ?? 0;
					$ids = MystiqueValue::extractPositivePageIds($imported);
					$values[$name] = $derefAsPage === 0 ? $ids : ($ids[0] ?? '');
				} elseif (in_array($name, $languageFields, true)) {
					$values[$name] = is_scalar($imported) ? (string) $imported : '';
					if ($languages instanceof Languages) {
						foreach ($languages as $language) {
							if (!$language instanceof Language || $language->isDefault()) {
								continue;
							}
							$langKey = $name . $language->id;
							if (array_key_exists($langKey, $importData)) {
								$langImported = $importData[$langKey];
								$values[$langKey] = is_scalar($langImported) ? (string) $langImported : '';
							}
						}
					}
				} else {
					$values[$name] = $imported ?? '';
				}
			}
		} else {
			// 2. Delegate to ProcessWire InputfieldForm so native showIf & requiredIf delayed dependencies evaluate
			/** @var InputfieldForm $processForm */
			$processForm = $this->wire()->modules->get('InputfieldForm');
			$processForm->protectCSRF = false;
			$processForm->useDependencies = true;
			$wrapper->useDependencies = true;
			$processForm->add($wrapper);
			$processForm->processInput($input);

			foreach ($wrapper->getAll() as $child) {
				if (!$child instanceof Inputfield || $child instanceof InputfieldWrapper) {
					continue;
				}

				$propName = $child->getSetting(FormManager::PROPERTY_NAME_SETTING);
				if (!is_string($propName) || $propName === '') {
					continue;
				}

				// Propagate child validation errors (including required & requiredIf) up to InputfieldMystique
				$childErrors = $child->getErrors(true);
				foreach ($childErrors as $errMsg) {
					$childLabel = $child->label !== '' ? $child->label : $propName;
					$this->error(sprintf('%s: %s', $childLabel, (string) $errMsg));
				}

				if (in_array($propName, $imageFields, true) || in_array($propName, $fileFields, true)) {
					$mediaVal = $child->attr('value');
					if ($mediaVal instanceof Pagefiles || $mediaVal instanceof Pagefile) {
						$values[$propName] = MystiqueFilesManager::sleepPagefiles($mediaVal);
					}
				} elseif (in_array($propName, $checkboxFields, true)) {
					$values[$propName] = !empty($child->attr('value')) ? 1 : 0;
				} elseif (in_array($propName, $pageFields, true)) {
					$derefAsPage = $pageFieldsAsPage[$propName] ?? 0;
					$ids = MystiqueValue::extractPositivePageIds($child->attr('value'));
					$values[$propName] = $derefAsPage === 0 ? $ids : ($ids[0] ?? '');
				} elseif ($child instanceof InputfieldDatetime) {
					$rawDate = $child->attr('value');
					$useTime = (bool) ($child->get('timeInputFormat') || $child->get('timeSelectFormat') || $child->get('timeInputSelect') || $child->get('htmlType') === 'time');
					if (is_int($rawDate) || (is_string($rawDate) && ctype_digit($rawDate))) {
						$values[$propName] = (string) wireDate($useTime ? 'Y-m-d H:i:s' : 'Y-m-d', (int) $rawDate);
					} elseif (is_string($rawDate) && trim($rawDate) !== '') {
						$ts = strtotime($rawDate);
						$values[$propName] = $ts !== false ? (string) wireDate($useTime ? 'Y-m-d H:i:s' : 'Y-m-d', $ts) : $rawDate;
					} else {
						$values[$propName] = '';
					}
				} elseif (in_array($propName, $languageFields, true)) {
					$defaultVal = $child->attr('value');
					$values[$propName] = $defaultVal !== null ? $defaultVal : '';

					if ($languages instanceof Languages) {
						foreach ($languages as $language) {
							if (!$language instanceof Language || $language->isDefault()) {
								continue;
							}
							$langVal = null;
							$childInputName = $child->attr('name');
							if (is_string($childInputName) && $childInputName !== '') {
								$langVal = $input->get($childInputName . '__' . $language->id);
							}
							if ($langVal === null) {
								$langVal = $child->get('value' . $language->id);
							}
							if ($langVal !== null) {
								$values[$propName . $language->id] = $langVal;
							}
						}
					}
				} else {
					$childVal = $child->attr('value');
					$values[$propName] = $childVal !== null ? $childVal : '';
				}
			}
		}

		$mystiqueValue->setArray($values);
		$mystiqueValue->set('__resource', $resource['caller']);

		if ($mystiqueValue->isChanged()) {
			$this->trackChange('value');
			$page->trackChange($field->name);
			$inputName = $this->attr('name');
			if (is_string($inputName) && $inputName !== '' && $inputName !== $field->name) {
				$page->trackChange($inputName);
			}
		}

		return $this;
	}

	/**
	 * @param Field $field
	 * @return list<string>
	 */
	public function ___getConfigAllowContext($field): array
	{
		/** @var list<string> $fields */
		$fields = parent::___getConfigAllowContext($field);

		return array_values(array_unique(array_merge(
			$fields,
			['hideWrap', 'useEntityEncode', 'allowImport', 'allowExport', 'useJson', 'jsonString', 'resource']
		)));
	}

	public function ___getConfigInputfields(): InputfieldWrapper
	{
		$wrapper = parent::___getConfigInputfields();
		$modules = $this->wire()->modules;

		/** @var InputfieldToggle $toggle */
		$toggle = $modules->get('InputfieldToggle');
		$toggle->attr('name', 'hideWrap');
		$toggle->label = $this->_('Disable fieldset?');
		$toggle->icon = 'eye-slash';
		$toggle->description =
			$this->_('When fieldset is disabled, the Mystique subfield inputs will not appear grouped in a surrounding fieldset.') . ' ' .
			$this->_('Instead, they will appear like regular fields outside of a fieldset.') . ' ' .
			$this->_('Your Mystique field label, description and notes will also not appear.');
		$toggle->set('value', (int) $this->get('hideWrap'));
		$wrapper->append($toggle);

		/** @var InputfieldCheckbox $entityEncode */
		$entityEncode = $modules->get('InputfieldCheckbox');
		$entityEncode->attr('name', 'useEntityEncode');
		$entityEncode->set('label', $this->_('Entity encode output values'));
		$entityEncode->set('description', $this->_('Automatically HTML-entity-encode plain text subfields when page output formatting is enabled (HTML/RichText subfields are preserved).'));
		$entityEncode->set('checkboxLabel', $this->_('Enable automatic entity encoding'));
		$entityEncode->attr('checked', (bool) $this->get('useEntityEncode') ? 'checked' : '');
		$entityEncode->columnWidth = 50;
		$wrapper->append($entityEncode);

		/** @var InputfieldSelect $dataType */
		$dataType = $modules->get('InputfieldSelect');
		$dataType->attr('name', 'dataType');
		$dataType->label = $this->_('Database column type');
		$dataType->description = $this->_('MySQL storage column type for the JSON payload.');
		$dataType->addOption('longtext', 'LONGTEXT (default, supports FULLTEXT index)');
		$dataType->addOption('mediumtext', 'MEDIUMTEXT (supports FULLTEXT index)');
		$dataType->addOption('text', 'TEXT (supports FULLTEXT index)');
		$dataType->addOption('json', 'JSON (native MySQL JSON column)');
		$currentDataType = (string) $this->get('dataType');
		$dataType->value = $currentDataType !== '' ? $currentDataType : 'longtext';
		$dataType->columnWidth = 50;
		$wrapper->append($dataType);

		/** @var InputfieldCheckbox $allowImport */
		$allowImport = $modules->get('InputfieldCheckbox');
		$allowImport->attr('name', 'allowImport');
		$allowImport->set('label', $this->_('Import'));
		$allowImport->set('description', $this->_('Allow importing values from another Mystique field'));
		$allowImport->set('checkboxLabel', $this->_('Allow Importing'));
		$allowImport->attr('checked', (bool) $this->get('allowImport') ? 'checked' : '');
		$allowImport->columnWidth = 50;
		$wrapper->append($allowImport);

		/** @var InputfieldCheckbox $allowExport */
		$allowExport = $modules->get('InputfieldCheckbox');
		$allowExport->attr('name', 'allowExport');
		$allowExport->set('label', $this->_('Export'));
		$allowExport->set('description', $this->_('Allow exporting values for import to another Mystique field'));
		$allowExport->set('checkboxLabel', $this->_('Allow Exporting'));
		$allowExport->attr('checked', (bool) $this->get('allowExport') ? 'checked' : '');
		$allowExport->columnWidth = 50;
		$wrapper->append($allowExport);

		/** @var InputfieldCheckbox $useJson */
		$useJson = $modules->get('InputfieldCheckbox');
		$useJson->attr('name', 'useJson');
		$useJson->set('label', $this->_('Use JSON string'));
		$useJson->set('checkboxLabel', $this->_('Use JSON string instead of a config file.'));
		$useJson->attr('checked', (bool) $this->get('useJson') ? 'checked' : '');
		$wrapper->append($useJson);

		/** @var InputfieldTextarea $jsonString */
		$jsonString = $modules->get('InputfieldTextarea');
		$jsonString->attr('name', 'jsonString');
		$jsonString->set('label', $this->_('JSON string'));
		$jsonString->value = (string) $this->get('jsonString');
		$jsonString->showIf = "useJson!=''";
		$wrapper->append($jsonString);

		/** @var InputfieldSelect $select */
		$select = $modules->get('InputfieldSelect');
		$select->attr('name', 'resource');
		$select->label = $this->_('Resource');
		$select->required = true;
		$select->showIf = "useJson=''";

		$page = $this->getEditedPage();
		$field = $this->getField();
		$fieldtype = $this->getFieldtype();
		$firstCaller = '';

		foreach ($fieldtype->getResources() as $resources) {
			foreach ($resources as $resourceMeta) {
				if ($firstCaller === '') {
					$firstCaller = $resourceMeta['caller'];
					$select->defaultValue = $firstCaller;
				}

				$loaded = $fieldtype->loadResource($resourceMeta['caller'], $page, $field);
				$select->addOption($loaded['caller'], $loaded['title'] . ' (' . $loaded['base'] . ')');
			}
		}

		$currentResource = (string) $this->get('resource');
		$select->value = $currentResource !== '' ? $currentResource : $firstCaller;
		$wrapper->append($select);

		return $wrapper;
	}

	/**
	 * Build the resolved resource, `FormManager`, `InputfieldWrapper`, and `MystiqueValue` bundle.
	 *
	 * @return array{
	 *     resource: array{path: string, caller: string, base: string, name: string, title: string, fields: array<string, array<string, mixed>>, schemaHash: string, isDynamic: bool},
	 *     formManager: FormManager,
	 *     wrapper: InputfieldWrapper,
	 *     value: MystiqueValue
	 * }|null
	 */
	protected function buildFormBundle(): ?array
	{
		if ($this->cachedBundle !== null) {
			return $this->cachedBundle;
		}

		$page = $this->getEditedPage();
		$field = $this->getField();

		if (!$field instanceof Field || !$page instanceof Page) {
			return null;
		}

		$value = $this->attr('value');
		if (!$value instanceof MystiqueValue) {
			/** @var MystiqueValue $value */
			$value = $this->wire(new MystiqueValue());
			$value->setPage($page)->setField($field);
			$this->setAttribute('value', $value);
		}

		$resource = $this->getFieldtype()->resolveFieldResource($field, $page, $value);
		if ($resource['fields'] === []) {
			return null;
		}

		[$prefix, $suffix] = $this->resolvePrefixAndSuffix($field, $page);

		/** @var FormManager $formManager */
		$formManager = $this->wire(new FormManager([
			'prefix' => $prefix,
			'suffix' => $suffix,
			'fields' => $resource['fields'],
			'schemaHash' => $resource['schemaHash'],
		], $value->getDataArray(), $page, $field));

		/** @var InputfieldWrapper $wrapper */
		$wrapper = $this->wire(new InputfieldWrapper());
		$formManager->generateFields($wrapper);

		$this->cachedBundle = [
			'resource' => $resource,
			'formManager' => $formManager,
			'wrapper' => $wrapper,
			'value' => $value,
		];

		return $this->cachedBundle;
	}

	/**
	 * Resolve input prefix/suffix — uses `$this->attr('name') . '_'` when set so Repeater /
	 * RepeaterMatrix items (`myfield_repeater1234`) stay isolated without duplicate IDs.
	 *
	 * @return array{0: string, 1: string}
	 */
	protected function resolvePrefixAndSuffix(Field $field, Page $page): array
	{
		$inputName = $this->attr('name');
		if (is_string($inputName) && $inputName !== '') {
			return [$inputName . '_', ''];
		}

		return [$field->name . '_', '_' . $page->id];
	}

	protected function resolveBaseInputName(Field $field): string
	{
		$inputName = $this->attr('name');
		if (is_string($inputName) && $inputName !== '') {
			return $inputName;
		}

		return $field->name;
	}

	/**
	 * Render an `InputfieldWrapper`, grouping any top-level `type: 'tab'` children into an accessible
	 * inner tab bar while rendering non-tab children normally.
	 */
	protected function renderWrapperWithOptionalTabs(InputfieldWrapper $wrapper): string
	{
		$tabs = [];
		$regular = [];

		foreach ($wrapper->children() as $child) {
			if ($child instanceof InputfieldWrapper && (bool) $child->getSetting(FormManager::TAB_MARKER_SETTING)) {
				$tabs[] = $child;
			} else {
				$regular[] = $child;
			}
		}

		if ($tabs === []) {
			return $wrapper->render();
		}

		$sanitizer = $this->wire()->sanitizer;
		$out = '';

		if ($regular !== []) {
			/** @var InputfieldWrapper $regularWrapper */
			$regularWrapper = $this->wire(new InputfieldWrapper());
			foreach ($regular as $item) {
				if ($item instanceof Inputfield) {
					$regularWrapper->add($item);
				}
			}
			$out .= $regularWrapper->render();
		}

		$navItems = [];
		$panes = [];

		foreach ($tabs as $index => $tabWrapper) {
			$rawTabId = $tabWrapper->attr('id');
			$tabId = $sanitizer->entities(is_string($rawTabId) && $rawTabId !== '' ? $rawTabId : ('mystique_tab_' . $index));
			$tabLabel = $sanitizer->entities($tabWrapper->label !== '' ? $tabWrapper->label : ('Tab ' . ($index + 1)));
			$isActive = $index === 0;
			$activeClass = $isActive ? ' uk-active is-active' : '';
			$ariaSelected = $isActive ? 'true' : 'false';
			$tabIndex = $isActive ? '0' : '-1';
			$hiddenAttr = $isActive ? '' : ' hidden';
			$tabTriggerId = $tabId . '_tab';

			$navItems[] =
				"<li class='mystique-tab-item{$activeClass}' role='presentation'>" .
				"<a id='{$tabTriggerId}' href='#{$tabId}' role='tab' tabindex='{$tabIndex}' aria-selected='{$ariaSelected}' aria-controls='{$tabId}' data-mystique-tab-trigger='{$tabId}'>{$tabLabel}</a>" .
				"</li>";

			/** @var InputfieldWrapper $paneWrapper */
			$paneWrapper = $this->wire(new InputfieldWrapper());
			foreach ($tabWrapper->children() as $tabChild) {
				if ($tabChild instanceof Inputfield) {
					$paneWrapper->add($tabChild);
				}
			}

			$panes[] =
				"<div id='{$tabId}' class='mystique-tab-pane{$activeClass}' role='tabpanel' aria-labelledby='{$tabTriggerId}' data-mystique-tab-pane='{$tabId}'{$hiddenAttr}>" .
				$paneWrapper->render() .
				"</div>";
		}

		$out .=
			"<div class='mystique-tabs' data-mystique-tabs='1'>" .
			"<ul class='uk-tab mystique-tabs-nav' role='tablist'>" . implode('', $navItems) . "</ul>" .
			"<div class='mystique-tabs-panes'>" . implode('', $panes) . "</div>" .
			"</div>";

		return $out;
	}
}
