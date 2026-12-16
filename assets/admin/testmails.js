/**
 * FrontendPrizeDraw: choose the test emails on the management page of a prize draw.
 * One checkbox selects all or none, one checkbox per group (participants, managers) selects the emails of the group;
 * the send button is disabled while no email is chosen (management page and page editor).
 */
(function () {
	'use strict';

	var ITEM = 'input[name="fpd_testmail_types[]"]';

	/** checked, unchecked or a dash (indeterminate) for a checkbox that stands for several items */
	function mirror(box, items) {
		var checked = 0;
		items.forEach(function (item) {
			if (item.checked) {
				checked++;
			}
		});
		box.checked = items.length > 0 && checked === items.length;
		box.indeterminate = checked > 0 && checked < items.length;
		return checked;
	}

	function toggle(items, checked) {
		items.forEach(function (item) {
			item.checked = checked;
		});
	}

	function init() {
		document.querySelectorAll('[data-fpd-mailpicker]').forEach(function (picker) {
			var all = picker.querySelector('[data-fpd-mailpicker-all]');
			var items = picker.querySelectorAll(ITEM);
			var groups = [];
			picker.querySelectorAll('[data-fpd-mailpicker-group]').forEach(function (group) {
				groups.push({box: group.querySelector('[data-fpd-mailpicker-groupall]'), items: group.querySelectorAll(ITEM)});
			});
			// the button that sends the emails: marked in the page editor (never the save button), otherwise the submit button of the form
			var form = picker.closest('form');
			var button = form ? (form.querySelector('[data-fpd-mailpicker-button]') || form.querySelector('button[type="submit"]')) : null;

			function update() {
				groups.forEach(function (group) {
					mirror(group.box, group.items);
				});
				var checked = mirror(all, items);
				if (button) {
					button.disabled = checked === 0;
				}
			}

			all.addEventListener('change', function () {
				toggle(items, all.checked);
				update();
			});
			groups.forEach(function (group) {
				group.box.addEventListener('change', function () {
					toggle(group.items, group.box.checked);
					update();
				});
			});
			items.forEach(function (item) {
				item.addEventListener('change', update);
			});
			update();
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
