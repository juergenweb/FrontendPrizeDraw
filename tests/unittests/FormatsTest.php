<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\ProcessFrontendPrizeDraw;

/**
 * Date, time, time zone and currency of the module configuration (for organizers in every country)
 */
final class FormatsTest extends TestCase
{
    private string $timezone;

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Vienna');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
    }

    public function testDefaultsAsBefore(): void
    {
        $module = new FrontendPrizeDraw();
        $time = mktime(20, 0, 0, 12, 19, 2026);
        $this->assertSame('19.12.2026', $module->formatDate($time));
        $this->assertSame('19.12.2026 20:00', $module->formatDateTime($time));
        $this->assertSame('19.12.2026 20:00:00', $module->formatDateTimeSeconds($time));
        $this->assertSame('20:00', $module->formatTime($time));
        $this->assertSame('d.m.', $module->getShortDateFormat());
        $this->assertSame('250,00' . "\u{00A0}€", $module->formatMoney(250));
    }

    public function testOtherFormats(): void
    {
        $module = new FrontendPrizeDraw();
        $module->set('dateFormat', 'm/d/Y');
        $module->set('timeFormat', 'g:i A');
        $module->set('showTimezone', 1);
        $time = mktime(20, 0, 0, 12, 19, 2026);
        $this->assertSame('12/19/2026', $module->formatDate($time));
        $this->assertSame('12/19/2026 8:00 PM CET', $module->formatDateTime($time), 'with the time zone');
        $this->assertSame('12/19/2026 8:00:00 PM CET', $module->formatDateTimeSeconds($time));
        $this->assertSame('8:00 PM CET', $module->formatTime($time));
        $this->assertSame('m/d', $module->getShortDateFormat());
        $this->assertSame('CEST', substr($module->formatDateTime(mktime(12, 0, 0, 7, 1, 2026)), -4), 'summer time');

        $module->set('currencySymbol', '$');
        $module->set('currencyPosition', 'before');
        $module->set('numberFormat', 'en');
        $this->assertSame('$1,250.00', $module->formatMoney(1250));
    }

    public function testInvalidValuesUseTheDefaults(): void
    {
        $module = new FrontendPrizeDraw();
        $module->set('dateFormat', 'l jS F Y<script>');
        $module->set('timeFormat', '');
        $module->set('numberFormat', 'xx');
        $this->assertSame('d.m.Y', $module->getDateFormat());
        $this->assertSame('H:i', $module->getTimeFormat());
        $this->assertSame('de', $module->getMoneyFormat()['number']);
    }

    /** The date fields of a draw and the label of the prize value follow the configuration */
    public function testFieldsFollowTheConfiguration(): void
    {
        $module = new FrontendPrizeDraw();
        $module->set('dateFormat', 'Y-m-d');
        $module->set('currencySymbol', 'CHF');
        $fields = (new \ReflectionMethod(FrontendPrizeDraw::class, 'getFieldDefinitions'))->invoke($module);
        $this->assertSame('Y-m-d', $fields['fpd_start']['dateInputFormat']);
        $this->assertSame('Y-m-d H:i', $fields['fpd_end']['dateOutputFormat']);
        $prizes = (new \ReflectionMethod(FrontendPrizeDraw::class, 'getPrizeFieldDefinitions'))->invoke($module);
        $this->assertSame('Prize value (CHF)', $prizes['fpd_prize_value']['label']);
    }

    public function testCurrencyForTheChartScript(): void
    {
        $this->assertSame(['decimal' => '.', 'thousands' => ',', 'symbol' => '$', 'position' => 'before'],
            ProcessFrontendPrizeDraw::moneyFormatForScript(['symbol' => '$', 'position' => 'before', 'number' => 'en']));
        $this->assertSame('Sommer – $700.00', ProcessFrontendPrizeDraw::prizeValueLabel(['title' => 'Sommer', 'value' => 700], ['symbol' => '$', 'position' => 'before', 'number' => 'en']));
    }
}
