<?php

declare(strict_types=1);

/*
 * Bootstrap for the INTEGRATION tests (phpunit-integration.xml), as opposed to the fast,
 * dependency-free unit tests (phpunit.xml).
 *
 * This one boots a REAL ProcessWire installation: the tests use your actual database and
 * filesystem. Run it ONLY against a development/test installation, never production.
 * Tests that create pages must clean up after themselves in tearDown(); test data is named
 * "fpd-test-..." so left-overs of an interrupted run can be found.
 *
 * Set the PW_ROOT environment variable to the ProcessWire root (the folder containing
 * index.php, wire/ and site/). Example (Windows/cmd, from the module folder):
 *     set PW_ROOT=C:\path\to\site
 *     vendor\bin\phpunit -c phpunit-integration.xml
 * Without PW_ROOT, five folders up from this file are used (default install location
 * site/modules/FrontendPrizeDraw/tests/integrationtests).
 */

$pwRoot = getenv('PW_ROOT');
if(!$pwRoot) {
    $pwRoot = dirname(__DIR__, 5);
}

if(!file_exists($pwRoot . '/index.php')) {
    fwrite(STDERR, "Could not find a ProcessWire installation at \"$pwRoot\".\n");
    fwrite(STDERR, "Set the PW_ROOT environment variable to your ProcessWire root (the folder containing index.php).\n");
    exit(1);
}

chdir($pwRoot);
require $pwRoot . '/index.php';

if(!isset($wire) || !is_object($wire)) {
    fwrite(STDERR, "ProcessWire did not bootstrap correctly from \"$pwRoot\" (no \$wire API instance found after including index.php).\n");
    exit(1);
}

$GLOBALS['__frontendPrizeDrawTestPwInstance'] = $wire;

/**
 * Access to the ProcessWire API in the tests: FrontendPrizeDrawTestWire::api('pages').
 * A class (not a function) is used on purpose: no namespace fallback problems, no dependency on
 * the "useFunctionsAPI" setting of the installation.
 */
if(!class_exists('FrontendPrizeDrawTestWire', false)) {
    class FrontendPrizeDrawTestWire
    {
        public static function api(?string $name = null)
        {
            $instance = $GLOBALS['__frontendPrizeDrawTestPwInstance'] ?? null;
            if(!$instance) {
                throw new \RuntimeException('FrontendPrizeDrawTestWire::api() was called before tests/integrationtests/bootstrap.php finished.');
            }
            return $name === null ? $instance : $instance->wire($name);
        }
    }
}

if(!FrontendPrizeDrawTestWire::api('modules')->isInstalled('FrontendPrizeDraw')) {
    fwrite(STDERR, "The module FrontendPrizeDraw is not installed in \"$pwRoot\".\n");
    exit(1);
}

// Run as a superuser (or the user named in PW_TEST_USER): the tests create and delete pages
$testUsername = getenv('PW_TEST_USER');
if($testUsername) {
    $testUser = $wire->users->get('name=' . $wire->sanitizer->pageName($testUsername));
} else {
    $testUser = $wire->users->find('roles=superuser, include=all')->first();
}
if($testUser && $testUser->id) {
    $wire->users->setCurrentUser($testUser);
} else {
    fwrite(STDERR, "Warning: no test user found - saving may fail because of missing permissions.\n");
}

require_once __DIR__ . '/SeedsDraw.php';
