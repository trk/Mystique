<?php

declare(strict_types=1);

namespace Totoglu\Mystique\Files;

use ProcessWire\Field;
use ProcessWire\Page;
use ProcessWire\Pagefile;
use ProcessWire\Pagefiles;
use ProcessWire\PagefilesManager;
use ProcessWire\Pageimage;
use ProcessWire\Pageimages;
use ProcessWire\Wire;
use ProcessWire\WireException;

/**
 * Manages isolated Mystique image/file storage under
 * `site/assets/files/mystique/{pageId}/{fieldName}/{subfieldName}/`.
 */
class MystiqueFilesManager extends PagefilesManager
{
	private const string SEGMENT_PATTERN = '/^[A-Za-z0-9_][A-Za-z0-9_-]*$/';

	private const int MAX_CACHED_HOSTS = 256;

	/** @var array<string, MystiqueFileHost> */
	private static array $hosts = [];

	private int $hostPageId;

	private string $mystiqueFieldName;

	private string $mystiqueSubfieldName;

	/**
	 * @throws WireException When host segments are invalid
	 */
	public function __construct(Page $page, int $hostPageId = 0, string $fieldName = '', string $subfieldName = '')
	{
		if ($page instanceof MystiqueFileHost) {
			$hostPageId = $hostPageId > 0 ? $hostPageId : $page->getHostPageId();
			$fieldName = $fieldName !== '' ? $fieldName : $page->getMystiqueFieldName();
			$subfieldName = $subfieldName !== '' ? $subfieldName : $page->getMystiqueSubfieldName();
		}

		self::assertValidSegment($fieldName, 'field');
		self::assertValidSegment($subfieldName, 'subfield');

		$this->hostPageId = max(0, $hostPageId);
		$this->mystiqueFieldName = $fieldName;
		$this->mystiqueSubfieldName = $subfieldName;

		parent::__construct($page);
	}

	/**
	 * @throws WireException
	 */
	public static function assertValidSegment(string $segment, string $label): void
	{
		if ($segment === '' || preg_match(self::SEGMENT_PATTERN, $segment) !== 1) {
			throw new WireException(sprintf('Invalid Mystique media %s identifier "%s".', $label, $segment));
		}
	}

	public static function clearHostCache(): void
	{
		self::$hosts = [];
	}

	/**
	 * Return a cached `MystiqueFileHost` for `(hostPageId, fieldName, subfieldName)`.
	 *
	 * @throws WireException
	 */
	public static function forTarget(
		int $hostPageId,
		string $fieldName,
		string $subfieldName,
		Wire $context,
	): MystiqueFileHost {
		self::assertValidSegment($fieldName, 'field');
		self::assertValidSegment($subfieldName, 'subfield');

		$safeId = max(0, $hostPageId);
		$key = $safeId . ':' . $fieldName . ':' . $subfieldName;

		if (!isset(self::$hosts[$key])) {
			if (count(self::$hosts) >= self::MAX_CACHED_HOSTS) {
				array_shift(self::$hosts);
			}
			/** @var MystiqueFileHost $host */
			$host = $context->wire(new MystiqueFileHost($safeId, $fieldName, $subfieldName));
			self::$hosts[$key] = $host;
		}

		return self::$hosts[$key];
	}

	public function path(): string
	{
		if ($this->path === null) {
			$baseFilesPath = rtrim((string) $this->wire()->config->paths->files, '/');
			$this->path = $baseFilesPath . '/mystique/' . $this->hostPageId . '/' . $this->mystiqueFieldName . '/' . $this->mystiqueSubfieldName . '/';
		}

		return $this->path;
	}

	public function url(): string
	{
		if ($this->url === null) {
			$baseFilesUrl = rtrim((string) $this->wire()->config->urls->files, '/');
			if ($baseFilesUrl !== '' && !str_starts_with($baseFilesUrl, '/') && !preg_match('#^https?://#i', $baseFilesUrl)) {
				$baseFilesUrl = '/' . $baseFilesUrl;
			}
			$this->url = $baseFilesUrl . '/mystique/' . $this->hostPageId . '/' . $this->mystiqueFieldName . '/' . $this->mystiqueSubfieldName . '/';
		}

		return $this->url;
	}

	/**
	 * Create and hydrate a native `Pageimages` or `Pagefiles` collection bound to a `MystiqueFileHost`.
	 *
	 * @param array<string, mixed> $fieldSettings
	 * @param list<array<string, mixed>> $storedItems
	 * @throws WireException
	 */
	public static function createPagefiles(
		int $hostPageId,
		string $fieldName,
		string $subfieldName,
		bool $isImage,
		array $fieldSettings,
		array $storedItems,
		Wire $context,
	): Pagefiles|Pageimages {
		$host = self::forTarget($hostPageId, $fieldName, $subfieldName, $context);
		$pw = $context->wire();

		if ($storedItems !== [] && !(bool) $pw->config->demo) {
			$host->filesManager()->createPath();
		}

		/** @var Field $virtualField */
		$virtualField = $pw->wire(new Field());
		$virtualField->setRawSetting('name', $fieldName . '_' . $subfieldName);

		$fieldtypeName = $isImage ? 'FieldtypeImage' : 'FieldtypeFile';
		$fieldtype = $pw->fieldtypes->get($fieldtypeName) ?? $pw->modules->get($fieldtypeName);
		if ($fieldtype instanceof \ProcessWire\Fieldtype) {
			$virtualField->type = $fieldtype;
		}

		$defaultExtensions = $isImage ? 'gif jpg jpeg png webp' : 'pdf doc docx xls xlsx zip txt';
		$extensions = isset($fieldSettings['extensions']) && is_string($fieldSettings['extensions']) && trim($fieldSettings['extensions']) !== ''
			? $fieldSettings['extensions']
			: $defaultExtensions;
		$maxFiles = isset($fieldSettings['maxFiles']) && is_numeric($fieldSettings['maxFiles'])
			? max(0, (int) $fieldSettings['maxFiles'])
			: 0;

		$virtualField->set('extensions', $extensions);
		$virtualField->set('maxFiles', $maxFiles);

		foreach ($fieldSettings as $k => $v) {
			if ($k !== 'extensions' && $k !== 'maxFiles') {
				$virtualField->set($k, $v);
			}
		}

		/** @var Pageimages|Pagefiles $pagefiles */
		$pagefiles = $pw->wire($isImage ? new Pageimages($host) : new Pagefiles($host));
		$pagefiles->setField($virtualField);

		foreach ($storedItems as $itemData) {
			if (!is_array($itemData)) {
				continue;
			}
			$rawBasename = $itemData['name'] ?? $itemData['data'] ?? '';
			$basename = is_string($rawBasename) ? basename($rawBasename) : '';
			if ($basename === '' || $basename === '.' || $basename === '..') {
				continue;
			}

			$fullFilename = $pagefiles->path() . $basename;
			/** @var Pageimage|Pagefile $pagefile */
			$pagefile = $pw->wire($isImage ? new Pageimage($pagefiles, $fullFilename) : new Pagefile($pagefiles, $fullFilename));

			if (isset($itemData['description'])) {
				if (is_array($itemData['description'])) {
					$pagefile->description($itemData['description']);
				} elseif (is_string($itemData['description'])) {
					$pagefile->description(true, $itemData['description']);
				}
			}

			if (isset($itemData['tags']) && is_string($itemData['tags'])) {
				$pagefile->set('tags', $itemData['tags']);
			}
			if (isset($itemData['created']) && is_numeric($itemData['created'])) {
				$pagefile->set('created', (int) $itemData['created']);
			}
			if (isset($itemData['modified']) && is_numeric($itemData['modified'])) {
				$pagefile->set('modified', (int) $itemData['modified']);
			}
			if (isset($itemData['created_users_id']) && is_numeric($itemData['created_users_id'])) {
				$pagefile->set('created_users_id', (int) $itemData['created_users_id']);
			}
			if (isset($itemData['modified_users_id']) && is_numeric($itemData['modified_users_id'])) {
				$pagefile->set('modified_users_id', (int) $itemData['modified_users_id']);
			}
			if (isset($itemData['filesize']) && is_numeric($itemData['filesize'])) {
				$pagefile->setQuietly('filesize', (int) $itemData['filesize']);
			}
			if (isset($itemData['filedata']) && is_array($itemData['filedata'])) {
				$pagefile->set('filedata', $itemData['filedata']);
			}

			if ($pagefile instanceof Pageimage && (!empty($itemData['width']) || !empty($itemData['height']))) {
				$pagefile->setImageInfo([
					'width' => is_numeric($itemData['width'] ?? null) ? (int) $itemData['width'] : 0,
					'height' => is_numeric($itemData['height'] ?? null) ? (int) $itemData['height'] : 0,
				]);
			}

			$pagefile->isNew(false);
			$pagefile->setTrackChanges(true);
			$pagefiles->add($pagefile);
		}

		$pagefiles->resetTrackChanges(true);

		return $pagefiles;
	}

	/**
	 * Serialize a `Pagefiles`, `Pageimages`, or single `Pagefile` into a JSON-ready list,
	 * flushing queued disk deletions/renames first.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function sleepPagefiles(Pagefiles|Pagefile $pagefiles): array
	{
		if ($pagefiles instanceof Pagefiles && !(bool) $pagefiles->wire()->config->demo) {
			// Flush queued deletes and renames on disk
			$pagefiles->hookPageSave();
		}

		$items = [];
		$iterable = $pagefiles instanceof Pagefile ? [$pagefiles] : $pagefiles;

		foreach ($iterable as $pagefile) {
			if (!$pagefile instanceof Pagefile) {
				continue;
			}

			$filename = (string) $pagefile->filename();
			$existsOnDisk = $filename !== '' && is_file($filename);
			$rawFilesize = $pagefile->data('filesize');

			$entry = [
				'name' => (string) $pagefile->basename,
				'description' => $pagefile->description(true),
				'tags' => (string) $pagefile->tags,
				'filesize' => $existsOnDisk ? (int) filesize($filename) : (is_numeric($rawFilesize) ? (int) $rawFilesize : 0),
				'created' => (int) ($pagefile->created ?: time()),
				'modified' => (int) ($pagefile->modified ?: time()),
				'created_users_id' => (int) $pagefile->created_users_id,
				'modified_users_id' => (int) $pagefile->modified_users_id,
				'filedata' => is_array($pagefile->filedata) ? $pagefile->filedata : [],
			];

			if ($pagefile instanceof Pageimage) {
				$rawW = $existsOnDisk ? $pagefile->width() : $pagefile->data('width');
				$rawH = $existsOnDisk ? $pagefile->height() : $pagefile->data('height');
				$entry['width'] = is_numeric($rawW) ? (int) $rawW : 0;
				$entry['height'] = is_numeric($rawH) ? (int) $rawH : 0;
			}

			$items[] = $entry;
		}

		return $items;
	}

	/**
	 * Remove unreferenced files and image variations from a subfield's isolated directory.
	 *
	 * @param list<string> $activeBasenames
	 */
	public static function cleanupOrphanFiles(
		int $hostPageId,
		string $fieldName,
		string $subfieldName,
		array $activeBasenames,
		Wire $context,
	): void {
		if ($hostPageId <= 0 || (bool) $context->wire()->config->demo) {
			return;
		}

		self::assertValidSegment($fieldName, 'field');
		self::assertValidSegment($subfieldName, 'subfield');

		$pw = $context->wire();
		$rootBase = self::mystiqueRootPath($context);
		$targetDir = $rootBase . $hostPageId . '/' . $fieldName . '/' . $subfieldName . '/';

		if (!is_dir($targetDir) || !self::isWithinRoot($targetDir, $rootBase)) {
			return;
		}

		$activeMap = [];
		$activePrefixes = [];
		foreach ($activeBasenames as $basename) {
			$clean = basename($basename);
			if ($clean !== '') {
				$activeMap[$clean] = true;
				$stem = pathinfo($clean, PATHINFO_FILENAME);
				if ($stem !== '') {
					$activePrefixes[] = $stem . '.';
				}
			}
		}

		$entries = scandir($targetDir);
		if (!is_array($entries)) {
			return;
		}

		foreach ($entries as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			$fullPath = $targetDir . $entry;
			if (!is_file($fullPath) || is_link($fullPath)) {
				continue;
			}
			if (isset($activeMap[$entry])) {
				continue;
			}

			// Preserve ProcessWire image variations (e.g. photo.300x200.jpg, photo.300x200.webp) of active files
			$belongsToActive = false;
			foreach ($activePrefixes as $prefix) {
				if (str_starts_with($entry, $prefix)) {
					$belongsToActive = true;
					break;
				}
			}
			if (!$belongsToActive) {
				$pw->files->unlink($fullPath, $rootBase);
			}
		}

		if ($activeBasenames === []) {
			$remaining = array_diff(scandir($targetDir) ?: [], ['.', '..']);
			if ($remaining === []) {
				$pw->files->rmdir($targetDir, true, ['limitPath' => $rootBase]);
			}
		}
	}

	/**
	 * Delete all isolated Mystique media files owned by a deleted page.
	 */
	public static function deletePageFiles(int $pageId, Wire $context): void
	{
		if ($pageId <= 0 || (bool) $context->wire()->config->demo) {
			return;
		}

		$rootBase = self::mystiqueRootPath($context);
		$pageDir = $rootBase . $pageId . '/';
		if (is_dir($pageDir) && self::isWithinRoot($pageDir, $rootBase)) {
			$context->wire()->files->rmdir($pageDir, true, ['limitPath' => $rootBase]);
		}
	}

	/**
	 * Copy all isolated Mystique media files from a source page to a cloned page.
	 */
	public static function clonePageFiles(int $sourcePageId, int $targetPageId, Wire $context): void
	{
		if ($sourcePageId <= 0 || $targetPageId <= 0 || $sourcePageId === $targetPageId || (bool) $context->wire()->config->demo) {
			return;
		}

		$rootBase = self::mystiqueRootPath($context);
		$sourceDir = $rootBase . $sourcePageId . '/';
		$targetDir = $rootBase . $targetPageId . '/';

		if (!is_dir($sourceDir) || !self::isWithinRoot($sourceDir, $rootBase)) {
			return;
		}

		$files = $context->wire()->files;
		$files->mkdir($targetDir, true);
		$files->copy($sourceDir, $targetDir);
	}

	/**
	 * Delete isolated Mystique media directories for a deleted `FieldtypeMystique` field across all pages.
	 */
	public static function deleteFieldFiles(string $fieldName, Wire $context): void
	{
		if ($fieldName === '' || preg_match(self::SEGMENT_PATTERN, $fieldName) !== 1 || (bool) $context->wire()->config->demo) {
			return;
		}

		$rootBase = self::mystiqueRootPath($context);
		if (!is_dir($rootBase)) {
			return;
		}

		$pageDirs = scandir($rootBase);
		if (!is_array($pageDirs)) {
			return;
		}

		$files = $context->wire()->files;
		foreach ($pageDirs as $pageDir) {
			if (!ctype_digit($pageDir)) {
				continue;
			}
			$pagePath = $rootBase . $pageDir . '/';
			$fieldDir = $pagePath . $fieldName . '/';
			if (is_dir($fieldDir) && self::isWithinRoot($fieldDir, $rootBase)) {
				$files->rmdir($fieldDir, true, ['limitPath' => $rootBase]);
				if (is_dir($pagePath) && self::isWithinRoot($pagePath, $rootBase)) {
					$remaining = array_diff(scandir($pagePath) ?: [], ['.', '..']);
					if ($remaining === []) {
						$files->rmdir($pagePath, true, ['limitPath' => $rootBase]);
					}
				}
			}
		}
	}

	/**
	 * Remove the root `site/assets/files/mystique/` directory if it exists and is empty.
	 */
	public static function cleanupEmptyRoot(Wire $context): void
	{
		if ((bool) $context->wire()->config->demo) {
			return;
		}

		$filesBase = rtrim((string) $context->wire()->config->paths->files, '/') . '/';
		$rootBase = self::mystiqueRootPath($context);
		if (!is_dir($rootBase) || !self::isWithinRoot($rootBase, $filesBase)) {
			return;
		}

		$remaining = array_diff(scandir($rootBase) ?: [], ['.', '..']);
		if ($remaining === []) {
			$context->wire()->files->rmdir($rootBase, true, ['limitPath' => $filesBase]);
		}
	}

	public static function mystiqueRootPath(Wire $context): string
	{
		return rtrim((string) $context->wire()->config->paths->files, '/') . '/mystique/';
	}

	/**
	 * Verify that `$path` is not a symlink and resolves strictly within `$rootBase`.
	 */
	private static function isWithinRoot(string $path, string $rootBase): bool
	{
		$trimmedPath = rtrim($path, '/\\');
		if ($trimmedPath === '' || is_link($trimmedPath)) {
			return false;
		}

		$realRoot = realpath($rootBase);
		$realPath = realpath($trimmedPath);
		if ($realRoot === false || $realPath === false) {
			return false;
		}

		$normalizedRoot = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

		return str_starts_with($realPath . DIRECTORY_SEPARATOR, $normalizedRoot) && $realPath !== rtrim($realRoot, DIRECTORY_SEPARATOR);
	}
}
