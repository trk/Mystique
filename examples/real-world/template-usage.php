<?php // __(file-not-translatable)

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Mystique\MystiqueValue;

/** @var Page $page */
/** @var MystiqueValue $specs */
$specs = $page->get('yacht_specs');

$headline = $this->wire()->sanitizer->entities((string) $specs->getLanguageValue('headline'));
$classLabel = $specs->optionLabel('yacht_class', (string) $specs->get('yacht_class'));
$weeklyRate = (float) $specs->get('pricing_weekly_rate');
$currency = (string) $specs->get('pricing_currency_code');

echo "<h1>{$headline}</h1>\n";
echo "<p>{$classLabel} - {$specs->get('cabins')} cabins - {$weeklyRate} {$currency}/week</p>\n";

if ($specs->hero_image instanceof Pageimage) {
	$thumb = $specs->hero_image->size(1200, 675);
	echo '<img src="' . $this->wire()->sanitizer->entities($thumb->url) . '" alt="' . $headline . '" />';
}

// Query yachts with type-aware JSON selectors
$gulets = $this->wire()->pages->find(
	'template=yacht, yacht_specs.yacht_class=gulet, yacht_specs.cabins>=4, yacht_specs.pricing_weekly_rate<=25000, limit=20'
);
