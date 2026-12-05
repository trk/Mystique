<?php

declare(strict_types=1);

namespace Totoglu\Mystique;

use ProcessWire\DatabaseQuerySelect;
use ProcessWire\DatabaseQuerySelectFulltext;
use ProcessWire\WireDatabasePDO;
use ProcessWire\WireException;

/**
 * JSON-aware query matcher for FieldtypeMystique subfield selectors.
 *
 * Translates selector operations into parameterized SQL expressions over
 * JSON_UNQUOTE(JSON_EXTRACT(`table`.`data`, '$."subfield"')) with strict
 * subfield identifier validation and LIKE-based fulltext fallbacks.
 */
class MystiqueQuerySelectFulltext extends DatabaseQuerySelectFulltext
{
	private const string SUBFIELD_PATTERN = '/^[A-Za-z0-9_][A-Za-z0-9_-]*$/';

	/** @var DatabaseQuerySelect */
	protected $query;

	protected string $jsonFieldName = '';

	/**
	 * @param DatabaseQuerySelect $query
	 */
	public function __construct(DatabaseQuerySelect $query)
	{
		parent::__construct($query);

		// JSON_EXTRACT expressions cannot use MySQL FULLTEXT MATCH/AGAINST indexes.
		$this->forceLike = true;
		$this->likeAlternateOperators = array_merge($this->likeAlternateOperators, [
			'*+=' => '%=',
			'**=' => '~|%=',
			'**+=' => '~|%=',
			'~+=' => '~%=',
			'~*=' => '~%=',
			'~~=' => '~%=',
			'~|*=' => '~|%=',
			'~|+=' => '~|%=',
		]);
	}

	/**
	 * Build a validated SQL expression targeting either a JSON subfield or the raw data column.
	 *
	 * @throws WireException When the subfield identifier contains unsafe characters
	 */
	protected function buildJsonFieldExpression(string $tableName, string $fieldName): string
	{
		$escapedTable = $this->wire()->database->escapeTable($tableName);

		if ($fieldName === '' || $fieldName === 'data') {
			return "`{$escapedTable}`.`data`";
		}

		if (preg_match(self::SUBFIELD_PATTERN, $fieldName) !== 1) {
			throw new WireException(sprintf('Invalid Mystique subfield name "%s" in selector.', $fieldName));
		}

		return "JSON_UNQUOTE(JSON_EXTRACT(`{$escapedTable}`.`data`, '$.\"{$fieldName}\"'))";
	}

	/**
	 * @return string
	 */
	protected function tableField()
	{
		if ($this->jsonFieldName !== '') {
			return $this->jsonFieldName;
		}

		return $this->buildJsonFieldExpression($this->tableName, $this->fieldName);
	}

	/**
	 * Match equals, not equals, less, greater, etc.
	 *
	 * @param string $value
	 */
	protected function matchEquals($value): void
	{
		$op = $this->wire()->database->escapeOperator($this->operator, WireDatabasePDO::operatorTypeComparison);
		$this->query->where("{$this->jsonFieldName}{$op}?", $value);
	}

	/**
	 * Match empty string, null, or missing JSON key.
	 */
	protected function matchIsEmpty(): void
	{
		$this->query->where("({$this->jsonFieldName}='' OR {$this->jsonFieldName} IS NULL)");
	}

	/**
	 * Match present, non-null, and non-empty value.
	 */
	protected function matchIsNotEmpty(): void
	{
		$this->query->where("({$this->jsonFieldName} IS NOT NULL AND {$this->jsonFieldName}!='')");
	}

	/**
	 * Match starts-with or ends-with using LIKE rather than FULLTEXT MATCH.
	 *
	 * @param string $value
	 */
	protected function matchStartEnd($value): void
	{
		$this->matchLikeStartEnd($value);
	}

	/**
	 * Match LIKE phrase.
	 *
	 * @param string $value
	 */
	protected function matchLikePhrase($value): void
	{
		$likeType = $this->not ? 'NOT LIKE' : 'LIKE';
		$this->query->where("{$this->jsonFieldName} {$likeType} ?", '%' . $this->escapeLike($value) . '%');
	}

	/**
	 * Match literal starts-with or ends-with using LIKE.
	 *
	 * @param string $value
	 */
	protected function matchLikeStartEnd($value): void
	{
		$likeType = $this->not ? 'NOT LIKE' : 'LIKE';
		if (str_contains($this->operator, '^')) {
			$this->query->where("{$this->jsonFieldName} {$likeType} ?", $this->escapeLike($value) . '%');
		} else {
			$this->query->where("{$this->jsonFieldName} {$likeType} ?", '%' . $this->escapeLike($value));
		}
	}

	/**
	 * Match words (all or any) using LIKE.
	 *
	 * @param string $value
	 */
	protected function matchLikeWords($value): void
	{
		$likeType = $this->not ? 'NOT LIKE' : 'LIKE';
		$any = str_contains($this->operator, '|');
		$words = $this->words($value);
		$binds = [];
		$wheres = [];

		foreach ($words as $word) {
			$escaped = $this->escapeLike($word);
			if ($escaped === '') {
				continue;
			}
			if ($any) {
				$bindKey = $this->query->getUniqueBindKey();
				$wheres[] = "({$this->jsonFieldName} {$likeType} {$bindKey})";
				$binds[$bindKey] = "%{$escaped}%";
			} else {
				$this->query->where("({$this->jsonFieldName} {$likeType} ?)", "%{$escaped}%");
			}
		}

		if ($any && $wheres !== []) {
			$this->query->where('(' . implode(' OR ', $wheres) . ')');
			$this->query->bindValues($binds);
		}
	}

	/**
	 * Validate and set JSON subfield expression before running field match.
	 *
	 * @param string $fieldName
	 * @param string|int|array<mixed> $value
	 */
	protected function matchFieldName($fieldName, $value): void
	{
		$this->jsonFieldName = $this->buildJsonFieldExpression($this->tableName, (string) $fieldName);
		parent::matchFieldName($fieldName, $value);
	}

	/**
	 * Update the query to match the given table, subfield, operator, and value.
	 *
	 * @param string $tableName
	 * @param string $fieldName
	 * @param string $operator
	 * @param string|int|array<mixed> $value
	 * @return $this
	 * @throws WireException
	 */
	public function match($tableName, $fieldName, $operator, $value)
	{
		if (is_string($fieldName)) {
			$this->jsonFieldName = $this->buildJsonFieldExpression($tableName, $fieldName);
		}

		return parent::match($tableName, $fieldName, $operator, $value);
	}
}
