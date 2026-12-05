(function () {
	'use strict';

	document.addEventListener('click', function (event) {
		var target = event.target;
		if (!(target instanceof Element)) {
			return;
		}

		// Export JSON textarea click-to-select (works in Repeaters and AJAX-loaded items)
		if (target instanceof HTMLTextAreaElement && target.getAttribute('data-mystique-export') === '1') {
			target.select();
			return;
		}

		// Inner Mystique tab switching (works in normal pages, Repeaters, and AJAX loads)
		var trigger = target.closest('[data-mystique-tab-trigger]');
		if (!trigger) {
			return;
		}

		var container = trigger.closest('[data-mystique-tabs="1"]');
		if (!container) {
			return;
		}

		event.preventDefault();

		var targetId = trigger.getAttribute('data-mystique-tab-trigger');
		if (!targetId) {
			return;
		}

		var triggers = container.querySelectorAll('[data-mystique-tab-trigger]');
		triggers.forEach(function (item) {
			var isMatch = item.getAttribute('data-mystique-tab-trigger') === targetId;
			item.setAttribute('aria-selected', isMatch ? 'true' : 'false');
			var li = item.closest('li');
			if (li) {
				li.classList.toggle('uk-active', isMatch);
				li.classList.toggle('is-active', isMatch);
			}
		});

		var previousPane = null;
		var activePane = null;
		var panes = container.querySelectorAll('[data-mystique-tab-pane]');
		panes.forEach(function (pane) {
			if (!previousPane && (pane.classList.contains('is-active') || !pane.hasAttribute('hidden'))) {
				previousPane = pane;
			}
			var isMatch = pane.getAttribute('data-mystique-tab-pane') === targetId;
			pane.classList.toggle('uk-active', isMatch);
			pane.classList.toggle('is-active', isMatch);
			if (isMatch) {
				pane.removeAttribute('hidden');
				activePane = pane;
			} else {
				pane.setAttribute('hidden', 'hidden');
			}
		});

		// Notify ProcessWire Inputfields (e.g. TinyMCE / CKEditor / PageAutocomplete) inside revealed tab
		if (activePane && typeof window.jQuery === 'function') {
			var $pane = window.jQuery(activePane);
			var $oldPane = previousPane ? window.jQuery(previousPane) : window.jQuery();
			$pane.trigger('wiretabclick', [$pane, $oldPane]);
			$pane.find('.Inputfield').trigger('reloaded', ['InputfieldMystiqueTab']);
		}
	});
})();
