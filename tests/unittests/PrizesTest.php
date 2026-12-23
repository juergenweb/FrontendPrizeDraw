<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use FrontendPrizeDraw\Statistics;
use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\HookEvent;
use ProcessWire\Page;

/**
 * The prizes of a draw (repeater): image, description and the places "from" and "to".
 */
final class PrizesTest extends TestCase
{
    /** A repeater item */
    private function prize(int|string|null $from, int|string|null $to = null, string $description = 'Prize', ?object $image = null, bool $unpublished = false, int|string|null $value = 100): Page
    {
        $images = new class($image) {
            public function __construct(private ?object $image) {}
            public function first() { return $this->image; }
        };
        return new Page([
            'fpd_prize_from' => $from,
            'fpd_prize_to' => $to,
            'fpd_prize_description' => $description,
            'fpd_prize_image' => $images,
            'fpd_prize_value' => $value,
            'unpublished' => $unpublished,
        ]);
    }

    private function draw(array $prizes): Page
    {
        return new Page(['id' => 1234, 'template' => (object)['name' => FrontendPrizeDraw::TEMPLATE], 'fpd_prizes' => $prizes]);
    }

    // ------------------------------------------------------------------ places

    public function testEmptyToMeansASinglePlace(): void
    {
        $this->assertSame([3, 3], FrontendPrizeDraw::normalizePlaces(3, null));
        $this->assertSame([3, 3], FrontendPrizeDraw::normalizePlaces('3', ''));
        $this->assertSame([3, 3], FrontendPrizeDraw::normalizePlaces(3, 0));
        $this->assertSame([4, 10], FrontendPrizeDraw::normalizePlaces('4', '10'));
    }

    public function testPlacesLabel(): void
    {
        $this->assertSame('1.', FrontendPrizeDraw::placesLabel(['from' => 1, 'to' => 1]));
        $this->assertSame('4.–10.', FrontendPrizeDraw::placesLabel(['from' => 4, 'to' => 10]));
    }

    /** Only one prize for one winner: no place shown */
    public function testSinglePrize(): void
    {
        $this->assertTrue(FrontendPrizeDraw::isSinglePrize([['from' => 1, 'to' => 1]]));
        $this->assertFalse(FrontendPrizeDraw::isSinglePrize([]), 'no prizes');
        $this->assertFalse(FrontendPrizeDraw::isSinglePrize([['from' => 1, 'to' => 3]]), 'one prize for several places');
        $this->assertFalse(FrontendPrizeDraw::isSinglePrize([['from' => 1, 'to' => 1], ['from' => 2, 'to' => 2]]), 'two prizes');
    }

    // ------------------------------------------------------------------ prizes of a draw

    public function testPrizesAreSortedByPlace(): void
    {
        $image = (object)['url' => '/site/assets/files/1/ipad.jpg'];
        $prizes = (new FrontendPrizeDraw())->getPrizes($this->draw([
            $this->prize(4, 10, 'Kinogutschein'),
            $this->prize(1, null, '<p>iPad <a href="https://example.com">Link</a></p>', $image),
            $this->prize(2, 3, 'Gutschein'),
        ]));

        $this->assertSame([[1, 1], [2, 3], [4, 10]], array_map(fn($p) => [$p['from'], $p['to']], $prizes));
        $this->assertSame('<p>iPad <a href="https://example.com">Link</a></p>', $prizes[0]['description']);
        $this->assertSame($image, $prizes[0]['image']);
        $this->assertNull($prizes[1]['image'], 'the image is optional');
    }

    /** Prepared repeater items that the editor did not add yet do not count */
    public function testUnpublishedItemsAreIgnored(): void
    {
        $module = new FrontendPrizeDraw();
        $draw = $this->draw([$this->prize(1), $this->prize(null, null, '', null, true)]);
        $this->assertCount(1, $module->getPrizes($draw));
        $this->assertSame(1, $module->getNumberOfWinners($draw));
    }

    public function testNumberOfWinnersIsTheNumberOfPlaces(): void
    {
        $module = new FrontendPrizeDraw();
        $this->assertSame(10, $module->getNumberOfWinners($this->draw([$this->prize(1), $this->prize(2, 3), $this->prize(4, 10)])));
        $this->assertSame(0, $module->getNumberOfWinners($this->draw([])));
        $this->assertSame(0, $module->getNumberOfWinners(new Page(['fpd_prizes' => null])));
    }

    public function testPrizeForPlace(): void
    {
        $module = new FrontendPrizeDraw();
        $draw = $this->draw([$this->prize(1, null, 'iPad'), $this->prize(2, 3, 'Gutschein'), $this->prize(4, 10, 'Kino')]);
        $this->assertSame('iPad', $module->getPrizeForPlace($draw, 1)['description']);
        $this->assertSame('Gutschein', $module->getPrizeForPlace($draw, 3)['description']);
        $this->assertSame('Kino', $module->getPrizeForPlace($draw, 7)['description']);
        $this->assertNull($module->getPrizeForPlace($draw, 11));
    }

    /** A prize without shipping (course, voucher code): no postal address; the default is a prize sent by post */
    public function testPrizesWithoutShipping(): void
    {
        $module = new FrontendPrizeDraw();
        $course = $this->prize(2, 3, 'Online course');
        $course->set('fpd_prize_noshipping', 1);
        $draw = $this->draw([$this->prize(1, null, 'Bike'), $course]);
        $this->assertSame([true, false], array_column($module->getPrizes($draw), 'shipping'));
        $this->assertTrue($module->isShippedPlace($draw, 1));
        $this->assertFalse($module->isShippedPlace($draw, 3));
        $this->assertTrue($module->isShippedPlace($draw, 9), 'no prize for the place: as before');
        $this->assertSame('some', $module->shippingOfPrizes($draw));
        $this->assertSame('none', $module->shippingOfPrizes($this->draw([$course])));
        $this->assertSame('all', $module->shippingOfPrizes($this->draw([$this->prize(1)])));
        $this->assertSame('all', $module->shippingOfPrizes($this->draw([])), 'without prizes');
    }

    // ------------------------------------------------------------------ checking the places

    public function testCompletePlacesAreValid(): void
    {
        $module = new FrontendPrizeDraw();
        $this->assertSame([], $module->checkPlaces([[1, 1], [2, 3], [4, 10]]));
        $this->assertSame([], $module->checkPlaces([[4, 10], [1, 1], [2, 3]]), 'the order of the entries does not matter');
        $this->assertSame([], $module->checkPlaces([[1, 5]]), 'one prize for all winners');
    }

    public function testNoPrize(): void
    {
        $this->assertSame(['Please add at least one prize.'], (new FrontendPrizeDraw())->checkPlaces([]));
    }

    public function testPlacesMustStartAtOne(): void
    {
        $this->assertSame(['Place 1 has no prize.'], (new FrontendPrizeDraw())->checkPlaces([[2, 3]]));
    }

    public function testGap(): void
    {
        $this->assertSame(['Places 2 to 3 have no prize.'], (new FrontendPrizeDraw())->checkPlaces([[1, 1], [4, 10]]));
    }

    public function testOverlap(): void
    {
        $this->assertSame(['Place 3 has more than one prize.'], (new FrontendPrizeDraw())->checkPlaces([[1, 3], [3, 5]]));
        $this->assertSame(['Place 1 has more than one prize.'], (new FrontendPrizeDraw())->checkPlaces([[1, 1], [1, 1]]));
    }

    public function testToLowerThanFrom(): void
    {
        $errors = (new FrontendPrizeDraw())->checkPlaces([[1, 1], [5, 2]]);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Place 5 to 2', $errors[0]);
    }

    public function testMissingPlace(): void
    {
        $this->assertSame(['Every prize needs a place (1 or higher).'], (new FrontendPrizeDraw())->checkPlaces([[0, 0], [0, 0]]));
    }

    // ------------------------------------------------------------------ check in the page editor

    /** Calls the hook after ProcessPageEdit::processInput and returns the errors of the prizes inputfield */
    private function validate(Page $page, int $level = 0): array
    {
        $inputfield = new class {
            public array $errors = [];
            public function error(string $text): void { $this->errors[] = $text; }
        };
        $form = new class($inputfield) {
            public function __construct(private object $inputfield) {}
            public function getChildByName(string $name) { return $name === 'fpd_prizes' ? $this->inputfield : null; }
        };
        $event = new HookEvent();
        $event->object = new class($page) {
            public function __construct(private Page $page) {}
            public function getPage(): Page { return $this->page; }
        };
        $event->args = [$form, $level];

        (new \ReflectionMethod(FrontendPrizeDraw::class, 'hookValidateDraw'))->invoke(new FrontendPrizeDraw(), $event);
        return $inputfield->errors;
    }

    public function testEditorAcceptsCompletePlaces(): void
    {
        $this->assertSame([], $this->validate($this->draw([$this->prize(1), $this->prize(2, 3)])));
    }

    public function testEditorShowsGaps(): void
    {
        $this->assertSame(['Place 2 has no prize.'], $this->validate($this->draw([$this->prize(1), $this->prize(3)])));
    }

    /** Every prize needs a value in whole euros (required field in the repeater) */
    public function testEditorShowsPrizesWithoutValue(): void
    {
        $errors = $this->validate($this->draw([$this->prize(1), $this->prize(2, 4, value: null), $this->prize(5, value: 0)]));
        $this->assertSame(['Place 2–4: please enter the value of the prize as a whole amount.', 'Place 5: please enter the value of the prize as a whole amount.'], $errors);
    }

    public function testValueOfThePrizes(): void
    {
        $prizes = (new FrontendPrizeDraw())->getPrizes($this->draw([$this->prize(1, value: '250'), $this->prize(2, value: null)]));
        $this->assertSame(250, $prizes[0]['value']);
        $this->assertSame(0, $prizes[1]['value'], 'not entered yet');
    }

    /** Total value: all prizes added, a prize for several places counts once per place */
    public function testTotalValueOfAllPrizes(): void
    {
        $prizes = [['from' => 1, 'to' => 1, 'value' => 50], ['from' => 2, 'to' => 2, 'value' => 120], ['from' => 3, 'to' => 3, 'value' => 80]];
        $this->assertSame(250, Statistics::totalPrizeValue($prizes));
        $this->assertSame('250,00' . "\u{00A0}€", Statistics::formatMoney(Statistics::totalPrizeValue($prizes)));
        $this->assertSame(500 + 7 * 20, Statistics::totalPrizeValue([['from' => 1, 'to' => 1, 'value' => 500], ['from' => 4, 'to' => 10, 'value' => 20]]), 'places 4 to 10: 7 prizes');
        $this->assertSame(99, Statistics::totalPrizeValue([['from' => 1, 'to' => 1, 'value' => 99]]), 'only one prize');
        $this->assertSame('0,00' . "\u{00A0}€", Statistics::formatMoney(Statistics::totalPrizeValue([])), 'no prizes: no error');
        $this->assertSame('1.250,00' . "\u{00A0}€", Statistics::formatMoney(1250));
    }

    public function testOtherTemplatesAreIgnored(): void
    {
        $page = new Page(['template' => (object)['name' => 'basic-page'], 'fpd_prizes' => [$this->prize(5)]]);
        $this->assertSame([], $this->validate($page));
    }

    /** processInput() is called recursively for fieldsets: only the root form is checked (no double errors) */
    public function testOnlyTheRootFormIsChecked(): void
    {
        $this->assertSame([], $this->validate($this->draw([$this->prize(5)]), 1));
    }

    // ------------------------------------------------------------------ title

    public function testTheTitleOfAPrize(): void
    {
        $module = new FrontendPrizeDraw();
        $own = $this->prize(1, null, '<p>Mit <a href="https://example.com">Rezeptbuch</a></p>');
        $own->set('fpd_prize_title', ' Thermomix TM7 ');
        $old = $this->prize(2, null, "<p>Ein <b>Fahrrad</b></p><p>Farbe rot</p>");
        [$first, $second] = $module->getPrizes($this->draw([$own, $old]));
        $this->assertSame('Thermomix TM7', $first['title']);
        $this->assertTrue($first['ownTitle']);
        $this->assertStringContainsString('Rezeptbuch', $first['description'], 'the description stays HTML');
        $this->assertSame('Ein Fahrrad', $second['title'], 'without a title: the first line of the description');
        $this->assertFalse($second['ownTitle']);
    }

    public function testTitleFromTheDescription(): void
    {
        $this->assertSame('Ein Fahrrad', \FrontendPrizeDraw\Rules::prizeTitleFromDescription('<p>Ein <b>Fahrrad</b></p><p>Farbe rot</p>'));
        $this->assertSame('Gutschein & Buch', \FrontendPrizeDraw\Rules::prizeTitleFromDescription('<ul><li>Gutschein &amp; Buch</li></ul>'));
        $this->assertSame('', \FrontendPrizeDraw\Rules::prizeTitleFromDescription('<p>&nbsp;</p>'));
        $long = \FrontendPrizeDraw\Rules::prizeTitleFromDescription('<p>' . str_repeat('Wort ', 40) . '</p>');
        $this->assertSame(120, mb_strlen($long), 'at most 120 characters');
        $this->assertStringEndsWith('…', $long);
    }
}
