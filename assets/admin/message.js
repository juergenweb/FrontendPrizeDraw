/**
 * FrontendPrizeDraw: message to the participants on the management page of a prize draw.
 * The button "Send message" is enabled as soon as the subject and the text (default language) have been entered,
 * and the browser asks once more, with the number of recipients, before the message is sent.
 * The test email is sent without a question.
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

	function recipients(form) {
		var radio = form.querySelector('input[name="fpd_message_group"]:checked');
		if (!radio) {
			return '';
		}
		if (radio.getAttribute('data-count') !== null) {
			return radio.getAttribute('data-count');
		}
		var label = radio.closest('label');
		var match = label ? /\((\d+)\)\s*$/.exec(label.textContent.trim()) : null;
		return match ? match[1] : '';
	}

	function init() {
		var form = document.getElementById('fpd-message-form');
		if (!form) {
			return;
		}
		var subject = form.querySelector('input[name="fpd_message_subject"]');
		var textarea = form.querySelector('textarea[name="fpd_message_body"]');
		var button = form.querySelector('button[name="fpd_action"][value="message"]');
		if (!subject || !textarea || !button) {
			return;
		}
		var blocked = button.hasAttribute('data-fpd-blocked');
		var check = function () {
			button.disabled = blocked || subject.value.trim() === '' || plainText(editorValue(textarea)) === '';
		};
		// the editors change the content in their own frame: check it regularly
		check();
		window.setInterval(check, 400);
		form.addEventListener('submit', function (event) {
			var submitter = event.submitter || document.activeElement;
			if (!submitter || submitter.value !== 'message') {
				return; // test email: no question
			}
			check();
			var question = (button.getAttribute('data-confirm') || '').replace('{count}', recipients(form));
			if (button.disabled || !window.confirm(question)) {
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
