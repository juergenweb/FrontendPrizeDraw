/**
 * FrontendPrizeDraw: prize values of all prize draws on the overview page.
 * The year filter updates the key figures and the bar chart at once, without loading the page again.
 * The data of all draws is in the attribute data-fpd-prizevalues; the chart is a chart of FrontendForms (Chart.js).
 */
(function () {
	'use strict';

	/** currency format of the module configuration (set in setup()) */
	var money = {decimal: ',', thousands: '.', symbol: '€', position: 'after'};

	/** 1250 -> "1.250,00 €" or "$1,250.00" (same as Statistics::formatMoney()) */
	function euro(value) {
		var parts = (Math.round(value * 100) / 100).toFixed(2).split('.');
		var number = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, money.thousands) + money.decimal + parts[1];
		var symbol = String(money.symbol || '').trim();
		if (symbol === '') {
			return number;
		}
		if (money.position === 'before') {
			return symbol + (/^[A-Za-z]{2,}$/.test(symbol) ? '\u00a0' : '') + number;
		}
		return number + '\u00a0' + symbol;
	}

	/** same as ProcessFrontendPrizeDraw::prizeValueLabel() */
	function label(row) {
		var title = String(row.title);
		if (title.length > 40) {
			title = title.substring(0, 39).replace(/\s+$/, '') + '…';
		}
		return title + ' – ' + euro(row.value);
	}

	/** same as Statistics::prizeValueSummary() */
	function summary(rows, year) {
		var list = rows.filter(function (row) {
			return year === null || row.year === year;
		});
		list.sort(function (a, b) {
			return (b.value - a.value) || String(a.title).localeCompare(String(b.title));
		});
		var total = list.reduce(function (sum, row) {
			return sum + row.value;
		}, 0);
		return {rows: list, count: list.length, total: total, average: list.length ? total / list.length : 0};
	}

	function setup(box) {
		var data;
		try {
			data = JSON.parse(box.getAttribute('data-fpd-prizevalues'));
		} catch (e) {
			return;
		}
		if (data.money) {
			money = data.money;
		}
		var select = box.querySelector('[data-fpd-prizevalues-year]');
		var values = box.querySelectorAll('.FpdStats .FpdStat__value');
		var empty = box.querySelector('[data-fpd-prizevalues-empty]');
		var graph = box.querySelector('[data-fpd-prizevalues-chart]');
		var canvas = graph ? graph.querySelector('canvas') : null;
		if (canvas && window.FrontendFormsCharts) {
			window.FrontendFormsCharts.init(graph); // does nothing if the chart exists already
		}

		function update() {
			var year = select.value === '' ? null : parseInt(select.value, 10);
			var s = summary(data.rows, year);
			if (values.length === 3) {
				values[0].textContent = String(s.count);
				values[1].textContent = euro(s.total);
				values[2].textContent = euro(s.average);
			}
			empty.hidden = s.count > 0;
			if (!graph) {
				return;
			}
			graph.hidden = s.count === 0;
			var chart = canvas && window.Chart ? window.Chart.getChart(canvas) : null;
			if (!chart) {
				return;
			}
			canvas.parentNode.style.height = Math.max(140, 60 + 34 * s.count) + 'px';
			chart.data.labels = s.rows.map(label);
			chart.data.datasets[0].data = s.rows.map(function (row) {
				return row.value;
			});
			chart.resize();
			chart.update();
		}

		if (select) {
			select.addEventListener('change', update);
		}
	}

	function init() {
		document.querySelectorAll('[data-fpd-prizevalues]').forEach(setup);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
