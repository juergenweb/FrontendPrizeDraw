<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;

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
        $this->assertMatchesRegularExpression('/<tr id=["\']fpd-card-draw-' . $draw->id . '["\']/', $html, 'jump mark of the breadcrumb of the management page');
        $this->assertStringContainsString('FpdBadge Fpd--green', $html, 'status running and "automatic"');
        $this->assertStringContainsString('FpdBtn', $html, 'add button');
        $this->assertStringContainsString('FrontendPrizeDraw.css', implode(' ', iterator_to_array($this->api('config')->styles)), 'admin styles are loaded');
    }

    /** Menu above every page, comparison and prize values on their own page */
    public function testMenuAndStatisticsPage(): void
    {
        $draw = $this->createDraw(['title' => 'FPD menu test']);
        $process = $this->process();
        $url = $this->api('modules')->get('FrontendPrizeDraw')->getDrawsParent()->url;
        $overview = $process->execute();
        foreach (['statistics/', 'partners/', 'privacy/'] as $path) {
            $this->assertStringContainsString('href="' . $url . $path . '"', $overview, $path);
        }
        $this->assertStringContainsString('module/edit?name=FrontendPrizeDraw"', $overview, 'superuser: settings');
        $this->assertStringNotContainsString('data-fpd-prizevalues=', $overview, 'moved to the statistics page');
        $active = fn(string $path): string => '<li class="uk-active"><a href="' . $url . $path . '"';
        $this->assertStringContainsString($active(''), $overview);
        $statistics = $process->executeStatistics();
        $this->assertStringContainsString($active('statistics/'), $statistics);
        $this->assertStringContainsString('data-fpd-prizevalues=', $statistics);
        $this->assertStringContainsString($active('partners/'), $process->executePartners());
        $this->assertStringContainsString($active('privacy/'), $process->executePrivacy());
        $this->api('input')->get->id = $draw->id;
        try {
            $this->assertStringContainsString($active(''), $process->executeDraw(), 'page of a draw');
        } finally {
            $this->api('input')->get->id = null;
        }
    }

    /** The card "To do" on the overview: what the managers have to do, with a link to the place */
    public function testToDoList(): void
    {
        $process = $this->process();
        $running = $this->createDraw();
        $this->assertSame([], $process->getTodos($running), 'a running draw: nothing to do');
        $ended = $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 60]);
        $this->addParticipant($ended->id, 'todo1@example.com');
        $this->addParticipant($ended->id, 'todo2@example.com');
        $todos = $process->getTodos($ended);
        $this->assertSame(['draw'], array_column($todos, 'key'));
        $this->assertTrue($todos[0]['action']);
        $html = $process->execute();
        $this->assertStringContainsString('./draw/?id=' . $ended->id . '#fpd-card-draw', $html);
        $this->assertStringContainsString('FpdTodos', $html);

        $hook = $this->api()->addHookBefore('WireMail::send', function (\ProcessWire\HookEvent $event) {
            $event->replace = true;
            $event->return = 1;
        });
        try {
            $this->module()->drawWinners($ended);
        } finally {
            $this->api()->removeHook($hook);
        }
        $keys = array_column($process->getTodos($this->api('pages')->getFresh($ended->id)), 'key');
        $this->assertNotContains('draw', $keys, 'drawn: nothing more to draw');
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
        $this->assertSame(23, preg_match_all('/name="fpd_testmail_types\[\]" value="[a-z]+" checked/', $html), 'a checkbox for every test email, all checked');
        $this->assertStringContainsString('data-fpd-mailpicker-all checked', $html, 'one checkbox for all');
        $this->assertSame(2, substr_count($html, 'data-fpd-mailpicker-groupall checked'), 'one checkbox per group (participants, managers)');
        $this->assertMatchesRegularExpression('/value="cancel" class="FpdBtn Fpd--red" disabled data-confirm="/', $html, 'disabled until a reason has been entered');
        $this->assertDoesNotMatchRegularExpression('/FpdCard__aside"><span class="FpdBadge/', $html, 'no status badge next to the edit button');
        $this->assertStringContainsString('page/edit/?id=' . $draw->id . '#ProcessPageEditContent', $html, 'the page editor opens on the tab "Content"');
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
        $status = (string)$module->buildEditorStatus($draw)->value;
        $this->assertStringContainsString($module->getManageUrl($draw), $status, 'status bar at the top of the editor: link to the management page');
        $this->assertStringContainsString('data-fpd-tabs=', $status, 'the tabs of the editor');
        $tabs = json_decode(html_entity_decode((string)preg_replace('/^.*data-fpd-tabs="([^"]*)".*$/s', '$1', $status), ENT_QUOTES, 'UTF-8'), true);
        $this->assertSame(array_keys($module->getEditorTabs()), array_column($tabs, 'key'));
        $glance = (string)$module->buildEditorGlance($draw)->value;
        $this->assertStringContainsString('data-fpd-save', $glance, 'save button next to the fields');
        $this->assertStringContainsString('data-fpd-tab-link="prizes"', $glance);
        $draw->of(false);
        $draw->set('fpd_auto_draw', 1);
        $day = html_entity_decode((string)$module->buildEditorGlance($draw)->value, ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString(sprintf($this->t('on %s'), $module->formatEnd((int)$draw->getUnformatted('fpd_end'))), $day, 'automatic draw: day of the draw');
        $this->assertStringContainsString('FpdGlance__badge--amber', $day, 'not drawn yet');
        $draw->set('fpd_drawn_at', 1798000000);
        $day = html_entity_decode((string)$module->buildEditorGlance($draw)->value, ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString(sprintf($this->t('on %s'), $module->formatDateTime(1798000000)), $day, 'after the draw: when it was drawn');
        $this->assertStringContainsString('FpdGlance__badge--green', $day, 'drawn');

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

    /** Ended without anybody who can be drawn: one note "no draw" instead of the automatic and the fallback draw */
    public function testEndedWithoutParticipants(): void
    {
        $module = $this->api('modules')->get('FrontendPrizeDraw');
        $draw = $this->createDraw(['fpd_auto_draw' => 1, 'fpd_start' => time() - 7200, 'fpd_end' => time() - 60]);
        $this->api('input')->get->id = $draw->id;
        $page = html_entity_decode($this->process()->executeDraw(), ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString($this->tAdmin('No draw: nobody can be drawn.'), $page);
        $this->assertSame(1, substr_count($page, $this->tAdmin('There are no participants who can be drawn (confirmed and with the correct answer).')), 'the reason only once');
        $this->assertStringNotContainsString($this->tAdmin('This prize draw is drawn automatically after the end. You can also draw it manually.'), $page);
        $this->assertStringNotContainsString('fa-clock-o', substr($page, (int)strpos($page, 'id="fpd-card-draw"'), 3000), 'no fallback draw');
        $glance = html_entity_decode((string)$module->buildEditorGlance($draw)->value, ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString($this->t('No draw: nobody took part'), $glance);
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
        $this->assertStringContainsString(sprintf($this->tAdmin('%d entries could be the same person with different email addresses: same first and last name. This is only a hint, not a proof: check them before the draw and remove double entries if your terms of participation allow only one entry per person.'), 2), $html);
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
        $this->assertStringContainsString($this->tAdmin('Remove a single participant, e.g. if somebody no longer wants to take part. The confirmation email and the reminder contain a link to withdraw the participation, which deletes the data at once. But many people ask by phone or email instead, or cannot find the email any more; under the GDPR you have to carry out such a deletion request anyway. Removing a winner whose prize has not been sent yet draws the place again at once; the new winner gets the winner email if the winner emails have already been sent. The log records the removal without the email address.'),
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

            // a participant who has not won (yet): the button in the list of all participants
            $loser = array_values(array_filter($repository->listByDraw($draw->id), fn($p) => !(int)$p['is_winner']))[0];
            $repository->setPublishConsent($draw->id, (int)$loser['id'], true);
            $page = html_entity_decode($this->process()->executeDraw(), ENT_QUOTES, 'UTF-8');
            $this->assertSame(2, substr_count($page, 'value="hidename"'), 'also in the list of all participants');
            $post((int)$loser['id'], 'hidename');
            $this->process()->executeDraw();
            $this->assertSame(0, (int)$repository->get($draw->id, (int)$loser['id'])['publish_consent'], 'withdrawn before the participant wins');
            $page = html_entity_decode($this->process()->executeDraw(), ENT_QUOTES, 'UTF-8');
            $this->assertSame(1, substr_count($page, 'value="hidename"'));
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

    /** After the deletion of the personal data: the winners on the page, "Hide name" removes a kept short name */
    public function testPublishedWinnersAfterTheDeletion(): void
    {
        $draw = $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 60]);
        $module = $this->module();
        $repository = $module->participants();
        foreach (['a', 'b', 'c', 'd'] as $name) {
            $token = bin2hex(random_bytes(8));
            $repository->add($draw->id, ['email' => "fpd-published-$name@example.com", 'firstname' => ucfirst($name) . 'name', 'lastname' => 'Published', 'token' => $token, 'publish_consent' => true]);
            $repository->confirm($draw->id, $token);
        }
        $module->drawWinners($draw);
        $module->deletePersonalData($draw);
        $draw = $this->api('pages')->getFresh($draw->id);
        $input = $this->api('input');
        $input->get->id = $draw->id;
        $html = html_entity_decode($this->process()->executeDraw(), ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString($this->tAdmin('Winners on the page'), $html);
        $this->assertSame(3, substr_count($html, 'value="hidepublished"'), 'a button for every published name');
        $this->assertStringContainsString('name P.', $html);

        $hooks = [$this->api()->addHookBefore('Session::redirect', function (\ProcessWire\HookEvent $event) {
            $event->replace = true; // no redirect (and no exit) in the test
        })];
        $csrf = $this->api('session')->CSRF;
        try {
            $input->post->fpd_action = 'hidepublished';
            $input->post->place = 1;
            $input->post->{$csrf->getTokenName()} = $csrf->getTokenValue();
            $this->process()->executeDraw();
            foreach (['fpd_action', 'place', $csrf->getTokenName()] as $name) {
                $input->post->offsetUnset($name);
            }
            $html = html_entity_decode($this->process()->executeDraw(), ENT_QUOTES, 'UTF-8');
            $this->assertSame(2, substr_count($html, 'value="hidepublished"'), 'the name of place 1 is hidden');
            $this->assertTrue($module->getPublicWinners($draw)[0]['anonymous']);
        } finally {
            foreach ($hooks as $hook) {
                $this->api()->removeHook($hook);
            }
            foreach (['fpd_action', 'place', $csrf->getTokenName()] as $name) {
                $input->post->offsetUnset($name);
            }
        }
    }

    /** Total value of all prizes in the statistics: calculated on every call, also without participants */
    public function testTotalValueOfAllPrizes(): void
    {
        $draw = $this->createDraw([], [[1, null, 'Gutschein'], [2, null, 'Sachpreis'], [3, null, 'Dienstleistung']]);
        foreach ($draw->fpd_prizes as $i => $item) {
            $item->of(false);
            $item->fpd_prize_value = [50, 120, 80][$i];
            $item->save('fpd_prize_value');
        }
        $this->api('input')->get->id = $draw->id;
        $html = $this->process()->executeDraw();
        $this->assertStringContainsString($this->tAdmin('Total value of all prizes'), html_entity_decode($html, ENT_QUOTES, 'UTF-8'), 'in the language of the test run');
        $this->assertStringContainsString('250,00&nbsp;&euro;', $html);

        // a prize removed: the total changes at once
        $draw = $this->api('pages')->getFresh($draw->id);
        $draw->of(false);
        $draw->fpd_prizes->remove($draw->fpd_prizes->last());
        $draw->save('fpd_prizes');
        $this->api('pages')->uncacheAll();
        $this->assertStringContainsString('170,00&nbsp;&euro;', $this->process()->executeDraw());
        $this->api('pages')->delete($this->api('pages')->getFresh($draw->id), true);
    }

    /** Overview: bar chart of the prize values of all draws with a year filter; the real draws are only read */
    public function testPrizeValuesOnTheOverview(): void
    {
        $draw = $this->createDraw(['title' => 'FPD prize value test', 'fpd_start' => mktime(12, 0, 0, 6, 1, 2019), 'fpd_end' => mktime(12, 0, 0, 6, 30, 2019)], [[1, null, 'Gutschein'], [2, 4, 'Buch']]);
        $html = $this->process()->renderPrizeValues($this->api('pages')->find('id=' . $draw->id . ', include=all'));
        $this->assertStringContainsString('<option value="2019" selected>2019</option>', $html, 'the only year with prize draws is chosen');
        $this->assertStringContainsString($this->tAdmin('All years'), html_entity_decode($html, ENT_QUOTES, 'UTF-8'), 'in the language of the test run');
        $this->assertStringContainsString('400,00&nbsp;&euro;', $html, '100 € for place 1 and 3 x 100 € for places 2 to 4');
        $this->assertStringContainsString('FPD prize value test – 400,00', $html, 'the value next to the bar');
        $this->assertStringContainsString('&quot;indexAxis&quot;:&quot;y&quot;', $html, 'horizontal bars');
        $this->assertStringContainsString('data-fpd-prizevalues=', $html, 'the data for the year filter');
        $this->assertSame('', $this->process()->renderPrizeValues(new \ProcessWire\PageArray()), 'no prize draws');
        $this->api('pages')->delete($this->api('pages')->getFresh($draw->id), true);
    }

    /** Year report as PDF: only the draws drawn in the year and only the drawn places */
    public function testYearReportAsPdf(): void
    {
        $pages = $this->api('pages');
        $draw = $this->createDraw(['title' => 'FPD year report test', 'fpd_start' => mktime(10, 0, 0, 5, 1, 2018), 'fpd_end' => mktime(10, 0, 0, 5, 20, 2018)],
            [[1, null, 'Gutschein'], [2, 5, 'Buch']]);
        $draw->of(false);
        $draw->set('fpd_drawn_at', mktime(12, 0, 0, 5, 21, 2018));
        $draw->set('fpd_participants_total', 3); // 5 places, 3 participants: places 1 to 3 drawn
        $pages->save($draw, ['quiet' => true]);
        $other = $this->createDraw(['title' => 'FPD year report not drawn', 'fpd_start' => mktime(10, 0, 0, 6, 1, 2018), 'fpd_end' => mktime(10, 0, 0, 6, 20, 2018)]);
        try {
            $html = $this->process()->renderPrizeValues($pages->find('id=' . $draw->id . '|' . $other->id . ', include=all'));
            $this->assertStringContainsString('action="../report/"', $html, 'export button on the statistics page');
            $this->assertStringContainsString('<option value="2018" selected>2018</option>', $html, 'only years with a draw');

            $this->assertStringContainsString('/FontFile2', $this->process()->buildYearReport(2018), 'the Unicode font is embedded');
            $pdf = $this->process()->buildYearReport(2018, false, false); // readable text with the standard font
            $this->assertStringStartsWith('%PDF', $pdf);
            $this->assertStringContainsString('FPD year report test', $pdf);
            $this->assertStringNotContainsString('FPD year report not drawn', $pdf, 'not drawn: not in the report');
            $this->assertStringContainsString('300,00 ' . "\x80", $pdf, '100 € for place 1 and 2 x 100 € for places 2 and 3');
            $this->assertStringNotContainsString('500,00', $pdf, 'places 4 and 5 were not drawn');
            $this->assertStringContainsString('21.05.2018', $pdf, 'date of the draw');
            $this->assertStringNotContainsString('FPD year report test', $this->process()->buildYearReport(2019, false, false), 'another year');
            // month report: the day of the draw decides (21 May 2018)
            $this->assertStringContainsString('name="month"', $html, 'month selection');
            $may = $this->process()->buildYearReport(2018, false, false, 5);
            $this->assertStringContainsString('FPD year report test', $may);
            $domain = $this->process()->reportDomain();
            $this->assertStringNotContainsString('www.', $domain);
            if ($domain !== '') {
                $this->assertStringContainsString(sprintf($this->tAdmin('Month report prize draws on %s'), $domain), $may, 'heading with the domain');
            }
            $this->assertStringContainsString('2018', $may);
            $this->assertStringNotContainsString('FPD year report test', $this->process()->buildYearReport(2018, false, false, 6), 'another month');
        } finally {
            $pages->delete($pages->getFresh($draw->id), true);
            $pages->delete($pages->getFresh($other->id), true);
        }
    }

    /** Month and year report by email: PDF attached, only with drawn prize draws, every period only once */
    public function testReportsByEmail(): void
    {
        $pages = $this->api('pages');
        $cache = $this->api('cache');
        $module = $this->module();
        $draw = $this->createDraw(['title' => 'FPD report email test', 'fpd_start' => mktime(10, 0, 0, 3, 1, 2017), 'fpd_end' => mktime(10, 0, 0, 3, 9, 2017)],
            [[1, null, 'Gutschein']]);
        $draw->of(false);
        $draw->set('fpd_drawn_at', mktime(12, 0, 0, 3, 10, 2017));
        $draw->set('fpd_participants_total', 2);
        $pages->save($draw, ['quiet' => true]);

        $before = [];
        foreach (['reportMonthly', 'reportYearly', 'reportRecipients'] as $key) {
            $before[$key] = $module->get($key);
        }
        $cached = [FrontendPrizeDraw::CACHE_MONTH_REPORT => $cache->get(FrontendPrizeDraw::CACHE_MONTH_REPORT), FrontendPrizeDraw::CACHE_YEAR_REPORT => $cache->get(FrontendPrizeDraw::CACHE_YEAR_REPORT)];
        $mails = [];
        $hook = $this->api()->addHookBefore('WireMail::send', function (\ProcessWire\HookEvent $event) use (&$mails) {
            $event->replace = true;
            $event->return = 1;
            $mails[] = $event->object;
        }, ['priority' => 200]);
        try {
            $module->set('reportMonthly', 1);
            $module->set('reportYearly', 0);
            $module->set('reportRecipients', "buchhaltung@example.com\nchef@example.com");
            $cache->save(FrontendPrizeDraw::CACHE_MONTH_REPORT, '2017-02');

            $this->assertSame(0, $module->runPeriodReports(mktime(6, 30, 0, 4, 1, 2017)), 'before 7:00');
            $this->assertSame(2, $module->runPeriodReports(mktime(7, 5, 0, 4, 1, 2017)), 'report of March 2017 to both recipients');
            $this->assertSame(['buchhaltung@example.com', 'chef@example.com'], [array_keys($mails[0]->to)[0], array_keys($mails[1]->to)[0]], 'one email per recipient');
            $this->assertStringContainsString('2017', $mails[0]->subject);
            $this->assertStringNotContainsString('[', $mails[0]->subject, 'no test');
            $attachments = $mails[0]->attachments;
            $this->assertCount(1, $attachments, 'the PDF');
            $this->assertStringEndsWith('-2017-03.pdf', (string)array_keys($attachments)[0]);
            $this->assertStringContainsString('100,00', $mails[0]->body, 'total value in the text');
            $this->assertSame('2017-03', $cache->get(FrontendPrizeDraw::CACHE_MONTH_REPORT));
            $this->assertSame(0, $module->runPeriodReports(mktime(9, 0, 0, 4, 2, 2017)), 'only once');

            $mails = [];
            $this->assertSame(0, $module->sendPeriodReport(2017, 2), 'nothing drawn in February: no email');
            $this->assertSame(2, $module->sendPeriodReport(2017, 2, true), 'test: also without drawn prize draws');
            $this->assertStringContainsString('[' . $this->t('TEST') . ']', $mails[0]->subject);
            $this->assertSame(2, $module->sendPeriodReport(2017), 'year report');
        } finally {
            $this->api()->removeHook($hook);
            foreach ($before as $key => $value) {
                $module->set($key, $value);
            }
            foreach ($cached as $name => $value) {
                $value === null ? $cache->delete($name) : $cache->save($name, $value);
            }
            $pages->delete($pages->getFresh($draw->id), true);
        }
    }

    /** Only whole euros in the page editor: "12,50" would otherwise be saved as 1250 */
    public function testPrizeValueOnlyInWholeEuros(): void
    {
        foreach (['12,50' => true, '12.5' => true, '250 €' => true, '250' => false, ' 80 ' => false] as $raw => $error) {
            $inputfield = $this->api('modules')->get('InputfieldInteger');
            $inputfield->attr('name', 'fpd_prize_value_repeater9999');
            $data = ['fpd_prize_value_repeater9999' => $raw];
            $input = new \ProcessWire\WireInputData($data);
            $inputfield->processInput($input);
            $this->assertSame($error, (bool)$inputfield->getErrors(true), "input '$raw'");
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
        $this->assertEquals(['Wien' => 2, 'Graz' => 1], $stats['answers'], 'the order of the rows is not fixed');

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
