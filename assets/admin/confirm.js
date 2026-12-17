/**
 * FrontendPrizeDraw: forms with data-fpd-confirm ask once more in the browser before they are sent
 * (e.g. removing a single participant on the management page).
 */
(function () {
	'use strict';

	document.addEventListener('submit', function (event) {
		var form = event.target;
		if (!form || !form.getAttribute || !form.hasAttribute('data-fpd-confirm')) {
			return;
		}
		if (!window.confirm(form.getAttribute('data-fpd-confirm'))) {
			event.preventDefault();
		}
	}, true);
})();
