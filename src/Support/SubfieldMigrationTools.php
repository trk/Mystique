<?php

declare(strict_types=1);

namespace Totoglu\Mystique\Support;

use ProcessWire\Field;
use ProcessWire\Language;
use ProcessWire\Languages;
use ProcessWire\Notice;
use ProcessWire\Wire;
use ProcessWire\WireException;

/**
 * Database schema maintenance and transactional subfield rename utilities for `FieldtypeMystique`.
 */
final class SubfieldMigrationTools extends Wire
{
	public const string DEFAULT_DATA_TYPE = 'longtext';

	/** @var list<string> */
	public const array ALLOWED_DATA_TYPES = [
		'longtext',
		'mediumtext',
		'text',
		'json',
	];

	private const string SUBFIELD_PATTERN = '/^[A-Za-z0-9_][A-Za-z0-9_-]*$/';

	/**
	 * Normalize a configured `dataType` to one of `ALLOWED_DATA_TYPES`.
	 */
	public static function normalizeDataType(mixed $dataType): string
	{
		if (is_string($dataType)) {
			$lower = strtolower(trim($dataType));
			if (in_array($lower, self::ALLOWED_DATA_TYPES, true)) {
				return $lower;
			}
		}

		return self::DEFAULT_DATA_TYPE;
	}

	/**
	 * Migrate a `FieldtypeMystique` field's `data` column between `text`, `mediumtext`, `longtext`, and `json`.
	 */
	public function updateDatabaseSchema(Field $field, string $dataType): bool
	{
		if ((bool) $this->wire()->config->demo) {
			return false;
		}

		$normalized = self::normalizeDataType($dataType);
		$database = $this->wire()->database;
		$table = $database->escapeTable($field->getTable());

		if (!$database->tableExists($table)) {
			return false;
		}

		$columns = $database->getColumns($table, 'data');
		$currentType = is_array($columns) && isset($columns['type']) && is_string($columns['type'])
			? strtolower($columns['type'])
			: '';

		if ($currentType === $normalized) {
			return true;
		}

		try {
			$database->exec("DROP INDEX `data` ON `{$table}`");
		} catch (\Throwable) {
			// Index may not exist when previous type was json
		}

		$sqlType = strtoupper($normalized);
		$database->exec("ALTER TABLE `{$table}` MODIFY `data` {$sqlType} NOT NULL");

		if ($normalized !== 'json') {
			$database->exec("CREATE FULLTEXT INDEX `data` ON `{$table}` (`data`)");
		}

		$this->message(sprintf('Updated %s.data column type to %s', $table, $sqlType), Notice::log);

		return true;
	}

	/**
	 * Transactionally rename a subfield key (and all per-language variants `{$old}{$langId}`)
	 * in the JSON `data` column across all rows of a `FieldtypeMystique` field.
	 *
	 * @throws WireException When subfield names are invalid
	 */
	public function renameSubfieldData(Field $field, string $oldName, string $newName): int
	{
		if ((bool) $this->wire()->config->demo) {
			throw new \ProcessWire\WirePermissionException('Schema migrations are disabled in demo mode.');
		}

		if (preg_match(self::SUBFIELD_PATTERN, $oldName) !== 1) {
			throw new WireException(sprintf('Invalid source subfield name "%s".', $oldName));
		}
		if (preg_match(self::SUBFIELD_PATTERN, $newName) !== 1) {
			throw new WireException(sprintf('Invalid target subfield name "%s".', $newName));
		}
		if ($oldName === $newName) {
			return 0;
		}

		$database = $this->wire()->database;
		$table = $database->escapeTable($field->getTable());
		if (!$database->tableExists($table)) {
			return 0;
		}

		$sql =
			"UPDATE `{$table}` " .
			"SET `data` = JSON_SET(JSON_REMOVE(`data`, :oldPath), :newPath, JSON_EXTRACT(`data`, :oldPath)) " .
			"WHERE JSON_EXTRACT(`data`, :oldPath) IS NOT NULL";

		$rowCount = 0;
		$database->beginTransaction();

		try {
			$stmt = $database->prepare($sql);

			// 1. Primary key
			$stmt->execute([
				':oldPath' => '$."' . $oldName . '"',
				':newPath' => '$."' . $newName . '"',
			]);
			$rowCount = $stmt->rowCount();

			// 2. Per-language variants (e.g. title1023 -> heading1023)
			$languages = $this->wire()->languages;
			if ($languages instanceof Languages) {
				foreach ($languages as $language) {
					if (!$language instanceof Language || $language->isDefault()) {
						continue;
					}
					$langId = (string) $language->id;
					$stmt->execute([
						':oldPath' => '$."' . $oldName . $langId . '"',
						':newPath' => '$."' . $newName . $langId . '"',
					]);
				}
			}

			$database->commit();
		} catch (\Throwable $e) {
			$database->rollBack();
			throw new WireException('Failed to rename Mystique subfield data: ' . $e->getMessage(), 0, $e);
		}

		return $rowCount;
	}
}
