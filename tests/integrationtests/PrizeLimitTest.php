<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\HookEvent;

/**
 * Warning threshold for the drawn prizes per calendar year: status, card "Prize values", year report and email.
 * The thresholds are set relative to the real total of the year, so real prize draws of the site do not matter.
 * No email is really sent; configuration and cache are restored.
 */
final class PrizeLimitTest extends TestCase
{
    use SeedsDraw;

    private const KEYS = ['prizeLimit', 'prizeLimitWarnPercent', 'prizeLimitMail', 'reportRecipients'];
    private const CACHE = [FrontendPrizeDraw::CACHE_PRIZE_LIMIT_CHECK, FrontendPrizeDraw::CACHE_PRIZE_LIMIT_SENT];

    /** @var \ProcessWire\WireMail[] */
    private array $mails = [];
    private ?string $hookId = null;
    private array $before = [];
    private array $cacheBefore = [];
    private array $draws = [];

    protected function setUp(): void
    {
        $this->mails = [];
        $this->hookId = $this->api()->addHookBefore('WireMail::send', function (HookEvent $event) {
            $event->replace = true;
            $event->return = 1;
            $this->mails[] = $event->object;
        }, ['priority' => 200]);
        foreach (self::KEYS as $key) {
            $this->before[$key] = $this->module()->get($key);
        }
        foreach (self::CACHE as $name) {
            $this->cacheBefore[$name] = $this->api('cache')->get($name);
        }
    }

    protected function tearDown(): void
    {
        $this->api()->removeHook($this->hookId);
        foreach ($this->before as $key => $value) {
            $this->module()->set($key, $value);
        }
        foreach ($this->cacheBefore as $name => $value) {
            $value === null ? $this->api('cache')->delete($name) : $this->api('cache')->save($name, $value);
        }
        $pages = $this->api('pages');
        foreach ($this->draws as $id) {
            $page = $pages->getFresh($id);
            if ($page->id) {
                $pages->delete($page, true);
            }
        }
        $this->draws = [];
    }

    /** A test draw drawn at $drawnAt: 2 places with 100 each (total 200) */
    private function drawnDraw(int $drawnAt): void
    {
        $draw = $this->createDraw(['title' => 'FPD prize limit test', 'fpd_start' => $drawnAt - 86400 * 10, 'fpd_end' => $drawnAt - 86400],
            [[1, 2, 'Gutschein']]);
        $draw->of(false);
        $draw->set('fpd_drawn_at', $drawnAt);
        $draw->set('fpd_participants_total', 5);
        $this->api('pages')->save($draw, ['quiet' => true]);
        $this->draws[] = $draw->id;
    }

    public function testStatusOfTheYear(): void
    {
        $module = $this->module();
        $total = $module->drawnPrizeTotal(2015);
        $this->drawnDraw(mktime(12, 0, 0, 6, 15, 2015));
        $this->assertSame($total + 200, $module->drawnPrizeTotal(2015), 'the drawn places count, by the day of the draw');
        $total += 200;

        $module->set('prizeLimit', 0);
        $this->assertSame('none', $module->prizeLimitStatus(2015)['level'], 'no threshold: off');

        $module->set('prizeLimitWarnPercent', 80);
        $module->set('prizeLimit', $total);
        $status = $module->prizeLimitStatus(2015);
        $this->assertSame('reached', $status['level']);
        $this->assertSame(sprintf($this->t('The prizes drawn in %1$d (%2$s) have reached the warning threshold of %3$s. Check possible tax or legal obligations.'),
            2015, $module->formatMoney($total), $module->formatMoney($total)), $status['text'], 'neutral text with the amounts');

        $module->set('prizeLimit', (int)ceil($total / 0.85));
        $status = $module->prizeLimitStatus(2015);
        $this->assertSame('warning', $status['level'], 'early warning');
        $this->assertStringContainsString($status['percent'] . ' %', $status['text']);

        $module->set('prizeLimitWarnPercent', 0);
        $this->assertSame('none', $module->prizeLimitStatus(2015)['level'], 'no early warning');
        $module->set('prizeLimit', $total + 1000000);
        $this->assertSame('none', $module->prizeLimitStatus(2015)['level'], 'far below');
    }

    public function testNoteInTheCardAndInTheYearReport(): void
    {
        $module = $this->module();
        $year = (int)date('Y');
        $this->drawnDraw(time() - 60);
        $total = $module->drawnPrizeTotal($year);
        $process = $this->api('modules')->get('ProcessFrontendPrizeDraw');
        $draws = $this->api('pages')->find('id=' . $this->draws[0] . ', include=all');

        $module->set('prizeLimit', 0);
        $this->assertStringNotContainsString('FpdNote Fpd--red', $process->renderPrizeValues($draws), 'off: no note');

        $module->set('prizeLimitWarnPercent', 80);
        $module->set('prizeLimit', $total);
        $html = html_entity_decode($process->renderPrizeValues($draws), ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString('FpdNote Fpd--red', $html, 'reached: red');
        $this->assertStringContainsString($module->prizeLimitStatus($year)['text'], $html);

        $module->set('prizeLimit', (int)ceil($total / 0.85));
        $html = html_entity_decode($process->renderPrizeValues($draws), ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString('FpdNote Fpd--amber', $html, 'early warning: amber');
        $this->assertStringContainsString($module->prizeLimitStatus($year)['text'], $html);

        $module->set('prizeLimit', $total);
        $pdf = $process->buildYearReport($year, false, false);
        $this->assertStringContainsString('0.86 0.15 0.15 rg', $pdf, 'red note in the year report');
        $this->assertStringNotContainsString('0.86 0.15 0.15 rg', $process->buildYearReport($year, false, false, (int)date('n')), 'not in the month report');
    }

    public function testEmailOncePerLevelAndYear(): void
    {
        $module = $this->module();
        $cache = $this->api('cache');
        $now = mktime(10, 0, 0, 8, 1, 2014);
        $this->drawnDraw(mktime(12, 0, 0, 7, 1, 2014));
        $total = $module->drawnPrizeTotal(2014);
        $module->set('reportRecipients', "buchhaltung@example.com\nchef@example.com");
        $module->set('prizeLimitWarnPercent', 80);
        $module->set('prizeLimit', (int)ceil($total / 0.85));
        $cache->delete(FrontendPrizeDraw::CACHE_PRIZE_LIMIT_CHECK);
        $cache->delete(FrontendPrizeDraw::CACHE_PRIZE_LIMIT_SENT);

        $module->set('prizeLimitMail', 0);
        $this->assertSame(0, $module->runPrizeLimitCheck($now), 'email switched off');

        $module->set('prizeLimitMail', 1);
        $this->assertSame(2, $module->runPrizeLimitCheck($now), 'early warning to both recipients');
        $this->assertStringContainsString(sprintf($this->t('Early warning: %d %% of the warning threshold for the drawn prizes reached'), $module->prizeLimitStatus(2014)['percent']), $this->mails[0]->subject);
        $this->assertStringContainsString($module->prizeLimitStatus(2014)['text'], $this->mails[0]->body);
        $this->assertSame(0, $module->runPrizeLimitCheck($now + 600), 'checked once an hour');
        $this->assertSame(0, $module->runPrizeLimitCheck($now + 3600), 'the early warning only once');

        $this->mails = [];
        $module->set('prizeLimit', $total);
        $this->assertSame(2, $module->runPrizeLimitCheck($now + 7200), 'threshold reached: second email');
        $this->assertStringContainsString($this->t('Warning threshold for the drawn prizes reached'), $this->mails[0]->subject);
        $this->assertSame(0, $module->runPrizeLimitCheck($now + 10800), 'only once');
        $this->assertSame('2014:reached', $cache->get(FrontendPrizeDraw::CACHE_PRIZE_LIMIT_SENT));

        $module->set('reportRecipients', '');
        $cache->delete(FrontendPrizeDraw::CACHE_PRIZE_LIMIT_SENT);
        $this->assertSame(0, $module->runPrizeLimitCheck($now + 14400), 'no recipients: no email');
    }

    public function testFieldsOfTheConfiguration(): void
    {
        $inputfields = new \ProcessWire\InputfieldWrapper();
        $this->api()->wire($inputfields);
        $this->module()->getModuleConfigInputfields($inputfields);
        $this->assertSame('InputfieldInteger', $inputfields->getChildByName('prizeLimit')->className());
        $field = $inputfields->getChildByName('prizeLimit');
        $currency = $this->module()->getCurrencyLabel();
        $this->assertSame($this->t('Warning threshold per calendar year'), $field->label, 'no currency in the label');
        $this->assertSame(sprintf($this->t('Amount in the currency of the configuration (currently: %s). Leave empty to switch the warning off.'), $currency),
            html_entity_decode(strip_tags($field->description), ENT_QUOTES, 'UTF-8'), 'the currency of the configuration in the description');
        $this->assertStringContainsString('<span data-fpd-currency>' . htmlspecialchars($currency) . '</span>', str_replace('&euro;', '€', $field->description), 'updated by currency.js');
        $this->assertStringContainsString('assets/admin/currency.js', implode(' ', iterator_to_array($this->api('config')->scripts)));
        $this->assertSame('InputfieldInteger', $inputfields->getChildByName('prizeLimitWarnPercent')->className());
        $this->assertSame('InputfieldCheckbox', $inputfields->getChildByName('prizeLimitMail')->className());
        $this->assertSame(0, FrontendPrizeDraw::getDefaultConfig()['prizeLimit'], 'off by default');
        $this->assertSame(80, FrontendPrizeDraw::getDefaultConfig()['prizeLimitWarnPercent']);

        // the email needs a recipient
        $field = $inputfields->getChildByName('reportRecipients');
        $data = ['reportRecipients' => '', 'prizeLimitMail' => 1];
        $input = new \ProcessWire\WireInputData($data);
        $field->processInput($input);
        $this->assertSame([$this->t('Enter at least one email address for the reports.')], $field->getErrors(true));
    }
}
