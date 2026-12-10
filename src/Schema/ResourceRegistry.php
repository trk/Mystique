<?php

declare(strict_types=1);

namespace Totoglu\Mystique\Schema;

use Closure;
use ProcessWire\Field;
use ProcessWire\FieldtypeMystique;
use ProcessWire\Language;
use ProcessWire\Languages;
use ProcessWire\NullPage;
use ProcessWire\Page;
use ProcessWire\Wire;
use ProcessWire\WireCache;
use Totoglu\Mystique\Finder;
use Totoglu\Mystique\MystiqueValue;

/**
 * Discovers, validates, compiles, and caches Mystique resource and reusable `@fieldset:` definitions
 * with `filemtime` + `filesize` dependency fingerprinting and language-scoped `WireCache` isolation.
 */
final class ResourceRegistry extends Wire
{
	public const string CACHE_NAMESPACE = 'Mystique.Resources';

	protected string $defaultBase = 'templates';

	protected bool $resourcesDiscovered = false;

	protected bool $fieldsetsDiscovered = false;

	/**
	 * @var array<string, array<string, array{path: string, caller: string, base: string, name: string}>>
	 */
	protected array $resources = [];

	/**
	 * @var array<string, array{path: string, caller: string, base: string, name: string}>
	 */
	protected array $fieldsets = [];

	/**
	 * Per-request memory cache for compiled static resources keyed by `cacheKey`.
	 *
	 * @var array<string, array{
	 *     resource: array{path: string, caller: string, base: string, name: string, title: string, fields: array<string, array<string, mixed>>, schemaHash: string, isDynamic: bool},
	 *     dependencies: array<string, array{mtime: int, size: int}>
	 * }>
	 */
	protected array $compiledCache = [];

	/**
	 * Per-request cache of directory mtime fingerprint when discovery ran.
	 *
	 * @var array<string, int>
	 */
	protected array $discoveryDirMtimes = [];

	private ?FieldsetExpander $expander = null;

	public function getExpander(): FieldsetExpander
	{
		if ($this->expander === null) {
			$this->expander = new FieldsetExpander($this);
		}

		return $this->expander;
	}

	/**
	 * Clear both per-request memory caches and persistent `WireCache` entries for Mystique resources.
	 */
	public function clearCache(): void
	{
		$this->resetResources();
		$this->compiledCache = [];
		if (!(bool) $this->wire()->config->demo) {
			$this->wire()->cache->deleteFor(self::CACHE_NAMESPACE);
		}
	}

	/**
	 * Reset in-memory discovery maps so subsequent calls re-scan config directories.
	 */
	public function resetResources(): void
	{
		$this->resources = [];
		$this->fieldsets = [];
		$this->resourcesDiscovered = false;
		$this->fieldsetsDiscovered = false;
		$this->discoveryDirMtimes = [];
		$this->compiledCache = [];
	}

	/**
	 * Discover and return all Mystique resource files grouped by base directory name.
	 *
	 * @return array<string, array<string, array{path: string, caller: string, base: string, name: string}>>
	 */
	public function getResources(): array
	{
		if ($this->resourcesDiscovered) {
			return $this->resources;
		}

		$this->discoverResources();

		return $this->resources;
	}

	/**
	 * Discover and return all dedicated reusable `@fieldset:` files indexed by caller and short name.
	 *
	 * @return array<string, array{path: string, caller: string, base: string, name: string}>
	 */
	public function getFieldsets(): array
	{
		if ($this->fieldsetsDiscovered) {
			return $this->fieldsets;
		}

		$this->discoverFieldsets();

		return $this->fieldsets;
	}

	/**
	 * Look up metadata for a single resource by caller ("base.name") or short name ("name").
	 *
	 * @return array{path: string, caller: string, base: string, name: string, title: string, fields: array<string, array<string, mixed>>, schemaHash: string, isDynamic: bool}
	 */
	public function getResource(string $name): array
	{
		$parts = explode('.', $name, 2);

		if (isset($parts[1])) {
			$base = strtolower($parts[0]);
			$shortName = strtolower($parts[1]);
		} else {
			$base = $this->defaultBase;
			$shortName = strtolower($name);
		}

		$resource = self::emptyResource();

		if ($base !== '' && $shortName !== '') {
			$resources = $this->getResources();
			if (!isset($resources[$base][$shortName]) && !$this->isDiscoveryFresh()) {
				$this->discoverResources();
				$resources = $this->resources;
			}
			if (isset($resources[$base][$shortName])) {
				$resource = array_merge($resource, $resources[$base][$shortName]);
			}
		}

		return $resource;
	}

	/**
	 * Load, expand `@fieldset:` imports, and return a compiled resource definition.
	 *
	 * Static PHP array and JSON resources are cached in `WireCache` with `filemtime` + `filesize`
	 * fingerprinting across the root file and all transitive `@fieldset:` dependencies, scoped by
	 * active language ID. Dynamic PHP Closure resources are always evaluated live.
	 *
	 * @return array{path: string, caller: string, base: string, name: string, title: string, fields: array<string, array<string, mixed>>, schemaHash: string, isDynamic: bool}
	 */
	public function loadResource(
		string $name,
		?Page $page = null,
		?Field $field = null,
		?MystiqueValue $value = null,
	): array {
		$resource = $this->getResource($name);

		if ($resource['path'] === '') {
			return $resource;
		}

		$file = $resource['path'];
		if (!is_file($file) || !is_readable($file) || is_link($file)) {
			return $resource;
		}

		$langId = $this->currentLanguageId();
		$cacheKey = 'res_' . hash('sha256', $resource['caller'] . '|' . $file . '|' . $langId);

		$cached = $this->getValidCachedEntry($cacheKey);
		if ($cached !== null) {
			return $cached;
		}

		$dependencies = [];
		$this->recordDependency($dependencies, $file);

		$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
		$data = [];
		$isDynamic = false;

		if ($ext === 'json') {
			$raw = file_get_contents($file);
			if (is_string($raw) && $raw !== '') {
				$decoded = json_decode($raw, true, 64);
				if (is_array($decoded)) {
					$data = $decoded;
				}
			}
		} else {
			$loaded = require $file;

			if ($loaded instanceof Closure) {
				$isDynamic = true;
				if ($page instanceof Page && !$page instanceof NullPage && $page->id > 0 && $field instanceof Field && $value === null) {
					$fieldtype = $field->type;
					if ($fieldtype instanceof FieldtypeMystique) {
						$rawValue = $fieldtype->loadPageField($page, $field);
						/** @var MystiqueValue $hydrated */
						$hydrated = $this->wire(new MystiqueValue(is_string($rawValue) || is_array($rawValue) ? $rawValue : null));
						$value = $hydrated;
					}
				}
				$loaded = $loaded($page, $field, $value);
			}

			if (is_array($loaded)) {
				$data = $loaded;
			}
		}

		if (isset($data['title']) && is_string($data['title']) && $data['title'] !== '') {
			$resource['title'] = $data['title'];
		}

		$fallbackName = isset($data['name']) && is_string($data['name']) && $data['name'] !== ''
			? $data['name']
			: basename($file);
		if ($resource['title'] === '') {
			$resource['title'] = $fallbackName;
		}

		$rawFields = isset($data['fields']) && is_array($data['fields']) ? $data['fields'] : [];
		$expandedFields = $this->getExpander()->expand(
			$rawFields,
			$page,
			$field,
			$value,
			[$resource['caller']],
			$dependencies
		);

		$resource['fields'] = $expandedFields;
		$resource['schemaHash'] = self::computeSchemaHash($expandedFields);
		$resource['isDynamic'] = $isDynamic;

		if (!$isDynamic) {
			$this->storeCachedEntry($cacheKey, $resource, $dependencies);
		}

		return $resource;
	}

	/**
	 * Resolve the active resource definition for a FieldtypeMystique Field (inline JSON or config file).
	 *
	 * @return array{path: string, caller: string, base: string, name: string, title: string, fields: array<string, array<string, mixed>>, schemaHash: string, isDynamic: bool}
	 */
	public function resolveFieldResource(Field $field, ?Page $page = null, ?MystiqueValue $value = null): array
	{
		$useJson = (bool) $field->get('useJson');
		$jsonString = $field->get('jsonString');

		if ($useJson && is_string($jsonString) && trim($jsonString) !== '') {
			$langId = $this->currentLanguageId();
			$cacheKey = 'json_' . hash('sha256', $jsonString . '|' . $langId);

			$cached = $this->getValidCachedEntry($cacheKey);
			if ($cached !== null) {
				return $cached;
			}

			$decoded = json_decode($jsonString, true, 64);
			if (!is_array($decoded)) {
				return self::emptyResource('json');
			}

			$name = isset($decoded['name']) && is_string($decoded['name']) ? $decoded['name'] : 'json';
			$title = isset($decoded['title']) && is_string($decoded['title']) && $decoded['title'] !== ''
				? $decoded['title']
				: $name;
			$rawFields = isset($decoded['fields']) && is_array($decoded['fields']) ? $decoded['fields'] : [];

			$dependencies = [];
			$expandedFields = $this->getExpander()->expand(
				$rawFields,
				$page,
				$field,
				$value,
				['json'],
				$dependencies
			);

			$resource = [
				'path' => '',
				'caller' => '',
				'base' => 'json',
				'name' => $name,
				'title' => $title,
				'fields' => $expandedFields,
				'schemaHash' => self::computeSchemaHash($expandedFields),
				'isDynamic' => false,
			];

			$this->storeCachedEntry($cacheKey, $resource, $dependencies);

			return $resource;
		}

		$resourceName = $field->get('resource');
		if (is_string($resourceName) && $resourceName !== '') {
			return $this->loadResource($resourceName, $page, $field, $value);
		}

		return self::emptyResource();
	}

	/**
	 * Load raw (unexpanded) fieldset definition by name or caller and record its file dependency.
	 *
	 * @param array<string, array{mtime: int, size: int}> $dependencies
	 * @return array{title: string, fields: array<string|int, mixed>}|null
	 * @internal Used by FieldsetExpander
	 */
	public function loadFieldsetRaw(
		string $targetName,
		?Page $page,
		?Field $field,
		?MystiqueValue $value,
		array &$dependencies,
	): ?array {
		$normalized = strtolower(trim($targetName));
		$file = '';

		$fieldsets = $this->getFieldsets();
		if (!isset($fieldsets[$normalized]) && !$this->isDiscoveryFresh()) {
			$this->discoverFieldsets();
			$fieldsets = $this->fieldsets;
		}
		if (isset($fieldsets[$normalized])) {
			$file = $fieldsets[$normalized]['path'];
		} else {
			// Fallback: allow importing any discovered Mystique resource as a fieldset
			$resource = $this->getResource($normalized);
			if ($resource['path'] !== '') {
				$file = $resource['path'];
			}
		}

		if ($file === '' || !is_file($file) || !is_readable($file) || is_link($file)) {
			return null;
		}

		$this->recordDependency($dependencies, $file);

		$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
		$data = [];

		if ($ext === 'json') {
			$raw = file_get_contents($file);
			if (is_string($raw) && $raw !== '') {
				$decoded = json_decode($raw, true, 64);
				if (is_array($decoded)) {
					$data = $decoded;
				}
			}
		} else {
			$loaded = require $file;
			if ($loaded instanceof Closure) {
				$loaded = $loaded($page, $field, $value);
			}
			if (is_array($loaded)) {
				$data = $loaded;
			}
		}

		$title = isset($data['title']) && is_string($data['title']) ? $data['title'] : '';
		$fields = isset($data['fields']) && is_array($data['fields'])
			? $data['fields']
			: (isset($data['title']) || isset($data['name']) ? [] : $data);

		return [
			'title' => $title,
			'fields' => $fields,
		];
	}

	/**
	 * @return array{path: string, caller: string, base: string, name: string, title: string, fields: array<string, array<string, mixed>>, schemaHash: string, isDynamic: bool}
	 */
	public static function emptyResource(string $base = ''): array
	{
		return [
			'path' => '',
			'caller' => '',
			'base' => $base,
			'name' => '',
			'title' => '',
			'fields' => [],
			'schemaHash' => '',
			'isDynamic' => false,
		];
	}

	/**
	 * Compute a stable SHA-256 fingerprint of an expanded field definition tree.
	 *
	 * @param array<string, array<string, mixed>> $fields
	 */
	public static function computeSchemaHash(array $fields): string
	{
		$encoded = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

		return hash('sha256', is_string($encoded) ? $encoded : '');
	}

	private function discoverResources(): void
	{
		$this->resources = [];
		$this->resourcesDiscovered = true;
		$this->snapshotDiscoveryDirectories();

		$allowedRoots = $this->allowedRoots();
		$paths = $this->wire()->config->paths;
		$searchPaths = implode(',', array_filter([
			(string) $paths->templates,
			(string) $paths->siteModules . '*/',
		]));

		$pattern = "{{$searchPaths}}configs/{Mystique.*.php,mystique.*.php,Mystique.*.json,mystique.*.json}";
		foreach (Finder::glob($pattern) as $file) {
			if (!is_file($file) || is_link($file)) {
				continue;
			}

			$realFile = realpath($file);
			if ($realFile === false || !self::isWithinAllowedRoots($realFile, $allowedRoots)) {
				continue;
			}

			$base = strtolower(basename(dirname(dirname($realFile))));
			$ext = pathinfo($realFile, PATHINFO_EXTENSION);
			$filename = basename($realFile);
			$stripped = preg_replace('/^(?:Mystique|mystique)\./', '', $filename);
			$stripped = is_string($stripped) ? $stripped : $filename;
			$name = strtolower(substr($stripped, 0, strlen($stripped) - strlen('.' . $ext)));

			if ($base === '' || $name === '') {
				continue;
			}

			$this->resources[$base][$name] = [
				'path' => $realFile,
				'caller' => $base . '.' . $name,
				'base' => $base,
				'name' => $name,
			];
		}
	}

	private function discoverFieldsets(): void
	{
		$this->fieldsets = [];
		$this->fieldsetsDiscovered = true;
		$this->snapshotDiscoveryDirectories();

		$allowedRoots = $this->allowedRoots();
		$paths = $this->wire()->config->paths;
		$searchPaths = implode(',', array_filter([
			(string) $paths->templates,
			(string) $paths->siteModules . '*/',
		]));

		$pattern = "{{$searchPaths}}configs/fieldsets/{*.php,*.json}";
		foreach (Finder::glob($pattern) as $file) {
			if (!is_file($file) || is_link($file)) {
				continue;
			}

			$realFile = realpath($file);
			if ($realFile === false || !self::isWithinAllowedRoots($realFile, $allowedRoots)) {
				continue;
			}

			$base = strtolower(basename(dirname(dirname(dirname($realFile)))));
			$ext = pathinfo($realFile, PATHINFO_EXTENSION);
			$name = strtolower(basename($realFile, '.' . $ext));
			if ($base === '' || $name === '') {
				continue;
			}

			$caller = $base . '.' . $name;
			$entry = [
				'path' => $realFile,
				'caller' => $caller,
				'base' => $base,
				'name' => $name,
			];

			$this->fieldsets[$caller] = $entry;
			// Prefer `templates` fieldsets on short-name lookup, otherwise first discovered
			if (!isset($this->fieldsets[$name]) || $base === $this->defaultBase) {
				$this->fieldsets[$name] = $entry;
			}
		}
	}

	private function snapshotDiscoveryDirectories(): void
	{
		$this->discoveryDirMtimes = $this->collectDirectoryMtimes();
	}

	private function isDiscoveryFresh(): bool
	{
		return $this->discoveryDirMtimes === $this->collectDirectoryMtimes();
	}

	/**
	 * @return array<string, int>
	 */
	private function collectDirectoryMtimes(): array
	{
		$mtimes = [];
		$paths = $this->wire()->config->paths;
		$candidates = [
			(string) $paths->templates . 'configs',
			(string) $paths->templates . 'configs/fieldsets',
		];

		$moduleConfigs = Finder::glob((string) $paths->siteModules . '*/configs', GLOB_ONLYDIR);
		foreach ($moduleConfigs as $dir) {
			$candidates[] = $dir;
			$candidates[] = $dir . '/fieldsets';
		}

		clearstatcache();
		foreach ($candidates as $dir) {
			if (is_dir($dir)) {
				$real = realpath($dir);
				if ($real !== false) {
					$mtime = filemtime($real);
					$mtimes[$real] = $mtime !== false ? $mtime : 0;
				}
			}
		}

		ksort($mtimes);

		return $mtimes;
	}

	/**
	 * @return array{path: string, caller: string, base: string, name: string, title: string, fields: array<string, array<string, mixed>>, schemaHash: string, isDynamic: bool}|null
	 */
	private function getValidCachedEntry(string $cacheKey): ?array
	{
		if (isset($this->compiledCache[$cacheKey])) {
			$entry = $this->compiledCache[$cacheKey];
			if ($this->areDependenciesFresh($entry['dependencies'])) {
				return $entry['resource'];
			}
			unset($this->compiledCache[$cacheKey]);
		}

		$persisted = $this->wire()->cache->getFor(self::CACHE_NAMESPACE, $cacheKey);
		if (
			is_array($persisted)
			&& isset($persisted['resource'], $persisted['dependencies'])
			&& is_array($persisted['resource'])
			&& is_array($persisted['dependencies'])
		) {
			/** @var array<string, array{mtime: int, size: int}> $deps */
			$deps = $persisted['dependencies'];
			if ($this->areDependenciesFresh($deps)) {
				/** @var array{path: string, caller: string, base: string, name: string, title: string, fields: array<string, array<string, mixed>>, schemaHash: string, isDynamic: bool} $resource */
				$resource = $persisted['resource'];
				$this->compiledCache[$cacheKey] = [
					'resource' => $resource,
					'dependencies' => $deps,
				];

				return $resource;
			}
		}

		return null;
	}

	/**
	 * @param array{path: string, caller: string, base: string, name: string, title: string, fields: array<string, array<string, mixed>>, schemaHash: string, isDynamic: bool} $resource
	 * @param array<string, array{mtime: int, size: int}> $dependencies
	 */
	private function storeCachedEntry(string $cacheKey, array $resource, array $dependencies): void
	{
		$payload = [
			'resource' => $resource,
			'dependencies' => $dependencies,
		];

		$this->compiledCache[$cacheKey] = $payload;
		if (!(bool) $this->wire()->config->demo) {
			$this->wire()->cache->saveFor(self::CACHE_NAMESPACE, $cacheKey, $payload, WireCache::expireNever);
		}
	}

	/**
	 * @param array<string, array{mtime: int, size: int}> $dependencies
	 */
	private function recordDependency(array &$dependencies, string $filePath): void
	{
		clearstatcache(true, $filePath);
		$mtime = filemtime($filePath);
		$size = filesize($filePath);
		$dependencies[$filePath] = [
			'mtime' => $mtime !== false ? $mtime : 0,
			'size' => $size !== false ? $size : 0,
		];
	}

	/**
	 * @param array<string, array{mtime: int, size: int}> $dependencies
	 */
	private function areDependenciesFresh(array $dependencies): bool
	{
		foreach ($dependencies as $filePath => $meta) {
			clearstatcache(true, $filePath);
			if (!is_file($filePath) || is_link($filePath)) {
				return false;
			}
			$mtime = filemtime($filePath);
			$size = filesize($filePath);
			if ($mtime === false || $size === false) {
				return false;
			}
			if ($mtime !== $meta['mtime'] || $size !== $meta['size']) {
				return false;
			}
		}

		return true;
	}

	private function currentLanguageId(): int
	{
		$languages = $this->wire()->languages;
		if (!$languages instanceof Languages) {
			return 0;
		}

		$userLang = $this->wire()->user->language;
		if ($userLang instanceof Language && $userLang->id > 0) {
			return (int) $userLang->id;
		}

		$defaultLang = $languages->getDefault();

		return $defaultLang instanceof Language ? (int) $defaultLang->id : 0;
	}

	/**
	 * @return list<string>
	 */
	private function allowedRoots(): array
	{
		$paths = $this->wire()->config->paths;
		$roots = [];
		foreach ([(string) $paths->templates, (string) $paths->siteModules] as $rootDir) {
			$realRoot = realpath($rootDir);
			if ($realRoot !== false) {
				$roots[] = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
			}
		}

		return $roots;
	}

	/**
	 * @param list<string> $allowedRoots
	 */
	private static function isWithinAllowedRoots(string $realPath, array $allowedRoots): bool
	{
		foreach ($allowedRoots as $root) {
			if (str_starts_with($realPath, $root)) {
				return true;
			}
		}

		return false;
	}
}
