<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use FrontendPrizeDraw\Rules;
use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;

/**
 * Section "Prize draws" for the privacy policy: sample text with placeholders, sentences only if a draw needs them
 */
final class PrivacyTest extends TestCase
{
    protected function setUp(): void
    {
        $sanitizer = new class {
            public function entities(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
            public function email(string $email): string { return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : ''; }
        };
        $GLOBALS['fpd_test_fuel'] = [
            'sanitizer' => $sanitizer,
            'config' => (object)['adminEmail' => 'admin@beispiel.at', 'httpHost' => 'www.beispiel.at', 'wireMail' => []],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['fpd_test_fuel']);
    }

    private function module(): FrontendPrizeDraw
    {
        $module = new FrontendPrizeDraw();
        $module->set('senderName', 'Beispiel GmbH');
        return $module;
    }

    private function draw(array $values = []): Page
    {
        $prize = new Page(['fpd_prize_from' => 1, 'fpd_prize_to' => null, 'fpd_prize_description' => 'Fahrrad']);
        return new Page($values + ['id' => 1234, 'title' => 'Sommer', 'fpd_prizes' => [$prize]]);
    }

    /** The same as renderDataPrivacy() without the lookup of the draw */
    private function render(FrontendPrizeDraw $module, Page $draw): string
    {
        $html = Rules::replacePlaceholders($module->getPrivacyTemplate(), $module->getPrivacyPlaceholders($draw));
        return (string)preg_replace(['#<li>\s*</li>#', '#<p>\s*</p>#', '#<ul>\s*</ul>#'], '', $html);
    }

    public function testSampleTextWithTheValuesOfTheConfiguration(): void
    {
        $module = $this->module();
        $module->set('deleteAfterDays', 30);
        $module->set('organizer', "Verein Beispiel\nHauptstraße 1, 4020 Linz");
        $module->set('returnEmail', 'gewinnspiel@beispiel.at');
        $module->set('askGender', 1);
        $html = $this->render($module, $this->draw(['fpd_min_age' => 18, 'fpd_question' => 'Hauptstadt?']));
        $this->assertStringContainsString('<h2>Data protection notice</h2>', $html);
        $this->assertStringContainsString('Verein Beispiel<br>' . "\n" . 'Hauptstraße 1, 4020 Linz', $html, 'the organizer is responsible');
        $this->assertStringNotContainsString('gewinnspiel@beispiel.at', $html, 'the contact data comes from the organizer only');
        $this->assertStringContainsString('<h3>Contact for data protection requests</h3><p>If you have questions about the processing of your personal data, about exercising your rights as a data subject or about withdrawing a consent you have given, you can contact the controller at any time:</p><p>Verein Beispiel<br>', $html);
        $this->assertStringContainsString('Art. 6 (1) (b) GDPR', $html, 'the legal basis');
        $this->assertStringContainsString('<p>The processing of your personal data to carry out and complete the prize draw is based on Art. 6 (1) (b) GDPR (performance of a contract or steps prior to entering into a contract).', $html);
        $this->assertStringContainsString('<li>Right to data portability, Art. 20 GDPR</li><li>Right to object to the processing of personal data according to Art. 21 GDPR, insofar as the processing is based on Art. 6 (1) (f) GDPR (legitimate interests)</li>', $html, 'right to object');
        $this->assertStringContainsString('in particular the IP address and the date and time of the access. The processing is based on Art. 6 (1) (f) GDPR. Our legitimate interest is', $html, 'access data of the web server');
        $this->assertStringContainsString('<li>Salutation', $html);
        $this->assertStringContainsString('<li>Confirmation that you have reached the minimum age', $html);
        $this->assertStringContainsString('<li>Your answer to the prize question', $html);
        $this->assertStringContainsString('<p>If the prize is sent by post, the postal address is processed exclusively to deliver the prize. Giving a phone number is voluntary for the winner. If a phone number is given, it is processed on the basis of consent according to Art. 6 (1) (a) GDPR. It is used exclusively for questions about the handover of the prize, to clarify any shipping problems and to coordinate the delivery. The consent can be withdrawn at any time with effect for the future. Not giving the phone number or withdrawing the consent has no influence on the claim to the prize.</p>', $html, 'prizes sent by post');
        $this->assertStringContainsString('you get one reminder', $html, 'the reminder to confirm');
        $this->assertStringContainsString('30 days after the end of participation', $html);
        $this->assertStringContainsString('&quot;Max M.&quot;', $html, 'the publication of the winners');
        $this->assertStringContainsString('<p>If the participant has voluntarily agreed to the publication, only their first name and the first letter of their last name (for example &quot;Max M.&quot;) are published on the page of the prize draw if they win. As a rule, the publication remains visible as long as the page of the prize draw is operated online. However, a winner announcement that has already been published is removed at the request of the winner or after the consent has been withdrawn. The consent can be withdrawn at any time with the link in the emails of the prize draw or by email to the organizer. Without consent, the winner is announced anonymously as &quot;Winner (anonymous)&quot;. The legal basis is the consent, Art. 6 (1) (a) GDPR.</p>', $html, 'the same text as in the terms, with the legal basis');
        $this->assertStringContainsString('or by notifying us of your withdrawal by email. Your participation is thereby ended. The personal data is deleted unless statutory retention obligations or other lawful reasons require further storage.', $html, 'withdrawal and deletion');
        $this->assertStringContainsString('<p>As a rule, the personal data of the participants who were not determined as winners is deleted at the latest 30 days after the end of participation.</p>', $html, 'storage period with the days of the configuration');
        $this->assertStringContainsString('<p>The data of the winners is stored for the duration of the confirmation of the prize and the complete handling of the handover of the prize. After the prize has been delivered successfully,', $html, 'data of the winners');
        $this->assertStringContainsString('handover of the prize. After the prize has been delivered successfully, the personal data that is no longer needed for the handling of the prize is deleted without delay. This does not apply to data that is still required because of statutory retention obligations or for the establishment, exercise or defence of legal claims. This data is only stored to the extent necessary and for the relevant period.</p>', $html, 'deletion after the delivery');
        $this->assertStringContainsString('is deleted at the latest when the winners are drawn.', $html, 'unconfirmed registrations');
        $this->assertStringContainsString('<p>In addition, in case of a win we pass on the name and the postal address of the winner to the commissioned transport company, insofar as this is necessary to deliver the prize.</p>', $html, 'prizes sent by post');
        $this->assertStringContainsString('<h3>2. Recipients and technical service providers</h3><p>To carry out and complete the prize draw we use technical service providers. These include in particular:</p><ul><li>Hosting providers: for operating and providing the page of the prize draw.</li><li>Storage and database service providers: for storing and managing the data of the participants.</li><li>Email service providers: for sending confirmations of participation, notifications of winners and other messages about the prize draw.</li></ul><p>These service providers only get access to personal data insofar as this is necessary to provide their respective services. Insofar as they act as processors, they process the data exclusively on our behalf and according to our instructions in accordance with Art. 28 GDPR.</p><p>In addition', $html, 'recipients: technical service providers');
        $this->assertStringContainsString('necessary to deliver the prize.</p><p>Personal data is only passed on to other recipients if there is a legal obligation to do so or another legal basis under data protection law.</p><p>Processing of personal data outside the European Union', $html);
        $this->assertStringContainsString('<h3>3. Storage period</h3>', $html);
        $this->assertStringContainsString('for the relevant period.</p><p>If winners have agreed to the publication of their first name and the first letter of their last name, this winner announcement remains visible on the page of the prize draw as a rule as long as the page is operated online. The publication takes place exclusively on the basis of the consent given and independently of the storage of the other personal data. The consent can be withdrawn at any time. After a withdrawal, the winner announcement is removed.</p>', $html, 'the published names stay');
        $this->assertStringContainsString('<h3>4. Your rights</h3>', $html);
        $this->assertSame(1, substr_count($html, 'transport company'), 'the transport company only once');
        $this->assertStringContainsString('supervisory authority, Art. 77 GDPR', $html, 'the rights with the articles');
        $this->assertStringContainsString('transport company', $html, 'the address is passed on to send the prize');
        $this->assertStringContainsString('Art. 6 (1) (a) GDPR', $html, 'publication of the winners with the consent of the terms');
        $this->assertDoesNotMatchRegularExpression('/\{[a-z]+\}/', $html, 'every placeholder is replaced');
    }

    public function testSentencesThatDoNotApplyAreLeftOut(): void
    {
        $module = $this->module();
        $module->set('askGender', 0);
        $module->set('reminderAfterHours', 0);
        $module->set('deleteAfterDays', 0);
        $course = new Page(['fpd_prize_from' => 1, 'fpd_prize_description' => 'Kochkurs', 'fpd_prize_noshipping' => 1]);
        $html = $this->render($module, $this->draw(['fpd_prizes' => [$course]]));
        foreach (['Salutation', 'minimum age', 'prize question', 'postal address', 'transport company', 'reminder'] as $text) {
            $this->assertStringNotContainsString($text, $html, $text);
        }
        $this->assertStringContainsString('<p>Giving a phone number is voluntary for the winner. If a phone number is given, it is processed on the basis of consent according to Art. 6 (1) (a) GDPR. It is used exclusively for questions about the handover of the prize and to coordinate the handover. The consent can be withdrawn at any time with effect for the future. Not giving the phone number or withdrawing the consent has no influence on the claim to the prize.</p>', $html, 'no shipping: only the phone number');
        $this->assertStringContainsString('after the prize draw has been completed', $html, 'without automatic deletion');
        $this->assertStringNotContainsString('<li></li>', $html);
        $this->assertStringNotContainsString('<p></p>', $html);

        $html = $this->render($module, $this->draw(['fpd_claim_days' => 0]));
        $this->assertStringNotContainsString('phone number', $html, 'winners do not confirm the prize: no phone number');
    }

    public function testFactsOfOneDraw(): void
    {
        $facts = $this->module()->getPrivacyFacts($this->draw(['fpd_min_age' => 16]));
        $this->assertSame(['age' => true, 'question' => false, 'claims' => true, 'shipping' => true, 'ownshipping' => true, 'partners' => [], 'extra' => []], $facts);
    }

    /** Prizes sent directly by a partner company: the company is named as recipient of the address */
    public function testPartnerCompanyIsNamedAsRecipient(): void
    {
        $module = $this->module();
        $module->set('partnerCompanies', [['id' => 1, 'name' => 'Muster GmbH', 'address' => "Hauptstraße 1\r\n\n4020 Linz", 'email' => ''],
            ['id' => 2, 'name' => 'Verlag Beispiel', 'address' => '', 'email' => '']]);
        $bike = new Page(['fpd_prize_from' => 1, 'fpd_prize_description' => 'Fahrrad']);
        $partner = new Page(['fpd_prize_from' => 2, 'fpd_prize_description' => 'Gutschein', 'fpd_prize_bypartner' => 1, 'fpd_prize_partner_ref' => 1]);
        $html = $this->render($module, $this->draw(['fpd_prizes' => [$bike, $partner]]));
        $this->assertStringContainsString('to the commissioned transport company, insofar as this is necessary to deliver the prize. For prizes that are sent directly by a partner company, we pass on the name and the postal address of the winner to this company: Muster GmbH, Hauptstraße 1, 4020 Linz.', $html);

        $html = $this->render($module, $this->draw(['fpd_prizes' => [$partner]]));
        $this->assertStringNotContainsString('transport company', $html, 'only partner prizes: the organizer does not ship anything itself');
        $this->assertStringContainsString('to this company: Muster GmbH', $html);

        $other = new Page(['fpd_prize_from' => 3, 'fpd_prize_description' => 'Buch', 'fpd_prize_bypartner' => 1, 'fpd_prize_partner_ref' => 2]);
        $html = $this->render($module, $this->draw(['fpd_prizes' => [$partner, $other]]));
        $this->assertStringContainsString('to the respective company: Muster GmbH, Hauptstraße 1, 4020 Linz; Verlag Beispiel.', $html);

        $course = new Page(['fpd_prize_from' => 1, 'fpd_prize_description' => 'Kurs', 'fpd_prize_noshipping' => 1, 'fpd_prize_bypartner' => 1, 'fpd_prize_partner_ref' => 1]);
        $html = $this->render($module, $this->draw(['fpd_prizes' => [$course]]));
        $this->assertStringNotContainsString('Muster GmbH', $html, 'a prize without shipping has no partner for the shipping');

        $html = $this->render($module, $this->draw(['fpd_claim_days' => 0, 'fpd_prizes' => [$partner]]));
        $this->assertStringNotContainsString('Muster GmbH', $html, 'without confirmation no postal address is collected');
    }

    /** The competent data protection authority: section at the end, escaped, several lines; nothing without one */
    public function testDataProtectionAuthority(): void
    {
        $module = $this->module();
        $this->assertSame('', $module->getPrivacyPlaceholders($this->draw())['authoritysection'], 'empty: no heading, no lines');
        $this->assertSame('', $module->getPrivacyPlaceholders($this->draw())['authority']);
        $module->set('authority', " Datenschutzbehörde\n<script>alert(1)</script> ");
        $section = $module->getPrivacyPlaceholders($this->draw())['authoritysection'];
        $this->assertStringStartsWith('<h3>Competent data protection authority:</h3><p>Datenschutzbehörde<br>', $section);
        $this->assertStringContainsString('&lt;script&gt;', $section, 'HTML is not executed');
        $this->assertStringNotContainsString('<script>', $section);
        $this->assertStringContainsString('Datenschutzbehörde<br>', $module->getPrivacyPlaceholders($this->draw())['authority']);
    }

    /** The data protection officer: below the contact in the sample text or at the placeholder; nothing without one */
    public function testDataProtectionOfficer(): void
    {
        $module = $this->module();
        $this->assertSame('', $module->getPrivacyPlaceholders($this->draw())['privacyofficersection'], 'empty: no label, no lines');
        $this->assertStringNotContainsString('Data protection officer:', $this->render($module, $this->draw()));
        $module->set('privacyOfficer', " Mag. Daten Schutz\r\n<b>dsb@example.com</b> ");
        $section = "<p><strong>Data protection officer:</strong><br>Mag. Daten Schutz<br>\n&lt;b&gt;dsb@example.com&lt;/b&gt;</p>";
        $this->assertSame($section, $module->getPrivacyPlaceholders($this->draw())['privacyofficersection'], 'escaped, several lines');
        $html = $this->render($module, $this->draw());
        $this->assertStringContainsString($section, $html);
        $this->assertLessThan(strpos($html, '1. Processing'), strpos($html, $section), 'below the contact for data protection requests');
        $module->set('privacyTemplate', '<p>Officer: {privacyofficer}</p><p>Own text</p>');
        $html = $this->render($module, $this->draw());
        $this->assertStringContainsString('<p>Officer: Mag. Daten Schutz<br>', $html);
        $this->assertStringNotContainsString('<strong>Data protection officer:</strong>', $html, 'not twice');
    }

    /**
     * A module 'FrontendForms' for wire('modules')
     * @param array|null $contacts name => text; null: older than 3.2.0, without getPrivacyContact()
     */
    private function setFrontendForms(?array $contacts): void
    {
        $frontendForms = $contacts === null ? new class {} : new class($contacts) {
            public function __construct(private array $contacts) {}
            public function getPrivacyContact(string $name): string { return $this->contacts[$name] ?? ''; }
        };
        $GLOBALS['fpd_test_fuel']['modules'] = new class($frontendForms) {
            public function __construct(private object $frontendForms) {}
            public function get(string $name): ?object { return $name === 'FrontendForms' ? $this->frontendForms : null; }
        };
    }

    /** Name in FrontendForms and own configuration field */
    public static function privacyContacts(): array
    {
        return ['operator' => ['operator', 'organizer'], 'officer' => ['privacyofficer', 'privacyOfficer'], 'authority' => ['authority', 'authority']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privacyContacts')]
    public function testPrivacyContactOwnValueWins(string $name, string $field): void
    {
        $this->setFrontendForms([$name => 'From FrontendForms']);
        $module = $this->module();
        $module->set($field, " Own value\r\nLine 2 ");
        $this->assertSame("Own value\nLine 2", $module->getPrivacyContact($name));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privacyContacts')]
    public function testPrivacyContactFromFrontendForms(string $name, string $field): void
    {
        $this->setFrontendForms([$name => 'From FrontendForms']);
        $module = $this->module();
        $this->assertSame('From FrontendForms', $module->getPrivacyContact($name), 'no own value');
        $module->set($field, " \r\n ");
        $this->assertSame('From FrontendForms', $module->getPrivacyContact($name), 'only spaces are no value');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privacyContacts')]
    public function testPrivacyContactBothEmpty(string $name, string $field): void
    {
        $this->setFrontendForms([]);
        $module = $this->module();
        $module->set($field, '');
        $this->assertSame('', $module->getPrivacyContact($name));
        $this->assertSame('', $module->getPrivacyContact('unknown'));
        $html = $this->render($module, $this->draw());
        $this->assertStringNotContainsString('Data protection officer:', $html, 'no empty heading');
        $this->assertStringNotContainsString('Competent data protection authority:', $html, 'no empty heading');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privacyContacts')]
    public function testPrivacyContactWithOlderFrontendForms(string $name, string $field): void
    {
        $this->setFrontendForms(null);
        $module = $this->module();
        $this->assertSame('', $module->getPrivacyContact($name));
        $module->set($field, 'Own value');
        $this->assertSame('Own value', $module->getPrivacyContact($name));
    }

    /** Own value in the language of the user, then of the default language, only then FrontendForms */
    public function testPrivacyContactLanguages(): void
    {
        $this->setFrontendForms(['authority' => 'From FrontendForms']);
        $GLOBALS['fpd_test_fuel']['languages'] = new \stdClass();
        $GLOBALS['fpd_test_fuel']['user'] = (object)['language' => new class {
            public int $id = 1022;
            public function isDefault(): bool { return false; }
        }];
        $module = $this->module();
        $module->set('authority', 'Default language');
        $module->set('authority__1022', 'Language of the user');
        $this->assertSame('Language of the user', $module->getPrivacyContact('authority'));
        $module->set('authority__1022', ' ');
        $this->assertSame('Default language', $module->getPrivacyContact('authority'));
        $module->set('authority', '');
        $this->assertSame('From FrontendForms', $module->getPrivacyContact('authority'));
    }

    /** The values of FrontendForms in the notice and the terms: escaped, line breaks kept; plain text in the email */
    public function testPrivacyContactIsEscaped(): void
    {
        $text = "A & B <script>alert(1)</script>\n\"Ring\" 1";
        $escaped = "A &amp; B &lt;script&gt;alert(1)&lt;/script&gt;<br>\n&quot;Ring&quot; 1";
        $this->setFrontendForms(['operator' => $text, 'privacyofficer' => $text, 'authority' => $text]);
        $module = $this->module();
        $placeholders = $module->getPrivacyPlaceholders($this->draw());
        foreach (['organizer', 'privacyofficer', 'authority'] as $name) {
            $this->assertSame($escaped, $placeholders[$name], $name);
        }
        $this->assertStringContainsString('<br>' . $escaped . '</p>', $module->renderPrivacyOfficerSection($this->draw(['fpd_organizer' => 'Sponsor'])));
        $this->assertStringContainsString('<p>' . $escaped . '</p>', $placeholders['authoritysection']);
        $this->assertStringNotContainsString('<script>', $this->render($module, $this->draw()));
        $module->set('organizer', 'Verein Beispiel');
        $this->assertStringEndsWith("\nData protection officer:\n" . $text, $module->getPrivacyMailTexts()[1], 'text email: unchanged');
    }

    /** The organizer is also the data protection officer: the same contact is not shown twice */
    public function testOfficerWithTheSameContactIsNotShownTwice(): void
    {
        $organizer = "Max Muster\nHauptstraße 5\n4020 Linz\n\nmax@example.com\nTel.: (+43) 123 / 456";
        $this->setFrontendForms(['operator' => $organizer, 'privacyofficer' => "Max Muster\nHauptstraße 5\n4020 Linz\nÖsterreich\n\nmax@example.com\nTel.: (+43) 123 / 456"]);
        $module = $this->module();
        $html = $this->render($module, $this->draw());
        $this->assertStringNotContainsString('Data protection officer:', $html);
        $this->assertSame(1, substr_count($html, 'Hauptstraße 5'), 'only once');

        $html = $this->render($module, $this->draw(['fpd_organizer' => 'Sponsor GmbH']));
        $this->assertStringContainsString('Data protection officer:', $html, 'another organizer of this draw');

        $module->set('privacyTemplate', '<p>Own text</p>');
        $this->assertStringContainsString('Max Muster', $module->renderPrivacyOfficerSection(), 'the own text does not show the organizer');
        $module->set('privacyTemplate', '');

        foreach (["$organizer\ndsb@example.com", "$organizer\nz. H. Erika Beispiel", "Erika Muster\nHauptstraße 5\n4020 Linz", "Max Muster\nHauptstraße 5\n4020 Linz\nTel.: 999"] as $officer) {
            $module->set('privacyOfficer', $officer);
            $this->assertStringContainsString('Data protection officer:', $this->render($module, $this->draw()), $officer);
        }
    }

    /** Language => [heading of the officer, greeting at the end of the text] */
    public static function mailLanguages(): array
    {
        return ['English' => ['en', 'Data protection officer:', 'Kind regards'], 'German' => ['de', 'Datenschutzbeauftragter:', 'Mit freundlichen Grüßen']];
    }

    /** Language => [label, sentence with an email address, sentence without one] */
    public static function dataRequestSentences(): array
    {
        return [
            'English' => ['en', 'Data access or deletion:', 'Simply send an email to the address given above.', 'Simply contact the address given above.'],
            'German' => ['de', 'Datenauskunft oder Löschung:', 'Schreiben Sie dafür einfach eine E-Mail an die oben genannte Adresse.', 'Wenden Sie sich dafür einfach an die oben genannte Adresse.'],
        ];
    }

    /** Sentence below the rights: by email, without an email address of the organizer only the address, otherwise nothing */
    #[\PHPUnit\Framework\Attributes\DataProvider('dataRequestSentences')]
    public function testDataRequestSentence(string $language, string $label, string $byEmail, string $byAddress): void
    {
        $this->setFrontendForms([]);
        $module = $this->translatedModule($language);
        $end = fn(string $sentence): string => "</ul><p><strong>$label</strong> $sentence</p>";
        $module->set('organizer', "Verein Beispiel\nHauptstraße 1, 4020 Linz\nE-Mail: verein@example.com");
        $this->assertStringEndsWith($end($byEmail), $this->render($module, $this->draw()), 'below the rights');
        $module->set('organizer', "Verein Beispiel\nHauptstraße 1, 4020 Linz");
        $this->assertStringEndsWith($end($byAddress), $this->render($module, $this->draw()));
        $this->assertStringEndsWith($end($byEmail), $this->render($module, $this->draw(['fpd_organizer' => "Sponsor\nsponsor@example.com"])), 'organizer of the draw');

        $module->set('organizer', '');
        $html = $this->render($module, $this->draw());
        $this->assertStringNotContainsString($label, $html, 'only the sender name: no sentence');
        $this->assertStringEndsWith('</li></ul>', $html, 'no empty paragraph');
        $this->setFrontendForms(['operator' => "Betreiber\nbetreiber@example.com"]);
        $this->assertStringEndsWith($end($byEmail), $this->render($module, $this->draw()), 'operator of FrontendForms');

        $module->set('privacyTemplate', '<p>Own text</p>');
        $this->assertSame('<p>Own text</p>', $this->render($module, $this->draw()), 'an own text stays unchanged');
        $module->set('privacyTemplate', '<p>{datarequestrule}</p>');
        $this->assertSame("<p><strong>$label</strong> $byEmail</p>", $this->render($module, $this->draw()), 'placeholder in an own text');
    }

    /** The module with the English texts or the German translations of the language file */
    private function translatedModule(string $language): FrontendPrizeDraw
    {
        $module = new class extends FrontendPrizeDraw {
            public array $translations = [];
            public function _($text) { return $this->translations[md5($text)]['text'] ?? $text; }
        };
        if ($language === 'de') {
            $file = dirname(__DIR__, 2) . '/RockLanguage/DE/site--modules--frontendprizedraw--frontendprizedraw-module.json';
            $module->translations = json_decode((string)file_get_contents($file), true)['translations'];
        }
        $module->set('senderName', 'Beispiel GmbH');
        return $module;
    }

    /** End of the email to a data protection request: officer with heading, otherwise only the organizer, otherwise nothing */
    #[\PHPUnit\Framework\Attributes\DataProvider('mailLanguages')]
    public function testEndOfThePrivacyMail(string $language, string $heading, string $greeting): void
    {
        $module = $this->translatedModule($language);
        $end = function () use ($module, $greeting): string {
            $body = $module->getPrivacyMailTexts()[1];
            $this->assertStringContainsString("\n\n" . $greeting, $body);
            return substr($body, strrpos($body, $greeting) + strlen($greeting));
        };
        foreach (['own values' => true, 'values of FrontendForms' => false] as $label => $own) {
            $set = function (string $organizer, string $officer) use ($module, $own): void {
                $this->setFrontendForms($own ? [] : ['operator' => $organizer, 'privacyofficer' => $officer]);
                $module->set('organizer', $own ? $organizer : " \r\n ");
                $module->set('privacyOfficer', $own ? $officer : ' ');
            };
            $set("Verein\nLinz", "Mag. Schutz\ndsb@example.com");
            $this->assertSame("\n\n$heading\nMag. Schutz\ndsb@example.com", $end(), "$label: officer");
            $set("Verein\nLinz", '');
            $this->assertSame("\n\nVerein\nLinz", $end(), "$label: only the organizer, no heading");
            $set("Verein\nLinz", "Verein\n\nlinz\nÖsterreich");
            $this->assertSame("\n\nVerein\nLinz", $end(), "$label: the same contact, only the organizer");
            $set("Verein\nLinz", "Verein\nLinz\ndsb@example.com");
            $this->assertSame("\n\n$heading\nVerein\nLinz\ndsb@example.com", $end(), "$label: another email address, officer");
            $set('', '');
            $this->assertSame('', $end(), "$label: nothing, no empty lines");
        }
    }

    /** The organizer of the draw wins, the sender name is only used without any other value */
    public function testOrganizerOrder(): void
    {
        $this->setFrontendForms(['operator' => 'From FrontendForms']);
        $module = $this->module();
        $this->assertSame('From FrontendForms', $module->getOrganizer($this->draw()));
        $this->assertSame('Sponsor', $module->getOrganizer($this->draw(['fpd_organizer' => 'Sponsor'])));
        $this->setFrontendForms([]);
        $this->assertSame('Beispiel GmbH', $module->getOrganizer($this->draw()), 'sender name');
    }

    /** Required data, processing outside the EU and the data of the web server */
    public function testRequiredDataEuAndWebServer(): void
    {
        $module = $this->module();
        $html = $this->render($module, $this->draw());
        $this->assertStringContainsString('<p>Providing the data marked as required is necessary for participation in the prize draw. Without it, participation is not possible.</p>', $html);
        $this->assertStringContainsString('<p>The consent to the publication of the first name and the initial of the last name in case of a win, on the other hand, is voluntary.', $html);
        $this->assertStringContainsString('listed anonymously on the page of the prize draw as &quot;Winner (anonymous)&quot;.</p>', $html);
        $this->assertStringContainsString('in particular the IP address and the date and time of the access. The processing is based on Art. 6 (1) (f) GDPR.', $html);
        $this->assertStringNotContainsString('exclusively within the EU', $html, 'no EU sentence any more');
        $this->assertStringContainsString('<p>Processing of personal data outside the European Union cannot be ruled out for all technical services used. If such processing takes place, it is carried out in compliance with the requirements of Art. 44 et seq. GDPR.</p>', $html, 'always the sentence about third countries');
        $module->set('privacyEuOnly', 1);
        $this->assertStringNotContainsString('exclusively within the EU', $this->render($module, $this->draw()), 'a saved value of the removed checkbox has no effect');
        $this->assertSame(1, substr_count($html, 'These service providers only get access'), 'the service providers are mentioned once');
    }

    /** Server logs: general sentence, or the days of the hoster; records of consents */
    public function testServerLogsAndConsentRecords(): void
    {
        $module = $this->module();
        $html = $this->render($module, $this->draw());
        $this->assertStringContainsString('<p>Technical access data and server logs, in particular IP addresses and the date and time of the accesses, are only stored as long as this is necessary for the technical and security purposes mentioned. Longer storage only takes place if', $html, 'without days');
        $this->assertStringContainsString('<p>Records of consents given or withdrawn are only kept as long as this is necessary to document the consent, to protect legitimate interests or', $html);
        $this->assertLessThan(strpos($html, 'Technical access data'), strpos($html, 'You can end your participation'), 'at the end of the storage period');
        $module->set('serverLogDays', 14);
        $html = $this->render($module, $this->draw());
        $this->assertStringContainsString('<p>Technical access data and server logs, in particular IP addresses and the date and time of the accesses, are deleted as a rule at the latest 14 days after they were collected. Longer storage only takes place if this is necessary in an individual case to investigate or document a specific security incident or misuse, or if there are statutory retention obligations.</p>', $html);
        $this->assertStringNotContainsString('only stored as long as', $html);
    }

    public function testOwnText(): void
    {
        $module = $this->module();
        $module->set('privacyTemplate', '<p>Verantwortlich: {organizer}, Löschung nach {deletiondays} Tagen</p><ul><li>{birthdateitem}</li></ul>');
        $module->set('deleteAfterDays', 60);
        $this->assertSame('<p>Verantwortlich: Beispiel GmbH, Löschung nach 60 Tagen</p>', $this->render($module, $this->draw()));
        $this->assertStringContainsString('<li>Confirmation that you have reached the minimum age', $this->render($module, $this->draw(['fpd_min_age' => 18])), 'the old name {birthdateitem} still works');
        $module->set('privacyTemplate', '<p>&nbsp;</p>');
        $this->assertSame($module->getSamplePrivacyTemplate(), $module->getPrivacyTemplate(), 'an empty editor: the sample text');
    }
}
