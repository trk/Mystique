---
name: pw-mystique
description: "Use when working with ProcessWire Mystique (FieldtypeMystique, InputfieldMystique, Totoglu\\Mystique): defining config-driven dynamic subfields, reusable @fieldset imports, HostPage image/file subfields, required/requiredIf rules, Repeater/Tab/AJAX setups, or querying Mystique JSON subfields in selectors."
---

# ProcessWire Mystique Skill

Use `Mystique` (`FieldtypeMystique` + `InputfieldMystique`) to define config-driven dynamic subfield groups stored as queryable JSON in ProcessWire with native `Page`, `Pageimage`, `Pagefile`, multi-language, `@fieldset:`, and Repeater/Tab/AJAX support.

## Defining Resources & `@fieldset:` Imports

Place resources in `site/templates/configs/{Mystique,mystique}.<name>.{php,json}` and reusable fieldsets in `site/templates/configs/fieldsets/<name>.{php,json}`:

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

return [
	'name' => 'card-settings',
	'title' => __('Card Settings', __FILE__),
	'fields' => [
		'heading' => [
			'label' => __('Heading', __FILE__),
			'type' => Mystique::TEXT,
			'useLanguages' => true,
			'required' => true,
		],
		'hero_image' => [
			'label' => __('Hero Image', __FILE__),
			'type' => Mystique::IMAGE,
			'maxFiles' => 1,
		],
		'featured' => [
			'label' => __('Featured', __FILE__),
			'type' => Mystique::CHECKBOX,
		],
		'cta_label' => [
			'label' => __('CTA Label', __FILE__),
			'type' => Mystique::TEXT,
			'showIf' => 'featured=1',
			'requiredIf' => 'featured=1',
		],
		// Reusable fieldset with auto-prefix ("billing_") and inner tab display
		'billing' => [
			'import' => '@fieldset:_address',
			'type' => 'tab',
			'label' => __('Billing Address', __FILE__),
		],
	],
];
```

## Reading Native Types & Querying

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

/** @var \Totoglu\Mystique\MystiqueValue $card */
$card = $page->card_settings;

$heading = (string) $card->getLanguageValue('heading');
if ($card->hero_image instanceof Pageimage) {
	$thumbUrl = $card->hero_image->size(600, 400)->url;
}

// Type-aware selectors (numeric, !=, multi-value, page ref, fulltext + LIKE)
$featured = $this->wire()->pages->find('template=page, card_settings.featured=1, card_settings.heading*=Updated, limit=25');
```

## Key Guardrails

- **Native Outputs:** `Mystique::IMAGE` (`maxFiles=1` + `of(true)`) returns `Pageimage|null` (else `Pageimages`); `Mystique::FILE` returns `Pagefile|null` (else `Pagefiles`); `Mystique::PAGE` returns `PageArray`, `Page|false`, or `Page|NullPage` per `derefAsPage`.
- **Caching:** Static configs and `@fieldset:` trees are cached in `WireCache` with `filemtime` + `filesize` fingerprinting per language ID; Closure configs execute live.
- **Full API Reference:** See `site/modules/Mystique/API.md` for all signatures and configuration contracts.
