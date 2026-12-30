<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use FrontendForms\Form;
use FrontendForms\InputCheckbox;
use FrontendPrizeDraw\ParticipationForm;
use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\HookEvent;
use ProcessWire\Module;
use ProcessWire\Page;
use ProcessWire\WireData;

/**
 * Newsletter checkbox of the module FrontendNewsletter in the participation form.
 * FrontendNewsletter is optional: most tests use a stand-in, the last ones the real module (skipped without it).
 * No email is really sent.
 */
final class NewsletterOptInTest extends TestCase
{
    use SeedsDraw;

    private const FORM = 'src/ParticipationForm.php';
    private const EMAIL = 'fpd-newsletter@example.com';

    private string $mailHook = '';
    private string $logHook = '';
    private int $mails = 0;
    /** @var string[] */
    private array $logs = [];
    private mixed $setting;
    private mixed $privacyTemplate;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/src/ParticipationForm.php';
        $this->mailHook = $this->api()->addHookBefore('WireMail::send', function (HookEvent $event) {
            $event->replace = true;
            $event->return = 1;
            $this->mails++;
        });
        $this->logHook = $this->api()->addHookBefore('WireLog::save', function (HookEvent $event) {
            $this->logs[] = (string)$event->arguments(1);
        });
        $this->setting = $this->module()->get('newsletterOptIn');
        $this->privacyTemplate = $this->module()->get('privacyTemplate');
        $this->module()->set('privacyTemplate', '');
    }

    protected function tearDown(): void
    {
        $this->module()->set('newsletterOptIn', $this->setting);
        $this->module()->set('privacyTemplate', $this->privacyTemplate);
        $this->api()->removeHook($this->mailHook);
        $this->api()->removeHook($this->logHook);
        $this->removeSeeds();
    }

    /** Stand-in for FrontendNewsletter that records the registrations */
    private function newsletter(?\Throwable $error = null): Module
    {
        return new class ($error) extends WireData implements Module {
            public array $subscribed = [];

            public function __construct(public ?\Throwable $error)
            {
                parent::__construct();
            }

            public static function getModuleInfo(): array
            {
                return ['title' => 'Newsletter', 'version' => '0.21.0'];
            }

            public function getOptIn(int|array $listIds = 0): InputCheckbox
            {
                $checkbox = new InputCheckbox('newsletter');
                $checkbox->setLabel('I would like the newsletter');
                return $checkbox;
            }

            public function subscribeOptIn(Form $form, array $data = []): bool
            {
                if (empty($form->getValue('newsletter'))) {
                    return false;
                }
                if ($this->error) {
                    throw $this->error;
                }
                $this->subscribed[] = $data;
                return true;
            }

            public function renderPrivacyDialog(): string
            {
                return '<dialog id="fnl-test-dialog"></dialog>';
            }
        };
    }

    /** The module with this stand-in, null: FrontendNewsletter is not installed */
    private function moduleWith(?Module $newsletter, bool $setting = true): FrontendPrizeDraw
    {
        $module = new class extends FrontendPrizeDraw {
            public ?Module $newsletter = null;

            public function getNewsletterModule(): ?Module
            {
                return $this->newsletter;
            }

            public function className($options = null)
            {
                return $options === null ? 'FrontendPrizeDraw' : parent::className($options);
            }
        };
        $this->api()->wire($module);
        foreach (array_keys(FrontendPrizeDraw::getDefaultConfig()) as $key) {
            $module->set($key, $this->module()->get($key));
        }
        $module->newsletter = $newsletter;
        $module->set('newsletterOptIn', $setting ? 1 : 0);
        return $module;
    }

    /** A form that was sent with valid values; isValid() fills the alert like FrontendForms does */
    private function sentForm(Page $draw, FrontendPrizeDraw $module, array $values = []): ParticipationForm
    {
        $form = new class ($draw, $module) extends ParticipationForm {
            public array $sent = [];

            public function isValid(): bool
            {
                $this->alert->setText($this->getSuccessMsg());
                $this->showForm = false;
                return true;
            }

            public function getValue(string $name): string|array|null
            {
                return $this->sent[str_replace($this->getID() . '-', '', $name)] ?? null;
            }
        };
        $form->sent = $values + ['gender' => 'Mr', 'firstname' => 'Max', 'lastname' => 'Doe', 'email' => self::EMAIL];
        return $form;
    }

    /** Send the form as a guest: for logged-in users (the tests run as superuser) the address of the account counts */
    private function submit(ParticipationForm $form): string
    {
        $users = $this->api('users');
        $current = $this->api('user');
        $users->setCurrentUser($users->getGuestUser());
        try {
            return $this->text($form->render());
        } finally {
            $users->setCurrentUser($current);
        }
    }

    private function text(string $html): string
    {
        return html_entity_decode($html, ENT_QUOTES, 'UTF-8');
    }

    private function assertNoCheckbox(FrontendPrizeDraw $module): void
    {
        $draw = $this->createDraw();
        $html = $module->render($draw);
        $this->assertStringContainsString('name="fpd-' . $draw->id . '-terms"', $html);
        $this->assertStringNotContainsString('name="fpd-' . $draw->id . '-newsletter"', $html);
        $this->assertStringNotContainsString('fnl-test-dialog', $html);
        $this->assertSame('', $module->getPrivacyPlaceholders($draw)['newsletterrule']);
        $this->assertStringNotContainsString('{newsletterrule}', $module->renderDataPrivacy($draw));
        $form = $this->sentForm($draw, $module, ['newsletter' => 'on']);
        $this->submit($form);
        $this->assertTrue($form->isRegistered(), 'the participation works as before');
        $this->assertSame(1, $this->mails, 'only the email of the prize draw');
    }

    public function testNotInstalled(): void
    {
        $this->assertNoCheckbox($this->moduleWith(null));
    }

    public function testSettingOff(): void
    {
        $this->assertSame(0, FrontendPrizeDraw::getDefaultConfig()['newsletterOptIn'], 'off by default');
        $newsletter = $this->newsletter();
        $this->assertNoCheckbox($this->moduleWith($newsletter, false));
        $this->assertSame([], $newsletter->subscribed);
    }

    public function testOnlyWithTheMethodGetOptIn(): void
    {
        $modules = $this->api('modules');
        $available = $modules->isInstalled('FrontendNewsletter') && method_exists($modules->get('FrontendNewsletter'), 'getOptIn');
        $this->assertSame($available, $this->module()->getNewsletterModule() !== null);
        $this->module()->set('newsletterOptIn', 1);
        $this->assertSame($available, $this->module()->hasNewsletterOptIn());
        $this->assertNotContains('FrontendNewsletter', array_map(fn($name) => preg_split('/[<>=]/', $name)[0], FrontendPrizeDraw::getModuleInfo()['requires']));
    }

    /** The setting is only shown if FrontendNewsletter is available */
    public function testSetting(): void
    {
        foreach ([[null, false], [$this->newsletter(), true]] as [$newsletter, $shown]) {
            $inputfields = $this->api()->wire(new \ProcessWire\InputfieldWrapper());
            $this->moduleWith($newsletter)->getModuleConfigInputfields($inputfields);
            $field = $inputfields->getChildByName('newsletterOptIn');
            $this->assertSame($shown, (bool)$field);
            $this->assertStringContainsString('{newsletterrule}', (string)$inputfields->getChildByName('privacyTemplate')->notes, 'hint for own texts');
        }
        $this->assertSame('checked', $field->attr('checked'));
        $this->assertStringContainsString('{newsletterrule}', (string)$field->notes);
    }

    public function testCheckboxBetweenPublicationAndTerms(): void
    {
        $module = $this->moduleWith($this->newsletter());
        $draw = $this->createDraw(['fpd_terms_page' => $this->api('pages')->get('/')]);
        $html = $module->render($draw);
        $position = fn(string $name): int => (int)strpos($html, 'name="fpd-' . $draw->id . '-' . $name . '"');
        $this->assertGreaterThan($position('publish'), $position('newsletter'));
        $this->assertGreaterThan($position('newsletter'), $position('terms'));
        $this->assertGreaterThan($position('terms'), $position('privacy'));
        preg_match('/<input[^>]*name="fpd-' . $draw->id . '-newsletter"[^>]*>/', $html, $input);
        $this->assertDoesNotMatchRegularExpression('/\s(checked|required)\b/', $input[0], 'voluntary and never preselected');
        $this->assertSame(4, substr_count($html, 'fpd-checkbox'), 'less space between all four checkboxes');
        $this->assertGreaterThan(strpos($html, '</form>'), strpos($html, 'fnl-test-dialog'), 'dialog after the form, also with an own page with terms');
        $this->assertStringNotContainsString('data-fpd-modal', $html);
    }

    public function testPrivacyNotice(): void
    {
        $draw = $this->createDraw();
        $sentence = $this->t('If you tick the newsletter checkbox, we also use your email address and, insofar as the newsletter asks for them, your name and your salutation to send you the newsletter. This is voluntary and has no influence on the participation or the chance of winning. Details can be found in the data protection notice of the newsletter.');
        $this->assertStringContainsString($sentence, $this->text($this->moduleWith($this->newsletter())->renderDataPrivacy($draw)));
        $this->assertStringNotContainsString($sentence, $this->text($this->moduleWith(null)->renderDataPrivacy($draw)));
    }

    public function testNotTicked(): void
    {
        $newsletter = $this->newsletter();
        $form = $this->sentForm($this->createDraw(), $this->moduleWith($newsletter));
        $this->submit($form);
        $this->assertTrue($form->isRegistered());
        $this->assertSame([], $newsletter->subscribed);
    }

    public function testTicked(): void
    {
        $newsletter = $this->newsletter();
        $draw = $this->createDraw();
        $form = $this->sentForm($draw, $this->moduleWith($newsletter), ['newsletter' => 'on', 'publish' => 'on']);
        $this->submit($form);
        $this->assertTrue($form->isRegistered());
        $this->assertSame([['gender' => $this->module()->asksGender() ? 'Mr' : '', 'firstname' => 'Max', 'lastname' => 'Doe', 'email' => self::EMAIL]], $newsletter->subscribed, 'no other data');
        // the prize draw does not store that the box was ticked
        $query = $this->api('database')->prepare('SELECT * FROM `' . \FrontendPrizeDraw\ParticipantRepository::TABLE . '` WHERE draw_id = ?');
        $query->execute([$draw->id]);
        $this->assertStringNotContainsStringIgnoringCase('newsletter"', (string)json_encode(array_diff_key($query->fetch(\PDO::FETCH_ASSOC), ['email' => 1])));
    }

    /** Nothing is saved: no newsletter, and the message says so instead of "Thank you" */
    public function testDraftPreview(): void
    {
        $draw = $this->createDraw();
        $draw->of(false);
        $draw->addStatus(Page::statusUnpublished);
        $this->api('pages')->save($draw, ['quiet' => true]);
        $newsletter = $this->newsletter();
        $form = $this->sentForm($this->api('pages')->getFresh($draw->id), $this->moduleWith($newsletter), ['newsletter' => 'on']);
        $html = $this->text($form->render());
        $this->assertFalse($form->isRegistered());
        $this->assertSame([], $newsletter->subscribed);
        $this->assertSame(0, $this->mails);
        $this->assertStringContainsString($this->t('Preview of a draft: the entry was not saved.', [], self::FORM), $html);
        $this->assertStringNotContainsString($this->t('Thank you for taking part!', [], self::FORM), $html);
    }

    /** The entry is refused (here: the address has already taken part) */
    public function testEntryNotSaved(): void
    {
        $draw = $this->createDraw();
        $this->addParticipant($draw->id, self::EMAIL);
        $newsletter = $this->newsletter();
        $form = $this->sentForm($draw, $this->moduleWith($newsletter), ['newsletter' => 'on']);
        $html = $this->submit($form);
        $this->assertFalse($form->isRegistered());
        $this->assertSame([], $newsletter->subscribed);
        $this->assertStringContainsString($this->t('Sorry, your entry could not be saved. Please try again later.', [], self::FORM), $html);
        $this->assertStringNotContainsString($this->t('Thank you for taking part!', [], self::FORM), $html);
    }

    /** Logged in: always the address of the account, even if the readonly field was manipulated */
    public function testLoggedInUser(): void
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
            $newsletter = $this->newsletter();
            $form = $this->sentForm($this->createDraw(), $this->moduleWith($newsletter), ['newsletter' => 'on', 'email' => 'other@example.com']);
            $form->render();
            $this->assertTrue($form->isRegistered());
            $this->assertSame('fpd-test-user@example.com', $newsletter->subscribed[0]['email']);
        } finally {
            $users->setCurrentUser($current);
            $users->delete($user);
        }
    }

    public function testErrorInTheNewsletterNeverPreventsTheParticipation(): void
    {
        $draw = $this->createDraw();
        $form = $this->sentForm($draw, $this->moduleWith($this->newsletter(new \RuntimeException('Duplicate entry ' . self::EMAIL))), ['newsletter' => 'on']);
        $html = $this->submit($form);
        $this->assertTrue($form->isRegistered());
        $this->assertSame(1, $this->module()->participants()->countByDraw($draw->id));
        $this->assertStringContainsString($this->t('Thank you for taking part!', [], self::FORM), $html);
        $log = implode("\n", $this->logs);
        $this->assertStringContainsString('error in FrontendNewsletter', $log);
        $this->assertStringContainsString('RuntimeException', $log);
        $this->assertStringNotContainsString(self::EMAIL, $log, 'no personal data');
    }

    // ------------------------------------------------------------------ with the real module FrontendNewsletter

    /** Double opt-in of the newsletter; the subscription stays when the prize draw is deleted */
    public function testWithFrontendNewsletter(): void
    {
        $newsletter = $this->module()->getNewsletterModule();
        if (!$newsletter) {
            $this->markTestSkipped('FrontendNewsletter 0.21.0 or newer is not installed.');
        }
        $subscribers = $newsletter->subscribers();
        $list = $subscribers->defaultListId();
        if ($subscribers->findByEmail($list, self::EMAIL)) {
            $this->markTestSkipped('The test address is already subscribed.');
        }
        // the test registration is not counted: afterwards the statistics are as they were before
        $table = \FrontendNewsletter\Statistics::TABLE;
        $database = $this->api('database');
        $statistics = $database->query("SELECT * FROM `$table`")->fetchAll(\PDO::FETCH_NUM);
        $this->module()->set('newsletterOptIn', 1);
        $draw = $this->createDraw();
        try {
            $html = $this->module()->render($draw);
            $this->assertStringContainsString('name="fpd-' . $draw->id . '-newsletter"', $html);
            $form = $this->sentForm($draw, $this->module(), ['newsletter' => 'on']);
            $html = $this->submit($form);
            $this->assertTrue($form->isRegistered());
            $this->assertStringContainsString($this->t('Thank you for taking part!', [], self::FORM), $html);
            $this->assertStringContainsString($newsletter->getOptInMessage(), $html, 'hint about the second email');
            $this->assertSame(2, $this->mails, 'one email of the prize draw, one of the newsletter');
            $this->assertNotNull($subscribers->findByEmail($list, self::EMAIL));
            $this->api('pages')->delete($draw, true);
            $this->assertSame(0, $this->module()->participants()->countByDraw($draw->id));
            $this->assertNotNull($subscribers->findByEmail($list, self::EMAIL), 'the subscription stays');
        } finally {
            $subscription = $subscribers->findByEmail($list, self::EMAIL);
            if ($subscription) {
                $subscribers->delete((int)$subscription['id']);
            }
            $database->exec("DELETE FROM `$table`");
            $query = $database->prepare("INSERT INTO `$table` (`day`, `list_id`, `metric`, `number`) VALUES (?, ?, ?, ?)");
            foreach ($statistics as $row) {
                $query->execute($row);
            }
        }
    }
}
