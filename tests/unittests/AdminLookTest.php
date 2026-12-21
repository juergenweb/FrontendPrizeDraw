<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;
use ProcessWire\ProcessFrontendPrizeDraw;

/**
 * Admin look (same as SwiperSlider): icons and group colors of the fields, status badges, the admin CSS.
 */
final class AdminLookTest extends TestCase
{
    private const CSS = __DIR__ . '/../../assets/admin/FrontendPrizeDraw.css';

    protected function setUp(): void
    {
        // the sanitizer is only needed for entities()
        $GLOBALS['fpd_test_fuel']['sanitizer'] = new class {
            public function entities($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
        };
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['fpd_test_fuel']['sanitizer']);
    }

    private function definitions(string $method): array
    {
        return (new \ReflectionMethod(FrontendPrizeDraw::class, $method))->invoke(new FrontendPrizeDraw());
    }

    public function testEveryFieldHasAnIconAndAColor(): void
    {
        $names = array_merge(
            ['title', FrontendPrizeDraw::SELECT_FIELD],
            array_keys($this->definitions('getFieldDefinitions')),
            array_keys($this->definitions('getPrizeFieldDefinitions'))
        );
        foreach ($names as $name) {
            $this->assertArrayHasKey($name, FrontendPrizeDraw::FIELD_LOOK, "$name has no icon and color");
        }
    }

    public function testEveryColorExistsInTheCss(): void
    {
        $css = (string)file_get_contents(self::CSS);
        $colors = array_unique(array_column(FrontendPrizeDraw::FIELD_LOOK, 1));
        foreach (['slate', 'blue', 'green', 'violet', 'orange', 'teal', 'pink', 'indigo', 'cyan', 'red', 'amber'] as $color) {
            $colors[] = $color;
        }
        foreach (array_unique($colors) as $color) {
            $this->assertStringContainsString(".Fpd--$color, .FpdCfg--$color {", $css, "color $color is missing in the CSS");
        }
    }

    public function testTheCssHasTheSwiperSliderElements(): void
    {
        $css = (string)file_get_contents(self::CSS);
        foreach (['.FpdCard', '.FpdBtn', '.FpdBadge', '.FpdIcon', '.FpdStat', '.InputfieldHeaderIcon', 'appearance: none'] as $selector) {
            $this->assertStringContainsString($selector, $css);
        }
        $this->assertSame(substr_count($css, '{'), substr_count($css, '}'), 'balanced braces');
    }

    /** Exactly the colors of SwiperSlider (FieldSettings.css), no own shades */
    public function testColorsAreTheSwiperSliderPalette(): void
    {
        $css = (string)file_get_contents(self::CSS);
        $swiper = [
            'slate' => ['#475569', 'rgba(71, 85, 105, 0.13)'], 'blue' => ['#2f8cff', 'rgba(47, 140, 255, 0.13)'],
            'green' => ['#16a34a', 'rgba(22, 163, 74, 0.13)'], 'violet' => ['#8b5cf6', 'rgba(139, 92, 246, 0.14)'],
            'orange' => ['#d97706', 'rgba(245, 158, 11, 0.16)'], 'teal' => ['#0d9488', 'rgba(13, 148, 136, 0.13)'],
            'pink' => ['#db2777', 'rgba(219, 39, 119, 0.12)'], 'indigo' => ['#4f46e5', 'rgba(79, 70, 229, 0.12)'],
            'cyan' => ['#0891b2', 'rgba(8, 145, 178, 0.13)'],
        ];
        foreach ($swiper as $name => [$color, $tint]) {
            $this->assertStringContainsString(".Fpd--$name, .FpdCfg--$name { --fpd: $color; --fpd-tint: $tint; }", $css);
        }
        $this->assertStringNotContainsString('--fpd-dark', $css, 'no own darker shades');
        $this->assertMatchesRegularExpression('/\.FpdBadge \{[^}]*border: 1px solid currentColor;[^}]*background: #fff;/s', $css, 'badges like the language pills of SwiperSlider');
    }

    public function testStatusKeys(): void
    {
        $process = new ProcessFrontendPrizeDraw();
        $now = time();
        $this->assertSame('scheduled', $process->getStatusKey(new Page(['fpd_start' => $now + 60, 'fpd_end' => $now + 120])));
        $this->assertSame('running', $process->getStatusKey(new Page(['fpd_start' => $now - 60, 'fpd_end' => $now + 60])));
        $this->assertSame('ended', $process->getStatusKey(new Page(['fpd_start' => $now - 120, 'fpd_end' => $now - 60])));
        $this->assertSame('drawn', $process->getStatusKey(new Page(['fpd_start' => $now - 120, 'fpd_end' => $now - 60, 'fpd_drawn_at' => $now])));
        $this->assertSame('deleted', $process->getStatusKey(new Page(['fpd_drawn_at' => $now, 'fpd_deleted_at' => $now])));
    }

    public function testStatusBadge(): void
    {
        $badge = (new ProcessFrontendPrizeDraw())->renderStatusBadge(new Page(['fpd_start' => time() - 60, 'fpd_end' => time() + 60]));
        $this->assertStringContainsString('FpdBadge Fpd--green', $badge);
        $this->assertStringContainsString('fa-play-circle', $badge);
        $this->assertStringContainsString('Running', $badge);
    }

    public function testPeriodOnTheSameDay(): void
    {
        $html = (new ProcessFrontendPrizeDraw())->renderPeriod(new Page([
            'fpd_start' => mktime(14, 32, 0, 12, 14, 2026), 'fpd_end' => mktime(15, 0, 0, 12, 14, 2026),
        ]));
        $this->assertSame(1, substr_count($html, '14.12.2026'), 'the date only once');
        $this->assertStringContainsString('14:32 – 15:00', $html);
    }

    public function testPeriodOverSeveralDays(): void
    {
        $html = (new ProcessFrontendPrizeDraw())->renderPeriod(new Page([
            'fpd_start' => mktime(8, 0, 0, 12, 1, 2026), 'fpd_end' => mktime(23, 59, 0, 12, 24, 2026),
        ]));
        $this->assertSame(2, substr_count($html, 'FpdPeriod__row'));
        $this->assertStringContainsString('<span class="FpdPeriod__date">01.12.2026</span><span class="FpdPeriod__time">08:00</span>', $html);
        $this->assertStringContainsString('<span class="FpdPeriod__date">24.12.2026</span><span class="FpdPeriod__time">23:59</span>', $html);
    }

    public function testBadgeTextIsEscaped(): void
    {
        $badge = (new \ReflectionMethod(ProcessFrontendPrizeDraw::class, 'badge'))
            ->invoke(new ProcessFrontendPrizeDraw(), '<b>"x"</b>', 'red', 'times', 'a "title"');
        $this->assertStringNotContainsString('<b>', $badge);
        $this->assertStringContainsString('&lt;b&gt;&quot;x&quot;&lt;/b&gt;', $badge);
        $this->assertStringContainsString('title="a &quot;title&quot;"', $badge);
    }

    /** The answer fields open while the prize question is typed: "show if" only reacts to the change event */
    public function testPageEditScriptTriggersChangeWhileTyping(): void
    {
        $js = (string)file_get_contents(__DIR__ . '/../../assets/admin/page-edit.js');
        $this->assertStringContainsString("'input', '#Inputfield_fpd_question'", $js);
        $this->assertStringContainsString("trigger('change')", $js);
        $this->assertStringContainsString("assets/admin/page-edit.js", (string)file_get_contents(__DIR__ . '/../../FrontendPrizeDraw.module'));
    }

    public function testTimelineOfTheDrawPhases(): void
    {
        $process = new ProcessFrontendPrizeDraw();
        $now = 1_800_000_000;
        $running = $process->renderTimeline(new Page(['fpd_start' => $now - 3600, 'fpd_end' => $now + 2 * 86400 + 11 * 3600 + 120]), true, $now);
        $this->assertSame(4, substr_count($running, 'class="FpdStep '), 'four phases');
        $this->assertStringContainsString('FpdSteps Fpd--green', $running, 'color of the status');
        $this->assertMatchesRegularExpression('/FpdStep--done".*FpdStep--now" aria-current="step".*FpdStep--todo.*FpdStep--todo/s', $running);
        $this->assertStringContainsString('2 d, 11 h left', $running, 'remaining time');
        $this->assertStringContainsString('automatically after the end', $running);

        $scheduled = $process->renderTimeline(new Page(['fpd_start' => $now + 5400, 'fpd_end' => $now + 86400]), false, $now);
        $this->assertMatchesRegularExpression('/FpdStep--now".*in 1 h, 30 min/s', $scheduled, 'starts soon');
        $this->assertStringContainsString('manually by the managers', $scheduled);
        $this->assertStringNotContainsString('since', $scheduled, 'not running yet');

        $deleted = $process->renderTimeline(new Page(['fpd_start' => $now - 9000, 'fpd_end' => $now - 7200, 'fpd_deleted_at' => $now - 60]), true, $now);
        $this->assertSame(5, substr_count($deleted, 'class="FpdStep '), 'with the deletion');
        $this->assertStringContainsString('FpdStep--skipped', $deleted, 'deleted without a draw');
        $this->assertStringContainsString('no draw', $deleted);

        $this->assertSame('5 min', $process->formatDuration(330));
        $this->assertSame('1 min', $process->formatDuration(5), 'at least one minute');
    }

    public function testParticipantCheck(): void
    {
        $process = new ProcessFrontendPrizeDraw();
        $few = $process->renderParticipantCheck(1, 3, 2);
        $this->assertStringContainsString('FpdCheck--warning', $few);
        $this->assertStringContainsString('1 participant(s) in the draw for 3 prize(s), 2 still missing', $few);
        $this->assertStringContainsString('promote', $few);
        $this->assertStringContainsString('2 registration(s) that are not confirmed yet', $few);

        $enough = $process->renderParticipantCheck(3, 3, 0, true);
        $this->assertStringContainsString('FpdCheck--ok', $enough, 'as many participants as prizes is OK');
        $this->assertStringContainsString('All prizes can be awarded', $enough);
        $this->assertStringContainsString('with the correct answer', $enough, 'quiz');
        $this->assertStringNotContainsString('not confirmed yet', $enough);

        $this->assertSame('', $process->renderParticipantCheck(0, 0), 'no prizes, no check');
        $this->assertStringContainsString('.FpdCheck--warning', file_get_contents(__DIR__ . '/../../assets/admin/FrontendPrizeDraw.css'));
    }

    public function testTimelineOfACancelledDraw(): void
    {
        $process = new ProcessFrontendPrizeDraw();
        $now = 1_800_000_000;
        $draw = new Page(['fpd_start' => $now - 86400, 'fpd_end' => $now + 86400, 'fpd_cancelled_at' => $now - 3600]);
        $this->assertSame('cancelled', $process->getStatusKey($draw, $now));
        $timeline = $process->renderTimeline($draw, true, $now);
        $this->assertSame(3, substr_count($timeline, 'class="FpdStep '), 'scheduled, running, cancelled');
        $this->assertStringContainsString('FpdSteps Fpd--red', $timeline);
        $this->assertMatchesRegularExpression('/FpdStep--now" aria-current="step">.*Cancelled/s', $timeline);
        $this->assertStringNotContainsString('Drawn', $timeline, 'no draw any more');

        $early = $process->renderTimeline(new Page(['fpd_start' => $now + 86400, 'fpd_end' => $now + 2 * 86400, 'fpd_cancelled_at' => $now - 60]), false, $now);
        $this->assertStringContainsString('FpdStep--skipped', $early, 'cancelled before the start');

        $deleted = new Page(['fpd_start' => $now - 86400, 'fpd_end' => $now + 86400, 'fpd_cancelled_at' => $now - 3600, 'fpd_deleted_at' => $now - 60]);
        $this->assertSame('deleted', $process->getStatusKey($deleted, $now));
        $this->assertSame(4, substr_count($process->renderTimeline($deleted, false, $now), 'class="FpdStep '), 'with the deletion');
    }

    public function testCardsHaveAnchorsForTheManagementTab(): void
    {
        $card = (new \ReflectionMethod(ProcessFrontendPrizeDraw::class, 'card'))
            ->invoke(new ProcessFrontendPrizeDraw(), 'Cancel', 'ban', 'red', '<p>x</p>', '', 'FpdCard--danger', 'cancel');
        $this->assertStringStartsWith('<section class="FpdCard Fpd--red FpdCard--danger" id="fpd-card-cancel">', $card);
        $this->assertSame(ProcessFrontendPrizeDraw::ANCHOR_PREFIX, FrontendPrizeDraw::CARD_ANCHOR, 'the links of the page editor use the same ids');
        $this->assertStringNotContainsString(' id=', (new \ReflectionMethod(ProcessFrontendPrizeDraw::class, 'card'))
            ->invoke(new ProcessFrontendPrizeDraw(), 'x', 'ban', 'red', ''), 'no anchor: no id');
        $css = (string)file_get_contents(dirname(__DIR__, 2) . '/assets/admin/FrontendPrizeDraw.css');
        $this->assertStringContainsString('scroll-margin-top', $css, 'the card is not hidden below the sticky header');
    }

    public function testChoiceOfTheTestEmails(): void
    {
        $js = (string)file_get_contents(dirname(__DIR__, 2) . '/assets/admin/testmails.js');
        $this->assertStringContainsString('data-fpd-mailpicker-all', $js, 'one checkbox for all');
        $this->assertStringContainsString('indeterminate', $js, 'some chosen: the checkbox for all shows it');
        $this->assertStringContainsString('checked === 0', $js, 'nothing chosen: nothing to send');
        $this->assertStringContainsString('data-fpd-mailpicker-groupall', $js, 'one checkbox per group');
        $this->assertStringContainsString('[data-fpd-mailpicker-button]', $js, 'in the page editor: the test email button, not the save button');
    }

    public function testCancelButtonNeedsAReasonAndAConfirmation(): void
    {
        $js = file_get_contents(__DIR__ . '/../../assets/admin/cancel.js');
        $this->assertStringContainsString('var empty = plainText(editorValue(textarea)) === \'\';', $js);
        $this->assertStringContainsString('button.disabled = empty;', $js, 'enabled only with a reason');
        $this->assertStringContainsString('test.disabled = empty;', $js, 'the test email too');
        $this->assertStringContainsString('if (test && by === test) {', $js, 'no question before the test email');
        $this->assertStringContainsString('CKEDITOR.instances', $js);
        $this->assertStringContainsString('window.confirm(button.getAttribute(\'data-confirm\'))', $js);
        $this->assertStringContainsString('.FpdCancelReason', file_get_contents(__DIR__ . '/../../assets/admin/FrontendPrizeDraw.css'));
    }
}
