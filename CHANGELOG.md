# Release notes for Mystique Module

## v1.0.3

### Fixed

- Fixed GitHub Issue #22: populated `$info = [...];` alongside `return $info;` in `Mystique.info.php`, `FieldtypeMystique.info.php`, and `InputfieldMystique.info.php` so ProcessWire `3.0.210–3.0.26x` `ModulesInfo::getModuleInfoExternal()` loads module metadata without triggering `Invalid PHP module info file` errors

### Added

- Added `tests/Unit/ModuleInfoTest.php` regression tests verifying both `$info` scope population and `return` compatibility across all three `*.info.php` files

## v1.0.1

### Fixed

- Normalized camelCase/snake_case shorthand Inputfield types (`tinymce`, `ckeditor`, `asm_select`, `page_autocomplete`, `url`, `toggle_checkbox`, `icon_picker`, etc.) in `FormManager::normalizeInputfieldType()` so lowercase config shorthands resolve to the exact ProcessWire `Inputfield` class name

### Added

- Playwright E2E coverage verifying ProcessWire native `collapsedTabAjax` (Tab + AJAX load) and 0-item Repeater `+ Add New` AJAX item loading with upfront `InputfieldTinyMCE` asset preloading

## v1.0.0

### Changed

- Upgraded minimum requirements to PHP `>= 8.4` and ProcessWire `>= 3.0.210` with `declare(strict_types=1);` and full PHPStan Level 8 compliance
- Migrated internal namespace to `Totoglu\Mystique` with single-point `WireClassLoader` registration in `Mystique.module.php`
- Extracted module metadata into `Mystique.info.php`, `FieldtypeMystique.info.php`, and `InputfieldMystique.info.php`
- Delegated `InputfieldMystique::___processInput()` to the real child `InputfieldWrapper` so all ProcessWire core and third-party Inputfields validate and sanitize natively
- Updated `FieldtypeMystique::getDatabaseSchema()` to default to `LONGTEXT NOT NULL` with configurable `dataType` (`longtext`, `mediumtext`, `text`, `json`)
- Refactored `InputfieldMystique.js` to use click event delegation for export selection and inner tab switching across Repeaters and AJAX loads

### Added

- Reusable `@fieldset:<name>` / `@fieldset:_<name>` composition (`FieldsetExpander`) supporting direct shorthand, map imports (`fieldset`/`tab`/`inline`), `prefix`, `exclude`, `overrides`, prefix-aware `showIf`/`requiredIf` rewriting, and circular import detection
- `filemtime` + `filesize` + language-scoped `WireCache` resource caching (`ResourceRegistry`) with DB-to-schema synchronization (`ValueSerializer`) and live execution for dynamic Closure resources
- HostPage-backed native `Mystique::IMAGE` (`Pageimage`/`Pageimages`) and `Mystique::FILE` (`Pagefile`/`Pagefiles`) support (`MystiqueFileHost`, `MystiqueFilesManager`, `MystiqueFileAjaxHandler`) with isolated disk storage, drag-and-drop AJAX upload (`InputfieldFileAjax=1`), image variations, and automatic delete/clone cleanup
- Type-aware JSON selector engine (`MystiqueQueryEngine`) with numeric/date/multi-select/page/multi-language support, `LEFT JOIN ... IS NULL` for `!=` and empty queries, FULLTEXT pre-filtering, and Lister `___getSelectorInfo()` (`SelectorInfoBuilder`)
- `RepeaterAssetPreloader` cascading `renderReady()` across `InputfieldRepeater`, `InputfieldRepeaterMatrix` (including per-type contexts), Tabs, and `collapsedYesAjax` fields
- `useEntityEncode` + `$page->of(true)` output formatting, `___formatValue()`, `___markupValue()`, `___renderValue()`, `MystiqueValue` helpers (`hasValue()`, `label()`, `optionLabel()`, `optionLabels()`, `toArray()`, `toJson()`, `__toString()`), and transactional `renameSubfieldData()`
- `MystiqueField.php`, `MystiqueFieldSchemaExtender`, 6-locale CSV packs (`en`, `tr`, `de`, `fr`, `es`, `ru`), Boost self-discovery docs, modern `.github/` workflows/templates, `.gitignore`, `.gitattributes`, and exhaustive Pest + Playwright E2E test suites

### Fixed

- Fixed GitHub Issue #4: `required` and `requiredIf` validation now enforces server-side rules and propagates ProcessWire error notices on blank submissions
- Fixed GitHub Issue #21: PHP 8.4/8.5 implicit nullable deprecation on `InputfieldMystique::renderReady(?Inputfield $parent = null, $renderValueMode = false)`
- Fixed SQL injection risk in JSON subfield selectors and selector injection risk in `InputfieldPage` hydration
- Fixed `FieldtypeMystique::getBlankValue()` overwriting inline `useJson` definitions with `loadResource()`
- Fixed `InputfieldMystique::___render()` returning `$this` instead of `''` and `'0'`/`0` values being coerced to `''`
- Hardened resource discovery against symlinks/path traversal and enforced size/depth limits on JSON import payloads

## v0.0.22

### Updated

- Fix deprecated error

## v0.0.21

### Updated

- Unused code cleanup
- Allow to overwrite `hideWrap` by templates

## v0.0.20

### Added

- Support for Repeater field
- Support for Hide Inputfield Wrapper

## v0.0.19

### Updated

- Add support for InputfieldPage (Experimental)
- Add support for all ProcessWire selectors (Experimental)

### Removed

- `MystiqueFormManager` class

### Added

- InputfieldPage fields returns Page, PageArray, NullPage or false values
- `getDataArray()` for `MystiqueValue` class, return pure data array
- Import and Export Mystique field values
- Return `Closure` support for Mystique `php` configs
- `FormManager` class for load and generate Mystique forms
- `Finder` class for discovering Mystique config files
