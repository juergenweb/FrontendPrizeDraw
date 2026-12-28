/**
 * FrontendPrizeDraw: page editor of a prize draw.
 */
$(function () {
    // ProcessWire evaluates "show if" only on the change event, which a text field fires when it is left.
    // The answer fields depend on the prize question: show them while the question is typed.
    var timer = null;
    $(document).on('input', '#Inputfield_fpd_question', function () {
        var $input = $(this);
        clearTimeout(timer);
        timer = setTimeout(function () {
            $input.trigger('change');
        }, 250);
    });

    // ---- tabs inside the tab "Content": one group of fields at a time (without JavaScript all groups stay below each other)
    var $status = $('.FpdEditorStatus[data-fpd-tabs]');
    var $groups = $('.FpdEditorGroup[data-fpd-tab]');
    var tabs = [];
    try {
        tabs = JSON.parse($status.attr('data-fpd-tabs') || '[]');
    } catch (err) {
        tabs = [];
    }
    var storageKey = 'fpdEditorTab-' + ($status.attr('data-fpd-page') || '0');
    var $nav = $();

    function tabOf($element) {
        return $element.closest('.FpdEditorGroup[data-fpd-tab]').attr('data-fpd-tab') || '';
    }

    function showTab(key) {
        if (!$nav.length || !$groups.filter('[data-fpd-tab="' + key + '"]').length) {
            return;
        }
        $groups.each(function () {
            $(this).toggleClass('FpdTabHidden', $(this).attr('data-fpd-tab') !== key);
        });
        $nav.find('button').each(function () {
            var on = $(this).attr('data-fpd-tab') === key;
            $(this).toggleClass('on', on).attr('aria-selected', on ? 'true' : 'false');
        });
        try {
            window.sessionStorage.setItem(storageKey, key);
        } catch (err) { /* private mode */ }
        $(document).trigger('fpdEditorTab', [key]); // e.g. editors that need their size again
        if (typeof Inputfields !== 'undefined' && typeof Inputfields.redraw === 'function') {
            Inputfields.redraw(null, 0);
        }
    }

    if ($groups.length && tabs.length) {
        $nav = $('<div class="FpdSegmented FpdEditorTabs" role="tablist"></div>');
        $.each(tabs, function (i, tab) {
            if (!$groups.filter('[data-fpd-tab="' + tab.key + '"]').length) {
                return;
            }
            var $button = $('<button type="button" role="tab"></button>').attr('data-fpd-tab', tab.key)
                .append($('<i class="fa fa-fw" aria-hidden="true"></i>').addClass('fa-' + tab.icon))
                .append($('<span class="FpdEditorTabs__label"></span>').text(tab.label));
            if (tab.level) {
                $button.append($('<span class="FpdEditorTabs__dot" aria-hidden="true"></span>').addClass('FpdEditorTabs__dot--' + tab.level));
            }
            $nav.append($button);
        });
        $('<li class="Inputfield FpdEditorTabsWrap uk-width-1-1"></li>').append($nav).insertBefore($groups.first());
        $groups.first().parent().addClass('FpdEditorGrid'); // two columns with "At a glance" (CSS)
        $nav.on('click', 'button', function () {
            showTab($(this).attr('data-fpd-tab'));
        });
        // first tab: the one with an error, the one of a #find-... link, the last open one, otherwise the first
        var start = tabOf($groups.find('.InputfieldStateError').first());
        var find = /^#find-([A-Za-z0-9_]+)/.exec(window.location.hash);
        if (!start && find) {
            start = tabOf($('#wrap_Inputfield_' + find[1]));
        }
        if (!start) {
            try {
                start = window.sessionStorage.getItem(storageKey) || '';
            } catch (err) { /* private mode */ }
        }
        showTab(start || $nav.find('button').first().attr('data-fpd-tab'));
        // a required field on a hidden tab: open its tab, so that the browser can show the message
        $groups.closest('form').get(0).addEventListener('invalid', function (event) {
            var key = tabOf($(event.target));
            if (key && $(event.target).closest('.FpdTabHidden').length) {
                showTab(key);
            }
        }, true);
        // links "At a glance" to the tabs
        $(document).on('click', '[data-fpd-tab-link]', function (e) {
            e.preventDefault();
            showTab($(this).attr('data-fpd-tab-link'));
            $('html, body').animate({scrollTop: $nav.offset().top - 80}, 200);
        });
    }

    // Setup check: go to the field (opens its tab and the collapsed prize) without loading the page again
    $(document).on('click', '[data-fpd-find]', function (e) {
        var name = $(this).attr('data-fpd-find');
        var key = tabOf($('#wrap_Inputfield_' + name));
        if (key) {
            showTab(key);
        }
        $(this).closest('details').removeAttr('open');
        if (typeof Inputfields === 'undefined' || typeof Inputfields.find !== 'function') {
            return; // the link with #find-... still works after a reload
        }
        e.preventDefault();
        Inputfields.find(name);
    });

    // ---- long descriptions and notes behind an info icon next to the label (warnings stay visible)
    $groups.find('.Inputfield').addBack().each(function () {
        var $field = $(this);
        if ($field.hasClass('FpdKeepNotes') || $field.hasClass('InputfieldMarkup') && !$field.hasClass('InputfieldFieldset')) {
            return;
        }
        var $content = $field.children('.InputfieldContent');
        var $texts = $content.children('p.description, .description, p.notes, .notes').not('.FpdTipText');
        var $header = $field.children('.InputfieldHeader');
        if (!$texts.length || !$header.length || $field.hasClass('FpdEditorGroup')) {
            return;
        }
        var title = $texts.map(function () { return $(this).text().trim(); }).get().join('\n\n');
        $texts.addClass('FpdTipText');
        var $tip = $('<button type="button" class="FpdTip"><i class="fa fa-info" aria-hidden="true"></i></button>')
            .attr('title', title).attr('aria-label', title).attr('aria-expanded', 'false');
        $header.append($tip);
        $tip.on('click', function (e) {
            e.preventDefault();
            e.stopPropagation(); // not: open/close the field
            var open = !$field.hasClass('FpdTipOpen');
            $field.toggleClass('FpdTipOpen', open);
            $tip.attr('aria-expanded', open ? 'true' : 'false');
        });
    });

    // "At a glance": save the page with the normal save button
    $(document).on('click', '[data-fpd-save]', function (e) {
        e.preventDefault();
        var $form = $(this).closest('form');
        var $save = $form.find('button[name=submit_save], input[name=submit_save]').first();
        if ($save.length) {
            $save.trigger('click');
        } else {
            $form.append('<input type="hidden" name="submit_save" value="1">').trigger('submit');
        }
    });

    // Test emails: save the page with the texts just entered, the module then sends the emails
    $(document).on('click', '[data-fpd-testmails]', function (e) {
        e.preventDefault();
        var $form = $(this).closest('form');
        $('#fpd-testmails').val('1');
        var $save = $form.find('button[name=submit_save], input[name=submit_save]').first();
        if ($save.length) {
            $save.trigger('click');
        } else {
            $form.append('<input type="hidden" name="submit_save" value="1">').trigger('submit');
        }
    });
});
