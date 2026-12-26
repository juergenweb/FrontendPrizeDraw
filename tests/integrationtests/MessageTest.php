<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use FrontendPrizeDraw\ParticipantRepository;
use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\HookEvent;
use ProcessWire\Page;
use ProcessWire\WireException;

/**
 * Message of the prize draw managers to the participants: queue, batches, language of the participant, test email,
 * history and the card on the management page. Only seeded test draws; no email is really sent.
 * Configuration and cache values are restored afterwards.
 */
final class MessageTest extends TestCase
{
    use SeedsDraw;

    private const CONFIG = ['batchSize', 'batchThreshold', 'batchPause', 'batchInterval'];
    private const ROLE = 'fpd-test-msg-manager';

    /** @var \ProcessWire\WireMail[] */
    private array $mails = [];
    private array $hookIds = [];
    private array $configBefore = [];
    private ?array $adminRolesBefore = null;
    private mixed $lastBatchBefore = null;

    protected function setUp(): void
    {
        $this->pauseLazyCron();
        $this->mails = [];
        $this->hookIds[] = $this->api()->addHookBefore('WireMail::send', function (HookEvent $event) {
            $event->replace = true;
            $event->return = 1;
            $this->mails[] = $event->object;
        }, ['priority' => 200]);
        $module = $this->module();
        foreach (self::CONFIG as $key) {
            $this->configBefore[$key] = $module->get($key);
        }
        $this->lastBatchBefore = $this->api('cache')->get(FrontendPrizeDraw::CACHE_LAST_BATCH);
        $module->set('batchSize', 3);
        $module->set('batchThreshold', 2);
        $module->set('batchPause', 0);
        $module->set('batchInterval', 1);
    }

    protected function tearDown(): void
    {
        $this->resumeLazyCron();
        foreach ($this->hookIds as $id) {
            $this->api()->removeHook($id);
        }
        $this->hookIds = [];
        foreach ($this->configBefore as $key => $value) {
            $this->module()->set($key, $value);
        }
        $cache = $this->api('cache');
        $this->lastBatchBefore === null ? $cache->delete(FrontendPrizeDraw::CACHE_LAST_BATCH)
            : $cache->save(FrontendPrizeDraw::CACHE_LAST_BATCH, $this->lastBatchBefore, \ProcessWire\WireCache::expireNever);
        if ($this->adminRolesBefore !== null) {
            $this->setAdminRoles($this->adminRolesBefore);
            $this->adminRolesBefore = null;
        }
        $this->api('input')->get->offsetUnset('id');
        $this->removeSeeds();
        foreach ($this->api('users')->find('name^=fpd-test-msg-, include=all') as $user) {
            $this->api('users')->delete($user);
        }
    }

    public static function tearDownAfterClass(): void
    {
        $roles = \ProcessWire\wire('roles');
        $role = $roles->get(self::ROLE);
        if ($role->id) {
            $roles->delete($role);
        }
    }

    /** Roles of the prize draw managers, as after saving the module configuration (restored in tearDown()) */
    private function setAdminRoles(array $roles): void
    {
        $this->adminRolesBefore ??= (array)$this->module()->get('adminRoles');
        $this->module()->set('adminRoles', $roles);
        $method = new \ReflectionMethod($this->module(), 'updateFieldSettings');
        $method->invoke($this->module());
    }

    /** A draw with $confirmed confirmed participants and one unconfirmed participant */
    private function drawWithParticipants(int $confirmed, array $values = []): Page
    {
        $draw = $this->createDraw($values);
        $repository = $this->module()->participants();
        for ($i = 1; $i <= $confirmed; $i++) {
            $token = bin2hex(random_bytes(8));
            $repository->add($draw->id, ['email' => "fpd-msg-$i-" . bin2hex(random_bytes(3)) . '@example.com', 'firstname' => "First$i", 'lastname' => "Last$i", 'token' => $token]);
            $repository->confirm($draw->id, $token);
        }
        $repository->add($draw->id, ['email' => 'fpd-msg-pending-' . bin2hex(random_bytes(3)) . '@example.com', 'firstname' => 'Pending', 'lastname' => 'Person', 'token' => bin2hex(random_bytes(8))]);
        return $draw;
    }

    private function message(string $group = 'confirmed'): array
    {
        return ['subject' => [0 => 'Technical problem in {title}'], 'body' => [0 => '<p>Hello {firstname}, the form was offline for an hour.</p>'], 'group' => $group];
    }

    public function testTheMessageIsSentInBatches(): void
    {
        $now = time();
        $draw = $this->drawWithParticipants(4);
        $module = $this->module();
        $repository = $module->participants();
        $module->saveMessageDraft($draw, $this->message());
        $this->assertSame('Technical problem in {title}', $module->getMessageDraft($draw)['subject'][0], 'the draft is kept');

        $result = $module->sendMessage($draw, $this->message(), $now);
        $this->assertSame(4, $result['recipients'], 'only the confirmed participants');
        $this->assertSame(3, $result['sent'], 'the first batch at once');
        $this->assertSame(1, $repository->countQueuedMessages($draw->id));
        $this->assertNotSame('', $module->messageBlocker($draw), 'no second message while the first one is being sent');
        $this->assertSame([], $module->getMessageDraft($draw), 'the draft is removed');

        $this->assertSame(1, $module->processMailQueue($now + 70), 'the rest with the next batch');
        $this->assertSame(0, $repository->countQueuedMessages($draw->id));
        $this->assertSame('', $module->messageBlocker($draw));

        $this->assertCount(4, $this->mails);
        $recipients = [];
        foreach ($this->mails as $mail) {
            $recipients[] = array_key_first($mail->to);
            $this->assertSame('Technical problem in FrontendPrizeDraw test', $mail->subject, 'placeholders in the subject');
            $this->assertMatchesRegularExpression('/Hello First\d, the form was offline/', $mail->body, 'placeholders in the text');
            $this->assertMatchesRegularExpression('/Hello First\d, the form was offline/', (string)$mail->bodyHTML);
            $this->assertStringNotContainsString(FrontendPrizeDraw::WITHDRAW_PARAM, $mail->body, 'only the message, no link to withdraw');
        }
        $this->assertCount(4, array_unique($recipients), 'every participant once');
        foreach ($recipients as $email) {
            $this->assertStringStartsNotWith('fpd-msg-pending-', $email, 'not to the unconfirmed participant');
        }

        $history = $module->getMessageHistory($draw);
        $this->assertCount(1, $history);
        $this->assertSame('Technical problem in {title}', $history[0]['subject']);
        $this->assertSame(['confirmed', 4], [$history[0]['group'], $history[0]['recipients']]);

        // a second message to all, also the unconfirmed participant
        $this->mails = [];
        $result = $module->sendMessage($draw, ['subject' => [0 => 'Second'], 'body' => [0 => '<p>Again</p>'], 'group' => 'all'], $now + 200);
        $this->assertSame(5, $result['recipients']);
        $this->assertCount(2, $module->getMessageHistory($draw));
        $this->assertSame('Second', $module->getMessageHistory($draw)[0]['subject'], 'newest first');
    }

    public function testNoMessageWithoutTextOrRecipients(): void
    {
        $draw = $this->drawWithParticipants(1);
        try {
            $this->module()->sendMessage($draw, ['subject' => [0 => 'Only a subject'], 'body' => [0 => '<p>&nbsp;</p>']]);
            $this->fail('no text');
        } catch (WireException $e) {
            $this->assertSame($this->t('Please enter the subject and the text of the message (at least in the default language).'), $e->getMessage());
        }
        // a subject of more than 200 characters: neither a test email nor the message
        $long = ['subject' => [0 => 'Short', 1 => str_repeat('x', 201)]] + $this->message();
        foreach (['sendMessage', 'sendTestMessage'] as $method) {
            try {
                $this->module()->$method($draw, $long);
                $this->fail('subject too long: ' . $method);
            } catch (WireException $e) {
                $this->assertSame(sprintf($this->t('The subject of the message can have at most %d characters.'), 200), $e->getMessage());
            }
        }
        try {
            $this->module()->sendMessage($draw, $this->message('winners'));
            $this->fail('no winners yet');
        } catch (WireException $e) {
            $this->assertSame($this->t('There are no participants in this group.'), $e->getMessage());
        }
        $this->assertSame([], $this->module()->getMessageHistory($draw));
        $this->assertCount(0, $this->mails);
    }

    public function testNoMessageInADraft(): void
    {
        $draw = $this->createDraw();
        $draw->of(false);
        $draw->addStatus(Page::statusUnpublished);
        $this->api('pages')->save($draw, ['quiet' => true]);
        $draw = $this->api('pages')->getFresh($draw->id);
        $this->assertSame($this->t('The prize draw is a draft: there are no participants yet. Test emails are possible.'), $this->module()->messageBlocker($draw));
        $this->expectException(WireException::class);
        $this->module()->sendMessage($draw, $this->message());
    }

    public function testTestEmailGoesToTheManager(): void
    {
        $user = $this->api('users')->add('fpd-test-msg-' . bin2hex(random_bytes(3)));
        $user->of(false);
        $user->email = 'manager@example.com';
        $role = $this->api('roles')->get(self::ROLE)->id ? $this->api('roles')->get(self::ROLE) : $this->api('roles')->add(self::ROLE);
        $user->addRole($role);
        $this->api('users')->save($user);
        $this->setAdminRoles([self::ROLE]);
        $draw = $this->drawWithParticipants(2, ['fpd_admin' => $user]);

        $this->assertSame('manager@example.com', $this->module()->sendTestMessage($draw, $this->message()));
        $this->assertCount(1, $this->mails, 'only the test email');
        $this->assertSame(['manager@example.com'], array_keys($this->mails[0]->to));
        $this->assertStringContainsString('Hello ' . $this->t('Jane') . ', the form was offline', $this->mails[0]->body, 'sample participant');
        $this->assertSame(0, $this->module()->participants()->countQueuedMessages($draw->id), 'nothing is queued');
        $this->assertSame([], $this->module()->getMessageHistory($draw), 'not in the history');
    }

    /** Email to the partner company: questions go to the managers of the prize draw, otherwise to the contact address */
    public function testPartnerQuestionsGoToTheManagers(): void
    {
        $users = [];
        $role = $this->api('roles')->get(self::ROLE)->id ? $this->api('roles')->get(self::ROLE) : $this->api('roles')->add(self::ROLE);
        foreach (['manager@example.com', 'manager2@example.com'] as $email) {
            $user = $this->api('users')->add('fpd-test-partnerq-' . bin2hex(random_bytes(3)));
            $user->of(false);
            $user->email = $email;
            $user->addRole($role);
            $this->api('users')->save($user);
            $users[] = $user;
        }
        try {
            $this->setAdminRoles([self::ROLE]);
            $module = $this->module();
            $draw = $this->drawWithParticipants(1, ['fpd_admin' => $users[0]]);
            $this->assertSame(sprintf($this->t('If you have any questions, simply write to %s.'), 'manager@example.com'), $module->partnerQuestionsText($draw));
            $draw = $this->drawWithParticipants(1, ['fpd_admin' => $users]);
            $this->assertSame(sprintf($this->t('If you have any questions, simply write to %s.'), sprintf($this->t('%1$s or %2$s'), 'manager@example.com', 'manager2@example.com')), $module->partnerQuestionsText($draw));
            $draw = $this->drawWithParticipants(1);
            $contact = $module->getContactEmail();
            $this->assertSame($contact !== '' ? sprintf($this->t('If you have any questions, simply write to %s.'), $contact) : $this->t('If you have any questions, simply reply to this email.'),
                $module->partnerQuestionsText($draw), 'no manager: the contact address');
        } finally {
            foreach ($users as $user) {
                $this->api('users')->delete($user);
            }
        }
    }

    /** Test email of the cancellation: only to the manager, with the placeholders filled in; the draw is not cancelled */
    public function testTestEmailOfTheCancellation(): void
    {
        $user = $this->api('users')->add('fpd-test-cancel-' . bin2hex(random_bytes(3)));
        $user->of(false);
        $user->email = 'manager@example.com';
        $role = $this->api('roles')->get(self::ROLE)->id ? $this->api('roles')->get(self::ROLE) : $this->api('roles')->add(self::ROLE);
        $user->addRole($role);
        $this->api('users')->save($user);
        $this->setAdminRoles([self::ROLE]);
        $draw = $this->drawWithParticipants(2, ['fpd_admin' => $user]);

        $this->assertSame('manager@example.com', $this->module()->sendTestCancellation($draw, '<p>Sorry {firstname}, the <b>sponsor</b> withdrew.</p>'));
        $this->assertCount(1, $this->mails, 'only the test email, no participant is informed');
        $this->assertSame(['manager@example.com'], array_keys($this->mails[0]->to));
        $this->assertStringContainsString('[' . $this->t('TEST') . ']', $this->mails[0]->subject);
        $this->assertStringContainsString('Sorry ' . $this->t('Jane') . ', the sponsor withdrew.', $this->mails[0]->body, 'placeholders as in the real email');
        $this->assertStringContainsString('<b>sponsor</b>', (string)$this->mails[0]->bodyHTML, 'formatting');

        $fresh = $this->api('pages')->getFresh($draw->id);
        $this->assertFalse($this->module()->isCancelled($fresh), 'the draw is not cancelled');
        $this->assertSame('', (string)$fresh->getUnformatted('fpd_cancel_reason'), 'no reason stored');

        $this->expectException(WireException::class);
        $this->module()->sendTestCancellation($draw, '<p> </p>'); // no reason
    }

    /** Multi-language sites: every participant gets the message in the language of the registration */
    public function testMessageInTheLanguageOfTheParticipant(): void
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
        $draw = $this->createDraw();
        $repository = $this->module()->participants();
        foreach (['ola' => (int)$other->id, 'dora' => 0] as $name => $languageId) {
            $token = bin2hex(random_bytes(8));
            $repository->add($draw->id, ['email' => "fpd-msg-$name@example.com", 'firstname' => ucfirst($name), 'lastname' => 'X', 'token' => $token, 'language_id' => $languageId]);
            $repository->confirm($draw->id, $token);
        }
        $message = ['subject' => [0 => 'Standard subject', (int)$other->id => 'Other subject'], 'body' => [0 => '<p>Standard text</p>'], 'group' => 'confirmed'];
        $this->assertSame(2, $this->module()->sendMessage($draw, $message)['sent']);
        $subjects = [];
        foreach ($this->mails as $mail) {
            $subjects[array_key_first($mail->to)] = $mail->subject;
            $this->assertStringContainsString('Standard text', $mail->body, 'empty language: the text of the default language');
        }
        $this->assertSame('Other subject', $subjects['fpd-msg-ola@example.com']);
        $this->assertSame('Standard subject', $subjects['fpd-msg-dora@example.com']);
    }

    public function testCardOnTheManagementPage(): void
    {
        $draw = $this->drawWithParticipants(2);
        $this->module()->sendMessage($draw, $this->message('all'), time());
        $this->module()->saveMessageDraft($draw, ['subject' => [0 => 'Next subject'], 'body' => [0 => '<p>Next text</p>']]);
        $this->api('input')->get->id = $draw->id;
        $html = html_entity_decode($this->api('modules')->get('ProcessFrontendPrizeDraw')->executeDraw(), ENT_QUOTES, 'UTF-8');

        $this->assertStringContainsString('id="fpd-card-message"', $html);
        $this->assertStringContainsString('id="fpd-message-form"', $html);
        $this->assertStringContainsString('value="Next subject"', $html, 'the draft');
        $this->assertStringContainsString('Next text', $html);
        $this->assertStringContainsString(sprintf($this->tAdmin('All confirmed participants (%d)'), 2), $html);
        $this->assertStringContainsString(sprintf($this->tAdmin('All participants, also the unconfirmed ones (%d)'), 3), $html);
        $this->assertStringNotContainsString(sprintf($this->tAdmin('Only the winners (%d)'), 0), $html, 'no winners yet');
        $this->assertMatchesRegularExpression('/value="message" class="FpdBtn Fpd--teal" disabled data-confirm="/', $html, 'enabled by the script when the text is entered');
        $this->assertStringContainsString('message.js', implode(' ', iterator_to_array($this->api('config')->scripts)));
        $this->assertStringContainsString($this->tAdmin('Messages sent so far'), $html);
        $this->assertStringContainsString('Technical problem in {title}', $html, 'the history');
        $this->assertStringContainsString('3 (' . $this->tAdmin('all') . ')', $html);
    }
}
