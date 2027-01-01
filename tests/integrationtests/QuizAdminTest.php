<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ProcessWire\HookEvent;
use ProcessWire\Page;
use ProcessWire\User;

/**
 * Prize draw manager (notifications by email) and automatic draws.
 * Works with its own role and user, which are removed afterwards. No email is really sent.
 */
final class QuizAdminTest extends TestCase
{
    use SeedsDraw;

    private const ROLE = 'fpd-test-manager';

    /** @var \ProcessWire\WireMail[] */
    private array $mails = [];
    private string $hookId = '';
    private array $adminRolesBefore = [];
    private ?User $admin = null;

    protected function setUp(): void
    {
        $this->mails = [];
        $this->hookId = $this->api()->addHookBefore('WireMail::send', function (HookEvent $event) {
            $event->replace = true;
            $event->return = 1;
            $this->mails[] = $event->object;
        }, ['priority' => 200]);

        $role = $this->api('roles')->get(self::ROLE);
        if (!$role->id) {
            $role = $this->api('roles')->add(self::ROLE);
        }
        $user = $this->api('users')->add('fpd-test-admin-' . bin2hex(random_bytes(3)));
        $user->of(false);
        $user->email = 'manager@example.com';
        $user->addRole($role);
        $this->api('users')->save($user);
        $this->admin = $user;

        $this->adminRolesBefore = (array)$this->module()->get('adminRoles');
        $this->setAdminRoles([self::ROLE]);
    }

    protected function tearDown(): void
    {
        $this->api()->removeHook($this->hookId);
        $this->removeSeeds();
        foreach ($this->api('users')->find('name^=fpd-test-admin-, include=all') as $user) {
            $this->api('users')->delete($user);
        }
        $this->setAdminRoles($this->adminRolesBefore);
    }

    /** The role is removed once after all tests: deleting and adding it in every test would leave a stale role in the cache of $roles */
    public static function tearDownAfterClass(): void
    {
        $roles = \ProcessWire\wire('roles');
        $role = $roles->get(self::ROLE);
        if ($role->id) {
            $roles->delete($role);
        }
    }

    private function setAdminRoles(array $roles): void
    {
        $this->module()->set('adminRoles', $roles);
        $method = new \ReflectionMethod($this->module(), 'updateFieldSettings');
        $method->invoke($this->module()); // as after saving the module configuration
    }

    /** @return \ProcessWire\WireMail[] the emails to the prize draw manager */
    private function adminMails(): array
    {
        return array_values(array_filter($this->mails, fn($mail) => array_key_exists('manager@example.com', $mail->to)));
    }

    private function addConfirmedParticipants(Page $draw, int $count): void
    {
        $repository = $this->module()->participants();
        for ($i = 1; $i <= $count; $i++) {
            $token = bin2hex(random_bytes(8));
            $repository->add($draw->id, ['email' => "fpd-admin-$i-" . bin2hex(random_bytes(3)) . '@example.com', 'firstname' => "First$i", 'lastname' => "Last$i", 'token' => $token]);
            $repository->confirm($draw->id, $token);
        }
    }

    private function endedDraw(array $values = []): Page
    {
        return $this->createDraw(array_merge(['fpd_start' => time() - 7200, 'fpd_end' => time() - 60, 'fpd_admin' => $this->admin], $values));
    }

    // ------------------------------------------------------------------ prize draw manager

    public function testOnlyUsersWithAnAllowedRoleCanBeChosen(): void
    {
        $draw = $this->createDraw();
        $field = $this->api('fields')->get('fpd_admin');
        $selectable = $field->getInputfield($draw)->getSelectablePages($draw);
        $this->assertTrue($selectable->has($this->admin));
        $this->assertFalse($selectable->has($this->api('users')->get('guest')), 'guest has no other role');

        $this->setAdminRoles(['superuser']);
        $selectable = $this->api('fields')->get('fpd_admin')->getInputfield($draw)->getSelectablePages($draw);
        $this->assertFalse($selectable->has($this->admin), 'the role is no longer allowed');
    }

    public function testTheManagerMustStillHaveAnAllowedRole(): void
    {
        $draw = $this->createDraw(['fpd_admin' => $this->admin]);
        $this->assertTrue($draw->getUnformatted('fpd_admin')->has($this->admin), 'the prize draw manager was saved');
        $this->assertSame([$this->admin->id], array_map(fn($user) => $user->id, $this->module()->getManagers($draw)));
        $this->setAdminRoles(['superuser']);
        $this->assertSame([], $this->module()->getManagers($draw), 'no notifications any more');
        $this->assertSame([], $this->module()->getManagers($this->createDraw()), 'no prize draw manager chosen');
    }

    /** Several managers: every one gets the notifications, with their own name */
    public function testSeveralManagers(): void
    {
        $second = $this->api('users')->add('fpd-test-admin-' . bin2hex(random_bytes(3)));
        $second->of(false);
        $second->email = 'second@example.com';
        $second->addRole($this->api('roles')->get(self::ROLE));
        $this->api('users')->save($second);
        $noEmail = $this->api('users')->add('fpd-test-admin-' . bin2hex(random_bytes(3)));
        $noEmail->of(false);
        $noEmail->addRole($this->api('roles')->get(self::ROLE));
        $this->api('users')->save($noEmail);

        $field = $this->api('fields')->get('fpd_admin');
        $this->assertSame(\ProcessWire\FieldtypePage::derefAsPageArray, (int)$field->get('derefAsPage'), 'several users can be chosen');
        $this->assertSame('InputfieldAsmSelect', $field->get('inputfield'));

        $draw = $this->createDraw();
        $draw->of(false);
        $draw->fpd_admin->add($this->admin);
        $draw->fpd_admin->add($second);
        $draw->fpd_admin->add($noEmail);
        $draw->save('fpd_admin');
        $draw = $this->api('pages')->getFresh($draw->id);

        $this->assertSame([$this->admin->id, $second->id], array_map(fn($user) => $user->id, $this->module()->getManagers($draw)), 'only users with an email address');
        $this->assertTrue($this->module()->notifyDailyReport($draw, ['total' => 1, 'confirmed' => 1, 'eligible' => 1]));
        $recipients = array_map(fn($mail) => array_key_first($mail->to), $this->mails);
        $this->assertSame(['manager@example.com', 'second@example.com'], $recipients, 'one email per manager');
        $this->assertStringContainsString($second->name, $this->mails[1]->body, 'with the name of the manager');
        $this->assertSame('manager@example.com', $this->module()->getTestRecipient($draw), 'test emails: the first manager');
        $hint = 'So far there are not enough participants: {eligible} in the draw for {places} prize(s), {missing} still missing. We recommend promoting the prize draw, for example in a newsletter or on social media.';
        $this->assertStringContainsString($this->t($hint, ['eligible' => 1, 'places' => 3, 'missing' => 2]), $this->mails[0]->body, '1 participant for 3 prizes: recommend promoting the draw');

        $this->mails = [];
        $this->module()->notifyDailyReport($draw, ['total' => 4, 'confirmed' => 3, 'eligible' => 3]);
        $this->assertStringNotContainsString($this->t($hint, ['eligible' => 3, 'places' => 3, 'missing' => 0]), $this->mails[0]->body, 'as many participants as prizes: no hint');
    }

    public function testNotificationsWhenWinnersAreDrawnAndInformed(): void
    {
        $draw = $this->endedDraw();
        $this->addConfirmedParticipants($draw, 4);
        $this->module()->drawWinners($draw);
        $this->module()->sendWinnerMails($draw);

        $admin = $this->adminMails();
        $this->assertCount(2, $admin, 'drawn + informed');
        $this->assertStringContainsString((string)$draw->title, $admin[0]->subject);
        $this->assertStringContainsString($this->tLine("Hello {name},\n\n{count} winners of \"{title}\" have been drawn from {participants} participant(s):\n\n{winners}", 'count', ['count' => 3, 'participants' => 4, 'title' => (string)$draw->title]), $admin[0]->body);
        $this->assertStringContainsString($this->tLine("Hello {name},\n\n{sent} winners of \"{title}\" have been informed by email:\n\n{winners}", 'sent', ['sent' => 3, 'title' => (string)$draw->title]), $admin[1]->body);
        $this->assertStringContainsString('draw/?id=' . $draw->id . '#fpd-card-winners', $admin[0]->body, 'link to the drawn winners');
        $this->assertStringContainsString('draw/?id=' . $draw->id . '#fpd-card-winner-emails', $admin[1]->body, 'link to the winner emails');

        // one winner: singular
        $this->mails = [];
        $this->assertTrue($this->module()->notifyWinnersDrawn($draw, [$this->module()->participants()->winners($draw->id)[0]], 35));
        $this->assertStringContainsString($this->tLine("Hello {name},\n\n{count} winner of \"{title}\" has been drawn from {participants} participant(s):\n\n{winners}", 'count', ['count' => 1, 'participants' => 35, 'title' => (string)$draw->title]), $this->adminMails()[0]->body, 'singular');
        $this->mails = [];
        $this->assertTrue($this->module()->notifyWinnersInformed($draw, [$this->module()->participants()->winners($draw->id)[0]], []));
        $this->assertStringContainsString($this->tLine("Hello {name},\n\n{sent} winner of \"{title}\" has been informed by email:\n\n{winners}", 'sent', ['sent' => 1, 'title' => (string)$draw->title]), $this->adminMails()[0]->body, 'informed: singular');

        // both emails list the winners with place, name, email and prize
        foreach ($this->module()->participants()->winners($draw->id) as $winner) {
            $line = sprintf('%d. %s %s <%s>', $winner['place'], $winner['firstname'], $winner['lastname'], $winner['email']);
            $this->assertStringContainsString($line, $admin[0]->body, 'drawn: ' . $line);
            $this->assertStringContainsString($line, $admin[1]->body, 'informed: ' . $line);
            $this->assertStringContainsString(htmlspecialchars($line), $admin[1]->bodyHTML, 'escaped in the HTML version');
        }
        $this->assertStringContainsString('1. First', $admin[0]->body);
        $this->assertStringContainsString('– 1st prize', $admin[0]->body, 'the prize as text');
        $this->assertStringContainsString('– 2nd prize', $admin[0]->body, 'the prize without its link');
    }

    public function testNoNotificationsWithoutManager(): void
    {
        $draw = $this->endedDraw(['fpd_admin' => null]);
        $this->addConfirmedParticipants($draw, 2);
        $this->module()->drawWinners($draw);
        $this->module()->sendWinnerMails($draw);
        $this->assertCount(0, $this->adminMails());
    }

    public function testStatisticsEmailOnTheChosenWeekdays(): void
    {
        $friday = strtotime('next friday 12:00');
        $running = $this->createDraw(['fpd_admin' => $this->admin, 'fpd_start' => $friday - 3 * 86400, 'fpd_end' => $friday + 3600]); // also running on Thursday
        $this->addConfirmedParticipants($running, 3);
        $this->createDraw(['fpd_admin' => $this->admin, 'fpd_start' => $friday - 10 * 86400, 'fpd_end' => $friday - 5 * 86400]); // ended, not drawn yet
        $this->createDraw(['fpd_admin' => $this->admin, 'fpd_start' => $friday - 10 * 86400, 'fpd_end' => $friday - 5 * 86400, 'fpd_drawn_at' => $friday - 4 * 86400]); // drawn
        $this->createDraw(['fpd_admin' => $this->admin, 'fpd_start' => $friday + 3600, 'fpd_end' => $friday + 7200]); // not started yet
        $this->createDraw(['fpd_admin' => $this->admin, 'fpd_start' => $friday - 3 * 86400, 'fpd_end' => $friday + 3600, 'fpd_drawn_at' => $friday - 86400]); // drawn, end moved into the future afterwards

        $this->module()->sendDailyReports($friday);
        $about = fn(Page $draw) => array_values(array_filter($this->adminMails(), fn($mail) => preg_match('/[?&]id=' . $draw->id . '\\b/', $mail->body)));
        $this->assertCount(1, $this->adminMails(), 'Friday (default): only while the form is shown, not before the start, not after the end, not once the winners are drawn');
        $this->assertCount(1, $about($running));
        $this->assertMatchesRegularExpression('/' . preg_quote($this->t('This message is only for information about the progress of the registrations for this prize draw.'), '/') . '\R\R' . preg_quote($this->t('Manage the prize draw'), '/') . ': /', $about($running)[0]->body, 'the hint as own paragraph before the link');
        $this->assertStringContainsString($this->tLine("Hello {name},\n\nthe current numbers of \"{title}\":\n\nParticipants in total: {total}\nConfirmed: {confirmed}\nIn the draw (confirmed and correct answer): {eligible}\n\nParticipation ends on {end}.", 'confirmed', ['confirmed' => 3]), $about($running)[0]->body);

        $this->mails = [];
        $this->module()->sendDailyReports($friday - 86400);
        $this->assertCount(0, $this->adminMails(), 'Thursday: no statistics email');

        // all weekdays checked = daily
        $field = $this->api('fields')->get('fpd_report_days');
        $this->assertNotNull($field, 'field of the weekdays');
        $options = $field->type->getOptions($field);
        $this->assertCount(7, $options, 'Monday to Sunday');
        $running->of(false);
        $running->set('fpd_report_days', array_map(fn($option) => (int)$option->id, iterator_to_array($options)));
        $running->save('fpd_report_days');
        $running = $this->api('pages')->getFresh($running->id);
        $this->assertSame(range(1, 7), $this->module()->getReportDays($running));
        $this->api('pages')->uncacheAll(); // the cron job finds the draws again (in a new request, as in real life)
        $this->module()->sendDailyReports($friday - 86400);
        $this->assertCount(1, $this->adminMails(), 'daily: also on Thursday');

        // switched off: no statistics email at all
        $running->of(false);
        $running->set('fpd_report_off', 1);
        $running->save('fpd_report_off');
        $this->api('pages')->uncacheAll();
        $this->mails = [];
        $this->module()->sendDailyReports($friday);
        $this->module()->sendDailyReports($friday - 86400);
        $this->assertCount(0, $about($this->api('pages')->getFresh($running->id)), 'no statistics email when it is switched off');
    }

    /** Nobody draws: after 3 days one email to the superusers, after 7 days the module draws the winners itself */
    public function testEscalationAndFallbackDraw(): void
    {
        $module = $this->module();
        $since = $module->get('escalationSince');
        $now = time();
        $draw = $this->createDraw(['fpd_admin' => $this->admin, 'fpd_start' => $now - 10 * 86400, 'fpd_end' => $now - 3600]);
        $this->addConfirmedParticipants($draw, 2);
        $empty = $this->createDraw(['fpd_admin' => $this->admin, 'fpd_start' => $now - 10 * 86400, 'fpd_end' => $now - 3600]);
        $draws = new \ProcessWire\PageArray();
        $draws->import([$draw, $empty]); // only the test draws, never the real ones of the site
        $cache = $this->api('cache');
        foreach ($draws as $d) {
            $cache->delete(\ProcessWire\FrontendPrizeDraw::CACHE_ESCALATED . $d->id);
        }
        // one fake superuser, so that no real superuser of the site is involved
        $super = $this->api('users')->add('fpd-test-admin-super-' . bin2hex(random_bytes(3))); // deleted in tearDown()
        $super->of(false);
        $super->email = 'super@example.com';
        $this->api('users')->save($super);
        $superHook = $this->api()->addHookAfter('FrontendPrizeDraw::getSuperusers', fn(HookEvent $event) => $event->return = [$super]);
        $superMails = fn() => array_values(array_filter($this->mails, fn($mail) => array_key_exists('super@example.com', $mail->to)));

        try {
            $module->set('escalationSince', 0);
            $end = (int)$draw->getUnformatted('fpd_end');
            $this->assertSame(3, $module->getEscalateAfterDays(), '3 days by default');
            $this->assertSame(7, $module->getFallbackDrawAfterDays(), '7 days by default');
            $this->assertSame($end + 3 * 86400, $module->getEscalationTime($draw));
            $this->assertSame($end + 7 * 86400, $module->getFallbackDrawTime($draw));

            $this->assertSame(0, $module->sendEscalations($now + 2 * 86400, $draws), 'not yet');
            $this->assertSame(1, $module->sendEscalations($now + 3 * 86400, $draws), 'only the draw with participants');
            $this->assertCount(1, $superMails());
            $body = $superMails()[0]->body;
            $this->assertStringContainsString('manager@example.com', $body, 'the managers are named');
            $this->assertStringContainsString($this->t('If nobody draws the winners, they are drawn automatically on {fallback} (provided that the automatic draw works technically).', ['fallback' => date('d.m.Y H:i', $end + 7 * 86400)]), $body);
            $this->assertSame(0, $module->sendEscalations($now + 4 * 86400, $draws), 'only once');

            $this->assertSame(0, $module->runFallbackDraws($now + 6 * 86400, $draws), 'not yet');
            $this->mails = [];
            $this->assertSame(1, $module->runFallbackDraws($now + 7 * 86400, $draws), 'the draw without participants stays blocked');
            $this->api('pages')->uncacheAll();
            $fresh = $this->api('pages')->getFresh($draw->id);
            $this->assertNotEmpty($fresh->getUnformatted('fpd_drawn_at'), 'drawn');
            $this->assertNotEmpty($module->participants()->winners((int)$draw->id));
            $subject = $this->t('The winners were drawn automatically');
            $this->assertNotEmpty(array_filter($this->adminMails(), fn($mail) => str_contains($mail->subject, $subject)), 'the managers are told why');
            $this->assertNotEmpty(array_filter($superMails(), fn($mail) => str_contains($mail->subject, $subject)), 'the superusers too');
            $this->assertSame(0, $module->getFallbackDrawTime($fresh), 'drawn: nothing to do any more');

            $module->set('escalationSince', $now);
            $this->assertSame($now + 7 * 86400, $module->getFallbackDrawTime($empty), 'draws that ended before the update count from the installation');
            $module->set('fallbackDrawAfterDays', 0);
            $this->assertSame(0, $module->getFallbackDrawTime($empty), '0 = off');
        } finally {
            $module->set('escalationSince', $since);
            $module->set('fallbackDrawAfterDays', 7);
            $this->api()->removeHook($superHook);
            foreach ([$draw, $empty] as $d) {
                $cache->delete(\ProcessWire\FrontendPrizeDraw::CACHE_ESCALATED . $d->id);
            }
        }
    }

    public function testReminderToDrawTheWinners(): void
    {
        $now = time();
        $manual = $this->createDraw(['fpd_admin' => $this->admin, 'fpd_start' => $now - 5 * 86400, 'fpd_end' => $now - 25 * 3600]);
        $this->addConfirmedParticipants($manual, 2);
        $automatic = $this->createDraw(['fpd_admin' => $this->admin, 'fpd_auto_draw' => 1, 'fpd_start' => $now - 5 * 86400, 'fpd_end' => $now - 25 * 3600]);
        $this->addConfirmedParticipants($automatic, 1);
        $empty = $this->createDraw(['fpd_admin' => $this->admin, 'fpd_start' => $now - 5 * 86400, 'fpd_end' => $now - 25 * 3600]);
        $recent = $this->createDraw(['fpd_admin' => $this->admin, 'fpd_start' => $now - 5 * 86400, 'fpd_end' => $now - 23 * 3600]); // ended less than 24 hours ago
        $this->addConfirmedParticipants($recent, 1);
        $drawn = $this->createDraw(['fpd_admin' => $this->admin, 'fpd_start' => $now - 5 * 86400, 'fpd_end' => $now - 25 * 3600, 'fpd_drawn_at' => $now - 3600]);
        $draws = new \ProcessWire\PageArray();
        $draws->import([$manual, $automatic, $empty, $recent, $drawn]); // only the test draws, never the real ones of the site
        $cache = $this->api('cache');
        foreach ($draws as $draw) {
            $cache->delete(\ProcessWire\FrontendPrizeDraw::CACHE_DRAW_REMINDER . $draw->id);
        }
        $about = fn(Page $draw) => array_values(array_filter($this->adminMails(), fn($mail) => preg_match('/[?&]id=' . $draw->id . '\\b/', $mail->body)));

        try {
            $this->assertSame(24, $this->module()->getDrawReminderAfterHours(), '24 hours by default');
            $this->assertSame(3, $this->module()->sendDrawReminders($now, $draws));
            $this->assertStringContainsString($this->tLine("Hello {name},\n\nthe participation in \"{title}\" ended on {end}, but the winners have not been drawn yet. {eligible} participant(s) are waiting for the draw.\n\nPlease draw the winners.\n\nYou get this reminder every day until the winners have been drawn.", 'eligible', ['eligible' => 2, 'title' => $manual->title, 'end' => date('d.m.Y H:i', (int)$manual->getUnformatted('fpd_end'))]), $about($manual)[0]->body, 'manual draw');
            $this->assertStringContainsString($this->tLine("Hello {name},\n\nthe participation in \"{title}\" ended on {end}. The winners should have been drawn automatically, but this has not happened yet. Probably the cron job is not running or the draw is blocked.\n\n{eligible} participant(s) are waiting for the draw. Please check the prize draw and draw the winners manually if necessary.\n\nYou get this reminder every day until the winners have been drawn.", 'eligible', ['eligible' => 1]), $about($automatic)[0]->body, 'automatic draw that did not happen');
            $this->assertCount(1, $about($empty), 'no participants: one email');
            $this->assertStringContainsString($this->tLine("Hello {name},\n\nthe participation in \"{title}\" ended on {end}. Nobody is in the draw (confirmed and, if there is a prize question, with the correct answer), so no winners can be drawn.\n\nYou will not get any more reminders for this prize draw.", 'title', ['title' => $empty->title, 'end' => date('d.m.Y H:i', (int)$empty->getUnformatted('fpd_end'))]), $about($empty)[0]->body);
            $this->assertCount(0, $about($recent), 'not yet 24 hours after the end');
            $this->assertCount(0, $about($drawn), 'already drawn');

            $this->mails = [];
            $this->assertSame(0, $this->module()->sendDrawReminders($now + 1800, $draws), 'not again on the same day (and the draw that ended 23 hours ago is still not due)');

            $this->assertSame(3, $this->module()->sendDrawReminders($now + 86400, $draws), 'again after 24 hours, now also the draw that ended later');
            $this->assertCount(0, $about($empty), 'no participants: no more emails');
            $this->assertCount(1, $about($recent));

            $this->mails = [];
            $manual->of(false);
            $manual->fpd_drawn_at = $now + 86400;
            $manual->save('fpd_drawn_at');
            $this->api('pages')->uncacheAll();
            $draws = new \ProcessWire\PageArray();
            foreach ([$manual, $automatic, $empty, $recent, $drawn] as $draw) {
                $draws->add($this->api('pages')->getFresh($draw->id));
            }
            $this->module()->sendDrawReminders($now + 2 * 86400, $draws);
            $this->assertCount(0, $about($manual), 'drawn: no more reminders');
            $this->assertCount(1, $about($automatic), 'every day until it is drawn');

            $this->module()->set('drawReminderAfterHours', 0);
            $this->assertSame(0, $this->module()->sendDrawReminders($now + 3 * 86400, $draws), '0 = off');
        } finally {
            $this->module()->set('drawReminderAfterHours', 24);
            foreach ([$manual, $automatic, $empty, $recent, $drawn] as $draw) {
                $cache->delete(\ProcessWire\FrontendPrizeDraw::CACHE_DRAW_REMINDER . $draw->id);
            }
        }
    }

    public function testCancelADraw(): void
    {
        $draw = $this->createDraw(['fpd_admin' => $this->admin]);
        $this->addConfirmedParticipants($draw, 2);
        $repository = $this->module()->participants();
        $repository->add($draw->id, ['email' => 'fpd-admin-pending-' . bin2hex(random_bytes(3)) . '@example.com', 'firstname' => 'Pending', 'lastname' => 'P', 'token' => bin2hex(random_bytes(8))]);

        try {
            $this->module()->cancelDraw($draw, '<p>&nbsp;</p>');
            $this->fail('a reason is required');
        } catch (\ProcessWire\WireException $e) {
            $this->assertFalse($this->module()->isCancelled($this->api('pages')->getFresh($draw->id)), 'not cancelled without a reason');
        }

        $this->mails = [];
        $this->assertSame(2, $this->module()->cancelDraw($draw, '<p>Sorry {firstname}, the <strong>sponsor</strong> withdrew. {gender}</p><script>alert(1)</script>'));
        $participantMails = array_values(array_filter($this->mails, fn($mail) => str_starts_with((string)array_key_first($mail->to), 'fpd-admin-')));
        $this->assertCount(2, $participantMails, 'only the confirmed participants get the email');
        $this->assertStringContainsString('Sorry First', $participantMails[0]->body, 'placeholders, plain text');
        $this->assertStringContainsString('<strong>sponsor</strong>', $participantMails[0]->bodyHTML, 'the formatted reason');
        $this->assertCount(1, $this->adminMails(), 'the manager is informed');

        $draw = $this->api('pages')->getFresh($draw->id);
        $this->assertTrue($this->module()->isCancelled($draw));
        $this->assertStringNotContainsString('<script', (string)$draw->getUnformatted('fpd_cancel_reason'), 'the reason is purified');
        $this->assertSame(['sent' => 2, 'queued' => 0], $repository->consolationStats($draw->id));
        $html = $this->module()->render($draw);
        $this->assertStringContainsString('fpd-cancel-reason', $html, 'the reason instead of the form');
        $this->assertStringNotContainsString('{gender}', $html, 'no placeholder on the page');
        $this->assertStringNotContainsString('{firstname}', $html);
        $this->assertStringNotContainsString('fpd-form-', $html);
        $this->assertStringContainsString('class="fpd-prizedraw fpd-prizedraw--cancelled"', $html, 'wrapper with the status class');
        $this->assertStringContainsString('<div class="fpd-cancelled">', $html, 'the notice in its own container');
        $this->assertNotEmpty($this->module()->drawBlockers($draw), 'nothing to draw any more');
        $this->assertTrue($this->module()->canDeletePersonalData($draw), 'the data can be deleted after the cancellation');
        try {
            $this->module()->cancelDraw($draw, '<p>Again</p>');
            $this->fail('only once');
        } catch (\ProcessWire\WireException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }

    public function testManyParticipantsOfACancelledDrawAreInformedInBatches(): void
    {
        $draw = $this->createDraw(['fpd_admin' => $this->admin]);
        $this->addConfirmedParticipants($draw, 3);
        $threshold = $this->module()->get('batchThreshold');
        $this->module()->set('batchThreshold', 2);
        try {
            $this->mails = [];
            $this->assertSame(3, $this->module()->cancelDraw($draw, '<p>The sponsor withdrew.</p>'));
            $this->assertSame(['sent' => 0, 'queued' => 3], $this->module()->participants()->consolationStats($draw->id), 'more than the threshold: in the queue of the cron job');
            $this->assertCount(1, $this->mails, 'only the manager at once');
        } finally {
            $this->module()->set('batchThreshold', $threshold);
        }
    }

    // ------------------------------------------------------------------ test emails

    public function testTestEmailsGoToTheManager(): void
    {
        $draw = $this->createDraw(['fpd_admin' => $this->admin]);
        $this->assertSame('manager@example.com', $this->module()->getTestRecipient($draw));

        $this->assertSame(23, $this->module()->sendTestMails($draw));

        $this->assertCount(23, $this->mails);
        foreach ($this->mails as $mail) {
            $this->assertSame(['manager@example.com'], array_keys($mail->to), 'every email goes to the manager');
            $this->assertStringStartsWith('[TEST] ', $mail->subject);
        }
        $bodies = implode("\n", array_map(fn($mail) => $mail->body, $this->mails));
        $this->assertStringContainsString($this->tFirstFixedLine("Hello {firstname},\n\nthank you for taking part in \"{title}\".\n\nPlease confirm your email address: click the following link and then the button on the page that opens. Only then is your participation complete. Only confirmed entries take part in the draw:\n\n{confirmlink}\n\nIf you did not take part or no longer want to take part, you can withdraw your participation with the following link. Your data will then be deleted at once and you will not receive any further emails about this prize draw.\n\n{withdrawlink}\n\nIf you do nothing and ignore this email, you will receive one more reminder that your email address has not been confirmed yet."), $bodies, 'confirmation');
        $this->assertStringContainsString('1st prize', $bodies, 'winner email with the prize of place 1');
        $this->assertStringContainsString($this->tLine("Hello {name},\n\nthe current numbers of \"{title}\":\n\nParticipants in total: {total}\nConfirmed: {confirmed}\nIn the draw (confirmed and correct answer): {eligible}\n\nParticipation ends on {end}.", 'confirmed', ['confirmed' => 38]), $bodies, 'daily report');
        $this->assertStringContainsString($this->tLine("The winners of \"{title}\" could not be drawn automatically:\n\n{reasons}", 'title', ['title' => (string)$draw->title]), $bodies, 'automatic draw failed');

        $this->assertStringContainsString($this->tLine("Hello {name},\n\nthe participation in \"{title}\" ended on {end}, but the winners have not been drawn yet. {eligible} participant(s) are waiting for the draw.\n\nPlease draw the winners.\n\nYou get this reminder every day until the winners have been drawn.", 'eligible', ['eligible' => 35, 'title' => (string)$draw->title, 'end' => date('d.m.Y H:i', (int)$draw->getUnformatted('fpd_end'))]), $bodies, 'reminder to draw the winners');
        $cancel = $this->t("Hello {firstname},\n\nunfortunately we had to cancel the prize draw \"{title}\". The reason:\n\n{reason}\n\nAll the personal data you gave us will of course be deleted within the next {deletiondays} days.\n\nThank you for your understanding.");
        $sentence = current(array_filter(explode("\n\n", $cancel), fn($part) => str_contains($part, '{deletiondays}')));
        $this->assertStringContainsString(str_replace('{deletiondays}', (string)($this->module()->getDeleteAfterDays() ?: 30), $sentence), $bodies, 'cancellation email: the deletion with the number of days');
        $this->assertStringContainsString($this->t('Unfortunately our sponsor has withdrawn at short notice, so the prizes are no longer available.'), $bodies, 'cancellation email with the sample reason');
        $this->assertFalse($this->module()->isCancelled($this->api('pages')->getFresh($draw->id)), 'the test does not cancel the draw');
        $this->assertSame(0, $this->module()->participants()->countByDraw($draw->id), 'nothing is stored');
        $this->assertSame(0, (int)$this->api('pages')->getFresh($draw->id)->getUnformatted('fpd_drawn_at'));

        $this->mails = [];
        $this->module()->notifyWinnersDrawn($draw, [], 1);
        $this->assertStringStartsWith('[' . (string)$draw->title . ']', $this->mails[0]->subject, 'normal emails have no TEST prefix afterwards');
    }

    /** Only the chosen test emails are sent */
    public function testChosenTestEmails(): void
    {
        $draw = $this->createDraw(['fpd_admin' => $this->admin]);
        $this->assertCount(23, $this->module()->getTestMailTypes(), 'one checkbox per email');
        $this->assertSame(2, $this->module()->sendTestMails($draw, null, ['winner', 'drawreminder', 'unknown']));
        $this->assertCount(2, $this->mails);
        $this->assertStringContainsString('1st prize', $this->mails[0]->body, 'the winner email');
        $this->mails = [];
        $this->assertSame(0, $this->module()->sendTestMails($draw, null, []), 'none chosen: nothing');
        $this->assertCount(0, $this->mails);
    }

    public function testTestEmailsWithoutManagerToAGivenAddress(): void
    {
        $draw = $this->createDraw();
        $this->assertSame(23, $this->module()->sendTestMails($draw, 'someone@example.com'), 'the manager emails are sent as well');
        foreach ($this->mails as $mail) {
            $this->assertSame(['someone@example.com'], array_keys($mail->to));
        }
    }

    /** The page editor of a draw (also a new one) has the button for the test emails */
    public function testTestEmailsButtonInThePageEditor(): void
    {
        $draw = $this->createDraw(['fpd_admin' => $this->admin]);
        $box = $this->module()->buildTestMailsInputfield($draw);
        $this->assertSame('fpd_testmails_box', $box->attr('name'));
        $this->assertStringContainsString('name="fpd_testmails"', $box->value);
        $this->assertStringContainsString('data-fpd-testmails', $box->value);
        $this->assertStringContainsString('manager@example.com', $box->value);
        $this->assertSame(23, preg_match_all('/name="fpd_testmail_types\[\]" value="[a-z]+" checked/', $box->value), 'the same checkboxes as on the management page');
        $this->assertStringContainsString('data-fpd-mailpicker-all checked', $box->value);
        $this->assertStringContainsString('data-fpd-mailpicker-button', $box->value, 'the button that is disabled without a chosen email');

        $this->assertSame(23, $this->module()->sendTestMailsFromEditor($draw), 'sent after the editor was saved');
        $this->assertCount(23, $this->mails);

        $this->mails = [];
        $this->assertSame(2, $this->module()->sendTestMailsFromEditor($draw, ['winner', 'report', 'unknown']), 'only the chosen emails');
        $this->assertCount(2, $this->mails);
        $this->mails = [];
        $this->assertSame(0, $this->module()->sendTestMailsFromEditor($draw, []), 'none chosen: nothing');
        $this->assertCount(0, $this->mails);
    }

    /** The page editor shows the fields of a draw in groups (fieldsets), other fields stay where they are */
    public function testGroupsInThePageEditor(): void
    {
        $module = $this->module();
        $draw = $this->createDraw(['fpd_admin' => $this->admin]);
        $form = $draw->getInputfields();
        $form->add($module->buildTestMailsInputfield($draw));
        foreach ($module->buildPageInputfields($draw) as $inputfield) {
            $form->add($inputfield); // box "Page of the prize draw"
        }
        /** @var \ProcessWire\InputfieldMarkup $other a field of the site, not of the module */
        $other = $this->api('modules')->get('InputfieldMarkup');
        $other->attr('name', 'site_extra');
        $form->add($other);
        $module->groupEditorFields($form);

        $names = array_map(fn($f) => (string)$f->attr('name'), iterator_to_array($form->children()));
        $groups = array_values(array_filter($names, fn($n) => str_starts_with($n, 'fpd_group_')));
        $this->assertSame(array_keys(\ProcessWire\FrontendPrizeDraw::EDITOR_GROUPS), $groups, 'all groups in their order');
        $this->assertContains('site_extra', $names, 'other fields stay outside');
        $this->assertSame([], array_values(array_filter($names, fn($n) => str_starts_with($n, 'fpd_') && !str_starts_with($n, 'fpd_group_'))), 'no field of the module outside a group');

        $draw_group = $form->getChildByName('fpd_group_draw');
        $this->assertSame(['title', 'fpd_description', 'fpd_start', 'fpd_end'], array_map(fn($f) => (string)$f->attr('name'), iterator_to_array($draw_group->children())));
        $this->assertSame($form->getChildByName('fpd_group_mails'), $form->getChildByName('fpd_testmails_box')->parent, 'test emails with the texts');
        $this->assertSame(\ProcessWire\Inputfield::collapsedNo, $form->getChildByName('fpd_group_mails')->collapsed, 'on its own tab');
        $this->assertSame(\ProcessWire\Inputfield::collapsedNo, $form->getChildByName('fpd_group_participation')->collapsed);
        $this->assertSame('question', $form->getChildByName('fpd_group_question')->wrapAttr('data-fpd-tab'), 'tab of the group');
        $more = $form->getChildByName('fpd_more_participation');
        $this->assertSame($more, $form->getChildByName('fpd_min_age')->parent, 'rarely used fields in "More settings"');
        $this->assertSame($form->getChildByName('fpd_group_participation'), $more->parent);
        $this->assertSame(\ProcessWire\Inputfield::collapsedYes, $more->collapsed, 'collapsed: nothing entered');
        $this->assertSame("fpd_question!=''", $form->getChildByName('fpd_more_question')->showIf, 'only the hint of the question: same condition');
        $this->assertSame(34, (int)$form->getChildByName('fpd_claim_days')->columnWidth, 'short fields side by side');
        $this->assertStringContainsString('FpdCfg--pink', $form->getChildByName('fpd_group_participation')->wrapClass);
        $this->assertNotNull($form->getChildByName('fpd_question'), 'the fields can still be found by name');
    }

    /** Page editor: subject and text of an email in one fieldset, the text that is used without own text in grey */
    public function testEmailTextsOfADrawInThePageEditor(): void
    {
        $module = $this->module();
        $draw = $this->createDraw(['fpd_admin' => $this->admin, 'fpd_mail_winner_subject' => 'Own subject {title}']);
        $form = $draw->getInputfields();
        $module->groupEditorFields($form);
        $module->groupDrawMailFields($form);
        $mails = $form->getChildByName('fpd_group_mails');
        $definitions = $module->getMailDefinitions();
        $order = [];
        foreach (\ProcessWire\FrontendPrizeDraw::DRAW_MAIL_FIELDS as $key => $parts) {
            $fs = $form->getChildByName('fpd_mails_' . $key);
            $this->assertNotNull($fs, $key);
            $this->assertSame($mails, $fs->parent, 'inside the group of the emails');
            $order[] = 'fpd_mails_' . $key;
            $this->assertSame($module->getDrawMailHints()[$key], $fs->description, 'why this email can be changed per draw');
            foreach ($parts as $part => $name) {
                $inputfield = $form->getChildByName($name);
                $this->assertSame($fs, $inputfield->parent, "$key: subject and text together");
                $this->assertSame($definitions[$key]['parts'][$part][0], $inputfield->label, 'the part is named, the email by the fieldset');
                $this->assertSame($module->getMailText($key, $part), $inputfield->attr('placeholder'), 'the text that is used in light grey');
                $this->assertStringContainsString('data-fpd-insert-default', $inputfield->appendMarkup);
            }
        }
        $names = array_map(fn($f) => (string)$f->attr('name'), iterator_to_array($mails->children()));
        $this->assertSame($order, array_values(array_filter($names, fn($n) => str_starts_with($n, 'fpd_mails_'))), 'the emails in the order they are sent');
        $this->assertSame(['fpd_mails_winner', 'fpd_mails_loser'], $order, 'only the winner and the "not won" email per draw');
        $this->assertNull($form->getChildByName('fpd_mails_optin'), 'the confirmation email only in the module configuration');
        $this->assertSame(\ProcessWire\Inputfield::collapsedNo, $form->getChildByName('fpd_mails_winner')->collapsed, 'own text: open');
        $this->assertSame(\ProcessWire\Inputfield::collapsedYes, $form->getChildByName('fpd_mails_loser')->collapsed, 'no own text: collapsed');
        $this->assertSame('fpd_mail_losers=1', (string)$form->getChildByName('fpd_mails_loser')->getSetting('showIf'), 'only if the other participants are informed');
    }

    /** "Not won" email: the link to the winners only if a published page shows the draw */
    public function testConsolationMailWithoutAPageHasNoWinnersLink(): void
    {
        $draw = $this->createDraw();
        $this->assertNull($this->module()->getDrawPage($draw), 'no page shows the new draw');
        $this->assertTrue($this->module()->sendConsolationMail($draw, ['email' => 'other@example.com', 'firstname' => 'Max', 'lastname' => 'Mustermann']));
        $mail = end($this->mails);
        $this->assertStringNotContainsString('{winnerslink}', $mail->body);
        $this->assertStringNotContainsString(trim((string)strstr($this->t('You can see who has won on the page of the prize draw: {winnerslink}'), '{winnerslink}', true)), $mail->body);
    }

    /** Module configuration: only single-line text fields of the user template can be chosen for first and last name */
    public function testUserTextFieldsForTheNameMapping(): void
    {
        $options = $this->module()->getUserTextFields();
        $this->assertArrayNotHasKey('email', $options, 'no email field');
        $this->assertArrayNotHasKey('pass', $options, 'no password');
        $this->assertArrayNotHasKey('roles', $options, 'no page field');
        foreach (array_keys($options) as $name) {
            $type = $this->api('fields')->get($name)->type;
            $this->assertInstanceOf(\ProcessWire\FieldtypeText::class, $type, $name);
            $this->assertNotInstanceOf(\ProcessWire\FieldtypeTextarea::class, $type, $name);
        }
    }

    /** Without the field "Prize draw" (renderComplete(1234)): the page is known from the registrations */
    public function testThePageIsKnownFromTheRegistrations(): void
    {
        $draw = $this->createDraw();
        $home = $this->api('pages')->get('/');
        $this->module()->participants()->add($draw->id, ['email' => 'fpd-page-' . bin2hex(random_bytes(3)) . '@example.com', 'firstname' => 'P', 'page_id' => $home->id]);
        $this->assertSame([$home->id], array_map(fn($page) => $page->id, $this->module()->getShowingPages($draw)));
        $this->assertSame($home->id, $this->module()->getDrawPage($draw)?->id, 'the emails link to this page');
    }

    /** {image}: the image of the prize in the HTML version of the winner email, not in the text version */
    public function testWinnerEmailWithThePrizeImage(): void
    {
        $draw = $this->createDraw();
        $file = sys_get_temp_dir() . '/fpd-test-prize-' . bin2hex(random_bytes(3)) . '.png';
        $gd = imagecreatetruecolor(1600, 800);
        imagepng($gd, $file);
        try {
            $draw->of(false);
            $item = $draw->getUnformatted('fpd_prizes')->first();
            $item->of(false);
            $item->getUnformatted('fpd_prize_image')->add($file);
            $item->save();
            $draw = $this->api('pages')->getFresh($draw->id);
            $this->assertNotNull($this->module()->getPrizeForPlace($draw, 1)['image'], 'the prize has an image');

            $this->assertTrue($this->module()->sendWinnerMail($draw, ['email' => 'winner@example.com', 'firstname' => 'Max', 'lastname' => 'Mustermann', 'place' => 1]));
            $mail = end($this->mails);
            $this->assertMatchesRegularExpression('#<img src="https?://[^"]+/site/assets/files/[^"]+\.png" alt="[^"]*" width="' . \ProcessWire\FrontendPrizeDraw::MAIL_IMAGE_WIDTH . '"#', $mail->bodyHTML, 'absolute URL of the smaller copy');
            $this->assertStringNotContainsString('<img', $mail->body);
            $this->assertStringNotContainsString('{image}', $mail->body);

            // on the page: a smaller copy with width and height
            $this->assertMatchesRegularExpression('#<img class="fpd-prize-image" src="[^"]*/site/assets/files/[^"]+\.png" alt="[^"]*" width="' . \ProcessWire\FrontendPrizeDraw::PAGE_IMAGE_WIDTH . '" height="400"#', $this->module()->renderPrizes($draw));
        } finally {
            @unlink($file);
        }
    }

    // ------------------------------------------------------------------ automatic deletion

    /** Only the test draws are passed: the real draws of the site are never touched */
    private function runDeletions(array $draws, int $now): int
    {
        $list = new \ProcessWire\PageArray();
        foreach ($draws as $draw) {
            $list->add($this->api('pages')->getFresh($draw->id));
        }
        return $this->module()->runAutomaticDeletions($now, $list);
    }

    public function testPersonalDataIsDeletedAutomatically(): void
    {
        $before = $this->module()->get('deleteAfterDays');
        $this->module()->set('deleteAfterDays', 2);
        try {
            $draw = $this->endedDraw(['fpd_claim_days' => 0]); // without confirmation of the prize (see the next test)
            $this->addConfirmedParticipants($draw, 2);
            $this->module()->drawWinners($draw);
            $this->module()->sendWinnerMails($draw);
            $this->mails = [];
            $end = (int)$draw->getUnformatted('fpd_end');
            $this->assertSame($end + 2 * 86400, $this->module()->getAutoDeleteTime($this->api('pages')->getFresh($draw->id)));

            $this->assertSame(0, $this->runDeletions([$draw], $end + 86400), 'not before the time');
            $this->assertSame(2, $this->module()->participants()->countByDraw($draw->id));

            $this->assertSame(1, $this->runDeletions([$draw], $end + 2 * 86400 + 60));
            $this->assertSame(0, $this->module()->participants()->countByDraw($draw->id));
            $fresh = $this->api('pages')->getFresh($draw->id);
            $this->assertGreaterThan(0, (int)$fresh->getUnformatted('fpd_deleted_at'));
            $this->assertSame(0, $this->module()->getAutoDeleteTime($fresh), 'done');
            $this->assertCount(1, $this->adminMails(), 'the manager is informed');
            $this->assertStringContainsString($this->tLine("The personal data of {count} participant(s) of \"{title}\" was deleted automatically, {days} day(s) after the end of participation.\n\nOnly the anonymous statistics are kept.", 'count', ['count' => 2, 'days' => 2, 'title' => (string)$draw->title]), $this->adminMails()[0]->body);
            $this->assertSame(0, $this->runDeletions([$draw], $end + 3 * 86400), 'only once');
        } finally {
            $this->module()->set('deleteAfterDays', $before);
        }
    }

    /** The automatic deletion waits until every winner has confirmed the prize (or the prize was drawn again) and it was sent */
    public function testTheAutomaticDeletionWaitsForTheConfirmationOfThePrizes(): void
    {
        $before = $this->module()->get('deleteAfterDays');
        $beforeShipping = $this->module()->get('trackShipping');
        $this->module()->set('deleteAfterDays', 1);
        $this->module()->set('trackShipping', 1);
        try {
            $draw = $this->endedDraw(); // 14 days to confirm
            $this->addConfirmedParticipants($draw, 1);
            $this->module()->drawWinners($draw);
            $this->module()->sendWinnerMails($draw);
            $later = (int)$draw->getUnformatted('fpd_end') + 2 * 86400;
            $this->assertSame(0, $this->runDeletions([$draw], $later), 'the winner has not confirmed yet');
            $this->assertContains($this->t('Not all winners have confirmed their prize yet.'), $this->module()->autoDeleteBlockers($draw));
            $winner = $this->module()->participants()->winners($draw->id)[0];
            $this->assertTrue($this->module()->claimPrize($draw, $winner, ['street' => 'Main Street 1', 'zip' => '1010', 'city' => 'Vienna', 'phone' => '+43 1 234567']));
            $this->assertSame(0, $this->runDeletions([$draw], $later), 'confirmed, but not sent yet: the address is still needed');
            $this->assertSame([$this->t('Not all confirmed prizes have been marked as sent yet.')], $this->module()->autoDeleteBlockers($draw));
            $this->assertTrue($this->module()->participants()->markShipped((int)$draw->id, (int)$winner['id'], true));
            $this->assertSame(1, $this->runDeletions([$draw], $later), 'confirmed and sent: the data can be deleted');
        } finally {
            $this->module()->set('deleteAfterDays', $before);
            $this->module()->set('trackShipping', $beforeShipping);
        }
    }

    /**
     * The password field (Password of FrontendForms) asks for the existing password: no rules and no requirements text
     * for a new password, so that an older or shorter password still works
     */
    private function assertExistingPasswordField(string $html): void
    {
        $this->assertSame(1, preg_match('/<input[^>]*type="password"[^>]*>/', $html, $match));
        $this->assertStringNotContainsString('minlength', $match[0]);
        $this->assertStringNotContainsString('pattern', $match[0]);
        $this->assertStringContainsString('required', $match[0]);
        $this->assertStringNotContainsString('The password must be at least', $html);
        $this->assertStringNotContainsString('Das Passwort muss mindestens', $html);
    }

    /** The link of the managers in the email about the confirmation: mark the prize as sent with the password */
    public function testPrizeSentWithTheLinkInTheEmail(): void
    {
        $module = $this->module();
        $before = $module->get('trackShipping');
        $input = $this->api('input');
        $get = $input->get;
        $this->admin->of(false);
        $this->admin->pass = 'Fpd-Test-Pass-12345';
        $this->api('users')->save($this->admin);
        try {
            $module->set('trackShipping', 0);
            $draw = $this->endedDraw();
            $this->addConfirmedParticipants($draw, 2);
            $module->drawWinners($draw);
            $module->sendWinnerMails($draw);
            [$winner, $second] = $module->participants()->winners($draw->id);
            $this->mails = [];
            $this->assertTrue($module->claimPrize($draw, $second, ['street' => 'Main Street 2', 'zip' => '1010', 'city' => 'Vienna', 'phone' => '']));
            $this->assertStringNotContainsString(\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM, $this->adminMails()[0]->body, 'without "Mark prizes as sent": no link');

            $module->set('trackShipping', 1);
            $this->mails = [];
            $this->assertTrue($module->claimPrize($draw, $winner, ['street' => 'Main Street 1', 'zip' => '1010', 'city' => 'Vienna', 'phone' => '']));
            $url = $module->getShippedUrl($draw, $winner, $this->admin);
            $this->assertStringContainsString($url, $this->adminMails()[0]->body, 'the personal link of the manager');
            $this->assertStringContainsString('href="' . htmlspecialchars($url) . '"', $this->adminMails()[0]->bodyHTML);
            $this->assertMatchesRegularExpression('#<br><br><a href="' . preg_quote(htmlspecialchars($url), '#') . '">'
                . preg_quote(htmlspecialchars($this->t('Prize has been sent')), '#') . '</a>#', $this->adminMails()[0]->bodyHTML, 'a short link on its own line, not the long address');

            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            $token = $query[\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM];
            $get->set(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM, $draw->id);
            $get->set(\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM, $token);
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString('id="fpd-shippass-' . $draw->id . '"', $html, 'first the password');
            $this->assertExistingPasswordField($html);
            $this->assertStringNotContainsString('id="fpd-ship-' . $draw->id . '"', $html, 'not the form with the winners');
            foreach ([$winner, $second] as $row) {
                $this->assertStringNotContainsString($row['firstname'] . ' ' . $row['lastname'], $html, 'no winner before the password');
            }
            $this->assertStringNotContainsString('captcha', strtolower($html), 'no captcha');

            // the proof that the password was entered: only for this draw, this user and this password, not for ever
            $proof = $module->signShipAccess($draw, $this->admin);
            $this->assertTrue($module->verifyShipAccess($draw, $this->admin, $proof));
            $this->assertFalse($module->verifyShipAccess($draw, $this->admin, $proof . 'x'), 'changed');
            $this->assertFalse($module->verifyShipAccess($draw, $this->admin, ''), 'empty');
            $this->assertFalse($module->verifyShipAccess($draw, $this->admin, $proof, time() + 61 * 60), 'expired');
            $this->assertFalse($module->verifyShipAccess($draw, $this->api('users')->get('guest'), $proof), 'another user');
            $this->assertFalse($module->verifyShipAccess($this->createDraw(), $this->admin, $proof), 'another draw');
            $input->post->set('fpd-ship-' . $draw->id . '-access', $module->signShipAccess($draw, $this->admin, time() - 61 * 60));
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString('id="fpd-shippass-' . $draw->id . '"', $html, 'expired: the password again');
            $this->assertStringNotContainsString($winner['lastname'], $html);

            $input->post->set('fpd-ship-' . $draw->id . '-access', $module->signShipAccess($draw, $this->admin));
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString('id="fpd-ship-' . $draw->id . '"', $html, 'the form');
            $this->assertStringNotContainsString('type="password"', $html, 'the password only once');
            $this->assertStringContainsString($winner['firstname'] . ' ' . $winner['lastname'], $html, 'all open prizes');
            $this->assertStringContainsString($second['firstname'] . ' ' . $second['lastname'], $html);
            $this->assertMatchesRegularExpression('/value="' . $winner['id'] . '"[^>]*checked/', $html, 'the prize of the link is checked');
            $this->assertDoesNotMatchRegularExpression('/value="' . $second['id'] . '"[^>]*checked/', $html);
            $this->assertStringContainsString('name="fpd-ship-' . $draw->id . '-tracking' . $winner['id'] . '"', $html, 'an optional tracking number');
            $firstCarrier = (string)($module->getCarriers()[0]['name'] ?? '');
            if ($firstCarrier !== '') {
                $this->assertStringContainsString('name="fpd-ship-' . $draw->id . '-carrier' . $winner['id'] . '"', $html, 'the shipping company');
                $this->assertMatchesRegularExpression('/<option[^>]*value="' . preg_quote($firstCarrier, '/') . '"[^>]*selected/', $html, 'the first one is preselected');
            }
            $this->assertStringNotContainsString('captcha', strtolower($html), 'no captcha');
            $this->assertSame('shipped', $module->getLinkType($draw));
            $this->assertEmpty($module->participants()->get($draw->id, (int)$winner['id'])['shipped_at'], 'opening the link changes nothing');

            // wrong passwords: locked after 5, for all links of the user
            $userId = (int)$this->admin->id;
            for ($i = 1; $i <= \ProcessWire\FrontendPrizeDraw::SHIP_MAX_FAILURES; $i++) {
                $this->assertFalse($module->isShipPasswordLocked($userId));
                $this->assertFalse($module->checkShipPassword($userId, 'wrong'));
            }
            $this->assertTrue($module->isShipPasswordLocked($userId));
            $this->assertFalse($module->checkShipPassword($userId, 'Fpd-Test-Pass-12345'), 'locked: not even the right password');
            $this->api('cache')->delete('FrontendPrizeDraw.shiplock.user' . $userId);
            $this->assertFalse($module->checkShipPassword($userId, 'wrong'));
            $this->assertTrue($module->checkShipPassword($userId, 'Fpd-Test-Pass-12345'), 'the right password');
            $this->assertFalse($module->isShipPasswordLocked($userId));
            for ($i = 1; $i < \ProcessWire\FrontendPrizeDraw::SHIP_MAX_FAILURES; $i++) {
                $module->checkShipPassword($userId, 'wrong');
            }
            $this->assertFalse($module->isShipPasswordLocked($userId), 'the right password has reset the counter');
            $this->api('cache')->delete('FrontendPrizeDraw.shiplock.user' . $userId);

            // what the form does with the right password
            $this->assertTrue($module->markPrizeShipped($draw, (int)$winner['id'], true, $this->admin, ' 1Z999 '));
            $row = $module->participants()->get($draw->id, (int)$winner['id']);
            $this->assertNotEmpty($row['shipped_at']);
            $this->assertSame($this->admin->name, $row['shipped_by'], 'who marked it');
            $this->assertSame('1Z999', $row['tracking_number']);
            $this->assertStringContainsString('1Z999', $module->winnersCsv($draw), 'the tracking number in the CSV');
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString(sprintf($this->t('This prize has already been sent on %1$s by %2$s.'), date('d.m.Y'), $this->admin->name), $html, 'the others see who sent it');
            $this->assertStringNotContainsString('value="' . $winner['id'] . '"', $html, 'no longer in the list');
            $this->assertStringContainsString('value="' . $second['id'] . '"', $html, 'the other open prize');

            // the link for all open prizes (reminders): nothing checked
            parse_str((string)parse_url($module->getShippedUrl($draw, [], $this->admin), PHP_URL_QUERY), $query);
            $this->assertMatchesRegularExpression('/^0-' . $this->admin->id . '-/', $query[\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM]);
            $get->set(\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM, $query[\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM]);
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertMatchesRegularExpression('/value="' . $second['id'] . '"[^>]*checked/', $html, 'only one open prize: checked');

            // reminder about the open prize after some days, with the link for all open prizes
            $this->mails = [];
            $this->api('cache')->delete('FrontendPrizeDraw_shipReminder_' . $draw->id);
            $this->assertSame(0, $module->sendShipReminders(time()), 'not yet');
            $this->assertSame(1, $module->sendShipReminders(time() + 4 * 86400), 'after 3 days');
            $this->assertSame(0, $module->sendShipReminders(time() + 5 * 86400), 'not every day');
            $this->assertCount(1, $this->adminMails());
            $this->assertStringContainsString($second['firstname'] . ' ' . $second['lastname'], $this->adminMails()[0]->body);
            $this->assertStringNotContainsString($winner['firstname'] . ' ' . $winner['lastname'], $this->adminMails()[0]->body, 'only the open prizes');
            $this->assertStringContainsString($module->getShippedUrl($draw, [], $this->admin), $this->adminMails()[0]->body);
            $this->assertStringContainsString('<br><br><a href="' . htmlspecialchars($module->getShippedUrl($draw, [], $this->admin)) . '">' . htmlspecialchars($this->t('Mark prize as sent')) . '</a>', $this->adminMails()[0]->bodyHTML, 'HTML: a short link on its own line');
            $this->mails = [];
            $this->assertTrue($module->notifyOpenShipments($draw, [$second + ['claimed_at' => date('Y-m-d H:i:s')], $winner + ['claimed_at' => date('Y-m-d H:i:s')]]));
            $this->assertStringContainsString('>' . htmlspecialchars($this->t('Mark prizes as sent')) . '</a>', $this->adminMails()[0]->bodyHTML, 'several prizes: plural');
            $this->assertStringContainsString($this->t('Prizes not marked as sent yet'), $this->adminMails()[0]->subject);
            $this->api('cache')->delete('FrontendPrizeDraw_shipReminder_' . $draw->id);

            // invalid links
            $get->set(\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM, \FrontendPrizeDraw\Rules::shipToken($draw->id, (int)$winner['id'], (int)$this->admin->id, 'other secret'));
            $this->assertStringContainsString($this->t('This link is not valid (any more).'), html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8'));
            $draw->of(false);
            $draw->fpd_admin->removeAll();
            $draw->save('fpd_admin');
            $draw = $this->api('pages')->getFresh($draw->id);
            parse_str((string)parse_url($module->getShippedUrl($draw, $second, $this->admin), PHP_URL_QUERY), $query);
            $get->set(\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM, $query[\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM]);
            $this->assertStringContainsString($this->t('This link is not valid (any more).'), html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8'), 'no longer a manager of the draw');

            // marked as not sent: nobody
            $this->assertTrue($module->markPrizeShipped($draw, (int)$winner['id'], false));
            $this->assertNull($module->participants()->get($draw->id, (int)$winner['id'])['shipped_by']);
        } finally {
            $module->set('trackShipping', $before);
            $this->api('cache')->delete('FrontendPrizeDraw.shiplock.user' . $this->admin->id);
            if (isset($draw)) {
                $input->post->offsetUnset('fpd-ship-' . $draw->id . '-access');
            }
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM);
        }
    }

    /** Prizes sent by a partner company: the link sends name and address to the partner after a check */
    public function testDataOfTheWinnersIsSentToThePartner(): void
    {
        $module = $this->module();
        $before = $module->get('trackShipping');
        $beforeMail = $module->get('shippingMail');
        $input = $this->api('input');
        $get = $input->get;
        try {
            $module->set('trackShipping', 1);
            $module->set('shippingMail', 0); // no email to the winners about the shipping: only the emails to the partner count
            $draw = $this->endedDraw();
            $items = [];
            foreach ($module->getPrizes($draw) as $prize) {
                $items[] = $prize['item'];
            }
            // 1st prize: Muster GmbH with a stored address, 2nd-3rd prize: Other AG without email address
            $this->setPrizePartner($items[0], $this->addPartner('Muster GmbH', "Hauptstraße 9\n4020 Linz", 'partner@example.com'));
            $this->setPrizePartner($items[1], $this->addPartner('Other AG', "Ring 1\n1010 Wien", '', ['salutation' => 'mr', 'firstname' => 'Max', 'lastname' => 'Huber']));
            $draw = $this->api('pages')->getFresh($draw->id);
            $this->assertSame('partner@example.com', $module->getPrizeForPlace($draw, 1)['partner_email']);
            $this->assertSame('', $module->getPrizeForPlace($draw, 2)['partner_email']);

            $this->addConfirmedParticipants($draw, 3);
            $module->drawWinners($draw);
            $module->sendWinnerMails($draw);
            $winners = [];
            foreach ($module->participants()->winners($draw->id) as $row) {
                $winners[(int)$row['place']] = $row;
            }
            $this->mails = [];
            $claim = fn(int $place) => $this->assertTrue($module->claimPrize($draw, $winners[$place], ['street' => "Main Street $place", 'zip' => '1010', 'city' => 'Vienna', 'phone' => $place === 2 ? '+43 1 222' : '']));
            $claim(2);
            // not all winners of the partner have confirmed: a hint, sending is possible anyway
            $progress = $module->partnerProgress($draw, 'Other AG');
            $this->assertSame([2, 1], [$progress['total'], $progress['confirmed']]);
            $this->assertSame([(int)$winners[3]['id']], array_map(fn($row) => (int)$row['id'], $progress['pending']));
            // the email to the partner says that the addresses of the other winners follow
            $pendingText = $this->t('The addresses of the other winners will follow as soon as they have also confirmed their prize.');
            $mailsBefore = $this->mails;
            $this->assertTrue($module->sendPartnerMail($draw, 'partner2@example.com', [$module->participants()->get($draw->id, (int)$winners[2]['id'])]));
            $this->assertStringContainsString($pendingText, end($this->mails)->body);
            $this->mails = $mailsBefore;
            parse_str((string)parse_url($module->getShippedUrl($draw, $winners[2], $this->admin, true), PHP_URL_QUERY), $query2);
            $get->set(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM, $draw->id);
            $get->set(\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM, $query2[\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM]);
            $get->set(\ProcessWire\FrontendPrizeDraw::PARTNER_PARAM, 1);
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertExistingPasswordField($html);
            foreach ([2, 3] as $place) {
                $this->assertStringNotContainsString($winners[$place]['firstname'] . ' ' . $winners[$place]['lastname'], $html, 'no winner before the password');
            }
            $input->post->set('fpd-partner-' . $draw->id . '-access', $module->signShipAccess($draw, $this->admin));
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString(sprintf($this->t('%1$d of %2$d winners of %3$s have confirmed the prize. Not confirmed yet:'), 1, 2, 'Other AG'), $html);
            $this->assertStringContainsString($winners[3]['firstname'] . ' ' . $winners[3]['lastname'], $html, 'the open winner');
            $this->assertStringContainsString(sprintf($this->t('deadline: %s'), $module->formatDate(strtotime((string)$module->participants()->get($draw->id, (int)$winners[3]['id'])['claim_deadline']))), $html);
            $claim(1);
            $claim(3);
            $this->assertSame([], $module->partnerProgress($draw, 'Other AG')['pending']);
            $this->assertStringNotContainsString('fpd-partner-progress', $module->render($draw), 'all confirmed: no hint');
            // the link in the email to the managers opens the form for the partner
            $url = $module->getShippedUrl($draw, $winners[2], $this->admin, true);
            $this->assertStringContainsString(\ProcessWire\FrontendPrizeDraw::PARTNER_PARAM . '=1', $url);
            $bodies = implode("\n", array_map(fn($mail) => $mail->bodyHTML, $this->adminMails()));
            $this->assertStringContainsString('<a href="' . htmlspecialchars($url) . '">' . htmlspecialchars($this->t('Send the data to the partner')) . '</a>', $bodies);
            $name = $winners[2]['firstname'] . ' ' . $winners[2]['lastname'];
            $this->assertStringNotContainsString($name . "\n" . $name, implode("\n", array_map(fn($mail) => $mail->body, $this->adminMails())), 'the name only once (it is part of the address)');

            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            $get->set(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM, $draw->id);
            $get->set(\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM, $query[\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM]);
            $get->set(\ProcessWire\FrontendPrizeDraw::PARTNER_PARAM, 1);
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString('id="fpd-partner-' . $draw->id . '"', $html, 'the form for the partner');
            $this->assertStringContainsString('value="' . $winners[2]['id'] . '"', $html, 'the prize of the link');
            $this->assertStringContainsString('value="' . $winners[3]['id'] . '"', $html, 'the other open prize of the same partner');
            $this->assertStringNotContainsString('value="' . $winners[1]['id'] . '"', $html, 'not the prize of another partner');
            $this->assertMatchesRegularExpression('/value="' . $winners[2]['id'] . '"[^>]*checked/', $html);
            $this->assertStringContainsString($this->t('No email address is stored for this partner company.', [], 'src/PartnerForm.php'), $html);
            $this->assertMatchesRegularExpression('/value="manual"[^>]*checked/', $html, 'no stored address: transmit yourself');
            $this->assertStringContainsString('data-conditional-rules', $html, 'the email address only for the automatic transmission');
            $this->assertStringNotContainsString('type="password"', $html, 'the password only once');
            $this->assertStringNotContainsString(sprintf($this->t('(shipping by %s)'), 'Other AG'), $html, 'the partner is named in the question already');
            // rules: only the open prizes, only the two methods, length of the address
            $open = [(int)$winners[2]['id'] => ['label' => '2.', 'name' => 'A', 'partner' => 'P', 'winner' => $winners[2]]];
            $partnerForm = new \FrontendPrizeDraw\PartnerForm($draw, $open, 0, $this->api('users')->get('admin'), $module, '/', 'token', 'P', '');
            $rules = [];
            foreach ($partnerForm->getFormElements() as $element) {
                $rules[str_replace('fpd-partner-' . $draw->id . '-', '', (string)$element->getAttribute('name'))] = method_exists($element, 'getRules') ? $element->getRules() : [];
            }
            $this->assertSame([[(string)$winners[2]['id']]], $rules['winners']['subset']['options'] ?? null);
            $this->assertSame([['manual', 'email']], $rules['method']['in']['options'] ?? null);
            $this->assertSame([250], $rules['email']['lengthMax']['options'] ?? null);
            $this->assertEmpty($module->participants()->get($draw->id, (int)$winners[2]['id'])['shipped_at'], 'opening the link changes nothing');

            // the stored address of the partner is prefilled
            parse_str((string)parse_url($module->getShippedUrl($draw, $winners[1], $this->admin, true), PHP_URL_QUERY), $query1);
            $get->set(\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM, $query1[\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM]);
            $html1 = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertMatchesRegularExpression('/value="partner@example\.com"/', $html1);
            $this->assertMatchesRegularExpression('/value="email"[^>]*checked/', $html1, 'stored address: automatically by email');
            $get->set(\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM, $query[\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM]);

            // the signed data of step 1
            $ids = [(int)$winners[2]['id'], (int)$winners[3]['id']];
            $signed = $module->signPartnerPayload($draw, $this->admin, $ids, 'partner2@example.com');
            $this->assertSame(['ids' => $ids, 'email' => 'partner2@example.com'], $module->verifyPartnerPayload($draw, $this->admin, $signed));
            $this->assertNull($module->verifyPartnerPayload($draw, $this->admin, $signed . 'x'), 'changed');
            $this->assertNull($module->verifyPartnerPayload($draw, $this->admin, $signed, time() + 16 * 60), 'expired');
            $this->assertNull($module->verifyPartnerPayload($draw, $this->api('users')->get('guest'), $signed), 'another user');

            // step 2: recipient, data and the confirmation
            $input->post->set('fpd-partner-confirm-' . $draw->id . '-payload', $signed);
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $input->post->offsetUnset('fpd-partner-confirm-' . $draw->id . '-payload');
            $this->assertStringContainsString('id="fpd-partner-confirm-' . $draw->id . '"', $html);
            $this->assertStringContainsString('partner2@example.com', $html);
            $this->assertStringContainsString('Main Street 2', $html, 'what is sent');
            $this->assertStringContainsString('+43 1 222', $html);
            $this->assertStringContainsString($this->t('I have checked the address. This personal data may go to this recipient.', [], 'src/PartnerConfirmForm.php'), $html);
            $this->assertStringContainsString($this->t('No email address is stored for this partner company. Please check the address very carefully.', [], 'src/PartnerConfirmForm.php'), $html);
            $this->assertEmpty($module->participants()->get($draw->id, (int)$winners[2]['id'])['shipped_at'], 'nothing sent yet');

            // sending: one email with both winners, the prizes are passed on
            $this->mails = [];
            $sent = $module->sendPartnerData($draw, $ids, 'partner2@example.com', $this->admin);
            $this->assertCount(2, $sent);
            $partnerMails = array_values(array_filter($this->mails, fn($mail) => array_key_exists('partner2@example.com', $mail->to)));
            $this->assertCount(1, $partnerMails, 'one email for all chosen winners');
            $this->assertStringContainsString('Main Street 2', $partnerMails[0]->body);
            $this->assertStringContainsString('Main Street 3', $partnerMails[0]->body);
            $this->assertStringContainsString('+43 1 222', $partnerMails[0]->body);
            $this->assertStringNotContainsString('Main Street 1', $partnerMails[0]->body, 'not the winner of the other partner');
            $this->assertStringStartsWith(sprintf($this->t('Hello Mr %s,'), 'Huber'), trim($partnerMails[0]->body), 'salutation of the contact person');
            $this->assertStringNotContainsString($pendingText, $partnerMails[0]->body, 'all addresses sent');
            $this->assertStringContainsString($module->partnerQuestionsText($draw), $partnerMails[0]->body, 'whom to ask');
            $this->assertStringNotContainsString("\n\n\n", $partnerMails[0]->body, 'no empty paragraph');
            foreach ([2, 3] as $place) {
                $row = $module->participants()->get($draw->id, (int)$winners[$place]['id']);
                $this->assertNotEmpty($row['shipped_at'], 'passed on');
                $this->assertSame($this->admin->name, $row['shipped_by']);
                $this->assertSame(['email', 'partner2@example.com'], [$row['partner_method'], $row['partner_email']]);
            }
            $this->assertStringContainsString('partner2@example.com', $module->shippedText($draw, $row));
            $this->assertSame(sprintf($this->t('sent to %1$s automatically by email on %2$s'), 'Other AG', date('d.m.Y')), $module->partnerStatus($draw, $row));

            // an old link or a second click sends nothing twice
            $this->mails = [];
            $this->assertSame([], $module->sendPartnerData($draw, $ids, 'partner2@example.com', $this->admin));
            $this->assertCount(0, $this->mails);
            $this->assertStringContainsString(sprintf($this->t('All confirmed prizes of %s have been passed on.'), 'Other AG'), html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8'));
            // only prizes of one partner per email
            $this->assertSame([], $module->sendPartnerData($draw, [(int)$winners[1]['id']], ''), 'no address: nothing');

            // transmitted by the manager: only marked, nothing sent
            $this->mails = [];
            $this->assertCount(1, $module->markPartnerDataManual($draw, [(int)$winners[1]['id'], (int)$winners[2]['id']], $this->admin), 'only the open prize');
            $this->assertCount(0, $this->mails);
            $row = $module->participants()->get($draw->id, (int)$winners[1]['id']);
            $this->assertSame(['manual', null], [$row['partner_method'], $row['partner_email']]);
            $this->assertSame(sprintf($this->t('The data for this prize has already been passed on to %1$s manually on %2$s by %3$s.'), 'Muster GmbH', date('d.m.Y'), $this->admin->name), $module->shippedText($draw, $row));
            $this->assertSame([], $module->markPartnerDataManual($draw, [(int)$winners[1]['id']], $this->admin), 'not twice');
            $csv = $module->winnersCsv($draw);
            $this->assertStringContainsString($this->t('Transmission to the partner company'), $csv);
            $this->assertStringContainsString($this->t('manually'), $csv);
            $this->assertStringContainsString(sprintf($this->t('automatically by email (%s)'), 'partner2@example.com'), $csv);
        } finally {
            $module->set('trackShipping', $before);
            $module->set('shippingMail', $beforeMail);
            if (isset($draw)) {
                $input->post->offsetUnset('fpd-partner-' . $draw->id . '-access');
            }
            foreach ([\ProcessWire\FrontendPrizeDraw::DRAW_PARAM, \ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM, \ProcessWire\FrontendPrizeDraw::PARTNER_PARAM] as $name) {
                $get->offsetUnset($name);
            }
        }
    }

    /** Prizes never marked as sent: a reminder every 7 days, then the data is deleted anyway */
    public function testUnsentPrizesAreRemindedAndDeletedAnyway(): void
    {
        $module = $this->module();
        $before = [$module->get('deleteAfterDays'), $module->get('deleteUnsentAfterDays'), $module->get('trackShipping')];
        $module->set('deleteAfterDays', 1);
        $module->set('deleteUnsentAfterDays', 10);
        $module->set('trackShipping', 1);
        try {
            $draw = $this->endedDraw();
            $this->addConfirmedParticipants($draw, 1);
            $module->drawWinners($draw);
            $module->sendWinnerMails($draw);
            $winner = $module->participants()->winners($draw->id)[0];
            $this->assertTrue($module->claimPrize($draw, $winner, ['street' => 'Main Street 1', 'zip' => '1010', 'city' => 'Vienna', 'phone' => '+43 1 234567']));
            $claimed = $module->participants()->lastClaimedAt($draw->id);
            $this->assertEqualsWithDelta(time(), $claimed, 60);
            $planned = $module->getAutoDeleteTime($this->api('pages')->getFresh($draw->id));
            $forced = $module->getForcedDeleteTime($this->api('pages')->getFresh($draw->id));
            $this->assertSame(max($planned, $claimed) + 10 * 86400, $forced, 'counted from the planned deletion or the confirmation, whichever is later');

            $reminders = fn() => array_values(array_filter($this->adminMails(), fn($mail) => str_contains($mail->subject, $this->t('Please mark the sent prizes'))));
            $this->mails = [];
            $this->assertSame(0, $this->runDeletions([$draw], $planned + 60), 'waits for the shipping');
            $this->assertCount(1, $reminders(), 'first reminder');
            $this->assertStringContainsString(date('d.m.Y', $forced), $reminders()[0]->body, 'the date of the deletion anyway');
            $this->assertSame(0, $this->runDeletions([$draw], $planned + 86400));
            $this->assertCount(1, $reminders(), 'not every day');
            $this->assertSame(0, $this->runDeletions([$draw], $planned + 7 * 86400 + 120));
            $this->assertCount(2, $reminders(), 'again after 7 days');
            $this->assertSame(1, $module->participants()->countByDraw($draw->id), 'the data is still there');

            $this->mails = [];
            $this->assertSame(1, $this->runDeletions([$draw], $forced + 60), 'deleted anyway');
            $this->assertSame(0, $module->participants()->countByDraw($draw->id));
            $this->assertCount(0, $reminders());
            $this->assertCount(1, $this->adminMails(), 'the managers are informed');
            $this->assertStringContainsString(explode('{unsent}', $this->t('{unsent} confirmed prize(s) had not been marked as sent. The data was deleted anyway at the latest date of the module configuration.'))[1],
                $this->adminMails()[0]->body, 'with the reason');
        } finally {
            [$a, $b, $c] = $before;
            $module->set('deleteAfterDays', $a);
            $module->set('deleteUnsentAfterDays', $b);
            $module->set('trackShipping', $c);
        }
    }

    /** Only the shipping is missing: the data of the participants who did not win is deleted on time, the winners wait */
    public function testNonWinnersAreDeletedOnTimeWhileTheShippingIsMissing(): void
    {
        $module = $this->module();
        $before = [$module->get('deleteAfterDays'), $module->get('deleteUnsentAfterDays'), $module->get('trackShipping')];
        $module->set('deleteAfterDays', 1);
        $module->set('deleteUnsentAfterDays', 0);
        $module->set('trackShipping', 1);
        try {
            $draw = $this->endedDraw();
            $this->addConfirmedParticipants($draw, 4);
            $module->drawWinners($draw);
            $module->sendWinnerMails($draw);
            $winners = $module->participants()->winners($draw->id);
            $this->assertNotEmpty($winners);
            $this->assertLessThan(4, count($winners), 'at least one participant did not win');
            foreach ($winners as $winner) {
                $this->assertTrue($module->claimPrize($draw, $winner, ['street' => 'Main Street 1', 'zip' => '1010', 'city' => 'Vienna', 'phone' => '+43 1 234567']));
            }
            $planned = $module->getAutoDeleteTime($this->api('pages')->getFresh($draw->id));
            $this->assertCount(4, $module->participants()->listByDraw($draw->id), 'before the planned deletion everything is there');

            $this->assertSame(0, $this->runDeletions([$draw], $planned - 60), 'too early: nothing happens');
            $this->assertCount(4, $module->participants()->listByDraw($draw->id));

            $this->assertSame(0, $this->runDeletions([$draw], $planned + 60), 'the draw waits for the shipping');
            $left = $module->participants()->listByDraw($draw->id);
            $this->assertCount(count($winners), $left, 'only the winners are left');
            foreach ($left as $row) {
                $this->assertSame(1, (int)$row['is_winner']);
                $this->assertSame('Main Street 1', $row['street'], 'the postal address is still needed');
            }
            $this->assertSame(4, $module->participants()->countByDraw($draw->id), 'the rows stay for the statistics');
            $this->assertSame([], $module->participants()->eligibleIds($draw->id), 'deleted participants cannot be drawn as substitute winners');
            $database = $this->api('database');
            $query = $database->prepare('SELECT COUNT(*) FROM `' . \FrontendPrizeDraw\ParticipantRepository::TABLE . '` WHERE `draw_id` = :draw AND `is_winner` = 0 AND (`firstname` <> \'\' OR `lastname` <> \'\' OR `email` NOT LIKE \'anonymized-%@invalid\')');
            $query->execute([':draw' => $draw->id]);
            $this->assertSame(0, (int)$query->fetchColumn(), 'no names or email addresses of the others');

            foreach ($winners as $winner) {
                $module->participants()->markShipped($draw->id, (int)$winner['id'], true);
            }
            $this->assertSame(1, $this->runDeletions([$draw], $planned + 120), 'all prizes sent: everything is deleted');
            $this->assertSame(0, $module->participants()->countByDraw($draw->id));
        } finally {
            [$a, $b, $c] = $before;
            $module->set('deleteAfterDays', $a);
            $module->set('deleteUnsentAfterDays', $b);
            $module->set('trackShipping', $c);
        }
    }

    /** With 0 the deletion waits until every prize is marked as sent */
    public function testDeleteAnywayCanBeSwitchedOff(): void
    {
        $module = $this->module();
        $before = [$module->get('deleteAfterDays'), $module->get('deleteUnsentAfterDays'), $module->get('trackShipping')];
        $module->set('deleteAfterDays', 1);
        $module->set('deleteUnsentAfterDays', 0);
        $module->set('trackShipping', 1);
        try {
            $draw = $this->endedDraw();
            $this->addConfirmedParticipants($draw, 1);
            $module->drawWinners($draw);
            $module->sendWinnerMails($draw);
            $winner = $module->participants()->winners($draw->id)[0];
            $this->assertTrue($module->claimPrize($draw, $winner, ['street' => 'Main Street 1', 'zip' => '1010', 'city' => 'Vienna', 'phone' => '+43 1 234567']));
            $this->assertSame(0, $module->getForcedDeleteTime($draw));
            $this->mails = [];
            $this->assertSame(0, $this->runDeletions([$draw], time() + 365 * 86400), 'still waiting after a year');
            $this->assertNotEmpty($this->adminMails(), 'but the managers are reminded');
            $this->assertStringNotContainsString(explode('{date}', $this->t('On {date} the data is deleted anyway.'))[0], $this->adminMails()[0]->body, 'no date');
        } finally {
            [$a, $b, $c] = $before;
            $module->set('deleteAfterDays', $a);
            $module->set('deleteUnsentAfterDays', $b);
            $module->set('trackShipping', $c);
        }
    }

    /** Without the button "Prize sent": no button, no hint in the email, no CSV column, the deletion does not wait for the shipping */
    public function testWithoutMarkingPrizesAsSent(): void
    {
        $module = $this->module();
        $before = [$module->get('deleteAfterDays'), $module->get('trackShipping')];
        $module->set('deleteAfterDays', 1);
        $module->set('trackShipping', '');
        try {
            $draw = $this->endedDraw();
            $this->addConfirmedParticipants($draw, 1);
            $module->drawWinners($draw);
            $module->sendWinnerMails($draw);
            $winner = $module->participants()->winners($draw->id)[0];
            $this->mails = [];
            $this->assertTrue($module->claimPrize($draw, $winner, ['street' => 'Main Street 1', 'zip' => '1010', 'city' => 'Vienna', 'phone' => '+43 1 234567']));
            $managerMail = array_values(array_filter($this->adminMails(), fn($mail) => str_contains($mail->body, 'Main Street 1')));
            $this->assertNotEmpty($managerMail, 'the managers get the address');
            $lastLine = fn(string $text): string => trim((string)substr((string)strrchr("\n" . $this->t($text), "\n"), 1));
            $start = "Hello {name},\n\n{winner} ({email}) has confirmed the {place} prize of \"{title}\":\n\n{prize}\n\nPostal address:\n{address}\n\nPhone: {phone}\n\n";
            $this->assertStringContainsString($lastLine($start . 'You can send the prize now.'), $managerMail[0]->body);
            $this->assertStringNotContainsString(strtok($this->t('Then mark it as sent with the following link (you will be asked for your password). {shippedlink}'), '('), $managerMail[0]->body, 'no link to mark it as sent');

            $winner = $module->participants()->get($draw->id, (int)$winner['id']);
            $actions = (new \ReflectionMethod($this->api('modules')->get('ProcessFrontendPrizeDraw'), 'renderWinnerActions'))
                ->invoke($this->api('modules')->get('ProcessFrontendPrizeDraw'), $winner);
            $this->assertStringNotContainsString('value="shipped"', $actions, 'no button "Prize sent"');
            $this->assertStringNotContainsString($this->t('Prize sent'), $module->winnersCsv($draw), 'no column in the CSV export');

            $this->assertSame([], $module->autoDeleteBlockers($draw), 'confirmed is enough');
            $this->assertSame(1, $this->runDeletions([$draw], (int)$draw->getUnformatted('fpd_end') + 2 * 86400));

            $module->set('trackShipping', 1);
            $this->assertStringContainsString($this->t('Prize sent'), $module->winnersCsv($draw), 'on: the column is back');
        } finally {
            $module->set('deleteAfterDays', $before[0]);
            $module->set('trackShipping', $before[1]);
        }
    }

    public function testTheAutomaticDeletionWaitsForTheDraw(): void
    {
        $before = $this->module()->get('deleteAfterDays');
        $this->module()->set('deleteAfterDays', 1);
        try {
            $draw = $this->endedDraw(); // manual draw, winners not drawn yet
            $this->addConfirmedParticipants($draw, 2);
            $later = (int)$draw->getUnformatted('fpd_end') + 2 * 86400;
            $this->assertSame(0, $this->runDeletions([$draw], $later));
            $this->assertSame(2, $this->module()->participants()->countByDraw($draw->id), 'kept until the winners are drawn');
            $this->assertNotEmpty($this->module()->autoDeleteBlockers($draw));

            $this->module()->set('deleteAfterDays', 0);
            $this->assertSame(0, $this->module()->getAutoDeleteTime($draw), 'switched off');
        } finally {
            $this->module()->set('deleteAfterDays', $before);
            $this->api('cache')->delete('FrontendPrizeDraw_autoDeleteWaits_' . ($draw->id ?? 0));
        }
    }

    // ------------------------------------------------------------------ automatic draws

    public function testAutomaticDraw(): void
    {
        $auto = $this->endedDraw(['fpd_auto_draw' => 1]);
        $this->addConfirmedParticipants($auto, 5);
        $manual = $this->endedDraw();
        $this->addConfirmedParticipants($manual, 5);
        $later = $this->createDraw(['fpd_auto_draw' => 1]); // still running
        $this->addConfirmedParticipants($later, 5);

        $this->module()->runAutomaticDraws();

        $this->assertCount(3, $this->module()->participants()->winners($auto->id));
        foreach ($this->module()->participants()->winners($auto->id) as $winner) {
            $this->assertNotNull($winner['notified_at'], 'the winners were informed');
        }
        $this->assertCount(0, $this->module()->participants()->winners($manual->id), 'manual draws are not touched');
        $this->assertCount(0, $this->module()->participants()->winners($later->id), 'not before the end');

        $this->mails = [];
        $this->module()->runAutomaticDraws();
        $this->assertCount(0, $this->mails, 'nothing happens a second time');
    }

    public function testAutomaticDrawWithoutParticipantsIsReportedOnce(): void
    {
        $draw = $this->endedDraw(['fpd_auto_draw' => 1]);
        try {
            $this->module()->runAutomaticDraws();
            $this->module()->runAutomaticDraws();
            $this->assertCount(1, $this->adminMails());
            $this->assertStringContainsString($this->t('There are no participants who can be drawn (confirmed and with the correct answer).'), $this->adminMails()[0]->body);
            $this->assertMatchesRegularExpression('/' . preg_quote($this->t('There are no participants who can be drawn (confirmed and with the correct answer).'), '/') . '\R\R' . preg_quote($this->t('If there are no participants in the prize draw, nothing can be given away. The prize draw therefore ends without a draw.'), '/') . '/', $this->adminMails()[0]->body, 'the explanation as own paragraph right after it');
        } finally {
            $this->api('cache')->delete('FrontendPrizeDraw_autoFailed_' . $draw->id);
        }
    }
}
