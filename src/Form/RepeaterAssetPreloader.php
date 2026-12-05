<?php

declare(strict_types=1);

namespace Totoglu\Mystique\Form;

use ProcessWire\Field;
use ProcessWire\Fieldgroup;
use ProcessWire\FieldtypeMystique;
use ProcessWire\HookEvent;
use ProcessWire\Inputfield;
use ProcessWire\InputfieldMystique;
use ProcessWire\Page;
use ProcessWire\Template;
use ProcessWire\Wire;

/**
 * Preloads full `renderReady()` assets and `$config->js()` settings for `FieldtypeMystique`
 * fields nested inside `InputfieldRepeater` and `InputfieldRepeaterMatrix` (including all
 * matrix item type contexts even when 0 items exist yet).
 */
final class RepeaterAssetPreloader extends Wire
{
	public function register(): void
	{
		$this->wire()->addHookAfter('InputfieldRepeater::renderReady', $this, 'hookRepeaterRenderReady');
		if ($this->wire()->modules->isInstalled('InputfieldRepeaterMatrix')) {
			$this->wire()->addHookAfter('InputfieldRepeaterMatrix::renderReady', $this, 'hookRepeaterRenderReady');
		}
	}

	public function hookRepeaterRenderReady(HookEvent $event): void
	{
		$repeaterInputfield = $event->object;
		if (!$repeaterInputfield instanceof Inputfield) {
			return;
		}

		$repeaterField = $repeaterInputfield->hasField;
		if (!$repeaterField instanceof Field) {
			return;
		}

		$renderValueMode = (bool) $event->arguments(1);
		$pw = $event->wire();

		$templateId = $repeaterField->get('template_id');
		if (!is_numeric($templateId) || (int) $templateId <= 0) {
			return;
		}

		$template = $pw->templates->get((int) $templateId);
		$fieldgroup = $template instanceof Template ? $template->fieldgroup : null;
		if (!$fieldgroup instanceof Fieldgroup) {
			return;
		}

		$samplePage = $repeaterInputfield->hasPage instanceof Page
			? $repeaterInputfield->hasPage
			: $pw->pages->newNullPage();

		$seenContexts = [];

		// 1. Standard Repeater fields (including template fieldgroup context)
		foreach ($fieldgroup as $itemField) {
			if (!$itemField instanceof Field || !$itemField->type instanceof FieldtypeMystique) {
				continue;
			}
			$contextField = $fieldgroup->hasFieldContext($itemField)
				? ($fieldgroup->getFieldContext($itemField) ?? $itemField)
				: $itemField;
			$this->preloadMystiqueField($contextField, $samplePage, $repeaterInputfield, $renderValueMode, $seenContexts);

			// 2. RepeaterMatrix per-type field contexts (matrix<N>_context)
			$this->preloadMatrixTypeContexts($repeaterField, $fieldgroup, $itemField, $samplePage, $repeaterInputfield, $renderValueMode, $seenContexts);
		}
	}

	/**
	 * Preload Mystique fields configured with per-matrix-type overrides in `FieldtypeRepeaterMatrix`.
	 *
	 * @param array<string, bool> $seenContexts
	 */
	private function preloadMatrixTypeContexts(
		Field $repeaterField,
		Fieldgroup $fieldgroup,
		Field $baseField,
		Page $samplePage,
		Inputfield $parentInputfield,
		bool $renderValueMode,
		array &$seenContexts,
	): void {
		$fieldData = $repeaterField->getArray();
		foreach ($fieldData as $key => $val) {
			if (!is_string($key) || !preg_match('/^matrix(\d+)_name$/', $key, $match)) {
				continue;
			}
			$typeNum = $match[1];
			$namespace = 'matrix' . $typeNum;
			if ($fieldgroup->hasFieldContext($baseField, $namespace)) {
				$matrixContextField = $fieldgroup->getFieldContext($baseField, $namespace);
				if ($matrixContextField instanceof Field) {
					$this->preloadMystiqueField($matrixContextField, $samplePage, $parentInputfield, $renderValueMode, $seenContexts);
				}
			}
		}
	}

	/**
	 * @param array<string, bool> $seenContexts
	 */
	private function preloadMystiqueField(
		Field $field,
		Page $page,
		Inputfield $parentInputfield,
		bool $renderValueMode,
		array &$seenContexts,
	): void {
		$fieldtype = $field->type;
		if (!$fieldtype instanceof FieldtypeMystique) {
			return;
		}

		$sig = $field->name . '|' . (string) $field->get('resource') . '|' . (int) ((bool) $field->get('useJson')) . '|' . md5((string) $field->get('jsonString'));
		if (isset($seenContexts[$sig])) {
			return;
		}
		$seenContexts[$sig] = true;

		$inputfield = $fieldtype->getInputfield($page, $field);
		if ($inputfield instanceof InputfieldMystique) {
			$inputfield->attr('name', $field->name);
			$inputfield->renderReady($parentInputfield, $renderValueMode);
		}
	}
}
