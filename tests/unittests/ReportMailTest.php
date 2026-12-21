<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;

/**
 * Month and year reports by email: when they are due, recipients of the configuration
 */
final class ReportMailTest extends TestCase
{
    private function at(string $time): int
    {
        return (int)strtotime($time);
    }

    public function testMonthReportOnTheFirstFromSeven(): void
    {
        $this->assertSame([], FrontendPrizeDraw::dueReports($this->at('2026-12-01 06:59'), '', '', true, false), 'before 7:00');
        $this->assertSame([[2026, 11]], FrontendPrizeDraw::dueReports($this->at('2026-12-01 07:00'), '', '', true, false));
        $this->assertSame([], FrontendPrizeDraw::dueReports($this->at('2026-12-01 09:00'), '2026-11', '', true, false), 'only once');
        $this->assertSame([[2026, 11]], FrontendPrizeDraw::dueReports($this->at('2026-12-07 03:00'), '2026-10', '', true, false), 'caught up until the 7th');
        $this->assertSame([], FrontendPrizeDraw::dueReports($this->at('2026-12-08 09:00'), '2026-10', '', true, false), 'not later in the month');
        $this->assertSame([], FrontendPrizeDraw::dueReports($this->at('2026-12-19 09:00'), '', '', true, false), 'switched on in the middle of the month: next 1st');
        $this->assertSame([], FrontendPrizeDraw::dueReports($this->at('2026-12-01 09:00'), '', '', false, false), 'switched off');
        $this->assertSame([[2026, 2]], FrontendPrizeDraw::dueReports($this->at('2026-03-01 07:30'), '', '', true, false), 'February');
    }

    public function testYearReportOnTheFirstOfJanuary(): void
    {
        $this->assertSame([[2026, 12], [2026, null]], FrontendPrizeDraw::dueReports($this->at('2027-01-01 07:00'), '', '', true, true), 'December and the year');
        $this->assertSame([[2026, null]], FrontendPrizeDraw::dueReports($this->at('2027-01-01 07:00'), '', '', false, true), 'only the year');
        $this->assertSame([], FrontendPrizeDraw::dueReports($this->at('2027-01-03 07:00'), '', '2026', false, true), 'only once');
        $this->assertSame([], FrontendPrizeDraw::dueReports($this->at('2027-02-01 07:00'), '', '', false, true), 'not in February');
        $this->assertSame([], FrontendPrizeDraw::dueReports($this->at('2026-12-31 23:59'), '', '', true, true));
    }

    public function testRecipientsOnePerLine(): void
    {
        $this->assertSame(['valid' => ['a@example.com', 'b@example.com'], 'invalid' => []],
            FrontendPrizeDraw::parseEmailList("a@example.com\r\n\r\n  b@example.com  \nA@example.com"), 'trimmed, empty lines and doubles removed');
        $this->assertSame(['valid' => ['a@example.com'], 'invalid' => ['kein-mail', 'x@']],
            FrontendPrizeDraw::parseEmailList("a@example.com\nkein-mail\nx@"));
        $this->assertSame(['valid' => [], 'invalid' => []], FrontendPrizeDraw::parseEmailList(''));

        $module = new FrontendPrizeDraw();
        $this->assertSame([], $module->getReportRecipients(), 'default: no recipients');
        $module->set('reportRecipients', "buchhaltung@example.com\nfalsch");
        $this->assertSame(['buchhaltung@example.com'], $module->getReportRecipients());
        $this->assertSame([0, 0, ''], [FrontendPrizeDraw::getDefaultConfig()['reportMonthly'], FrontendPrizeDraw::getDefaultConfig()['reportYearly'], FrontendPrizeDraw::getDefaultConfig()['reportRecipients']], 'off by default');
    }
}
