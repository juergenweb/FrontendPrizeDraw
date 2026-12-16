<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;

/**
 * Logged-in users: first and last name come from the fields of the user account chosen in the module configuration.
 */
final class UserNamesTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['fpd_test_fuel']);
    }

    private function user(bool $loggedIn, array $values): object
    {
        return new class($loggedIn, $values) {
            public function __construct(private bool $loggedIn, private array $values) {}
            public function isLoggedin(): bool { return $this->loggedIn; }
            public function get(string $name): mixed { return $this->values[$name] ?? null; }
        };
    }

    private function module(string $first, string $last): FrontendPrizeDraw
    {
        $module = new FrontendPrizeDraw();
        $module->set('userFirstnameField', $first);
        $module->set('userLastnameField', $last);
        return $module;
    }

    public function testNamesFromTheChosenFields(): void
    {
        $GLOBALS['fpd_test_fuel'] = ['user' => $this->user(true, ['vorname' => ' Max ', 'nachname' => 'Müller &amp; Söhne'])];
        $this->assertSame(['firstname' => 'Max', 'lastname' => 'Müller & Söhne'], $this->module('vorname', 'nachname')->getUserNames());
    }

    public function testWithoutMappingNothingIsFilled(): void
    {
        $GLOBALS['fpd_test_fuel'] = ['user' => $this->user(true, ['vorname' => 'Max'])];
        $this->assertSame(['firstname' => '', 'lastname' => ''], $this->module('', '')->getUserNames());
        $this->assertSame(['firstname' => 'Max', 'lastname' => ''], $this->module('vorname', 'gibtsnicht')->getUserNames(), 'a field that does not exist');
    }

    public function testGuestsGetNothing(): void
    {
        $GLOBALS['fpd_test_fuel'] = ['user' => $this->user(false, ['vorname' => 'Max', 'nachname' => 'Muster'])];
        $this->assertSame(['firstname' => '', 'lastname' => ''], $this->module('vorname', 'nachname')->getUserNames());
    }

    public function testDefaultConfigHasNoMapping(): void
    {
        $config = FrontendPrizeDraw::getDefaultConfig();
        $this->assertSame('', $config['userFirstnameField']);
        $this->assertSame('', $config['userLastnameField']);
    }
}
