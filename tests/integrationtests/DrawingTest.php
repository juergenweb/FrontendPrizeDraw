<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use FrontendPrizeDraw\ParticipantRepository;
use PHPUnit\Framework\TestCase;
use ProcessWire\HookEvent;
use ProcessWire\Page;
use ProcessWire\WireException;

/**
 * Drawing the winners, drawing a replacement, winner emails, CSV export and deleting the personal data.
 * No email is really sent: WireMail::send() is replaced and the mails are collected in $this->mails.
 */
final class DrawingTest extends TestCase
{
    use SeedsDraw;

    /** @var \ProcessWire\WireMail[] */
    private array $mails = [];
    private string $hookId = '';

    protected function setUp(): void
    {
        $this->pauseLazyCron();
        $this->mails = [];
        $this->hookId = $this->api()->addHookBefore('WireMail::send', function (HookEvent $event) {
            $event->replace = true;
            $event->return = 1;
            $this->mails[] = $event->object;
        }, ['priority' => 200]); // after FrontendForms rendered the HTML email template
    }

    protected function tearDown(): void
    {
        $this->resumeLazyCron();
        $this->api()->removeHook($this->hookId);
        $this->removeSeeds();
    }

    /** An ended draw with prizes for 3 places (1, 2-3) */
    private function endedDraw(): Page
    {
        return $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 3600]);
    }

    /** @return int[] ids of the confirmed participants */
    private function confirmedParticipants(Page $draw, int $count, ?bool $correct = null): array
    {
        $repository = $this->module()->participants();
        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            $token = bin2hex(random_bytes(8));
            $ids[] = $repository->add($draw->id, [
                'email' => "fpd-$i-" . bin2hex(random_bytes(3)) . '@example.com', 'gender' => 'Frau', 'firstname' => "First$i", 'lastname' => "Last$i",
                'answer_correct' => $correct, 'token' => $token, 'publish_consent' => true,
            ]);
            $repository->confirm($draw->id, $token);
        }
        return $ids;
    }

    // ------------------------------------------------------------------ public list of winners

    public function testTheWinnersAreShownAfterTheDraw(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 5);
        $this->assertSame('', $this->module()->renderWinners($draw), 'not drawn yet');
        $this->assertStringContainsString($this->t('This prize draw has ended. The winners will be drawn soon.'), html_entity_decode($this->module()->render($draw), ENT_QUOTES, 'UTF-8'));

        $this->module()->drawWinners($draw);
        $draw = $this->api('pages')->getFresh($draw->id);
        $html = $this->module()->render($draw);
        $this->assertStringContainsString('class="fpd-winners"', $html, 'shown automatically after the end');
        foreach ($this->module()->participants()->winners($draw->id) as $winner) {
            $short = $winner['firstname'] . ' ' . mb_substr($winner['lastname'], 0, 1) . '.';
            $this->assertStringContainsString('<span class="fpd-winner-name">' . $short . '</span>', $html);
            $this->assertStringNotContainsString($winner['lastname'], $html, 'never the full last name');
            $this->assertStringNotContainsString($winner['email'], $html, 'never the email address');
        }
        $this->assertStringContainsString('– 1st prize', $html);
        $this->assertCount(3, $this->module()->getPublicWinners($draw));

        // without consent (or withdrawn): no name, place and prize stay
        $first = $this->module()->participants()->winners($draw->id)[0];
        $this->assertTrue($this->module()->setPublishConsent($draw, (int)$first['id'], false));
        $html = $this->module()->renderWinners($draw);
        $this->assertStringContainsString('<span class="fpd-winner-name fpd-winner-name--anonymous">' . $this->t('Winner (anonymous)') . '</span>', html_entity_decode($html, ENT_QUOTES, 'UTF-8'));
        $this->assertStringNotContainsString($first['firstname'] . ' ', $html, 'the name is gone');
        $this->assertTrue($this->module()->getPublicWinners($draw)[0]['anonymous']);
        $this->assertStringContainsString('– 1st prize', $html, 'the prize stays');
        $this->assertFalse($this->module()->showNameAgain($draw, (int)$first['id']), 'withdrawn by the participant: cannot be shown again');

        // hidden in the management by mistake ("Hide name"): can be shown again
        $second = $this->module()->participants()->winners($draw->id)[1];
        $manager = $this->api('user');
        $this->assertTrue($this->module()->setPublishConsent($draw, (int)$second['id'], false, $manager));
        $this->assertSame($manager->name, $this->module()->participants()->get($draw->id, (int)$second['id'])['name_hidden_by']);
        $this->assertTrue($this->module()->getPublicWinners($draw)[1]['anonymous']);
        $this->assertTrue($this->module()->showNameAgain($draw, (int)$second['id'], $manager));
        $this->assertFalse($this->module()->getPublicWinners($draw)[1]['anonymous'], 'shown again');
        $this->assertNull($this->module()->participants()->get($draw->id, (int)$second['id'])['name_hidden_by']);
        $this->assertFalse($this->module()->showNameAgain($draw, (int)$second['id']), 'not twice');
        $this->assertStringContainsString($this->t('Name may be published'), $this->module()->winnersCsv($draw), 'column in the CSV export');

        $named = array_slice($this->module()->participants()->winners($draw->id), 1);
        $this->module()->deletePersonalData($draw);
        $draw = $this->api('pages')->getFresh($draw->id);
        $this->assertSame(0, $this->module()->participants()->countByDraw($draw->id), 'the personal data is deleted');
        // the short names of the winners with consent stay on the page, the anonymous winner stays anonymous
        $html = $this->module()->render($draw);
        $this->assertStringContainsString('class="fpd-winners"', $html, 'the winners stay on the page after the deletion');
        $this->assertSame(1, substr_count(html_entity_decode($html, ENT_QUOTES, 'UTF-8'), $this->t('Winner (anonymous)')));
        foreach ($named as $winner) {
            $this->assertStringContainsString('<span class="fpd-winner-name">' . $winner['firstname'] . ' ' . mb_substr($winner['lastname'], 0, 1) . '.</span>', $html);
            $this->assertStringNotContainsString($winner['lastname'], $html);
        }
        $this->assertStringContainsString('– 1st prize', $html);
        // the consent is withdrawn after the deletion: the name of this place is removed
        $place = (int)$named[0]['place'];
        $this->assertTrue($this->module()->hidePublishedName($draw, $place, $this->api('user')));
        $this->assertFalse($this->module()->hidePublishedName($draw, $place), 'already hidden');
        $hidden = array_values(array_filter($this->module()->getPublicWinners($draw), fn($w) => $w['place'] === $place))[0];
        $this->assertSame($this->api('user')->name, $hidden['hidden_by'], 'hidden in the management: can be shown again');
        // hidden by mistake: shown again, then hidden for real
        $this->assertTrue($this->module()->showPublishedNameAgain($draw, $place));
        $this->assertStringContainsString($named[0]['firstname'] . ' ', $this->module()->renderWinners($draw), 'shown again');
        $this->assertFalse($this->module()->showPublishedNameAgain($draw, $place), 'not hidden');
        $this->assertTrue($this->module()->hidePublishedName($draw, $place, $this->api('user')));
        $this->assertSame(2, substr_count(html_entity_decode($this->module()->renderWinners($draw), ENT_QUOTES, 'UTF-8'), $this->t('Winner (anonymous)')));
        $this->assertStringNotContainsString($named[0]['firstname'] . ' ', $this->module()->renderWinners($draw));
        $this->assertArrayNotHasKey('public_winners', $this->module()->getStatistics($draw), 'not part of the statistics');
    }

    /** Names hidden in the management before the update: found in the log, only from the admin pages */
    public function testHiddenNamesFromTheLog(): void
    {
        $draw = $this->endedDraw();
        $ids = $this->confirmedParticipants($draw, 4);
        $repository = $this->module()->participants();
        foreach ($ids as $id) {
            $repository->setPublishConsent($draw->id, $id, false); // as before the update: without name_hidden_by
        }
        [$admin, $link, $again, $cli] = $ids;
        $file = $this->api('log')->getFilename(\ProcessWire\FrontendPrizeDraw::LOG);
        $before = is_file($file) ? (string)file_get_contents($file) : null;
        $param = \ProcessWire\FrontendPrizeDraw::HIDENAME_PARAM;
        $adminUrl = 'https://example.com' . $this->api('config')->urls->admin . 'setup/prize-draws/draw/?id=' . $draw->id;
        $line = fn(string $user, string $url, int $id) => date('Y-m-d H:i:s') . "\t$user\t$url\tDraw {$draw->id}: participant $id withdrew the consent to the publication of the name.\n";
        try {
            file_put_contents($file, $line('editor', $adminUrl, $admin)
                . $line('guest', 'https://example.com/?fpd_draw=' . $draw->id . "&$param=x", $link)
                . $line('editor', $adminUrl, $again) . $line('guest', 'https://example.com/?fpd_draw=' . $draw->id . "&$param=y", $again)
                . $line('admin', 'https://example.com/http404/', $cli), FILE_APPEND);
            $this->assertSame(1, $this->module()->markHiddenNamesFromLog());
            $this->assertSame('editor', $repository->get($draw->id, $admin)['name_hidden_by'], 'hidden on the admin page');
            $this->assertNull($repository->get($draw->id, $link)['name_hidden_by'], 'withdrawn with the link of the participant');
            $this->assertNull($repository->get($draw->id, $again)['name_hidden_by'], 'the participant withdrew it afterwards');
            $this->assertNull($repository->get($draw->id, $cli)['name_hidden_by'], 'not from the admin pages');
            $this->assertSame(0, $this->module()->markHiddenNamesFromLog(), 'only once');
            $this->assertTrue($this->module()->showNameAgain($draw, $admin));
        } finally {
            if ($before === null) {
                @unlink($file);
            } else {
                file_put_contents($file, $before);
            }
        }
    }

    // ------------------------------------------------------------------ draw

    public function testDrawWinners(): void
    {
        $draw = $this->endedDraw();
        $ids = $this->confirmedParticipants($draw, 10);

        $this->assertSame(3, $this->module()->drawWinners($draw));

        $winners = $this->module()->participants()->winners($draw->id);
        $this->assertSame([1, 2, 3], array_map(fn($w) => (int)$w['place'], $winners));
        $this->assertSame([], array_diff(array_map(fn($w) => (int)$w['id'], $winners), $ids));

        $draw = $this->api('pages')->getFresh($draw->id);
        $this->assertGreaterThan(0, (int)$draw->getUnformatted('fpd_drawn_at'));
        $this->assertSame(10, (int)$draw->getUnformatted('fpd_participants_total'));
    }

    public function testOnlyEligibleParticipantsWin(): void
    {
        $draw = $this->endedDraw();
        $right = $this->confirmedParticipants($draw, 3, true);
        $this->confirmedParticipants($draw, 5, false); // wrong answers
        $this->module()->participants()->add($draw->id, ['email' => 'pending@example.com', 'token' => 'pending-' . $draw->id]);

        $this->module()->drawWinners($draw);
        $winnerIds = array_map(fn($w) => (int)$w['id'], $this->module()->participants()->winners($draw->id));
        sort($winnerIds);
        $this->assertSame($right, $winnerIds);
    }

    public function testNotBeforeTheEnd(): void
    {
        $draw = $this->createDraw(); // running
        $this->confirmedParticipants($draw, 5);
        $this->expectException(WireException::class);
        $this->module()->drawWinners($draw);
    }

    public function testOnlyOnce(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 10);
        $this->module()->drawWinners($draw);
        try {
            $this->module()->drawWinners($draw);
            $this->fail('A second draw must not be possible');
        } catch (WireException $e) {
            $this->assertCount(3, $this->module()->participants()->winners($draw->id), 'the winners did not change');
        }
    }

    /** Only one prize: no "1." in the list of winners and no "1st place" above the prize */
    public function testSinglePrizeWithoutPlace(): void
    {
        $draw = $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 3600], [[1, null, 'Thermomix']]);
        $prizes = $this->module()->renderPrizes($draw);
        $this->assertStringContainsString('Thermomix', $prizes);
        $this->assertStringNotContainsString('fpd-prize-places', $prizes, 'no place above the prize');
        $this->confirmedParticipants($draw, 3);
        $this->assertSame(1, $this->module()->drawWinners($draw));
        $html = $this->module()->renderWinners($this->api('pages')->getFresh($draw->id));
        $this->assertStringContainsString('– Thermomix', $html);
        $this->assertStringNotContainsString('fpd-winner-place', $html, 'no "1." before the name');

        // several prizes: with places
        $draw = $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 3600]);
        $this->assertStringContainsString('fpd-prize-places', $this->module()->renderPrizes($draw));
    }

    public function testFewerParticipantsThanPlaces(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 2);
        $this->assertSame(2, $this->module()->drawWinners($draw));
        $this->assertSame([1, 2], array_map(fn($w) => (int)$w['place'], $this->module()->participants()->winners($draw->id)));
    }

    /** 3 participants and 5 places: the button is available, places 1 to 3 get a winner */
    public function testThreeParticipantsForFivePlaces(): void
    {
        $draw = $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 3600], [[1, null, '1st prize'], [2, 5, 'Other prize']]);
        $this->confirmedParticipants($draw, 3);
        $this->assertSame(5, $this->module()->getNumberOfWinners($draw));
        $this->assertSame([], $this->module()->drawBlockers($draw), 'fewer participants than places do not block the draw');
        $this->assertSame(3, $this->module()->drawWinners($draw));
    }

    /** The reasons shown under the disabled button */
    public function testReasonsWhyTheWinnersCannotBeDrawn(): void
    {
        $running = $this->createDraw(); // ends in the future, no participants
        $reasons = $this->module()->drawBlockers($running);
        $this->assertCount(2, $reasons);
        $this->assertStringContainsString(rtrim($this->t('The winners can only be drawn after the end of participation.'), '.'), $reasons[0]);
        $this->assertSame($this->t('There are no participants who can be drawn (confirmed and with the correct answer).'), $reasons[1]);

        $ended = $this->endedDraw();
        $this->confirmedParticipants($ended, 1, false);
        $this->assertCount(1, $this->module()->drawBlockers($ended), 'only participants with a wrong answer');

        $this->confirmedParticipants($ended, 1);
        $this->assertSame([], $this->module()->drawBlockers($ended), 'one participant is enough');
        $this->module()->drawWinners($ended);
        $this->assertSame([$this->t('The winners have already been drawn.')], $this->module()->drawBlockers($ended));
    }

    public function testNoParticipants(): void
    {
        $this->expectException(WireException::class);
        $this->module()->drawWinners($this->endedDraw());
    }

    // ------------------------------------------------------------------ several requests at the same time

    /** Double click, manager and cron job at the same time: one request draws, the others get a message */
    public function testSimultaneousDrawsDrawOnlyOnce(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 12);
        $code = 'chdir($argv[1]); require $argv[1] . "/index.php";'
            . '$wire->addHookBefore("WireMail::send", function($e) { $e->replace = true; $e->return = 1; }, ["priority" => 200]);'
            . '$wire->addHookAfter("FrontendPrizeDraw::drawBlockers", function($e) { usleep(300000); });' // all of them check before one has drawn
            . 'while (microtime(true) < (float)$argv[3]) { usleep(1000); }'
            . 'try { $count = $wire->modules->get("FrontendPrizeDraw")->drawWinners($wire->pages->get((int)$argv[2])); echo "drawn:$count"; }'
            . 'catch (\ProcessWire\WireException $e) { echo "refused"; }';
        $root = rtrim($this->api('config')->paths->root, '/');
        $start = (string)(microtime(true) + 2);
        $running = [];
        for ($i = 0; $i < 3; $i++) {
            $process = proc_open([PHP_BINARY, '-r', $code, '--', $root, (string)$draw->id, $start], [1 => ['pipe', 'w']], $pipes);
            $running[] = [$process, $pipes[1]];
        }
        $results = [];
        foreach ($running as [$process, $pipe]) {
            $results[] = trim((string)stream_get_contents($pipe));
            fclose($pipe);
            proc_close($process);
        }
        sort($results);
        $this->assertSame(['drawn:3', 'refused', 'refused'], $results);
        $this->assertSame([1, 2, 3], array_map(fn($w) => (int)$w['place'], $this->module()->participants()->winners($draw->id)), 'one winner per place');
    }

    public function testAWinnerIsReplacedOnlyOnce(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 6);
        $this->module()->drawWinners($draw);
        $old = $this->module()->participants()->winners($draw->id)[0];
        $this->module()->redrawPlace($draw, (int)$old['id']);
        try {
            $this->module()->redrawPlace($draw, (int)$old['id']);
            $this->fail('no winner any more');
        } catch (\ProcessWire\WireException $e) {
            $this->assertSame($this->t('This participant is not a winner.'), $e->getMessage());
        }
        $this->assertCount(3, $this->module()->participants()->winners($draw->id));
        // declining twice: the second time nothing happens
        $second = $this->module()->participants()->winners($draw->id)[1];
        $this->assertTrue($this->module()->withdrawParticipant($draw, (int)$second['id']));
        $this->assertFalse($this->module()->withdrawParticipant($draw, (int)$second['id']));
        $this->assertCount(3, $this->module()->participants()->winners($draw->id));
    }

    /** The page behind the link of the managers shows the winners: never from the template cache */
    public function testShippingLinkIsNotCached(): void
    {
        $input = $this->api('input');
        $this->assertFalse($this->module()->disableCacheForConfirmation(), 'the normal page can be cached');
        $input->get->offsetSet(\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM, 'abc');
        try {
            $this->assertTrue($this->module()->disableCacheForConfirmation());
        } finally {
            $input->get->offsetUnset(\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM);
        }
    }

    // ------------------------------------------------------------------ replacement

    public function testDrawAReplacementForAPlace(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 4);
        $this->module()->drawWinners($draw);
        $old = $this->module()->participants()->winners($draw->id)[1]; // place 2

        $new = $this->module()->redrawPlace($draw, (int)$old['id']);

        $this->assertNotNull($new);
        $this->assertSame(2, (int)$new['place']);
        $this->assertNotSame((int)$old['id'], (int)$new['id']);
        $this->assertSame(1, (int)$this->module()->participants()->get($draw->id, (int)$old['id'])['excluded']);
        $this->assertCount(3, $this->module()->participants()->winners($draw->id));

        // the last remaining participant, then nobody is left
        $this->assertNull($this->module()->redrawPlace($draw, (int)$new['id']));
        $this->assertCount(2, $this->module()->participants()->winners($draw->id), 'place 2 stays empty');
    }

    /** The button "Draw a replacement": the new winner gets the winner email at once if the emails have already been sent */
    public function testReplaceWinnerSendsTheEmailOnlyAfterTheWinnerEmails(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 5);
        $module = $this->module();
        $module->drawWinners($draw);

        // before the winner emails: no email, the new winner gets it with the others
        $this->mails = [];
        $result = $module->replaceWinner($draw, (int)$module->participants()->winners($draw->id)[0]['id']);
        $this->assertNotNull($result['winner']);
        $this->assertFalse($result['notified']);
        $this->assertCount(0, $this->mails, 'no email yet');
        $this->assertEmpty($module->participants()->get($draw->id, (int)$result['winner']['id'])['notified_at']);

        // after the winner emails: the new winner is notified at once
        $module->sendWinnerMails($draw);
        $this->mails = [];
        $old = $module->participants()->winners($draw->id)[1];
        $result = $module->replaceWinner($draw, (int)$old['id']);
        $this->assertTrue($result['notified']);
        $this->assertCount(1, $this->mails);
        $this->assertArrayHasKey(strtolower($result['winner']['email']), array_change_key_case($this->mails[0]->to));
        $new = $module->participants()->get($draw->id, (int)$result['winner']['id']);
        $this->assertNotEmpty($new['notified_at'], 'marked as notified');
        $this->assertSame((int)$old['place'], (int)$new['place']);
    }

    /** The button "Draw a replacement" asks in the browser while the deadline to confirm is running or if there is none */
    public function testReplacementAsksWhileTheDeadlineIsRunning(): void
    {
        $process = $this->api('modules')->get('ProcessFrontendPrizeDraw');
        $now = time();
        $winner = ['id' => 7, 'place' => 1, 'firstname' => 'Anna', 'lastname' => 'Muster', 'claimed_at' => null, 'publish_consent' => 0];

        [$question, $until] = $process->redrawQuestion($winner + ['claim_deadline' => date('Y-m-d H:i:s', $now + 3 * 86400)], $now);
        $this->assertSame(sprintf($this->tAdmin('%s can still confirm the prize until %s. Exclude anyway and draw a replacement?'), 'Anna Muster', $this->module()->formatDateTime($now + 3 * 86400)), $question, 'with name and deadline');
        $this->assertSame($now + 3 * 86400, $until, 'the browser no longer asks after the deadline');

        $this->assertSame(['', 0], $process->redrawQuestion($winner + ['claim_deadline' => date('Y-m-d H:i:s', $now - 60)], $now), 'deadline passed: no question');

        [$question, $until] = $process->redrawQuestion($winner + ['claim_deadline' => null], $now);
        $this->assertSame(sprintf($this->tAdmin('There is no deadline for %s to confirm the prize. Exclude %s and draw a replacement?'), 'Anna Muster', 'Anna Muster'), $question, 'no deadline: short question');
        $this->assertSame(0, $until);

        $render = fn(array $w) => (new \ReflectionMethod($process, 'renderWinnerActions'))->invoke($process, $w);
        $running = $render($winner + ['claim_deadline' => date('Y-m-d H:i:s', $now + 86400)]);
        $this->assertMatchesRegularExpression('/<form[^>]+data-fpd-confirm="[^"]*Anna Muster[^"]*" data-fpd-confirm-until="' . ($now + 86400) . '">(?:(?!<\/form>).)*value="redraw"/s', $running);
        $this->assertStringNotContainsString('data-fpd-confirm', $render($winner + ['claim_deadline' => date('Y-m-d H:i:s', $now - 86400)]), 'expired: the button draws at once');
        $this->assertStringContainsString('assets/admin/confirm.js', (string)implode(' ', iterator_to_array($this->api('config')->scripts)), 'the script is loaded');
    }

    // ------------------------------------------------------------------ winner emails and CSV

    public function testWinnerEmails(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 5);
        $this->module()->drawWinners($draw);

        $this->assertSame(3, $this->module()->sendWinnerMails($draw));
        $this->assertCount(3, $this->mails);
        $this->assertStringContainsString((string)$draw->title, $this->mails[0]->subject);
        $this->assertStringContainsString('1.', $this->mails[0]->body, 'the place');
        $this->assertStringContainsString('1st prize', $this->mails[0]->body, 'the prize as text');
        $this->assertStringContainsString('<strong>2nd prize</strong>', $this->mails[1]->bodyHTML, 'the title of the prize, bold (the description is only on the page)');
        $this->assertStringNotContainsString('https://example.com', $this->mails[1]->bodyHTML, 'no link of the description');

        $this->assertSame(0, $this->module()->sendWinnerMails($draw), 'already notified winners get no second email');
        foreach ($this->module()->participants()->winners($draw->id) as $winner) {
            $this->assertNotNull($winner['notified_at']);
        }
    }

    /** Winner emails are sent from the admin, where no form exists: the HTML template of FrontendForms is used anyway */
    public function testWinnerEmailsUseTheHtmlTemplateOfFrontendForms(): void
    {
        $module = $this->module();
        $before = $module->get('emailTemplate');
        $module->set('emailTemplate', 'template_1.html');
        try {
            $draw = $this->endedDraw();
            $this->confirmedParticipants($draw, 1);
            $module->drawWinners($draw);
            $module->sendWinnerMails($draw);
        } finally {
            $module->set('emailTemplate', $before);
        }
        $this->assertCount(1, $this->mails);
        $html = (string)$this->mails[0]->bodyHTML;
        $this->assertMatchesRegularExpression('/<html/i', $html, 'the body is embedded in the template');
        $this->assertStringContainsString('1st prize', $html);
        $this->assertStringNotContainsString('[[', $html, 'all placeholders of the template are replaced');
    }

    /** The winners confirm their prize with the link of the winner email; without a confirmation in time the prize is drawn again */
    /** A prize without shipping (e.g. a course): the winner confirms it with a phone number only, no postal address */
    public function testPrizeWithoutShipping(): void
    {
        $module = $this->module();
        $managerMails = [];
        $hook = $this->api()->addHookBefore('FrontendPrizeDraw::notifyManager', function (HookEvent $event) use (&$managerMails) {
            $event->replace = true;
            $event->return = true;
            $managerMails[] = ['body' => (string)$event->arguments(2), 'values' => (array)$event->arguments(3), 'html' => (array)$event->arguments(4)];
        });
        $get = $this->api('input')->get;
        try {
            $draw = $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 3600], [[1, null, 'Online cooking course'], [2, null, 'Bike']]);
            foreach ($draw->fpd_prizes as $item) {
                if ((int)$item->fpd_prize_from === 1) {
                    $item->of(false);
                    $item->fpd_prize_noshipping = 1;
                    $item->save('fpd_prize_noshipping');
                }
            }
            $draw = $this->api('pages')->getFresh($draw->id);
            $this->assertFalse($module->isShippedPlace($draw, 1));
            $this->assertTrue($module->isShippedPlace($draw, 2));
            $this->assertSame('some', $module->shippingOfPrizes($draw));

            $this->confirmedParticipants($draw, 4);
            $module->drawWinners($draw);
            $module->sendWinnerMails($draw);
            $winners = $module->participants()->winners($draw->id);
            $mailTo = function (array $winner): string {
                foreach ($this->mails as $mail) {
                    if (array_key_exists(strtolower($winner['email']), array_change_key_case($mail->to))) {
                        return html_entity_decode((string)$mail->body, ENT_QUOTES, 'UTF-8');
                    }
                }
                return '';
            };
            [$course, $bike] = $winners;
            $deadline = date('d.m.Y H:i', strtotime((string)$course['claim_deadline']));
            $noShipping = strtr(explode('{claimlink}', $this->t('Please confirm your prize by {claimdeadline} by clicking the link. You will then be taken to a short form where you can voluntarily enter a phone number for questions about the handover of your prize:' . "\n\n{claimlink}\n\n" . 'If you do not confirm your prize in time, it goes to another participant.'))[0], ['{claimdeadline}' => $deadline]);
            $this->assertStringContainsString(trim($noShipping), $mailTo($course), 'the winner email of the course: no postal address');
            $this->assertStringNotContainsString(trim($noShipping), $mailTo($bike), 'the bike: the text with the postal address');
            // the sentence about the handover ({handover}): by contact for the course, by post for the bike
            $this->assertStringContainsString($this->t('We will contact you soon about the handover of your prize.'), $mailTo($course), 'course: handover by contact');
            $this->assertStringContainsString($this->t('We will send your prize to you by post.'), $mailTo($bike), 'bike: sent by post');
            $this->assertStringNotContainsString($this->t('We will contact you soon about the handover of your prize.'), $mailTo($bike), 'bike: no handover');
            $this->assertStringNotContainsString('{handover}', $mailTo($bike), 'placeholder replaced');

            // the form: phone only
            $url = $module->getClaimUrl($draw, $course);
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            $get->set(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM, $query[\ProcessWire\FrontendPrizeDraw::DRAW_PARAM]);
            $get->set(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM, $query[\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM]);
            $html = $module->render($draw);
            $this->assertStringContainsString('name="fpd-claim-' . $draw->id . '-phone"', $html);
            foreach (['street', 'zip', 'city', 'country'] as $name) {
                $this->assertStringNotContainsString('name="fpd-claim-' . $draw->id . '-' . $name . '"', $html, $name);
            }
            $this->assertStringContainsString(sprintf($this->t('Congratulations, %1$s! You have won the %2$s prize. Please confirm it by %3$s; you can voluntarily enter a phone number for questions about the handover.'), $course['firstname'], '1.', $deadline),
                html_entity_decode($html, ENT_QUOTES, 'UTF-8'));

            // confirmed with the phone number: the winner and the managers get the texts without address
            $this->mails = [];
            $this->assertTrue($module->claimPrize($draw, $course, ['phone' => '+43 732 999888']));
            $row = $module->participants()->get($draw->id, (int)$course['id']);
            $this->assertSame('+43 732 999888', $row['phone']);
            $this->assertSame('', (string)$row['street'] . (string)$row['zip'] . (string)$row['city'], 'no postal address stored');
            $this->assertCount(1, $this->mails);
            $confirmation = html_entity_decode((string)$this->mails[0]->body, ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString('+43 732 999888', $confirmation);
            $this->assertStringContainsString(strtr(explode('{phone}', $this->t("Hello {firstname},\n\nthank you for confirming your prize in \"{title}\". We will contact you soon about the handover of your prize. Your phone number for questions: {phone}"))[0],
                ['{firstname}' => $course['firstname'], '{title}' => $draw->title, "\n" => '']), str_replace("\n", '', $confirmation));
            $manager = end($managerMails);
            $this->assertStringStartsWith(explode('{prize}', $this->t("Hello {name},\n\n{winner} ({email}) has confirmed the {place} prize of \"{title}\":\n\n{prize}\n\nThis prize is not sent by post, so there is no postal address. Phone for questions: {phone}\n\nPlease hand over the prize now, e.g. send the access details or the voucher code to {email}."))[0], $manager['body']);
            $this->assertSame('+43 732 999888', $manager['values']['phone']);
            $this->assertArrayNotHasKey('address', $manager['html']);

            // the reminder of the bike winner still asks for the postal address
            $this->mails = [];
            $this->assertTrue($module->sendClaimReminderMail($draw, $bike, 1));
            $this->assertStringNotContainsString(trim($noShipping), html_entity_decode((string)$this->mails[0]->body, ENT_QUOTES, 'UTF-8'));
        } finally {
            $this->api()->removeHook($hook);
            $get->remove(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM);
            $get->remove(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM);
        }
    }

    public function testWinnersConfirmTheirPrize(): void
    {
        $module = $this->module();
        $managerMails = [];
        $hook = $this->api()->addHookBefore('FrontendPrizeDraw::notifyManager', function (HookEvent $event) use (&$managerMails) {
            $event->replace = true;
            $event->return = true;
            $managerMails[] = (string)$event->arguments(1) . "\n" . json_encode([$event->arguments(3), $event->arguments(4)], JSON_UNESCAPED_UNICODE);
        });
        $get = $this->api('input')->get;
        try {
            $draw = $this->endedDraw();
            $this->confirmedParticipants($draw, 5);
            $module->drawWinners($draw);
            $now = time();
            $module->sendWinnerMails($draw);
            $this->assertCount(3, $this->mails);
            $winners = $module->participants()->winners($draw->id);
            $first = $winners[0];
            $this->assertEqualsWithDelta($now + 14 * 86400, strtotime((string)$first['claim_deadline']), 60, '14 days by default');
            $url = $module->getClaimUrl($draw, $first);
            $this->assertStringContainsString($url, $this->mails[0]->body, 'the personal link in the winner email');
            $this->assertStringContainsString(date('d.m.Y', strtotime((string)$first['claim_deadline'])), $this->mails[0]->body, 'the deadline');

            // the page with the link shows the form
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            $get->set(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM, $query[\ProcessWire\FrontendPrizeDraw::DRAW_PARAM]);
            $get->set(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM, $query[\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM]);
            $html = $module->render($draw);
            $this->assertStringContainsString('class="fpd-claim"', $html);
            foreach (['street', 'zip', 'city', 'country', 'phone'] as $name) {
                $this->assertStringContainsString('name="fpd-claim-' . $draw->id . '-' . $name . '"', $html, $name);
            }
            $this->assertMatchesRegularExpression('/<input[^>]+type="tel"[^>]+name="fpd-claim-' . $draw->id . '-phone"|<input[^>]+name="fpd-claim-' . $draw->id . '-phone"[^>]+type="tel"/', $html, 'the phone field of FrontendForms');
            $this->assertDoesNotMatchRegularExpression('/<input[^>]+name="fpd-claim-' . $draw->id . '-phone"[^>]*required/', $html, 'the phone number is voluntary');
            $this->assertMatchesRegularExpression('/<input[^>]+name="fpd-claim-' . $draw->id . '-street"[^>]*required|<input[^>]+required[^>]+name="fpd-claim-' . $draw->id . '-street"/', $html, 'the postal address is required');
            $this->assertStringContainsString($query[\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM], $html, 'the form is sent to the personal link');
            foreach (['street' => 'address-line1', 'zip' => 'postal-code', 'city' => 'address-level2', 'country' => 'country-name', 'phone' => 'tel'] as $name => $token) {
                $this->assertMatchesRegularExpression('/<input[^>]+name="fpd-claim-' . $draw->id . '-' . $name . '"[^>]*autocomplete="' . $token . '"/', $html, 'autofill: ' . $name);
            }
            $this->assertSame($module->getShippingCountry() !== '', (bool)preg_match('/<input[^>]+name="fpd-claim-' . $draw->id . '-country"[^>]*value="/', $html), 'the country is prefilled if configured');
            $shippingCountry = $module->get('shippingCountry');
            try {
                $module->set('shippingCountry', 'Österreich'); // only at runtime
                $this->assertSame('Österreich', $module->getShippingCountry());
                $this->assertMatchesRegularExpression('/<input[^>]+name="fpd-claim-' . $draw->id . '-country"[^>]*value="Österreich"/', html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8'), 'prefilled');
            } finally {
                $module->set('shippingCountry', $shippingCountry);
            }
            $claimForm = new \FrontendPrizeDraw\ClaimForm($draw, ['firstname' => 'A', 'lastname' => 'B'], $module, '/');
            foreach ($claimForm->getFormElements() as $element) {
                if ($element->getAttribute('name') === 'fpd-claim-' . $draw->id . '-country') {
                    $this->assertArrayHasKey('noNumbers', $element->getRules(), 'no digits in the country');
                }
                if ($element->getAttribute('name') === 'fpd-claim-' . $draw->id . '-city') {
                    $this->assertArrayHasKey('noNumbers', $element->getRules(), 'no digits in the city');
                }
            }

            // step 2: the summary with the signed data of step 1, the prize is only confirmed there
            $address = ['street' => 'Hauptstraße 1', 'zip' => '4020', 'city' => 'Linz', 'country' => 'Österreich', 'phone' => '+43 732 123456'];
            $signed = $module->signClaimPayload($draw, $first, $address);
            $this->assertSame($address, $module->verifyClaimPayload($draw, $first, $signed));
            $this->assertNull($module->verifyClaimPayload($draw, $winners[1], $signed), 'only for this winner');
            $this->assertNull($module->verifyClaimPayload($draw, $first, $signed, time() + \ProcessWire\FrontendPrizeDraw::CLAIM_CONFIRM_MINUTES * 60 + 1), 'expired');
            $this->assertNull($module->verifyClaimPayload($draw, $first, 'x' . $signed), 'changed');
            $confirm = new \FrontendPrizeDraw\ClaimConfirmForm($draw, $first, $module, $address, $signed, '/');
            $formId = \FrontendPrizeDraw\ClaimConfirmForm::formId($draw);
            $html = html_entity_decode($confirm->render(), ENT_QUOTES, 'UTF-8');
            foreach ([$first['firstname'] . ' ' . $first['lastname'], 'Hauptstraße 1', '4020 Linz', 'Österreich', '+43 732 123456',
                $this->t('Please check your details. After the confirmation they cannot be changed any more.', [], 'src/ClaimConfirmForm.php')] as $text) {
                $this->assertStringContainsString($text, $html, 'summary: ' . $text);
            }
            foreach (['payload', 'correct', 'submit', 'change'] as $name) {
                $this->assertStringContainsString('name="' . $formId . '-' . $name . '"', $html, $name);
            }
            $this->assertMatchesRegularExpression('/<input[^>]+name="' . $formId . '-correct"[^>]*required/', $html, 'the details have to be confirmed');
            $this->assertFalse($confirm->isClaimed(), 'not sent: nothing confirmed');
            $post = $this->api('input')->post;
            try {
                // "Change details": step 1 with the entered values
                $post->set($formId . '-payload', $signed);
                $post->set($formId . '-change', '1');
                $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
                $this->assertMatchesRegularExpression('/<input[^>]+name="fpd-claim-' . $draw->id . '-street"[^>]*value="Hauptstraße 1"/', $html, 'prefilled');
                $this->assertMatchesRegularExpression('/<input[^>]+name="fpd-claim-' . $draw->id . '-phone"[^>]*value="\+43 732 123456"/', $html);
                // an old summary is refused: step 1 again
                unset($post[$formId . '-change']);
                $post->set($formId . '-payload', $module->signClaimPayload($draw, $first, $address, time() - \ProcessWire\FrontendPrizeDraw::CLAIM_CONFIRM_MINUTES * 60 - 10));
                $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
                $this->assertStringContainsString(sprintf($this->t('The summary has expired (after %d minutes). Please enter your details again.'), \ProcessWire\FrontendPrizeDraw::CLAIM_CONFIRM_MINUTES), $html);
                $this->assertStringContainsString('name="fpd-claim-' . $draw->id . '-street"', $html);
            } finally {
                unset($post[$formId . '-payload'], $post[$formId . '-change']);
            }
            $this->assertEmpty($module->participants()->get($draw->id, (int)$first['id'])['claimed_at'], 'nothing confirmed yet');

            // confirmed: the winner gets a confirmation, the managers get the address
            $this->mails = [];
            $this->assertTrue($module->claimPrize($draw, $first, $address));
            $this->assertFalse($module->claimPrize($draw, $first, $address), 'only once');
            $this->assertCount(1, $this->mails);
            $this->assertStringContainsString('Hauptstraße 1', $this->mails[0]->body, 'confirmation with the address');
            $this->assertStringContainsString('4020 Linz', end($managerMails), 'the managers get the address');
            $this->assertStringContainsString('+43 732 123456', end($managerMails));
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString(sprintf($this->t('%s, you have already confirmed your prize. You do not need to do anything else.'), $first['firstname']), $html);
            $get->set(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM, $first['id'] . '-' . str_repeat('0', 40));
            $this->assertStringContainsString($this->t('This link is invalid.'), html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8'));

            // the other two winners: reminders, then new winners after the deadline
            $draws = new \ProcessWire\PageArray();
            $draws->add($draw);
            $this->mails = [];
            $this->assertSame(['reminders' => 0, 'redraws' => 0], $module->processClaims($now + 6 * 86400, $draws), 'not yet');
            $this->assertSame(['reminders' => 2, 'redraws' => 0], $module->processClaims($now + 8 * 86400, $draws), 'first reminder after 7 days');
            $this->assertStringContainsString($url = $module->getClaimUrl($draw, $winners[1]), $this->mails[0]->body, 'the same link again');
            $this->assertSame(['reminders' => 0, 'redraws' => 0], $module->processClaims($now + 9 * 86400, $draws), 'only once');
            $this->assertSame(['reminders' => 2, 'redraws' => 0], $module->processClaims($now + 12 * 86400 + 600, $draws), 'last reminder 2 days before the deadline');

            $this->mails = [];
            $managerMails = [];
            $this->assertSame(['reminders' => 0, 'redraws' => 2], $module->processClaims($now + 15 * 86400, $draws));
            $this->assertCount(2, $this->mails, 'the new winners get the winner email');
            $this->assertCount(2, array_filter($managerMails, fn($mail) => str_contains($mail, $this->t('A prize was not confirmed in time'))));
            $old = $module->participants()->get($draw->id, (int)$winners[1]['id']);
            $this->assertNotEmpty($old['forfeited_at']);
            $this->assertSame(0, (int)$old['is_winner']);
            $this->assertSame(['claimed' => 1, 'open' => 2, 'shipped' => 0, 'forfeited' => 2], $module->participants()->claimStats($draw->id));
            foreach ($module->participants()->openClaims($draw->id) as $new) {
                $this->assertEqualsWithDelta($now + 29 * 86400, strtotime((string)$new['claim_deadline']), 60, 'the new winners get their own 14 days');
            }
            $get->set(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM, \FrontendPrizeDraw\Rules::claimToken($draw->id, (int)$old['id'], (string)($this->api('config')->userAuthSalt ?: $module->getCronKey())));
            $this->assertStringContainsString(sprintf($this->t('Sorry, %s: the time to confirm your prize has expired, so it has gone to another participant.'), $old['firstname']),
                html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8'), 'the old link');

            // with "Inform the winners about the shipping": an email to the winner
            $before = [$module->get('trackShipping'), $module->get('shippingMail')];
            try {
                // without the setting (whatever the configuration of the site says): no email
                $module->set('shippingMail', 0);
                $this->mails = [];
                $this->assertTrue($module->markPrizeShipped($draw, (int)$first['id']));
                $this->assertSame(1, $module->participants()->claimStats($draw->id)['shipped']);
                $this->assertCount(0, $this->mails, 'no email to the winner without the setting');

                $module->set('shippingMail', 1);
                $module->set('trackShipping', 0);
                $this->assertFalse($module->sendsShippingMails(), 'only with "Mark prizes as sent"');
                $module->set('trackShipping', 1);
                $this->assertTrue($module->informsAboutShipping($draw, $first));
                $this->assertTrue($module->markPrizeShipped($draw, (int)$first['id'], false));
                $this->assertCount(0, $this->mails, 'not sent: no email');
                $this->assertTrue($module->markPrizeShipped($draw, (int)$first['id']));
                $this->assertCount(1, $this->mails);
                $mail = $this->mails[0];
                $this->assertSame([$first['email']], array_keys($mail->to));
                $this->assertSame(\FrontendPrizeDraw\Rules::replacePlaceholders($this->t('Your prize from "{title}" is on its way'), ['title' => (string)$draw->title]), $mail->subject);
                $this->assertStringContainsString('Hauptstraße 1', $mail->body, 'the delivery address');
                $this->assertStringContainsString('<strong>1st prize</strong>', $mail->bodyHTML, 'the prize');

                // shipping company and tracking number: the tracking link in the email
                $carriers = $module->get('carriers');
                try {
                    $module->set('carriers', "Post | https://post.example.com/track?snr={tracking}\nGLS | https://gls.example.com/{tracking}\nOwn courier");
                    $this->assertSame(['Post', 'GLS', 'Own courier'], array_column($module->getCarriers(), 'name'));
                    require_once dirname(__DIR__, 2) . '/src/ShipForm.php';
                    $open = [(int)$first['id'] => ['label' => '1. prize', 'name' => 'A B', 'partner' => '', 'winner' => $first]];
                    $shipForm = new \FrontendPrizeDraw\ShipForm($draw, $open, (int)$first['id'], $this->api('users')->get('admin'), $module, '/', 'token');
                    $rules = [];
                    foreach ($shipForm->getFormElements() as $element) {
                        if ($element->getAttribute('name') === 'fpd-ship-' . $draw->id . '-carrier' . $first['id']) {
                            $rules = $element->getRules();
                        }
                    }
                    $this->assertSame([['Post', 'GLS', 'Own courier']], $rules['in']['options'] ?? null, 'only the companies of the configuration');
                    foreach ($shipForm->getFormElements() as $element) {
                        if ($element->getAttribute('name') === 'fpd-ship-' . $draw->id . '-winners') {
                            $this->assertSame([[(string)$first['id']]], $element->getRules()['subset']['options'] ?? null, 'only the open prizes');
                        }
                    }
                    $this->mails = [];
                    $this->assertTrue($module->markPrizeShipped($draw, (int)$first['id'], false));
                    $this->assertTrue($module->markPrizeShipped($draw, (int)$first['id'], true, null, 'AB 12', 'gls'));
                    $row = $module->participants()->get($draw->id, (int)$first['id']);
                    $this->assertSame('GLS', $row['carrier'], 'the name as in the configuration');
                    $this->assertSame('AB 12', $row['tracking_number']);
                    try {
                        $module->updatePrizeShipment($draw, (int)$first['id'], 'gls', 'https://evil.example.com');
                        $this->fail('not a tracking number');
                    } catch (\ProcessWire\WireException $e) {
                        $this->assertSame($module->trackingNumberRule(), $e->getMessage());
                    }
                    $this->assertSame('AB 12', $module->participants()->get($draw->id, (int)$first['id'])['tracking_number'], 'not changed');
                    $this->assertSame('https://gls.example.com/AB%2012', $module->trackingUrl($row));
                    $this->assertCount(1, $this->mails);
                    $this->assertStringContainsString(\FrontendPrizeDraw\Rules::replacePlaceholders($this->t('Sent with {carrier}, tracking number: {tracking}'), ['carrier' => 'GLS', 'tracking' => 'AB 12']), $this->mails[0]->body);
                    $this->assertStringContainsString('https://gls.example.com/AB%2012', $this->mails[0]->body, 'the tracking link');
                    $this->assertStringContainsString('href="https://gls.example.com/AB%2012"', $this->mails[0]->bodyHTML);
                    $this->assertStringContainsString('<strong>AB 12</strong>', $this->mails[0]->bodyHTML, 'the tracking number in bold');
                    $this->assertMatchesRegularExpression('#<br><br><a href="https://gls.example.com/AB%2012">'
                        . preg_quote(htmlspecialchars($this->t('Track the shipment')), '#') . '</a>#', $this->mails[0]->bodyHTML, 'a short link on its own line instead of the long address');
                    $this->assertStringNotContainsString('display:inline-block', $this->mails[0]->bodyHTML, 'no button');
                    $this->assertStringNotContainsString('https://gls.example.com/AB%2012</a>', $this->mails[0]->bodyHTML, 'the address is not shown');
                    $this->assertStringNotContainsString(strtok($this->t('If something is wrong, please contact us by email at the following address: {contactemail}'), '{'), $this->mails[0]->body, 'no contact sentence');
                    // the tracking number as text above the button (to enter it by hand), in both versions
                    $number = \FrontendPrizeDraw\Rules::replacePlaceholders($this->t('Sent with {carrier}, tracking number: {tracking}'), ['carrier' => 'GLS', 'tracking' => 'AB 12']);
                    $this->assertLessThan(strpos($this->mails[0]->bodyHTML, 'href="https://gls.example.com/AB%2012"'), strpos($this->mails[0]->bodyHTML, htmlspecialchars($number)), 'number above the button');
                    $this->assertLessThan(strpos($this->mails[0]->body, 'https://gls.example.com/AB%2012'), strpos($this->mails[0]->body, $number), 'number above the link');

                    // an own text with only {trackinglink}: the number in the line before it
                    $setting = \ProcessWire\FrontendPrizeDraw::mailConfigName('shipped', 'body');
                    $own = $module->get($setting);
                    try {
                        $module->set($setting, "Hallo {firstname},\n\ndein Preis ist unterwegs.\n\nSendung verfolgen: {trackinglink}\n\nViel Freude!");
                        $this->mails = [];
                        $this->assertTrue($module->sendShippedMail($draw, $module->participants()->get($draw->id, (int)$first['id'])));
                        $body = $this->mails[0]->body;
                        $this->assertStringContainsString("unterwegs.\n\n" . $number . "\nSendung verfolgen: https://gls.example.com/AB%2012\n\nViel Freude!", $body);
                        $this->assertLessThan(strpos($this->mails[0]->bodyHTML, 'href="https://gls.example.com/AB%2012"'), strpos($this->mails[0]->bodyHTML, htmlspecialchars($number)));
                        $module->set($setting, '{trackinglink} – Viel Freude!');
                        $this->mails = [];
                        $this->assertTrue($module->sendShippedMail($draw, $module->participants()->get($draw->id, (int)$first['id'])));
                        $this->assertStringStartsWith($number . "\nhttps://gls.example.com/AB%2012", $this->mails[0]->body, 'link in the first line');
                    } finally {
                        $module->set($setting, $own);
                    }
                    $this->assertStringContainsString('GLS', $module->winnersCsv($draw), 'the shipping company in the CSV');

                    // changed later: only with the checkbox a new email
                    $this->mails = [];
                    $this->assertTrue($module->updatePrizeShipment($draw, (int)$first['id'], 'Post', 'XY999'));
                    $this->assertCount(0, $this->mails, 'no email without "Inform the winner again"');
                    $row = $module->participants()->get($draw->id, (int)$first['id']);
                    $this->assertSame(['Post', 'XY999'], [$row['carrier'], $row['tracking_number']]);
                    $this->assertTrue($module->updatePrizeShipment($draw, (int)$first['id'], 'Post', 'XY999', true), 'unchanged values are fine');
                    $this->assertCount(1, $this->mails);
                    $this->assertStringContainsString('https://post.example.com/track?snr=XY999', $this->mails[0]->body);

                    // a shipping company that is not in the configuration and one without address
                    $this->assertTrue($module->updatePrizeShipment($draw, (int)$first['id'], 'Unknown', 'XY999'));
                    $this->assertNull($module->participants()->get($draw->id, (int)$first['id'])['carrier']);
                    $this->assertTrue($module->updatePrizeShipment($draw, (int)$first['id'], 'own courier', '77777'));
                    $row = $module->participants()->get($draw->id, (int)$first['id']);
                    $this->assertSame('Own courier', $row['carrier']);
                    $this->assertSame('', $module->trackingUrl($row), 'no address: no link');
                    $this->mails = [];
                    $this->assertTrue($module->sendShippedMail($draw, $row));
                    $this->assertStringContainsString(\FrontendPrizeDraw\Rules::replacePlaceholders($this->t('Sent with {carrier}, tracking number: {tracking}'), ['carrier' => 'Own courier', 'tracking' => '77777']), $this->mails[0]->body, 'without address: only the number');
                    $this->assertStringNotContainsString(htmlspecialchars($this->t('Track the shipment')) . '</a>', $this->mails[0]->bodyHTML, 'no button');
                    $this->assertFalse($module->updatePrizeShipment($draw, 0, 'Post', '11111'), 'only prizes marked as sent');
                } finally {
                    $module->set('carriers', $carriers);
                }
                $this->assertTrue($module->markPrizeShipped($draw, (int)$first['id'], false));
                $this->assertTrue($module->markPrizeShipped($draw, (int)$first['id']));

                // a prize sent by a partner company: "passed on", an own text, no letter
                $this->setPrizePartner($module->getPrizeForPlace($draw, 1)['item'], $this->addPartner('Muster GmbH', "Hauptstraße 9\n4020 Linz"));
                $draw = $this->api('pages')->getFresh($draw->id);
                $this->assertSame('Muster GmbH', $module->prizePartner($draw, 1));
                $this->assertSame('', $module->prizePartner($draw, 2));
                $this->mails = [];
                $this->assertTrue($module->markPrizeShipped($draw, (int)$first['id'], false));
                $this->assertTrue($module->markPrizeShipped($draw, (int)$first['id']));
                $this->assertCount(1, $this->mails);
                $this->assertSame(\FrontendPrizeDraw\Rules::replacePlaceholders($this->t('Your prize from "{title}" will be sent by {partner}'), ['title' => (string)$draw->title, 'partner' => 'Muster GmbH']), $this->mails[0]->subject);
                $this->assertStringContainsString('Muster GmbH', $this->mails[0]->body);
                $this->assertStringContainsString('Hauptstraße 1', $this->mails[0]->body, 'the delivery address of the winner');
                $bodies = [];
                $bodyHook = $this->api()->addHookBefore('FrontendPrizeDraw::notifyManager', function (HookEvent $event) use (&$bodies) {
                    $bodies[] = ['body' => (string)$event->arguments(2), 'attachments' => (array)$event->arguments(5)];
                });
                $letterOn = $module->get('letterOn');
                $module->set('letterOn', 1);
                try {
                    $module->notifyClaimed($draw, $module->participants()->get($draw->id, (int)$first['id']));
                } finally {
                    $this->api()->removeHook($bodyHook);
                    $module->set('letterOn', $letterOn);
                }
                $this->assertStringContainsString($this->t('With the following link you can send the data to {partner} (you will be asked for your password). The prize is then marked as passed on. {shippedlink}'), $bodies[0]['body']);
                $this->assertStringContainsString('{partner}', $bodies[0]['body'], 'the partner in the text to the managers');
                $this->assertSame([], $bodies[0]['attachments'], 'no congratulation letter: nothing can be enclosed');
            } finally {
                $module->set('trackShipping', $before[0]);
                $module->set('shippingMail', $before[1]);
            }
            $csv = $module->winnersCsv($draw);
            $this->assertStringContainsString('Hauptstraße 1', $csv, 'the address in the CSV');
        } finally {
            $this->api()->removeHook($hook);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM);
        }
    }

    public function testCongratulationLetterForTheWinners(): void
    {
        $module = $this->module();
        $letters = [];
        $hook = $this->api()->addHookBefore('FrontendPrizeDraw::notifyManager', function (HookEvent $event) use (&$letters) {
            $event->replace = true;
            $event->return = true;
            $attachments = (array)$event->arguments(5);
            $documents = [];
            foreach ($attachments as $path => $filename) {
                // read the file now: it is deleted after sending
                $zip = new \ZipArchive();
                $this->assertTrue($zip->open($path) === true, 'a valid zip file');
                $documents[$filename] = (string)$zip->getFromName('word/document.xml');
                $this->assertNotFalse($zip->getFromName('[Content_Types].xml'));
                $zip->close();
            }
            $letters[] = ['body' => (string)$event->arguments(2), 'documents' => $documents, 'paths' => array_keys($attachments)];
        });
        $before = [];
        foreach (['letterOn', 'letterPlace', 'letterSender', 'letterBody', 'shippingMail'] as $name) {
            $before[$name] = $module->get($name);
        }
        try {
            $draw = $this->endedDraw();
            $this->confirmedParticipants($draw, 5);
            $module->drawWinners($draw);
            $winners = $module->participants()->winners($draw->id);
            $address = ['street' => 'Hauptstraße 1 <b>', 'zip' => '4020', 'city' => 'Linz', 'country' => 'Österreich', 'phone' => ''];

            // switched off (default): no attachment
            $module->set('letterOn', 0);
            $this->assertTrue($module->claimPrize($draw, $winners[0], $address));
            $this->assertSame([], end($letters)['documents'], 'no letter without the setting');

            $module->set('letterOn', 1);
            $module->set('letterPlace', 'Linz');
            $module->set('letterSender', "Gewinnspiel GmbH\nMusterweg 2\n4020 Linz");
            $module->set('letterBody', "Hallo {firstname} {lastname},\n\ndu hast den {place} Preis gewonnen:\n\n{prize}");
            // the 2nd prize with own title and description: both in the letter
            $item = $module->getPrizeForPlace($draw, 2)['item'];
            $item->of(false);
            $item->set('fpd_prize_title', 'Kochbuch');
            $item->set('fpd_prize_description', '<p>Mit Widmung des Autors</p>');
            $item->save();
            $draw = $this->api('pages')->getFresh($draw->id);
            $this->assertTrue($module->claimPrize($draw, $winners[1], $address));
            $letter = end($letters);
            $this->assertCount(1, $letter['documents'], 'the letter as attachment');
            $filename = (string)array_key_first($letter['documents']);
            $this->assertStringEndsWith('.docx', $filename);
            $this->assertStringContainsString(strtolower((string)$winners[1]['lastname']), $filename);
            $xml = $letter['documents'][$filename];
            $this->assertNotFalse(simplexml_load_string($xml), 'well-formed XML');
            $this->assertStringContainsString('Hauptstraße 1 &lt;b&gt;', $xml, 'the address, escaped');
            $this->assertStringContainsString('4020 Linz', $xml);
            $this->assertStringContainsString('Linz, ' . date('d.m.Y'), $xml, 'place and date');
            $this->assertStringContainsString('Musterweg 2', $xml, 'the sender');
            $web = $module->getLetterWebAddress();
            if ($web !== '') {
                $this->assertStringStartsWith('http', $web, 'the full web address');
                $this->assertStringContainsString(htmlspecialchars($web, ENT_XML1), $xml, 'the web address of the website');
            }
            $this->assertStringContainsString('Hallo ' . $winners[1]['firstname'] . ' ' . $winners[1]['lastname'], $xml, 'the own text with placeholders');
            $this->assertStringContainsString('den 2. Preis', $xml);
            $this->assertStringContainsString('w:fill="F3F7E6"', $xml, 'the prize in a highlighted box');
            $this->assertStringContainsString(htmlspecialchars($this->t('Your prize'), ENT_XML1), $xml, 'the label above the prize');
            $this->assertMatchesRegularExpression('#Kochbuch</w:t>.*Mit Widmung des Autors#s', $xml, 'the description below the title of the prize');
            $this->assertStringNotContainsString('{', $xml, 'no placeholder left');
            $this->assertStringContainsString('<w:trHeight w:val="2552" w:hRule="exact"/>', $xml, 'the address in the field of window envelopes');
            $this->assertStringContainsString('Gewinnspiel GmbH · Musterweg 2 · 4020 Linz', $xml, 'the return address');
            $this->assertStringNotContainsString((string)$winners[1]['email'], $xml, 'no email address in the letter');
            $this->assertStringContainsString($this->t("The congratulation letter to the winner is attached as a Word file.\n\nIt contains personal data. For data protection reasons you must delete it and this email as soon as you have printed it and the prize has been sent, also from the trash and the download folder."), $letter['body']);
            $this->assertFileDoesNotExist($letter['paths'][0], 'the temporary file is deleted');

            // the download of the management page and the sample letter
            $winner = $module->participants()->get($draw->id, (int)$winners[1]['id']);
            $this->assertStringStartsWith('PK', $module->buildLetter($draw, $winner));
            $sample = $module->buildLetter($draw, $module->sampleClaimWinner($draw));
            $file = tempnam(sys_get_temp_dir(), 'fpdtest');
            file_put_contents($file, $sample);
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($file) === true);
            $this->assertStringContainsString($this->t('Main Street 1'), (string)$zip->getFromName('word/document.xml'), 'the sample address');
            $zip->close();
            unlink($file);

            // all letters at once as ZIP file: the two confirmed prizes, sorted by place
            $process = $this->api('modules')->get('ProcessFrontendPrizeDraw');
            $this->assertSame([(int)$winners[0]['id'], (int)$winners[1]['id']], array_map('intval', array_column($process->getLetterWinners($draw), 'id')));
            $file = tempnam(sys_get_temp_dir(), 'fpdtest');
            file_put_contents($file, $process->buildLettersZip($draw, $process->getLetterWinners($draw)));
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($file) === true);
            $this->assertSame(2, $zip->numFiles);
            $this->assertSame('01-' . $module->getLetterFilename($winners[0]), $zip->getNameIndex(0));
            $this->assertSame('02-' . $module->getLetterFilename($winners[1]), $zip->getNameIndex(1));
            $this->assertNotFalse($zip->getFromName('02-' . $module->getLetterFilename($winners[1])));
            $zip->close();
            unlink($file);
            $module->set('shippingMail', 0);
            $this->assertTrue($module->markPrizeShipped($draw, (int)$winners[0]['id']));
            $this->assertSame([(int)$winners[1]['id']], array_map('intval', array_column($process->getLetterWinners($draw, true), 'id')), 'only the prizes not sent yet');
            $this->assertCount(2, $process->getLetterWinners($draw));

            // the privacy notice mentions the letter
            // the whole sentence: only it is translated (the test also runs in other languages)
            $this->assertSame($this->t('If the prize is sent by post, the postal address is processed exclusively to deliver the prize, including a congratulation letter that is enclosed with the prize. Giving a phone number is voluntary for the winner. If a phone number is given, it is processed on the basis of consent according to Art. 6 (1) (a) GDPR. It is used exclusively for questions about the handover of the prize, to clarify any shipping problems and to coordinate the delivery. The consent can be withdrawn at any time with effect for the future. Not giving the phone number or withdrawing the consent has no influence on the claim to the prize.'),
                html_entity_decode($module->getPrivacyPlaceholders($draw)['winnerrule'], ENT_QUOTES, 'UTF-8'));

            // the postal address in the list of the data, the shipping data only with "Mark prizes as sent"
            $placeholders = $module->getPrivacyPlaceholders($draw);
            $this->assertSame($this->t('In case of a win: postal address for prizes sent by post and, voluntarily, a phone number'), html_entity_decode($placeholders['winneritem'], ENT_QUOTES, 'UTF-8'));
            $trackShipping = $module->get('trackShipping');
            try {
                $module->set('trackShipping', 0);
                $this->assertSame('', $module->getPrivacyPlaceholders($draw)['shippingrule']);
                $module->set('trackShipping', 1);
                $this->assertStringContainsString($this->t('If a prize is sent, we store the shipping company, the tracking number and the date of shipping to inform you about the shipping and to clarify questions about the delivery. The link to track the shipment leads to the website of the shipping company; its privacy policy applies there.'),
                    html_entity_decode($module->renderDataPrivacy($draw), ENT_QUOTES, 'UTF-8'));
            } finally {
                $module->set('trackShipping', $trackShipping);
            }
        } finally {
            $this->api()->removeHook($hook);
            foreach ($before as $name => $value) {
                $module->set($name, $value);
            }
        }
    }

    public function testWithoutConfirmationOfThePrize(): void
    {
        $draw = $this->endedDraw();
        $draw->of(false);
        $draw->set('fpd_claim_days', 0);
        $this->api('pages')->save($draw, ['quiet' => true]);
        $draw = $this->api('pages')->getFresh($draw->id);
        $this->confirmedParticipants($draw, 1);
        $this->module()->drawWinners($draw);
        $this->module()->sendWinnerMails($draw);
        $this->assertStringNotContainsString('fpd_claim=', $this->mails[0]->body, '0 days: no link');
        $this->assertSame([], $this->module()->participants()->openClaims($draw->id));
    }

    // ------------------------------------------------------------------ withdraw the participation / decline the prize

    /** The personal link shows a button; only the button deletes the data */
    public function testParticipantsWithdrawTheirParticipation(): void
    {
        $module = $this->module();
        $draw = $this->createDraw(); // running
        [$id] = $this->confirmedParticipants($draw, 2);
        $participant = $module->participants()->get($draw->id, $id);
        $url = $module->getWithdrawUrl($draw, $participant);
        $this->assertStringContainsString(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM . '=' . $id . '-', $url);
        $page = $module->getParticipantPage($draw, $participant);
        $this->assertStringEndsWith('#prizedraw-' . ($page ? $page->id : $draw->id) . '-' . $draw->id, $url, 'the jump mark: the prize draw');
        $before = $module->get('emailLinkAnchor');
        try {
            $module->set('emailLinkAnchor', '#formular"x');
            $this->assertStringEndsWith('#formularx', $module->getWithdrawUrl($draw, $participant), 'the jump mark of the configuration, cleaned');
            $this->assertStringEndsWith('#formularx', $module->getHideNameUrl($draw, $participant));
            $this->assertStringEndsWith('#formularx', $module->getClaimUrl($draw, $participant));
        } finally {
            $module->set('emailLinkAnchor', $before);
        }

        $get = $this->api('input')->get;
        try {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            $get->set(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM, $query[\ProcessWire\FrontendPrizeDraw::DRAW_PARAM]);
            $get->set(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM, $query[\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM]);
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString('class="fpd-withdraw"', $html);
            $this->assertStringContainsString('fpd-withdraw-' . $draw->id, $html, 'the form with the button');
            $this->assertStringContainsString(sprintf($this->t('%1$s, do you want to withdraw your participation in "%2$s"? Your data will then be deleted, and you no longer take part in the draw.'), 'First1', (string)$draw->title), $html);
            $this->assertNotNull($module->participants()->get($draw->id, $id), 'opening the link deletes nothing (email scanners)');
            $this->assertStringNotContainsString('fpd-hidename-', $html, 'only one form on the page: the name has its own link');
            $this->assertSame('withdraw', $module->getLinkType($draw), 'the type of the link for the heading of the template');

            // the own link to withdraw only the consent to the publication of the name: one form, the participant stays
            $hideUrl = $module->getHideNameUrl($draw, $participant);
            $this->assertStringContainsString(\ProcessWire\FrontendPrizeDraw::HIDENAME_PARAM . '=' . $id . '-', $hideUrl);
            parse_str((string)parse_url($hideUrl, PHP_URL_QUERY), $hideQuery);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM);
            $get->set(\ProcessWire\FrontendPrizeDraw::HIDENAME_PARAM, $hideQuery[\ProcessWire\FrontendPrizeDraw::HIDENAME_PARAM]);
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString('fpd-hidename-' . $draw->id, $html, 'with consent: the form to only hide the name');
            $this->assertStringContainsString($this->t('Do not publish my name', [], 'src/HideNameForm.php'), $html);
            $this->assertStringNotContainsString('fpd-withdraw-' . $draw->id, $html, 'only one form on the page');
            $this->assertSame('hidename', $module->getLinkType($draw));
            // the links of the managers: mark prizes as sent, or send the winner data to a partner company
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::HIDENAME_PARAM);
            $get->set(\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM, 'test');
            $this->assertSame('shipped', $module->getLinkType($draw));
            $get->set(\ProcessWire\FrontendPrizeDraw::PARTNER_PARAM, 1);
            $this->assertSame('partner', $module->getLinkType($draw));
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::PARTNER_PARAM);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::SHIPPED_PARAM);
            $get->set(\ProcessWire\FrontendPrizeDraw::HIDENAME_PARAM, $hideQuery[\ProcessWire\FrontendPrizeDraw::HIDENAME_PARAM]);
            $this->assertSame(1, (int)$module->participants()->get($draw->id, $id)['publish_consent'], 'opening the link changes nothing');
            $module->setPublishConsent($draw, $id, false);
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertStringNotContainsString('fpd-hidename-', $html, 'without consent: no form');
            $this->assertStringContainsString($this->t('Your name is not published. If you win, you are listed as "Winner (anonymous)".'), $html);
            $this->assertSame(0, (int)$module->participants()->get($draw->id, $id)['publish_consent']);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::HIDENAME_PARAM);
            $get->set(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM, $query[\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM]);

            $this->assertTrue($module->withdrawParticipant($draw, $id));
            $this->assertNull($module->participants()->get($draw->id, $id), 'the data is deleted');
            $this->assertSame(1, $module->participants()->countByDraw($draw->id), 'the others stay');
            $this->assertFalse($module->withdrawParticipant($draw, $id), 'only once');
            $this->assertStringContainsString($this->t('This link is invalid, or the participation has already been withdrawn.'),
                html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8'), 'the link afterwards');
            $get->set(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM, \FrontendPrizeDraw\Rules::claimToken($draw->id, $id, (string)($this->api('config')->userAuthSalt ?: $module->getCronKey())));
            $this->assertStringContainsString($this->t('This link is invalid, or the participation has already been withdrawn.'),
                html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8'), 'a claim link does not withdraw');
        } finally {
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::HIDENAME_PARAM);
        }
    }

    /** The email to the participants who did not win has no text about withdrawing, only with an own {withdrawlink} */
    public function testEmailToTheOthersWithoutTheLinkToWithdraw(): void
    {
        $module = $this->module();
        $draw = $this->endedDraw();
        [$id] = $this->confirmedParticipants($draw, 1);
        $participant = $module->participants()->get($draw->id, $id);
        $this->assertTrue($module->sendConsolationMail($draw, $participant));
        $this->assertStringNotContainsString($module->getWithdrawUrl($draw, $participant), $this->mails[0]->body, 'the prize draw is over: no link');
        $this->assertStringNotContainsString($this->tFirstFixedLine($module->getWithdrawMailText()), $this->mails[0]->body, 'and no text');

        $this->mails = [];
        $draw->of(false);
        $draw->set('fpd_mail_loser_body', "Hello {firstname},\n\nsorry.\n\nWithdraw: {withdrawlink}");
        $draw->save();
        $this->assertTrue($module->sendConsolationMail($this->api('pages')->getFresh($draw->id), $participant));
        $this->assertStringContainsString($module->getWithdrawUrl($draw, $participant), $this->mails[0]->body, 'own text with {withdrawlink}');
    }

    /** A winner declines: the place is drawn again at once, the new winner and the managers are informed */
    public function testWinnerDeclinesThePrize(): void
    {
        $module = $this->module();
        $managerMails = [];
        $hook = $this->api()->addHookBefore('FrontendPrizeDraw::notifyManager', function (HookEvent $event) use (&$managerMails) {
            $event->replace = true;
            $event->return = true;
            $managerMails[] = (string)$event->arguments(1);
        });
        $get = $this->api('input')->get;
        try {
            $draw = $this->endedDraw();
            $this->confirmedParticipants($draw, 5);
            $module->drawWinners($draw);
            $module->sendWinnerMails($draw);
            $first = $module->participants()->winners($draw->id)[0];
            $url = $module->getWithdrawUrl($draw, $first);
            $this->assertStringContainsString($url, $this->mails[0]->body, 'the link to decline in the winner email');

            // the claim page links to it, the page of the link shows the button to decline
            parse_str((string)parse_url($module->getClaimUrl($draw, $first), PHP_URL_QUERY), $query);
            $get->set(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM, $query[\ProcessWire\FrontendPrizeDraw::DRAW_PARAM]);
            $get->set(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM, $query[\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM]);
            $this->assertStringContainsString('class="fpd-claim-decline"', $module->render($draw));
            $this->assertSame('claim', $module->getLinkType($draw));
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM);
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            $get->set(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM, $query[\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM]);
            $this->assertStringContainsString(sprintf($this->t('%1$s, you have won the %2$s prize in "%3$s". If you decline the prize, it goes to another participant at once and your data is deleted.'), $first['firstname'], '1.', (string)$draw->title),
                html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8'));
            $this->assertSame('decline', $module->getLinkType($draw), 'a winner declines');

            $this->mails = [];
            $managerMails = []; // only the emails about the decline
            $this->assertTrue($module->withdrawParticipant($draw, (int)$first['id']));
            $this->assertNull($module->participants()->get($draw->id, (int)$first['id']), 'the data is deleted');
            $winners = $module->participants()->winners($draw->id);
            $this->assertCount(3, $winners, 'the place is drawn again');
            $new = $winners[0];
            $this->assertSame(1, (int)$new['place']);
            $this->assertNotSame((int)$first['id'], (int)$new['id']);
            $this->assertNotEmpty($new['notified_at'], 'the new winner is informed at once');
            $this->assertCount(1, $this->mails);
            $this->assertSame([$new['email']], array_keys($this->mails[0]->to));
            $this->assertNotEmpty($new['claim_deadline'], 'with an own deadline');
            $this->assertSame([$this->t('A winner has declined the prize')], $managerMails);

            // after accepting the prize it cannot be declined any more with the link
            $this->assertTrue($module->claimPrize($draw, $new, ['street' => 'Hauptstraße 1', 'zip' => '4020', 'city' => 'Linz', 'country' => 'Österreich', 'phone' => '']));
            $new = $module->participants()->get($draw->id, (int)$new['id']);
            $this->assertTrue($module->acceptedPrize($new));
            parse_str((string)parse_url($module->getWithdrawUrl($draw, $new), PHP_URL_QUERY), $query);
            $get->set(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM, $query[\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM]);
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString(sprintf($this->t('%s, you have already accepted your prize, so it can no longer be declined.'), $new['firstname']), $html);
            $this->assertStringNotContainsString('fpd-withdraw-' . $draw->id, $html, 'no button to decline');
            $this->assertNotNull($module->participants()->get($draw->id, (int)$new['id']), 'still the winner');
        } finally {
            $this->api()->removeHook($hook);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM);
        }
    }

    /** A winner who declines before the winner emails: the new winner gets the email with the others */
    public function testWinnerDeclinesBeforeTheWinnerEmails(): void
    {
        $module = $this->module();
        $hook = $this->api()->addHookBefore('FrontendPrizeDraw::notifyManager', function (HookEvent $event) {
            $event->replace = true;
            $event->return = true;
        });
        try {
            $draw = $this->endedDraw();
            $this->confirmedParticipants($draw, 5);
            $module->drawWinners($draw);
            $first = $module->participants()->winners($draw->id)[0];
            $this->assertTrue($module->withdrawParticipant($draw, (int)$first['id']));
            $this->assertCount(0, $this->mails, 'no winner email yet');
            $this->assertSame(3, $module->sendWinnerMails($draw), 'the new winner with the others');
        } finally {
            $this->api()->removeHook($hook);
        }
    }

    /** A participant who got the "not won" email and moves up gets an own winner email */
    public function testWinnerEmailToAParticipantWhoMovesUp(): void
    {
        $module = $this->module();
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 4);
        $module->drawWinners($draw);
        $repository = $module->participants();
        $repository->queueConsolations($draw->id);
        foreach ($repository->listByDraw($draw->id) as $row) {
            if (!(int)$row['is_winner']) {
                $repository->markConsolation((int)$row['id'], true);
            }
        }
        $old = $repository->winners($draw->id)[0];
        $new = $module->redrawPlace($draw, (int)$old['id']);
        $this->assertNotEmpty($new['consolation_sent_at']);
        $this->assertTrue($module->sendWinnerMail($draw, $new));
        $this->assertSame($this->t('Good news: you have moved up as a winner in "{title}"', ['title' => (string)$draw->title]), $this->mails[0]->subject);
        $this->assertStringContainsString($this->t('You recently received an email saying that you had not won. A winner has not taken their prize, so you have moved up.'), $this->mails[0]->body);

        $this->mails = [];
        $this->assertTrue($module->sendWinnerMail($draw, $repository->winners($draw->id)[1]));
        $this->assertStringNotContainsString($this->t('You recently received an email saying that you had not won. A winner has not taken their prize, so you have moved up.'), $this->mails[0]->body, 'normal winners get the normal email');
    }

    // ------------------------------------------------------------------ address for returns and questions

    /** Optional address of the module configuration: Return-Path, Reply-To and {contactemail} */
    public function testAddressForReturnsAndQuestions(): void
    {
        $module = $this->module();
        $before = $module->get('returnEmail');
        $hook = $this->api()->addHookBefore('FrontendPrizeDraw::notifyManager', function (HookEvent $event) {
            $event->replace = true;
            $event->return = true;
        });
        try {
            $draw = $this->endedDraw();
            $this->confirmedParticipants($draw, 1);
            $module->drawWinners($draw);
            $winner = $module->participants()->winners($draw->id)[0];
            $address = ['street' => 'Hauptstraße 1', 'zip' => '4020', 'city' => 'Linz', 'country' => '', 'phone' => '+43 732 123456'];

            // without: no Reply-To, no envelope sender, the sender address in the text
            $module->set('returnEmail', '');
            $this->assertSame('', $module->getReturnEmail());
            $this->assertSame($module->getSenderEmail(), $module->getContactEmail(), 'the sender address as contact');
            $this->assertTrue($module->sendClaimConfirmationMail($draw, array_merge($winner, $address)));
            $mail = $this->mails[0];
            $this->assertEmpty($mail->replyTo);
            $this->assertStringContainsString($this->t('If something is wrong, please write to us before the prize is sent: {contactemail}', ['contactemail' => $module->getSenderEmail()]), $mail->body);

            // with: Reply-To, envelope sender and the address in the text
            $this->mails = [];
            $module->set('returnEmail', 'gewinnspiel@beispiel.at');
            $this->assertSame('gewinnspiel@beispiel.at', $module->getContactEmail());
            $this->assertTrue($module->sendClaimConfirmationMail($draw, array_merge($winner, $address)));
            $mail = $this->mails[0];
            $this->assertSame('gewinnspiel@beispiel.at', $mail->replyTo, 'replies go to the address');
            $this->assertContains('-fgewinnspiel@beispiel.at', (array)$mail->param, 'undeliverable emails come back to the address');
            $this->assertStringContainsString($this->t('If something is wrong, please write to us before the prize is sent: {contactemail}', ['contactemail' => 'gewinnspiel@beispiel.at']), $mail->body);
            $intro = explode('{address}', $this->t("Hello {firstname},\n\nthank you, your prize in \"{title}\" is confirmed. We will send it to:\n\n{address}\n\nPhone: {phone}"))[0];
            $this->assertStringContainsString(strtr($intro, ['{firstname}' => $winner['firstname'], '{title}' => (string)$draw->title]), $mail->body, 'a receipt, no request to check the details again');
            $this->assertStringContainsString($this->t('Your prize will be sent in the next few days.'), $mail->body);

            // the placeholder in an own text of the draw
            $this->mails = [];
            $draw->of(false);
            $draw->set('fpd_mail_winner_body', "Hallo {firstname}\nFragen an {contactemail}");
            $this->api('pages')->save($draw, ['quiet' => true]);
            $draw = $this->api('pages')->getFresh($draw->id);
            $this->assertTrue($module->sendWinnerMail($draw, $winner));
            $this->assertStringContainsString('Fragen an gewinnspiel@beispiel.at', $this->mails[0]->body);

            $module->set('returnEmail', 'no address');
            $this->assertSame('', $module->getReturnEmail(), 'invalid: ignored');
        } finally {
            $module->set('returnEmail', $before);
            $this->api()->removeHook($hook);
        }
    }

    public function testCsv(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 5);
        $this->module()->drawWinners($draw);

        $lines = explode("\n", trim(substr($this->module()->winnersCsv($draw), 3)));
        $this->assertCount(4, $lines, 'header + 3 winners');
        $this->assertStringStartsWith('1;"1st prize";Frau;First', $lines[1], 'with the salutation');
        $this->assertStringStartsWith('3;"2nd prize";', $lines[3]);
    }

    // ------------------------------------------------------------------ GDPR

    public function testPersonalDataCannotBeDeletedBeforeTheEnd(): void
    {
        $draw = $this->createDraw(); // running
        $this->confirmedParticipants($draw, 2);
        $this->assertFalse($this->module()->canDeletePersonalData($draw));
        try {
            $this->module()->deletePersonalData($draw);
            $this->fail('Deleting must not be possible while people can still take part');
        } catch (WireException $e) {
            $this->assertSame(2, $this->module()->participants()->countByDraw($draw->id), 'nothing was deleted');
            $this->assertSame(0, (int)$this->api('pages')->getFresh($draw->id)->getUnformatted('fpd_deleted_at'));
        }
        $this->assertTrue($this->module()->canDeletePersonalData($draw, (int)$draw->getUnformatted('fpd_end') + 1), 'possible after the end');
    }

    public function testDeletePersonalData(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 5);
        $this->module()->drawWinners($draw);

        $this->assertSame(5, $this->module()->deletePersonalData($draw));

        $this->assertSame(0, $this->module()->participants()->countByDraw($draw->id));
        $draw = $this->api('pages')->getFresh($draw->id);
        $this->assertGreaterThan(0, (int)$draw->getUnformatted('fpd_deleted_at'));
        $this->assertSame(5, (int)$draw->getUnformatted('fpd_participants_total'), 'the anonymous statistics are kept');

        $this->expectException(WireException::class);
        $this->module()->drawWinners($draw);
    }
}
