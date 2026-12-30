<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ProcessWire\HookEvent;
use ProcessWire\Page;

/**
 * Data protection requests: all data of an email address in all prize draws, the answer (PDF, JSON, email) and
 * the deletion depending on the status of the entry. Only test draws and test addresses (example.com).
 */
final class PrivacyRequestTest extends TestCase
{
    use SeedsDraw;

    private array $mails = [];
    private string $hookId = '';
    private string $email = '';

    protected function setUp(): void
    {
        $this->pauseLazyCron();
        $this->mails = [];
        $this->email = 'fpd-privacy-' . bin2hex(random_bytes(4)) . '@example.com';
        $this->hookId = $this->api()->addHookBefore('WireMail::send', function (HookEvent $event) {
            $event->replace = true;
            $event->return = 1;
            $this->mails[] = $event->object;
        }, ['priority' => 200]);
    }

    protected function tearDown(): void
    {
        $this->resumeLazyCron();
        $this->api()->removeHook($this->hookId);
        $this->removeSeeds();
    }

    private function participant(Page $draw, string $email, string $first = 'Erika'): int
    {
        $repository = $this->module()->participants();
        $token = bin2hex(random_bytes(8));
        $id = $repository->add($draw->id, ['email' => $email, 'gender' => 'Frau', 'firstname' => $first, 'lastname' => 'Muster', 'token' => $token, 'publish_consent' => true]);
        $repository->confirm($draw->id, $token);
        return $id;
    }

    public function testSearchAndAnswer(): void
    {
        $module = $this->module();
        $running = $this->createDraw();
        $other = $this->createDraw();
        $this->participant($running, $this->email);
        $this->participant($other, str_replace('@', '+abc@', strtoupper($this->email)), 'Max');
        $this->participant($other, 'fpd-someone-else-' . bin2hex(random_bytes(3)) . '@example.com', 'Else');

        $entries = $module->getPrivacyRequestData($this->email);
        $this->assertCount(2, $entries, 'both draws, also the variant of the address');
        $this->assertSame([(int)$running->id, (int)$other->id], array_map(fn($entry) => (int)$entry['draw']->id, $entries));
        $labels = array_column($entries[0]['rows'], 0);
        $this->assertContains($this->t('First name'), $labels);
        $this->assertNotContains($this->t('Postal address'), $labels, 'only what is stored');
        $this->assertSame([], $module->getPrivacyRequestData('fpd-nobody-' . bin2hex(random_bytes(3)) . '@example.com'));

        $pdf = $module->buildPrivacyReport($this->email, $entries, false);
        $this->assertStringStartsWith('%PDF', $pdf);
        $json = json_decode($module->buildPrivacyJson($this->email, $entries), true);
        $this->assertSame($this->email, $json['email']);
        $this->assertCount(2, $json['prize_draws']);
        $this->assertSame('Erika', $json['prize_draws'][0]['firstname']);
        $this->assertArrayNotHasKey('token', $json['prize_draws'][0], 'no internal values');

        // the email to the person: PDF and JSON attached
        $this->assertTrue($module->sendPrivacyReport($this->email));
        $this->assertCount(1, $this->mails);
        $this->assertSame([$this->email], array_keys($this->mails[0]->to));
        $this->assertCount(2, $this->mails[0]->attachments);
        foreach (array_keys($this->mails[0]->attachments) as $file) {
            $this->assertFileDoesNotExist($file, 'the temporary files are deleted');
        }

        // subject and text changed in the preview are used for this one email only
        $this->mails = [];
        $this->assertTrue($module->sendPrivacyReport($this->email, 'Changed subject', "Hello Erika,\n\nchanged text."));
        $this->assertSame('Changed subject', $this->mails[0]->subject);
        $this->assertStringContainsString('changed text.', $this->mails[0]->body);

        // the data protection officer of the configuration follows the greeting (runtime value, not saved)
        $officer = $module->get('privacyOfficer');
        $template = $module->get('privacyTemplate');
        $organizer = $module->get('organizer');
        $contacts = $this->setFrontendFormsContacts(); // nothing entered in FrontendForms
        try {
            $module->set('privacyOfficer', "Mag. Daten Schutz\nRing 1, 1010 Wien\ndsb@example.com");
            $body = $module->getPrivacyMailTexts()[1];
            $this->assertStringEndsWith("\n\n" . $this->t('Data protection officer:') . "\nMag. Daten Schutz\nRing 1, 1010 Wien\ndsb@example.com", $body);
            // without one only the organizer, without the heading
            $module->set('privacyOfficer', '');
            $module->set('organizer', "Verein Beispiel\r\nHauptstraße 1, 4020 Linz");
            $this->assertStringEndsWith("\n\nVerein Beispiel\nHauptstraße 1, 4020 Linz", $module->getPrivacyMailTexts()[1]);
            // the same in every language of the site, also for the values of FrontendForms
            foreach ([['organizer' => 'Verein Beispiel', 'operator' => ''], ['organizer' => '', 'operator' => 'Verein Beispiel'], ['organizer' => '', 'operator' => '']] as $case) {
                $module->set('organizer', $case['organizer']);
                $this->setFrontendFormsContacts(['operator' => $case['operator']]);
                foreach ($this->api('languages') ?: [0] as $language) {
                    $body = $module->inLanguage($language ? (int)$language->id : 0, fn(): string => $module->getPrivacyMailTexts()[1]);
                    $this->assertStringNotContainsString('Data protection officer', $body);
                    $this->assertStringNotContainsString('Datenschutzbeauftragter', $body);
                    $this->assertSame(rtrim($body), $body, 'no empty lines at the end');
                    $this->assertSame(array_filter($case) ? 1 : 0, substr_count($body, "\n\nVerein Beispiel"));
                }
            }
            $this->setFrontendFormsContacts();

            // an own data protection notice without the placeholder: the officer is added at the end
            $module->set('privacyOfficer', 'Mag. Daten Schutz');
            $module->set('privacyTemplate', '<p>Own text</p>');
            $this->assertStringContainsString('<p>Own text</p><p><strong>' . $this->t('Data protection officer:') . '</strong><br>Mag. Daten Schutz</p>', $module->renderDataPrivacy());

            // no own value: the contact data of FrontendForms ("Data privacy settings")
            $module->set('privacyOfficer', '');
            $module->set('organizer', '');
            $this->setFrontendFormsContacts(['operator' => 'Betreiber <b>KG</b>', 'privacyofficer' => 'Dr. Formular']);
            $this->assertSame('Dr. Formular', $module->getPrivacyContact('privacyofficer'));
            $this->assertSame('Betreiber', substr($module->getOrganizer(), 0, 9));
            $this->assertStringEndsWith("\nDr. Formular", $module->getPrivacyMailTexts()[1]);
            $this->assertStringContainsString('Dr. Formular</p>', $module->renderDataPrivacy());
        } finally {
            $this->restoreFrontendFormsContacts($contacts);
            $module->set('privacyOfficer', $officer);
            $module->set('privacyTemplate', $template);
            $module->set('organizer', $organizer);
        }

        // the admin page shows the data, the answer and the deletion
        $html = $this->api('modules')->get('ProcessFrontendPrizeDraw')->renderPrivacyPage($this->email, true);
        foreach (['FpdPrivacyData', 'value="pdf"', 'value="json"', 'value="send"', 'name="fpd_erase[]"', 'name="fpd_confirm_erase"', 'id="fpd-privacy-preview"', 'name="fpd_mail_subject"', 'name="fpd_mail_body"', 'id="fpd-card-privacy-data"', 'id="fpd-card-privacy-erase"'] as $part) {
            $this->assertStringContainsString($part, $html);
        }
        $this->assertStringContainsString($this->tAdmin('Please check the email before it is sent.'), html_entity_decode($html, ENT_QUOTES, 'UTF-8'), 'note above the preview, in the language of the site');
        $this->assertStringContainsString('Erika', $html);
        $this->assertStringNotContainsString('Else', $html, 'no data of other persons');
        $this->assertSame(1, substr_count($html, 'id="fpd-card-privacy-data"'), 'jump mark only at the first prize draw');
    }

    public function testDeletionDependsOnTheStatus(): void
    {
        $module = $this->module();
        $repository = $module->participants();

        // not a winner: anonymized, the count stays
        $running = $this->createDraw();
        $id = $this->participant($running, $this->email);
        $before = $repository->countByDraw($running->id);
        $result = $module->erasePrivacyData($this->email);
        $this->assertSame(1, $result['anonymized']);
        $this->assertSame($before, $repository->countByDraw($running->id), 'the anonymous row stays for the statistics');
        $row = $repository->get($running->id, $id);
        $this->assertSame('', $row['firstname']);
        $this->assertStringEndsWith('@invalid', $row['email']);
        $this->assertSame([], $module->getPrivacyRequestData($this->email));

        // winner whose prize was confirmed: kept until the shipping, then deleted
        $draw = $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 3600], [[1, null, '1st prize']]);
        $winnerId = $this->participant($draw, $this->email);
        $this->assertSame(1, $module->drawWinners($draw));
        $module->sendWinnerMails($draw);
        $winner = $repository->get($draw->id, $winnerId);
        $this->assertTrue($module->claimPrize($draw, $winner, ['street' => 'Hauptstraße 1', 'zip' => '4020', 'city' => 'Linz', 'country' => 'Österreich', 'phone' => '']));
        $result = $module->erasePrivacyData($this->email, [$winnerId => 'aftershipping']);
        $this->assertSame(1, $result['scheduled']);
        $this->assertNotNull($repository->get($draw->id, $winnerId), 'still there until the prize is sent');
        $shippingMail = $module->get('shippingMail');
        try {
            $module->set('shippingMail', 0);
            $this->assertTrue($module->markPrizeShipped($draw, $winnerId));
        } finally {
            $module->set('shippingMail', $shippingMail);
        }
        $this->assertNull($repository->get($draw->id, $winnerId), 'deleted after the shipping');

        // winner whose prize has not been confirmed: forfeited, the place is drawn again
        $draw = $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 3600], [[1, null, '1st prize']]);
        $winnerId = $this->participant($draw, $this->email);
        $this->assertSame(1, $module->drawWinners($draw));
        $otherId = $this->participant($draw, 'fpd-other-' . bin2hex(random_bytes(3)) . '@example.com', 'Other');
        $result = $module->erasePrivacyData($this->email, [$winnerId => 'aftershipping']);
        $this->assertSame(1, $result['redrawn'], 'not confirmed: "after the shipping" is not possible');
        $this->assertNull($repository->get($draw->id, $winnerId));
        $this->assertSame([$otherId], array_map('intval', array_column($repository->winners($draw->id), 'id')), 'the place has a new winner');
    }

    public function testAccess(): void
    {
        $module = $this->module();
        $this->assertTrue($module->canHandlePrivacyRequests($this->superuser()));
        $guest = $this->api('users')->getGuestUser();
        $this->assertFalse($module->canHandlePrivacyRequests($guest));
        $this->assertTrue((bool)$this->api('permissions')->get(\ProcessWire\FrontendPrizeDraw::PRIVACY_PERMISSION)->id, 'the permission is installed');
        $this->assertSame($module->privacyHash($this->email), $module->privacyHash(strtoupper($this->email)));
        $this->assertDoesNotMatchRegularExpression('/@/', $module->privacyHash($this->email));
    }

    private function superuser(): \ProcessWire\User
    {
        return $this->api('users')->get('roles=superuser');
    }
}
