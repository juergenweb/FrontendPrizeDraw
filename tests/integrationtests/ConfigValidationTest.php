<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;

/**
 * Checks of the module configuration before saving (placeholders of the email texts, shipping companies, jump mark,
 * webcron key, deadlines, pause of the batches) and of the own email texts of a draw. The configuration is restored.
 */
final class ConfigValidationTest extends TestCase
{
    use SeedsDraw;

    private array $configBefore = [];
    private array $runtimeBefore = []; // values of the module object, also those that are not stored (fresh site)

    protected function setUp(): void
    {
        $this->pauseLazyCron();
        $this->configBefore = $this->api('modules')->getConfig('FrontendPrizeDraw');
        $this->runtimeBefore = $this->module()->getArray();
    }

    protected function tearDown(): void
    {
        $this->api('modules')->saveConfig('FrontendPrizeDraw', $this->configBefore);
        // the values set at runtime as well: on a fresh site a text such as mailWinnerBody is not stored, so the
        // stored configuration alone would leave the test value in the module for the following tests
        $module = $this->module();
        foreach ($module->getArray() as $key => $value) {
            if (!array_key_exists($key, $this->runtimeBefore)) {
                $module->remove($key);
            }
        }
        foreach ($this->runtimeBefore as $key => $value) {
            $module->set($key, $value);
        }
        $this->api('session')->removeFor($this->module(), 'rejectedConfig');
        $this->resumeLazyCron();
        $this->removeSeeds();
    }

    public function testTheTextsOfTheModuleAreValid(): void
    {
        $module = $this->module();
        $data = [];
        foreach ($module->getMailDefinitions() as $key => $mail) {
            foreach ($mail['parts'] as $part => [$label, $default]) {
                if ($label !== null) {
                    $data[FrontendPrizeDraw::mailConfigName($key, $part)] = $default;
                }
            }
        }
        foreach ((new \ReflectionMethod($module, 'getLetterDefaults'))->invoke($module) as $part => $default) {
            $data['letter' . ucfirst($part)] = $default;
        }
        $this->assertSame([], $module->checkConfig($data)['errors']);
        $this->assertSame([], $module->checkConfig($this->configBefore)['errors'], 'the configuration of this site');
    }

    public function testPlaceholdersOfTheTexts(): void
    {
        $module = $this->module();
        $this->assertSame(['nmae'], FrontendPrizeDraw::unknownPlaceholders('Hello {nmae}, {title}', '{firstname}, {title}'));
        $this->assertSame([], FrontendPrizeDraw::unknownPlaceholders('a { b } {}', '{title}'), 'only real placeholders');

        $errors = $module->checkConfig([
            'mailWinnerBody' => "Hello {nmae},\n\n{prize}",
            'mailOptinBody' => 'Hello {firstname}, please confirm.',
            'mailOptinSubject' => 'Please confirm',
            'mailLoserBody' => '',
            'letterBody' => 'Hello {firstname}, {claimlink}',
        ])['errors'];
        $keys = array_keys($errors);
        sort($keys);
        $this->assertSame(['letterBody', 'mailOptinBody', 'mailWinnerBody'], $keys);
        $this->assertStringContainsString('{nmae}', $errors['mailWinnerBody']);
        $this->assertStringContainsString('{confirmlink}', $errors['mailOptinBody'], 'without it nobody can confirm');
        $this->assertStringContainsString('{claimlink}', $errors['letterBody'], 'not a placeholder of the letter');

        // the winner email without {claimlink} is fine: the text with the link is added
        $this->assertSame([], $module->checkConfig(['mailWinnerBody' => 'Hello {firstname}'])['errors']);

        // every language
        foreach ($this->api('languages') ?: [] as $language) {
            if (!$language->isDefault()) {
                $key = 'mailReminderBody__' . $language->id;
                $errors = $module->checkConfig([$key => 'Hallo {vorname} {confirmlink}'])['errors'];
                $this->assertArrayHasKey($key, $errors);
                $this->assertStringContainsString((string)$language->get('title|name'), $errors[$key]);
            }
        }
    }

    public function testOtherFields(): void
    {
        $module = $this->module();
        $errors = $module->checkConfig([
            'carriers' => "Post | https://post.example.com/track?n={tracking}\nPickup\nDHL | www.dhl.example.com\nGLS | https://gls.example.com/\npost | https://x.example.com/{tracking}\n | https://y.example.com/{tracking}",
            'emailLinkAnchor' => '#prizedraw',
            'cronKey' => 'short',
            'batchPause' => 6000,
        ])['errors'];
        $this->assertSame(['carriers', 'emailLinkAnchor', 'cronKey', 'batchPause'], array_keys($errors));
        $this->assertStringContainsString(sprintf($this->t('line %d: the address of the tracking page must start with https://'), 3), $errors['carriers']);
        $this->assertStringContainsString(sprintf($this->t('line %d: the address of the tracking page does not contain {tracking}'), 4), $errors['carriers']);
        $this->assertStringContainsString(sprintf($this->t('line %1$d: "%2$s" is already in line %3$d'), 5, 'post', 1), $errors['carriers']);
        $this->assertStringContainsString(sprintf($this->t('line %d: the name is missing'), 6), $errors['carriers']);
        $this->assertStringNotContainsString(sprintf($this->t('line %d: the name is missing'), 1), $errors['carriers']);
        $this->assertStringNotContainsString(sprintf($this->t('line %d: the address of the tracking page must start with https://'), 2), $errors['carriers'], 'a name without tracking page is fine');

        $this->assertSame([], $module->checkConfig([
            'carriers' => "Post | https://post.example.com/track?n={tracking}\nPickup",
            'emailLinkAnchor' => 'prizedraw-box_1',
            'cronKey' => bin2hex(random_bytes(16)),
            'batchPause' => 5000,
        ])['errors']);
        $this->assertSame([], $module->checkConfig(['cronKey' => '', 'emailLinkAnchor' => ''])['errors'], 'empty: a new key, no jump mark');
    }

    public function testOrderOfTheDeadlines(): void
    {
        $module = $this->module();
        $base = ['drawReminderAfterHours' => 24, 'escalateAfterDays' => 3, 'fallbackDrawAfterDays' => 7, 'deleteAfterDays' => 30, 'deleteUnsentAfterDays' => 60];
        $this->assertSame([], $module->checkConfig($base)['warnings']);
        $this->assertCount(1, $module->checkConfig(['escalateAfterDays' => 7] + $base)['warnings'], 'information not before the automatic draw');
        $this->assertCount(1, $module->checkConfig(['drawReminderAfterHours' => 72] + $base)['warnings'], 'reminder not before the information');
        $this->assertCount(2, $module->checkConfig(['drawReminderAfterHours' => 200] + $base)['warnings']);
        $this->assertSame([], $module->checkConfig(['escalateAfterDays' => 0, 'fallbackDrawAfterDays' => 0] + $base)['warnings'], 'switched off');
        $this->assertCount(1, $module->checkConfig(['deleteAfterDays' => 0] + $base)['warnings'], 'no effect without the deletion');
        $this->assertCount(1, $module->checkConfig(['deleteUnsentAfterDays' => 3] + $base)['warnings'], 'before the first reminder');
        $this->assertSame([], $module->checkConfig(['deleteUnsentAfterDays' => 0] + $base)['warnings']);
    }

    public function testValuesWithErrorsAreNotSaved(): void
    {
        $modules = $this->api('modules');
        $module = $this->module();
        $config = $this->configBefore;
        $modules->saveConfig('FrontendPrizeDraw', array_merge($config, ['mailWinnerBody' => 'Hello {firstname}', 'batchPause' => 100]));
        $modules->saveConfig('FrontendPrizeDraw', array_merge($modules->getConfig('FrontendPrizeDraw'), [
            'mailWinnerBody' => 'Hello {nmae}', 'batchPause' => 9999, 'senderName' => 'Saved anyway']));
        $saved = $modules->getConfig('FrontendPrizeDraw');
        $this->assertSame('Hello {firstname}', $saved['mailWinnerBody'], 'the previous value stays');
        $this->assertSame(100, (int)$saved['batchPause']);
        $this->assertSame('Saved anyway', $saved['senderName'], 'the other values are saved');

        // the form shows the rejected value again, with the message
        $module->set('mailWinnerBody', 'Hello {firstname}');
        $inputfields = $this->api()->wire(new \ProcessWire\InputfieldWrapper());
        $module->getModuleConfigInputfields($inputfields);
        $field = $inputfields->getChildByName('mailWinnerBody');
        $this->assertSame('Hello {nmae}', (string)$field->attr('value'));
        $this->assertStringContainsString('{nmae}', (string)$field->notes);
        $this->assertTrue($field->hasClass('FpdRejected', 'wrapClass'));
        $this->assertStringContainsString('5000', (string)$inputfields->getChildByName('batchPause')->notes, 'a number out of range: only the message');
        $this->assertNull($this->api('session')->getFor($module, 'rejectedConfig'), 'only once');
    }

    public function testOwnEmailTextsOfADraw(): void
    {
        $module = $this->module();
        $draw = $this->createDraw(['fpd_mail_winner_body' => 'Hello {firstname}']);
        $draw = $this->api('pages')->getFresh($draw->id);
        $this->assertSame([], $module->checkDrawMailTexts($draw));
        $draw->of(false);
        $draw->set('fpd_mail_winner_body', 'Hello {nmae}');
        $draw->set('fpd_mail_loser_subject', 'Sorry {firstname}');
        $errors = $module->checkDrawMailTexts($draw);
        $this->assertSame(['fpd_mail_winner_body'], array_keys($errors));
        $this->assertStringContainsString('{nmae}', $errors['fpd_mail_winner_body'][0]);
        $this->assertSame('Hello {firstname}', (string)$draw->getUnformatted('fpd_mail_winner_body'), 'the stored text stays');
        $this->assertSame('Sorry {firstname}', (string)$draw->getUnformatted('fpd_mail_loser_subject'));
    }

    public function testWholeNumbers(): void
    {
        $module = $this->module();
        foreach (['10.000', '10 000', '2,5', '1e3', 'abc', '-5', '30 days', '3651', ''] as $value) {
            $this->assertSame(['deleteAfterDays'], array_keys($module->checkConfig(['deleteAfterDays' => $value])['errors']), "'$value'");
        }
        foreach (['0', '3650', 30, ' 14 '] as $value) {
            $this->assertSame([], $module->checkConfig(['deleteAfterDays' => $value])['errors'], "'$value'");
        }
        $this->assertSame([], $module->checkConfig(['prizeLimit' => '', 'serverLogDays' => ''])['errors'], 'empty has a meaning');
        $this->assertSame(['prizeLimit', 'reminderAfterHours', 'batchSize'],
            array_keys($module->checkConfig(['prizeLimit' => '10.000', 'reminderAfterHours' => 721, 'batchSize' => 0])['errors']));
    }

    /** The whole way of the configuration form: input of the fields, then saving */
    private function submitForm(array $post): array
    {
        $modules = $this->api('modules');
        $form = $this->api()->wire(new \ProcessWire\InputfieldWrapper());
        $this->module()->getModuleConfigInputfields($form);
        $input = new \ProcessWire\WireInputData($post);
        $data = $modules->getConfig('FrontendPrizeDraw');
        foreach ($post as $name => $value) {
            $field = $form->getChildByName($name);
            $field->processInput($input);
            $data[$name] = $field->attr('value');
        }
        $modules->saveConfig('FrontendPrizeDraw', $data);
        return $modules->getConfig('FrontendPrizeDraw');
    }

    public function testInvalidEntriesOfTheFormKeepTheSavedValues(): void
    {
        $this->api('modules')->saveConfig('FrontendPrizeDraw', array_merge($this->configBefore, ['prizeLimit' => 5000, 'deleteAfterDays' => 30,
            'senderEmail' => 'sender@example.com', 'returnEmail' => 'return@example.com', 'currencySymbol' => 'CHF']));
        $saved = $this->submitForm(['prizeLimit' => '10.000', 'deleteAfterDays' => '', 'senderEmail' => 'info@company', 'returnEmail' => '', 'currencySymbol' => '']);
        $this->assertSame(5000, (int)$saved['prizeLimit']);
        $this->assertSame(30, (int)$saved['deleteAfterDays']);
        $this->assertSame('sender@example.com', $saved['senderEmail']);
        $this->assertSame('return@example.com', $saved['returnEmail']);
        $this->assertSame('CHF', $saved['currencySymbol']);

        // the form again: the wrong number to correct it, the saved address (an empty field would be saved as empty)
        foreach ($saved as $key => $value) {
            $this->module()->set($key, $value);
        }
        $form = $this->api()->wire(new \ProcessWire\InputfieldWrapper());
        $this->module()->getModuleConfigInputfields($form);
        $this->assertSame('10.000', (string)$form->getChildByName('prizeLimit')->attr('value'));
        $this->assertSame('sender@example.com', (string)$form->getChildByName('senderEmail')->attr('value'));
        $this->assertStringContainsString('info@company', (string)$form->getChildByName('senderEmail')->notes);

        $saved = $this->submitForm(['prizeLimit' => '10000', 'deleteAfterDays' => '0', 'senderEmail' => '', 'returnEmail' => 'new@example.com']);
        $this->assertSame(10000, $saved['prizeLimit'], 'stored as number');
        $this->assertSame(0, $saved['deleteAfterDays']);
        $this->assertSame('', $saved['senderEmail'], 'emptied on purpose: the default address');
        $this->assertSame('new@example.com', $saved['returnEmail']);
    }

    public function testOwnTermsAndPrivacyText(): void
    {
        $module = $this->module();
        $draw = $this->createDraw();
        $info = array_keys($module->getTermsPlaceholderInfo());
        $used = array_keys($module->getTermsPlaceholders($draw));
        sort($info);
        sort($used);
        $this->assertSame($used, $info, 'every placeholder of the terms is allowed');

        foreach (['termsTemplate' => $module->getSampleTermsTemplate(), 'privacyTemplate' => $module->getSamplePrivacyTemplate()] as $name => $sample) {
            $result = $module->checkConfig([$name => $sample, 'newsletterOptIn' => 1]);
            $this->assertSame([[], []], [$result['errors'], $result['warnings']], "sample text of $name");
            $this->assertStringContainsString('{organiser}', $module->checkConfig([$name => '<p>{organiser}</p>'])['errors'][$name]);
            foreach ($this->api('languages') ?: [] as $language) {
                if (!$language->isDefault()) {
                    $key = $name . '__' . $language->id;
                    $this->assertSame([$key], array_keys($module->checkConfig([$key => '<p>{organiser}</p>'])['errors']));
                }
            }
        }
        $warnings = $module->checkConfig(['termsTemplate' => '<p>{organizer}</p>'])['warnings'];
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('{end}', $warnings[0]);
        $this->assertStringNotContainsString('{organizer}', $warnings[0]);
        $this->assertSame([], $module->checkConfig(['termsTemplate' => ''])['warnings'], 'the sample text is used');
    }

    public function testEmailsWithoutRecipientAreSwitchedOff(): void
    {
        $module = $this->module();
        $this->assertSame(['reportMonthly', 'prizeLimitMail'], array_keys($module->checkConfig(['reportMonthly' => 1, 'reportYearly' => 0, 'prizeLimitMail' => 1, 'reportRecipients' => 'wrong'])['off']));
        $this->assertSame([], $module->checkConfig(['reportMonthly' => 1, 'reportRecipients' => 'a@example.com'])['off']);
        $this->assertCount(1, $module->checkConfig(['prizeLimitMail' => 1, 'prizeLimit' => '', 'reportRecipients' => 'a@example.com'])['warnings'], 'no threshold');
        $this->assertSame([], $module->checkConfig(['prizeLimitMail' => 1, 'prizeLimit' => 100, 'reportRecipients' => 'a@example.com'])['warnings']);

        $modules = $this->api('modules');
        $modules->saveConfig('FrontendPrizeDraw', array_merge($this->configBefore, ['reportMonthly' => 1, 'reportRecipients' => 'a@example.com']));
        $this->assertSame(1, (int)$modules->getConfig('FrontendPrizeDraw')['reportMonthly']);
        $modules->saveConfig('FrontendPrizeDraw', array_merge($this->configBefore, ['reportMonthly' => 1, 'reportRecipients' => '']));
        $this->assertSame(0, (int)$modules->getConfig('FrontendPrizeDraw')['reportMonthly']);
    }

    public function testOtherWarnings(): void
    {
        $module = $this->module();
        $count = fn(array $data) => count($module->checkConfig($data)['warnings']);
        // pauses of a batch
        $this->assertSame(1, $count(['batchSize' => 500, 'batchPause' => 200]));
        $this->assertSame(0, $count(['batchSize' => 20, 'batchPause' => 200]));
        // salutation
        $this->assertSame(1, $count(['askGender' => 0, 'mailWinnerBody' => 'Dear {gender} {lastname}', 'letterBody' => 'Dear {gender}']), 'one warning for all texts');
        $this->assertSame(0, $count(['askGender' => 1, 'mailWinnerBody' => 'Dear {gender} {lastname}']));
        // names of logged-in users
        $this->assertSame(1, $count(['userFirstnameField' => 'title', 'userLastnameField' => 'title']));
        $this->assertSame(0, $count(['userFirstnameField' => '', 'userLastnameField' => '']));
        // page with the privacy policy: the home page is public, a page without template file is not, the last one does not exist
        $this->assertSame(0, $count(['privacyPage' => 1]));
        $this->assertSame(1, $count(['privacyPage' => (int)$this->createDraw()->id]));
        $this->assertSame(1, $count(['privacyPage' => 99999999]));
    }
}
