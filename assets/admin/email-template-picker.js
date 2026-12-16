/**
 * FrontendPrizeDraw: preview images for the email template select in the module configuration,
 * with the image picker of FrontendForms (same look as in FrontendForms and FrontendComments)
 */
$(function () {
    var $select = $('select.ff-imagepicker');
    if ($select.length && typeof $.fn.imagepicker === 'function') {
        $select.imagepicker({show_label: true});
    }
});
