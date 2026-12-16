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
