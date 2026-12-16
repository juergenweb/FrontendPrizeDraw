/*
 * Module configuration, texts of the emails: the text of the module as light grey placeholder in every language tab,
 * a button inserts it into the empty field of the visible language to edit it.
 */
(function () {
    function inputs(wrap) {
        return Array.prototype.slice.call(wrap.querySelectorAll('input[type="text"], textarea'));
    }
    function applyPlaceholders(wrap) {
        var map;
        try {
            map = JSON.parse(wrap.getAttribute('data-fpd-placeholders') || '{}');
        } catch (e) {
            return;
        }
        inputs(wrap).forEach(function (input) {
            var match = /__(\d+)$/.exec(input.name || '');
            var text = map[match ? match[1] : '0'];
            if (typeof text === 'string') {
                input.setAttribute('placeholder', text);
            }
        });
    }
    function init() {
        document.querySelectorAll('[data-fpd-placeholders]').forEach(applyPlaceholders);
    }
    document.addEventListener('click', function (e) {
        var button = e.target.closest ? e.target.closest('[data-fpd-insert-default]') : null;
        if (!button) {
            return;
        }
        e.preventDefault();
        var wrap = button.closest('[data-fpd-placeholders]');
        // the input of the visible language tab
        var input = wrap ? inputs(wrap).filter(function (el) { return el.offsetParent !== null; })[0] : null;
        if (!input || input.value.trim() !== '') {
            return; // never overwrite an own text
        }
        input.value = input.getAttribute('placeholder') || '';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        input.dispatchEvent(new Event('change', {bubbles: true}));
        input.focus();
    });
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
