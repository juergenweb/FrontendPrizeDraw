<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/*
 * Anonymous statistics of a prize draw: only counts, never names, email addresses or free text answers.
 * Computed live from the participants; before the personal data is deleted, the module stores the result
 * as a snapshot (ParticipantRepository::saveStatistics()), so the statistics stay after the deletion.
 *
 * File name: Statistics.php
 */

class Statistics
{
    public const VERSION = 1; // format of the stored snapshots

    /**
     * Count the participants
     * @param array $rows participants with created, confirmed_at, reminded_at, status, answer, answer_correct, page_id
     * @param bool $freeText true: free text question, the answers themselves are not counted (they may contain anything)
     * @return array totals, days, hours, answers, pages
     */
    public static function aggregate(array $rows, bool $freeText = false): array
    {
        $stats = [
            'version' => self::VERSION,
            'total' => 0,
            'confirmed' => 0,
            'pending' => 0,
            'reminded' => 0,
            'confirmedAfterReminder' => 0,
            'correct' => 0,
            'wrong' => 0,
            'days' => [],     // 'Y-m-d' => ['registrations' => int, 'confirmations' => int]
            'hours' => array_fill(0, 24, 0), // registrations per hour of the day
            'answers' => [],  // answer option => count (choice questions only)
            'pages' => [],    // page id => registrations
        ];
        foreach ($rows as $row) {
            $stats['total']++;
            $created = strtotime((string)($row['created'] ?? '')) ?: 0;
            if ($created) {
                $day = date('Y-m-d', $created);
                $stats['days'][$day]['registrations'] = ($stats['days'][$day]['registrations'] ?? 0) + 1;
                $stats['hours'][(int)date('G', $created)]++;
            }
            $confirmedAt = strtotime((string)($row['confirmed_at'] ?? '')) ?: 0;
            if ((int)($row['status'] ?? 0) !== ParticipantRepository::STATUS_PENDING) {
                $stats['confirmed']++;
                if ($confirmedAt) {
                    $day = date('Y-m-d', $confirmedAt);
                    $stats['days'][$day]['confirmations'] = ($stats['days'][$day]['confirmations'] ?? 0) + 1;
                }
            } else {
                $stats['pending']++;
            }
            $remindedAt = strtotime((string)($row['reminded_at'] ?? '')) ?: 0;
            if ($remindedAt) {
                $stats['reminded']++;
                if ($confirmedAt && $confirmedAt >= $remindedAt) {
                    $stats['confirmedAfterReminder']++;
                }
            }
            if (($row['answer_correct'] ?? null) !== null) {
                (int)$row['answer_correct'] ? $stats['correct']++ : $stats['wrong']++;
            }
            if (!$freeText && ($row['answer'] ?? null) !== null && (string)$row['answer'] !== '') {
                $answer = (string)$row['answer'];
                $stats['answers'][$answer] = ($stats['answers'][$answer] ?? 0) + 1;
            }
            if ((int)($row['page_id'] ?? 0)) {
                $page = (int)$row['page_id'];
                $stats['pages'][$page] = ($stats['pages'][$page] ?? 0) + 1;
            }
        }
        foreach ($stats['days'] as $day => $counts) {
            $stats['days'][$day] = ['registrations' => $counts['registrations'] ?? 0, 'confirmations' => $counts['confirmations'] ?? 0];
        }
        ksort($stats['days']);
        arsort($stats['pages']);
        return $stats;
    }

    /**
     * Every day from the first to the last day with data, days without registrations with 0
     * @param array $days 'Y-m-d' => ['registrations' => int, 'confirmations' => int]
     * @return array same format, without gaps
     */
    public static function fillDays(array $days): array
    {
        if (!$days) {
            return [];
        }
        ksort($days);
        $first = strtotime((string)array_key_first($days) . ' 12:00:00');
        $last = strtotime((string)array_key_last($days) . ' 12:00:00');
        $filled = [];
        for ($time = $first; $time <= $last; $time += 86400) {
            $day = date('Y-m-d', $time);
            $filled[$day] = $days[$day] ?? ['registrations' => 0, 'confirmations' => 0];
        }
        return $filled;
    }

    /**
     * Counts of the answer options in the order of the question, options without answers with 0
     * @param array $answers answer => count
     * @param array $options Rules::parseAnswerOptions()
     * @return array [['label' => string, 'count' => int, 'correct' => bool|null], ...]
     */
    public static function answerCounts(array $answers, array $options): array
    {
        $result = [];
        foreach ($options as $option) {
            $result[] = ['label' => $option['label'], 'count' => (int)($answers[$option['label']] ?? 0), 'correct' => (bool)$option['correct']];
            unset($answers[$option['label']]);
        }
        foreach ($answers as $label => $count) {
            // answers to options that were changed later
            $result[] = ['label' => (string)$label, 'count' => (int)$count, 'correct' => null];
        }
        return $result;
    }

    /**
     * Share in percent, 0 without a base
     * @param int $part
     * @param int $total
     * @return int
     */
    public static function percent(int $part, int $total): int
    {
        return $total > 0 ? (int)round($part * 100 / $total) : 0;
    }

    /**
     * Total value of all prizes of a draw in whole euros. A prize for several places (e.g. places 4 to 10)
     * counts once for every place.
     * @param array $prizes result of FrontendPrizeDraw::getPrizes(): from, to and value
     * @return int
     */
    public static function totalPrizeValue(array $prizes): int
    {
        $total = 0;
        foreach ($prizes as $prize) {
            $from = (int)($prize['from'] ?? 0);
            $to = max($from, (int)($prize['to'] ?? 0));
            $total += max(0, (int)($prize['value'] ?? 0)) * max(1, $to - $from + 1);
        }
        return $total;
    }

    /** Number formats: key => [decimal separator, thousands separator, example] */
    public const NUMBER_FORMATS = [
        'de' => [',', '.', '1.250,00'],
        'en' => ['.', ',', '1,250.00'],
        'ch' => ['.', "'", "1'250.00"],
        'fr' => [',', "\u{00A0}", '1 250,00'],
    ];

    /**
     * Amount with two decimals and the currency, e.g. "1.250,00 €" (default) or "$1,250.00"
     * @param int|float $amount
     * @param array $format ['symbol' => '€', 'position' => 'after'|'before', 'number' => key of NUMBER_FORMATS]
     * @return string
     */
    public static function formatMoney(int|float $amount, array $format = []): string
    {
        [$decimal, $thousands] = self::NUMBER_FORMATS[$format['number'] ?? 'de'] ?? self::NUMBER_FORMATS['de'];
        $symbol = trim((string)($format['symbol'] ?? '€'));
        $number = number_format($amount, 2, $decimal, $thousands);
        if ($symbol === '') {
            return $number;
        }
        if (($format['position'] ?? 'after') === 'before') {
            // "$1,250.00", but "CHF 1'250.00" for a currency code
            return $symbol . (preg_match('/^\p{L}{2,}$/u', $symbol) ? "\u{00A0}" : '') . $number;
        }
        return $number . "\u{00A0}" . $symbol;
    }

    /**
     * Prize values of several draws for one year (or all years): the draws sorted by their total value, highest first
     * @param array $rows [['title' => string, 'year' => int, 'value' => int], ...] one row per draw
     * @param int|null $year null = all years
     * @return array ['rows' => [...], 'count' => int, 'total' => int, 'average' => float]
     */
    public static function prizeValueSummary(array $rows, ?int $year = null): array
    {
        $rows = array_values(array_filter($rows, fn($row) => $year === null || (int)$row['year'] === $year));
        usort($rows, fn($a, $b) => [(int)$b['value'], (string)$a['title']] <=> [(int)$a['value'], (string)$b['title']]);
        $total = array_sum(array_map(fn($row) => (int)$row['value'], $rows));
        return [
            'rows' => $rows,
            'count' => count($rows),
            'total' => $total,
            'average' => $rows ? $total / count($rows) : 0.0,
        ];
    }

    /**
     * The years with prize draws, newest first
     * @param array $rows rows of prizeValueSummary()
     * @return int[]
     */
    public static function prizeValueYears(array $rows): array
    {
        $years = array_values(array_unique(array_map(fn($row) => (int)$row['year'], $rows)));
        rsort($years);
        return $years;
    }

    /**
     * Year shown first: the current year if it has prize draws, otherwise the last year with prize draws
     * @param int[] $years
     * @param int $current
     * @return int|null null without any prize draw
     */
    public static function defaultPrizeValueYear(array $years, int $current): ?int
    {
        if (in_array($current, $years, true)) {
            return $current;
        }
        $past = array_filter($years, fn($year) => $year < $current);
        if ($past) {
            return max($past);
        }
        return $years ? min($years) : null; // only future years
    }

    /**
     * State of the total of the drawn prizes of a year against the warning threshold of the configuration
     * @param int $total total value of the drawn prizes
     * @param int $limit warning threshold, 0 = off
     * @param int $warnPercent early warning from this percentage of the threshold (1 to 99), 0 = no early warning
     * @return array ['level' => 'none'|'warning'|'reached', 'percent' => share of the threshold in percent (rounded down)]
     */
    public static function prizeLimitState(int $total, int $limit, int $warnPercent = 80): array
    {
        if ($limit <= 0) {
            return ['level' => 'none', 'percent' => 0];
        }
        $percent = (int)floor($total * 100 / $limit);
        $level = 'none';
        if ($total >= $limit) {
            $level = 'reached';
        } elseif ($warnPercent > 0 && $warnPercent < 100 && $total * 100 >= $limit * $warnPercent) {
            $level = 'warning';
        }
        return ['level' => $level, 'percent' => $percent];
    }
}
