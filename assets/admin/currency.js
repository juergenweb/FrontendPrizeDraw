/*
 * Module configuration: the currency in other texts (e.g. the description of the warning threshold) follows the field
 * "Currency symbol" at once, before the configuration is saved. Empty field: the saved currency.
 */
(function () {
    function update(input) {
        var value = (input.value || '').trim();
        document.querySelectorAll('[data-fpd-currency]').forEach(function (span) {
            if (!span.hasAttribute('data-fpd-currency-saved')) {
                span.setAttribute('data-fpd-currency-saved', span.textContent);
            }
            span.textContent = value !== '' ? value : span.getAttribute('data-fpd-currency-saved');
        });
    }
    document.addEventListener('input', function (e) {
        if (e.target && e.target.name === 'currencySymbol') {
            update(e.target);
        }
    });
})();
