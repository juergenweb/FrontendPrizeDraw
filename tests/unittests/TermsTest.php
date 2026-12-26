<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use FrontendPrizeDraw\Rules;
use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;

/**
 * Sample terms of participation: template with placeholders, filled with the values of a draw
 */
final class TermsTest extends TestCase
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
        $prize = new Page(['fpd_prize_from' => 1, 'fpd_prize_to' => null, 'fpd_prize_description' => '<p>Ein <b>Fahrrad</b></p>']);
        return new Page($values + [
            'title' => 'Sommer & Sonne',
            'fpd_start' => strtotime('2026-06-01 10:00'),
            'fpd_end' => strtotime('2026-06-30 18:00'),
            'fpd_prizes' => [$prize],
        ]);
    }

    private function render(FrontendPrizeDraw $module, Page $draw): string
    {
        // the same as renderTerms() without the lookup of the draw
        $html = Rules::replacePlaceholders($module->getTermsTemplate(), $module->getTermsPlaceholders($draw));
        return (string)preg_replace('#<p>\s*</p>#', '', $html);
    }

    public function testSampleTextWithTheValuesOfTheDraw(): void
    {
        $module = $this->module();
        $module->set('deleteAfterDays', 0);
        $html = $this->render($module, $this->draw());
        $this->assertStringContainsString('&quot;Sommer &amp; Sonne&quot;', $html, 'the title, escaped');
        $this->assertStringContainsString('Beispiel GmbH', $html, 'without an organizer: the sender name');
        $this->assertStringContainsString('is:<br>Beispiel GmbH</p>', $html, 'the organizer in the next line');
        $module->set('organizer', "Verein\nGasse 2");
        $this->assertStringContainsString('Verein<br>', $this->render($module, $this->draw()), 'the organizer of the configuration');
        $this->assertStringContainsString('Sponsor AG<br>', $this->render($module, $this->draw(['fpd_organizer' => "Sponsor AG\nPlatz 3"])), 'the own organizer of the draw');
        $module->set('organizer', '');
        $this->assertStringContainsString('The prize draw runs from 01.06.2026, 10:00 up to and including 30.06.2026, 18:00. Every', $html, 'without a time zone: no brackets');
        $module->set('termsTimezone', 'Austrian local time');
        $this->assertStringContainsString('up to and including 30.06.2026, 18:00 (Austrian local time).', $this->render($module, $this->draw()), 'the time zone in brackets');
        $module->set('termsTimezone', '');
        $module->set('showTimezone', 1);
        $this->assertStringNotContainsString(date('T', strtotime('2026-06-30 18:00')), $this->render($module, $this->draw()), 'no abbreviation of the time zone in the terms');
        $module->set('showTimezone', 0);
        $this->assertStringContainsString('<li>Ein Fahrrad</li>', $html, 'only one prize: as text, without "1. prize"');
        $this->assertStringContainsString('within 14 days', $html, 'the default deadline to confirm the prize');
        $this->assertStringContainsString('admin@beispiel.at', $html, 'contact: the sender address');
        $this->assertStringContainsString('after the prize draw has been completed', $module->getTermsPlaceholders($this->draw())['deletionrule'], 'without automatic deletion (placeholder for own texts)');
        $this->assertStringContainsString('is described in the data protection notice for the prize draw.</p>', $html, 'data protection: only the reference');
        $this->assertStringNotContainsString('not passed on to third parties', $html);
        $this->assertStringNotContainsString('<a href', $module->privacyRule(), 'no page with the privacy policy: no link');
        $this->assertStringContainsString('must be true', $html, 'the details must be true');
        $this->assertStringContainsString('official photo ID', $html, 'proof of the age');
        $this->assertStringContainsString('<p>Natural persons are eligible to participate. ', $html, 'no minimum age, no country: only natural persons');
        $this->assertStringNotContainsString('reached the age', $html, 'no minimum age');
        $this->assertStringNotContainsString('prize question', $html, 'no question: no sentence');
        $this->assertDoesNotMatchRegularExpression('/\{[a-z]+\}/', $html, 'every placeholder is replaced');
        $this->assertStringNotContainsString('<p></p>', $html);
        $this->assertStringNotContainsString('<p> </p>', $html, 'empty paragraphs of rules that do not apply are removed');
    }

    public function testRulesThatApplyToTheDraw(): void
    {
        $module = $this->module();
        $module->set('deleteAfterDays', 30);
        $module->set('trackShipping', 1);
        $module->set('organizer', "Verein Beispiel\nHauptstraße 1, 4020 Linz");
        $module->set('returnEmail', 'gewinnspiel@beispiel.at');
        $html = $this->render($module, $this->draw(['fpd_min_age' => 18, 'fpd_question' => 'Hauptstadt?', 'fpd_claim_days' => 7]));
        $this->assertStringContainsString('Natural persons who have reached the age of 18 at the time of participation and confirm this when taking part are eligible to participate.', $html);
        $this->assertStringContainsString('answer the prize question correctly', $html);
        $this->assertStringContainsString('within 7 days', $html);
        $deletion = $module->getTermsPlaceholders($this->draw())['deletionrule'];
        $this->assertStringContainsString('30 days after the end', $deletion);
        $this->assertStringContainsString('kept until their prize has been sent', $deletion, 'the deletion waits for the shipping');
        $module->set('trackShipping', 0); // default
        $off = $module->getTermsPlaceholders($this->draw(['fpd_claim_days' => 7]))['deletionrule'];
        $this->assertStringContainsString('30 days after the end of participation.', $off);
        $this->assertStringNotContainsString('kept until their prize has been sent', $off, 'prizes are not marked as sent: no sentence about it');
        $module->set('trackShipping', 1);
        $this->assertStringContainsString('Verein Beispiel<br>' . "\n" . 'Hauptstraße 1, 4020 Linz', $html, 'organizer with line breaks');
        $this->assertStringContainsString('gewinnspiel@beispiel.at', $html, 'contact: the address for returns and questions');

        $html = $this->render($module, $this->draw(['fpd_claim_days' => 0]));
        $this->assertStringNotContainsString('confirm their prize within', $html, 'no confirmation of the prize: no sentence');
    }

    /** Prizes sent directly by a partner company: marked in the list, sentence about the partner, liability sentence only for own shipping */
    public function testPartnerCompany(): void
    {
        $module = $this->module();
        $module->set('partnerCompanies', [['id' => 3, 'name' => 'Muster GmbH', 'address' => 'Hauptstraße 1, 4020 Linz', 'email' => '']]);
        $bike = new Page(['fpd_prize_from' => 1, 'fpd_prize_to' => null, 'fpd_prize_description' => 'Fahrrad']);
        $voucher = new Page(['fpd_prize_from' => 2, 'fpd_prize_to' => null, 'fpd_prize_description' => 'Gutschein', 'fpd_prize_bypartner' => 1, 'fpd_prize_partner_ref' => 3]);
        $html = $this->render($module, $this->draw(['fpd_prizes' => [$bike, $voucher]]));
        $this->assertStringContainsString('Gutschein (shipping by Muster GmbH)</li>', $html, 'marked with the first line');
        $this->assertStringNotContainsString('Fahrrad (shipping by', $html);
        $this->assertStringContainsString('are sent directly to the winner by the partner company named there.', $html);
        $this->assertStringContainsString('commissioned by the organizer', $html, 'the bike is sent by the organizer');

        $html = $this->render($module, $this->draw(['fpd_prizes' => [$voucher]]));
        $this->assertStringNotContainsString('commissioned by the organizer', $html, 'only partner prizes: no own transport company');
        $this->assertStringNotContainsString('<p></p>', $html);

        $html = $this->render($module, $this->draw(['fpd_prizes' => [$bike]]));
        $this->assertStringNotContainsString('partner company', $html, 'without a partner: no sentence');
        $this->assertSame(['Muster GmbH, Hauptstraße 1, 4020 Linz'], $module->getPrizePartners($this->draw(['fpd_prizes' => [$bike, $voucher]])));
    }

    /** The sentence about the confirmation of the prize: postal address only for prizes that are sent by post */
    public function testClaimRuleDependsOnTheShipping(): void
    {
        $module = $this->module();
        $course = new Page(['fpd_prize_from' => 2, 'fpd_prize_to' => null, 'fpd_prize_description' => 'Kochkurs', 'fpd_prize_noshipping' => 1]);
        $bike = new Page(['fpd_prize_from' => 1, 'fpd_prize_to' => null, 'fpd_prize_description' => 'Fahrrad']);
        $all = $this->render($module, $this->draw());
        $this->assertStringContainsString('They have to enter their postal address; a phone number for any questions can be given voluntarily.', $all);
        $this->assertStringContainsString('within 14 days of the delivery of the notification of the prize with the link it contains.', $all);
        $this->assertStringNotContainsString('does not confirm the prize in time', $all);
        $this->assertStringContainsString('a phone number for any questions can be given voluntarily. If the prize is not confirmed within this period, the claim to the prize expires. In this case a substitute winner is determined at random among the other eligible persons.</p>', $all, 'expiry in the same paragraph');
        $this->assertStringContainsString('Participants are themselves responsible for giving a valid and reachable email address.', $all, 'undeliverable notification');
        $this->assertStringContainsString('or because the email system reports it as undeliverable, the organizer may make a further attempt at delivery at its own discretion; there is no obligation to do so. If the notification of the prize remains undeliverable, the organizer may exclude', $all);
        $none = $this->render($module, $this->draw(['fpd_prizes' => [new Page(['fpd_prize_from' => 1, 'fpd_prize_description' => 'Kochkurs', 'fpd_prize_noshipping' => 1])]]));
        $this->assertStringContainsString('They can voluntarily give a phone number for any questions.', $none);
        $this->assertStringNotContainsString('postal address', $none);
        $some = $this->render($module, $this->draw(['fpd_prizes' => [$bike, $course]]));
        $this->assertStringContainsString('For prizes that are sent by post they have to enter their postal address; a phone number for any questions can be given voluntarily.', $some);
    }

    /** Date of the draw, costs and the way the prizes are handed over */
    public function testDrawDateCostsAndDelivery(): void
    {
        $module = $this->module();
        $html = $this->render($module, $this->draw());
        $this->assertStringContainsString('at the latest on 07.07.2026', $html, 'manual draw: at the latest the fallback draw, 7 days after the end');
        $this->assertStringContainsString('shipping of the prize is free of charge', $html);
        $this->assertStringContainsString('travel costs', $html, 'other costs');
        $this->assertStringContainsString('A cash payment, an exchange or a transfer of the prize to other persons is excluded.', $html);
        $this->assertStringContainsString('The shipping of the prize is free of charge for the winner. Further costs', $html, 'no country: without a country');
        $this->assertStringContainsString('unless the description of the prize provides otherwise.', $html);
        $module->set('residenceCountry', 'Österreich');
        $this->assertStringContainsString('The shipping of the prize to an address in Österreich is free of charge', $this->render($module, $this->draw()), 'empty shipping country: the country of residence');
        $module->set('shippingCountry', 'Deutschland');
        $this->assertStringContainsString('to an address in Deutschland is free of charge', $this->render($module, $this->draw()), 'own shipping country');
        $this->assertSame('Deutschland', $module->getTermsPlaceholders($this->draw())['shippingcountry']);
        $course = new Page(['fpd_prize_from' => 1, 'fpd_prize_description' => 'Kochkurs', 'fpd_prize_noshipping' => 1]);
        $noShipping = $this->render($module, $this->draw(['fpd_prizes' => [$course]]));
        $this->assertStringNotContainsString('shipping of the prize', $noShipping, 'no prize is sent: no sentence about the shipping');
        $this->assertStringContainsString('<p>Further costs that may arise', $noShipping);
        $this->assertStringNotContainsString('transport company', $noShipping, 'no prize is sent: no sentences about the transport');
        $this->assertStringContainsString('<p>The prize is sent by a transport company commissioned by the organizer.', $this->render($module, $this->draw()), 'prizes sent by post');
        $this->assertStringContainsString('impair or prevent participation in the prize draw.</p>', $noShipping);
        $this->assertStringContainsString('<p>The organizer reserves the right to cancel, interrupt or adapt the prize draw for an important objective reason, in particular in case of technical problems, attempts at manipulation or other circumstances that endanger its proper and fair execution.</p><p>Changes, interruptions or a cancellation only take place insofar as there is an objective reason for them and they are appropriate and necessary, taking into account the interests of the participants. Where possible, the organizer will choose a solution that is as considerate as possible for the participants.</p><p>The participants are informed in good time and in a suitable manner about essential changes, interruptions or a cancellation of the prize draw.</p>', $noShipping, 'reservation');
        $this->assertStringContainsString('<h3>Prizes to be won</h3>', $noShipping);
        $this->assertStringContainsString('decline their prize with the link in the notification of the prize as long as they have not confirmed it yet. In this case a substitute winner is determined at random among the other eligible persons.', $noShipping);
        $this->assertStringContainsString('informed by email. The draw is carried out automatically with a random generator; every eligible person has the same chance of winning.</p>', $noShipping, 'how the winners are drawn');
        $this->assertStringContainsString('<p>If the participant has voluntarily agreed to the publication, only their first name and the first letter of their last name (for example &quot;Max M.&quot;) are published on the page of the prize draw if they win. As a rule, the publication remains visible as long as the page of the prize draw is operated online. However, a winner announcement that has already been published is removed at the request of the winner or after the consent has been withdrawn. The consent can be withdrawn at any time with the link in the emails of the prize draw or by email to the organizer. Without consent, the winner is announced anonymously as &quot;Winner (anonymous)&quot;.</p>', $noShipping, 'the same text as in the data protection notice');
        $this->assertStringContainsString('or by email to the organizer.', $noShipping, 'withdrawal of the consent also by email');
        $this->assertStringContainsString('injury to life, body or health remains unaffected. Mandatory statutory liability provisions also remain unaffected.</p>', $noShipping);
        $module->set('residenceCountry', '');
        $module->set('shippingCountry', '');
        $this->assertStringContainsString('sent by post to the postal address', $html, 'the way the prizes are handed over');

        $auto = $this->render($module, $this->draw(['fpd_auto_draw' => 1]));
        $this->assertStringContainsString('At the end of participation on 30.06.2026, 18:00 the winners are drawn automatically and at random among all eligible persons who have confirmed their email address, and informed by email.', $auto, 'no prize question: not mentioned');
        $quiz = $this->render($module, $this->draw(['fpd_auto_draw' => 1, 'fpd_question' => 'Hauptstadt?']));
        $this->assertStringContainsString('who have confirmed their email address and answered the prize question correctly, and informed by email.', $quiz, 'with a prize question');
        $this->assertStringContainsString('at the latest on 07.07.2026, the winners are drawn at random among all eligible persons who have confirmed their email address and answered the prize question correctly', $this->render($module, $this->draw(['fpd_question' => 'Hauptstadt?'])), 'manual draw with a prize question');
        $module->set('fallbackDrawAfterDays', 0);
        $this->assertStringContainsString('Shortly after the end of participation', $this->render($module, $this->draw()), 'no fallback draw: no date');

        $module->set('termsTemplate', '<p>Auslosung: {drawdate}</p>');
        $this->assertSame('<p>Auslosung: 30.06.2026, 18:00</p>', $this->render($module, $this->draw(['fpd_auto_draw' => 1])));
        $module->set('termsTemplate', '');

        $course = new Page(['fpd_prize_from' => 2, 'fpd_prize_to' => null, 'fpd_prize_description' => 'Kochkurs', 'fpd_prize_noshipping' => 1]);
        $bike = new Page(['fpd_prize_from' => 1, 'fpd_prize_to' => null, 'fpd_prize_description' => 'Fahrrad']);
        $some = $this->render($module, $this->draw(['fpd_prizes' => [$bike, $course]]));
        $this->assertStringContainsString('<li>2. prize: Kochkurs (without shipping)</li>', $some, 'marked in the list');
        $this->assertStringContainsString('<li>1. prize: Fahrrad</li>', $some);
        $this->assertStringContainsString('Prizes marked &quot;without shipping&quot; are handed over', $some);
        $none = $this->render($module, $this->draw(['fpd_prizes' => [new Page(['fpd_prize_from' => 1, 'fpd_prize_description' => 'Kochkurs', 'fpd_prize_noshipping' => 1])]]));
        $this->assertStringContainsString('are not sent by post', $none);
        $this->assertStringNotContainsString('shipping of the prize is free', $none);
        $this->assertStringNotContainsString('(without shipping)', $none, 'only marked if some prizes are sent');
    }

    /** Country of residence and applicable law from the configuration, the sentences only with a country */
    public function testResidenceAndLaw(): void
    {
        $module = $this->module();
        $html = $this->render($module, $this->draw());
        $this->assertStringNotContainsString('resident in', $html, 'no country of residence: no restriction');
        $this->assertStringContainsString('Recourse to the courts is excluded.', $html);
        $this->assertStringNotContainsString('The law of', $html, 'no country: only the exclusion of legal recourse');
        $this->assertStringContainsString('as well as their relatives living in the same household, are excluded from participation.', $html);
        $this->assertStringContainsString('<p>The organizer may exclude participants who</p><ul><li>take part more than once', $html, 'the reasons as list');
        $this->assertSame(1, substr_count($html, '<li>give false details,</li>'));
        $this->assertStringContainsString('if it has already been handed over, reclaimed within the limits of the law. In this case a substitute winner is determined at random among the other eligible persons.</p>', $html);
        $this->assertStringContainsString('Liability and final provisions', $html);
        $this->assertStringContainsString('<p>Participants can end their participation in the prize draw at any time, either by clicking the link to end the participation in an email about the prize draw or by notifying the organizer of their withdrawal by email.</p><h3>', $html, 'withdrawal: only this sentence');
        $this->assertStringNotContainsString('statutory retention', $html, 'the deletion is in the data protection notice');

        $module->set('residenceCountry', 'Österreich');
        $module->set('lawCountry', 'Österreich');
        $html = $this->render($module, $this->draw());
        $this->assertStringContainsString('Natural persons resident in Österreich are eligible to participate.', $html);
        $this->assertStringContainsString('Natural persons resident in Österreich who have reached the age of 18 at the time of participation and confirm this when taking part are eligible to participate.', $this->render($module, $this->draw(['fpd_min_age' => 18])), 'country and minimum age in one sentence');
        $this->assertSame('Persons resident in Österreich may take part.', $module->getTermsPlaceholders($this->draw())['residencerule'], 'the single sentence stays for own texts');
        $this->assertStringContainsString('Recourse to the courts is excluded. The law of Österreich applies.', $html);
        $values = $module->getTermsPlaceholders($this->draw());
        $this->assertSame('Österreich', $values['residencecountry']);
        $this->assertSame('Österreich', $values['lawcountry']);
        $this->assertArrayHasKey('eligibilityrule', $module->getTermsPlaceholderInfo(), 'in the list of placeholders');
        $this->assertArrayHasKey('lawrule', $module->getTermsPlaceholderInfo());
    }

    /** An end at exactly 0:00 is shown as 23:59 of the day before */
    public function testEndAtMidnight(): void
    {
        $module = $this->module();
        $draw = $this->draw(['fpd_end' => strtotime('2026-12-25 00:00'), 'fpd_auto_draw' => 1]);
        $html = $this->render($module, $draw);
        $this->assertStringContainsString('up to and including 24.12.2026, 23:59', $html);
        $this->assertStringNotContainsString('25.12.2026', $html);
        $this->assertSame('24.12.2026, 23:59', $module->formatTermsEnd(strtotime('2026-12-25 00:00')));
        $this->assertSame('24.12.2026 23:59', $module->formatEnd(strtotime('2026-12-25 00:00')));
        $this->assertSame('30.06.2026 18:00', $module->formatEnd(strtotime('2026-06-30 18:00')));
    }

    public function testOwnText(): void
    {
        $module = $this->module();
        $module->set('termsTemplate', '<p>Veranstalter: {organizer}, Ende: {end}</p><p>{agerule}</p>');
        $html = $this->render($module, $this->draw());
        $this->assertSame('<p>Veranstalter: Beispiel GmbH, Ende: 30.06.2026, 18:00</p>', $html);
        $module->set('termsTemplate', '<p> </p>');
        $this->assertSame($module->getSampleTermsTemplate(), $module->getTermsTemplate(), 'an empty editor: the sample text');
    }

    /** Multi-language sites: the text of the language of the user, empty: the text of the default language */
    public function testOwnTextPerLanguage(): void
    {
        $language = fn(int $id, bool $default) => new class($id, $default) {
            public function __construct(public int $id, private bool $default) {}
            public function isDefault(): bool { return $this->default; }
        };
        $english = $language(1012, false);
        $GLOBALS['fpd_test_fuel']['languages'] = [$language(1010, true), $english];
        $GLOBALS['fpd_test_fuel']['user'] = (object)['language' => $english];
        $module = $this->module();
        $module->set('termsTemplate', '<p>Bedingungen {title}</p>');
        $module->set('termsTemplate__1012', '<p>Terms {title}</p>');
        $module->set('organizer', 'Verein');
        $module->set('organizer__1012', 'Club');
        $this->assertSame('<p>Terms {title}</p>', $module->getTermsTemplate(), 'the language of the user');
        $this->assertSame('Club', $module->getOrganizer());

        $module->set('termsTemplate__1012', '<p></p>');
        $module->set('organizer__1012', '');
        $this->assertSame('<p>Bedingungen {title}</p>', $module->getTermsTemplate(), 'empty: the default language');
        $this->assertSame('Verein', $module->getOrganizer());
        $this->assertSame("Gewinn GmbH\nHauptstraße 1", $module->getOrganizer(new Page(['fpd_organizer' => " Gewinn GmbH\nHauptstraße 1 "])), 'own organizer of the draw');
        $this->assertSame('Verein', $module->getOrganizer(new Page(['fpd_organizer' => ' '])), 'empty field of the draw: the configuration');

        $GLOBALS['fpd_test_fuel']['user'] = (object)['language' => $language(1010, true)];
        $module->set('termsTemplate__1012', '<p>Terms</p>');
        $this->assertSame('<p>Bedingungen {title}</p>', $module->getTermsTemplate(), 'default language: its own value');

        $module->set('termsTemplate', '');
        $this->assertSame($module->getSampleTermsTemplate(), $module->getTermsTemplate(), 'nothing in the default language: the sample text');
    }

    public function testParameterOfTheLink(): void
    {
        $this->assertSame('fpd_terms', FrontendPrizeDraw::TERMS_PARAM);
        $module = $this->module();
        $this->assertFalse($module->hasTermsPage($this->draw()));
        $this->assertTrue($module->hasTermsPage($this->draw(['fpd_terms_page' => new Page(['id' => 5])])));
    }

    public function testDialogAssetsAndHeaders(): void
    {
        $script = FrontendPrizeDraw::termsDialogScript();
        $this->assertStringContainsString('a[data-fpd-terms]', $script, 'opened by the link');
        $this->assertStringContainsString("typeof modal.showModal === 'function'", $script, 'old browsers: the link with the parameter');
        $this->assertStringContainsString('window.UIkit.modal(modal).show()', $script, 'UIkit');
        $this->assertStringContainsString('window.bootstrap.Modal.getOrCreateInstance(modal).show()', $script, 'Bootstrap');
        $this->assertStringContainsString("classList.add('is-active')", $script, 'Bulma: opened by the module');
        $this->assertStringContainsString("'Escape'", $script, 'Bulma: closed with Esc');
        $this->assertStringContainsString('return false; // the link opens the terms', $script, 'framework script missing: the link');
        $this->assertStringContainsString('e.preventDefault()', $script);
        $this->assertStringContainsString('data-fpd-terms-close', $script);
        $this->assertStringNotContainsString('<', $script, 'no HTML in the inline script');
        $styles = FrontendPrizeDraw::termsDialogStyles();
        $this->assertStringContainsString('::backdrop', $styles);
        $this->assertSame(substr_count($styles, '}'), substr_count($styles, ':where('), 'every rule with low specificity');
        $draw = new Page();
        $draw->id = 1234;
        $this->assertSame('fpd-terms-dialog-1234', FrontendPrizeDraw::termsDialogId($draw));
        $headers = FrontendPrizeDraw::personalLinkHeaders();
        $this->assertContains('X-Robots-Tag: noindex', $headers, 'pages with parameters are not indexed');
        $this->assertStringStartsWith('Cache-Control: no-store', $headers[0]);
    }

    public function testFrameworkOfFrontendForms(): void
    {
        $this->assertSame('uikit3', FrontendPrizeDraw::frameworkName('uikit3.json'));
        $this->assertSame('bootstrap5', FrontendPrizeDraw::frameworkName('bootstrap5.json'));
        $this->assertSame('none', FrontendPrizeDraw::frameworkName(''));
        $this->assertSame('uikit3', FrontendPrizeDraw::frameworkName('../../x/uikit3.json'), 'only a file name');
        $this->assertSame('none', FrontendPrizeDraw::frameworkName('../..json'), 'nothing usable');
    }

    /** @return array<string, array{string, string, string}> template, data-fpd-modal, marker of the framework */
    public static function modalTemplates(): array
    {
        return [
            'none' => ['none', 'dialog', '<dialog class="fpd-terms-dialog"'],
            'Pico' => ['pico2', 'dialog', '<article>'],
            'UIkit' => ['uikit3', 'uikit', 'class="uk-modal-dialog"'],
            'Bootstrap' => ['bootstrap5', 'bootstrap', 'class="modal-dialog modal-lg modal-dialog-scrollable"'],
            'Bulma' => ['bulma1', 'bulma', 'class="modal-card"'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('modalTemplates')]
    public function testModalTemplatePerFramework(string $template, string $type, string $marker): void
    {
        $file = dirname(__DIR__, 2) . '/templates/modal/' . $template . '.php';
        $this->assertFileExists($file);
        $html = FrontendPrizeDraw::renderModalTemplate($file, [
            'id' => 'fpd-terms-dialog-7', 'title' => 'Teilnahmebedingungen', 'close' => 'Schlie&szlig;en', 'body' => '<div class="fpd-terms"><p>Text</p></div>',
        ]);
        $this->assertMatchesRegularExpression('/^<[a-z]+ [^>]*id="fpd-terms-dialog-7"[^>]*data-fpd-modal="' . $type . '"/', $html, 'root with id and type for the script');
        $this->assertMatchesRegularExpression('/class="[^"]*\\bfpd-terms-dialog\\b/', $html, 'class for own CSS');
        $this->assertStringContainsString($marker, $html);
        $this->assertStringContainsString('id="fpd-terms-dialog-7-title">Teilnahmebedingungen<', $html);
        $this->assertStringContainsString('aria-labelledby="fpd-terms-dialog-7-title"', $html);
        $this->assertStringContainsString('aria-label="Schlie&szlig;en"', $html);
        $this->assertStringContainsString('<div class="fpd-terms"><p>Text</p></div>', $html);
        if (in_array($type, ['dialog', 'bulma'], true)) {
            $this->assertStringContainsString('data-fpd-terms-close', $html, 'closed by the script of the module');
        }
    }

    public function testUnknownModalTemplate(): void
    {
        $html = FrontendPrizeDraw::renderModalTemplate('/does/not/exist.php', ['id' => 'x', 'title' => 'T', 'close' => 'C', 'body' => 'B']);
        $this->assertStringContainsString('data-fpd-modal="dialog"', $html, 'without template: the dialog of the module');
    }
}
