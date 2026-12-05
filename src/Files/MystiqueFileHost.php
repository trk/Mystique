<?php

declare(strict_types=1);

namespace Totoglu\Mystique\Files;

use ProcessWire\Page;
use ProcessWire\WireException;

/**
 * Lightweight in-memory Page host for isolated Mystique image/file storage
 * (`site/assets/files/mystique/{pageId}/{fieldName}/{subfieldName}/`).
 *
 * Never persisted to the ProcessWire `pages` database table.
 */
class MystiqueFileHost extends Page
{
	private int $hostPageId;

	private string $mystiqueFieldName;

	private string $mystiqueSubfieldName;

	private ?MystiqueFilesManager $mystiqueFilesManager = null;

	/**
	 * @throws WireException When host identifiers are invalid
	 */
	public function __construct(int $hostPageId, string $fieldName, string $subfieldName)
	{
		MystiqueFilesManager::assertValidSegment($fieldName, 'field');
		MystiqueFilesManager::assertValidSegment($subfieldName, 'subfield');

		$this->hostPageId = max(0, $hostPageId);
		$this->mystiqueFieldName = $fieldName;
		$this->mystiqueSubfieldName = $subfieldName;

		parent::__construct();

		$this->isLoaded = true;
		$this->settings['id'] = $this->hostPageId > 0 ? $this->hostPageId : 1;
		$this->setTrackChanges(false);
	}

	public function wired(): void
	{
		parent::wired();

		$templates = $this->wire()->templates;
		$template = $templates->get('home') ?? $templates->getAll()->first();
		if ($template !== null) {
			$this->template = $template;
		}
	}

	public function getHostPageId(): int
	{
		return $this->hostPageId;
	}

	public function getMystiqueFieldName(): string
	{
		return $this->mystiqueFieldName;
	}

	public function getMystiqueSubfieldName(): string
	{
		return $this->mystiqueSubfieldName;
	}

	/**
	 * Return the ProcessWire root URL so `Pagefile::httpUrl()` resolves accurately.
	 *
	 * @param array<string, mixed>|int|string|bool|\ProcessWire\Language|null $options
	 */
	public function url($options = null): string
	{
		if ($options === true || (is_array($options) && !empty($options['http']))) {
			return $this->httpUrl(is_array($options) ? $options : []);
		}

		$root = (string) $this->wire()->config->urls->root;

		return $root !== '' ? $root : '/';
	}

	/**
	 * Return scheme + hostname + installation root URL for `Pagefile::httpUrl()`.
	 *
	 * @param array<string, mixed> $options
	 */
	public function httpUrl($options = []): string
	{
		$config = $this->wire()->config;
		$scheme = ($config->https && !$config->noHTTPS) ? 'https' : 'http';
		if (is_array($options) && !empty($options['scheme']) && is_string($options['scheme'])) {
			$reqScheme = strtolower(trim($options['scheme']));
			if ($reqScheme === 'http' || ($reqScheme === 'https' && !$config->noHTTPS)) {
				$scheme = $reqScheme;
			}
		}

		$host = (is_array($options) && !empty($options['host']) && is_string($options['host']))
			? trim($options['host'])
			: trim((string) $config->httpHost);
		if ($host === '') {
			$host = 'localhost';
		}

		return $scheme . '://' . $host . $this->url();
	}

	/**
	 * Return the authenticated admin edit URL for native `InputfieldFileAjax=1` uploads.
	 *
	 * @param array<string, mixed>|bool|string $options
	 */
	public function editUrl($options = []): string
	{
		if ($this->hostPageId <= 0) {
			return '';
		}

		$realPage = $this->wire()->pages->get($this->hostPageId);
		$baseUrl = $realPage->id > 0
			? (string) $realPage->editUrl()
			: $this->wire()->config->urls->admin . 'page/edit/?id=' . $this->hostPageId;

		$sep = str_contains($baseUrl, '?') ? '&' : '?';

		return $baseUrl . $sep
			. 'mystique_upload_page=' . $this->hostPageId
			. '&mystique_upload_field=' . rawurlencode($this->mystiqueFieldName)
			. '&mystique_upload_subfield=' . rawurlencode($this->mystiqueSubfieldName);
	}

	public function filesManager(): MystiqueFilesManager
	{
		if ($this->mystiqueFilesManager === null) {
			/** @var MystiqueFilesManager $manager */
			$manager = $this->wire(new MystiqueFilesManager(
				$this,
				$this->hostPageId,
				$this->mystiqueFieldName,
				$this->mystiqueSubfieldName
			));
			$this->mystiqueFilesManager = $manager;
		}

		return $this->mystiqueFilesManager;
	}

	/**
	 * Always report changed so `Pagefiles::hookPageSave()` flushes unlink/rename queues on disk.
	 *
	 * @param string $what
	 */
	public function isChanged($what = ''): bool
	{
		return true;
	}

	/**
	 * Route `filesManager`, `filesPath`, and `filesUrl` lookups to `MystiqueFilesManager`.
	 *
	 * @param string $key
	 */
	public function get($key): mixed
	{
		if ($key === 'filesManager') {
			return $this->filesManager();
		}
		if ($key === 'filesPath') {
			return $this->filesManager()->path();
		}
		if ($key === 'filesUrl') {
			return $this->filesManager()->url();
		}

		return parent::get($key);
	}
}
