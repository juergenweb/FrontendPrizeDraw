<?php

declare(strict_types=1);

/*
 * PHPUnit bootstrap for the fast unit tests (phpunit.xml).
 *
 * The module classes extend ProcessWire core classes. The unit tests run without a ProcessWire
 * installation: minimal stand-ins for those core classes are loaded from stubs.php.
 * Database tests use an in-memory SQLite database (PDO extension pdo_sqlite).
 *
 * Anything that needs a real ProcessWire (install, pages, MySQL) belongs into
 * tests/integrationtests (phpunit-integration.xml).
 */
require_once __DIR__ . '/stubs.php';
require_once dirname(__DIR__, 2) . '/FrontendPrizeDraw.module';
require_once dirname(__DIR__, 2) . '/ProcessFrontendPrizeDraw.module';
