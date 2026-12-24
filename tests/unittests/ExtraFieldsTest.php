<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use FrontendPrizeDraw\Rules;
use PHPUnit\Framework\TestCase;

/**
 * The additional form fields of a draw: reading the lines, checking them, other languages and the stored answers.
 */
final class ExtraFieldsTest extends TestCase
{
    public function testReadTheLines(): void
    {
        $fields = Rules::parseExtraFields("Wohnort | text | *\n\nAnmerkung | Textarea\nT-Shirt-Größe | select | * | S, M , L,\nIch möchte den Newsletter | checkbox\nGröße | select | S, M | *\nNur Bezeichnung");
        $this->assertCount(6, $fields, 'empty lines are left out');
        $this->assertSame(['label' => 'Wohnort', 'type' => 'text', 'required' => true, 'options' => [], 'line' => 1], $fields[0]);
        $this->assertSame(['textarea', false, 3], [$fields[1]['type'], $fields[1]['required'], $fields[1]['line']], 'type in any case, line number counts empty lines');
        $this->assertSame(['S', 'M', 'L'], $fields[2]['options'], 'options trimmed, empty ones left out');
        $this->assertTrue($fields[2]['required']);
        $this->assertSame(['checkbox', false], [$fields[3]['type'], $fields[3]['required']]);
        $this->assertSame([['S', 'M'], true], [$fields[4]['options'], $fields[4]['required']], 'required and options in any order');
        $this->assertSame('text', $fields[5]['type'], 'without a type: text');
    }

    public function testCheck(): void
    {
        $this->assertSame([], Rules::checkExtraFields(Rules::parseExtraFields("Wohnort | text | *\nGröße | select | S, M")));
        $problems = Rules::checkExtraFields(Rules::parseExtraFields(" | text\nFarbe | dropdown\nGröße | select | S\nwohnort | text\nWohnort | textarea"));
        $this->assertSame([['line' => 1, 'problem' => 'label'], ['line' => 2, 'problem' => 'type'], ['line' => 3, 'problem' => 'options'], ['line' => 5, 'problem' => 'twice']], $problems);
    }

    public function testOtherLanguage(): void
    {
        $default = Rules::parseExtraFields("Wohnort | text | *\nFarbe | select | * | Rot, Blau");
        $english = Rules::translateExtraFields($default, Rules::parseExtraFields("City | text\nColour | checkbox | Red, Blue"));
        $this->assertSame(['City', 'text', true], [$english[0]['label'], $english[0]['type'], $english[0]['required']], 'type and required from the default language');
        $this->assertSame(['Colour', 'select', ['Red', 'Blue']], [$english[1]['label'], $english[1]['type'], $english[1]['options']]);
        $this->assertSame(['Rot', 'Blau'], Rules::translateExtraFields($default, Rules::parseExtraFields("City\nColour | select | Red"))[1]['options'], 'other number of options: the default ones');
        $this->assertSame($default, Rules::translateExtraFields($default, Rules::parseExtraFields('City')), 'other number of fields: the default language');
    }

    public function testStructure(): void
    {
        $fields = Rules::parseExtraFields("Wohnort | text | *\nFarbe | select | Rot, Blau");
        $this->assertSame([['text', true, 0], ['select', false, 2]], Rules::extraFieldsStructure($fields));
        $this->assertSame(Rules::extraFieldsStructure($fields), Rules::extraFieldsStructure(Rules::parseExtraFields("Ort | text | *\nLieblingsfarbe | select | Grün, Gelb")), 'labels and option texts may change');
        $this->assertNotSame(Rules::extraFieldsStructure($fields), Rules::extraFieldsStructure(Rules::parseExtraFields("Wohnort | text\nFarbe | select | Rot, Blau")), 'required');
        $this->assertNotSame(Rules::extraFieldsStructure($fields), Rules::extraFieldsStructure(Rules::parseExtraFields("Wohnort | text | *\nFarbe | select | Rot, Blau\nAlter | text")), 'one more field');
    }

    public function testStoredAnswers(): void
    {
        $this->assertSame([], Rules::decodeExtra(null));
        $this->assertSame([], Rules::decodeExtra('no json'));
        $this->assertSame([['label' => 'Wohnort', 'type' => 'text', 'value' => 'Linz'], ['label' => 'News', 'type' => 'checkbox', 'value' => '1']],
            Rules::decodeExtra('[{"label":"Wohnort","type":"text","value":"Linz"},{"label":"News","type":"checkbox","value":"1"},{"x":1}]'));
    }
}
