<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Mystique\Form\RepeaterAssetPreloader;
use Totoglu\Mystique\Files\MystiqueFileAjaxHandler;
use Totoglu\Mystique\Files\MystiqueFilesManager;
use Totoglu\Mystique\Schema\ResourceRegistry;

/**
 * Core Mystique module registering the `Totoglu\Mystique` namespace, Inputfield type constants,
 * Repeater/RepeaterMatrix asset preloading, HostPage AJAX file uploads, and cache/file lifecycle hooks.
 */
class Mystique extends WireData implements Module
{
	public const string FIELDSET = 'InputfieldFieldset';

	public const string TAB = 'tab';

	public const string MARKUP = 'InputfieldMarkup';

	public const string TEXT = 'InputfieldText';

	public const string TEXTAREA = 'InputfieldTextarea';

	public const string TINYMCE = 'InputfieldTinyMCE';

	public const string CKEDITOR = 'InputfieldCKEditor';

	public const string CHECKBOX = 'InputfieldCheckbox';

	public const string CHECKBOXES = 'InputfieldCheckboxes';

	public const string RADIOS = 'InputfieldRadios';

	public const string TOGGLE = 'InputfieldToggle';

	public const string TOGGLE_CHECKBOX = 'InputfieldToggleCheckbox';

	public const string SELECT = 'InputfieldSelect';

	public const string ASM_SELECT = 'InputfieldAsmSelect';

	public const string INTEGER = 'InputfieldInteger';

	public const string FLOAT = 'InputfieldFloat';

	public const string DATETIME = 'InputfieldDatetime';

	public const string PAGE = 'InputfieldPage';

	public const string IMAGE = 'InputfieldImage';

	public const string FILE = 'InputfieldFile';

	public const string ICON_PICKER = 'InputfieldFontIconPicker';

	public const string ICON = 'InputfieldIcon';

	public const string COLOR = 'InputfieldColor';

	private bool $hooksRegistered = false;

	public function __construct()
	{
		parent::__construct();
		$this->registerNamespace();
	}

	public function wired(): void
	{
		parent::wired();
		$this->registerNamespace();
	}

	public function init(): void
	{
		if ($this->hooksRegistered) {
			return;
		}
		$this->hooksRegistered = true;

		/** @var RepeaterAssetPreloader $preloader */
		$preloader = $this->wire(new RepeaterAssetPreloader());
		$preloader->register();

		/** @var MystiqueFileAjaxHandler $ajaxHandler */
		$ajaxHandler = $this->wire(new MystiqueFileAjaxHandler());
		$ajaxHandler->register();

		$pw = $this->wire();

		// File lifecycle cleanup and cloning
		$pw->addHookAfter('Pages::deleted', $this, 'hookPageDeleted');
		$pw->addHookAfter('Pages::cloned', $this, 'hookPageCloned');
		$pw->addHookAfter('Fields::deleted', $this, 'hookFieldDeleted');

		// Resource cache invalidation
		$pw->addHookAfter('Fields::saved', $this, 'hookFieldSaved');
		$pw->addHookAfter('Modules::refresh', $this, 'hookModulesRefresh');
	}

	/**
	 * Ensure lifecycle hooks are registered (supports mid-request dynamic installation).
	 */
	public function ensureInitialized(): void
	{
		$this->init();
	}

	public function hookPageDeleted(HookEvent $event): void
	{
		if ((bool) $event->wire()->config->demo) {
			return;
		}
		$page = $event->arguments(0);
		if ($page instanceof Page && $page->id > 0) {
			MystiqueFilesManager::deletePageFiles((int) $page->id, $event->wire());
		}
	}

	public function hookPageCloned(HookEvent $event): void
	{
		if ((bool) $event->wire()->config->demo) {
			return;
		}
		$sourcePage = $event->arguments(0);
		$clonedPage = $event->arguments(1);
		if ($sourcePage instanceof Page && $clonedPage instanceof Page && $sourcePage->id > 0 && $clonedPage->id > 0) {
			MystiqueFilesManager::clonePageFiles((int) $sourcePage->id, (int) $clonedPage->id, $event->wire());
		}
	}

	public function hookFieldDeleted(HookEvent $event): void
	{
		if ((bool) $event->wire()->config->demo) {
			return;
		}
		$field = $event->arguments(0);
		if ($field instanceof Field && $field->type instanceof FieldtypeMystique) {
			MystiqueFilesManager::deleteFieldFiles($field->name, $event->wire());
			$field->type->clearCache();
		}
	}

	public function hookFieldSaved(HookEvent $event): void
	{
		if ((bool) $event->wire()->config->demo) {
			return;
		}
		$field = $event->arguments(0);
		if ($field instanceof Field && $field->type instanceof FieldtypeMystique) {
			$field->type->clearCache();
		}
	}

	public function hookModulesRefresh(HookEvent $event): void
	{
		if ((bool) $event->wire()->config->demo) {
			return;
		}
		$pw = $event->wire();
		if ($pw->modules->isInstalled('FieldtypeMystique')) {
			/** @var FieldtypeMystique $ft */
			$ft = $pw->modules->get('FieldtypeMystique');
			$ft->clearCache();
		}
	}

	public function ___uninstall(): void
	{
		MystiqueFilesManager::clearHostCache();
		if (!(bool) $this->wire()->config->demo) {
			$this->wire()->cache->deleteFor(ResourceRegistry::CACHE_NAMESPACE);
			MystiqueFilesManager::cleanupEmptyRoot($this);
		}
	}

	private function registerNamespace(): void
	{
		$this->wire()->classLoader->addNamespace('Totoglu\\Mystique', __DIR__ . '/src/');
	}
}
