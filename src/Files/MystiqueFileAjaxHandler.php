<?php

declare(strict_types=1);

namespace Totoglu\Mystique\Files;

use ProcessWire\Field;
use ProcessWire\FieldtypeMystique;
use ProcessWire\HookEvent;
use ProcessWire\InputfieldFile;
use ProcessWire\Page;
use ProcessWire\Pagefile;
use ProcessWire\Pagefiles;
use ProcessWire\Wire;
use ProcessWire\WireInputData;
use Totoglu\Mystique\FormManager;
use Totoglu\Mystique\MystiqueValue;

/**
 * Handles native ProcessWire `InputfieldFileAjax=1` drag-and-drop uploads for
 * HostPage-backed `Mystique::IMAGE` and `Mystique::FILE` subfields with strict
 * authentication, CSRF, demo-mode, and `$page->editable($field)` enforcement.
 */
final class MystiqueFileAjaxHandler extends Wire
{
	/**
	 * Register the `ProcessPageEdit::execute` AJAX upload interceptor.
	 */
	public function register(): void
	{
		$this->wire()->addHookBefore('ProcessPageEdit::execute', $this, 'hookProcessPageEditExecute');
	}

	public function hookProcessPageEditExecute(HookEvent $event): void
	{
		$pw = $event->wire();
		if (!$pw->config->ajax) {
			return;
		}

		$get = $pw->input->get;
		if (!$get->get('InputfieldFileAjax')) {
			return;
		}

		$resolvedGet = $get;
		if (!$get->get('mystique_upload_field')) {
			$repeaterTarget = $this->resolveRepeaterAjaxTarget($get);
			if ($repeaterTarget === null) {
				return;
			}
			$resolvedGet = new WireInputData($repeaterTarget);
		}

		$result = $this->handleUploadRequest($resolvedGet, $pw->input->post);

		if (!headers_sent()) {
			http_response_code($result['status']);
			header('Content-Type: application/json; charset=utf-8');
			header('Cache-Control: private, no-store');
		}

		$event->replace = true;
		$event->return = (string) json_encode($result['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}

	/**
	 * Detect AJAX uploads originating from a Mystique field inside a Repeater or RepeaterMatrix item
	 * (`HTTP_X_FIELDNAME: <fieldName>_repeater<itemPageId>_<subfieldName>`).
	 *
	 * @return array<string, mixed>|null
	 */
	private function resolveRepeaterAjaxTarget(WireInputData $get): ?array
	{
		$pw = $this->wire();
		$headerField = isset($_SERVER['HTTP_X_FIELDNAME']) && is_string($_SERVER['HTTP_X_FIELDNAME'])
			? trim($_SERVER['HTTP_X_FIELDNAME'])
			: '';
		$rawHeader = $headerField !== '' ? $headerField : (string) $get->text('field');
		if ($rawHeader === '' || preg_match('/^([A-Za-z0-9_]+)_repeater(\d+)_([A-Za-z0-9_-]+)$/', $rawHeader, $match) !== 1) {
			return null;
		}

		$fieldName = $match[1];
		$repeaterItemId = (int) $match[2];
		$subfieldName = $match[3];

		$field = $pw->fields->get($fieldName);
		if (!$field instanceof Field || !$field->type instanceof FieldtypeMystique) {
			return null;
		}

		$pageId = $repeaterItemId > 0 ? $repeaterItemId : (int) $get->int('id');

		return [
			'InputfieldFileAjax' => '1',
			'mystique_upload_page' => (string) $pageId,
			'mystique_upload_field' => $fieldName,
			'mystique_upload_subfield' => $subfieldName,
			'mystique_upload_prefix' => $fieldName . '_repeater' . $repeaterItemId . '_',
		];
	}

	/**
	 * Process a Mystique AJAX file upload request and return HTTP status + JSON payload.
	 *
	 * @return array{status: int, payload: list<array<string, mixed>>}
	 */
	public function handleUploadRequest(WireInputData $get, WireInputData $post): array
	{
		$pw = $this->wire();
		$user = $pw->user;
		$config = $pw->config;
		$session = $pw->session;

		if (!$user->isLoggedin()) {
			return [
				'status' => 403,
				'payload' => [[
					'error' => true,
					'message' => $this->_('Authentication required.'),
				]],
			];
		}

		if ($config->demo) {
			return [
				'status' => 403,
				'payload' => [[
					'error' => true,
					'message' => $this->_('File uploads are disabled in demo mode.'),
				]],
			];
		}

		if (!$session->CSRF->hasValidToken()) {
			return [
				'status' => 403,
				'payload' => [[
					'error' => true,
					'message' => $this->_('Invalid or missing CSRF token.'),
				]],
			];
		}

		$pageId = (int) $get->int('mystique_upload_page');
		$fieldName = $pw->sanitizer->fieldName((string) $get->text('mystique_upload_field'));
		$subfieldName = trim((string) $get->text('mystique_upload_subfield'));

		if ($pageId <= 0 || $fieldName === '' || $subfieldName === '' || preg_match('/^[A-Za-z0-9_][A-Za-z0-9_-]*$/', $subfieldName) !== 1) {
			return [
				'status' => 400,
				'payload' => [[
					'error' => true,
					'message' => $this->_('Invalid Mystique upload target.'),
				]],
			];
		}

		$hostPage = $pw->pages->get($pageId);
		$field = $pw->fields->get($fieldName);

		if (
			!$hostPage instanceof Page
			|| $hostPage->id <= 0
			|| !$field instanceof Field
			|| !$field->type instanceof FieldtypeMystique
			|| !$hostPage->hasField($field)
		) {
			return [
				'status' => 404,
				'payload' => [[
					'error' => true,
					'message' => $this->_('Target page or Mystique field not found.'),
				]],
			];
		}

		if (!$hostPage->editable($field)) {
			return [
				'status' => 403,
				'payload' => [[
					'error' => true,
					'message' => $this->_('You do not have permission to edit this field.'),
				]],
			];
		}

		$fieldtype = $field->type;
		$currentValue = $hostPage->getUnformatted($field->name);
		if (!$currentValue instanceof MystiqueValue) {
			$currentValue = $fieldtype->getBlankValue($hostPage, $field);
		}

		$resource = $fieldtype->resolveFieldResource($field, $hostPage, $currentValue);
		$rawPrefix = trim((string) $get->text('mystique_upload_prefix'));
		$inputPrefix = ($rawPrefix !== '' && preg_match('/^[A-Za-z0-9_]+_$/', $rawPrefix) === 1)
			? $rawPrefix
			: $field->name . '_';

		/** @var FormManager $formManager */
		$formManager = $this->wire(new FormManager([
			'prefix' => $inputPrefix,
			'fields' => $resource['fields'],
		], $currentValue->getDataArray(), $hostPage, $field));

		$isImage = in_array($subfieldName, $formManager->getImageFields(), true);
		$isFile = in_array($subfieldName, $formManager->getFileFields(), true);

		if (!$isImage && !$isFile) {
			return [
				'status' => 404,
				'payload' => [[
					'error' => true,
					'message' => $this->_('Target Mystique media subfield not found.'),
				]],
			];
		}

		$targetInputfield = $formManager->getPropertyInputfield($subfieldName);
		if (!$targetInputfield instanceof InputfieldFile) {
			return [
				'status' => 404,
				'payload' => [[
					'error' => true,
					'message' => $this->_('Target Mystique media inputfield is unavailable.'),
				]],
			];
		}

		$beforeValue = $targetInputfield->attr('value');
		$beforeNames = [];
		if ($beforeValue instanceof Pagefiles) {
			foreach ($beforeValue as $item) {
				if ($item instanceof Pagefile) {
					$beforeNames[$item->basename] = true;
				}
			}
		}

		// Capture native InputfieldFile::renderAjaxResponse() output to prevent double JSON emission
		$buffered = '';
		ob_start();
		try {
			$targetInputfield->processInput($post);
		} finally {
			$captured = ob_get_clean();
			$buffered = is_string($captured) ? trim($captured) : '';
		}

		$errors = $targetInputfield->getErrors(true);
		$afterValue = $targetInputfield->attr('value');

		$responses = [];
		if ($afterValue instanceof Pagefiles) {
			$serialized = MystiqueFilesManager::sleepPagefiles($afterValue);
			$of = $hostPage->of();
			$hostPage->of(false);
			$currentValue->set($subfieldName, $serialized);
			$hostPage->set($field->name, $currentValue);
			$hostPage->trackChange($field->name);
			$hostPage->save($field->name);
			$hostPage->of($of);
		}

		if ($buffered !== '') {
			$decoded = json_decode($buffered, true, 64);
			if (is_array($decoded) && array_is_list($decoded)) {
				/** @var list<array<string, mixed>> $nativePayload */
				$nativePayload = array_values(array_filter($decoded, 'is_array'));
				if ($nativePayload !== []) {
					return [
						'status' => 200,
						'payload' => $nativePayload,
					];
				}
			}
		}

		if ($afterValue instanceof Pagefiles) {
			$index = 0;
			$rawId = $targetInputfield->attr('id');
			$idPrefix = is_string($rawId) && $rawId !== '' ? $rawId : 'mystique_file';
			foreach ($afterValue as $item) {
				if (!$item instanceof Pagefile) {
					continue;
				}
				if (!isset($beforeNames[$item->basename])) {
					$itemId = $idPrefix . '_' . $index;
					$markup = $targetInputfield->renderItem($item, $itemId, $index);
					$responses[] = [
						'error' => false,
						'message' => sprintf($this->_('Added file: %s'), $item->basename),
						'file' => $item->filename(),
						'size' => $item->filesize(),
						'markup' => $markup,
						'replace' => false,
						'overwrite' => false,
					];
				}
				$index++;
			}
		}

		foreach ($errors as $errorMsg) {
			$responses[] = [
				'error' => true,
				'message' => (string) $errorMsg,
			];
		}

		if ($responses === []) {
			$responses[] = [
				'error' => true,
				'message' => $this->_('No files were uploaded.'),
			];
		}

		return [
			'status' => 200,
			'payload' => $responses,
		];
	}
}
