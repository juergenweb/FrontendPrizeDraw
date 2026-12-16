<?php

declare(strict_types=1);

/*
 * Dialog with the terms of participation: Pico CSS 2 (native HTML element dialog with article, styles of Pico)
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
    <article>
        <header>
            <button type="button" rel="prev" data-fpd-terms-close aria-label="<?= $close ?>"></button>
            <p><strong id="<?= $id ?>-title"><?= $title ?></strong></p>
        </header>
        <?= $body ?>
    </article>
</dialog>
