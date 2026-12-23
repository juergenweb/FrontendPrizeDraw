<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/**
 * Answer to a data protection request (Art. 15 GDPR) as PDF: the stored data of one email address per prize draw
 * (label and value) and the data protection notice (purposes, legal bases, recipients, storage period, rights).
 * Without ProcessWire, so it can be tested on its own.
 */
final class PrivacyReport
{
    private const MARGIN = 56.0;
    private const BOTTOM = 770.0;
    private const TOP = 64.0;
    private const LABEL_WIDTH = 170.0;
    private const TEXT = [0.13, 0.16, 0.22];
    private const MUTED = [0.42, 0.45, 0.5];
    private const LINE = [0.85, 0.87, 0.9];
    private const ACCENT = [0.15, 0.39, 0.92];

    /**
     * The blocks of an HTML text (data protection notice): headings, paragraphs and list items as plain text
     * @param string $html
     * @return array list of ['type' => 'h'|'p'|'li', 'text' => string]
     */
    public static function blocksFromHtml(string $html): array
    {
        $blocks = [];
        if (!preg_match_all('#<(h[1-6]|p|li)\b[^>]*>(.*?)</\1>#si', $html, $matches, PREG_SET_ORDER)) {
            return $blocks;
        }
        foreach ($matches as [, $tag, $content]) {
            $text = preg_replace('#\s*<br\s*/?>\s*#i', "\n", $content);
            $text = html_entity_decode(strip_tags((string)$text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = trim(preg_replace(['/[ \t]+/', '/\s*\n\s*/'], [' ', "\n"], $text));
            if ($text === '') {
                continue;
            }
            $tag = strtolower($tag);
            $blocks[] = ['type' => $tag[0] === 'h' ? 'h' : $tag, 'text' => $text];
        }
        return $blocks;
    }

    /**
     * @param array $sections list of ['title' => string, 'rows' => [[label, value], ...]] (one per prize draw)
     * @param array $notice blocks of the data protection notice (blocksFromHtml())
     * @param array $texts title, heading (first line), intro (paragraph below), email (label), created, none
     *     (no data stored), data (heading of the data), notice (heading of the notice), page (%1$d of %2$d)
     * @param string $email the email address of the request
     * @param string $created formatted date of the creation
     * @param bool $compress
     * @param array|false|null $fonts see PdfDocument
     * @return string the PDF
     */
    public static function pdf(array $sections, array $notice, array $texts, string $email, string $created, bool $compress = true, array|false|null $fonts = null): string
    {
        $t = fn(string $key) => (string)($texts[$key] ?? $key);
        $pdf = new PdfDocument($t('title'), $compress, $fonts);
        $left = self::MARGIN;
        $right = PdfDocument::WIDTH - self::MARGIN;
        $width = $right - $left;
        $pdf->addPage();

        // head
        $pdf->rect($left, 44, 6, 44, self::ACCENT);
        $heading = $t('heading');
        $size = 20.0;
        while ($size > 12 && $pdf->width($heading, $size, true) > $width - 16) {
            $size -= 1;
        }
        $pdf->text($left + 16, 66, $heading, $size, true, self::TEXT);
        $pdf->text($left + 16, 84, $t('email') . ': ' . $email, 10, false, self::MUTED);
        $pdf->text($right, 84, $t('created') . ': ' . $created, 9, false, self::MUTED, 'right');
        $pdf->line($left, 104, $right, 104, self::LINE, 0.8);
        $y = 126.0;
        $y = self::paragraph($pdf, $t('intro'), $y, 10);
        $y += 10;

        $y = self::heading($pdf, $t('data'), $y, 14);
        if (!$sections) {
            $y = self::paragraph($pdf, $t('none'), $y, 10);
        }
        foreach ($sections as $section) {
            $y = self::section($pdf, $section, $y);
        }

        // the notice starts with its own heading: not twice
        if ($notice && $notice[0]['type'] === 'h' && mb_strtolower($notice[0]['text']) === mb_strtolower($t('notice'))) {
            array_shift($notice);
        }
        if ($notice) {
            $y += 10;
            $y = self::heading($pdf, $t('notice'), $y, 14);
            foreach ($notice as $block) {
                $y = match ($block['type']) {
                    'h' => self::heading($pdf, $block['text'], $y + 4, 11),
                    'li' => self::paragraph($pdf, '• ' . $block['text'], $y, 9.5, 10),
                    default => self::paragraph($pdf, $block['text'], $y, 9.5),
                };
            }
        }

        // footer on every page
        $pages = $pdf->pageCount();
        for ($page = 1; $page <= $pages; $page++) {
            $pdf->setPage($page);
            $footer = PdfDocument::HEIGHT - 40;
            $pdf->line($left, $footer - 12, $right, $footer - 12, self::LINE, 0.5);
            $pdf->text($left, $footer, $t('title'), 8, false, self::MUTED);
            $pdf->text($right, $footer, sprintf($t('page'), $page, $pages), 8, false, self::MUTED, 'right');
        }
        $pdf->resetPage();
        return $pdf->output();
    }

    /** A new page if the next part does not fit on this one */
    private static function space(PdfDocument $pdf, float $y, float $height): float
    {
        if ($y + $height > self::BOTTOM) {
            $pdf->addPage();
            return self::TOP;
        }
        return $y;
    }

    private static function heading(PdfDocument $pdf, string $text, float $y, float $size): float
    {
        $lines = $pdf->lines($text, PdfDocument::WIDTH - 2 * self::MARGIN, $size, true);
        // a heading never stays alone at the bottom of a page
        $y = self::space($pdf, $y, count($lines) * ($size + 4) + 30);
        foreach ($lines as $line) {
            $y += $size;
            $pdf->text(self::MARGIN, $y, $line, $size, true, self::TEXT);
            $y += 4;
        }
        return $y + 6;
    }

    private static function paragraph(PdfDocument $pdf, string $text, float $y, float $size, float $indent = 0): float
    {
        $lineHeight = $size * 1.35;
        foreach (explode("\n", $text) as $part) {
            foreach ($pdf->lines($part, PdfDocument::WIDTH - 2 * self::MARGIN - $indent, $size) as $i => $line) {
                $y = self::space($pdf, $y, $lineHeight);
                $y += $lineHeight;
                $pdf->text(self::MARGIN + ($i && $indent ? $indent : 0), $y, $line, $size, false, self::TEXT);
            }
        }
        return $y + 5;
    }

    /** One prize draw: title and a table of label and value */
    private static function section(PdfDocument $pdf, array $section, float $y): float
    {
        $left = self::MARGIN;
        $right = PdfDocument::WIDTH - self::MARGIN;
        $valueWidth = $right - $left - self::LABEL_WIDTH - 12;
        $y = self::space($pdf, $y + 6, 60);
        $pdf->rect($left, $y, $right - $left, 24, [0.94, 0.96, 0.99]);
        $pdf->line($left, $y, $right, $y, self::ACCENT, 1);
        $pdf->text($left + 8, $y + 16, (string)$section['title'], 11, true, self::TEXT);
        $y += 24;
        foreach ($section['rows'] as [$label, $value]) {
            $labels = $pdf->lines((string)$label, self::LABEL_WIDTH - 8, 9.5, true);
            $values = [];
            foreach (explode("\n", (string)$value) as $part) {
                array_push($values, ...$pdf->lines($part, $valueWidth, 9.5));
            }
            $height = max(count($labels), count($values), 1) * 12.5 + 8;
            $y = self::space($pdf, $y, $height);
            $lineY = $y + 14;
            foreach ($labels as $line) {
                $pdf->text($left + 8, $lineY, $line, 9.5, true, self::MUTED);
                $lineY += 12.5;
            }
            $lineY = $y + 14;
            foreach ($values as $line) {
                $pdf->text($left + self::LABEL_WIDTH + 4, $lineY, $line, 9.5, false, self::TEXT);
                $lineY += 12.5;
            }
            $y += $height;
            $pdf->line($left, $y, $right, $y, self::LINE, 0.5);
        }
        return $y + 16;
    }
}
