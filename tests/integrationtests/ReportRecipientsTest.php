<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\HookEvent;

/**
 * Module configuration "Reports by email": input of the email addresses (textarea, one address per line) and the
 * test email when saving. No email is really sent; the configuration is restored after every test.
 */
final class ReportRecipientsTest extends TestCase
{
    use SeedsDraw;

    private const KEYS = ['reportMonthly', 'reportYearly', 'reportRecipients'];

    /** @var \ProcessWire\WireMail[] */
    private array $mails = [];
    private ?string $hookId = null;
    private array $before = [];

    protected function setUp(): void
    {
        $this->mails = [];
        $this->hookId = $this->api()->addHookBefore('WireMail::send', function (HookEvent $event) {
            $event->replace = true;
            $event->return = 1;
            $this->mails[] = $event->object;
        }, ['priority' => 200]);
        foreach (self::KEYS as $key) {
            $this->before[$key] = $this->module()->get($key);
        }
    }

    protected function tearDown(): void
    {
        $this->api()->removeHook($this->hookId);
        foreach ($this->before as $key => $value) {
            $this->module()->set($key, $value);
        }
        unset($this->api('input')->post->reportTest);
    }

    /**
     * The textarea of the configuration with the posted values, processed like on saving the configuration
     * @return array [stored value, error messages]
     */
    private function submit(string $recipients, bool $monthly = false, bool $yearly = false): array
    {
        $inputfields = new \ProcessWire\InputfieldWrapper();
        $this->api()->wire($inputfields);
        $this->module()->getModuleConfigInputfields($inputfields);
        $field = $inputfields->getChildByName('reportRecipients');
        $this->assertNotNull($field, 'textarea in the configuration');
        $data = ['reportRecipients' => $recipients];
        if ($monthly) {
            $data['reportMonthly'] = 1;
        }
        if ($yearly) {
            $data['reportYearly'] = 1;
        }
        $input = new \ProcessWire\WireInputData($data);
        $field->processInput($input);
        return [(string)$field->attr('value'), $field->getErrors(true)];
    }

    public function testTheFieldsOfTheConfiguration(): void
    {
        $inputfields = new \ProcessWire\InputfieldWrapper();
        $this->api()->wire($inputfields);
        $this->module()->getModuleConfigInputfields($inputfields);
        $this->assertSame('InputfieldTextarea', $inputfields->getChildByName('reportRecipients')->className(), 'a textarea, independent of the users');
        foreach (['reportMonthly', 'reportYearly', 'reportTest'] as $name) {
            $this->assertSame('InputfieldCheckbox', $inputfields->getChildByName($name)->className(), $name);
        }
        $this->assertSame('', (string)$inputfields->getChildByName('reportTest')->attr('checked'), 'the test checkbox is never checked');
    }

    public function testOneAddressPerLine(): void
    {
        $this->assertSame(['buchhaltung@example.com', []], $this->submit('buchhaltung@example.com', true));
        $this->assertSame(["buchhaltung@example.com\nchef@example.com\nteam@example.org", []],
            $this->submit("buchhaltung@example.com\r\nchef@example.com\r\nteam@example.org", true), 'Windows line endings');
        $this->assertSame(["buchhaltung@example.com\nchef@example.com", []],
            $this->submit("  buchhaltung@example.com  \n\n\n\tchef@example.com\n", true), 'spaces and empty lines removed');
        $this->assertSame(["buchhaltung@example.com\nchef@example.com", []],
            $this->submit("buchhaltung@example.com\nBuchhaltung@Example.com\nchef@example.com\nbuchhaltung@example.com", true), 'every address only once (letter case does not matter)');
        $this->assertSame(["a@example.com\nb@example.com\nc@example.com", []],
            $this->submit('a@example.com, b@example.com; c@example.com', true), 'commas and semicolons also work');
        $this->assertSame(["vorname.nachname+gewinnspiel@sub.example.co.at", []], $this->submit('vorname.nachname+gewinnspiel@sub.example.co.at', true));
    }

    public function testInvalidAddressesAreRejected(): void
    {
        foreach (['kein-mail', 'x@', '@example.com', 'a b@example.com', 'Max <max@example.com>', 'max@example', 'max@@example.com'] as $invalid) {
            [$value, $errors] = $this->submit("buchhaltung@example.com\n" . $invalid, true);
            $this->assertCount(1, $errors, "'$invalid' is not valid");
            $this->assertSame(sprintf($this->t('These entries are not valid email addresses: %s'), $invalid), $errors[0], 'the error names the entry');
            $this->assertSame('buchhaltung@example.com', $value, "'$invalid' is not stored, the valid address is kept");
        }
        [$value, $errors] = $this->submit("falsch\nbuchhaltung@example.com\nauch falsch", false);
        $this->assertSame(sprintf($this->t('These entries are not valid email addresses: %s'), 'falsch, auch falsch'), $errors[0], 'all invalid entries in one message');
        $this->assertSame('buchhaltung@example.com', $value);
    }

    public function testAtLeastOneAddressWhileAReportIsSwitchedOn(): void
    {
        $required = $this->t('Enter at least one email address for the reports.');
        $this->assertSame(['', [$required]], $this->submit('', true), 'month report');
        $this->assertSame(['', [$required]], $this->submit('', false, true), 'year report');
        $this->assertSame(['', [$required]], $this->submit("  \n\n", true, true), 'only empty lines');
        $this->assertSame(['', []], $this->submit('', false, false), 'both switched off: may be empty');
        [$value, $errors] = $this->submit('kein-mail', true);
        $this->assertSame('', $value);
        $this->assertContains($required, $errors, 'only invalid entries: no address left');
        $this->assertCount(2, $errors);
    }

    public function testRecipientsOfTheModule(): void
    {
        $module = $this->module();
        $module->set('reportRecipients', "buchhaltung@example.com\nfalsch\nchef@example.com");
        $this->assertSame(['buchhaltung@example.com', 'chef@example.com'], $module->getReportRecipients(), 'invalid entries are ignored when sending');
        $module->set('reportRecipients', '');
        $module->set('reportMonthly', 1);
        $this->assertSame(0, $module->runPeriodReports(mktime(8, 0, 0, 4, 1, 2017)), 'no recipients: nothing is sent');
        $this->assertSame([], $this->mails);
    }

    /** The cron job runs as guest: the report is built without the permission of the admin page */
    public function testReportAsGuest(): void
    {
        $users = $this->api('users');
        $admin = $this->api('user');
        $this->module()->set('reportRecipients', 'buchhaltung@example.com');
        $users->setCurrentUser($users->getGuestUser());
        try {
            $this->assertSame(1, $this->module()->sendPeriodReport(2017, 2, true));
        } finally {
            $users->setCurrentUser($admin);
        }
        $this->assertCount(1, $this->mails);
    }

    /** Checkbox "Send a test email to the recipients when saving": one email to each recipient, "[TEST]" in the subject */
    public function testTestEmailWhenSaving(): void
    {
        $modules = $this->api('modules');
        $before = $modules->getConfig('FrontendPrizeDraw');
        $input = $this->api('input');
        try {
            // checkbox sent with the form
            $input->post->reportTest = 1;
            $modules->saveConfig('FrontendPrizeDraw', array_merge($before, ['reportMonthly' => 1, 'reportYearly' => 0,
                'reportRecipients' => "buchhaltung@example.com\nchef@example.com", 'reportTest' => 1]));
            $this->assertCount(2, $this->mails, 'one email per recipient');
            $this->assertSame(['buchhaltung@example.com', 'chef@example.com'], [array_keys($this->mails[0]->to)[0], array_keys($this->mails[1]->to)[0]]);
            $this->assertStringContainsString('[' . $this->t('TEST') . ']', $this->mails[0]->subject);
            $this->assertCount(1, $this->mails[0]->attachments, 'the PDF');

            // year report also switched on: month and year report
            $this->mails = [];
            $modules->saveConfig('FrontendPrizeDraw', array_merge($before, ['reportMonthly' => 1, 'reportYearly' => 1,
                'reportRecipients' => 'buchhaltung@example.com', 'reportTest' => 1]));
            $this->assertCount(2, $this->mails, 'month and year report');

            // no recipient: no email
            $this->mails = [];
            $modules->saveConfig('FrontendPrizeDraw', array_merge($before, ['reportMonthly' => 0, 'reportRecipients' => '', 'reportTest' => 1]));
            $this->assertSame([], $this->mails);

            // saved without the checkbox in the form (e.g. by code): no test email, even if the value is stored
            unset($input->post->reportTest);
            $modules->saveConfig('FrontendPrizeDraw', array_merge($before, ['reportMonthly' => 1, 'reportRecipients' => 'buchhaltung@example.com', 'reportTest' => 1]));
            $this->assertSame([], $this->mails, 'only when the checkbox was sent with the form');
        } finally {
            unset($input->post->reportTest);
            $modules->saveConfig('FrontendPrizeDraw', $before); // restore the configuration
        }
    }
}
