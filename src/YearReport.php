<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/**
 * Year report of the drawn prize draws: which prizes were drawn in which prize draw and their value.
 * Only draws whose winners were drawn in the year count (date of the draw), and of every draw only the places that
 * were really drawn: with fewer participants than places, the last places stay without a winner.
 * Pure PHP without ProcessWire: the Process module collects the draws, this class calculates and creates the PDF.
 */
final class YearReport
{
    private const MARGIN = 50.0;
    private const BOTTOM = PdfDocument::HEIGHT - 62; // lowest line of the content, below it the footer
    private const ACCENT = [0.851, 0.467, 0.024]; // orange of the admin styles
    private const TEXT = [0.13, 0.16, 0.2];
    private const MUTED = [0.42, 0.45, 0.5];
    private const LINE = [0.82, 0.84, 0.87];
    private const HEAD_FILL = [0.945, 0.953, 0.961];
    private const SUM_FILL = [1.0, 0.953, 0.878];
    private const PLACE_WIDTH = 62.0;
    private const VALUE_WIDTH = 110.0;

    /**
     * The years with drawn prize draws, newest first
     * @param array $draws [['drawnAt' => timestamp, ...], ...]
     * @return int[]
     */
    public static function years(array $draws): array
    {
        $years = [];
        foreach ($draws as $draw) {
            if ((int)($draw['drawnAt'] ?? 0) > 0 && empty($draw['cancelled'])) {
                $years[] = (int)date('Y', (int)$draw['drawnAt']);
            }
        }
        $years = array_values(array_unique($years));
        rsort($years);
        return $years;
    }

    /**
     * Calculate the report of a year
     * @param array $draws one entry per prize draw: ['id' => int, 'title' => string, 'drawnAt' => timestamp (0 = not
     *     drawn), 'cancelled' => bool, 'drawnPlaces' => number of drawn places, 'prizes' => rows of getPrizes() with
     *     from, to, description and value]
     * @param int $year
     * @param int|null $month 1 to 12 for a report of one month, null for the whole year
     * @return array ['year' => int, 'draws' => [['id', 'title', 'drawnAt', 'items' => [['place', 'description',
     *     'value'], ...], 'total'], ...], 'count' => draws, 'items' => drawn prizes, 'total' => euros]
     */
    public static function build(array $draws, int $year, ?int $month = null): array
    {
        // the day of the draw decides: the whole year or one month
        $month = $month !== null && $month >= 1 && $month <= 12 ? $month : null;
        $start = mktime(0, 0, 0, $month ?? 1, 1, $year);
        $end = $month ? mktime(0, 0, 0, $month + 1, 1, $year) : mktime(0, 0, 0, 1, 1, $year + 1);
        $sections = [];
        foreach ($draws as $draw) {
            $drawnAt = (int)($draw['drawnAt'] ?? 0);
            if ($drawnAt < $start || $drawnAt >= $end || !empty($draw['cancelled'])) {
                continue; // not drawn in this year, or cancelled
            }
            $items = self::drawnPrizes((array)($draw['prizes'] ?? []), (int)($draw['drawnPlaces'] ?? 0));
            $sections[] = [
                'id' => (int)($draw['id'] ?? 0),
                'title' => (string)($draw['title'] ?? ''),
                'drawnAt' => $drawnAt,
                'items' => $items,
                'total' => array_sum(array_column($items, 'value')),
            ];
        }
        usort($sections, fn($a, $b) => [$a['drawnAt'], $a['id']] <=> [$b['drawnAt'], $b['id']]);
        return [
            'year' => $year,
            'month' => $month,
            'label' => (string)$year, // period in the PDF, e.g. "2026" or "December 2026" (set by the caller)
            'draws' => $sections,
            'count' => count($sections),
            'items' => array_sum(array_map(fn($section) => count($section['items']), $sections)),
            'total' => array_sum(array_column($sections, 'total')),
        ];
    }

    /**
     * The prizes that were really drawn: one item per drawn place (places 1 to $drawnPlaces)
     * @param array $prizes rows of getPrizes()
     * @param int $drawnPlaces
     * @return array [['place' => int, 'description' => string (plain text), 'value' => int], ...] by place
     */
    public static function drawnPrizes(array $prizes, int $drawnPlaces): array
    {
        $items = [];
        foreach ($prizes as $prize) {
            $from = max(1, (int)($prize['from'] ?? 0));
            $to = max($from, (int)($prize['to'] ?? 0));
            for ($place = $from; $place <= min($to, $drawnPlaces); $place++) {
                $items[$place] = [
                    'place' => $place,
                    'description' => self::plainText((string)(($prize['title'] ?? '') !== '' ? $prize['title'] : ($prize['description'] ?? ''))),
                    'value' => max(0, (int)($prize['value'] ?? 0)),
                ];
            }
        }
        ksort($items);
        return array_values($items);
    }

    /**
     * Description of a prize (HTML of the editor) as one line of plain text
     * @param string $html
     * @return string
     */
    public static function plainText(string $html): string
    {
        $text = preg_replace('/<(br|\/p|\/li|\/div|\/h\d)\b[^>]*>/i', ' ', $html);
        $text = html_entity_decode(strip_tags((string)$text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string)preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Create the PDF (A4 portrait)
     * @param array $report result of build()
     * @param array $texts translated texts: title, year, created, drawn, prizesCount, place, prize, value, total,
     *     continued, none, noPrizes, summary, drawsCount, itemsCount, totalAll, page (with %1$d and %2$d); formats:
     *     dateFormat, dateTimeFormat (PHP date()) and money (FrontendPrizeDraw::getMoneyFormat());
     *     optional heading (title with the domain, default: title)
     * @param int $createdAt
     * @param bool $compress false: readable content (tests)
     * @param array|false|null $fonts null: the Unicode fonts of the module, false: Helvetica (see PdfDocument)
     * @return string the PDF file
     */
    public static function pdf(array $report, array $texts, int $createdAt, bool $compress = true, array|false|null $fonts = null): string
    {
        $t = fn(string $key) => (string)($texts[$key] ?? $key);
        $label = (string)($report['label'] ?? $report['year']);
        $pdf = new PdfDocument($t('title') . ' ' . $label, $compress, $fonts);
        $left = self::MARGIN;
        $right = PdfDocument::WIDTH - self::MARGIN;
        $pdf->addPage();

        // head of the report
        $pdf->rect($left, 44, 6, 44, self::ACCENT);
        // heading with the domain ("... on example.com"), smaller if it is too long for one line
        $heading = (string)($texts['heading'] ?? $t('title'));
        $size = 22.0;
        while ($size > 12 && $pdf->width($heading, $size, true) > $right - $left - 16) {
            $size -= 1;
        }
        $pdf->text($left + 16, 66, $heading, $size, true, self::TEXT);
        $pdf->text($left + 16, 84, $t('year') . ': ' . $label, 11, false, self::MUTED);
        $pdf->text($right, 84, $t('created') . ': ' . self::formatDate($createdAt, true, $texts), 9, false, self::MUTED, 'right');
        $pdf->line($left, 104, $right, 104, self::LINE, 0.8);
        $y = 134.0;

        if (!$report['draws']) {
            foreach ($pdf->lines($t('none'), $right - $left, 11) as $line) {
                $pdf->text($left, $y, $line, 11, false, self::TEXT);
                $y += 15;
            }
            $y += 10;
        }

        foreach ($report['draws'] as $section) {
            $y = self::renderSection($pdf, $section, $texts, $y);
        }

        self::renderSummary($pdf, $report, $texts, $y);

        // footer on every page: report and page number
        $pages = $pdf->pageCount();
        for ($page = 1; $page <= $pages; $page++) {
            $pdf->setPage($page);
            $footer = PdfDocument::HEIGHT - 40;
            $pdf->line($left, $footer - 12, $right, $footer - 12, self::LINE, 0.5);
            $pdf->text($left, $footer, $t('title') . ' ' . $label, 8, false, self::MUTED);
            $pdf->text($right, $footer, sprintf($t('page'), $page, $pages), 8, false, self::MUTED, 'right');
        }
        $pdf->resetPage();
        return $pdf->output();
    }

    /**
     * One prize draw: heading, date of the draw, table of the drawn prizes and the sum
     * @return float the next y position
     */
    private static function renderSection(PdfDocument $pdf, array $section, array $texts, float $y): float
    {
        $t = fn(string $key) => (string)($texts[$key] ?? $key);
        $left = self::MARGIN;
        $right = PdfDocument::WIDTH - self::MARGIN;
        $titleLines = $pdf->lines($section['title'], $right - $left, 14, true);
        $rows = array_map(fn($item) => $pdf->lines($item['description'], self::descriptionWidth(), 10), $section['items']);

        $headHeight = count($titleLines) * 18 + 20;
        $tableHead = 22.0;
        $rowHeights = array_map(fn($lines) => count($lines) * 12.5 + 9, $rows);
        $sumHeight = 26.0;
        $sectionHeight = $headHeight + $tableHead + array_sum($rowHeights) + $sumHeight + 28;
        $firstPart = $headHeight + $tableHead + ($rowHeights[0] ?? 0) + ($rows ? 0 : 20);
        $top = 64.0;
        // the whole section on a new page if it does not fit here but on an empty page; at least the beginning
        if (($y + $sectionHeight > self::BOTTOM && $top + $sectionHeight <= self::BOTTOM) || $y + $firstPart > self::BOTTOM) {
            $pdf->addPage();
            $y = $top;
        }

        // heading
        $y += 4;
        foreach ($titleLines as $line) {
            $y += 14;
            $pdf->text($left, $y, $line, 14, true, self::TEXT);
            $y += 4;
        }
        $y += 14;
        $pdf->text($left, $y, $t('drawn') . ': ' . self::formatDate($section['drawnAt'], false, $texts) . '   ·   '
            . sprintf($t('prizesCount'), count($section['items'])), 9, false, self::MUTED);
        $y += 8;

        if (!$section['items']) {
            $y += 16;
            $pdf->text($left, $y, $t('noPrizes'), 10, false, self::TEXT);
            $y += 8;
        } else {
            $y = self::tableHead($pdf, $texts, $y);
            foreach ($section['items'] as $i => $item) {
                $height = $rowHeights[$i];
                $isLast = $i === count($section['items']) - 1;
                if ($y + $height + ($isLast ? $sumHeight : 0) > self::BOTTOM) {
                    // continue on the next page with the heading and the head of the table
                    $pdf->addPage();
                    $y = $top + 14;
                    $pdf->text($left, $y, $section['title'] . ' ' . $t('continued'), 10, true, self::MUTED);
                    $y += 6;
                    $y = self::tableHead($pdf, $texts, $y);
                }
                $lineY = $y + 15;
                $pdf->text($left + 6, $lineY, $item['place'] . '.', 10, false, self::TEXT);
                foreach ($rows[$i] as $line) {
                    $pdf->text($left + self::PLACE_WIDTH, $lineY, $line, 10, false, self::TEXT);
                    $lineY += 12.5;
                }
                $pdf->text($right - 6, $y + 15, self::money($item['value'], $texts), 10, false, self::TEXT, 'right');
                $y += $height;
                $pdf->line($left, $y, $right, $y, self::LINE, 0.5);
            }
        }

        // sum of the draw
        $pdf->rect($left, $y, $right - $left, $sumHeight, self::SUM_FILL);
        $pdf->line($left, $y, $right, $y, self::ACCENT, 1);
        $pdf->text($left + 6, $y + 17, $t('total'), 10, true, self::TEXT);
        $pdf->text($right - 6, $y + 17, self::money($section['total'], $texts), 10, true, self::TEXT, 'right');
        return $y + $sumHeight + 28;
    }

    private static function tableHead(PdfDocument $pdf, array $texts, float $y): float
    {
        $left = self::MARGIN;
        $right = PdfDocument::WIDTH - self::MARGIN;
        $y += 8;
        $pdf->rect($left, $y, $right - $left, 22, self::HEAD_FILL);
        $pdf->text($left + 6, $y + 15, (string)($texts['place'] ?? 'place'), 9, true, self::MUTED);
        $pdf->text($left + self::PLACE_WIDTH, $y + 15, (string)($texts['prize'] ?? 'prize'), 9, true, self::MUTED);
        $pdf->text($right - 6, $y + 15, (string)($texts['value'] ?? 'value'), 9, true, self::MUTED, 'right');
        return $y + 22;
    }

    private static function descriptionWidth(): float
    {
        return PdfDocument::WIDTH - 2 * self::MARGIN - self::PLACE_WIDTH - self::VALUE_WIDTH - 6;
    }

    /** Summary of the year at the end, the total value highlighted */
    private static function renderSummary(PdfDocument $pdf, array $report, array $texts, float $y): void
    {
        $t = fn(string $key) => (string)($texts[$key] ?? $key);
        $left = self::MARGIN;
        $right = PdfDocument::WIDTH - self::MARGIN;
        $note = (string)($texts['limitNote'] ?? '');
        $noteLines = $note !== '' ? $pdf->lines($note, $right - $left - 24, 10, true) : [];
        $height = 150.0 + ($noteLines ? 24 + 14 * count($noteLines) : 0);
        if ($y + $height > self::BOTTOM) {
            $pdf->addPage();
            $y = 64.0;
        }
        $y += 4;
        $pdf->line($left, $y, $right, $y, self::ACCENT, 2);
        $y += 26;
        $pdf->text($left, $y, $t('summary') . ' ' . (string)($report['label'] ?? $report['year']), 15, true, self::TEXT);
        $y += 10;
        foreach ([[$t('drawsCount'), (string)$report['count']], [$t('itemsCount'), (string)$report['items']]] as [$label, $value]) {
            $y += 20;
            $pdf->text($left, $y, $label, 11, false, self::TEXT);
            $pdf->text($right - 12, $y, $value, 11, true, self::TEXT, 'right');
            $pdf->line($left, $y + 7, $right, $y + 7, self::LINE, 0.5);
        }
        $y += 20;
        $pdf->rect($left, $y, $right - $left, 40, self::ACCENT);
        $pdf->text($left + 12, $y + 25, $t('totalAll'), 12, true, [1, 1, 1]);
        $pdf->text($right - 12, $y + 26, self::money($report['total'], $texts), 16, true, [1, 1, 1], 'right');
        if ($noteLines) {
            // warning threshold of the configuration: amber (early warning) or red (reached)
            $color = ($texts['limitLevel'] ?? '') === 'reached' ? [0.86, 0.15, 0.15] : [0.85, 0.47, 0.02];
            $y += 50;
            $boxHeight = 12 + 14 * count($noteLines);
            $pdf->rect($left, $y, 4, $boxHeight, $color);
            foreach ($noteLines as $i => $line) {
                $pdf->text($left + 14, $y + 14 + 14 * $i, $line, 10, true, $color);
            }
        }
    }

    /** Amount in the currency of the texts (key money: FrontendPrizeDraw::getMoneyFormat()), default "1.250,00 €" */
    private static function money(int $amount, array $texts): string
    {
        return Statistics::formatMoney($amount, (array)($texts['money'] ?? []));
    }

    /** Date (key dateFormat) or date with time (key dateTimeFormat) */
    private static function formatDate(int $timestamp, bool $time, array $texts = []): string
    {
        $format = $time ? (string)($texts['dateTimeFormat'] ?? 'd.m.Y H:i') : (string)($texts['dateFormat'] ?? 'd.m.Y');
        return date($format, $timestamp);
    }
}
