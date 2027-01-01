<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use FrontendForms\Alert;
use FrontendForms\Form;
use FrontendForms\FormFieldHelper;
use FrontendForms\FormHelper;
use FrontendForms\TimingGuard;
use FrontendPrizeDraw\ConfirmForm;
use FrontendPrizeDraw\HideNameForm;
use FrontendPrizeDraw\ParticipationForm;
use FrontendPrizeDraw\WithdrawForm;
use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendForms;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Inputfield;
use ProcessWire\InputfieldWrapper;
use ProcessWire\WireInputData;

/**
 * Minimum time until the submission of the participation form: own setting (minTime), empty = value of FrontendForms,
 * 0 = no check. FrontendForms has another value (7) in these tests, so that the two cannot be mixed up.
 */
final class MinTimeTest extends TestCase
{
    use SeedsDraw;

    private const FORMS_MIN_TIME = 7;

    private array $configBefore = [];
    private array $formsConfigBefore = [];
    private mixed $minTimeBefore = null;

    protected function setUp(): void
    {
        $this->pauseLazyCron();
        $modules = $this->api('modules');
        $this->configBefore = $modules->getConfig('FrontendPrizeDraw');
        $this->formsConfigBefore = $modules->getConfig('FrontendForms');
        $this->minTimeBefore = $this->module()->get('minTime');
        $this->setFormsMinTime(self::FORMS_MIN_TIME);
    }

    protected function tearDown(): void
    {
        $modules = $this->api('modules');
        $modules->saveConfig('FrontendPrizeDraw', $this->configBefore);
        $modules->saveConfig('FrontendForms', $this->formsConfigBefore);
        $this->module()->set('minTime', $this->minTimeBefore);
        $this->api('session')->removeFor($this->module(), 'rejectedConfig');
        $this->resumeLazyCron();
        $this->removeSeeds();
    }

    private function setFormsMinTime(int $seconds): void
    {
        $modules = $this->api('modules');
        $modules->saveConfig('FrontendForms', ['input_minTime' => $seconds] + $modules->getConfig('FrontendForms'));
    }

    private function form(mixed $minTime): ParticipationForm
    {
        $this->module()->set('minTime', $minTime);
        require_once dirname(__DIR__, 2) . '/src/ParticipationForm.php';
        return new ParticipationForm($this->createDraw(), $this->module());
    }

    /** The check of FrontendForms for a form that was opened this many seconds ago */
    private function submittedAfter(Form $form, int $seconds): bool
    {
        $data = [$form->getID() . '-load_time' => FormHelper::encryptDecrypt((string)(time() - $seconds), 'encrypt')];
        $input = new WireInputData($data);
        return (new TimingGuard($input, $form, new Alert(), new FormFieldHelper($input)))->check($form->getFormElements());
    }

    private function field(): Inputfield
    {
        $inputfields = $this->api()->wire(new InputfieldWrapper());
        $this->module()->getModuleConfigInputfields($inputfields);
        return $inputfields->getChildByName('minTime');
    }

    public function testDefaultValue(): void
    {
        $this->assertSame(3, FrontendPrizeDraw::getDefaultConfig()['minTime']);
        $module = $this->api()->wire(new FrontendPrizeDraw());
        $this->assertSame(3, $module->getMinTime());
        $this->assertSame(3, $this->form(3)->getMinTime(), 'not the value of FrontendForms');
    }

    /** Update of an existing site: its stored configuration does not have the new setting yet */
    public function testExistingSitesGetTheDefaultValue(): void
    {
        $modules = $this->api('modules');
        $stored = $this->configBefore;
        unset($stored['minTime']);
        $modules->saveConfig('FrontendPrizeDraw', $stored);
        $this->assertArrayNotHasKey('minTime', $modules->getConfig('FrontendPrizeDraw'));
        $module = $this->api()->wire(new FrontendPrizeDraw());
        foreach ($modules->getConfig('FrontendPrizeDraw') as $key => $value) {
            $module->set($key, $value); // as ProcessWire loads the module
        }
        $this->assertSame(3, $module->getMinTime());
    }

    public function testEmptyUsesTheValueOfFrontendForms(): void
    {
        foreach (['', null] as $empty) {
            $this->module()->set('minTime', $empty);
            $this->assertNull($this->module()->getMinTime());
            $this->assertSame(self::FORMS_MIN_TIME, $this->form($empty)->getMinTime());
        }
    }

    public function testZeroSwitchesTheCheckOff(): void
    {
        foreach ([0, '0'] as $zero) {
            $form = $this->form($zero);
            $this->assertSame(0, $this->module()->getMinTime(), 'not null: 0 is not empty');
            $this->assertSame(0, $form->getMinTime());
            $this->assertTrue($this->submittedAfter($form, 0));
        }
    }

    public function testOwnValue(): void
    {
        $this->assertSame(12, $this->form('12')->getMinTime());
        $this->assertSame(self::FORMS_MIN_TIME, (new Form('fpd-test-other'))->getMinTime(), 'only the participation form');
        foreach ([99 => 60, -5 => 0, 60 => 60] as $value => $expected) {
            $this->module()->set('minTime', $value);
            $this->assertSame($expected, $this->module()->getMinTime());
        }
    }

    public function testInvalidValuesAreRejected(): void
    {
        $module = $this->module();
        foreach (['61', '-1', '2.5', '2,5', 'abc', 61, -1] as $value) {
            $this->assertSame(['minTime'], array_keys($module->checkConfig(['minTime' => $value])['errors']), "value $value");
        }
        foreach (['', '0', '3', '60', 0, 60] as $value) {
            $this->assertSame([], $module->checkConfig(['minTime' => $value])['errors'], "value $value");
        }
    }

    public function testThePreviousValueStays(): void
    {
        $modules = $this->api('modules');
        // also an empty field and 0 are previous values, not a missing one
        foreach (['10', '', '0'] as $previous) {
            $modules->saveConfig('FrontendPrizeDraw', ['minTime' => $previous] + $this->configBefore);
            $modules->saveConfig('FrontendPrizeDraw', ['minTime' => '61'] + $modules->getConfig('FrontendPrizeDraw'));
            $this->assertSame($previous, (string)$modules->getConfig('FrontendPrizeDraw')['minTime']);
        }
        $field = $this->field();
        $this->assertSame('61', (string)$field->attr('value'), 'the rejected value is shown again');
        $this->assertStringContainsString(sprintf($this->t('only a whole number from 0 to %d, or empty.'), 60), (string)$field->notes);
    }

    public function testTheFieldShowsTheValueOfFrontendForms(): void
    {
        $this->assertContains('minTime', $this->module()->getConfigTabs()['participation'][1]);
        $this->assertStringContainsString(sprintf($this->t('Current value in FrontendForms: %d seconds.'), self::FORMS_MIN_TIME), (string)$this->field()->notes);
        $this->setFormsMinTime(0);
        $this->assertStringContainsString($this->t('Current value in FrontendForms: 0 (the check is off).'), (string)$this->field()->notes);

        $modules = $this->api('modules');
        $config = $modules->getConfig('FrontendForms');
        unset($config['input_minTime']);
        $modules->saveConfig('FrontendForms', $config);
        $this->assertSame((int)FrontendForms::getDefaultData()['input_minTime'], $this->module()->getFormsMinTime(), 'never saved: the default value');
    }

    public function testSubmittedTooFast(): void
    {
        $this->assertFalse($this->submittedAfter($this->form(20), 5));
        $this->assertFalse($this->submittedAfter($this->form(''), 2), 'empty: the 7 seconds of FrontendForms');
    }

    public function testSubmittedAfterTheMinimumTime(): void
    {
        $this->assertTrue($this->submittedAfter($this->form(20), 21));
        $this->assertTrue($this->submittedAfter($this->form(3), 4), 'faster than FrontendForms allows for other forms');
    }

    public function testFormsWithOneClickHaveNoMinimumTime(): void
    {
        $module = $this->module();
        $module->set('minTime', 20);
        $draw = $this->createDraw();
        $participant = ['id' => 1, 'firstname' => 'Max', 'lastname' => 'Doe'];
        foreach (['ConfirmForm', 'WithdrawForm', 'HideNameForm'] as $class) {
            require_once dirname(__DIR__, 2) . "/src/$class.php";
        }
        foreach ([
            new ConfirmForm($draw, $participant, 'hash', $module, '/'),
            new WithdrawForm($draw, $participant, $module, '/'),
            new WithdrawForm($draw, $participant, $module, '/', true),
            new HideNameForm($draw, $participant, $module, '/'),
        ] as $form) {
            $this->assertSame(0, $form->getMinTime(), $form::class);
            $this->assertTrue($this->submittedAfter($form, 0));
        }
    }
}
