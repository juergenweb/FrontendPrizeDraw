/**
 * FrontendPrizeDraw: forms with data-fpd-confirm ask once more in the browser before they are sent
 * (e.g. removing a single participant on the management page). With data-fpd-confirm-until (Unix time) the
 * question is only asked until then, e.g. while a winner can still confirm the prize.
 */
(function () {
	'use strict';

	document.addEventListener('submit', function (event) {
		var form = event.target;
		if (!form || !form.getAttribute || !form.hasAttribute('data-fpd-confirm')) {
			return;
		}
		var until = parseInt(form.getAttribute('data-fpd-confirm-until') || '0', 10);
		if (until && Date.now() / 1000 >= until) {
			return; // the deadline has passed while the page was open
		}
		if (!window.confirm(form.getAttribute('data-fpd-confirm'))) {
			event.preventDefault();
		}
	}, true);
})();
