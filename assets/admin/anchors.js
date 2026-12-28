/**
 * FrontendPrizeDraw, admin pages: jump marks after an action
 * - a form inside a card (section.FpdCard with an id) sends the id of the card in the field "fpd_return",
 *   so that the page comes back to this card after the reload
 * - if the address of the page has a jump mark, the messages of ProcessWire (shown at the top of the page) are
 *   shown at the top of the card too, so that they are seen without scrolling up
 */
(function () {
	'use strict';

	document.addEventListener('submit', function (event) {
		var form = event.target;
		if (!form || !form.closest || (form.method || '').toLowerCase() !== 'post') {
			return;
		}
		var card = form.closest('section.FpdCard[id]');
		if (!card) {
			return;
		}
		var field = form.querySelector('input[name="fpd_return"]');
		if (!field) {
			field = document.createElement('input');
			field.type = 'hidden';
			field.name = 'fpd_return';
			form.appendChild(field);
		}
		field.value = card.id;
	}, true);

	function copyNotices() {
		var hash = window.location.hash.slice(1);
		if (!/^fpd-[a-z0-9-]+$/.test(hash)) {
			return;
		}
		var target = document.getElementById(hash);
		if (target && !target.matches('section.FpdCard, .FpdPrivacyPreview')) {
			target = target.closest('section.FpdCard'); // e.g. a row of a table: the messages in its card
		}
		var notices = document.querySelectorAll('#notices > li, ul.pw-notices > li, .NoticeMessage, .NoticeWarning, .NoticeError');
		if (!target || !notices.length || target.querySelector('.FpdCardNotices')) {
			return;
		}
		var box = document.createElement('div');
		box.className = 'FpdCardNotices';
		box.setAttribute('role', 'status');
		var seen = [];
		Array.prototype.forEach.call(notices, function (notice) {
			// without the name of the module in front (debug mode)
			var text = (notice.textContent || '').replace(/\s+/g, ' ').trim().replace(/^[A-Z][a-z]+[A-Z]\w*:\s+/, '');
			if (text === '' || seen.indexOf(text) !== -1 || target.contains(notice)) {
				return;
			}
			seen.push(text);
			var type = /NoticeError|uk-alert-danger/.test(notice.className) ? 'red'
				: (/NoticeWarning|uk-alert-warning/.test(notice.className) ? 'amber' : 'green');
			var item = document.createElement('div');
			item.className = 'FpdNote Fpd--' + type;
			item.textContent = text;
			box.appendChild(item);
		});
		if (!box.childNodes.length) {
			return;
		}
		var head = target.querySelector('.FpdCard__head');
		if (head && head.parentNode === target) {
			head.insertAdjacentElement('afterend', box);
		} else {
			target.insertBefore(box, target.firstChild);
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', copyNotices);
	} else {
		copyNotices();
	}
})();
