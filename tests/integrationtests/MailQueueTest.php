<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use FrontendPrizeDraw\Rules;
use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\HookEvent;
use ProcessWire\Page;

/**
 * Winner emails in batches: queue, batch size, interval, retries, cron heartbeat with LazyCron as fallback.
 * No email is really sent. Configuration and cache values are restored afterwards.
 */
final class MailQueueTest extends TestCase
{
    use SeedsDraw;

    private const CONFIG = ['batchSize', 'batchThreshold', 'batchPause', 'batchInterval', 'deleteAfterDays', 'reminderAfterHours', 'drawReminderAfterHours', 'escalateAfterDays', 'fallbackDrawAfterDays'];
    private const CACHE = [FrontendPrizeDraw::CACHE_HEARTBEAT, FrontendPrizeDraw::CACHE_LAST_BATCH, FrontendPrizeDraw::CACHE_DAILY_REPORT];

    /** @var \ProcessWire\WireMail[] */
    private array $mails = [];
    /** @var string[] subjects of the notifications to the manager */
    private array $managerMails = [];
    /** @var string[] email addresses whose sending fails */
    private array $failFor = [];
    private array $hookIds = [];
    private array $configBefore = [];
    private array $cacheBefore = [];

    protected function setUp(): void
    {
        $this->mails = [];
        $this->managerMails = [];
        $this->failFor = [];
        $this->hookIds[] = $this->api()->addHookBefore('WireMail::send', function (HookEvent $event) {
            $event->replace = true;
            $to = array_keys($event->object->to);
            $event->return = array_intersect($to, $this->failFor) ? 0 : 1;
            if ($event->return) {
                $this->mails[] = $event->object;
            }
        }, ['priority' => 200]);
        $this->hookIds[] = $this->api()->addHookBefore('FrontendPrizeDraw::notifyManager', function (HookEvent $event) {
            $event->replace = true;
            $event->return = true;
            $this->managerMails[] = (string)$event->arguments(1);
        });

        // ... and never remind real winners or draw their prizes again
        $this->hookIds[] = $this->api()->addHookBefore('FrontendPrizeDraw::processClaims', function (HookEvent $event) {
            $event->replace = true;
            $event->return = ['reminders' => 0, 'redraws' => 0];
        });

        $module = $this->module();
        foreach (self::CONFIG as $key) {
            $this->configBefore[$key] = $module->get($key);
        }
        foreach (self::CACHE as $key) {
            $this->cacheBefore[$key] = $this->api('cache')->get($key);
            $this->api('cache')->delete($key);
        }
        $module->set('batchSize', 3);
        $module->set('batchThreshold', 2);
        $module->set('batchPause', 0);
        $module->set('batchInterval', 1);
        // the cron tests run all scheduled tasks for all draws: never delete the data of real draws of the site
        $module->set('deleteAfterDays', 0);
        // ... and never send reminders to real participants
        $module->set('reminderAfterHours', 0);
        // ... and never remind the managers of real draws to draw the winners
        $module->set('drawReminderAfterHours', 0);
        // ... and never inform the superusers or draw the winners of real draws
        $module->set('escalateAfterDays', 0);
        $module->set('fallbackDrawAfterDays', 0);
    }

    protected function tearDown(): void
    {
        foreach ($this->hookIds as $id) {
            $this->api()->removeHook($id);
        }
        $this->hookIds = [];
        foreach ($this->configBefore as $key => $value) {
            $this->module()->set($key, $value);
        }
        foreach ($this->cacheBefore as $key => $value) {
            $value === null ? $this->api('cache')->delete($key) : $this->api('cache')->save($key, $value, \ProcessWire\WireCache::expireNever);
        }
        $this->removeSeeds();
    }

    /** An ended and drawn draw with $places winners */
    private function drawnDraw(int $places): Page
    {
        $draw = $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 60], [[1, null, '1st prize'], [2, $places, 'Other prize']]);
        $repository = $this->module()->participants();
        for ($i = 1; $i <= $places; $i++) {
            $token = bin2hex(random_bytes(8));
            $repository->add($draw->id, ['email' => "fpd-queue-$i-" . bin2hex(random_bytes(3)) . '@example.com', 'firstname' => "First$i", 'lastname' => "Last$i", 'token' => $token]);
            $repository->confirm($draw->id, $token);
        }
        $this->module()->drawWinners($draw);
        $this->managerMails = []; // "drawn"
        return $draw;
    }

    /** "Not won" emails: queued when the winners are informed, sent after the winner emails in the batches */
    public function testTheOtherParticipantsAreInformedInBatches(): void
    {
        $now = time();
        $draw = $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 60, 'fpd_mail_losers' => 1], [[1, 2, 'Prize']]);
        $repository = $this->module()->participants();
        for ($i = 1; $i <= 7; $i++) {
            $token = bin2hex(random_bytes(8));
            $repository->add($draw->id, ['email' => "fpd-other-$i-" . bin2hex(random_bytes(3)) . '@example.com', 'firstname' => "First$i", 'lastname' => "Last$i", 'token' => $token]);
            $repository->confirm($draw->id, $token);
        }
        $this->module()->drawWinners($draw);
        $draw = $this->api('pages')->getFresh($draw->id);

        $this->assertSame(['sent' => 2, 'queued' => 0], $this->module()->informWinners($draw), '2 winners: at once');
        $this->assertSame(['sent' => 0, 'queued' => 5], $repository->consolationStats($draw->id), 'the 5 others are queued');
        $this->assertCount(2, $this->mails);

        $this->assertSame(3, $this->module()->processMailQueue($now), '1st batch');
        $this->assertSame(2, $this->module()->processMailQueue($now + 70), '2nd batch');
        $this->assertSame(['sent' => 5, 'queued' => 0], $repository->consolationStats($draw->id));
        $winnerEmails = array_column($repository->winners($draw->id), 'email');
        foreach (array_slice($this->mails, 2) as $mail) {
            $this->assertNotContains(array_key_first($mail->to), $winnerEmails, 'never to a winner');
            $this->assertStringContainsString((string)$draw->title, $mail->subject);
        }
        $this->module()->informWinners($draw, false);
        $this->assertSame(0, $repository->consolationStats($draw->id)['queued'], 'only once');
    }

    public function testWithoutTheOptionTheOthersGetNoEmail(): void
    {
        $draw = $this->drawnDraw(2);
        $this->module()->participants()->add($draw->id, ['email' => 'fpd-other-' . bin2hex(random_bytes(3)) . '@example.com', 'firstname' => 'X', 'lastname' => 'Y', 'token' => 'fpd-' . bin2hex(random_bytes(8))]);
        $this->module()->informWinners($draw);
        $this->assertSame(['sent' => 0, 'queued' => 0], $this->module()->participants()->consolationStats($draw->id));
    }

    public function testUpToTheThresholdTheEmailsAreSentAtOnce(): void
    {
        $draw = $this->drawnDraw(2);
        $this->assertSame(['sent' => 2, 'queued' => 0], $this->module()->informWinners($draw));
        $this->assertCount(2, $this->mails);
    }

    public function testAboveTheThresholdTheEmailsAreSentInBatches(): void
    {
        $now = time();
        $draw = $this->drawnDraw(7);
        $this->assertSame(['sent' => 0, 'queued' => 7], $this->module()->informWinners($draw));
        $this->assertCount(0, $this->mails, 'nothing sent yet');

        $this->assertSame(3, $this->module()->processMailQueue($now), '1st batch');
        $this->assertSame(0, $this->module()->processMailQueue($now + 10), 'not before the interval');
        $this->assertSame(3, $this->module()->processMailQueue($now + 10, true), 'forced ("Send next batch now")');
        $this->assertSame([], $this->managerMails, 'the manager waits for the end of the queue');
        $this->assertSame(1, $this->module()->processMailQueue($now + 70), 'last batch');

        $this->assertCount(7, $this->mails);
        $this->assertSame(['sent' => 7, 'queued' => 0, 'failed' => 0, 'total' => 7], $this->module()->participants()->mailStats($draw->id));
        $this->assertSame([$this->t('The winners have been informed')], $this->managerMails, 'one email to the manager at the end');
        $this->assertSame(0, $this->module()->processMailQueue($now + 200), 'queue empty');
    }

    public function testFailedEmailsAreTriedThreeTimes(): void
    {
        $now = time();
        $draw = $this->drawnDraw(3);
        $winners = $this->module()->participants()->winners($draw->id);
        $this->failFor = [$winners[0]['email']];
        $this->module()->informWinners($draw); // 3 > threshold 2: queued

        $this->module()->processMailQueue($now);
        $this->module()->processMailQueue($now, true);
        $this->assertSame(1, $this->module()->participants()->mailStats($draw->id)['queued'], 'still queued after 2 attempts');
        $this->module()->processMailQueue($now, true);

        $this->assertSame(['sent' => 2, 'queued' => 0, 'failed' => 1, 'total' => 3], $this->module()->participants()->mailStats($draw->id));
        $this->assertSame([$this->t('The winners have been informed')], $this->managerMails);

        $this->failFor = [];
        $this->assertSame(['sent' => 1, 'queued' => 0], $this->module()->informWinners($draw), 'queued again: 1 is below the threshold, sent at once');
    }

    public function testLazyCronOnlyWorksWhileTheCronJobDoesNotRun(): void
    {
        $draw = $this->drawnDraw(4);
        $this->module()->informWinners($draw);
        $lazyCron = new \ReflectionMethod($this->module(), 'hookLazyCron');
        $cache = $this->api('cache');
        $cache->save(FrontendPrizeDraw::CACHE_DAILY_REPORT, date('Y-m-d'), \ProcessWire\WireCache::expireNever); // no daily reports in this test

        $cache->save(FrontendPrizeDraw::CACHE_HEARTBEAT, time() - 30, \ProcessWire\WireCache::expireNever);
        $this->assertSame(Rules::CRON_ACTIVE, $this->module()->getCronState());
        $lazyCron->invoke($this->module(), new HookEvent());
        $this->assertCount(0, $this->mails, 'the cron job is active: LazyCron does nothing');

        $cache->save(FrontendPrizeDraw::CACHE_HEARTBEAT, time() - 3600, \ProcessWire\WireCache::expireNever);
        $this->assertSame(Rules::CRON_FALLBACK, $this->module()->getCronState());
        $lazyCron->invoke($this->module(), new HookEvent());
        // only the emails to the winners of this draw: the other scheduled tasks may send emails about the real draws
        // of the site (e.g. statistics to their managers); every email is caught by the hook, nothing is sent
        $winners = array_column($this->module()->participants()->winners($draw->id), 'email');
        $ours = array_filter($this->mails, fn($mail) => (bool)array_intersect(array_keys($mail->to), $winners));
        $this->assertCount(3, $ours, 'the cron job stopped: LazyCron sends the next batch');
    }

    public function testCronJobRemembersItsHeartbeat(): void
    {
        $this->api('cache')->save(FrontendPrizeDraw::CACHE_DAILY_REPORT, date('Y-m-d'), \ProcessWire\WireCache::expireNever);
        $this->assertSame(Rules::CRON_NONE, $this->module()->getCronState());
        $result = $this->module()->runCron();
        $this->assertSame(['draws', 'fallbackDraws', 'mails', 'reports', 'deletions', 'reminders', 'drawReminders', 'escalations', 'claimReminders', 'claimRedraws', 'periodReports', 'prizeLimitMails', 'shipReminders'], array_keys($result));
        $this->assertSame(0, $result['fallbackDraws'], 'switched off in this test');
        $this->assertSame(0, $result['reminders'], 'switched off in this test');
        $this->assertSame(0, $result['deletions'], 'switched off in this test');
        $this->assertSame(Rules::CRON_ACTIVE, $this->module()->getCronState());
    }

    public function testCronKey(): void
    {
        $key = $this->module()->getCronKey();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $key);
        $this->assertSame($key, $this->module()->getCronKey(), 'stays the same');
        $this->assertStringEndsWith('?fpd_cron=' . $key, $this->module()->getCronUrl());
    }

    /** Unconfirmed participants get one reminder 24 hours after the registration, as long as the winners are not drawn */
    public function testReminderToConfirmTheParticipation(): void
    {
        $this->module()->set('reminderAfterHours', 24);
        $now = time();
        $draw = $this->createDraw(['fpd_start' => $now - 3 * 86400, 'fpd_end' => $now + 86400]);
        $drawn = $this->createDraw(['fpd_start' => $now - 3 * 86400, 'fpd_end' => $now + 86400]);
        $repository = $this->module()->participants();
        $email = 'fpd-remind-' . bin2hex(random_bytes(3)) . '@example.com';
        $repository->add($draw->id, ['email' => $email, 'firstname' => 'Rita', 'lastname' => 'R', 'token' => \FrontendPrizeDraw\Rules::hashToken(bin2hex(random_bytes(32)))], $now - 25 * 3600);
        $repository->add($draw->id, ['email' => 'fpd-fresh-' . bin2hex(random_bytes(3)) . '@example.com', 'token' => \FrontendPrizeDraw\Rules::hashToken(bin2hex(random_bytes(32)))], $now - 3600);
        $repository->add($drawn->id, ['email' => 'fpd-drawn-' . bin2hex(random_bytes(3)) . '@example.com', 'token' => \FrontendPrizeDraw\Rules::hashToken(bin2hex(random_bytes(32)))], $now - 25 * 3600);
        $drawn->of(false);
        $drawn->set('fpd_drawn_at', $now - 60);
        $this->api('pages')->save($drawn, ['quiet' => true]);

        $page = $this->api('pages')->get('/');
        $this->module()->set('reminderAfterHours', 24);
        $only = new \ProcessWire\PageArray();
        $only->add($draw);
        $only->add($this->api('pages')->getFresh($drawn->id));
        // without a page that shows the draw the reminder needs the page of the form: use the home page as that page
        $this->api('database')->prepare('UPDATE `' . \FrontendPrizeDraw\ParticipantRepository::TABLE . '` SET `page_id` = ' . (int)$page->id . ' WHERE `email` = ' . $this->api('database')->quote($email))->execute();

        $this->assertSame(1, $this->module()->sendReminders($now, $only), 'only Rita: older than 24 hours, draw not drawn yet');
        $mail = end($this->mails);
        $this->assertSame([$email], array_keys($mail->to));
        $this->assertStringContainsString('Rita', $mail->body);
        $this->assertMatchesRegularExpression('/fpd_confirm=[0-9a-f]{64}/', $mail->body, 'a new confirmation link');
        $this->assertSame(0, $this->module()->sendReminders($now + 3600, $only), 'only one reminder');

        preg_match('/fpd_confirm=([0-9a-f]{64})/', $mail->body, $match);
        $this->assertNotNull($repository->confirm($draw->id, \FrontendPrizeDraw\Rules::hashToken($match[1])), 'the link of the reminder confirms');

        $this->module()->set('reminderAfterHours', 0);
        $this->assertSame(0, $this->module()->sendReminders($now, $only), 'switched off');
    }
}
