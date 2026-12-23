/**
 * Module configuration of FrontendPrizeDraw: the groups of fields as tabs (ProcessWire's WireTabs).
 * A tab with an error is marked and opened; after saving, the last open tab is shown again.
 */
(function ($) {
    'use strict';
    $(function () {
        var $tabs = $('.FpdCfgTab');
        if (!$tabs.length || typeof $.fn.WireTabs !== 'function') {
            return; // without JavaScript tabs all groups stay below each other
        }
        var $form = $tabs.first().closest('form');
        $form.WireTabs({items: $tabs, id: 'FpdCfgTabs', rememberTabs: 0});
        // the tab list below "Module Information" (ProcessWire puts it at the top of the form), as a segmented control
        $('<li class="FpdCfgTabsWrap"></li>').insertBefore($tabs.first()).append($('#FpdCfgTabs').addClass('FpdSegmented'));
        $tabs.each(function () {
            var $link = $('#_' + this.id);
            // the name in its own element: on narrow screens only the icons of the other tabs are shown
            $link.contents().filter(function () { return this.nodeType === 3 && this.nodeValue.trim() !== ''; })
                .wrap('<span class="FpdCfgTabLabel"></span>');
            $link.attr('title', $link.text().trim());
            var icon = /\bFpdCfgTabIcon-([a-z-]+)/.exec(this.className);
            if (icon) {
                $link.prepend($('<i class="fa fa-fw" aria-hidden="true"></i>').addClass('fa-' + icon[1]));
            }
        });
        // links of the setup check: open the tab and go to the field (opens collapsed fieldsets around it)
        $(document).on('click', 'a[data-fpd-tab]', function (event) {
            var $link = $('#_FpdCfgTab_' + $(this).attr('data-fpd-tab'));
            if (!$link.length) {
                return;
            }
            event.preventDefault();
            $link.trigger('click');
            var name = $(this).attr('data-fpd-field');
            // the wrapper of a field, of a markup field the element itself
            var $field = name ? $('#wrap_Inputfield_' + name + ', li.Inputfield#Inputfield_' + name).first() : $();
            if (!$field.length) {
                $('html, body').animate({scrollTop: $('#FpdCfgTabs').offset().top - 20}, 200);
                return;
            }
            setTimeout(function () {
                if (typeof Inputfields !== 'undefined') {
                    Inputfields.open($field);
                }
                $('html, body').animate({scrollTop: $field.offset().top - 80}, 250, function () {
                    $field.find(':input:visible').first().trigger('focus');
                    $field.addClass('FpdFieldHighlight');
                    setTimeout(function () { $field.removeClass('FpdFieldHighlight'); }, 10000); // then fades out in 3 s (CSS)
                });
            }, 50);
        });
        var $first = null;
        $tabs.each(function () {
            var $errors = $(this).find('.InputfieldStateError');
            if ($errors.length) {
                if (typeof Inputfields !== 'undefined') {
                    Inputfields.open($errors.first()); // also opens collapsed fieldsets around it
                }
                var $link = $('#_' + this.id).addClass('FpdCfgTabError');
                if (!$first) {
                    $first = $link;
                }
            }
        });
        if ($first) {
            setTimeout(function () { $first.trigger('click'); }, 250); // after WireTabs opened the remembered tab
        }
    });
})(jQuery);
