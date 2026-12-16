<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;

/**
 * Logged-in users: their email address is prefilled (readonly) and always used.
 */
final class UserEmailTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['fpd_test_fuel']);
    }

    private function user(bool $loggedIn, string $email): object
    {
        return new class($loggedIn, $email) {
            public function __construct(private bool $loggedIn, public string $email) {}
            public function isLoggedin(): bool { return $this->loggedIn; }
        };
    }

    public function testLoggedInUser(): void
    {
        $GLOBALS['fpd_test_fuel'] = ['user' => $this->user(true, ' max@example.com ')];
        $this->assertSame('max@example.com', (new FrontendPrizeDraw())->getUserEmail());
    }

    public function testGuest(): void
    {
        $GLOBALS['fpd_test_fuel'] = ['user' => $this->user(false, 'guest@example.com')];
        $this->assertSame('', (new FrontendPrizeDraw())->getUserEmail());
    }

    /** An account without (valid) email address: the field stays editable */
    public function testAccountWithoutValidEmail(): void
    {
        $GLOBALS['fpd_test_fuel'] = ['user' => $this->user(true, '')];
        $this->assertSame('', (new FrontendPrizeDraw())->getUserEmail());
        $GLOBALS['fpd_test_fuel'] = ['user' => $this->user(true, 'admin')];
        $this->assertSame('', (new FrontendPrizeDraw())->getUserEmail());
    }
}
