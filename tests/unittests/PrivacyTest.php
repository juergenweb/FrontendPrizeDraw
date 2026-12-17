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
        $this->assertStringContainsString('gewinnspiel@beispiel.at', $html);
        $this->assertStringContainsString('Art. 6 (1) (b) GDPR', $html, 'the legal basis');
        $this->assertStringContainsString('<li>Salutation', $html);
        $this->assertStringContainsString('<li>Date of birth', $html);
        $this->assertStringContainsString('<li>Your answer to the prize question', $html);
        $this->assertStringContainsString('postal address', $html, 'prizes sent by post');
        $this->assertStringContainsString('you get one reminder', $html, 'the reminder to confirm');
        $this->assertStringContainsString('30 days after the end of participation', $html);
        $this->assertStringContainsString('&quot;Max M.&quot;', $html, 'the publication of the winners');
        $this->assertStringContainsString('withdraw your participation at any time', $html);
        $this->assertStringContainsString('supervisory authority, Art. 77 GDPR', $html, 'the rights with the articles');
        $this->assertStringContainsString('shipping company', $html, 'the address is passed on to send the prize');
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
        foreach (['Salutation', 'Date of birth', 'prize question', 'postal address', 'reminder'] as $text) {
            $this->assertStringNotContainsString($text, $html, $text);
        }
        $this->assertStringContainsString('phone number for questions', $html, 'no shipping: only the phone number');
        $this->assertStringContainsString('after the prize draw has been completed', $html, 'without automatic deletion');
        $this->assertStringNotContainsString('<li></li>', $html);
        $this->assertStringNotContainsString('<p></p>', $html);

        $html = $this->render($module, $this->draw(['fpd_claim_days' => 0]));
        $this->assertStringNotContainsString('To hand over the prize', $html, 'winners do not confirm the prize: no phone number');
    }

    public function testFactsOfOneDraw(): void
    {
        $facts = $this->module()->getPrivacyFacts($this->draw(['fpd_min_age' => 16]));
        $this->assertSame(['birthdate' => true, 'question' => false, 'claims' => true, 'shipping' => true], $facts);
    }

    public function testOwnText(): void
    {
        $module = $this->module();
        $module->set('privacyTemplate', '<p>Verantwortlich: {organizer}, Löschung nach {deletiondays} Tagen</p><ul><li>{birthdateitem}</li></ul>');
        $module->set('deleteAfterDays', 60);
        $this->assertSame('<p>Verantwortlich: Beispiel GmbH, Löschung nach 60 Tagen</p>', $this->render($module, $this->draw()));
        $module->set('privacyTemplate', '<p>&nbsp;</p>');
        $this->assertSame($module->getSamplePrivacyTemplate(), $module->getPrivacyTemplate(), 'an empty editor: the sample text');
    }
}
