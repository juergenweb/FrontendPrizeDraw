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
}
