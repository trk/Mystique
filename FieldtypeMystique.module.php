<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Mystique\Files\MystiqueFilesManager;
use Totoglu\Mystique\FormManager;
use Totoglu\Mystique\MystiqueValue;
use Totoglu\Mystique\Query\MystiqueQueryEngine;
use Totoglu\Mystique\Query\SelectorInfoBuilder;
use Totoglu\Mystique\Schema\ResourceRegistry;
use Totoglu\Mystique\Support\SubfieldMigrationTools;
use Totoglu\Mystique\Value\ValueSerializer;

/**
 * Fieldtype storing config-driven Mystique dynamic subfields as queryable JSON.
 *
 * Delegates resource discovery & `filemtime`-fingerprinted caching to `ResourceRegistry`,
 * DB serialization to `ValueSerializer`, type-aware selector queries to `MystiqueQueryEngine`,
 * and Lister/Selector metadata to `SelectorInfoBuilder`.
 */
class FieldtypeMystique extends Fieldtype
{
	private ?ResourceRegistry $registry = null;

	private ?ValueSerializer $serializer = null;

	private ?SubfieldMigrationTools $migrationTools = null;

	/**
	 * Per-request static schema metadata cache keyed by `schemaHash:langSignature`.
	 *
	 * @var array<string, array{values: array<string, mixed>, fieldTypes: array<string, mixed>}>
	 */
	private array $staticSchemaMetaCache = [];

	public function __construct()
	{
		self::ensureMystiqueLoaded();
		parent::__construct();
		self::ensureMystiqueLoaded($this);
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
			$mystique = $pw->modules->getModule('Mystique', ['noPermissionCheck' => true, 'noInstall' => true, 'noThrow' => true]);
			if ($mystique instanceof Mystique) {
				$mystique->ensureInitialized();
			}
		}
	}

	public function ___uninstall(): void
	{
		$this->clearCache();
		MystiqueFilesManager::clearHostCache();
		parent::___uninstall();
	}

	public function getResourceRegistry(): ResourceRegistry
	{
		if ($this->registry === null) {
			/** @var ResourceRegistry $registry */
			$registry = $this->wire(new ResourceRegistry());
			$this->registry = $registry;
		}

		return $this->registry;
	}

	public function getValueSerializer(): ValueSerializer
	{
		if ($this->serializer === null) {
			/** @var ValueSerializer $serializer */
			$serializer = $this->wire(new ValueSerializer());
			$this->serializer = $serializer;
		}

		return $this->serializer;
	}

	public function getMigrationTools(): SubfieldMigrationTools
	{
		if ($this->migrationTools === null) {
			/** @var SubfieldMigrationTools $tools */
			$tools = $this->wire(new SubfieldMigrationTools());
			$this->migrationTools = $tools;
		}

		return $this->migrationTools;
	}

	/**
	 * Clear both in-memory and persistent `WireCache` resource caches.
	 */
	public function clearCache(): void
	{
		$this->staticSchemaMetaCache = [];
		$this->getResourceRegistry()->clearCache();
	}

	/**
	 * Reset in-memory resource discovery maps.
	 */
	public function resetResources(): void
	{
		$this->staticSchemaMetaCache = [];
		$this->getResourceRegistry()->resetResources();
	}

	/**
	 * Get all discovered Mystique resources grouped by base directory name.
	 *
	 * @return array<string, array<string, array{path: string, caller: string, base: string, name: string}>>
	 */
	public function getResources(): array
	{
		return $this->getResourceRegistry()->getResources();
	}

	/**
	 * Look up metadata for a single resource by caller ("base.name") or short name ("name").
	 *
	 * @return array{path: string, caller: string, base: string, name: string, title: string, fields: array<string, array<string, mixed>>, schemaHash: string, isDynamic: bool}
	 */
	public function getResource(string $name): array
	{
		return $this->getResourceRegistry()->getResource($name);
	}

	/**
	 * Load, expand `@fieldset:` imports, and return a compiled resource definition.
	 *
	 * @return array{path: string, caller: string, base: string, name: string, title: string, fields: array<string, array<string, mixed>>, schemaHash: string, isDynamic: bool}
	 */
	public function loadResource(string $name, ?Page $page = null, ?Field $field = null, ?MystiqueValue $value = null): array
	{
		return $this->getResourceRegistry()->loadResource($name, $page, $field, $value);
	}

	/**
	 * Resolve the active resource definition for a Mystique Field (inline JSON or config file).
	 *
	 * @return array{path: string, caller: string, base: string, name: string, title: string, fields: array<string, array<string, mixed>>, schemaHash: string, isDynamic: bool}
	 */
	public function resolveFieldResource(Field $field, ?Page $page = null, ?MystiqueValue $value = null): array
	{
		return $this->getResourceRegistry()->resolveFieldResource($field, $page, $value);
	}

	/**
	 * Transactionally rename a subfield key and its language variants in the database.
	 */
	public function renameSubfieldData(Field $field, string $oldName, string $newName): int
	{
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Changes are disabled in demo mode.');
		}
		return $this->getMigrationTools()->renameSubfieldData($field, $oldName, $newName);
	}

	/**
	 * Return companion Field class name for IDE settings autocompletion.
	 *
	 * @param array<string, mixed> $a
	 */
	public function getFieldClass(array $a = []): string
	{
		unset($a);
		return 'MystiqueField';
	}

	public function getInputfield(Page $page, Field $field): Inputfield
	{
		/** @var InputfieldMystique $inputfield */
		$inputfield = $this->wire()->modules->get('InputfieldMystique');
		$inputfield->setFieldtype($this);
		$inputfield->setEditedPage($page);
		$inputfield->setField($field);

		return $inputfield;
	}

	public function getBlankValue(Page $page, Field $field): MystiqueValue
	{
		$contextField = $this->resolveContextField($page, $field);
		$resource = $this->resolveFieldResource($contextField, $page);

		if ($resource['fields'] === []) {
			/** @var MystiqueValue $empty */
			$empty = $this->wire(new MystiqueValue());
			$empty->setPage($page)->setField($contextField);

			return $empty;
		}

		$meta = $this->resolveSchemaMeta($resource, $page, $contextField);

		/** @var MystiqueValue $blank */
		$blank = $this->wire(new MystiqueValue($meta['values'], $meta['fieldTypes']));
		$blank->setPage($page)->setField($contextField);

		return $blank;
	}

	/**
	 * @param mixed $value
	 */
	public function sanitizeValue(Page $page, Field $field, $value): MystiqueValue
	{
		$contextField = $this->resolveContextField($page, $field);

		if (is_string($value) && $value !== '') {
			$decoded = json_decode($value, true, 64);
			if (is_array($decoded)) {
				$value = $decoded;
			}
		}

		if (is_array($value)) {
			$existing = $page->getUnformatted($field->name);
			$target = $existing instanceof MystiqueValue
				? $existing
				: $this->getBlankValue($page, $contextField);

			$target->setPage($page)->setField($contextField);
			foreach ($value as $k => $v) {
				if (is_string($k)) {
					$target->set($k, $v);
				}
			}

			return $target;
		}

		if ($value instanceof MystiqueValue) {
			$value->setPage($page)->setField($contextField);
			return $value;
		}

		return $this->getBlankValue($page, $contextField);
	}

	/**
	 * @param mixed $value
	 */
	public function ___wakeupValue(Page $page, Field $field, $value): MystiqueValue
	{
		$contextField = $this->resolveContextField($page, $field);
		$resource = $this->resolveFieldResource($contextField, $page);

		$rawData = [];
		if (is_string($value) && $value !== '') {
			$decoded = json_decode($value, true, 64);
			if (is_array($decoded)) {
				$rawData = $decoded;
			}
		} elseif (is_array($value)) {
			$rawData = $value;
		}

		if ($resource['fields'] === []) {
			return $this->getValueSerializer()->wakeup($rawData, [], [], $page, $contextField);
		}

		$meta = $this->resolveSchemaMeta($resource, $page, $contextField);

		return $this->getValueSerializer()->wakeup(
			$rawData,
			$meta['values'],
			$meta['fieldTypes'],
			$page,
			$contextField
		);
	}

	/**
	 * @param mixed $value
	 * @return array{data: string}
	 * @throws WireException
	 */
	public function ___sleepValue(Page $page, Field $field, $value): array
	{
		if (!$value instanceof MystiqueValue) {
			throw new WireException('Expecting an instance of MystiqueValue');
		}

		$contextField = $this->resolveContextField($page, $field);
		$resource = $this->resolveFieldResource($contextField, $page, $value);
		$fieldMeta = $value->getFieldTypes();

		if ($resource['fields'] !== []) {
			$meta = $this->resolveSchemaMeta($resource, $page, $contextField);
			$fieldMeta = $meta['fieldTypes'];
		}

		$payload = $this->getValueSerializer()->sleep($value, $fieldMeta, $page, $contextField);

		try {
			$encoded = json_encode(
				$payload,
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
			);
		} catch (\JsonException $e) {
			throw new WireException('Failed to encode MystiqueValue to JSON: ' . $e->getMessage(), 0, $e);
		}

		return [
			'data' => $encoded,
		];
	}

	/**
	 * @param mixed $value
	 */
	public function ___formatValue(Page $page, Field $field, $value): MystiqueValue
	{
		$contextField = $this->resolveContextField($page, $field);
		if (!$value instanceof MystiqueValue) {
			$value = $this->getBlankValue($page, $contextField);
		}
		$value->setPage($page)->setField($contextField);

		return $value;
	}

	/**
	 * Render a clean HTML markup summary of the Mystique field (or a single subfield).
	 *
	 * @param Page $page
	 * @param Field $field
	 * @param mixed $value
	 * @param string $property
	 */
	public function ___markupValue(Page $page, Field $field, $value = null, $property = ''): string
	{
		if ($value === null) {
			$value = $page->getUnformatted($field->name);
		}
		if (!$value instanceof MystiqueValue) {
			$value = $this->getBlankValue($page, $field);
		}

		/** @var InputfieldMystique $inputfield */
		$inputfield = $this->getInputfield($page, $field);
		$inputfield->attr('name', $field->name);
		$inputfield->setAttribute('value', $value);

		if (is_string($property) && $property !== '') {
			$resource = $this->resolveFieldResource($field, $page, $value);
			if ($resource['fields'] !== []) {
				/** @var FormManager $fm */
				$fm = $this->wire(new FormManager([
					'prefix' => $field->name . '_',
					'fields' => $resource['fields'],
				], $value->getDataArray(), $page, $field));
				$propInput = $fm->getPropertyInputfield($property);
				if ($propInput instanceof Inputfield) {
					return (string) $propInput->renderValue();
				}
			}
		}

		return $inputfield->renderValue();
	}

	/**
	 * @return list<string>
	 */
	public function ___getConfigAllowContext(Field $field): array
	{
		/** @var list<string> $fields */
		$fields = parent::___getConfigAllowContext($field);

		return array_values(array_unique(array_merge(
			$fields,
			['hideWrap', 'useEntityEncode', 'allowImport', 'allowExport', 'useJson', 'jsonString', 'resource']
		)));
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getDatabaseSchema(Field $field): array
	{
		$dataType = SubfieldMigrationTools::normalizeDataType($field->get('dataType'));
		$schema = parent::getDatabaseSchema($field);
		$schema['data'] = strtoupper($dataType) . ' NOT NULL';

		if ($dataType === 'json') {
			unset($schema['keys']['data']);
		} else {
			$schema['keys']['data'] = 'FULLTEXT KEY `data` (`data`)';
		}

		if ($field->id > 0) {
			$this->syncDatabaseSchema($field, $dataType);
		}

		return $schema;
	}

	/**
	 * Synchronize existing table column type when `schemaVersion` upgrades or `dataType` changes.
	 */
	protected function syncDatabaseSchema(Field $field, string $targetDataType): void
	{
		if ((bool) $this->wire()->config->demo) {
			return;
		}
		$requiredVersion = 1;
		$schemaVersion = (int) ($field->get('schemaVersion') ?? 0);
		$currentDataType = (string) ($field->get('dataTypeNow') ?? '');

		if ($schemaVersion >= $requiredVersion && ($currentDataType === '' || $currentDataType === $targetDataType)) {
			return;
		}

		$updated = $this->getMigrationTools()->updateDatabaseSchema($field, $targetDataType);
		if ($updated || $schemaVersion < $requiredVersion) {
			$field->set('schemaVersion', $requiredVersion);
			$field->set('dataTypeNow', $targetDataType);
			$field->save();
		}
	}

	/**
	 * @param DatabaseQuerySelect $query
	 * @param string $table
	 * @param string $subfield
	 * @param string $operator
	 * @param mixed $value
	 * @return DatabaseQuerySelect
	 */
	public function getMatchQuery($query, $table, $subfield, $operator, $value)
	{
		$queryField = $query->get('field');
		if ($queryField instanceof Field) {
			/** @var MystiqueQueryEngine $engine */
			$engine = $this->wire(new MystiqueQueryEngine($queryField, $this));
			return $engine->getMatchQuery($query, (string) $table, (string) $subfield, (string) $operator, $value);
		}

		/** @var \Totoglu\Mystique\MystiqueQuerySelectFulltext $ft */
		$ft = $this->wire(new \Totoglu\Mystique\MystiqueQuerySelectFulltext($query));
		$matchVal = is_array($value) || is_int($value) || is_string($value)
			? $value
			: (is_scalar($value) ? (string) $value : '');
		$ft->match((string) $table, (string) $subfield, (string) $operator, $matchVal);

		return $query;
	}

	/**
	 * Expose all Mystique dynamic subfields to ProcessWire Lister / InputfieldSelector.
	 *
	 * @param Field $field
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public function ___getSelectorInfo(Field $field, array $data = []): array
	{
		$baseInfo = parent::___getSelectorInfo($field, $data);

		/** @var SelectorInfoBuilder $builder */
		$builder = $this->wire(new SelectorInfoBuilder($field, $this));

		return $builder->build($baseInfo);
	}

	/**
	 * Resolve and cache static schema defaults & field-type metadata per request so bulk
	 * `$pages->find()` wakeups avoid reconstructing `FormManager` for every page.
	 *
	 * @param array{path: string, caller: string, base: string, name: string, title: string, fields: array<string, array<string, mixed>>, schemaHash: string, isDynamic: bool} $resource
	 * @return array{values: array<string, mixed>, fieldTypes: array<string, mixed>}
	 */
	private function resolveSchemaMeta(array $resource, Page $page, Field $field): array
	{
		$canCache = !$resource['isDynamic'] && $resource['schemaHash'] !== '';
		$cacheKey = '';

		if ($canCache) {
			$langIds = [];
			$languages = $this->wire()->languages;
			if ($languages instanceof Languages) {
				foreach ($languages as $lang) {
					if ($lang instanceof Language && $lang->id > 0) {
						$langIds[] = (string) $lang->id;
					}
				}
			}
			$cacheKey = $resource['schemaHash'] . ':' . implode(',', $langIds);
			if (isset($this->staticSchemaMetaCache[$cacheKey])) {
				return $this->staticSchemaMetaCache[$cacheKey];
			}
		}

		/** @var FormManager $form */
		$form = $this->wire(new FormManager([
			'fields' => $resource['fields'],
			'schemaHash' => $resource['schemaHash'],
		], [], $page, $field));

		$meta = [
			'values' => $form->getValues(),
			'fieldTypes' => $form->getFieldTypes(),
		];

		if ($canCache && $cacheKey !== '') {
			$this->staticSchemaMetaCache[$cacheKey] = $meta;
		}

		return $meta;
	}

	private function resolveContextField(Page $page, Field $field): Field
	{
		if ($page->id > 0 && $page->template instanceof Template) {
			$resolved = $page->template->fieldgroup->getField($field, true);
			if ($resolved instanceof Field) {
				return $resolved;
			}
		}

		return $field;
	}
}
