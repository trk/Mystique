# FieldtypeMystique

Stores config-driven Mystique dynamic subfield values as queryable JSON in MySQL (`LONGTEXT`, `MEDIUMTEXT`, `TEXT`, or `JSON`).

## Value type

`Totoglu\Mystique\MystiqueValue` (extends `ProcessWire\WireData`) when formatted or unformatted.

Native ProcessWire subfield return types:
- `InputfieldPage`: `PageArray` (`derefAsPage=0`), `Page|false` (`derefAsPage=1`), `Page|NullPage` (`derefAsPage=2`).
- `InputfieldImage`: `Pageimage|null` (`maxFiles=1` + `$page->of(true)`), otherwise `Pageimages`.
- `InputfieldFile`: `Pagefile|null` (`maxFiles=1` + `$page->of(true)`), otherwise `Pagefiles`.
- `InputfieldDatetime`: ISO-8601 string unformatted, `dateOutputFormat` string when `$page->of(true)`.

## Getting and setting values

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

$meta = $page->my_mystique;
$title = $meta->title;
$localizedTitle = $meta->getLanguageValue('title');
$hero = $meta->hero_image; // Pageimage|null or Pageimages
$hasSubtitle = $meta->hasValue('subtitle');
$statusLabel = $meta->optionLabel('status', (string) $meta->status);

// Writing subfields via array merge
$page->of(false);
$page->setAndSave('my_mystique', [
	'title' => 'Updated Title',
	'checkbox' => 1,
]);
```

## Selectors

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

$items = $this->wire()->pages->find('template=page, my_mystique.price>=100, my_mystique.status!=draft, my_mystique.title*=Intro, limit=25');
```

- Subfield selectors execute via `Totoglu\Mystique\Query\MystiqueQueryEngine`:
  - Numeric (`InputfieldInteger` / `InputfieldFloat`): `CAST(... AS SIGNED/DECIMAL)`.
  - Page / Select / Array (`InputfieldPage`, `InputfieldSelect`, `InputfieldHasArrayValue`): `JSON_CONTAINS` + scalar fallback and `JSON_LENGTH` for empty checks.
  - Multi-language (`useLanguages => true`): `COALESCE(NULLIF(active_lang, ''), default_lang)`.
  - `!=` and `=''`: `LEFT JOIN ... IS NULL` semantics so missing rows/keys match accurately.
  - `*=`, `~=`, `~|=`: FULLTEXT pre-filter on `data` (when non-JSON column) + subfield `LIKE`/`RLIKE` confirmation.
- Subfield names must match `/^[A-Za-z0-9_][A-Za-z0-9_-]*$/`; invalid names throw `WireException`.

## Output / markup

- `FieldtypeMystique::___markupValue(Page $page, Field $field, mixed $value = null, string $property = ''): string`
- `InputfieldMystique::___renderValue(): string`
- When `useEntityEncode` is enabled and `$page->of(true)`, plain text subfields are automatically encoded via `$sanitizer->entities()` while HTML/RichText subfields are preserved.

## Module Classes & Public Signatures

### `ProcessWire\Mystique`

Core module (`autoload => true`, `singular => true`). Registers `Totoglu\Mystique` -> `src/`, `RepeaterAssetPreloader`, `MystiqueFileAjaxHandler`, resource cache invalidation hooks, and HostPage media lifecycle cleanup hooks.

Public Inputfield constants: `FIELDSET`, `TAB`, `MARKUP`, `TEXT`, `TEXTAREA`, `TINYMCE`, `CKEDITOR`, `CHECKBOX`, `CHECKBOXES`, `RADIOS`, `TOGGLE`, `TOGGLE_CHECKBOX`, `SELECT`, `ASM_SELECT`, `INTEGER`, `FLOAT`, `DATETIME`, `PAGE`, `IMAGE`, `FILE`, `ICON_PICKER`, `ICON`, `COLOR`.

### `ProcessWire\FieldtypeMystique`

- `getResourceRegistry(): Totoglu\Mystique\Schema\ResourceRegistry`
- `getValueSerializer(): Totoglu\Mystique\Value\ValueSerializer`
- `getMigrationTools(): Totoglu\Mystique\Support\SubfieldMigrationTools`
- `clearCache(): void`
- `resetResources(): void`
- `getResources(): array`
- `getResource(string $name): array`
- `loadResource(string $name, ?Page $page = null, ?Field $field = null, ?MystiqueValue $value = null): array`
- `resolveFieldResource(Field $field, ?Page $page = null, ?MystiqueValue $value = null): array`
- `renameSubfieldData(Field $field, string $oldName, string $newName): int`
- `getFieldClass(array $a = []): string` — returns `'MystiqueField'`
- `getInputfield(Page $page, Field $field): Inputfield`
- `getBlankValue(Page $page, Field $field): MystiqueValue`
- `sanitizeValue(Page $page, Field $field, mixed $value): MystiqueValue`
- `___wakeupValue(Page $page, Field $field, mixed $value): MystiqueValue`
- `___sleepValue(Page $page, Field $field, mixed $value): array{data: string}`
- `___formatValue(Page $page, Field $field, mixed $value): MystiqueValue`
- `___markupValue(Page $page, Field $field, mixed $value = null, string $property = ''): string`
- `___getSelectorInfo(Field $field, array $data = []): array`
- `___getConfigAllowContext(Field $field): list<string>`
- `getDatabaseSchema(Field $field): array<string, mixed>`
- `getMatchQuery(DatabaseQuerySelect $query, string $table, string $subfield, string $operator, mixed $value): DatabaseQuerySelect`

### `ProcessWire\InputfieldMystique`

- `setFieldtype(FieldtypeMystique $fieldtype): self` / `getFieldtype(): FieldtypeMystique`
- `setField(Field $field): void` / `getField(): ?Field`
- `setEditedPage(Page $page): void` / `getEditedPage(): ?Page`
- `isEmpty(): bool`
- `setAttribute($key, $value): static`
- `renderReady(?Inputfield $parent = null, $renderValueMode = false): bool`
- `___render(): string`
- `___renderValue(): string`
- `___processInput(WireInputData $input): static`
- `___getConfigAllowContext($field): list<string>`
- `___getConfigInputfields(): InputfieldWrapper`

### `Totoglu\Mystique\MystiqueValue`

- `__construct(string|array|null $values = null, array $options = [])`
- `setPage(?Page $page): self` / `getPage(): ?Page`
- `setField(?Field $field): self` / `getField(): ?Field`
- `getSchemaHash(): string`
- `get($key): mixed`
- `getLanguageValue(string $key, Language|int|string|null $language = null): mixed`
- `hasValue(string $property): bool`
- `label(string $property, ?string $optionValue = null): string`
- `optionLabels(string $property): array<string|int, string>`
- `optionLabel(string $property, string|int $value): string`
- `getArray(): array<string, mixed>` / `getDataArray(): array<string, mixed>`
- `toArray(): array<string, mixed>` / `toJson(bool $pretty = false): string` / `__toString(): string`
- `getFieldTypes(): array`, `getInputFields()`, `getLanguageFields()`, `getCheckboxFields()`, `getPageFields()`, `getPageFieldsAsPage()`, `pageFieldsAsPage()`, `getImageFields()`, `getFileFields()`
- `static extractPositivePageIds(mixed $value): list<int>`

### `Totoglu\Mystique\FormManager`

- `__construct(array $resource = [], array $values = [], ?Page $page = null, ?Field $field = null)`
- `static normalizeInputfieldType(string $type): string`
- `buildInputName(string $propertyName): string`
- `getFields()`, `getFieldTypes()`, `getInputFields()`, `getLanguageFields()`, `getCheckboxFields()`, `getPageFields()`, `getPageFieldsAsPage()`, `getImageFields()`, `getFileFields()`, `getRequiredFields()`, `getValues()`, `getDefaults()`, `getLabels()`, `getCheckboxLabels()`, `getDescriptions()`, `getNotes()`
- `getFlatInputfields(): array<string, Inputfield>`
- `getPropertyInputfield(string $propertyName): ?Inputfield`
- `generateFields(?InputfieldWrapper $container = null): InputfieldWrapper`
- `generateFieldsArray(): array<string, Inputfield>`
- `render(): string`

### `Totoglu\Mystique\Files\MystiqueFilesManager` & `MystiqueFileHost`

- `MystiqueFilesManager::forTarget(int $hostPageId, string $fieldName, string $subfieldName, Wire $context): MystiqueFileHost`
- `MystiqueFilesManager::createPagefiles(int $hostPageId, string $fieldName, string $subfieldName, bool $isImage, array $fieldSettings, array $storedItems, Wire $context): Pagefiles|Pageimages`
- `MystiqueFilesManager::sleepPagefiles(Pagefiles|Pagefile $pagefiles): array`
- `MystiqueFilesManager::cleanupOrphanFiles(...)`, `deletePageFiles(...)`, `clonePageFiles(...)`, `deleteFieldFiles(...)`

## Notes

- `MystiqueField` (`MystiqueField.php`) provides IDE `@property` annotations for all field settings.
- `MystiqueFieldSchemaExtender` (`.agents/schema/field-extenders.php`) exposes settings and expanded subfields to `processwire-boost`.
