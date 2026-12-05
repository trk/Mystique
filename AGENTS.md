---
description: "Use when modifying or extending ProcessWire\\Mystique, FieldtypeMystique, InputfieldMystique, or Totoglu\\Mystique — ResourceRegistry & @fieldset expansion, filemtime caching, HostPage media storage, FormManager, MystiqueValue, RepeaterAssetPreloader, MystiqueQueryEngine, or Mystique tests."
---

# AI Agent Architecture Guidelines for `Mystique`

## Context Pointers

- **Public method signatures, value types, selectors, and Field settings:** read [`API.md`](API.md).
- **Consumer usage, `@fieldset:` composition, HostPage media, and selector recipes:** read [`.agents/skills/pw-mystique/SKILL.md`](.agents/skills/pw-mystique/SKILL.md).

## Internal Module Architecture (`site/modules/Mystique/`)

1. **Standalone Layering Boundary (`tests/Unit/LayeringTest.php`):**
   - Depends only on ProcessWire core (`>= 3.0.210`) and PHP `>= 8.4`.
   - Zero references to sibling or upper-layer `site/modules/*` modules.
   - Single-point `WireClassLoader::addNamespace('Totoglu\\Mystique', __DIR__ . '/src/')` in `Mystique::__construct()` and `Mystique::wired()`.
   - Module metadata lives exclusively in `Mystique.info.php`, `FieldtypeMystique.info.php`, and `InputfieldMystique.info.php`.

2. **Subsystems & Invariants:**
   - **Schema & Caching (`src/Schema/{ResourceRegistry,FieldsetExpander}.php`):** Discovers resources (`configs/{Mystique,mystique}.*.{php,json}`) and fieldsets (`configs/fieldsets/*.{php,json}`), rejects symlinks and paths outside `templates`/`siteModules`, expands `@fieldset:` (with circular-import detection and prefix-aware `showIf`/`requiredIf` rewriting), and caches compiled static resources in `WireCache` (`Mystique.Resources`) fingerprinted by `filemtime` + `filesize` across all transitive dependencies and scoped by active `$languageId`. Dynamic Closure resources are never cached across pages/values.
   - **Form & Repeater/AJAX Pipeline (`src/FormManager.php`, `src/Form/RepeaterAssetPreloader.php`, `InputfieldMystique.module.php`):** Delegates `___processInput()` to the real child `InputfieldWrapper` (native `required`, `requiredIf`, `showIf`, and per-type validation), cascades `renderReady()` across all nested Inputfields, and preloads `InputfieldRepeater` & `InputfieldRepeaterMatrix` (including per-matrix-type contexts).
   - **HostPage Media (`src/Files/{MystiqueFileHost,MystiqueFilesManager,MystiqueFileAjaxHandler}.php`):** Isolates image/file storage under `site/assets/files/mystique/{pageId}/{fieldName}/{subfieldName}/` without DB page rows. `MystiqueFileAjaxHandler` enforces `$user->isLoggedin()`, `$session->CSRF->hasValidToken()`, `!$config->demo`, and `$hostPage->editable($field)`. Lifecycle hooks clean/clone files on `Pages::deleted`, `Pages::cloned`, and `Fields::deleted`.
   - **Query & Selector Engine (`src/Query/{MystiqueQueryEngine,SelectorInfoBuilder}.php`, `src/Support/SubfieldMigrationTools.php`):** Validates subfield names against `/^[A-Za-z0-9_][A-Za-z0-9_-]*$/`, binds all values via PDO, supports numeric/date/multi-select/page/multi-language queries, `LEFT JOIN ... IS NULL` for `!=` and empty queries, FULLTEXT pre-filters, Lister `___getSelectorInfo()`, and transactional `renameSubfieldData()`.

3. **Translations & Sequential Verification Gates:**
   - Keep all 6 `languages/{en,tr,de,fr,es,ru}.csv` packs synchronized with `LanguagePorter::exportCsv` (`tests/Unit/LanguagePacksTest.php`), and start every PHP file under `tests/` with `<?php // __(file-not-translatable)`.
   - Run sequentially:
     1. `php vendor/bin/wire version --json`
     2. `./vendor/bin/phpstan analyse -c site/modules/Mystique/phpstan.neon --no-progress --memory-limit=1G`
     3. `./vendor/bin/pest site/modules/Mystique/tests`
     4. `php vendor/bin/wire boost:validate --module=Mystique --strict --json`
     5. `php vendor/bin/wire test:e2e --module=Mystique --json`
