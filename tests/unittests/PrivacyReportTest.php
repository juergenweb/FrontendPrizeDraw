<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use FrontendPrizeDraw\PrivacyReport;
use PHPUnit\Framework\TestCase;

/**
 * Answer to a data protection request as PDF: the blocks of the data protection notice and the document
 */
final class PrivacyReportTest extends TestCase
{
    public function testBlocksOfTheNotice(): void
    {
        $blocks = PrivacyReport::blocksFromHtml('<div><h2>Datenschutz</h2><p>Erster &amp; <strong>zweiter</strong> Satz.</p><ul><li>Name</li><li> </li></ul><p>Zeile 1<br>Zeile 2</p></div>');
        $this->assertSame([
            ['type' => 'h', 'text' => 'Datenschutz'],
            ['type' => 'p', 'text' => 'Erster & zweiter Satz.'],
            ['type' => 'li', 'text' => 'Name'],
            ['type' => 'p', 'text' => "Zeile 1\nZeile 2"],
        ], $blocks, 'plain text, empty items left out, line breaks kept');
    }

    public function testDocument(): void
    {
        $rows = [];
        for ($i = 1; $i <= 40; $i++) {
            $rows[] = ["Feld $i", "Wert $i mit einem längeren Text, der in der Spalte umbrochen werden muss, weil er nicht in eine Zeile passt."];
        }
        $pdf = PrivacyReport::pdf([['title' => 'Sommer-Gewinnspiel', 'rows' => $rows]], [['type' => 'h', 'text' => 'Ihre Rechte'], ['type' => 'li', 'text' => 'Auskunft, Art. 15 DSGVO']],
            ['title' => 'Auskunft', 'heading' => 'Gespeicherte Daten', 'page' => 'Seite %1$d von %2$d'], 'erika@example.com', '23.12.2026', false, false);
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(1, preg_match_all('#/Type\s*/Page\b#', $pdf), 'long data continues on the next page');
        $this->assertStringContainsString('erika@example.com', $pdf);
        $this->assertStringContainsString('Seite 2 von', $pdf, 'page numbers');
    }
}
