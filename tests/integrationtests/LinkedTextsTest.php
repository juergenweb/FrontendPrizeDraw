<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ProcessWire\Page;

/**
 * Terms of participation and data protection notice on the website: FrontendForms (3.4.0 or newer) makes the addresses
 * clickable and protects the email addresses against spambots. The PDF keeps the normal addresses.
 */
final class LinkedTextsTest extends TestCase
{
    use SeedsDraw;

    private const URL_LINK = '<a href="https://www.example.com" target="_blank" rel="noopener">www.example.com</a>';
    private array $before = [];

    protected function setUp(): void
    {
        $this->pauseLazyCron();
        // only at runtime
        foreach (['privacyTemplate' => '<p>Contact: {organizer}</p><p>Own <a href="https://example.org/x">link</a>, own@example.com</p>',
            'termsTemplate' => '<p>Organizer: {organizer}</p>', 'organizer' => "Example Ltd\noffice@example.com\nwww.example.com",
            'privacyOfficer' => '', 'authority' => "Authority\nauthority@example.com"] as $name => $value) {
            $this->before[$name] = $this->module()->get($name);
            $this->module()->set($name, $value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->before as $name => $value) {
            $this->module()->set($name, $value);
        }
        $this->resumeLazyCron();
        $this->removeSeeds();
    }

    private function requireLinkify(): void
    {
        if (!method_exists($this->api('modules')->get('FrontendForms'), 'linkifyText')) {
            $this->markTestSkipped('needs FrontendForms 3.4.0 or newer');
        }
    }

    private function draw(): Page
    {
        return $this->createDraw(['fpd_organizer' => '']);
    }

    public function testAddressesAreLinkedAndProtected(): void
    {
        $this->requireLinkify();
        $draw = $this->draw();
        foreach (['privacy' => [$this->module()->renderDataPrivacy($draw), 3], 'terms' => [$this->module()->renderTerms($draw), 1],
            'dialog' => [$this->module()->renderTermsDialog($draw), 4]] as $name => [$html, $emails]) {
            $this->assertStringContainsString(self::URL_LINK, $html, $name);
            $this->assertSame($emails, substr_count($html, 'data-ff-mail='), $name);
            $this->assertStringContainsString('office [at] example.com', $html, $name);
            $this->assertStringNotContainsString('@example.com', $html, "$name: no address in plain text");
        }
        $this->assertStringContainsString('<a href="https://example.org/x">link</a>', $this->module()->renderDataPrivacy($draw), 'existing links stay');
    }

    public function testPdfKeepsTheNormalAddresses(): void
    {
        $module = $this->module();
        $seen = [];
        $hook = $module->addHookAfter('renderDataPrivacy', function ($event) use (&$seen) {
            $seen[] = $event->return;
        });
        try {
            $this->assertStringStartsWith('%PDF', $module->buildPrivacyReport('nobody@example.com', [], false));
            $module->renderDataPrivacy();
        } finally {
            $module->removeHook($hook);
        }
        $this->assertCount(2, $seen, 'hooks on renderDataPrivacy() also work for the PDF');
        $this->assertStringContainsString('office@example.com', $seen[0]);
        $this->assertStringNotContainsString('data-ff-mail', $seen[0]);
        $this->requireLinkify();
        $this->assertStringContainsString('data-ff-mail', $seen[1], 'the website afterwards with links again');
    }

    /** FrontendForms before 3.4.0 has no linkifyText(): the text stays as it is */
    public function testOlderFrontendForms(): void
    {
        $html = '<p>office@example.com, www.example.com</p>';
        $this->assertSame($html, (new \ReflectionMethod($this->module(), 'linkAddresses'))->invoke($this->module(), $html, new \stdClass()));
    }
}
