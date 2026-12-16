<?php

/**
 * Prepares the freshly imported ProcessWire site for the FrontendPrizeDraw integration tests:
 * - modules:   installs FrontendForms, LazyCron, FieldtypeRepeater and the language support
 *              (LanguageSupport, LanguageSupportFields)
 * - languages: adds the language "de" with the German translations of the module (languages/de.csv),
 *              makes the title field multi-language, so the multi-language tests run too, and gives the
 *              superuser an email address (recipient of the test emails)
 * - prizedraw: installs FrontendPrizeDraw (its fields get one value per language and translated labels)
 *
 * Every step runs in a new process: $languages is only available after LanguageSupport was loaded
 * during the boot of ProcessWire, and the translations are only read when the module is installed.
 *
 * Usage: php setup-site.php <processwire-dir> modules|languages|prizedraw
 */

namespace ProcessWire;

$pwDir = $argv[1] ?? '';
$step = $argv[2] ?? '';
if ($pwDir === '' || !is_file($pwDir . '/index.php') || !in_array($step, ['modules', 'languages', 'prizedraw'], true)) {
    fwrite(STDERR, "Usage: php setup-site.php <processwire-dir> modules|languages|prizedraw\n");
    exit(1);
}

chdir($pwDir);
include $pwDir . '/index.php';
/** @var ProcessWire $wire */

$modules = $wire->modules;
$modules->refresh();

// run as superuser, installing modules and adding languages needs it
$wire->users->setCurrentUser($wire->users->get($wire->config->superUserPageID));

if ($step === 'modules') {
    foreach (['FrontendForms', 'LazyCron', 'FieldtypeRepeater', 'LanguageSupport', 'LanguageSupportFields'] as $name) {
        if (!$modules->isInstalled($name)) {
            $modules->install($name);
        }
        echo "$name installed\n";
    }
    exit(0);
}

if ($step === 'languages') {
    $languages = $wire->languages;
    if (!$languages) {
        fwrite(STDERR, "LanguageSupport is not installed - run the modules step first\n");
        exit(1);
    }
    $de = $languages->get('name=de');
    if (!$de->id) {
        $de = $languages->add('de');
        $de->title = 'Deutsch';
        $de->save();
    }
    echo 'Languages: ' . $languages->find('')->implode(', ', 'name') . "\n";

    // the German translations of FrontendPrizeDraw, like an import of the CSV file in the admin
    $csv = $wire->config->paths->siteModules . 'FrontendPrizeDraw/languages/de.csv';
    /** @var ProcessLanguage $process */
    $process = $modules->get('ProcessLanguage');
    $count = $process->processCSV($csv, $de, ['quiet' => true]);
    if ($count === false || $count < 1) {
        fwrite(STDERR, "The translations in $csv could not be imported\n");
        exit(1);
    }
    echo "$count translation(s) imported\n";

    // a title per language, as on a multi-language site
    $title = $wire->fields->get('title');
    if ($title && $title->type->className() !== 'FieldtypePageTitleLanguage') {
        $title->type = $modules->get('FieldtypePageTitleLanguage');
        $title->save();
    }
    echo 'Title field: ' . $wire->fields->get('title')->type->className() . "\n";

    // the superuser of the tests gets the test emails of draws without managers
    $admin = $wire->users->get($wire->config->superUserPageID);
    $admin->of(false);
    $admin->email = 'admin@beispiel.at';
    $admin->save();
    echo "Email address of the superuser set\n";
    exit(0);
}

// --- prizedraw ---
if (!$modules->isInstalled('FrontendPrizeDraw')) {
    $modules->install('FrontendPrizeDraw'); // installs ProcessFrontendPrizeDraw too
}
echo "FrontendPrizeDraw installed\n";
