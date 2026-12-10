<?php

declare(strict_types=1);

namespace Totoglu\Mystique\Query;

use ProcessWire\DatabaseQuerySelect;
use ProcessWire\DatabaseQuerySelectFulltext;
use ProcessWire\Field;
use ProcessWire\FieldtypeMystique;
use ProcessWire\Inputfield;
use ProcessWire\InputfieldFloat;
use ProcessWire\InputfieldHasArrayValue;
use ProcessWire\InputfieldInteger;
use ProcessWire\InputfieldPage;
use ProcessWire\InputfieldSelect;
use ProcessWire\Language;
use ProcessWire\Languages;
use ProcessWire\PageFinderException;
use ProcessWire\Selector;
use ProcessWire\Wire;
use ProcessWire\WireDatabasePDO;
use ProcessWire\WireException;
use Totoglu\Mystique\FormManager;

/**
 * Type-aware JSON selector query engine for `FieldtypeMystique`.
 *
 * Supports exact/numeric/range comparisons, `JSON_CONTAINS` for multi-value select/page
 * subfields, multi-language fallback matching, `LEFT JOIN ... IS NULL` semantics for `!=`
 * and empty queries, and FULLTEXT pre-filtered LIKE/RLIKE matching for `*=`, `~=`, `~|=`.
 */
final class MystiqueQueryEngine extends Wire
{
	private const string SUBFIELD_PATTERN = '/^[A-Za-z0-9_][A-Za-z0-9_-]*$/';

	/** @var array<string, Inputfield>|null */
	private ?array $cachedFlatInputfields = null;

	public function __construct(
		private readonly Field $field,
		private readonly FieldtypeMystique $fieldtype,
	) {
		parent::__construct();
	}

	/**
	 * Populate a ProcessWire `DatabaseQuerySelect` for a Mystique field/subfield selector.
	 *
	 * @throws WireException|PageFinderException
	 */
	public function getMatchQuery(
		DatabaseQuerySelect $query,
		string $table,
		string $subfield,
		string $operator,
		mixed $value,
	): DatabaseQuerySelect {
		$database = $this->wire()->database;
		$escapedTable = $database->escapeTable($table);
		$dataType = strtolower((string) ($this->field->get('dataType') ?: 'longtext'));

		// Top-level search (`my_mystique%=term` or `my_mystique.data*=term`)
		if ($subfield === '' || $subfield === 'data') {
			$matchVal = is_array($value) || is_int($value) || is_string($value)
				? $value
				: (is_scalar($value) ? (string) $value : '');

			if ($dataType !== 'json' && $database->dialect()->supportsFulltext()) {
				/** @var DatabaseQuerySelectFulltext $ft */
				$ft = $this->wire(new DatabaseQuerySelectFulltext($query));
				$ft->match($table, 'data', $operator, $matchVal);

				return $query;
			}

			/** @var \Totoglu\Mystique\MystiqueQuerySelectFulltext $ft */
			$ft = $this->wire(new \Totoglu\Mystique\MystiqueQuerySelectFulltext($query));
			$ft->match($table, 'data', $operator, $matchVal);

			return $query;
		}

		if (preg_match(self::SUBFIELD_PATTERN, $subfield) !== 1) {
			throw new WireException(sprintf('Invalid Mystique subfield name "%s" in selector.', $subfield));
		}

		$selector = $query->get('selector');
		$selectorNot = $selector instanceof Selector && (bool) $selector->not;
		$not = $selectorNot || $operator === '!=';

		$fieldTable = $database->escapeTable($this->field->getTable());
		$inputfield = $this->resolveSubfieldInputfield($subfield);
		$isPageRef = $inputfield instanceof InputfieldPage;
		$isSelect = $inputfield instanceof InputfieldSelect;
		$hasArrayValue = $inputfield instanceof InputfieldHasArrayValue;
		$isFloat = $inputfield instanceof InputfieldFloat;
		$isInteger = !$isFloat && $inputfield instanceof InputfieldInteger;
		$isLanguageField = $inputfield instanceof Inputfield && !empty($inputfield->useLanguages);

		$jsonExpr = "JSON_EXTRACT(`{$escapedTable}`.`data`, '$.\"{$subfield}\"')";
		$unquotedExpr = $this->buildUnquotedExpression($escapedTable, $subfield, $isLanguageField);
		$parentQuery = $query->get('parentQuery');
		$parentQueryObj = $parentQuery instanceof DatabaseQuerySelect ? $parentQuery : null;
		$strVal = is_scalar($value) ? (string) $value : '';

		// 1. Exact / Not-Equals for Page, Select, or multi-value array subfields
		if ($operator === '=' || $operator === '!=') {
			if (($isPageRef || $isSelect || $hasArrayValue) && $strVal !== '') {
				$matchVal = $value;
				if ($isPageRef && !ctype_digit($strVal)) {
					$resolvedPage = $this->wire()->pages->get($this->wire()->sanitizer->selectorValue($strVal));
					$matchVal = $resolvedPage->id > 0 ? (int) $resolvedPage->id : 0;
				} elseif (ctype_digit($strVal)) {
					$matchVal = (int) $strVal;
				}

				if ($parentQueryObj !== null) {
					$jsonNeedle = (string) json_encode([$subfield => $matchVal], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
					$jsonBindKey = $query->bindValueGetKey($jsonNeedle);
					$scalarBindKey = $query->bindValueGetKey((string) $matchVal);

					$parentQueryObj->leftjoin(
						"`{$fieldTable}` AS `{$escapedTable}` ON `{$escapedTable}`.pages_id=pages.id " .
						"AND (JSON_CONTAINS(`{$escapedTable}`.`data`, {$jsonBindKey})=1 OR {$unquotedExpr}={$scalarBindKey})"
					);
					$parentQueryObj->where($not ? "`{$escapedTable}`.pages_id IS NULL" : "`{$escapedTable}`.pages_id IS NOT NULL");

					return $query;
				}
			} elseif ($strVal === '') {
				// Empty (`=''`) or non-empty (`!=''`)
				if ($parentQueryObj !== null) {
					if ($isPageRef || $isSelect || $hasArrayValue) {
						$parentQueryObj->leftjoin(
							"`{$fieldTable}` AS `{$escapedTable}` ON `{$escapedTable}`.pages_id=pages.id " .
							"AND JSON_LENGTH(`{$escapedTable}`.`data`, '$.\"{$subfield}\"')>0"
						);
					} else {
						$parentQueryObj->leftjoin(
							"`{$fieldTable}` AS `{$escapedTable}` ON `{$escapedTable}`.pages_id=pages.id " .
							"AND ({$unquotedExpr} IS NOT NULL AND {$unquotedExpr}!='')"
						);
					}
					$isEmptyMatch = ($operator === '=') !== $selectorNot;
					$parentQueryObj->where($isEmptyMatch ? "`{$escapedTable}`.pages_id IS NULL" : "`{$escapedTable}`.pages_id IS NOT NULL");

					return $query;
				}

				$isEmptyMatch = ($operator === '=') !== $selectorNot;
				if ($isEmptyMatch) {
					$query->where("({$unquotedExpr}='' OR {$unquotedExpr} IS NULL)");
				} else {
					$query->where("({$unquotedExpr} IS NOT NULL AND {$unquotedExpr}!='')");
				}

				return $query;
			}
		}

		// 2. Scalar `!=` (or negated `=`) with proper LEFT JOIN IS NULL semantics (matches pages missing the Mystique row or key)
		if (($operator === '!=' || ($operator === '=' && $selectorNot)) && $parentQueryObj !== null) {
			if (($isInteger || $isFloat) && is_numeric($strVal)) {
				$bindKey = $query->bindValueGetKey($isInteger ? (int) $strVal : (float) $strVal);
				$castExpr = $isInteger ? "CAST({$unquotedExpr} AS SIGNED)" : "CAST({$unquotedExpr} AS DECIMAL(20,6))";
				$parentQueryObj->leftjoin(
					"`{$fieldTable}` AS `{$escapedTable}` ON `{$escapedTable}`.pages_id=pages.id " .
					"AND ({$unquotedExpr} IS NOT NULL AND {$unquotedExpr}!='' AND {$castExpr}={$bindKey})"
				);
			} else {
				$lowerVal = self::toLower($strVal);
				$bindKey = $query->bindValueGetKey($lowerVal);
				$parentQueryObj->leftjoin(
					"`{$fieldTable}` AS `{$escapedTable}` ON `{$escapedTable}`.pages_id=pages.id " .
					"AND LOWER({$unquotedExpr})={$bindKey}"
				);
			}
			$parentQueryObj->where("`{$escapedTable}`.pages_id IS NULL");

			return $query;
		}

		// 3. Standard comparison operators (`=`, `!=`, `<`, `<=`, `>`, `>=`)
		if ($database->isOperator($operator)) {
			$escapedOp = $database->escapeOperator($operator, WireDatabasePDO::operatorTypeComparison);

			if (($isInteger || $isFloat) && is_numeric($strVal)) {
				$numVal = $isInteger ? (int) $strVal : (float) $strVal;
				$castExpr = $isInteger ? "CAST({$unquotedExpr} AS SIGNED)" : "CAST({$unquotedExpr} AS DECIMAL(20,6))";
				$bindKey = $query->bindValueGetKey($numVal, $isInteger ? \PDO::PARAM_INT : \PDO::PARAM_STR);
				$query->where("({$unquotedExpr} IS NOT NULL AND {$unquotedExpr}!='' AND {$castExpr}{$escapedOp}{$bindKey})");

				return $query;
			}

			if (ctype_digit($strVal) && $operator === '=') {
				$bindKeyInt = $query->bindValueGetKey((int) $strVal, \PDO::PARAM_INT);
				$bindKeyStr = $query->bindValueGetKey($strVal, \PDO::PARAM_STR);
				$query->where("({$jsonExpr}={$bindKeyInt} OR {$unquotedExpr}={$bindKeyStr})");

				return $query;
			}

			$lowerVal = self::toLower($strVal);
			$bindKey = $query->bindValueGetKey($lowerVal);
			$query->where("(LOWER({$unquotedExpr}){$escapedOp}{$bindKey})");

			return $query;
		}

		// 4. Fulltext phrase `*=` -> FULLTEXT pre-filter (when indexed) + LIKE confirmation on subfield
		if ($operator === '*=' || $operator === '*+=') {
			if ($dataType !== 'json') {
				$this->applyFulltextPreFilter($query, $escapedTable, '*=', $strVal, false);
			}
			$operator = '%=';
		}

		// 5. Substring / prefix / suffix LIKE operators
		if (in_array($operator, ['%=', '^=', '$=', '%^=', '%$='], true)) {
			$escapedLike = addcslashes(self::toLower($strVal), '%_\\');
			$likePattern = match ($operator) {
				'^=', '%^=' => $escapedLike . '%',
				'$=', '%$=' => '%' . $escapedLike,
				default => '%' . $escapedLike . '%',
			};
			$likeKeyword = $not ? 'NOT LIKE' : 'LIKE';
			$bindKey = $query->bindValueGetKey($likePattern);
			$query->where("(LOWER({$unquotedExpr}) {$likeKeyword} {$bindKey})");

			return $query;
		}

		// 6. All-words / any-words operators (`~=`, `~|=`, `~%=`, `~|%=`, `**=`)
		if (in_array($operator, ['~=', '~|=', '~%=', '~|%=', '**='], true)) {
			$words = preg_split('/\s+/', trim($strVal), -1, PREG_SPLIT_NO_EMPTY) ?: [];
			if ($words === []) {
				$query->where('(1>2)');
				return $query;
			}

			$isAny = str_contains($operator, '|') || $operator === '**=';
			$isSubstringWords = str_contains($operator, '%');

			if (!$isSubstringWords && $dataType !== 'json' && in_array($operator, ['~=', '~|='], true)) {
				$this->applyFulltextPreFilter($query, $escapedTable, $operator, $strVal, $not);
			}

			$wheres = [];
			foreach ($words as $word) {
				$lowerWord = self::toLower($word);
				if ($isSubstringWords) {
					$likeKeyword = $not ? 'NOT LIKE' : 'LIKE';
					$bindKey = $query->bindValueGetKey('%' . addcslashes($lowerWord, '%_\\') . '%');
					$wheres[] = "(LOWER({$unquotedExpr}) {$likeKeyword} {$bindKey})";
				} else {
					$rlikeKeyword = $not ? 'NOT RLIKE' : 'RLIKE';
					$quotedWord = preg_quote($lowerWord);
					$pattern = '([[:blank:]]|[[:punct:]]|[[:space:]]|>|^)' . $quotedWord . '([[:blank:]]|[[:punct:]]|[[:space:]]|<|$)';
					$bindKey = $query->bindValueGetKey($pattern);
					$wheres[] = "(LOWER({$unquotedExpr}) {$rlikeKeyword} {$bindKey})";
				}
			}

			$glue = $isAny ? ' OR ' : ' AND ';
			$query->where('(' . implode($glue, $wheres) . ')');

			return $query;
		}

		throw new PageFinderException(sprintf('Unimplemented Mystique selector operator "%s".', $operator));
	}

	/**
	 * Build the unquoted JSON expression, using active language fallback for `useLanguages` subfields.
	 */
	private function buildUnquotedExpression(string $escapedTable, string $subfield, bool $isLanguageField): string
	{
		$defaultExpr = "JSON_UNQUOTE(JSON_EXTRACT(`{$escapedTable}`.`data`, '$.\"{$subfield}\"'))";

		if (!$isLanguageField) {
			return $defaultExpr;
		}

		$languages = $this->wire()->languages;
		$userLang = $this->wire()->user->language;
		if (!$languages instanceof Languages || !$userLang instanceof Language || $userLang->isDefault()) {
			return $defaultExpr;
		}

		$langSubfield = $subfield . $userLang->id;
		$langExpr = "JSON_UNQUOTE(JSON_EXTRACT(`{$escapedTable}`.`data`, '$.\"{$langSubfield}\"'))";

		return "COALESCE(NULLIF({$langExpr}, ''), {$defaultExpr})";
	}

	/**
	 * Add a fast FULLTEXT index pre-filter on the `data` column before confirming the exact JSON subfield.
	 */
	private function applyFulltextPreFilter(
		DatabaseQuerySelect $query,
		string $escapedTable,
		string $operator,
		string $value,
		bool $not,
	): void {
		if ($not) {
			return;
		}
		if (!$this->wire()->database->dialect()->supportsFulltext()) {
			return;
		}

		/** @var DatabaseQuerySelectFulltext $ft */
		$ft = $this->wire(new DatabaseQuerySelectFulltext($query));
		$ft->allowOrder(false);
		$ft->match($escapedTable, 'data', $operator, $value);
	}

	/**
	 * Resolve the configured `Inputfield` for a subfield name so queries are type-aware.
	 */
	private function resolveSubfieldInputfield(string $subfield): ?Inputfield
	{
		if ($this->cachedFlatInputfields === null) {
			$resource = $this->fieldtype->resolveFieldResource($this->field);
			if ($resource['fields'] === []) {
				$this->cachedFlatInputfields = [];
			} else {
				/** @var FormManager $formManager */
				$formManager = $this->wire(new FormManager([
					'prefix' => $this->field->name . '_',
					'fields' => $resource['fields'],
				], [], null, $this->field));
				$this->cachedFlatInputfields = $formManager->getFlatInputfields();
			}
		}

		return $this->cachedFlatInputfields[$subfield] ?? null;
	}

	private static function toLower(string $value): string
	{
		return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
	}
}
