/**
 * FrontendPrizeDraw: cancel a prize draw on its management page.
 * The button is enabled as soon as a reason has been entered (CKEditor, TinyMCE or plain textarea),
 * and the browser asks once more before the form is sent.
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
		if (!textarea || !button) {
			return;
		}
		var check = function () {
			button.disabled = plainText(editorValue(textarea)) === '';
		};
		// the editors change the content in their own frame: check it regularly
		check();
		window.setInterval(check, 400);
		form.addEventListener('submit', function (event) {
			check();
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
