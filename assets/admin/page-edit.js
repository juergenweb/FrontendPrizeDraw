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
