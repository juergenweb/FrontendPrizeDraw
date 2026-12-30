<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use FrontendPrizeDraw\ParticipantRepository;
use FrontendPrizeDraw\Rules;
use PHPUnit\Framework\TestCase;
use ProcessWire\HookEvent;

/**
 * Taking part: the form of render(), saving a participant, the confirmation email and the confirmation link.
 * No email is really sent: WireMail::send() is replaced and the mails are collected in $this->mails.
 */
final class ParticipationTest extends TestCase
{
    use SeedsDraw;

    /** @var \ProcessWire\WireMail[] */
    private array $mails = [];
    private string $hookId = '';

    protected function setUp(): void
    {
        $this->mails = [];
        $this->hookId = $this->api()->addHookBefore('WireMail::send', function (HookEvent $event) {
            $event->replace = true;
            $event->return = 1;
            $this->mails[] = $event->object;
        });
    }

    protected function tearDown(): void
    {
        $this->api()->removeHook($this->hookId);
        $get = $this->api('input')->get;
        $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::CONFIRM_PARAM);
        $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM);
        $this->removeSeeds();
    }

    private function row(int $drawId, string $email): array|false
    {
        $query = $this->api('database')->prepare('SELECT * FROM `' . ParticipantRepository::TABLE . '` WHERE draw_id = :draw AND email = :email');
        $query->execute([':draw' => $drawId, ':email' => $email]);
        return $query->fetch(\PDO::FETCH_ASSOC);
    }

    // ------------------------------------------------------------------ the form

    public function testFormOfARunningDraw(): void
    {
        $draw = $this->createDraw();
        $html = $this->module()->render($draw);
        $this->assertStringStartsWith('<div class="fpd-prizedraw fpd-prizedraw--running" id="' . $this->module()->getWrapperId($draw) . '">', $html, 'wrapper');
        $prefix = 'fpd-' . $draw->id . '-';
        foreach (['gender', 'firstname', 'lastname', 'email', 'terms', 'privacy'] as $name) {
            $this->assertStringContainsString('name="' . $prefix . $name . '"', $html, $name);
        }
        // the predefined fields of FrontendForms: salutation as a select before the name, email as type email
        $this->assertMatchesRegularExpression('/<select[^>]+name="' . $prefix . 'gender"/', $html, 'salutation is a select');
        $this->assertLessThan(strpos($html, 'name="' . $prefix . 'firstname"'), strpos($html, 'name="' . $prefix . 'gender"'), 'salutation first');
        $this->assertMatchesRegularExpression('/<input[^>]+type="email"[^>]+name="' . $prefix . 'email"|<input[^>]+name="' . $prefix . 'email"[^>]+type="email"/', $html, 'email input');
        $this->assertStringNotContainsString('name="' . $prefix . 'age"', $html, 'no minimum age, no checkbox');
        foreach (['firstname' => 'given-name', 'lastname' => 'family-name', 'email' => 'email'] as $name => $token) {
            $this->assertMatchesRegularExpression('/<input[^>]+name="' . $prefix . $name . '"[^>]*autocomplete="' . $token . '"/', $html, 'autofill: ' . $name);
        }
        $this->assertStringNotContainsString($prefix . 'answer', $html, 'no question');
        $this->assertMatchesRegularExpression('/<input[^>]+name="' . $prefix . 'publish"/', $html, 'optional consent to the publication of the name');
        $this->assertDoesNotMatchRegularExpression('/<input[^>]+name="' . $prefix . 'publish"[^>]+required/', $html, 'not required');
        $this->assertStringContainsString('class="fpd-countdown" data-end="' . date('c', (int)$draw->getUnformatted('fpd_end')) . '"', $html, 'countdown');
        $this->assertStringContainsString('<div class="fpd-form" id="fpd-form-' . $draw->id . '">', $html, 'the form the countdown hides at the end');
    }

    public function testPrizesWithTitleAndDescription(): void
    {
        $module = $this->module();
        $draw = $this->createDraw([], [[1, null, '<p>Thermomix TM7</p>'], [2, null, '<p>Kochbuch</p><p>Mit Widmung des Autors</p>']]);
        $items = $draw->get('fpd_prizes');
        [$single, $long] = [$items->eq(0), $items->eq(1)];
        foreach ([$single, $long] as $item) {
            $item->of(false);
            $item->set('fpd_prize_title', '');
            $item->save();
        }
        // the update fills the title from the description; a description of only this line is emptied
        (new \ReflectionMethod($module, 'prefillPrizeTitles'))->invoke($module);
        $single = $this->api('pages')->getFresh($single->id);
        $long = $this->api('pages')->getFresh($long->id);
        $this->assertSame('Thermomix TM7', (string)$single->getUnformatted('fpd_prize_title'));
        $this->assertSame('', trim((string)$single->getUnformatted('fpd_prize_description')), 'not twice on the page');
        $this->assertSame('Kochbuch', (string)$long->getUnformatted('fpd_prize_title'));
        $this->assertStringContainsString('Mit Widmung des Autors', (string)$long->getUnformatted('fpd_prize_description'), 'the rest of the description stays');

        $draw = $this->api('pages')->getFresh($draw->id);
        $html = $module->renderPrizes($draw);
        $this->assertStringContainsString('<div class="fpd-prize-title">Thermomix TM7</div>', $html);
        $this->assertStringContainsString('<div class="fpd-prize-title">Kochbuch</div>', $html);
        $this->assertSame(1, substr_count($html, 'fpd-prize-description'), 'only the prize with a description');
        $this->assertStringContainsString('Kochbuch', $module->renderTerms($draw), 'the title in the terms');
        $this->assertStringNotContainsString('Widmung', $module->renderTerms($draw), 'without the description');
    }

    public function testEmailOfALoggedInUserIsPrefilledAndReadonly(): void
    {
        $users = $this->api('users');
        $current = $this->api('user');
        $user = $users->get('name=fpd-test-user');
        if (!$user->id) {
            $user = $users->add('fpd-test-user');
        }
        $user->of(false);
        $user->email = 'fpd-test-user@example.com';
        $user->save();
        $users->setCurrentUser($user);
        try {
            $draw = $this->createDraw();
            $html = $this->module()->render($draw);
            $this->assertMatchesRegularExpression('/<input[^>]*name="fpd-' . $draw->id . '-email"[^>]*>/', $html);
            preg_match('/<input[^>]*name="fpd-' . $draw->id . '-email"[^>]*>/', $html, $match);
            $this->assertStringContainsString('value="fpd-test-user@example.com"', $match[0]);
            $this->assertStringContainsString('readonly', $match[0]);
        } finally {
            $users->setCurrentUser($current);
            $users->delete($user);
        }
    }

    /** A draw with an unpublished page is a draft: guests see nothing, managers a preview; no entries, no draw */
    public function testDraft(): void
    {
        $users = $this->api('users');
        $current = $this->api('user');
        $module = $this->module();
        $draw = $this->createDraw();
        $draw->of(false);
        $draw->addStatus(\ProcessWire\Page::statusUnpublished);
        $this->api('pages')->save($draw, ['quiet' => true]);
        $draw = $this->api('pages')->getFresh($draw->id);
        $this->assertTrue($module->isDraft($draw));
        try {
            $users->setCurrentUser($users->getGuestUser());
            $this->assertFalse($module->isVisible($draw));
            $this->assertSame('', $module->render($draw), 'guests see nothing');
            $this->assertSame('', $module->renderComplete($draw));

            $users->setCurrentUser($current); // superuser
            $html = html_entity_decode($module->renderComplete($draw), ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString($this->t('Preview of a draft: visitors do not see this prize draw yet, and entries are not saved. Publish the prize draw in the page editor to start it.'), $html);
            $this->assertStringContainsString('name="fpd-' . $draw->id . '-email"', $html, 'the form in the preview');
            $this->assertFalse($module->registerParticipant($draw, ['firstname' => 'A', 'lastname' => 'B', 'email' => 'fpd-draft@example.com']), 'nothing is saved');
            $this->assertSame(0, $module->participants()->countByDraw($draw->id));
            $this->assertCount(0, $this->mails);
            $this->assertContains($this->t('The prize draw is a draft. Publish it in the page editor first.'), $module->drawBlockers($draw));

            // published, somebody takes part: no way back to a draft
            $draw->of(false);
            $draw->removeStatus(\ProcessWire\Page::statusUnpublished);
            $this->api('pages')->save($draw, ['quiet' => true]);
            $this->assertTrue($module->registerParticipant($draw, ['firstname' => 'A', 'lastname' => 'B', 'email' => 'fpd-draft@example.com']));
            $this->assertSame(0, (int)$this->row($draw->id, 'fpd-draft@example.com')['publish_consent'], 'no consent to the publication without the checkbox');
            $this->assertTrue($module->registerParticipant($draw, ['firstname' => 'C', 'lastname' => 'D', 'email' => 'fpd-publish@example.com', 'publish' => true]));
            $this->assertSame(1, (int)$this->row($draw->id, 'fpd-publish@example.com')['publish_consent'], 'the optional consent is stored');
            $draw->addStatus(\ProcessWire\Page::statusUnpublished);
            $this->api('pages')->save($draw, ['quiet' => true]);
            $this->assertFalse($this->api('pages')->getFresh($draw->id)->isUnpublished(), 'stays published');
        } finally {
            $users->setCurrentUser($current);
        }
    }

    /** Withdrawn in the meantime, e.g. in a second tab: the message says so */
    public function testWithdrawnInTheMeantime(): void
    {
        require_once dirname(__DIR__, 2) . '/src/WithdrawForm.php';
        $draw = $this->createDraw();
        $this->addParticipant($draw->id, 'fpd-withdraw@example.com');
        $participant = $this->row($draw->id, 'fpd-withdraw@example.com');
        $texts = [];
        for ($i = 0; $i < 2; $i++) { // both forms were opened before the first one was sent
            $form = new class ($draw, $participant, $this->module(), '/') extends \FrontendPrizeDraw\WithdrawForm {
                public function isValid(): bool
                {
                    $this->alert->setText($this->getSuccessMsg()); // like FrontendForms
                    $this->showForm = false;
                    return true;
                }
            };
            $texts[] = html_entity_decode($form->render(), ENT_QUOTES, 'UTF-8');
            $this->assertSame($i === 0, $form->isWithdrawn());
        }
        $done = $this->t('Your participation has been withdrawn and your data has been deleted.', [], 'src/WithdrawForm.php');
        $this->assertStringContainsString($done, $texts[0]);
        $this->assertStringNotContainsString($done, $texts[1]);
        $this->assertStringContainsString($this->t('Your participation has already been withdrawn.', [], 'src/WithdrawForm.php'), $texts[1]);
    }

    public function testGuestsCanEnterTheirEmail(): void
    {
        $users = $this->api('users');
        $current = $this->api('user');
        $users->setCurrentUser($users->getGuestUser());
        try {
            $draw = $this->createDraw();
            preg_match('/<input[^>]*name="fpd-' . $draw->id . '-email"[^>]*>/', $this->module()->render($draw), $match);
            $this->assertStringNotContainsString('readonly', $match[0]);
        } finally {
            $users->setCurrentUser($current);
        }
    }

    public function testFormWithAgeQuestionAndTerms(): void
    {
        $terms = $this->api('pages')->get('/');
        $draw = $this->createDraw([
            'fpd_min_age' => 18,
            'fpd_question' => 'Capital of Austria?',
            'fpd_answer_options' => "Graz\n*Wien",
            'fpd_terms_page' => $terms,
        ]);
        $html = $this->module()->render($draw);
        $prefix = 'fpd-' . $draw->id . '-';
        $this->assertStringContainsString('name="' . $prefix . 'age"', $html, 'checkbox for the minimum age');
        $this->assertMatchesRegularExpression('#<input[^>]*name="' . $prefix . 'age"[^>]*type="checkbox"[^>]*required#', $html, 'a required checkbox');
        $this->assertStringNotContainsString('type="date"', $html, 'no date of birth');
        $this->assertStringContainsString(sprintf($this->t('I am at least %d years old', [], 'src/ParticipationForm.php'), 18), html_entity_decode($html, ENT_QUOTES, 'UTF-8'));
        $this->assertStringContainsString('Capital of Austria?', $html);
        $this->assertSame(2, substr_count($html, 'name="' . $prefix . 'answer"'), 'one radio button per option');
        $this->assertStringContainsString('name="' . $prefix . 'terms"', $html);
        $this->assertStringContainsString($terms->url, $html, 'link to the terms of participation');
        $form = 'src/ParticipationForm.php';
        $this->assertStringContainsString(sprintf($this->t('I accept the %s', [], $form), ''), html_entity_decode($html, ENT_QUOTES, 'UTF-8'), 'own page: the label only about the terms');
        $this->assertStringNotContainsString($this->t('terms of participation and data protection notice', [], $form), html_entity_decode($html, ENT_QUOTES, 'UTF-8'));
        $this->assertStringNotContainsString(\ProcessWire\FrontendPrizeDraw::TERMS_PARAM . '=', $html, 'own page: not the generated terms');
        $this->assertStringNotContainsString('<dialog', $html, 'own page: no dialog');
        $this->assertStringNotContainsString('data-fpd-terms', $html);
    }

    /** Terms and privacy stand together with less space, the CAPTCHA before them */
    public function testConsentCheckboxesStandTogether(): void
    {
        $draw = $this->createDraw();
        $form = new \FrontendPrizeDraw\ParticipationForm($draw, $this->module());
        $wrapperClass = (string)$form->getFormelementByName('terms')->getFieldWrapper()->getCSSClass('field_wrapperClass');
        $html = $form->render();
        $prefix = 'fpd-' . $draw->id . '-';
        $this->assertSame(3, substr_count($html, 'fpd-checkbox'), 'the consent wrappers marked (terms, privacy, optional publication)');
        $this->assertLessThan(strpos($html, 'name="' . $prefix . 'terms"'), strpos($html, 'name="' . $prefix . 'publish"'), 'the optional consent before the terms (FrontendForms puts the privacy checkbox last)');
        $this->assertStringNotContainsString('captcha', strtolower(substr($html, (int)strpos($html, 'name="' . $prefix . 'publish"'), (int)strpos($html, 'name="' . $prefix . 'terms"') - (int)strpos($html, 'name="' . $prefix . 'publish"'))), 'no CAPTCHA between the checkboxes');
        $terms = strpos($html, 'name="' . $prefix . 'terms"');
        $privacy = strpos($html, 'name="' . $prefix . 'privacy"');
        $this->assertNotFalse($terms);
        $this->assertNotFalse($privacy);
        $this->assertGreaterThan($terms, $privacy, 'privacy directly after the terms');
        $between = substr($html, $terms, $privacy - $terms);
        $this->assertStringNotContainsString('captcha', strtolower($between), 'no CAPTCHA between the consents');
        $classes = \FrontendPrizeDraw\Rules::compactCheckboxClasses($wrapperClass);
        if ($classes['first']['add'] !== '') {
            preg_match_all('/class="([^"]*\bfpd-checkbox\b[^"]*)"/', $html, $matches);
            $first = explode(' ', $matches[1][0] ?? '');
            $this->assertContains($classes['first']['add'], $first, 'tighter class of the framework');
            if ($classes['first']['remove'] !== '') {
                $this->assertNotContains($classes['first']['remove'], $first, 'framework class replaced');
            }
        }
    }

    /** The generated terms open in a dialog; the link with the GET parameter stays as fallback */
    public function testGeneratedTermsInADialog(): void
    {
        $module = $this->module();
        $draw = $this->createDraw(['fpd_min_age' => 16]);
        (new \ReflectionProperty($module, 'termsDialogAssets'))->setValue($module, false); // a new page request
        $html = $module->render($draw);
        $id = \ProcessWire\FrontendPrizeDraw::termsDialogId($draw);
        $types = ['none' => 'dialog', 'pico2' => 'dialog', 'uikit3' => 'uikit', 'bootstrap5' => 'bootstrap', 'bulma1' => 'bulma'];
        $framework = $module->getFormsFramework();
        $template = $module->getModalTemplate();
        if (isset($types[$framework]) && !str_contains($template, '/templates/FrontendPrizeDraw/')) {
            $this->assertSame($framework . '.php', basename($template), 'the template of the framework of FrontendForms');
            $this->assertStringContainsString('data-fpd-modal="' . $types[$framework] . '"', $html);
        }
        $this->assertStringContainsString('id="' . $id . '"', $html, 'the modal window');
        $this->assertStringContainsString('data-fpd-terms="' . $id . '"', $html, 'the link opens the modal window');
        $this->assertStringContainsString(\ProcessWire\FrontendPrizeDraw::TERMS_PARAM . '=1', $html, 'fallback without JavaScript');
        $text = html_entity_decode(substr($html, (int)strpos($html, 'id="' . $id . '"')), ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString('class="fpd-terms"', $text, 'the terms in the modal window');
        // the sentence depends on the country of residence of the configuration: compare with the placeholder of the draw
        $eligibility = html_entity_decode($module->getTermsPlaceholders($draw)['eligibilityrule'], ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString('16', $eligibility, 'the minimum age of the draw');
        $this->assertStringContainsString($eligibility, $text);
        $this->assertMatchesRegularExpression('#class="fpd-terms".*</div><div class="fpd-privacy"><h2>' . preg_quote($this->t('Data protection notice'), '#') . '</h2>#s', $text, 'the data protection notice after the terms');
        $this->assertStringContainsString($this->t('Confirmation that you have reached the minimum age, if the prize draw has one (the date of birth is not asked)'), $text, 'the data of this draw');
        $this->assertSame($framework === 'none' || basename($template) === 'none.php' ? 1 : 0, substr_count($html, '::backdrop'), 'own styles only without framework');
        $this->assertSame(1, substr_count($html, "closest('a[data-fpd-terms]')"), 'script once');

        $second = $this->createDraw();
        $more = $module->render($second);
        $this->assertStringContainsString('id="' . \ProcessWire\FrontendPrizeDraw::termsDialogId($second) . '"', $more, 'own dialog per draw');
        $this->assertStringNotContainsString("closest('a[data-fpd-terms]')", $more, 'script only once per page');
    }

    /** Without a page with terms the checkbox links to the generated terms of the module configuration */
    public function testGeneratedTermsOfParticipation(): void
    {
        $module = $this->module();
        $draw = $this->createDraw(['fpd_min_age' => 16]);
        $html = $module->render($draw);
        $prefix = 'fpd-' . $draw->id . '-';
        $this->assertStringContainsString('name="' . $prefix . 'terms"', $html, 'the checkbox also without a page');
        $form = 'src/ParticipationForm.php';
        $label = html_entity_decode($html, ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString($this->t('terms of participation and data protection notice', [], $form), $label, 'generated terms: the link also names the data protection notice');
        $this->assertStringContainsString($this->t('I accept the general privacy policy', [], $form), $label, 'the checkbox of the general privacy policy of the site');
        $url = $module->getTermsUrl($draw);
        $this->assertMatchesRegularExpression('/href="[^"]*' . \ProcessWire\FrontendPrizeDraw::TERMS_PARAM . '=1"[^>]*target="_blank"|target="_blank"[^>]*href="[^"]*' . \ProcessWire\FrontendPrizeDraw::TERMS_PARAM . '=1"/', $html, 'link to the generated terms, in a new tab');

        $get = $this->api('input')->get;
        try {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            $get->set(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM, $query[\ProcessWire\FrontendPrizeDraw::DRAW_PARAM]);
            $get->set(\ProcessWire\FrontendPrizeDraw::TERMS_PARAM, $query[\ProcessWire\FrontendPrizeDraw::TERMS_PARAM]);
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString('class="fpd-terms"', $html);
            $this->assertStringNotContainsString('<form', $html, 'only the terms');
            $this->assertStringContainsString((string)$draw->title, $html);
            $eligibility = html_entity_decode($module->getTermsPlaceholders($draw)['eligibilityrule'], ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString('16', $eligibility, 'the minimum age of the draw');
            $this->assertStringContainsString($eligibility, $html, 'the sentence about who may take part (depends on the country of residence of the configuration)');
            $this->assertStringContainsString('1st prize', $html, 'the prizes of the draw');
            $this->assertStringContainsString($this->t('The prizes are sent by post to the postal address that the winners give to the organizer.'), $html, 'the way the prizes are handed over');
            $this->assertStringContainsString(explode('%s', $this->t('After the end of participation, at the latest on %s, the winners are drawn at random among all eligible persons who have confirmed their email address, and informed by email.'))[1], $html, 'how the winners are drawn');
            $this->assertDoesNotMatchRegularExpression('/\{[a-z]+\}/', $html, 'every placeholder is replaced');
            $this->assertStringContainsString('class="fpd-terms"', $module->renderTerms($draw->id));
            $this->assertStringContainsString('class="fpd-privacy"', $html, 'the data protection notice also on the page with the terms');
            $this->assertStringNotContainsString('fpd-privacy', $module->renderTerms($draw->id), 'renderTerms() alone without it');
        } finally {
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::TERMS_PARAM);
        }
    }

    /** Section "Prize draws" for the privacy policy: all draws of the site, or one draw; own text in the configuration */
    public function testSectionForThePrivacyPolicy(): void
    {
        $module = $this->module();
        $draw = $this->createDraw(['fpd_min_age' => 16, 'fpd_question' => 'Capital of Austria?', 'fpd_answer_free' => 1, 'fpd_correct_answers' => 'Wien']);
        $html = html_entity_decode($module->renderDataPrivacy(), ENT_QUOTES, 'UTF-8');
        $this->assertStringStartsWith('<div class="fpd-privacy">', $html);
        $this->assertStringContainsString($this->t('Data protection notice'), $html);
        $this->assertStringContainsString($this->t('Confirmation that you have reached the minimum age, if the prize draw has one (the date of birth is not asked)'), $html, 'one draw of the site has a minimum age');
        $this->assertStringContainsString($this->t('Your answer to the prize question, if the prize draw has one'), $html);
        $this->assertDoesNotMatchRegularExpression('/\{[a-z]+\}/', $html, 'every placeholder is replaced');

        $other = $this->createDraw();
        $only = html_entity_decode($module->renderDataPrivacy($other->id), ENT_QUOTES, 'UTF-8');
        $this->assertStringNotContainsString($this->t('Confirmation that you have reached the minimum age, if the prize draw has one (the date of birth is not asked)'), $only, 'only this draw: no minimum age');
        $this->assertStringNotContainsString($this->t('Your answer to the prize question, if the prize draw has one'), $only);

        $before = $module->get('privacyTemplate');
        $authority = $module->get('authority');
        $officer = $module->get('privacyOfficer');
        $contacts = $this->setFrontendFormsContacts(); // nothing entered in FrontendForms
        try {
            $module->set('privacyOfficer', '');
            $module->set('authority', ''); // only at runtime
            $module->set('privacyTemplate', '<p>Gewinnspiele: Löschung nach {deletiondays} Tagen</p>'); // only at runtime
            $this->assertSame('<div class="fpd-privacy"><p>Gewinnspiele: Löschung nach ' . $module->getDeleteAfterDays() . ' Tagen</p></div>', $module->renderDataPrivacy(), 'without an authority: no section');

            // the data protection authority at the end, also below an own text
            $module->set('authority', "Datenschutzbehörde\nBarichgasse 40–42, 1030 Wien");
            $html = html_entity_decode($module->renderDataPrivacy(), ENT_QUOTES, 'UTF-8');
            $this->assertStringEndsWith('<h3>' . $this->t('Competent data protection authority:') . '</h3><p>Datenschutzbehörde<br>' . "\n" . 'Barichgasse 40–42, 1030 Wien</p></div>', $html);
            $module->set('privacyTemplate', '');
            $this->assertStringContainsString($this->t('Competent data protection authority:'), html_entity_decode($module->renderDataPrivacy(), ENT_QUOTES, 'UTF-8'), 'also in the sample text');
        } finally {
            $module->set('privacyTemplate', $before);
            $module->set('authority', $authority);
            $module->set('privacyOfficer', $officer);
            $this->restoreFrontendFormsContacts($contacts);
        }

        $inputfields = new \ProcessWire\InputfieldWrapper();
        $module->getModuleConfigInputfields($inputfields);
        $this->assertNotNull($inputfields->getChildByName('privacyTemplate'), 'field in the module configuration');
        $this->assertSame('InputfieldTextarea', $inputfields->getChildByName('authority')?->className(), 'field for the data protection authority');
        $this->assertFalse((bool)$inputfields->getChildByName('authority')->required, 'not required');
        $returnEmail = $inputfields->getChildByName('returnEmail');
        $this->assertTrue((bool)$returnEmail->required, 'the address for returns and questions is required');
        $this->assertTrue((bool)$returnEmail->requiredAttr, 'also in the browser');
        $returnEmail->attr('value', '');
        $data = ['returnEmail' => ''];
        $form = new \ProcessWire\InputfieldWrapper();
        $form->add($returnEmail);
        $form->processInput(new \ProcessWire\WireInputData($data)); // the required check of ProcessWire
        $this->assertNotEmpty($returnEmail->getErrors(true), 'error without an address');
        $this->assertStringContainsString('fpd-privacy', (string)$inputfields->getChildByName('privacySample')->value, 'the sample text below the field');
        $this->assertNotNull($draw);
    }

    /** Multi-language sites: own terms per language, an empty language uses the default language */
    public function testOwnTermsPerLanguage(): void
    {
        $languages = $this->api('languages');
        if (!$languages || count($languages) < 2) {
            $this->markTestSkipped('The site has only one language.');
        }
        $other = null;
        foreach ($languages as $language) {
            if (!$language->isDefault()) {
                $other = $language;
                break;
            }
        }
        $module = $this->module();
        $user = $this->api('user');
        $before = [$module->get('termsTemplate'), $module->get('termsTemplate__' . $other->id), $user->language];
        try {
            $draw = $this->createDraw();
            $module->set('termsTemplate', '<p>Standard {title}</p>');
            $module->set('termsTemplate__' . $other->id, '<p>Other {title}</p>');
            $user->language = $other;
            $this->assertStringContainsString('Other ' . (string)$draw->title, $module->renderTerms($draw), 'the text of the language of the visitor');
            $module->set('termsTemplate__' . $other->id, '');
            $this->assertStringContainsString('Standard ' . (string)$draw->title, $module->renderTerms($draw), 'empty: the text of the default language');
            $user->language = $languages->getDefault();
            $module->set('termsTemplate__' . $other->id, '<p>Other</p>');
            $this->assertStringContainsString('Standard ' . (string)$draw->title, $module->renderTerms($draw), 'default language');
        } finally {
            $module->set('termsTemplate', $before[0]);
            $module->set('termsTemplate__' . $other->id, $before[1]);
            $user->language = $before[2];
        }
    }

    /** An own text of the module configuration replaces the sample text */
    public function testOwnTermsOfParticipation(): void
    {
        $module = $this->module();
        $before = $module->get('termsTemplate');
        try {
            $module->set('termsTemplate', '<p>Eigene Bedingungen für {title} bis {end}</p>');
            $draw = $this->createDraw();
            $html = $module->renderTerms($draw);
            $this->assertStringContainsString('Eigene Bedingungen für ' . (string)$draw->title . ' bis ' . $this->api('sanitizer')->entities($module->formatTermsEnd((int)$draw->getUnformatted('fpd_end'))), $html);
            $this->assertStringNotContainsString('<h3>', $html, 'not the sample text');
        } finally {
            $module->set('termsTemplate', $before);
        }
    }

    public function testNoFormBeforeTheStart(): void
    {
        $draw = $this->createDraw(['fpd_start' => time() + 86400, 'fpd_end' => time() + 2 * 86400]);
        $html = $this->module()->render($draw);
        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringContainsString(date('d.m.Y', time() + 86400), $html, 'shows the start date');
    }

    public function testNoFormAfterTheEnd(): void
    {
        $draw = $this->createDraw(['fpd_start' => time() - 2 * 86400, 'fpd_end' => time() - 86400]);
        $this->assertStringNotContainsString('<form', $this->module()->render($draw));
    }

    public function testRenderIgnoresOtherPages(): void
    {
        $this->assertSame('', $this->module()->render($this->api('pages')->get('/')));
    }

    // ------------------------------------------------------------------ registration and double opt-in

    /** Multi-language sites: the language of the visitor is stored, every email goes out in this language */
    public function testEmailsInTheLanguageOfTheParticipant(): void
    {
        $languages = $this->api('languages');
        if (!$languages || count($languages) < 2 || !$this->api('modules')->isInstalled('LanguageSupportFields')) {
            $this->markTestSkipped('The site has only one language.');
        }
        $other = null;
        foreach ($languages as $language) {
            if (!$language->isDefault()) {
                $other = $language;
                break;
            }
        }
        $module = $this->module();
        $user = $this->api('user');
        $before = $user->language;
        $draw = $this->createDraw(['fpd_mail_losers' => 1]);
        $draw->of(false);
        $value = $draw->get('fpd_mail_loser_subject');
        $value->setLanguageValue($languages->getDefault(), 'Standard Not won {title}');
        $value->setLanguageValue($other, 'Other Not won {title}');
        $draw->set('fpd_mail_loser_subject', $value);
        $draw->save();
        // the confirmation email: text of the module configuration per language
        $this->withConfig(['mailOptinSubject' => 'Standard Confirm {title}', 'mailOptinSubject__' . $other->id => 'Other Confirm {title}'],
            function () use ($module, $user, $other, $languages, $before, $draw): void {
                try {
                    $user->language = $other; // a visitor in the other language
                    $this->assertTrue($module->registerParticipant($draw, ['firstname' => 'Ola', 'lastname' => 'Other', 'email' => 'ola@example.com']));
                    $user->language = $languages->getDefault();
                    $this->assertTrue($module->registerParticipant($draw, ['firstname' => 'Dora', 'lastname' => 'Default', 'email' => 'dora@example.com']));
                } finally {
                    $user->language = $before;
                }
            });
        $ola = $this->row($draw->id, 'ola@example.com');
        $dora = $this->row($draw->id, 'dora@example.com');
        $this->assertSame((int)$other->id, (int)$ola['language_id'], 'the language of the visitor is stored');
        $this->assertNull($dora['language_id'], 'default language: NULL');
        $this->assertStringStartsWith('Other Confirm', $this->mails[0]->subject, 'confirmation email in the language of the visitor');
        $this->assertStringStartsWith('Standard Confirm', $this->mails[1]->subject);

        // later emails (cron, management page): in the language of the participant, whatever the current language is
        $this->mails = [];
        $user->language = $languages->getDefault();
        try {
            $this->assertTrue($module->sendConsolationMail($draw, $ola));
            $user->language = $other;
            $this->assertTrue($module->sendConsolationMail($draw, $dora));
            $this->assertSame($other, $user->language, 'the language of the user is restored');
        } finally {
            $user->language = $before;
        }
        $this->assertStringStartsWith('Other Not won', $this->mails[0]->subject);
        $this->assertStringStartsWith('Standard Not won', $this->mails[1]->subject);
        $this->assertStringContainsString($this->module()->inLanguage((int)$other->id, fn() => (string)$module->getDrawPage($draw)?->httpUrl), $this->mails[0]->body, 'the link to the winners in the language of the participant');
        $this->assertMatchesRegularExpression('#<br><br><a href="[^"]+">#', $this->mails[0]->bodyHTML, 'HTML: the link on its own line with an empty line above');
    }

    /** Multi-language sites: question, answers and prizes per language; the answer is stored in the default language */
    public function testQuestionAndPrizesInTheLanguageOfTheVisitor(): void
    {
        $languages = $this->api('languages');
        if (!$languages || count($languages) < 2 || !$this->api('modules')->isInstalled('LanguageSupportFields')) {
            $this->markTestSkipped('The site has only one language.');
        }
        $other = null;
        foreach ($languages as $language) {
            if (!$language->isDefault()) {
                $other = $language;
                break;
            }
        }
        $default = $languages->getDefault();
        $module = $this->module();
        $user = $this->api('user');
        $before = $user->language;
        $draw = $this->createDraw([], [[1, null, 'Standard bike']]);
        $draw->of(false);
        foreach (['fpd_question' => ['Capital of Austria?', 'Hauptstadt von Österreich?'], 'fpd_answer_options' => ["Graz\n*Vienna", "Graz\n*Wien"]] as $name => [$standard, $text]) {
            $value = $draw->get($name);
            $value->setLanguageValue($default, $standard);
            $value->setLanguageValue($other, $text);
            $draw->set($name, $value);
        }
        $draw->save();
        $prize = $draw->get('fpd_prizes')->first();
        $prize->of(false);
        $prize->get('fpd_prize_description')->setLanguageValue($other, 'Other bike');
        $prize->save();
        $draw = $this->api('pages')->getFresh($draw->id);
        try {
            $user->language = $other;
            $html = $module->render($draw);
            $this->assertStringContainsString('Hauptstadt von Österreich?', html_entity_decode($html, ENT_QUOTES, 'UTF-8'), 'the question of the language of the visitor');
            $this->assertStringContainsString('Wien', $html);
            $this->assertStringContainsString('Other bike', $module->renderTerms($draw), 'the prizes of the language of the visitor');
            $this->assertTrue($module->registerParticipant($draw, ['firstname' => 'Ola', 'lastname' => 'Other', 'email' => 'ola-q@example.com', 'answer' => '1']));
            $this->assertSame($other, $user->language, 'the language of the visitor is restored');
            $user->language = $default;
            $this->assertStringContainsString('Standard bike', $module->renderTerms($draw));
        } finally {
            $user->language = $before;
        }
        $row = $this->row($draw->id, 'ola-q@example.com');
        $this->assertSame('Vienna', $row['answer'], 'the chosen option in the default language: counted together');
        $this->assertSame(1, (int)$row['answer_correct']);

        // a language with other answers than the default language is not accepted
        $draw->of(false);
        $value = $draw->get('fpd_answer_options');
        $value->setLanguageValue($other, "*Wien\nGraz\nLinz");
        $errors = $module->checkQuestionInAllLanguages($draw);
        $this->assertArrayHasKey('fpd_answer_options', $errors, 'three answers instead of two');
        $this->assertStringContainsString((string)$other->get('title|name'), $errors['fpd_answer_options'][0], 'the language is named');
    }

    public function testRegistrationSavesAPendingParticipantAndSendsTheConfirmationEmail(): void
    {
        $draw = $this->createDraw(['fpd_question' => 'Capital of Austria?', 'fpd_answer_options' => "Graz\n*Wien"]);

        $ok = $this->module()->registerParticipant($draw, [
            'gender' => 'Herr', 'firstname' => 'Max', 'lastname' => 'Muster', 'email' => 'Max@Example.com', 'birthdate' => '', 'answer' => '1',
        ]);

        $this->assertTrue($ok);
        $row = $this->row($draw->id, 'max@example.com');
        $this->assertNotFalse($row);
        $this->assertSame(ParticipantRepository::STATUS_PENDING, (int)$row['status']);
        $this->assertSame('Wien', $row['answer'], 'the text of the option is stored');
        $this->assertSame('Herr', $row['gender'], 'the salutation is stored');
        $this->assertSame(1, (int)$row['answer_correct']);

        $this->assertCount(1, $this->mails);
        $mail = $this->mails[0];
        $this->assertArrayHasKey('max@example.com', array_change_key_case($mail->to));
        $this->assertStringContainsString((string)$draw->title, $mail->subject);
        $this->assertMatchesRegularExpression('/fpd_confirm=([0-9a-f]{64})/', $mail->body);

        preg_match('/fpd_confirm=([0-9a-f]{64})/', $mail->body, $match);
        $this->assertSame(Rules::hashToken($match[1]), $row['token'], 'only the hash of the link token is stored');
        $this->assertStringContainsString($this->module()->getWithdrawUrl($draw, $row), $mail->body, 'the personal link to withdraw');
    }

    /** The emails without texts per draw (reminder, prize, cancellation) use the texts of the module configuration */
    public function testEveryEmailUsesTheTextsOfTheConfiguration(): void
    {
        $module = $this->module();
        $draw = $this->createDraw();
        $person = ['email' => 'eva@example.com', 'firstname' => 'Eva', 'lastname' => 'Entwurf'];
        $this->withConfig([
            'mailReminderSubject' => 'Config reminder {title}',
            'mailReminderBody' => "Config reminder {firstname}\n{confirmlink}",
            'mailClaimedSubject' => 'Config claimed {title}',
            'mailClaimedBody' => 'Config claimed {firstname}: {phone}',
            'mailClaimreminderLastsubject' => 'Config last {title}',
            'mailClaimreminderBody' => 'Config claim reminder {firstname}',
            'mailRunnerupSubject' => 'Config moved up {title}',
            'mailRunnerupIntro' => 'Config: you moved up.',
        ], function () use ($module, $draw, $person): void {
            $this->assertTrue($module->sendReminderMail($draw, $person, 'https://example.com/confirm'));
            $this->assertSame('Config reminder ' . (string)$draw->title, end($this->mails)->subject);
            $this->assertStringContainsString('Config reminder Eva', end($this->mails)->body);

            $this->assertTrue($module->sendClaimConfirmationMail($draw, $person + ['phone' => '0664 1', 'street' => 'Weg 1', 'zip' => '4020', 'city' => 'Linz', 'country' => '']));
            $this->assertSame('Config claimed ' . (string)$draw->title, end($this->mails)->subject);
            $this->assertStringContainsString('Config claimed Eva: 0664 1', end($this->mails)->body);
            // the phone number is voluntary: a dash without one
            $this->assertTrue($module->sendClaimConfirmationMail($draw, $person + ['phone' => '', 'street' => 'Weg 1', 'zip' => '4020', 'city' => 'Linz', 'country' => '']));
            $this->assertStringContainsString('Config claimed Eva: –', end($this->mails)->body);

            $winner = $person + ['id' => 0, 'place' => 1, 'claim_deadline' => date('Y-m-d H:i:s', time() + 86400)];
            $this->assertTrue($module->sendClaimReminderMail($draw, $winner, 1));
            $this->assertSame($this->t('Reminder: please confirm your prize in "{title}"', ['title' => (string)$draw->title]), end($this->mails)->subject, 'no own subject of the first reminder: the text of the module');
            $this->assertStringContainsString('Config claim reminder Eva', end($this->mails)->body);
            $this->assertStringContainsString('fpd_claim=', end($this->mails)->body, 'the link to confirm is added');
            $this->assertTrue($module->sendClaimReminderMail($draw, $winner, 2));
            $this->assertSame('Config last ' . (string)$draw->title, end($this->mails)->subject);

            $this->assertTrue($module->sendWinnerMail($draw, $person + ['id' => 0, 'place' => 1, 'consolation_sent_at' => time()]));
            $this->assertSame('Config moved up ' . (string)$draw->title, end($this->mails)->subject);
            $this->assertStringContainsString('Config: you moved up.', end($this->mails)->body);
        });
    }

    /** The confirmation email has the link to withdraw in its text, without the added sentence about withdrawing */
    public function testConfirmationEmailWithTheLinkToWithdrawInItsText(): void
    {
        $module = $this->module();
        $draw = $this->createDraw();
        $this->assertTrue($module->registerParticipant($draw, ['firstname' => 'Wanda', 'lastname' => 'Weg', 'email' => 'wanda@example.com']));
        $body = html_entity_decode((string)$this->mails[0]->body, ENT_QUOTES, 'UTF-8');
        $this->assertSame(1, substr_count($body, \ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM . '='), 'the link to withdraw once');
        $this->assertStringNotContainsString($this->tFirstFixedLine($module->getWithdrawMailText()), $body, 'no added sentence');
        $this->assertStringNotContainsString('{withdrawlink}', $body);
    }

    /** Own texts of the module configuration for every email to participants; the texts of a draw come first */
    public function testOwnEmailTextsOfTheModuleConfiguration(): void
    {
        $module = $this->module();
        $names = ['mailOptinSubject', 'mailOptinBody', 'mailCancelSubject', 'mailCancelBody', 'mailWinnerSubject'];
        $before = array_map(fn($name) => $module->get($name), array_combine($names, $names));
        try {
            $module->set('mailOptinSubject', 'Config confirm {title}');
            $module->set('mailOptinBody', "Hi {firstname}\n{confirmlink}");
            $module->set('mailCancelSubject', 'Config cancelled {title}');
            $module->set('mailCancelBody', "Hi {firstname}, sorry: {reason}");
            $draw = $this->createDraw();
            $this->assertTrue($module->registerParticipant($draw, ['firstname' => 'Cora', 'lastname' => 'Config', 'email' => 'cora@example.com']));
            $this->assertSame('Config confirm ' . (string)$draw->title, $this->mails[0]->subject, 'the text of the configuration');
            $this->assertStringContainsString('Hi Cora', $this->mails[0]->body);
            $this->assertStringContainsString(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM . '=', $this->mails[0]->body, 'the link to withdraw is added');

            $module->set('mailWinnerSubject', 'Config won {title}');
            $own = $this->createDraw(['fpd_mail_winner_subject' => 'Draw won {title}']);
            $this->assertSame('Draw won {title}', $module->getDrawMailText($own, 'winner', 'subject'), 'the text of the draw comes first');
            $this->assertSame('Config won {title}', $module->getDrawMailText($draw, 'winner', 'subject'), 'without: the configuration');

            $this->mails = [];
            $this->assertTrue($module->sendCancellationMail($draw, ['email' => 'cora@example.com', 'firstname' => 'Cora', 'lastname' => 'Config'], '<p>Rain</p>'));
            $this->assertSame('Config cancelled ' . (string)$draw->title, $this->mails[0]->subject, 'also the emails without fields in the page editor');
            $this->assertStringContainsString('Hi Cora, sorry: Rain', $this->mails[0]->body);
        } finally {
            foreach ($before as $name => $value) {
                $module->set($name, $value);
            }
        }

        // the module configuration shows one fieldset per email, with the text of the module as placeholder
        $inputfields = new \ProcessWire\InputfieldWrapper();
        $module->getModuleConfigInputfields($inputfields);
        $fieldset = $inputfields->getChildByName('mailTextsFieldset');
        $this->assertNotNull($fieldset);
        $this->assertCount(count($module->getMailDefinitions()), $fieldset->children(), 'one fieldset per email');
        $subject = $inputfields->getChildByName('mailWinnerSubject');
        $this->assertSame($module->getMailDefinitions()['winner']['parts']['subject'][1], $subject->attr('placeholder'), 'the text of the module in light grey');
        $this->assertStringContainsString('data-fpd-insert-default', $subject->appendMarkup);
        $this->assertNull($inputfields->getChildByName('mailLoserBodynopage'), 'variant without own field');
    }

    /** Optional hint of the prize question: shown below the question, nothing if empty */
    public function testHintBelowTheQuestion(): void
    {
        $draw = $this->createDraw(['fpd_question' => 'Capital of Austria?', 'fpd_answer_free' => 1, 'fpd_correct_answers' => 'Wien',
            'fpd_question_hint' => '<p>It is on the <em>Danube</em>.</p>']);
        $html = html_entity_decode($this->module()->render($draw), ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString('<div class="fpd-question-hint"><strong class="fpd-question-hint-label">' . $this->t('Hint:', [], 'src/ParticipationForm.php') . '</strong> <p>It is on the <em>Danube</em>.</p></div>', $html, 'HTML of the editor');
        $this->assertLessThan(strpos($html, 'fpd-question-hint'), strpos($html, 'Capital of Austria?'), 'below the question');
        $this->assertLessThan(strpos($html, 'name="fpd-' . $draw->id . '-answer"'), strpos($html, 'fpd-question-hint'), 'before the answer');

        foreach (['', '<p>&nbsp;</p>'] as $empty) {
            $other = $this->createDraw(['fpd_question' => 'Capital of Austria?', 'fpd_answer_free' => 1, 'fpd_correct_answers' => 'Wien', 'fpd_question_hint' => $empty]);
            $this->assertStringNotContainsString('fpd-question-hint', $this->module()->render($other), 'empty editor: no hint');
        }
    }

    public function testWrongAnswerIsSavedButNotInTheDraw(): void
    {
        $draw = $this->createDraw(['fpd_question' => 'Capital of Austria?', 'fpd_answer_free' => 1, 'fpd_correct_answers' => 'Wien|Vienna']);
        $this->module()->registerParticipant($draw, ['firstname' => 'A', 'lastname' => 'B', 'email' => 'a@example.com', 'answer' => 'Graz']);
        $row = $this->row($draw->id, 'a@example.com');
        $this->assertSame('Graz', $row['answer']);
        $this->assertSame(0, (int)$row['answer_correct']);
    }

    public function testTheSameEmailCannotRegisterTwice(): void
    {
        $draw = $this->createDraw();
        $data = ['firstname' => 'A', 'lastname' => 'B', 'email' => 'a@example.com'];
        $this->assertTrue($this->module()->registerParticipant($draw, $data));
        $logs = [];
        $hook = $this->api()->addHookBefore('WireLog::save', function (HookEvent $event) use (&$logs) {
            $logs[] = (string)$event->arguments(1);
        });
        try {
            $this->assertFalse($this->module()->registerParticipant($draw, $data));
        } finally {
            $this->api()->removeHook($hook);
        }
        $this->assertCount(1, $this->mails, 'no second email');
        $this->assertStringContainsString('Could not save participant of draw ' . $draw->id, implode("\n", $logs));
        $this->assertStringNotContainsString('a@example.com', implode("\n", $logs), 'the error message with the email address is not logged');
    }

    /** A variant of a registered address (sub-address, Gmail dots) is the same mailbox: no second entry */
    public function testAVariantOfTheSameEmailCannotRegister(): void
    {
        $draw = $this->createDraw();
        $this->assertTrue($this->module()->registerParticipant($draw, ['firstname' => 'A', 'lastname' => 'B', 'email' => 'fpd.alias@gmail.com']));
        foreach (['fpd.alias+2@gmail.com', 'fpdalias@googlemail.com'] as $variant) {
            $this->assertFalse($this->module()->registerParticipant($draw, ['firstname' => 'A', 'lastname' => 'B', 'email' => $variant]), $variant);
        }
        $this->assertCount(1, $this->mails, 'no second email');
        $this->assertSame(1, $this->module()->participants()->countByDraw($draw->id));
        $this->assertTrue($this->module()->registerParticipant($this->createDraw(), ['firstname' => 'A', 'lastname' => 'B', 'email' => 'fpd.alias+2@gmail.com']), 'another draw');
    }

    /** Registration and confirmation are written to the log, with ids only (no name, no email address) */
    public function testRegistrationAndConfirmationAreLogged(): void
    {
        $logs = [];
        $hook = $this->api()->addHookBefore('WireLog::save', function (HookEvent $event) use (&$logs) {
            if ($event->arguments(0) === \ProcessWire\FrontendPrizeDraw::LOG) {
                $logs[] = (string)$event->arguments(1);
            }
        });
        $get = $this->api('input')->get;
        try {
            $draw = $this->createDraw();
            $this->assertTrue($this->module()->registerParticipant($draw, ['firstname' => 'Lena', 'lastname' => 'Log', 'email' => 'lena-log@example.com']));
            $id = (int)$this->row($draw->id, 'lena-log@example.com')['id'];
            $this->assertContains(sprintf('Draw %d: participant %d registered, confirmation email sent.', $draw->id, $id), $logs);

            preg_match('/fpd_confirm=([0-9a-f]{64})/', $this->mails[0]->body, $match);
            $get->offsetSet(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM, (string)$draw->id);
            $get->offsetSet(\ProcessWire\FrontendPrizeDraw::CONFIRM_PARAM, $match[1]);
            $this->module()->render($draw);
            $this->assertNotContains(sprintf('Draw %d: participant %d confirmed.', $draw->id, $id), $logs, 'the link alone confirms nothing');
            $this->module()->confirmParticipant($draw, Rules::hashToken($match[1]));
            $this->assertContains(sprintf('Draw %d: participant %d confirmed.', $draw->id, $id), $logs);

            $all = implode("\n", $logs);
            $this->assertStringNotContainsString('lena-log@example.com', $all, 'no email address in the log');
            $this->assertStringNotContainsString('Lena', $all, 'no name in the log');
        } finally {
            $this->api()->removeHook($hook);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::CONFIRM_PARAM);
        }
    }

    public function testConfirmationLink(): void
    {
        $draw = $this->createDraw();
        $this->module()->registerParticipant($draw, ['firstname' => 'Anna', 'lastname' => 'B', 'email' => 'anna@example.com']);
        preg_match('/fpd_confirm=([0-9a-f]{64})/', $this->mails[0]->body, $match);

        $get = $this->api('input')->get;
        $get->offsetSet(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM, (string)$draw->id);
        $get->offsetSet(\ProcessWire\FrontendPrizeDraw::CONFIRM_PARAM, $match[1]);

        $this->assertTrue($this->module()->disableCacheForConfirmation(), 'the confirmation never comes from the template cache');
        $this->assertSame('confirm', $this->module()->getLinkType($draw), 'the type of the link for the heading of the template');

        // the link only opens the page with the button (email scanners open links)
        $html = html_entity_decode($this->module()->render($draw), ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString(sprintf($this->t('%1$s, please confirm your participation in "%2$s" with the following button. Your participation is only complete after you have clicked the button.'), 'Anna', (string)$draw->title), $html);
        $this->assertStringContainsString('fpd-confirm-' . $draw->id, $html, 'the form with the button');
        $this->assertStringContainsString($this->t('Confirm participation', [], 'src/ConfirmForm.php'), $html);
        $this->assertStringNotContainsString('class="fpd-form"', $html, 'only the button, not the form to take part');
        $this->assertSame(ParticipantRepository::STATUS_PENDING, (int)$this->row($draw->id, 'anna@example.com')['status'], 'opening the link confirms nothing');

        // the button confirms
        $confirmed = $this->module()->confirmParticipant($draw, Rules::hashToken($match[1]));
        $this->assertSame('Anna', $confirmed['firstname']);
        $this->assertNull($this->module()->confirmParticipant($draw, Rules::hashToken($match[1])), 'only once');
        $this->assertSame(ParticipantRepository::STATUS_CONFIRMED, (int)$this->row($draw->id, 'anna@example.com')['status']);

        // the same link again: already confirmed, not "confirmed" a second time
        $html = $this->module()->render($draw);
        $this->assertStringContainsString('Anna', $html);
        $this->assertStringContainsString('alert', $html);
        $this->assertStringNotContainsString(sprintf($this->t('Thank you, %s! Your participation is confirmed. Good luck!', [], 'src/ConfirmForm.php'), 'Anna'), html_entity_decode($html, ENT_QUOTES, 'UTF-8'));
        $this->assertStringContainsString(sprintf($this->t('%s, you have already confirmed your participation. You do not need to do anything else, good luck!'), 'Anna'), html_entity_decode($html, ENT_QUOTES, 'UTF-8'));
        $this->assertStringNotContainsString('<form', $html, 'only the message');

        // an unknown link: message and the form
        $get->offsetSet(\ProcessWire\FrontendPrizeDraw::CONFIRM_PARAM, str_repeat('ab', 32));
        $html = $this->module()->render($draw);
        $this->assertStringContainsString('<form', $html, 'invalid link: message and the form');
    }

    /** A confirmation after the draw is too late: no "good luck"; the unconfirmed registrations are anonymized at the draw */
    public function testConfirmationAfterTheDrawIsTooLate(): void
    {
        $draw = $this->createDraw();
        $this->module()->registerParticipant($draw, ['gender' => 'Frau', 'firstname' => 'Lea', 'lastname' => 'Late', 'email' => 'lea-late@example.com']);
        preg_match('/fpd_confirm=([0-9a-f]{64})/', $this->mails[0]->body, $match);
        $pending = $this->row($draw->id, 'lea-late@example.com');
        foreach (['a', 'b'] as $name) {
            $this->addParticipant($draw->id, "fpd-early-$name@example.com");
        }
        $draw->of(false);
        $draw->set('fpd_start', time() - 7200);
        $draw->set('fpd_end', time() - 60);
        $this->api('pages')->save($draw, ['quiet' => true]);
        $this->module()->drawWinners($draw);

        $this->assertFalse($this->row($draw->id, 'lea-late@example.com'), 'the personal data is removed at the draw');
        $anonymized = $this->module()->participants()->get($draw->id, (int)$pending['id']);
        $this->assertSame('anonymized-' . $pending['id'] . '@invalid', $anonymized['email']);
        $this->assertSame('', $anonymized['firstname']);
        $this->assertNull($anonymized['gender']);
        $this->assertNotEmpty($anonymized['anonymized_at']);
        $this->assertSame(3, $this->module()->getStatistics($this->api('pages')->getFresh($draw->id))['total'], 'still counted in the anonymous statistics');
        $this->assertCount(2, $this->module()->participants()->listByDraw($draw->id), 'not in the list of participants');

        $get = $this->api('input')->get;
        $get->offsetSet(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM, (string)$draw->id);
        $get->offsetSet(\ProcessWire\FrontendPrizeDraw::CONFIRM_PARAM, $match[1]);
        $html = html_entity_decode($this->module()->render($this->api('pages')->getFresh($draw->id)), ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString($this->t('Sorry, your confirmation came too late: the winners have already been drawn.'), $html);
        $this->assertStringNotContainsString(sprintf($this->t('Thank you, %s! Your participation is confirmed. Good luck!', [], 'src/ConfirmForm.php'), 'Lea'), $html);
        $this->assertSame(ParticipantRepository::STATUS_PENDING, (int)$this->module()->participants()->get($draw->id, (int)$pending['id'])['status'], 'not confirmed');
    }

    /** The salutation: placeholder {gender} in the emails; the field can be switched off in the module configuration */
    public function testSalutationPlaceholderAndOption(): void
    {
        $draw = $this->createDraw();
        $this->withConfig(['mailOptinBody' => "Hallo {gender} {lastname},\n\n{confirmlink}"], function () use ($draw) {
            $this->assertTrue($this->module()->registerParticipant($draw, ['gender' => 'Frau', 'firstname' => 'Eva', 'lastname' => 'Anrede', 'email' => 'eva-anrede@example.com']));
            $this->assertStringContainsString('Hallo Frau Anrede', $this->mails[0]->body);
            // "none" (no salutation): not shown, not stored
            $this->assertTrue($this->module()->registerParticipant($draw, ['gender' => 'none', 'firstname' => 'Ola', 'lastname' => 'Ohne', 'email' => 'ola-ohne@example.com']));
            $this->assertStringContainsString('Hallo Ohne,', $this->mails[1]->body);
            $this->assertStringContainsString('Hallo Ohne,', $this->mails[1]->bodyHTML);
            $query = $this->api('database')->prepare('SELECT `gender` FROM `' . ParticipantRepository::TABLE . '` WHERE draw_id = :draw AND email = :email');
            $query->execute([':draw' => $draw->id, ':email' => 'ola-ohne@example.com']);
            $this->assertNull($query->fetchColumn(), 'nothing stored');
            $this->assertTrue($this->module()->registerParticipant($draw, ['gender' => 'Divers', 'firstname' => 'Dana', 'lastname' => 'Divi', 'email' => 'dana-divi@example.com']));
            $this->assertStringContainsString('Hallo Divi,', $this->mails[2]->body, 'Divers: no salutation');
        });
        $prefix = 'fpd-' . $draw->id . '-';
        $this->assertStringContainsString('name="' . $prefix . 'gender"', $this->module()->render($draw), 'on by default');
        $this->withConfig(['askGender' => ''], function () use ($draw, $prefix) {
            $html = $this->module()->render($draw);
            $this->assertStringNotContainsString('name="' . $prefix . 'gender"', $html, 'off: no field');
            $this->assertStringContainsString('name="' . $prefix . 'firstname"', $html);
        });
    }

    /** Quotes in the default texts are encoded exactly once (translations of ProcessWire come entity encoded) */
    public function testQuotesInTheDefaultTextAreNotEncodedTwice(): void
    {
        $draw = $this->createDraw();
        $this->module()->registerParticipant($draw, ['firstname' => 'Eva', 'lastname' => 'B', 'email' => 'eva2@example.com']);
        $mail = $this->mails[0];
        $this->assertStringNotContainsString('&amp;quot;', $mail->bodyHTML);
        $this->assertStringNotContainsString('&quot;', $mail->subject, 'the subject is plain text');
        $this->assertStringNotContainsString('&quot;', $mail->body, 'the text version is plain text');
    }

    public function testConfirmationEmailUsesTheTextsOfTheConfiguration(): void
    {
        $draw = $this->createDraw();
        $this->withConfig(['mailOptinSubject' => 'Bitte bestätigen: {title}', 'mailOptinBody' => "Hallo {firstname} <script>\nKlick: {confirmlink}"],
            fn() => $this->module()->registerParticipant($draw, ['firstname' => 'Eva <b>', 'lastname' => 'B', 'email' => 'eva@example.com']));
        $mail = $this->mails[0];
        $this->assertSame('Bitte bestätigen: ' . (string)$draw->title, $mail->subject);
        $this->assertStringContainsString('Hallo Eva &lt;b&gt; &lt;script&gt;', $mail->bodyHTML, 'texts and names are escaped');
        $this->assertStringContainsString('<a href="', $mail->bodyHTML, 'the link is a real link');
        $this->assertStringContainsString('fpd_withdraw=', $mail->body, 'without {withdrawlink} the text about withdrawing is added');
    }

    /** Confirmation and reminder: two links with the consent to the publication, one to withdraw and one for the name */
    public function testTheEmailsHaveAnOwnLinkForThePublicationOfTheName(): void
    {
        $draw = $this->createDraw();
        $module = $this->module();
        $hint = $this->t('Do you want to keep taking part, but your name should not be published if you win? Then you can withdraw only your consent to the publication with the following link:');
        $module->registerParticipant($draw, ['firstname' => 'Eva', 'lastname' => 'B', 'email' => 'eva-publish@example.com', 'publish' => 1]);
        $row = $this->row($draw->id, 'eva-publish@example.com');
        $html = html_entity_decode((string)$this->mails[0]->bodyHTML, ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString($hint, $html, 'with consent: the hint');
        $this->assertStringContainsString('>' . $this->t('Withdraw participation') . '</a>', $html, 'the link to withdraw');
        $this->assertStringContainsString('>' . $this->t('Do not publish my name') . '</a>', $html, 'the own link for the name');
        $body = (string)$this->mails[0]->body;
        $this->assertStringContainsString($module->getWithdrawUrl($draw, $row), $body);
        $this->assertStringContainsString($module->getHideNameUrl($draw, $row), $body, 'also in the text version');
        $this->assertSame(1, substr_count($body, 'fpd_withdraw='));
        $this->assertSame(1, substr_count($body, 'fpd_hidename='));

        $this->mails = [];
        $module->registerParticipant($draw, ['firstname' => 'Otto', 'lastname' => 'B', 'email' => 'otto-nopublish@example.com']);
        $html = html_entity_decode((string)$this->mails[0]->bodyHTML, ENT_QUOTES, 'UTF-8');
        $this->assertStringNotContainsString($hint, $html, 'without consent: no hint');
        $this->assertStringNotContainsString('fpd_hidename=', (string)$this->mails[0]->body, 'without consent: no link for the name');
        $this->assertStringContainsString('>' . $this->t('Withdraw participation') . '</a>', $html);

        // the reminder: the same two links
        $this->mails = [];
        $this->assertTrue($module->sendReminderMail($draw, $row, 'https://example.com/confirm'));
        $this->assertStringContainsString($module->getHideNameUrl($draw, $row), (string)$this->mails[0]->body, 'the reminder with consent');
    }

    public function testThePlaceholderOfTheLinkToWithdraw(): void
    {
        $draw = $this->createDraw();
        $this->withConfig(['mailOptinBody' => "Hallo {firstname}\n{confirmlink}\nAbmelden: {withdrawlink}"],
            fn() => $this->module()->registerParticipant($draw, ['firstname' => 'Eva', 'lastname' => 'B', 'email' => 'eva3@example.com']));
        $body = $this->mails[0]->body;
        $this->assertMatchesRegularExpression('/Abmelden: \S*fpd_withdraw=\d+-[0-9a-f]{40}/', $body);
        $this->assertSame(1, substr_count($body, 'fpd_withdraw='), 'the text is not added a second time');
    }

    /**
     * Run with values of the module configuration (in memory only), the values before are restored
     * @param array $values name => value
     * @param callable $callback
     * @return void
     */
    private function withConfig(array $values, callable $callback): void
    {
        $module = $this->module();
        $before = array_map(fn($name) => $module->get($name), array_combine(array_keys($values), array_keys($values)));
        try {
            foreach ($values as $name => $value) {
                $module->set($name, $value);
            }
            $callback();
        } finally {
            foreach ($before as $name => $value) {
                $module->set($name, $value);
            }
        }
    }
}
