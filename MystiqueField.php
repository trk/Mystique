<?php

declare(strict_types=1);

namespace ProcessWire;

/**
 * Companion Field class for FieldtypeMystique settings autocompletion.
 *
 * @property string $resource Resource caller identifier (e.g. "templates.seo-fields" or "mystique.example-dive")
 * @property bool $useJson Whether to load field definitions from an inline JSON string instead of a config file
 * @property string $jsonString Inline JSON resource definition used when $useJson is enabled
 * @property int $hideWrap Disable surrounding fieldset wrapper in page editor (1 = hidden, 0 = visible)
 * @property bool $useEntityEncode Auto-HTML-entity-encode plain text subfields when page output formatting is enabled
 * @property string $dataType Database storage column type ('longtext', 'mediumtext', 'text', or 'json')
 * @property string $dataTypeNow Internal last-applied database column type
 * @property bool $allowImport Allow importing Mystique field values from exported JSON in page editor
 * @property bool $allowExport Display export JSON textarea in page editor
 * @property int $schemaVersion Internal database schema version for FieldtypeMystique
 */
class MystiqueField extends Field
{
}
