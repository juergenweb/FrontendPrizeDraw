<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use FrontendPrizeDraw\ParticipantRepository;
use FrontendPrizeDraw\Statistics;
use PHPUnit\Framework\TestCase;

/**
 * Anonymous statistics: counts only, kept after the deletion of the participants
 */
final class StatisticsTest extends TestCase
{
    private function rows(): array
    {
        $pending = ParticipantRepository::STATUS_PENDING;
        $confirmed = ParticipantRepository::STATUS_CONFIRMED;
        return [
            ['created' => '2026-12-10 09:15:00', 'confirmed_at' => '2026-12-10 09:20:00', 'reminded_at' => null, 'status' => $confirmed, 'answer' => 'Wien', 'answer_correct' => 1, 'page_id' => 5],
            ['created' => '2026-12-10 20:05:00', 'confirmed_at' => '2026-12-12 08:00:00', 'reminded_at' => '2026-12-11 20:10:00', 'status' => $confirmed, 'answer' => 'Graz', 'answer_correct' => 0, 'page_id' => 5],
            ['created' => '2026-12-12 20:30:00', 'confirmed_at' => null, 'reminded_at' => '2026-12-13 21:00:00', 'status' => $pending, 'answer' => 'Wien', 'answer_correct' => 1, 'page_id' => 7],
        ];
    }

    public function testAggregate(): void
    {
        $stats = Statistics::aggregate($this->rows());
        $this->assertSame(3, $stats['total']);
        $this->assertSame(2, $stats['confirmed']);
        $this->assertSame(1, $stats['pending']);
        $this->assertSame(2, $stats['reminded']);
        $this->assertSame(1, $stats['confirmedAfterReminder']);
        $this->assertSame(2, $stats['correct']);
        $this->assertSame(1, $stats['wrong']);
        $this->assertSame([
            '2026-12-10' => ['registrations' => 2, 'confirmations' => 1],
            '2026-12-12' => ['registrations' => 1, 'confirmations' => 1],
        ], $stats['days']);
        $this->assertSame(1, $stats['hours'][9]);
        $this->assertSame(2, $stats['hours'][20]);
        $this->assertCount(24, $stats['hours']);
        $this->assertSame(['Wien' => 2, 'Graz' => 1], $stats['answers']);
        $this->assertSame([5 => 2, 7 => 1], $stats['pages']);
        $this->assertSame(Statistics::VERSION, $stats['version']);
    }

    /** Free text answers may contain anything (even personal data): only correct / wrong is counted */
    public function testFreeTextAnswersAreNotStored(): void
    {
        $stats = Statistics::aggregate($this->rows(), true);
        $this->assertSame([], $stats['answers']);
        $this->assertSame(2, $stats['correct']);
        $this->assertStringNotContainsString('Graz', json_encode($stats));
    }

    public function testFillDays(): void
    {
        $filled = Statistics::fillDays(['2026-12-12' => ['registrations' => 1, 'confirmations' => 1], '2026-12-10' => ['registrations' => 2, 'confirmations' => 1]]);
        $this->assertSame(['2026-12-10', '2026-12-11', '2026-12-12'], array_keys($filled));
        $this->assertSame(['registrations' => 0, 'confirmations' => 0], $filled['2026-12-11']);
        $this->assertSame([], Statistics::fillDays([]));
    }

    public function testAnswerCountsInTheOrderOfTheQuestion(): void
    {
        $options = [['label' => 'Graz', 'correct' => false], ['label' => 'Wien', 'correct' => true], ['label' => 'Linz', 'correct' => false]];
        $this->assertSame([
            ['label' => 'Graz', 'count' => 1, 'correct' => false],
            ['label' => 'Wien', 'count' => 2, 'correct' => true],
            ['label' => 'Linz', 'count' => 0, 'correct' => false],
            ['label' => 'Salzburg', 'count' => 1, 'correct' => null],
        ], Statistics::answerCounts(['Wien' => 2, 'Graz' => 1, 'Salzburg' => 1], $options));
    }

    public function testPercent(): void
    {
        $this->assertSame(67, Statistics::percent(2, 3));
        $this->assertSame(0, Statistics::percent(1, 0));
    }
}
