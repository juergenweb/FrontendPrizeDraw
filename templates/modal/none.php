<?php

declare(strict_types=1);

/*
 * Dialog with the terms of participation: without CSS framework (native HTML element dialog, styles of the module)
 * Chosen by the CSS framework set in FrontendForms (file name = name of the framework file without .json).
 *
 * Variables (already escaped): $id, $title, $close (label of the close button), $body (HTML of the terms)
 * The root element needs the id and data-fpd-modal (dialog, uikit, bootstrap or bulma) for the script of the module.
 */

namespace ProcessWire;

/** @var string $id */
/** @var string $title */
/** @var string $close */
/** @var string $body */
?>
<dialog class="fpd-terms-dialog" id="<?= $id ?>" data-fpd-modal="dialog" aria-labelledby="<?= $id ?>-title">
    <div class="fpd-terms-dialog-head">
        <strong class="fpd-terms-dialog-title" id="<?= $id ?>-title"><?= $title ?></strong>
        <button type="button" class="fpd-terms-dialog-close" data-fpd-terms-close aria-label="<?= $close ?>">&times;</button>
    </div>
    <div class="fpd-terms-dialog-body"><?= $body ?></div>
</dialog>
