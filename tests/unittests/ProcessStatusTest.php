<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use PHPUnit\Framework\TestCase;
use ProcessWire\Page;
use ProcessWire\ProcessFrontendPrizeDraw;

/**
 * The status of a draw in the overview of the admin page.
 */
final class ProcessStatusTest extends TestCase
{
    private function statusOf(array $values): string
    {
        $method = new \ReflectionMethod(ProcessFrontendPrizeDraw::class, 'getStatusLabel');
        return $method->invoke(new ProcessFrontendPrizeDraw(), new Page($values));
    }

    /** In the admin the dates are timestamps: they are shown as date and time */
    public function testFormatDate(): void
    {
        $timestamp = mktime(14, 30, 0, 12, 24, 2026);
        $draw = new Page(['fpd_start' => $timestamp, 'fpd_deleted_at' => null]);
        $process = new ProcessFrontendPrizeDraw();
        $this->assertSame('24.12.2026 14:30', $process->formatDate($draw, 'fpd_start'));
        $this->assertSame('', $process->formatDate($draw, 'fpd_deleted_at'), 'empty date');
    }

    public function testScheduled(): void
    {
        $this->assertSame('Scheduled', $this->statusOf(['fpd_start' => time() + 3600, 'fpd_end' => time() + 7200]));
    }

    public function testRunning(): void
    {
        $this->assertSame('Running', $this->statusOf(['fpd_start' => time() - 3600, 'fpd_end' => time() + 3600]));
    }

    public function testEndedButNotDrawn(): void
    {
        $this->assertSame('Ended, not drawn yet', $this->statusOf(['fpd_start' => time() - 7200, 'fpd_end' => time() - 3600]));
    }

    public function testDrawn(): void
    {
        $this->assertSame('Drawn', $this->statusOf(['fpd_start' => time() - 7200, 'fpd_end' => time() - 3600, 'fpd_drawn_at' => time()]));
    }

    /** Deleting the personal data is the last step: it wins over every other status */
    public function testDataDeleted(): void
    {
        $this->assertSame('Finished, data deleted', $this->statusOf([
            'fpd_start' => time() - 7200, 'fpd_end' => time() - 3600, 'fpd_drawn_at' => time() - 60, 'fpd_deleted_at' => time(),
        ]));
    }
}
