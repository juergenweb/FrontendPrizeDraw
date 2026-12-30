<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProcessWire\HookEvent;
use ProcessWire\InputfieldWrapper;
use ProcessWire\WireMail;

/**
 * Module configuration "Link addresses in emails": FrontendForms (3.3.0 or newer) makes the addresses in the emails clickable.
 * No email is really sent: WireMail::send() is replaced and the mails are collected in $this->mails.
 */
final class AutoLinkTest extends TestCase
{
    use SeedsDraw;

    private const BODY = "Hello {firstname},\nsee https://example.com/a?b=1&c=2. Questions: help@example.com\n{link}";
    private const URL_LINK = '<a href="https://example.com/a?b=1&amp;c=2">https://example.com/a?b=1&amp;c=2</a>.';
    private const EMAIL_LINK = '<a href="mailto:help@example.com">help@example.com</a>';

    /** @var WireMail[] */
    private array $mails = [];
    private string $hookId = '';
    private mixed $before = null;

    protected function setUp(): void
    {
        $this->pauseLazyCron();
        $this->before = $this->module()->get('emailAutoLink');
        $this->hookId = $this->api()->addHookBefore('WireMail::send', function (HookEvent $event) {
            $event->replace = true;
            $event->return = 1;
            $this->mails[] = $event->object;
        }, ['priority' => 200]); // after FrontendForms rendered the HTML email template
    }

    protected function tearDown(): void
    {
        $this->module()->set('emailAutoLink', $this->before);
        $this->api()->removeHook($this->hookId);
        $this->resumeLazyCron();
        $this->removeSeeds();
    }

    /** All emails of the module go through sendMail() */
    private function send(mixed $mode, bool $global): WireMail
    {
        $module = $this->module();
        $module->set('emailAutoLink', $mode);
        $form = (new \ReflectionMethod($module, 'mailForm'))->invoke($module);
        $config = new \ReflectionProperty($form, 'frontendforms');
        $old = $config->getValue($form);
        $config->setValue($form, array_merge($old, ['input_autolink' => $global ? 1 : 0]));
        try {
            $sent = (new \ReflectionMethod($module, 'sendMail'))->invoke($module, 'winner@example.com', 'Subject', self::BODY, 'Title',
                ['firstname' => 'Anna'], ['link' => ['<a href="https://example.com/confirm">https://example.com/confirm</a>', 'https://example.com/confirm']]);
        } finally {
            $config->setValue($form, $old);
        }
        $this->assertTrue($sent);
        return end($this->mails);
    }

    private function requireAutoLink(): void
    {
        if (!(new WireMail())->hasHook('autoLink()')) {
            $this->markTestSkipped('needs FrontendForms 3.3.0 or newer');
        }
    }

    public static function modes(): array
    {
        return [
            'like FrontendForms, on' => ['inherit', true, true],
            'like FrontendForms, off' => ['inherit', false, false],
            'always' => ['on', false, true],
            'never' => ['off', true, false],
            'never saved' => [null, true, true],
            'invalid value' => ['nonsense', false, false],
        ];
    }

    #[DataProvider('modes')]
    public function testAddressesAreLinkedAsConfigured(mixed $mode, bool $global, bool $linked): void
    {
        $this->requireAutoLink();
        $mail = $this->send($mode, $global);
        $html = (string)$mail->bodyHTML;
        $this->assertSame($linked ? 1 : 0, substr_count($html, self::URL_LINK));
        $this->assertSame($linked ? 1 : 0, substr_count($html, self::EMAIL_LINK));
        $this->assertSame(1, substr_count($html, 'href="https://example.com/confirm"'), 'an existing link is not linked twice');
        $this->assertStringNotContainsString('<a ', (string)$mail->body, 'plain text version unchanged');
        $this->assertStringContainsString('https://example.com/a?b=1&c=2.', (string)$mail->body);
    }

    /** FrontendForms before 3.3.0 has no autoLink(): the emails are sent as before */
    public function testOlderFrontendFormsWithoutTheMethod(): void
    {
        $this->requireAutoLink();
        $hooks = array_values(array_filter((new WireMail())->getHooks('autoLink'), fn($hook) => $hook['method'] === 'autoLink'));
        $this->assertCount(1, $hooks);
        $this->api()->removeHook($hooks[0]['id']);
        try {
            $this->assertFalse((new WireMail())->hasHook('autoLink()'), 'like an older version');
            $html = (string)$this->send('on', false)->bodyHTML;
        } finally {
            $this->api()->addHookMethod('WireMail::autoLink', $hooks[0]['toMethod']);
        }
        $this->assertStringContainsString('help@example.com', $html);
        $this->assertStringNotContainsString('mailto:help@example.com', $html);
        $this->assertTrue((new WireMail())->hasHook('autoLink()'), 'restored');
    }

    public function testSettingInTheModuleConfiguration(): void
    {
        $inputfields = new InputfieldWrapper();
        $this->api()->wire($inputfields);
        $this->module()->set('emailAutoLink', 'nonsense');
        $this->module()->getModuleConfigInputfields($inputfields);
        $field = $inputfields->getChildByName('emailAutoLink');
        $this->assertNotNull($field);
        $this->assertSame(['inherit', 'on', 'off'], array_keys($field->getOptions()));
        $this->assertSame('inherit', $field->attr('value'), 'an unknown value counts as "like FrontendForms"');
        $this->assertContains('emailAutoLink', $this->module()->getConfigTabs()['mails'][1], 'on the tab with the emails');
    }
}
