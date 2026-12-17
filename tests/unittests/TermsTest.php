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
        $this->assertStringContainsString('01.06.2026 10:00', $html);
        $this->assertStringContainsString('30.06.2026 18:00', $html);
        $this->assertStringContainsString('<li>Ein Fahrrad</li>', $html, 'only one prize: as text, without "1. prize"');
        $this->assertStringContainsString('within 14 days', $html, 'the default deadline to confirm the prize');
        $this->assertStringContainsString('admin@beispiel.at', $html, 'contact: the sender address');
        $this->assertStringContainsString('after the prize draw has been completed', $html, 'without automatic deletion');
        $this->assertStringContainsString('must be true', $html, 'the details must be true');
        $this->assertStringContainsString('official photo ID', $html, 'proof of the age');
        $this->assertStringNotContainsString('years old', $html, 'no minimum age: no sentence');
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
        $this->assertStringContainsString('at least 18 years old', $html);
        $this->assertStringContainsString('answer the prize question correctly', $html);
        $this->assertStringContainsString('within 7 days', $html);
        $this->assertStringContainsString('30 days after the end', $html);
        $this->assertStringContainsString('kept until their prize has been sent', $html, 'the deletion waits for the shipping');
        $module->set('trackShipping', 0); // default
        $off = $this->render($module, $this->draw(['fpd_claim_days' => 7]));
        $this->assertStringContainsString('30 days after the end of participation.', $off);
        $this->assertStringNotContainsString('kept until their prize has been sent', $off, 'prizes are not marked as sent: no sentence about it');
        $module->set('trackShipping', 1);
        $this->assertStringContainsString('Verein Beispiel<br>' . "\n" . 'Hauptstraße 1, 4020 Linz', $html, 'organizer with line breaks');
        $this->assertStringContainsString('gewinnspiel@beispiel.at', $html, 'contact: the address for returns and questions');

        $html = $this->render($module, $this->draw(['fpd_claim_days' => 0]));
        $this->assertStringNotContainsString('confirm their prize within', $html, 'no confirmation of the prize: no sentence');
    }

    /** The sentence about the confirmation of the prize: postal address only for prizes that are sent by post */
    public function testClaimRuleDependsOnTheShipping(): void
    {
        $module = $this->module();
        $course = new Page(['fpd_prize_from' => 2, 'fpd_prize_to' => null, 'fpd_prize_description' => 'Kochkurs', 'fpd_prize_noshipping' => 1]);
        $bike = new Page(['fpd_prize_from' => 1, 'fpd_prize_to' => null, 'fpd_prize_description' => 'Fahrrad']);
        $all = $this->render($module, $this->draw());
        $this->assertStringContainsString('and enter their postal address.', $all);
        $none = $this->render($module, $this->draw(['fpd_prizes' => [new Page(['fpd_prize_from' => 1, 'fpd_prize_description' => 'Kochkurs', 'fpd_prize_noshipping' => 1])]]));
        $this->assertStringContainsString('and enter a phone number for questions.', $none);
        $this->assertStringNotContainsString('postal address', $none);
        $some = $this->render($module, $this->draw(['fpd_prizes' => [$bike, $course]]));
        $this->assertStringContainsString('for prizes that are sent by post also their postal address', $some);
    }

    /** Date of the draw, costs and the way the prizes are handed over */
    public function testDrawDateCostsAndDelivery(): void
    {
        $module = $this->module();
        $html = $this->render($module, $this->draw());
        $this->assertStringContainsString('at the latest on 07.07.2026', $html, 'manual draw: at the latest the fallback draw, 7 days after the end');
        $this->assertStringContainsString('shipping of the prizes is free of charge', $html);
        $this->assertStringContainsString('travel costs', $html, 'other costs');
        $this->assertStringContainsString('sent by post to the postal address', $html, 'the way the prizes are handed over');

        $auto = $this->render($module, $this->draw(['fpd_auto_draw' => 1]));
        $this->assertStringContainsString('drawn automatically at the end of participation on 30.06.2026 18:00', $auto);
        $module->set('fallbackDrawAfterDays', 0);
        $this->assertStringContainsString('shortly after the end of participation', $this->render($module, $this->draw()), 'no fallback draw: no date');

        $module->set('termsTemplate', '<p>Auslosung: {drawdate}</p>');
        $this->assertSame('<p>Auslosung: 30.06.2026 18:00</p>', $this->render($module, $this->draw(['fpd_auto_draw' => 1])));
        $module->set('termsTemplate', '');

        $course = new Page(['fpd_prize_from' => 2, 'fpd_prize_to' => null, 'fpd_prize_description' => 'Kochkurs', 'fpd_prize_noshipping' => 1]);
        $bike = new Page(['fpd_prize_from' => 1, 'fpd_prize_to' => null, 'fpd_prize_description' => 'Fahrrad']);
        $some = $this->render($module, $this->draw(['fpd_prizes' => [$bike, $course]]));
        $this->assertStringContainsString('<li>2. prize: Kochkurs (without shipping)</li>', $some, 'marked in the list');
        $this->assertStringContainsString('<li>1. prize: Fahrrad</li>', $some);
        $this->assertStringContainsString('Prizes marked &quot;without shipping&quot; are handed over', $some);
        $none = $this->render($module, $this->draw(['fpd_prizes' => [new Page(['fpd_prize_from' => 1, 'fpd_prize_description' => 'Kochkurs', 'fpd_prize_noshipping' => 1])]]));
        $this->assertStringContainsString('are not sent by post', $none);
        $this->assertStringNotContainsString('shipping of the prizes is free', $none);
        $this->assertStringNotContainsString('(without shipping)', $none, 'only marked if some prizes are sent');
    }

    public function testOwnText(): void
    {
        $module = $this->module();
        $module->set('termsTemplate', '<p>Veranstalter: {organizer}, Ende: {end}</p><p>{agerule}</p>');
        $html = $this->render($module, $this->draw());
        $this->assertSame('<p>Veranstalter: Beispiel GmbH, Ende: 30.06.2026 18:00</p>', $html);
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
