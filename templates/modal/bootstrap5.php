<?php

declare(strict_types=1);

/*
 * Dialog with the terms of participation: Bootstrap 5 (component Modal)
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
<div class="modal fade fpd-terms-dialog" id="<?= $id ?>" data-fpd-modal="bootstrap" tabindex="-1" aria-labelledby="<?= $id ?>-title" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="<?= $id ?>-title"><?= $title ?></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= $close ?>"></button>
            </div>
            <div class="modal-body"><?= $body ?></div>
        </div>
    </div>
</div>
