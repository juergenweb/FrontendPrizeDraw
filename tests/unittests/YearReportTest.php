<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use FrontendPrizeDraw\PdfDocument;
use FrontendPrizeDraw\YearReport;
use PHPUnit\Framework\TestCase;

/**
 * Year report: only drawn prize draws of the year, only the drawn prizes, totals, PDF
 */
final class YearReportTest extends TestCase
{
    private function draw(int $id, string $title, string $drawnAt, int $drawnPlaces, array $prizes, bool $cancelled = false): array
    {
        return [
            'id' => $id,
            'title' => $title,
            'drawnAt' => $drawnAt === '' ? 0 : strtotime($drawnAt),
            'cancelled' => $cancelled,
            'drawnPlaces' => $drawnPlaces,
            'prizes' => array_map(fn($p) => ['from' => $p[0], 'to' => $p[1], 'description' => $p[2], 'value' => $p[3]], $prizes),
        ];
    }

    private function draws(): array
    {
        return [
            $this->draw(1, 'Sommer', '2026-07-10 10:00', 3, [[1, null, '<p>Gutschein</p>', 50], [2, null, 'Sachpreis', 100], [3, null, 'Dienstleistung', 75]]),
            $this->draw(2, 'Frühling', '2026-03-01 09:00', 1, [[1, null, 'Kochkurs &amp; Buch', 120]]),
            // 10 places, but only 4 participants: places 1 to 4 drawn
            $this->draw(3, 'Winter', '2026-12-01 12:00', 4, [[1, null, 'Fahrrad', 500], [2, 10, 'Buch', 20]]),
            $this->draw(4, 'Abgebrochen', '', 0, [[1, null, 'Reise', 2000]], true),
            $this->draw(5, 'Nicht ausgelost', '', 0, [[1, null, 'Reise', 2000]]),
            $this->draw(6, 'Vorjahr', '2025-11-11 11:00', 1, [[1, null, 'Uhr', 300]]),
        ];
    }

    public function testYearsOfTheDraws(): void
    {
        $this->assertSame([2026, 2025], YearReport::years($this->draws()));
        $this->assertSame([], YearReport::years([]));
    }

    public function testOnlyTheDrawsOfTheYearInTheOrderOfTheDraw(): void
    {
        $report = YearReport::build($this->draws(), 2026);
        $this->assertSame(['Frühling', 'Sommer', 'Winter'], array_column($report['draws'], 'title'), 'chronological, without the cancelled and the not drawn draws');
        $this->assertSame(3, $report['count']);
    }

    public function testOnlyTheDrawnPrizes(): void
    {
        $report = YearReport::build($this->draws(), 2026);
        $winter = $report['draws'][2];
        $this->assertSame([1, 2, 3, 4], array_column($winter['items'], 'place'), 'places 5 to 10 were not drawn');
        $this->assertSame(500 + 3 * 20, $winter['total']);
        $this->assertSame('Gutschein', $report['draws'][1]['items'][0]['description'], 'plain text');
        $this->assertSame('Kochkurs & Buch', $report['draws'][0]['items'][0]['description']);
        $this->assertSame(225, $report['draws'][1]['total']);
        $this->assertSame(1 + 3 + 4, $report['items']);
        $this->assertSame(120 + 225 + 560, $report['total'], 'sum of the totals of the draws');
    }

    public function testSpecialCases(): void
    {
        $none = YearReport::build($this->draws(), 2024);
        $this->assertSame([0, 0, 0, []], [$none['count'], $none['items'], $none['total'], $none['draws']], 'no draws in the year');

        $noPrizes = YearReport::build([$this->draw(7, 'Leer', '2026-05-05 10:00', 0, [[1, null, 'Uhr', 300]])], 2026);
        $this->assertSame([], $noPrizes['draws'][0]['items'], 'drawn, but no prize drawn');
        $this->assertSame(0, $noPrizes['total']);

        $this->assertSame(['Vorjahr'], array_column(YearReport::build($this->draws(), 2025)['draws'], 'title'), 'only one draw');
    }

    /** Heading with the domain of the site; a long heading gets a smaller font so that it fits on one line */
    public function testHeadingWithTheDomain(): void
    {
        $report = YearReport::build($this->draws(), 2026);
        $texts = ['heading' => 'Jahresbericht Gewinnspiele auf mannikocht.com'] + $this->texts();
        $pdf = YearReport::pdf($report, $texts, strtotime('2026-12-19 18:00'), false, false);
        $this->assertStringContainsString('(Jahresbericht Gewinnspiele auf mannikocht.com) Tj', $pdf);
        $this->assertStringContainsString('Jahresbericht Gewinnspiele 2026', $pdf, 'footer without the domain');
        $this->assertStringContainsString(' 22 Tf', YearReport::pdf($report, $this->texts(), time(), false, false), 'short heading: normal size');

        $long = ['heading' => 'Jahresbericht Gewinnspiele auf gewinnspiele-und-rezepte.example.com'] + $this->texts();
        $pdf = YearReport::pdf($report, $long, time(), false, false);
        preg_match('/([\d.]+) Tf [\d.\s-]+ Td \(Jahresbericht Gewinnspiele auf gewinnspiele/', $pdf, $match);
        $this->assertNotEmpty($match, 'heading found');
        $this->assertLessThan(22, (float)$match[1], 'smaller font');
        $this->assertLessThanOrEqual(595.28 - 100 - 16, PdfDocument::textWidth($long['heading'], (float)$match[1], true), 'fits on the line');
    }

    /** Note about the warning threshold below the summary: red when reached, amber for the early warning */
    public function testNoteAboutTheWarningThreshold(): void
    {
        $report = YearReport::build($this->draws(), 2026);
        $note = 'Die 2026 verlosten Preise (905,00 EUR) haben die Warnschwelle von 900,00 EUR erreicht. Pruefe moegliche steuerliche oder rechtliche Pflichten.';
        $pdf = YearReport::pdf($report, ['limitNote' => $note, 'limitLevel' => 'reached'] + $this->texts(), time(), false, false);
        $this->assertStringContainsString('(Die 2026 verlosten Preise', $pdf);
        $this->assertStringContainsString('Pflichten.) Tj', $pdf, 'the whole text, wrapped');
        $this->assertStringContainsString('0.86 0.15 0.15 rg', $pdf, 'red');
        $warning = YearReport::pdf($report, ['limitNote' => 'Vorwarnung', 'limitLevel' => 'warning'] + $this->texts(), time(), false, false);
        $this->assertStringContainsString('0.85 0.47 0.02 rg', $warning, 'amber');
        $this->assertStringNotContainsString('0.86 0.15 0.15 rg', YearReport::pdf($report, $this->texts(), time(), false, false), 'no threshold: no note');
    }

    /** Month report: the day of the draw decides */
    public function testOnlyTheDrawsOfTheMonth(): void
    {
        $draws = $this->draws();
        $draws[] = $this->draw(8, 'Monatsende', '2026-07-31 23:59', 1, [[1, null, 'Uhr', 40]]);
        $draws[] = $this->draw(9, 'Monatsanfang', '2026-08-01 00:00', 1, [[1, null, 'Uhr', 60]]);
        $july = YearReport::build($draws, 2026, 7);
        $this->assertSame(['Sommer', 'Monatsende'], array_column($july['draws'], 'title'));
        $this->assertSame([7, 50 + 100 + 75 + 40], [$july['month'], $july['total']]);
        $this->assertSame(['Monatsanfang'], array_column(YearReport::build($draws, 2026, 8)['draws'], 'title'));
        $this->assertSame(['Winter'], array_column(YearReport::build($draws, 2026, 12)['draws'], 'title'), 'December up to the end of the year');
        $this->assertSame([], YearReport::build($draws, 2026, 1)['draws']);
        $this->assertCount(5, YearReport::build($draws, 2026, 13)['draws'], 'invalid month: whole year');
        $this->assertNull(YearReport::build($draws, 2026)['month']);

        $report = $july;
        $report['label'] = 'Juli 2026';
        $texts = ['title' => 'Monatsbericht Gewinnspiele', 'year' => 'Berichtszeitraum', 'summary' => 'Zusammenfassung'] + $this->texts();
        $pdf = YearReport::pdf($report, $texts, strtotime('2026-12-19 18:00'), false, false);
        foreach (['Monatsbericht Gewinnspiele Juli 2026', 'Berichtszeitraum: Juli 2026', 'Zusammenfassung Juli 2026', '265,00 ' . "\x80"] as $text) {
            $this->assertStringContainsString($text, $pdf);
        }
    }

    private function texts(): array
    {
        return ['title' => 'Jahresbericht Gewinnspiele', 'year' => 'Berichtsjahr', 'created' => 'Erstellt am', 'drawn' => 'Auslosung am',
            'prizesCount' => 'Verloste Preise: %d', 'place' => 'Platz', 'prize' => 'Preis', 'value' => 'Wert in Euro',
            'total' => 'Gesamtsumme', 'continued' => '(Fortsetzung)', 'none' => 'In diesem Jahr wurde kein Gewinnspiel ausgelost.',
            'noPrizes' => 'Keine Preise.', 'summary' => 'Jahresgesamtübersicht', 'drawsCount' => 'Ausgeloste Gewinnspiele',
            'itemsCount' => 'Verloste Einzelpreise', 'totalAll' => 'Gesamtsumme aller verlosten Preise', 'page' => 'Seite %1$d von %2$d'];
    }

    public function testPdf(): void
    {
        $pdf = YearReport::pdf(YearReport::build($this->draws(), 2026), $this->texts(), strtotime('2026-12-19 18:00'), false, false);
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        $this->assertStringContainsString('/MediaBox [0 0 595.28 841.89]', $pdf, 'A4 portrait');
        foreach (['Jahresbericht Gewinnspiele', 'Berichtsjahr: 2026', 'Erstellt am: 19.12.2026 18:00', 'Auslosung am: 10.07.2026',
            '225,00 ' . "\x80", 'Jahresgesamt' . "\xFC" . 'bersicht 2026', '905,00 ' . "\x80", 'Seite 1 von '] as $text) {
            $this->assertStringContainsString($text, $pdf);
        }
        $empty = YearReport::pdf(YearReport::build([], 2024), $this->texts(), time(), false, false);
        $this->assertStringContainsString('In diesem Jahr wurde kein Gewinnspiel ausgelost.', $empty);
        $this->assertStringContainsString('0,00 ' . "\x80", $empty);
    }

    /** Date and currency in the formats of the module configuration */
    public function testFormatsOfTheConfiguration(): void
    {
        $texts = $this->texts() + ['dateFormat' => 'm/d/Y', 'dateTimeFormat' => 'm/d/Y g:i A', 'money' => ['symbol' => '$', 'position' => 'before', 'number' => 'en']];
        $pdf = YearReport::pdf(YearReport::build($this->draws(), 2026), $texts, strtotime('2026-12-19 18:00'), false, false);
        $this->assertStringContainsString('Erstellt am: 12/19/2026 6:00 PM', $pdf);
        $this->assertStringContainsString('Auslosung am: 07/10/2026', $pdf);
        $this->assertStringContainsString('$225.00', $pdf);
        $this->assertStringContainsString('$905.00', $pdf);
    }

    /** Many draws: new pages, every page with the page number, no section cut at the bottom */
    public function testPageBreaks(): void
    {
        $draws = [];
        for ($i = 1; $i <= 25; $i++) {
            $draws[] = $this->draw($i, 'Gewinnspiel ' . $i, '2026-01-' . sprintf('%02d', $i) . ' 10:00', 3, [[1, 3, 'Preis ' . $i, 10]]);
        }
        $draws[] = $this->draw(99, 'Viele Preise', '2026-02-01 10:00', 80, [[1, 80, 'Buch', 5]]);
        $pdf = YearReport::pdf(YearReport::build($draws, 2026), $this->texts(), time(), false, false);
        preg_match('/\/Count (\d+)/', $pdf, $m);
        $pages = (int)$m[1];
        $this->assertGreaterThan(3, $pages);
        $this->assertStringContainsString('Seite ' . $pages . ' von ' . $pages, $pdf);
        $this->assertStringContainsString('Viele Preise \\(Fortsetzung\\)', $pdf, 'the table goes on with its heading');
        // no text below the content area except the footer
        preg_match_all('/ (\d+(?:\.\d+)?) Td \(/', $pdf, $ys);
        foreach ($ys[1] as $y) {
            $this->assertGreaterThanOrEqual(40.0 - 0.01, (float)$y, 'nothing below the footer');
        }
    }

    /** Unicode font: Central and Eastern European, Greek and Cyrillic letters; only the used glyphs are embedded */
    public function testUnicodeFont(): void
    {
        $draws = [$this->draw(1, 'Konkurs świąteczny – Łódź', '2026-03-01 10:00', 3, [[1, null, 'Příliš žluťoučký kůň', 50], [2, null, 'Ελληνικά δώρα', 100], [3, null, 'Подарочный сертификат', 75]])];
        $pdf = YearReport::pdf(YearReport::build($draws, 2026), $this->texts(), strtotime('2026-12-19 18:00'), false);
        $this->assertStringContainsString('/Subtype /CIDFontType2', $pdf);
        $this->assertStringContainsString('/Encoding /Identity-H', $pdf);
        $this->assertStringContainsString('/FontFile2', $pdf);
        $this->assertStringContainsString('/ToUnicode', $pdf, 'text can be copied and searched');
        $this->assertStringContainsString('+LiberationSans-Bold', $pdf);
        $this->assertLessThan(250000, strlen($pdf), 'only the used glyphs: much smaller than the two fonts (800 KB)');
        // the text extraction gives the letters back (ToUnicode), if pdftotext is installed
        $file = tempnam(sys_get_temp_dir(), 'fpd');
        file_put_contents($file, $pdf);
        $text = (string)@shell_exec('pdftotext -enc UTF-8 ' . escapeshellarg($file) . ' - 2>/dev/null');
        unlink($file);
        if ($text !== '') {
            foreach (['Konkurs świąteczny – Łódź', 'Příliš žluťoučký kůň', 'Ελληνικά δώρα', 'Подарочный сертификат', 'Jahresgesamtübersicht 2026', '225,00 €'] as $expected) {
                $this->assertStringContainsString($expected, $text);
            }
        }
    }

    public function testWidthWithTheUnicodeFont(): void
    {
        $pdf = new PdfDocument();
        $this->assertTrue($pdf->hasUnicodeFonts());
        // Liberation Sans has the same widths as Helvetica
        $this->assertEqualsWithDelta(PdfDocument::textWidth('Gewinnspiel 2026', 10), $pdf->width('Gewinnspiel 2026', 10), 0.1);
        $this->assertGreaterThan(0, $pdf->width('Łódź Ελληνικά Подарок', 10));
        foreach ($pdf->lines(str_repeat('Подарочный сертификат ', 20), 120, 10) as $line) {
            $this->assertLessThanOrEqual(120, $pdf->width($line, 10));
        }
        $this->assertFalse((new PdfDocument('', true, false))->hasUnicodeFonts(), 'standard fonts');
        $this->assertFalse((new PdfDocument('', true, ['regular' => '/missing.ttf', 'bold' => '/missing.ttf']))->hasUnicodeFonts(), 'no font files: standard fonts');
    }

    public function testTextWidthAndWrap(): void
    {
        $this->assertEqualsWithDelta(5.56, PdfDocument::textWidth('a', 10), 0.01);
        $this->assertSame("Gr\xF6\xDFe \x80", PdfDocument::encode('Größe €'));
        $lines = PdfDocument::wrap(str_repeat('Wort ', 50), 100, 10);
        $this->assertGreaterThan(5, count($lines));
        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(100, PdfDocument::textWidth($line, 10));
        }
    }
}
