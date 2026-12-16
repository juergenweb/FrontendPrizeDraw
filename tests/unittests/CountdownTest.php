<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;

/** Countdown until the end of participation: works on cached pages because the browser counts (___ : the stand-ins have no hooks) */
final class CountdownTest extends TestCase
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

    public function testTheEndTimeIsFixedWithTimeZone(): void
    {
        $end = strtotime('2026-12-24 18:00:00');
        $html = (new FrontendPrizeDraw())->___renderCountdown(new Page(['id' => 12, 'fpd_end' => $end]));
        $this->assertStringContainsString('data-end="' . date('c', $end) . '"', $html, 'absolute time: the same in every cached copy');
        $this->assertMatchesRegularExpression('/data-end="[^"]+[+-]\d\d:\d\d"/', $html, 'with time zone');
        $this->assertStringContainsString('data-form="fpd-form-12"', $html, 'the form that is hidden at the end');
        $this->assertStringContainsString('24.12.2026 18:00', $html, 'without JavaScript: the date');
        $this->assertSame(1, substr_count($html, '<script>'));
    }

    public function testTheScriptIsOutputOnlyOnce(): void
    {
        $module = new FrontendPrizeDraw();
        $module->___renderCountdown(new Page(['id' => 1, 'fpd_end' => time() + 60]));
        $this->assertStringNotContainsString('<script>', $module->___renderCountdown(new Page(['id' => 2, 'fpd_end' => time() + 60])));
    }

    public function testNoEndNoCountdown(): void
    {
        $this->assertSame('', (new FrontendPrizeDraw())->___renderCountdown(new Page(['id' => 1, 'fpd_end' => 0])));
    }

    public function testTheScriptHidesTheFormAtTheEnd(): void
    {
        $js = FrontendPrizeDraw::countdownScript();
        $this->assertStringContainsString("Date.parse(box.getAttribute('data-end'))", $js);
        $this->assertStringContainsString("form.style.display = 'none'", $js);
        $this->assertStringContainsString('setInterval(tick, 1000)', $js);
    }
}
