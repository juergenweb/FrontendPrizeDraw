<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;

/**
 * Sender name of the emails: module configuration, otherwise $config->wireMail['fromName'], otherwise the home page title
 */
final class SenderNameTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['fpd_test_fuel']);
    }

    private function fuel(array $wireMail, string $homeTitle = ''): void
    {
        $home = new class($homeTitle) {
            public int $id = 1;
            public function __construct(private string $title) {}
            public function getUnformatted(string $name): string { return $this->title; }
        };
        $pages = new class($home) {
            public function __construct(private object $home) {}
            public function get(string $selector): object { return $this->home; }
        };
        $GLOBALS['fpd_test_fuel'] = ['config' => (object)['wireMail' => $wireMail], 'pages' => $pages];
    }

    public function testNameOfTheModuleConfiguration(): void
    {
        $this->fuel(['fromName' => 'Site'], 'Home');
        $module = new FrontendPrizeDraw();
        $module->set('senderName', ' Manni kocht ');
        $this->assertSame('Manni kocht', $module->getSenderName());
        $this->assertSame('Site', $module->getDefaultSenderName());
    }

    public function testDefaultFromTheWireMailConfiguration(): void
    {
        $this->fuel(['fromName' => 'Site'], 'Home');
        $this->assertSame('Site', (new FrontendPrizeDraw())->getSenderName());
    }

    public function testDefaultFromTheHomePage(): void
    {
        $this->fuel([], 'Manni &amp; Co');
        $this->assertSame('Manni & Co', (new FrontendPrizeDraw())->getSenderName());
    }
}
