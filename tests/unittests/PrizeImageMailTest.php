<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;

/** The image of a prize in the winner email */
final class PrizeImageMailTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['fpd_test_fuel']['sanitizer'] = new class {
            public function entities($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
        };
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['fpd_test_fuel']['sanitizer']);
    }

    /** Stand-in for a Pageimage: width() returns the width or a resized copy */
    private function image(int $width, string $description = ''): object
    {
        return new class($width, $description) {
            public function __construct(private int $w, private string $description) {}
            public function width(int $n = 0): int|object
            {
                return $n ? new self($n, $this->description) : $this->w;
            }
            public function httpUrl(): string { return 'https://example.com/site/assets/files/1/prize.' . $this->w . 'x0.jpg'; }
            public function get(string $key): string { return $key === 'description' ? $this->description : ''; }
        };
    }

    public function testLargeImagesAreResizedToTheMailWidth(): void
    {
        $html = (new FrontendPrizeDraw())->prizeImageHtml($this->image(2000, 'Espresso machine'));
        $this->assertStringContainsString('src="https://example.com/site/assets/files/1/prize.' . FrontendPrizeDraw::MAIL_IMAGE_WIDTH . 'x0.jpg"', $html, 'absolute URL of the smaller copy');
        $this->assertStringContainsString('width="' . FrontendPrizeDraw::MAIL_IMAGE_WIDTH . '"', $html);
        $this->assertStringContainsString('alt="Espresso machine"', $html);
        $this->assertStringContainsString('max-width:100%', $html, 'fits on small screens');
    }

    public function testSmallImagesKeepTheirSize(): void
    {
        $html = (new FrontendPrizeDraw())->prizeImageHtml($this->image(300));
        $this->assertStringContainsString('prize.300x0.jpg', $html);
        $this->assertStringContainsString('width="300"', $html);
    }

    public function testDescriptionIsTheAlternativeText(): void
    {
        $html = (new FrontendPrizeDraw())->prizeImageHtml($this->image(300), '<p>A <strong>"big"</strong> hamper</p>');
        $this->assertStringContainsString('alt="A &quot;big&quot; hamper"', $html);
    }

    public function testNoImage(): void
    {
        $this->assertSame('', (new FrontendPrizeDraw())->prizeImageHtml(null, 'text'));
        $this->assertSame('', (new FrontendPrizeDraw())->prizeImageHtml((object)[], 'text'));
    }

    // ------------------------------------------------------------------ the image on the page

    /** Stand-in for a Pageimage with url and height (4:3) */
    private function pageImage(int $width, string $description = ''): object
    {
        return new class($width, $description) {
            public function __construct(private int $w, private string $description) {}
            public function width(int $n = 0): int|object { return $n ? new self($n, $this->description) : $this->w; }
            public function height(): int { return intdiv($this->w * 3, 4); }
            public function get(string $key): string
            {
                return match ($key) { 'description' => $this->description, 'url' => '/site/assets/files/1/prize.' . $this->w . 'x0.jpg', default => '' };
            }
        };
    }

    public function testLargeImagesOnThePageAreResized(): void
    {
        $html = (new FrontendPrizeDraw())->prizeImagePageHtml($this->pageImage(4000, 'Kochtopf'));
        $this->assertStringContainsString('src="/site/assets/files/1/prize.' . FrontendPrizeDraw::PAGE_IMAGE_WIDTH . 'x0.jpg"', $html, 'the smaller copy');
        $this->assertStringContainsString('width="800" height="600"', $html, 'the browser reserves the space');
        $this->assertStringContainsString('alt="Kochtopf"', $html);
        $this->assertStringContainsString('loading="lazy"', $html);
        $this->assertStringContainsString('class="fpd-prize-image"', $html);
    }

    public function testSmallImagesOnThePageKeepTheirSize(): void
    {
        $html = (new FrontendPrizeDraw())->prizeImagePageHtml($this->pageImage(400), '<p>Ein <b>Kurs</b></p>');
        $this->assertStringContainsString('prize.400x0.jpg', $html);
        $this->assertStringContainsString('width="400" height="300"', $html);
        $this->assertStringContainsString('alt="Ein Kurs"', $html, 'without description: the text of the prize');
        $this->assertSame('', (new FrontendPrizeDraw())->prizeImagePageHtml(null));
    }

    /** A real Pageimage has the hookable ___httpUrl(), called as httpUrl() through __call() */
    public function testHookableHttpUrl(): void
    {
        $image = new class {
            public function width(int $n = 0): int|object { return 300; }
            public function ___httpUrl(): string { return 'https://example.com/prize.jpg'; }
            public function __call($name, $args) { return $this->{'___' . $name}(...$args); }
            public function get(string $key): string { return ''; }
        };
        $this->assertStringContainsString('src="https://example.com/prize.jpg"', (new FrontendPrizeDraw())->prizeImageHtml($image));
    }
}
