<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use FrontendPrizeDraw\WordLetter;
use PHPUnit\Framework\TestCase;

/**
 * Congratulation letter as Word file: a valid .docx package, the texts escaped, the logo embedded
 */
final class WordLetterTest extends TestCase
{
    /** @return array name in the package => content */
    private function unzip(string $docx): array
    {
        $file = tempnam(sys_get_temp_dir(), 'fpdtest');
        file_put_contents($file, $docx);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($file) === true, 'a zip file');
        $parts = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            $parts[$name] = (string)$zip->getFromIndex($i);
        }
        $zip->close();
        unlink($file);
        return $parts;
    }

    public function testTheLetterIsAValidWordFile(): void
    {
        $parts = $this->unzip(WordLetter::build([
            'sender' => "Gewinnspiel GmbH\nMusterweg 2",
            'address' => "Erika Muster\nHauptstraße 1\n4020 Linz",
            'date' => 'Linz, 23.12.2026',
            'subject' => 'Dein Gewinn bei „Sommer & Sonne“',
            'body' => "Hallo Erika,\n\nherzlichen Glückwunsch! <script>\n\n\n\nZweite Zeile",
            'closing' => "Viele Grüße\nDas Team",
            'language' => 'de-AT',
        ]));
        foreach (['[Content_Types].xml', '_rels/.rels', 'word/document.xml', 'word/styles.xml', 'word/_rels/document.xml.rels', 'docProps/core.xml'] as $name) {
            $this->assertArrayHasKey($name, $parts, $name);
            $this->assertNotFalse(simplexml_load_string($parts[$name]), 'well-formed: ' . $name);
        }
        $document = $parts['word/document.xml'];
        $this->assertStringContainsString('Hauptstraße 1', $document);
        $this->assertStringContainsString('Sommer &amp; Sonne', $document, 'escaped');
        $this->assertStringContainsString('&lt;script&gt;', $document, 'no markup from the texts');
        $this->assertSame(3, substr_count($document, '<w:spacing w:after="200"/>'), 'three paragraphs of the text, several empty lines count as one');
        $this->assertStringContainsString('<w:br/>', $document, 'lines of the address');
        $this->assertStringContainsString('<w:pgSz w:w="11906" w:h="16838"/>', $document, 'A4');
        $this->assertStringContainsString('w:val="de-AT"', $parts['word/styles.xml']);
        $this->assertStringNotContainsString('rIdLogo', $parts['word/_rels/document.xml.rels'], 'no logo');
        // DIN 5008 form B: address field 25 mm from the left, 45 mm from the top, 85 x 45 mm
        // (a table with rows of exact height: Word places frames differently than LibreOffice)
        $this->assertStringContainsString('<w:pgMar w:top="1134" w:right="1418"', $document, '2 cm from the top, 25 mm from the left');
        $this->assertStringContainsString('<w:trHeight w:val="1418" w:hRule="exact"/>', $document, 'first row up to 45 mm');
        $this->assertStringContainsString('<w:trHeight w:val="2552" w:hRule="exact"/>', $document, 'address field 45 mm high');
        $this->assertStringContainsString('<w:gridCol w:w="4819"/>', $document, 'address field 85 mm wide');
        $this->assertStringContainsString('<w:left w:w="0" w:type="dxa"/>', $document, 'no cell margin on the left');
        $this->assertStringNotContainsString('framePr', $document);
        $this->assertStringContainsString('Gewinnspiel GmbH · Musterweg 2', $document, 'the return address from the sender');
        $this->assertStringNotContainsString('w:fill=', $document, 'no box without a highlighted paragraph');
    }

    public function testTheReturnAddressLeavesOutEmailPhoneAndWeb(): void
    {
        $this->assertSame('Gewinnspiel GmbH · Musterweg 2 · 4020 Linz',
            WordLetter::returnAddress("Gewinnspiel GmbH\nMusterweg 2\n4020 Linz\ngewinnspiel@beispiel.at\nTel. +43 732 123456\n+43 732 123456\nwww.beispiel.at"));
        $this->assertSame('', WordLetter::returnAddress(''));
    }

    public function testWebAddresses(): void
    {
        foreach (['www.beispiel.at', 'https://beispiel.at', 'beispiel.at', 'kochstudio-linz.at/gewinnspiel', 'Web: beispiel.at'] as $line) {
            $this->assertTrue(WordLetter::isWebAddress($line), $line);
            $this->assertTrue(WordLetter::isContact($line), $line);
        }
        foreach (['Gewinnspiel GmbH', 'Musterweg 2', '4020 Linz', 'mail@beispiel.at', 'Hofer Dr. Max'] as $line) {
            $this->assertFalse(WordLetter::isWebAddress($line), $line);
        }
        $this->assertSame('Kochstudio · Musterweg 2', WordLetter::returnAddress("Kochstudio\nMusterweg 2\nkochstudio.at"));
    }

    public function testTheWebAddressOfTheWebsiteAfterTheEmailAddress(): void
    {
        $build = fn(string $sender) => explode('</w:tr>', $this->unzip(WordLetter::build([
            'sender' => $sender, 'address' => 'Erika Muster', 'web' => 'https://www.beispiel.at',
        ]))['word/document.xml'])[1];
        $this->assertMatchesRegularExpression('#mail@beispiel\.at.*https://www\.beispiel\.at.*Tel\.: 0676#s',
            $build("Hofer GmbH\nPregarten\nmail@beispiel.at\nTel.: 0676 1234567"), 'added after the email address');
        $row = $build("Hofer GmbH\nPregarten\nmail@beispiel.at\nhofer.at");
        $this->assertStringContainsString('hofer.at', $row);
        $this->assertStringNotContainsString('www.beispiel.at', $row, 'not if the sender has an own web address');
        $this->assertStringContainsString('www.beispiel.at', $build("Hofer GmbH\nPregarten"), 'also without other contact details');
    }

    public function testLogoLeftSenderRightContactNextToTheAddress(): void
    {
        $logo = tempnam(sys_get_temp_dir(), 'fpdlogo') . '.png';
        $image = imagecreatetruecolor(200, 100);
        imagepng($image, $logo);
        imagedestroy($image);
        try {
            $document = $this->unzip(WordLetter::build([
                'logo' => $logo,
                'sender' => "Hofer GmbH\nPregartfeld 5\n4230 Pregarten\n\nmail@beispiel.at\nTel.: 0676 1234567",
                'address' => 'Erika Muster',
            ]))['word/document.xml'];
            $rows = explode('</w:tr>', $document);
            // row 1: logo in the left cell, name and address of the sender in the right cell
            [$left, $right] = array_slice(explode('</w:tc>', $rows[0]), 0, 2);
            $this->assertStringContainsString('<w:drawing>', $left, 'the logo on the left');
            $this->assertStringContainsString('Pregartfeld 5', $right);
            $this->assertStringNotContainsString('mail@beispiel.at', $rows[0]);
            // row 2: the address on the left, the contact details on the right
            [$left, $right] = array_slice(explode('</w:tc>', $rows[1]), 0, 2);
            $this->assertStringContainsString('Erika Muster', $left);
            $this->assertStringContainsString('mail@beispiel.at', $right);
            $this->assertStringContainsString('Tel.: 0676 1234567', $right);
        } finally {
            @unlink($logo);
        }
    }

    public function testAParagraphIsHighlighted(): void
    {
        $parts = $this->unzip(WordLetter::build([
            'address' => 'Erika Muster',
            'body' => "Du hast gewonnen:\n\nGutschein über 100 Euro\n\nViel Freude!",
            'highlight' => 'Gutschein über 100 Euro',
            'highlightLabel' => 'Dein Gewinn',
        ]));
        $document = $parts['word/document.xml'];
        $this->assertNotFalse(simplexml_load_string($document));
        $this->assertSame(2, substr_count($document, 'w:fill="F3F7E6"'), 'label and prize in the box');
        $this->assertMatchesRegularExpression('#<w:b/><w:sz w:val="34"/>.*Gutschein über 100 Euro#s', $document, 'bold and large');
        $this->assertStringContainsString('Dein Gewinn', $document);
        $this->assertSame(2, substr_count($document, '<w:spacing w:after="200"/>'), 'the other paragraphs as normal text');
    }

    public function testTheDescriptionOfThePrizeBelowItInTheBox(): void
    {
        $document = $this->unzip(WordLetter::build([
            'address' => 'Erika Muster',
            'body' => "Du hast gewonnen:\n\nThermomix TM7\n\nViel Freude!",
            'highlight' => 'Thermomix TM7',
            'highlightLabel' => 'Dein Gewinn',
            'highlightText' => "Mit Kochbuch & Zubehör\n\nFarbe: weiß",
        ]))['word/document.xml'];
        $this->assertNotFalse(simplexml_load_string($document));
        $this->assertSame(4, substr_count($document, 'w:fill="F3F7E6"'), 'label, title and two paragraphs of the description in the box');
        $this->assertMatchesRegularExpression('#Thermomix TM7.*<w:sz w:val="20"/>.*Mit Kochbuch &amp; Zubehör.*Farbe: weiß.*Viel Freude#s', $document, 'smaller, below the title');

        // the prize not alone in a paragraph: the description as normal text after it
        $document = $this->unzip(WordLetter::build([
            'address' => 'Erika Muster',
            'body' => "Du hast einen Thermomix TM7 gewonnen.\n\nViel Freude!",
            'highlight' => 'Thermomix TM7',
            'highlightText' => 'Mit Kochbuch',
        ]))['word/document.xml'];
        $this->assertStringNotContainsString('w:fill=', $document, 'no box');
        $this->assertMatchesRegularExpression('#TM7 gewonnen.*Mit Kochbuch.*Viel Freude#s', $document);
    }

    public function testTheLogoIsEmbeddedWithItsProportions(): void
    {
        $logo = tempnam(sys_get_temp_dir(), 'fpdlogo') . '.png';
        // a PNG of 400 x 100 pixels
        $image = imagecreatetruecolor(400, 100);
        imagepng($image, $logo);
        imagedestroy($image);
        try {
            $parts = $this->unzip(WordLetter::build(['address' => 'Erika Muster', 'logo' => $logo]));
            $this->assertArrayHasKey('word/media/logo.png', $parts);
            $this->assertStringContainsString('Extension="png"', $parts['[Content_Types].xml']);
            $this->assertStringContainsString('Target="media/logo.png"', $parts['word/_rels/document.xml.rels']);
            // 5 cm wide (1800000 EMU), the height in proportion: 1.25 cm
            $this->assertStringContainsString('<wp:extent cx="1800000" cy="450000"/>', $parts['word/document.xml']);
        } finally {
            @unlink($logo);
        }
    }

    public function testNoLogoIfTheFileIsNotAnImage(): void
    {
        $parts = $this->unzip(WordLetter::build(['address' => 'Erika Muster', 'logo' => __FILE__]));
        $this->assertArrayNotHasKey('word/media/logo.png', $parts);
        $this->assertStringNotContainsString('<w:drawing>', $parts['word/document.xml']);
    }
}
