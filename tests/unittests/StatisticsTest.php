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

    private function prizeValueRows(): array
    {
        return [
            ['title' => 'Gewinnspiel 1', 'year' => 2026, 'value' => 500],
            ['title' => 'Gewinnspiel 2', 'year' => 2026, 'value' => 700],
            ['title' => 'Gewinnspiel 3', 'year' => 2026, 'value' => 300],
            ['title' => 'Ohne Preise', 'year' => 2024, 'value' => 0],
            ['title' => 'Sehr teuer', 'year' => 2024, 'value' => 25000],
        ];
    }

    /** Prize values per year: each draw separately, highest first, with count, total and average */
    public function testPrizeValuesOfOneYear(): void
    {
        $summary = Statistics::prizeValueSummary($this->prizeValueRows(), 2026);
        $this->assertSame(['Gewinnspiel 2', 'Gewinnspiel 1', 'Gewinnspiel 3'], array_column($summary['rows'], 'title'));
        $this->assertSame(3, $summary['count']);
        $this->assertSame(1500, $summary['total']);
        $this->assertEquals(500, $summary['average']);

        $all = Statistics::prizeValueSummary($this->prizeValueRows());
        $this->assertSame(5, $all['count'], 'all years');
        $this->assertSame(26500, $all['total']);
        $this->assertSame('Ohne Preise', $all['rows'][4]['title'], 'a draw without prizes: 0 €');

        $none = Statistics::prizeValueSummary($this->prizeValueRows(), 2025);
        $this->assertSame([0, 0, []], [$none['count'], $none['total'], $none['rows']], 'a year without prize draws');
        $this->assertEquals(0, $none['average'], 'no division by zero');
        $this->assertSame(0, Statistics::prizeValueSummary([])['count'], 'no prize draws at all');
        $this->assertSame('333,33' . "\u{00A0}€", Statistics::formatMoney(1000 / 3));
    }

    /** Currency and number format of the module configuration */
    public function testMoneyFormats(): void
    {
        $this->assertSame('1.250,00' . "\u{00A0}€", Statistics::formatMoney(1250), 'default: euro');
        $this->assertSame('$1,250.00', Statistics::formatMoney(1250, ['symbol' => '$', 'position' => 'before', 'number' => 'en']));
        $this->assertSame('£99.50', Statistics::formatMoney(99.5, ['symbol' => '£', 'position' => 'before', 'number' => 'en']));
        $this->assertSame("CHF\u{00A0}1'250.00", Statistics::formatMoney(1250, ['symbol' => 'CHF', 'position' => 'before', 'number' => 'ch']), 'space after a code');
        $this->assertSame("1\u{00A0}250,00\u{00A0}€", Statistics::formatMoney(1250, ['symbol' => '€', 'position' => 'after', 'number' => 'fr']));
        $this->assertSame('1.250,00', Statistics::formatMoney(1250, ['symbol' => '']), 'without a currency');
        $this->assertSame('1.250,00' . "\u{00A0}€", Statistics::formatMoney(1250, ['number' => 'xx']), 'unknown number format: default');
    }

    public function testYearsOfThePrizeValues(): void
    {
        $years = Statistics::prizeValueYears($this->prizeValueRows());
        $this->assertSame([2026, 2024], $years);
        $this->assertSame(2026, Statistics::defaultPrizeValueYear($years, 2026), 'the current year');
        $this->assertSame(2024, Statistics::defaultPrizeValueYear([2024, 2022], 2026), 'otherwise the last year with prize draws');
        $this->assertSame(2026, Statistics::defaultPrizeValueYear([2027, 2026], 2026));
        $this->assertSame(2027, Statistics::defaultPrizeValueYear([2028, 2027], 2026), 'only prize draws in the future');
        $this->assertNull(Statistics::defaultPrizeValueYear([], 2026));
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

    /** Warning threshold for the drawn prizes per year: early warning and reached */
    public function testPrizeLimitState(): void
    {
        $this->assertSame(['level' => 'none', 'percent' => 0], Statistics::prizeLimitState(50000, 0), 'no threshold: off');
        $this->assertSame(['level' => 'none', 'percent' => 79], Statistics::prizeLimitState(7999, 10000, 80));
        $this->assertSame(['level' => 'warning', 'percent' => 80], Statistics::prizeLimitState(8000, 10000, 80), 'early warning from 80 %');
        $this->assertSame(['level' => 'warning', 'percent' => 99], Statistics::prizeLimitState(9999, 10000, 80));
        $this->assertSame(['level' => 'reached', 'percent' => 100], Statistics::prizeLimitState(10000, 10000, 80), 'reached at exactly the threshold');
        $this->assertSame(['level' => 'reached', 'percent' => 125], Statistics::prizeLimitState(12500, 10000, 80));
        $this->assertSame(['level' => 'none', 'percent' => 95], Statistics::prizeLimitState(9500, 10000, 0), 'no early warning');
        $this->assertSame(['level' => 'reached', 'percent' => 100], Statistics::prizeLimitState(10000, 10000, 0));
        $this->assertSame(['level' => 'none', 'percent' => 0], Statistics::prizeLimitState(0, 10000, 80));
    }
}
