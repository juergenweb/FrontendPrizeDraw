/**
 * FrontendPrizeDraw: cancel a prize draw on its management page.
 * The buttons are enabled as soon as a reason has been entered (CKEditor, TinyMCE or plain textarea).
 * The browser asks once more before the prize draw is cancelled, not before a test email.
 */
(function () {
	'use strict';

	function plainText(html) {
		var div = document.createElement('div');
		div.innerHTML = html || '';
		return (div.textContent || '').replace(/\u00a0/g, ' ').trim();
	}

	function editorValue(textarea) {
		if (window.CKEDITOR && window.CKEDITOR.instances && window.CKEDITOR.instances[textarea.id]) {
			return window.CKEDITOR.instances[textarea.id].getData();
		}
		if (window.tinymce && window.tinymce.get && window.tinymce.get(textarea.id)) {
			return window.tinymce.get(textarea.id).getContent();
		}
		return textarea.value;
	}

	function init() {
		var form = document.getElementById('fpd-cancel-form');
		if (!form) {
			return;
		}
		var textarea = form.querySelector('textarea[name="fpd_cancel_reason"]');
		var button = form.querySelector('button[name="fpd_action"][value="cancel"]');
		var test = form.querySelector('button[name="fpd_action"][value="canceltest"]');
		if (!textarea || !button) {
			return;
		}
		var submitter = null;
		var check = function () {
			var empty = plainText(editorValue(textarea)) === '';
			button.disabled = empty;
			if (test) {
				test.disabled = empty;
			}
		};
		// which button sent the form (older browsers have no event.submitter)
		[button, test].forEach(function (b) {
			if (b) {
				b.addEventListener('click', function () {
					submitter = b;
				});
			}
		});
		// the editors change the content in their own frame: check it regularly
		check();
		window.setInterval(check, 400);
		form.addEventListener('submit', function (event) {
			check();
			var by = event.submitter || submitter;
			if (test && by === test) {
				// only a test email: no question, the prize draw is not cancelled
				if (test.disabled) {
					event.preventDefault();
				}
				return;
			}
			if (button.disabled || !window.confirm(button.getAttribute('data-confirm'))) {
				event.preventDefault();
			}
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
