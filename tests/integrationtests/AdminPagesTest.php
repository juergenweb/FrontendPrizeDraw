<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * The admin pages render in the SwiperSlider look: cards, pill buttons, badges and the admin CSS.
 */
final class AdminPagesTest extends TestCase
{
    use SeedsDraw;

    protected function tearDown(): void
    {
        $this->api('input')->get->offsetUnset('id');
        $this->removeSeeds();
    }

    private function process(): \ProcessWire\ProcessFrontendPrizeDraw
    {
        return $this->api('modules')->get('ProcessFrontendPrizeDraw');
    }

    public function testOverview(): void
    {
        $draw = $this->createDraw(['fpd_auto_draw' => 1]);
        $html = $this->process()->execute();
        $this->assertStringContainsString('FpdCard', $html);
        $this->assertStringContainsString('./draw/?id=' . $draw->id, $html);
        $this->assertStringContainsString('FpdBadge Fpd--green', $html, 'status running and "automatic"');
        $this->assertStringContainsString('FpdBtn', $html, 'add button');
        $this->assertStringContainsString('FrontendPrizeDraw.css', implode(' ', iterator_to_array($this->api('config')->styles)), 'admin styles are loaded');
    }

    public function testDrawPage(): void
    {
        $draw = $this->createDraw();
        $this->api('input')->get->id = $draw->id;
        $html = $this->process()->executeDraw();
        foreach (['FpdStats', 'FpdMeta', 'name="fpd_action" value="draw"', 'value="delete"', 'FpdCard--danger', 'FpdCard Fpd--indigo'] as $part) {
            $this->assertStringContainsString($part, $html);
        }
        $this->assertMatchesRegularExpression('/value="draw" class="FpdBtn[^"]*" disabled/', $html, 'running: the draw button is disabled');
        $this->assertStringContainsString(sprintf($this->t('The winners can only be drawn after the end of participation (%s).'), date('d.m.Y H:i', (int)$draw->getUnformatted('fpd_end'))),
            html_entity_decode($html, ENT_QUOTES, 'UTF-8'), 'the end in the reason, in the usual date format');
        $this->assertMatchesRegularExpression('/FpdNote Fpd--amber.{0,200}<ul><li>/s', $html, 'two reasons (not ended, no participants): as a list');
        $this->assertStringContainsString(date('d.m.Y', (int)$draw->getUnformatted('fpd_start')), $html, 'formatted dates');
        $this->assertMatchesRegularExpression('/FpdSteps Fpd--green.*FpdStep--now" aria-current="step"/s', $html, 'the phases with the current one');
        $this->assertStringContainsString('FpdCheck--warning', $html, 'no participants yet: not enough for the prizes');
        $this->assertStringContainsString('id="fpd-cancel-form"', $html, 'the draw can be cancelled');
        $this->assertSame(20, preg_match_all('/name="fpd_testmail_types\[\]" value="[a-z]+" checked/', $html), 'a checkbox for every test email, all checked');
        $this->assertStringContainsString('data-fpd-mailpicker-all checked', $html, 'one checkbox for all');
        $this->assertSame(2, substr_count($html, 'data-fpd-mailpicker-groupall checked'), 'one checkbox per group (participants, managers)');
        $this->assertMatchesRegularExpression('/value="cancel" class="FpdBtn Fpd--red" disabled data-confirm="/', $html, 'disabled until a reason has been entered');
        $this->assertDoesNotMatchRegularExpression('/FpdCard__aside"><span class="FpdBadge/', $html, 'no status badge next to the edit button');
    }

    public function testCancelledDrawPage(): void
    {
        $draw = $this->createDraw(['fpd_cancelled_at' => time() - 60, 'fpd_cancel_reason' => '<p>The sponsor withdrew.</p>']);
        $this->api('input')->get->id = $draw->id;
        $html = $this->process()->executeDraw();
        $this->assertStringContainsString('FpdCancelReason', $html);
        $this->assertStringContainsString('The sponsor withdrew.', $html);
        $this->assertStringContainsString('FpdSteps Fpd--red', $html, 'status cancelled');
        $this->assertStringNotContainsString('fpd-cancel-form', $html, 'only once');
        $this->assertStringNotContainsString('value="draw"', $html, 'no draw any more');
    }

    /** After the deletion only the anonymous statistics are left: winners = one per place, at most the participants */
    /** The page editor of a draw has the tab "Management": phases, participant check and links to the cards of the management page */
    public function testManagementTabInThePageEditor(): void
    {
        $module = $this->api('modules')->get('FrontendPrizeDraw');
        $draw = $this->createDraw();
        $field = $module->buildManageInputfield($draw);
        $this->assertNotNull($field, 'a superuser can open the management page');
        $html = $field->value;
        $this->assertStringContainsString('FpdSteps', $html, 'the phases');
        $this->assertStringContainsString('FpdCheck', $html, 'running: the participant check');
        foreach (['overview', 'draw', 'cancel', 'gdpr'] as $card) {
            $this->assertStringContainsString('draw/?id=' . $draw->id . '#fpd-card-' . $card, $html, 'link to the card ' . $card);
        }
        $this->assertStringNotContainsString('<form', $html, 'no form inside the form of the page editor');
        $this->assertStringContainsString($module->getManageUrl($draw), (string)$module->buildManageHint($draw)->value, 'hint at the top of the editor');

        // the cards on the management page have the ids the links jump to
        $this->api('input')->get->id = $draw->id;
        $page = $this->process()->executeDraw();
        foreach (['overview', 'draw', 'testmails', 'cancel', 'gdpr'] as $card) {
            $this->assertStringContainsString('id="fpd-card-' . $card . '"', $page, 'card ' . $card);
        }

        $cancelled = $this->createDraw(['fpd_cancelled_at' => time() - 60, 'fpd_cancel_reason' => '<p>Sponsor</p>']);
        $cards = array_column($module->getManageActions($cancelled), 3);
        $this->assertNotContains('draw', $cards, 'a cancelled draw cannot be drawn');
        $this->assertNotContains('cancel', $cards, 'nor cancelled again');
        $this->assertContains('gdpr', $cards);
    }

    public function testCountsOfADeletedDraw(): void
    {
        $ended = ['fpd_start' => time() - 7200, 'fpd_end' => time() - 3600, 'fpd_deleted_at' => time()];
        $draw = $this->createDraw($ended + ['fpd_drawn_at' => time() - 1800, 'fpd_participants_total' => 2]); // 3 places
        [$participants, $winners] = $this->process()->renderDeletedCounts($draw);
        $this->assertStringContainsString('2</span>', $participants);
        $this->assertStringContainsString('2 / 3', $winners, 'fewer participants than places');

        $draw = $this->createDraw($ended + ['fpd_drawn_at' => time() - 1800, 'fpd_participants_total' => 10]);
        $this->assertStringContainsString('3 / 3', $this->process()->renderDeletedCounts($draw)[1]);

        $draw = $this->createDraw($ended);
        $winners = $this->process()->renderDeletedCounts($draw)[1];
        $this->assertStringContainsString('fa-ban', $winners, 'deleted without a draw');
        $this->assertStringNotContainsString(' / ', $winners);
    }

    /** Same first and last name with different email addresses: marked as a possible double entry */
    public function testPossibleDoubleEntries(): void
    {
        $draw = $this->createDraw();
        $repository = $this->module()->participants();
        foreach (['Max Muster' => 'fpd-dup-1', ' max  MUSTER ' => 'fpd-dup-2', 'Eva Muster' => 'fpd-dup-3'] as $name => $email) {
            [$first, $last] = preg_split('/\s+/', trim($name));
            $repository->add($draw->id, ['email' => "$email@example.com", 'firstname' => $first, 'lastname' => $last, 'token' => bin2hex(random_bytes(8))]);
        }
        $this->assertCount(2, $repository->possibleDuplicates($draw->id));
        $this->api('input')->get->id = $draw->id;
        $html = html_entity_decode($this->process()->executeDraw(), ENT_QUOTES, 'UTF-8');
        $this->assertSame(2, substr_count($html, $this->tAdmin('Possible double entry')), 'both entries are marked');
        $this->assertStringContainsString(sprintf($this->tAdmin('%d entries could be the same person with different email addresses: same first and last name (and the same date of birth, if it is asked). This is only a hint, not a proof: check them before the draw and remove double entries if your terms of participation allow only one entry per person.'), 2), $html);
    }

    /** A draft: note on the management page and a badge in the list of draws */
    public function testDraftOnTheManagementPage(): void
    {
        $draw = $this->createDraw();
        $draw->of(false);
        $draw->addStatus(\ProcessWire\Page::statusUnpublished);
        $this->api('pages')->save($draw, ['quiet' => true]);
        $draw = $this->api('pages')->getFresh($draw->id);
        $this->api('input')->get->id = $draw->id;
        $html = html_entity_decode($this->process()->executeDraw(), ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString($this->tAdmin('This prize draw is a draft: visitors do not see it, no emails are sent and nothing is drawn. Logged in prize draw managers see a preview on the page; entries are not saved there. Publish the page in the page editor to start the prize draw. As soon as somebody has taken part, it cannot be set back to a draft.'), $html);
        $this->assertStringContainsString($this->tAdmin('Draft'), html_entity_decode($this->process()->execute(), ENT_QUOTES, 'UTF-8'), 'badge in the list');
    }

    /** A cached page that shows a running draw: warning on the management page, none after the end */
    public function testWarningAboutACachedPageWithTheForm(): void
    {
        $draw = $this->createDraw();
        $home = $this->api('pages')->get(1);
        $repository = $this->module()->participants();
        $repository->add($draw->id, ['email' => 'fpd-cache@example.com', 'firstname' => 'C', 'lastname' => 'Cache', 'token' => bin2hex(random_bytes(8)), 'page_id' => $home->id]);
        $this->api('input')->get->id = $draw->id;
        // The whole sentence block is one translatable string, so translate it as a whole.
        $warning = 'A page that shows this prize draw is cached. The participation form does not work on cached pages: FrontendForms keeps its protection against spam (CSRF token, CAPTCHA, minimum time) in the session of the visitor, so a cached form is rejected for every guest. You do not notice it while you are logged in, because ProcessWire does not cache pages for logged-in users.';
        $before = (int)$home->template->cache_time;
        try {
            $home->template->cache_time = 0; // in memory only, never saved
            $this->assertSame([], $this->module()->getCachedShowingPages($draw));
            $this->assertStringNotContainsString($this->tAdmin($warning), html_entity_decode($this->process()->executeDraw(), ENT_QUOTES, 'UTF-8'), 'no cache: no warning');

            $home->template->cache_time = 3600;
            $cached = $this->module()->getCachedShowingPages($draw);
            $this->assertCount(1, $cached);
            $this->assertSame($home->id, $cached[0]['page']->id);
            $this->assertContains('template', $cached[0]['caches']);
            $html = html_entity_decode($this->process()->executeDraw(), ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString($this->tAdmin($warning), $html, 'the form is shown: warning');
            $this->assertStringContainsString(sprintf($this->tAdmin('template "%s"'), $home->template->name), $html, 'names the template');

            $draw->of(false);
            $draw->set('fpd_start', time() - 7200);
            $draw->set('fpd_end', time() - 60);
            $this->api('pages')->save($draw, ['quiet' => true]);
            $this->assertStringNotContainsString($this->tAdmin($warning), html_entity_decode($this->process()->executeDraw(), ENT_QUOTES, 'UTF-8'), 'ended: the cache is fine');
        } finally {
            $home->template->cache_time = $before;
        }
    }

    /** Remove a single participant on the management page: button with a confirmation, explanation, winner drawn again */
    public function testRemoveASingleParticipant(): void
    {
        $draw = $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 60]);
        $module = $this->module();
        $repository = $module->participants();
        foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
            $token = bin2hex(random_bytes(8));
            $repository->add($draw->id, ['email' => "fpd-remove-$name@example.com", 'firstname' => ucfirst($name), 'lastname' => 'Remove', 'token' => $token]);
            $repository->confirm($draw->id, $token);
        }
        $input = $this->api('input');
        $input->get->id = $draw->id;
        $html = $this->process()->executeDraw();
        $this->assertSame(5, substr_count($html, 'name="fpd_action" value="removeparticipant"'), 'a button for every participant');
        $this->assertStringContainsString('data-fpd-confirm="', $html, 'with a confirmation in the browser');
        $this->assertStringContainsString($this->tAdmin('Remove a single participant, e.g. if somebody no longer wants to take part. Every email to the participants contains a link to withdraw the participation, which deletes the data at once. But many people ask by phone or email instead, or cannot find the email any more; under the GDPR you have to carry out such a deletion request anyway. Removing a winner whose prize has not been sent yet draws the place again at once; the new winner gets the winner email if the winner emails have already been sent. The log records the removal without the email address.'),
            html_entity_decode($html, ENT_QUOTES, 'UTF-8'), 'the explanation why');
        $this->assertStringContainsString('confirm.js', implode(' ', iterator_to_array($this->api('config')->scripts)));
        $this->assertStringNotContainsString($this->tAdmin('Possible double entry'), html_entity_decode($html, ENT_QUOTES, 'UTF-8'), 'different names: no double entries');

        $mails = [];
        $hooks = [
            $this->api()->addHookBefore('WireMail::send', function (\ProcessWire\HookEvent $event) use (&$mails) {
                $event->replace = true;
                $event->return = 1;
                $mails[] = $event->object;
            }, ['priority' => 200]),
            $this->api()->addHookBefore('Session::redirect', function (\ProcessWire\HookEvent $event) {
                $event->replace = true; // no redirect (and no exit) in the test
            }),
        ];
        $csrf = $this->api('session')->CSRF;
        $post = function (int $id, string $action = 'removeparticipant') use ($input, $csrf) {
            $input->post->fpd_action = $action;
            $input->post->participant = $id;
            $input->post->{$csrf->getTokenName()} = $csrf->getTokenValue();
        };
        try {
            // a participant who did not win
            $other = $repository->listByDraw($draw->id)[0];
            $post((int)$other['id']);
            $this->process()->executeDraw();
            $this->assertNull($repository->get($draw->id, (int)$other['id']), 'deleted');
            $this->assertSame(4, $repository->countByDraw($draw->id));

            // a winner: the place is drawn again
            $module->drawWinners($draw);
            $winners = count($repository->winners($draw->id));
            $this->assertLessThan(4, $winners, 'at least one participant is left to move up');

            // consent to the publication of the name: badge "anonymous" without, button "Hide name" with consent
            $consenting = $repository->winners($draw->id)[0];
            $repository->setPublishConsent($draw->id, (int)$consenting['id'], true);
            $page = html_entity_decode($this->process()->executeDraw(), ENT_QUOTES, 'UTF-8');
            $this->assertSame(1, substr_count($page, 'value="hidename"'), 'only for the winner with consent');
            $this->assertSame($winners - 1, substr_count($page, $this->tAdmin('No consent to the publication: the page shows "Winner (anonymous)".')), 'the others without consent');
            $post((int)$consenting['id'], 'hidename');
            $this->process()->executeDraw();
            $this->assertSame(0, (int)$repository->get($draw->id, (int)$consenting['id'])['publish_consent'], 'hidden on request');
            $winner = $repository->winners($draw->id)[0];
            $post((int)$winner['id']);
            $this->process()->executeDraw();
            $this->assertNull($repository->get($draw->id, (int)$winner['id']));
            $this->assertCount($winners, $repository->winners($draw->id), 'a participant has moved up');
            $this->assertContains((int)$winner['place'], array_map(fn($w) => (int)$w['place'], $repository->winners($draw->id)), 'for the same place');
        } finally {
            foreach ($hooks as $hook) {
                $this->api()->removeHook($hook);
            }
            foreach (['fpd_action', 'participant', $csrf->getTokenName()] as $name) {
                $input->post->offsetUnset($name);
            }
        }
    }

    /** Statistics with charts of FrontendForms; the anonymous snapshot stays after the deletion of the personal data */
    public function testStatistics(): void
    {
        $draw = $this->createDraw([
            'fpd_start' => time() - 3 * 86400, 'fpd_end' => time() - 60,
            'fpd_question' => 'Capital of Austria?', 'fpd_answer_free' => 0, 'fpd_answer_options' => "*Wien\nGraz",
        ]);
        $repository = $this->module()->participants();
        foreach (['Wien', 'Wien', 'Graz'] as $i => $answer) {
            $token = bin2hex(random_bytes(8));
            $repository->add($draw->id, ['email' => "fpd-stats-$i-" . bin2hex(random_bytes(3)) . '@example.com', 'firstname' => 'S', 'answer' => $answer, 'answer_correct' => $answer === 'Wien', 'token' => $token], time() - 86400);
            if ($i < 2) {
                $repository->confirm($draw->id, $token);
            }
        }
        $stats = $this->module()->getStatistics($draw);
        $this->assertSame(3, $stats['total']);
        $this->assertSame(2, $stats['confirmed']);
        $this->assertSame(['Wien' => 2, 'Graz' => 1], $stats['answers']);

        $this->api('input')->get->id = $draw->id;
        $html = $this->process()->executeDraw();
        $this->assertStringContainsString('FpdCharts', $html, 'statistics card');
        $this->assertStringContainsString('data-ff-chart=', $html, 'charts of FrontendForms');
        $this->assertStringContainsString('67 %', $html, 'confirmation rate');
        preg_match_all('/data-ff-chart="([^"]*)"/', $html, $matches);
        $types = array_map(fn($json) => json_decode(html_entity_decode($json, ENT_QUOTES), true)['type'] ?? null, $matches[1]);
        $this->assertContains('line', $types, 'registrations per day as a line chart');

        $this->module()->deletePersonalData($draw);
        $draw = $this->api('pages')->getFresh($draw->id);
        $this->assertSame(0, $repository->countByDraw($draw->id), 'participants deleted');
        $kept = $this->module()->getStatistics($draw);
        $this->assertSame(3, $kept['total'], 'the snapshot stays');
        $this->assertStringNotContainsString('@example.com', json_encode($kept), 'no personal data in the snapshot');
        $this->assertStringContainsString('data-ff-chart=', $this->process()->executeDraw(), 'charts also after the deletion');

        $this->api('pages')->delete($draw, true);
        $this->assertNull($repository->loadStatistics($draw->id), 'removed with the draw page');
    }
}
