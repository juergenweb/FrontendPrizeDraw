<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Inputfield;
use ProcessWire\ProcessFrontendPrizeDraw;

/**
 * Module information of both modules and the field definitions of the prize draw template.
 */
final class FrontendPrizeDrawModuleTest extends TestCase
{
    private function fieldDefinitions(): array
    {
        $method = new \ReflectionMethod(FrontendPrizeDraw::class, 'getFieldDefinitions');
        return $method->invoke(new FrontendPrizeDraw());
    }

    // ------------------------------------------------------------------ module information

    public function testMainModuleInfo(): void
    {
        $info = FrontendPrizeDraw::getModuleInfo();
        $this->assertSame('FrontendPrizeDraw', $info['title']);
        $this->assertTrue($info['autoload'], 'autoload is needed for the hooks (delete participants, check the places of the prizes)');
        $this->assertTrue($info['singular']);
        $this->assertSame(['ProcessFrontendPrizeDraw'], $info['installs']);
        $this->assertContains('FrontendForms>=3.2.0', $info['requires'], 'FrontendForms 3.2.0 or newer');
        $this->assertContains('LazyCron', $info['requires'], 'the scheduled tasks run with LazyCron');
    }

    /** Fields and table are updated once on the next request if the schema is older than the module (missed upgrade) */
    public function testSchemaUpdateIsNeededUntilTheUpdateStepsRan(): void
    {
        $module = new FrontendPrizeDraw();
        $this->assertSame(0, FrontendPrizeDraw::getDefaultConfig()['schemaVersion']);
        $this->assertTrue($module->needsSchemaUpdate(), 'never updated');
        $module->set('schemaVersion', FrontendPrizeDraw::SCHEMA_VERSION - 1);
        $this->assertTrue($module->needsSchemaUpdate(), 'older schema');
        $module->set('schemaVersion', FrontendPrizeDraw::SCHEMA_VERSION);
        $this->assertFalse($module->needsSchemaUpdate(), 'up to date');
        $module->set('schemaVersion', (string)FrontendPrizeDraw::SCHEMA_VERSION);
        $this->assertFalse($module->needsSchemaUpdate(), 'saved config values come back as strings');
    }

    /** The title field of a draw gets its own translatable label, other pages keep theirs */
    public function testTitleLabelOfADraw(): void
    {
        $module = new FrontendPrizeDraw();
        $this->assertSame('Title of the prize draw', $module->getTitleLabel());
        $hook = new \ReflectionMethod(FrontendPrizeDraw::class, 'hookTitleLabel');

        $run = function (string $fieldName, string $templateName) use ($module, $hook): object {
            $event = new \ProcessWire\HookEvent();
            $event->object = (object)['name' => $fieldName];
            $event->args = [new \ProcessWire\Page(['template' => (object)['name' => $templateName]])];
            $event->return = (object)['label' => 'Title'];
            $hook->invoke($module, $event);
            return $event->return;
        };
        $this->assertSame('Title of the prize draw', $run('title', FrontendPrizeDraw::TEMPLATE)->label);
        $this->assertSame('Title', $run('title', 'basic-page')->label, 'other templates');
        $this->assertSame('Title', $run('other_field', FrontendPrizeDraw::TEMPLATE)->label, 'fields of other modules');
    }

    /** Fields of the module show their texts in the language of the user, also when the translations are installed later */
    public function testFieldTextsAreTranslatedAtRuntime(): void
    {
        $module = new FrontendPrizeDraw();
        $hook = new \ReflectionMethod(FrontendPrizeDraw::class, 'hookTitleLabel');
        $event = new \ProcessWire\HookEvent();
        $event->object = (object)['name' => 'fpd_description'];
        $event->args = [new \ProcessWire\Page(['template' => (object)['name' => FrontendPrizeDraw::TEMPLATE]])];
        $event->return = (object)['label' => 'stored label', 'description' => 'stored description', 'notes' => 'stored notes'];
        $hook->invoke($module, $event);
        $this->assertSame('Description', $event->return->label);
        $this->assertSame('Optional text shown above the participation form.', $event->return->description);
        $this->assertSame('stored notes', $event->return->notes, 'no notes defined: the stored notes stay');

        $texts = $module->getFieldTexts();
        $this->assertSame('Add prize', $texts['fpd_prizes']['repeaterAddLabel']);
        $this->assertArrayHasKey(FrontendPrizeDraw::SELECT_FIELD, $texts);
        $this->assertArrayHasKey('fpd_prize_from', $texts, 'fields of the prizes repeater');
    }

    public function testNoDrawForAPageWithoutId(): void
    {
        $this->assertSame(0, (new FrontendPrizeDraw())->getDrawForPage(new \ProcessWire\Page())->id);
    }

    public function testAutomaticDrawAndManagerFields(): void
    {
        $definitions = $this->fieldDefinitions();
        $this->assertSame('FieldtypeCheckbox', $definitions['fpd_auto_draw']['type']);
        $this->assertSame('FieldtypePage', $definitions['fpd_admin']['type']);
        $this->assertSame(\ProcessWire\FieldtypePage::derefAsPageArray, $definitions['fpd_admin']['derefAsPage'], 'several managers');
        $this->assertSame('InputfieldAsmSelect', $definitions['fpd_admin']['inputfield']);
        $this->assertStringStartsWith('template=user, roles=', $definitions['fpd_admin']['findPagesSelector']);
    }

    /** Allowed roles of a prize draw manager: from the configuration, never guest */
    public function testManagerRoles(): void
    {
        $module = new FrontendPrizeDraw();
        $module->set('adminRoles', ['editor', 'guest', '', 'superuser']);
        $this->assertSame(['editor', 'superuser'], $module->getManagerRoles());
        $this->assertSame('template=user, roles=editor|superuser, check_access=0, include=all, sort=name', $module->getManagerSelector());
    }

    /** Nothing configured: every role except guest */
    public function testManagerRolesDefaultToAllRolesExceptGuest(): void
    {
        $roles = [];
        foreach (['guest', 'superuser', 'editor'] as $name) {
            $roles[] = (object)['name' => $name];
        }
        $GLOBALS['fpd_test_fuel']['roles'] = $roles;
        try {
            $module = new FrontendPrizeDraw();
            $this->assertSame(['superuser', 'editor'], $module->getManagerRoles());
            $GLOBALS['fpd_test_fuel']['roles'] = [(object)['name' => 'guest']];
            $this->assertStringContainsString('roles=fpd-no-role', $module->getManagerSelector(), 'only guest: nobody can be chosen');
        } finally {
            unset($GLOBALS['fpd_test_fuel']['roles']);
        }
    }

    public function testIsAutomatic(): void
    {
        $module = new FrontendPrizeDraw();
        $this->assertFalse($module->isAutomatic(new \ProcessWire\Page()), 'manual by default');
        $this->assertTrue($module->isAutomatic(new \ProcessWire\Page(['fpd_auto_draw' => 1])));
    }

    public function testBatchDefaults(): void
    {
        $config = FrontendPrizeDraw::getDefaultConfig();
        $this->assertSame(20, $config['batchSize']);
        $this->assertSame(1, $config['batchInterval']);
        $this->assertSame(10, $config['batchThreshold']);
        $module = new FrontendPrizeDraw();
        $module->set('batchSize', 0);
        $module->set('batchInterval', '0');
        $this->assertSame(1, $module->getBatchSize(), 'at least 1');
        $this->assertSame(1, $module->getBatchInterval(), 'at least 1 minute');
        $module->set('batchSize', '50');
        $this->assertSame(50, $module->getBatchSize(), 'config values come back as strings');
    }

    public function testCronScriptOnlyRunsOnTheCommandLine(): void
    {
        $script = (string)file_get_contents(__DIR__ . '/../../cron.php');
        $this->assertStringContainsString("PHP_SAPI !== 'cli'", $script);
        $this->assertStringContainsString('->runCron()', $script);
    }

    public function testProcessModuleInfo(): void
    {
        $info = ProcessFrontendPrizeDraw::getModuleInfo();
        $this->assertSame(['FrontendPrizeDraw'], $info['requires'], 'uninstalling the main module removes the admin page too');
        $this->assertArrayNotHasKey('permission', $info, 'not a permission: the managers get access to their draws (permissionMethod)');
        $this->assertSame('hasAccess', $info['permissionMethod']);
        $this->assertTrue(method_exists(ProcessFrontendPrizeDraw::class, 'hasAccess'));
        $this->assertArrayHasKey(ProcessFrontendPrizeDraw::PERMISSION, $info['permissions']);
        $this->assertSame('setup', $info['page']['parent']);
        $this->assertSame('prize-draws', $info['page']['name']);
    }

    /** Both modules are one package: the version must be the same in both */
    public function testBothModulesHaveTheSameVersion(): void
    {
        $this->assertSame(FrontendPrizeDraw::getModuleInfo()['version'], ProcessFrontendPrizeDraw::getModuleInfo()['version']);
    }

    // ------------------------------------------------------------------ fields

    public function testAllFieldsHaveThePrefixATypeAndALabel(): void
    {
        foreach ($this->fieldDefinitions() as $name => $settings) {
            $this->assertStringStartsWith('fpd_', $name);
            $this->assertStringStartsWith('Fieldtype', $settings['type'] ?? '', $name);
            $this->assertNotEmpty($settings['label'] ?? '', $name);
        }
    }

    /** The number of winners results from the prizes: there is no field for it any more */
    public function testNoFieldForTheNumberOfWinners(): void
    {
        $definitions = $this->fieldDefinitions();
        $this->assertArrayNotHasKey('fpd_winners', $definitions);
        $this->assertContains('fpd_winners', FrontendPrizeDraw::OBSOLETE_FIELDS, 'removed on upgrade');
        $names = array_keys($definitions);
        $this->assertSame(['fpd_end', 'fpd_auto_draw', 'fpd_admin', 'fpd_report_off', 'fpd_report_days', 'fpd_prizes'], array_slice($names, array_search('fpd_end', $names, true), 6), 'mode, prize draw managers and their statistics email follow the period, then the prizes');
    }

    public function testDescriptionIsACKEditorField(): void
    {
        $definition = $this->fieldDefinitions()['fpd_description'];
        $this->assertSame('InputfieldCKEditor', $definition['inputfieldClass']);
        $this->assertSame(\ProcessWire\FieldtypeTextarea::contentTypeHTML, $definition['contentType']);
    }

    public function testPrizesAreARepeater(): void
    {
        $definition = $this->fieldDefinitions()['fpd_prizes'];
        $this->assertSame('FieldtypeRepeater', $definition['type']);
        $this->assertStringContainsString('FieldtypeRepeater', implode(',', FrontendPrizeDraw::getModuleInfo()['requires']));
    }

    /** Fields of one prize: place from, place to, image, description, no shipping (in this order) */
    public function testPrizeFields(): void
    {
        $definitions = (new \ReflectionMethod(FrontendPrizeDraw::class, 'getPrizeFieldDefinitions'))->invoke(new FrontendPrizeDraw());
        $this->assertSame(['fpd_prize_from', 'fpd_prize_to', 'fpd_prize_image', 'fpd_prize_title', 'fpd_prize_description', 'fpd_prize_value', 'fpd_prize_noshipping', 'fpd_prize_bypartner', 'fpd_prize_partner_ref'], array_keys($definitions));
        $this->assertSame('FieldtypeInteger', $definitions['fpd_prize_value']['type'], 'whole euros');
        $this->assertSame(1, $definitions['fpd_prize_title']['required'], 'the title is required');
        $this->assertArrayNotHasKey('required', $definitions['fpd_prize_description'], 'the description is optional');
        $this->assertSame(1, $definitions['fpd_prize_value']['required']);
        $this->assertSame(1, $definitions['fpd_prize_value']['min']);
        $this->assertSame('FieldtypeCheckbox', $definitions['fpd_prize_noshipping']['type'], 'unchecked by default: existing prizes are sent by post');

        $this->assertSame('FieldtypeInteger', $definitions['fpd_prize_from']['type']);
        $this->assertSame(1, $definitions['fpd_prize_from']['required']);
        $this->assertSame(1, $definitions['fpd_prize_from']['min']);
        $this->assertSame('FieldtypeInteger', $definitions['fpd_prize_to']['type']);
        $this->assertArrayNotHasKey('required', $definitions['fpd_prize_to'], '"to" is optional');

        $this->assertSame('FieldtypeImage', $definitions['fpd_prize_image']['type']);
        $this->assertSame(1, $definitions['fpd_prize_image']['maxFiles']);

        $this->assertSame('InputfieldCKEditor', $definitions['fpd_prize_description']['inputfieldClass']);
        $this->assertSame(\ProcessWire\FieldtypeTextarea::contentTypeHTML, $definitions['fpd_prize_description']['contentType']);
    }

    public function testRequiredFields(): void
    {
        $definitions = $this->fieldDefinitions();
        foreach (['fpd_start', 'fpd_end', 'fpd_prizes'] as $name) {
            $this->assertSame(1, $definitions[$name]['required'] ?? 0, $name);
        }
    }

    /** The statistics are written by the module only, editors cannot change them */
    public function testStatisticFieldsAreLocked(): void
    {
        $definitions = $this->fieldDefinitions();
        foreach (['fpd_drawn_at', 'fpd_participants_total', 'fpd_deleted_at'] as $name) {
            $this->assertSame(Inputfield::collapsedNoLocked, $definitions[$name]['collapsed'], $name);
        }
    }

    // ------------------------------------------------------------------ prize question and configuration

    public function testQuestionFields(): void
    {
        $definitions = $this->fieldDefinitions();
        $names = array_keys($definitions);
        $position = array_search('fpd_question', $names, true);
        $this->assertSame(['fpd_question', 'fpd_answer_free', 'fpd_answer_options', 'fpd_correct_answers'], array_slice($names, $position, 4));

        $this->assertSame('FieldtypeCheckbox', $definitions['fpd_answer_free']['type']);
        $this->assertStringContainsString('fpd_answer_free=0', $definitions['fpd_answer_options']['showIf'], 'options only for choice questions');
        $this->assertStringContainsString('fpd_answer_free=1', $definitions['fpd_correct_answers']['showIf'], 'correct answers only for free text');

        // optional hint below the question: editor field, only with a question, one text per language
        $this->assertSame('fpd_question_hint', $names[$position + 4], 'after the answers');
        $this->assertSame('InputfieldCKEditor', $definitions['fpd_question_hint']['inputfieldClass']);
        $this->assertSame("fpd_question!=''", $definitions['fpd_question_hint']['showIf']);
        $this->assertEmpty($definitions['fpd_question_hint']['required'] ?? 0, 'optional');
        $this->assertContains('fpd_question_hint', FrontendPrizeDraw::LANGUAGE_FIELDS);
        $this->assertContains('fpd_question_hint', FrontendPrizeDraw::EDITOR_GROUPS['fpd_group_question']);
    }

    public function testDefaultConfiguration(): void
    {
        $module = new FrontendPrizeDraw();
        $this->assertSame('inherit', $module->get('emailTemplate'), 'the email template of FrontendForms is used');
        $this->assertSame('inherit', $module->get('emailAutoLink'), 'addresses are linked as set in FrontendForms');
        $this->assertSame('', $module->get('senderEmail'));
        $this->assertSame('', $module->get('returnEmail'), 'no address for returns by default');
    }

    /** Preview images of the email templates with the image picker of FrontendForms */
    public function testEmailTemplatePickerScript(): void
    {
        $js = (string)file_get_contents(__DIR__ . '/../../assets/admin/email-template-picker.js');
        $this->assertStringContainsString("select.ff-imagepicker", $js);
        $this->assertStringContainsString('imagepicker({show_label: true})', $js, 'same options as FrontendForms');
        $module = (string)file_get_contents(__DIR__ . '/../../FrontendPrizeDraw.module');
        $this->assertStringContainsString("addClass('ff-imagepicker')", $module);
    }

    /** Heading of a prize in the page editor instead of "#1: 1 – 1" */
    public function testPrizeLabel(): void
    {
        $module = new FrontendPrizeDraw();
        $this->assertSame('1. prize', $module->getPrizeLabel(1, null));
        $this->assertSame('2. prize', $module->getPrizeLabel(2, 2));
        $this->assertSame('4.–10. prize', $module->getPrizeLabel(4, 10));
        $this->assertSame('3. prize', $module->getPrizeLabel(3, 1), '"to" lower than "from"');
        $this->assertSame('New prize', $module->getPrizeLabel(null, null));
    }

    /** The personal data is deleted automatically 30 days after the end by default (GDPR); 0 switches it off */
    public function testTheSalutationIsAskedByDefault(): void
    {
        $this->assertSame(1, FrontendPrizeDraw::getDefaultConfig()['askGender']);
        $module = new FrontendPrizeDraw();
        $this->assertTrue($module->asksGender());
        $module->set('askGender', '');
        $this->assertFalse($module->asksGender());
    }

    /** The button "Prize sent" can be switched on in the module configuration; off by default */
    public function testMarkingPrizesAsSentIsOptional(): void
    {
        $this->assertSame(0, FrontendPrizeDraw::getDefaultConfig()['trackShipping']);
        $module = new FrontendPrizeDraw();
        $this->assertFalse($module->tracksShipping(), 'off by default');
        $module->set('trackShipping', '1');
        $this->assertTrue($module->tracksShipping(), 'checked checkbox of the configuration');
        $module->set('trackShipping', '');
        $this->assertFalse($module->tracksShipping(), 'unchecked checkbox of the configuration');
    }

    /** Prizes never marked as sent: the data is deleted anyway, 30 days later by default */
    public function testDeleteAnywayAfter30DaysByDefault(): void
    {
        $this->assertSame(30, FrontendPrizeDraw::getDefaultConfig()['deleteUnsentAfterDays']);
        $module = new FrontendPrizeDraw();
        $this->assertSame(30, $module->getDeleteUnsentAfterDays());
        $module->set('deleteUnsentAfterDays', '0');
        $this->assertSame(0, $module->getDeleteUnsentAfterDays(), '0 = wait');
        $module->set('deleteUnsentAfterDays', '-1');
        $this->assertSame(0, $module->getDeleteUnsentAfterDays());
        $this->assertSame(7, FrontendPrizeDraw::SHIPPING_REMINDER_DAYS);
    }

    public function testAutomaticDeletionAfter30DaysByDefault(): void
    {
        $module = new FrontendPrizeDraw();
        $this->assertSame(30, FrontendPrizeDraw::DEFAULT_DELETE_DAYS);
        $this->assertSame(30, $module->getDeleteAfterDays(), 'on by default');
        $module->set('deleteAfterDays', '0');
        $this->assertSame(0, $module->getDeleteAfterDays(), '0 = off');
        $module->set('deleteAfterDays', '30');
        $this->assertSame(30, $module->getDeleteAfterDays());
        $module->set('deleteAfterDays', '-5');
        $this->assertSame(0, $module->getDeleteAfterDays());
        $this->assertStringContainsString("\$result['deletions']", (string)file_get_contents(__DIR__ . '/../../cron.php'));
        $this->assertStringContainsString("\$result['reminders']", (string)file_get_contents(__DIR__ . '/../../cron.php'));
        $this->assertSame(24, FrontendPrizeDraw::getDefaultConfig()['reminderAfterHours'], 'reminder after 24 hours by default');
        $this->assertSame(24, FrontendPrizeDraw::getDefaultConfig()['drawReminderAfterHours'], 'managers are reminded to draw the winners 24 hours after the end');
        $this->assertSame(3, FrontendPrizeDraw::getDefaultConfig()['escalateAfterDays'], 'nobody draws: the superusers are informed after 3 days');
        $this->assertSame(7, FrontendPrizeDraw::getDefaultConfig()['fallbackDrawAfterDays'], 'nobody draws: the module draws after 7 days');
    }

    /** The field to choose a draw is added to templates by the developer: no template setting in the configuration */
    public function testNoTemplateSettingForTheSelectField(): void
    {
        $this->assertArrayNotHasKey('selectTemplates', FrontendPrizeDraw::getDefaultConfig());
        $this->assertFalse(method_exists(FrontendPrizeDraw::class, 'getSelectTemplates'));
    }

    public function testWeekdaysOfTheStatisticsEmail(): void
    {
        $module = new FrontendPrizeDraw();
        $this->assertSame([5], $module->getReportDays(new \ProcessWire\Page()), 'Friday if none is chosen');
        $this->assertSame([5], $module->getReportDays(new \ProcessWire\Page(['fpd_report_days' => []])));
        $days = fn(array $values) => new \ProcessWire\Page(['fpd_report_days' => array_map(fn($value) => (object)['value' => (string)$value], $values)]);
        $this->assertSame([1, 3, 7], $module->getReportDays($days([7, 1, 3])), 'sorted, 1 = Monday, 7 = Sunday');
        $this->assertSame(range(1, 7), $module->getReportDays($days(range(1, 7))), 'all days = daily');
        $this->assertSame([2], $module->getReportDays($days([2, 0, 9])), 'only real weekdays');
        $this->assertSame(range(1, 7), array_keys($module->getWeekdayNames()));

        $field = (new \ReflectionMethod(FrontendPrizeDraw::class, 'getFieldDefinitions'))->invoke($module)['fpd_report_days'];
        $this->assertSame('FieldtypeOptions', $field['type']);
        $this->assertSame('InputfieldCheckboxes', $field['inputfieldClass']);
        $this->assertSame('fpd_report_off=0', $field['showIf'], 'the weekdays are hidden when the email is switched off');
    }

    public function testStatisticsEmailCanBeSwitchedOff(): void
    {
        $module = new FrontendPrizeDraw();
        $this->assertTrue($module->sendsReports(new \ProcessWire\Page()), 'on by default');
        $off = new \ProcessWire\Page(['fpd_report_off' => 1, 'fpd_report_days' => [(object)['value' => '1']]]);
        $this->assertFalse($module->sendsReports($off));
        $this->assertSame([], $module->getReportDays($off), 'no weekday, also not the default Friday');
        $field = (new \ReflectionMethod(FrontendPrizeDraw::class, 'getFieldDefinitions'))->invoke($module)['fpd_report_off'];
        $this->assertSame('FieldtypeCheckbox', $field['type']);
        $this->assertArrayHasKey('fpd_report_off', FrontendPrizeDraw::FIELD_LOOK);
    }

    public function testCancelledDraw(): void
    {
        $module = new FrontendPrizeDraw();
        $this->assertFalse($module->isCancelled(new \ProcessWire\Page()));
        $this->assertTrue($module->isCancelled(new \ProcessWire\Page(['fpd_cancelled_at' => 1_800_000_000])));
        $definitions = (new \ReflectionMethod(FrontendPrizeDraw::class, 'getFieldDefinitions'))->invoke($module);
        $this->assertSame('InputfieldCKEditor', $definitions['fpd_cancel_reason']['inputfieldClass'], 'the reason is entered with CKEditor');
        $this->assertSame('FieldtypeDatetime', $definitions['fpd_cancelled_at']['type']);
    }

    public function testDeadlinesWhenNobodyDraws(): void
    {
        $module = new FrontendPrizeDraw();
        $end = 1_800_000_000;
        $draw = new \ProcessWire\Page(['fpd_end' => $end]);
        $module->set('escalationSince', 0);
        $this->assertSame($end + 3 * 86400, $module->getEscalationTime($draw), 'superusers: 3 days after the end');
        $this->assertSame($end + 7 * 86400, $module->getFallbackDrawTime($draw), 'draw by the module: 7 days after the end');
        $module->set('escalationSince', $end + 86400);
        $this->assertSame($end + 8 * 86400, $module->getFallbackDrawTime($draw), 'ended before the update: counted from the installation');
        $this->assertSame(0, $module->getFallbackDrawTime(new \ProcessWire\Page(['fpd_end' => $end, 'fpd_drawn_at' => $end + 60])), 'drawn');
        $this->assertSame(0, $module->getFallbackDrawTime(new \ProcessWire\Page(['fpd_end' => $end, 'fpd_cancelled_at' => $end + 60])), 'cancelled');
        $this->assertSame(0, $module->getEscalationTime(new \ProcessWire\Page(['fpd_end' => $end, 'fpd_deleted_at' => $end + 60])), 'deleted');
        $this->assertSame(0, $module->getFallbackDrawTime(new \ProcessWire\Page()), 'no end');
        $module->set('escalateAfterDays', 0);
        $module->set('fallbackDrawAfterDays', '0');
        $this->assertSame(0, $module->getEscalationTime($draw), '0 = off');
        $this->assertSame(0, $module->getFallbackDrawTime($draw), '0 = off');
    }

    public function testDaysToConfirmThePrize(): void
    {
        $module = new FrontendPrizeDraw();
        $this->assertSame(14, $module->getClaimDays(new \ProcessWire\Page()), 'empty: 14 days');
        $this->assertSame(14, $module->getClaimDays(new \ProcessWire\Page(['fpd_claim_days' => ''])));
        $this->assertSame(0, $module->getClaimDays(new \ProcessWire\Page(['fpd_claim_days' => 0])), '0 = no confirmation');
        $this->assertSame(21, $module->getClaimDays(new \ProcessWire\Page(['fpd_claim_days' => '21'])));
        $definitions = (new \ReflectionMethod(FrontendPrizeDraw::class, 'getFieldDefinitions'))->invoke($module);
        $names = array_keys($definitions);
        $this->assertSame('fpd_claim_days', $names[array_search('fpd_mail_winner_body', $names, true) + 1], 'after the text of the winner email');
        $this->assertSame(1, $definitions['fpd_claim_days']['zeroNotEmpty'], '0 is kept (no confirmation), empty means the default');
        $this->assertSame(14, $definitions['fpd_claim_days']['defaultValue'], '14 is preset in the field');
        $this->assertStringNotContainsString('Empty: 14 days', $definitions['fpd_claim_days']['description'], 'no hint any more, the field shows 14');
        $this->assertStringContainsString('{claimlink}', $module->getClaimMailText());
        $this->assertStringContainsString('{claimdeadline}', $module->getClaimMailText());
        $this->assertSame("Max Muster\nMain Street 1\n1010 Vienna", $module->formatAddress(['firstname' => 'Max', 'lastname' => 'Muster', 'street' => 'Main Street 1', 'zip' => '1010', 'city' => 'Vienna', 'country' => '']));
    }

    /** Texts and placeholders of the links to withdraw the participation and to decline the prize */
    public function testWithdrawAndDeclineTexts(): void
    {
        $module = new FrontendPrizeDraw();
        $this->assertStringContainsString('{withdrawlink}', $module->getWithdrawMailText());
        $this->assertStringContainsString('{declinelink}', $module->getDeclineMailText());
        $definitions = $this->fieldDefinitions();
        $this->assertStringContainsString('{declinelink}', $definitions['fpd_mail_winner_body']['notes']);
        $this->assertStringContainsString('{withdrawlink}', $definitions['fpd_mail_loser_body']['notes']);
        $this->assertSame('fpd_withdraw', FrontendPrizeDraw::WITHDRAW_PARAM);
        $this->assertNotSame(FrontendPrizeDraw::CLAIM_PARAM, FrontendPrizeDraw::WITHDRAW_PARAM);
    }

    /** Only a winner whose prize has not been sent declines a prize (then it is drawn again) */
    public function testWhoDeclinesAPrize(): void
    {
        $module = new FrontendPrizeDraw();
        $this->assertTrue($module->declines(['is_winner' => 1, 'shipped_at' => null]));
        $this->assertTrue($module->declines(['is_winner' => '1', 'shipped_at' => '']));
        $this->assertFalse($module->declines(['is_winner' => 1, 'shipped_at' => '2026-12-15 10:00:00']), 'prize already sent');
        $this->assertFalse($module->declines(['is_winner' => 0, 'shipped_at' => null]), 'no winner');
        $this->assertTrue($module->acceptedPrize(['is_winner' => 1, 'claimed_at' => '2026-12-15 10:00:00', 'shipped_at' => null]));
        $this->assertFalse($module->acceptedPrize(['is_winner' => 1, 'claimed_at' => null, 'shipped_at' => null]), 'not confirmed yet: can be declined');
        $this->assertFalse($module->acceptedPrize(['is_winner' => 1, 'claimed_at' => '2026-12-15 10:00:00', 'shipped_at' => '2026-12-16 10:00:00']), 'sent: the participation can be withdrawn');
    }

    /** The winner email to a participant who moves up gets a paragraph after the greeting */
    public function testParagraphAfterTheGreeting(): void
    {
        $module = new FrontendPrizeDraw();
        $this->assertSame("Hello Max,\n\nNEW\n\nYou have won.\n\nBye", $module->insertAfterGreeting("Hello Max,\n\nYou have won.\n\nBye", 'NEW'));
        $this->assertSame("Hello Max,\n\nNEW\n\nYou have won.", $module->insertAfterGreeting("Hello Max,\r\n\r\nYou have won.", 'NEW'), 'Windows line breaks');
        $this->assertSame("NEW\n\nYou have won.", $module->insertAfterGreeting('You have won.', 'NEW'), 'one paragraph only: at the beginning');
        $this->assertSame("Hallo Max,\n\ndu bist nachgerückt.\n\nHerzlichen Glückwunsch!", $module->insertAfterGreeting("Hallo Max,\n\nherzlichen Glückwunsch!", 'du bist nachgerückt.'),
            'the old text after the new paragraph with a capital letter, the new paragraph unchanged');
    }

    /** Every field of a draw belongs to exactly one group of the page editor */
    public function testGroupsOfThePageEditor(): void
    {
        $module = new FrontendPrizeDraw();
        $definitions = (new \ReflectionMethod(FrontendPrizeDraw::class, 'getFieldDefinitions'))->invoke($module);
        $fields = array_values(array_diff(array_keys($definitions), [FrontendPrizeDraw::SELECT_FIELD]));
        $grouped = array_merge(...array_values(FrontendPrizeDraw::EDITOR_GROUPS));
        $this->assertSame(count($grouped), count(array_unique($grouped)), 'no field in two groups');
        foreach ($fields as $name) {
            $this->assertContains($name, $grouped, $name . ' has a group');
        }
        $this->assertContains('title', FrontendPrizeDraw::EDITOR_GROUPS['fpd_group_draw']);
        $this->assertContains('fpd_testmails_box', FrontendPrizeDraw::EDITOR_GROUPS['fpd_group_mails'], 'the test emails with the texts');
        $groups = $module->getEditorGroups();
        $this->assertSame(array_keys(FrontendPrizeDraw::EDITOR_GROUPS), array_keys($groups), 'label, icon and color for every group');
        $this->assertFalse($groups['fpd_group_mails'][3], 'email texts on their own tab');
        $this->assertSame(array_keys(FrontendPrizeDraw::EDITOR_GROUPS), array_keys(FrontendPrizeDraw::EDITOR_GROUP_TABS), 'a tab for every group');
        $this->assertSame([], array_diff(FrontendPrizeDraw::EDITOR_GROUP_TABS, array_keys($module->getEditorTabs())), 'only known tabs');
        foreach (FrontendPrizeDraw::EDITOR_MORE_FIELDS as $group => $names) {
            $this->assertSame([], array_diff($names, FrontendPrizeDraw::EDITOR_GROUPS[$group]), 'more settings of ' . $group . ' belong to the group');
        }
        $this->assertTrue($groups['fpd_group_status'][3], 'status collapsed');
        $this->assertFalse($groups['fpd_group_draw'][3]);
    }

    /** Emails in the language of the participant: the language is switched for the email and restored afterwards */
    public function testInTheLanguageOfTheParticipant(): void
    {
        $default = (object)['id' => 1010, 'default' => true];
        $german = (object)['id' => 1017, 'default' => false];
        $languages = new class ([$default, $german]) {
            public function __construct(private array $list) {}
            public function get(int $id) { foreach ($this->list as $l) { if ($l->id === $id) { return $l; } } return null; }
            public function getDefault() { return $this->list[0]; }
        };
        $user = new \stdClass();
        $user->language = $default;
        $GLOBALS['fpd_test_fuel'] = ['languages' => $languages, 'user' => $user];
        try {
            $module = new FrontendPrizeDraw();
            $this->assertSame(1017, $module->inLanguage(1017, fn() => $user->language->id), 'switched for the callback');
            $this->assertSame($default, $user->language, 'restored');
            $this->assertSame(1010, $module->inLanguage(0, fn() => $user->language->id), '0: default language');
            $this->assertSame(1010, $module->inLanguage(9999, fn() => $user->language->id), 'deleted language: default language');
            try {
                $module->inLanguage(1017, function () { throw new \RuntimeException('mail error'); });
            } catch (\RuntimeException) {
            }
            $this->assertSame($default, $user->language, 'restored after an error');
            $user->language = $german;
            $this->assertSame(1010, $module->inLanguage(0, fn() => $user->language->id), 'German visitor, participant in the default language');
            $this->assertSame($german, $user->language);
            $this->assertSame(1017, $module->participantLanguage(['language_id' => '1017']));
            $this->assertSame(0, $module->participantLanguage(['language_id' => null]), 'entries of older versions: default language');
        } finally {
            unset($GLOBALS['fpd_test_fuel']);
        }
        $this->assertSame(0, (new FrontendPrizeDraw())->participantLanguage([]), 'test emails: the language of the user (here none)');
        $this->assertSame('ok', (new FrontendPrizeDraw())->inLanguage(1017, fn() => 'ok'), 'without language support: as it is');
    }

    public function testMultiLanguageFieldsOfTheEmails(): void
    {
        $this->assertSame('FieldtypeTextLanguage', FrontendPrizeDraw::textFieldtype('FieldtypeText', true));
        $this->assertSame('FieldtypeTextareaLanguage', FrontendPrizeDraw::textFieldtype('FieldtypeTextarea', true));
        $this->assertSame('FieldtypeTextarea', FrontendPrizeDraw::textFieldtype('FieldtypeTextareaLanguage', false));
        $this->assertTrue(FrontendPrizeDraw::sameFieldtypeBesidesLanguage('FieldtypeTextLanguage', 'FieldtypeText'), 'converted, never deleted');
        $this->assertFalse(FrontendPrizeDraw::sameFieldtypeBesidesLanguage('FieldtypeText', 'FieldtypeTextarea'));
        $module = new FrontendPrizeDraw();
        $definitions = (new \ReflectionMethod(FrontendPrizeDraw::class, 'getFieldDefinitions'))->invoke($module)
            + (new \ReflectionMethod(FrontendPrizeDraw::class, 'getPrizeFieldDefinitions'))->invoke($module);
        foreach (FrontendPrizeDraw::LANGUAGE_FIELDS as $name) {
            $this->assertArrayHasKey($name, $definitions);
            $this->assertMatchesRegularExpression('/^Fieldtype(Text|Textarea)$/', $definitions[$name]['type'], $name . ': without language support a normal field');
        }
        $this->assertNotContains('fpd_cancel_reason', FrontendPrizeDraw::LANGUAGE_FIELDS, 'the reason is entered once on the management page');
        foreach (['fpd_description', 'fpd_organizer', 'fpd_question', 'fpd_answer_options', 'fpd_correct_answers', 'fpd_extra_fields', 'fpd_prize_title', 'fpd_prize_description'] as $name) {
            $this->assertContains($name, FrontendPrizeDraw::LANGUAGE_FIELDS, $name . ' per language');
        }
        $this->assertCount(13, FrontendPrizeDraw::LANGUAGE_FIELDS, '+ hint of the question, subject and text of the winner and the "not won" email');
        $this->assertSame('InputfieldCKEditor', $definitions['fpd_prize_description']['inputfieldClass'], 'the editor of the prizes stays');
        $this->assertNotEmpty($definitions['fpd_answer_options']['notes'], 'hint: same answers in every language');
    }

    public function testPrizeQuestionIsCheckedInEveryLanguage(): void
    {
        $module = new FrontendPrizeDraw();
        $page = new \ProcessWire\Page(['fpd_question' => 'Capital?', 'fpd_answer_free' => 0, 'fpd_answer_options' => "Graz\nWien", 'fpd_correct_answers' => '']);
        $this->assertSame(['fpd_answer_options' => ['Please mark the correct answer with a * at the beginning of the line.']], $module->checkQuestionInAllLanguages($page), 'without languages: the default check');
        $page = new \ProcessWire\Page(['fpd_question' => 'Capital?', 'fpd_answer_free' => 0, 'fpd_answer_options' => "Graz\n*Wien", 'fpd_correct_answers' => '']);
        $this->assertSame([], $module->checkQuestionInAllLanguages($page));
    }

    public function testHintIfTheTitleHasOnlyOneLanguage(): void
    {
        $this->assertTrue(FrontendPrizeDraw::titleNeedsLanguages('FieldtypePageTitle', 2, true));
        $this->assertFalse(FrontendPrizeDraw::titleNeedsLanguages('FieldtypePageTitleLanguage', 2, true), 'already per language');
        $this->assertFalse(FrontendPrizeDraw::titleNeedsLanguages('FieldtypePageTitle', 1, true), 'one language');
        $this->assertFalse(FrontendPrizeDraw::titleNeedsLanguages('FieldtypePageTitle', 2, false), 'no language support for fields');
    }

    /** Texts of all emails to participants in the module configuration: own text, otherwise the text of the module */
    public function testTextsOfTheEmailsInTheModuleConfiguration(): void
    {
        $GLOBALS['fpd_test_fuel'] = ['sanitizer' => new class {
            public function email(string $email): string { return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : ''; }
        }];
        try {
            $this->checkTextsOfTheEmails();
        } finally {
            unset($GLOBALS['fpd_test_fuel']);
        }
    }

    private function checkTextsOfTheEmails(): void
    {
        $module = new FrontendPrizeDraw();
        $mails = $module->getMailDefinitions();
        $this->assertSame(['optin', 'reminder', 'winner', 'runnerup', 'loser', 'claimed', 'shipped', 'claimreminder', 'cancel'], array_keys($mails));
        foreach ($mails as $key => $mail) {
            $this->assertArrayHasKey('subject', $mail['parts'], $key);
            foreach ($mail['parts'] as $part => [$label, $default]) {
                $this->assertNotSame('', trim($default), "$key/$part has a text of the module");
                preg_match_all('/\{[a-z]+\}/', $default, $used);
                foreach (array_diff($used[0], ['{claimlink}', '{claimdeadline}', '{declinelink}', '{withdrawlink}']) as $placeholder) {
                    $this->assertStringContainsString($placeholder, $mail['placeholders'], "$key/$part: $placeholder is listed");
                }
            }
        }
        $this->assertSame('mailClaimreminderLastsubject', FrontendPrizeDraw::mailConfigName('claimreminder', 'lastsubject'));
        $this->assertSame('Congratulations! You have won in "{title}"', $module->getMailText('winner', 'subject'), 'empty: the text of the module');
        $module->set('mailWinnerSubject', '  Own {title}  ');
        $this->assertSame('Own {title}', $module->getMailText('winner', 'subject'), 'own text of the configuration');
        $this->assertStringContainsString('{winnerslink}', $module->getMailText('loser', 'body'));
        $this->assertStringNotContainsString('{winnerslink}', $module->getMailText('loser', 'bodynopage'), 'without a page: no link to the winners');
        $this->assertStringContainsString('please write to us before the prize is sent: {contactemail}', $module->getMailText('claimed', 'body'), 'always with the contact address');

        $method = new \ReflectionMethod(FrontendPrizeDraw::class, 'withClaimTexts');
        $own = $method->invoke($module, 'Hello {firstname}');
        $this->assertStringContainsString('{claimlink}', $own, 'the link to confirm is added to an own text');
        $this->assertStringContainsString('{declinelink}', $own, 'the link to decline too');
        $this->assertSame(1, substr_count($method->invoke($module, $module->getMailText('claimreminder', 'body')), '{claimlink}'), 'not twice');

        // prizes without shipping (course, voucher code): own texts without the postal address
        foreach (['claimed', 'claimreminder'] as $key) {
            $this->assertStringNotContainsString('{address}', $module->getMailText($key, 'bodynoshipping'), $key);
            $this->assertStringNotContainsString('postal address', $module->getMailText($key, 'bodynoshipping'), $key);
        }
        $this->assertStringContainsString('{address}', $module->getMailText('claimed', 'body'));
        $this->assertStringContainsString('postal address', $module->getMailText('claimreminder', 'body'));
        $this->assertStringContainsString('{phone}', $module->getMailText('claimed', 'bodynoshipping'), 'the phone number for questions');
        $this->assertSame('mailClaimedBodynoshipping', FrontendPrizeDraw::mailConfigName('claimed', 'bodynoshipping'));
        $this->assertStringContainsString('postal address', $module->getClaimMailText());
        $this->assertStringNotContainsString('postal address', $module->getClaimMailText(false));
        $this->assertStringContainsString('phone number', $module->getClaimMailText(false));
        $this->assertStringContainsString('phone number for questions', $method->invoke($module, 'Hello {firstname}', false), 'added to an own text');
    }

    /** All email texts are set in the module configuration; a draw can only change the winner and the "not won" email */
    public function testOnlyTheWinnerAndNotWonEmailsHaveTextsPerDraw(): void
    {
        $GLOBALS['fpd_test_fuel'] = ['sanitizer' => new class {
            public function email(string $email): string { return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : ''; }
        }];
        try {
            $this->checkDrawMailFields();
        } finally {
            unset($GLOBALS['fpd_test_fuel']);
        }
    }

    private function checkDrawMailFields(): void
    {
        $module = new FrontendPrizeDraw();
        $definitions = $this->fieldDefinitions();
        $mails = $module->getMailDefinitions();
        $this->assertSame(['winner', 'loser'], array_keys(FrontendPrizeDraw::DRAW_MAIL_FIELDS));
        $this->assertSame(array_keys(FrontendPrizeDraw::DRAW_MAIL_FIELDS), array_keys($module->getDrawMailHints()), 'every email per draw says why');
        $this->assertStringContainsString('sponsor', $module->getDrawMailHints()['winner']);
        $this->assertStringContainsString('next prize draw', $module->getDrawMailHints()['loser']);
        $grouped = FrontendPrizeDraw::EDITOR_GROUPS['fpd_group_mails'];
        foreach (FrontendPrizeDraw::DRAW_MAIL_FIELDS as $key => $parts) {
            $this->assertSame(['subject', 'body'], array_keys($parts), $key);
            foreach ($parts as $part => $name) {
                $this->assertSame("fpd_mail_{$key}_{$part}", $name);
                $this->assertArrayHasKey($part, $mails[$key]['parts'], "$key/$part is a text of the configuration");
                $this->assertArrayHasKey($name, $definitions, "$name is a field of the template");
                $this->assertContains($name, FrontendPrizeDraw::LANGUAGE_FIELDS, "$name has one value per language");
                $this->assertContains($name, $grouped, "$name is in the group of the emails");
            }
        }
        foreach (['optin', 'reminder', 'runnerup', 'claimreminder', 'claimed', 'cancel'] as $key) {
            foreach (array_keys(array_filter($mails[$key]['parts'], fn($part) => $part[0] !== null)) as $part) {
                $name = "fpd_mail_{$key}_{$part}";
                $this->assertArrayNotHasKey($name, $definitions, "$name: only in the module configuration");
                if ($part === 'bodynoshipping') {
                    continue; // newer text, never a field of the draw
                }
                $this->assertContains($name, FrontendPrizeDraw::OBSOLETE_FIELDS, "$name is removed on upgrade");
                $this->assertNotContains($name, FrontendPrizeDraw::LANGUAGE_FIELDS);
            }
        }

        $this->assertSame('Reminder: please confirm your participation in "{title}"', $module->getDrawMailText(new \ProcessWire\Page(), 'reminder', 'subject'), 'no own text: the text of the module');
        $module->set('mailCancelSubject', 'Config {title}');
        $this->assertSame('Config {title}', $module->getDrawMailText(new \ProcessWire\Page(['fpd_mail_cancel_subject' => 'Old draw {title}']), 'cancel', 'subject'), 'a value of an old field is ignored');
        $module->set('mailWinnerSubject', 'Config won {title}');
        $this->assertSame('Config won {title}', $module->getDrawMailText(new \ProcessWire\Page(), 'winner', 'subject'), 'the configuration');
        $this->assertSame('Draw {title}', $module->getDrawMailText(new \ProcessWire\Page(['fpd_mail_winner_subject' => ' Draw {title} ']), 'winner', 'subject'), 'the text of the draw comes first');
        $this->assertSame('Config won {title}', $module->getDrawMailText(new \ProcessWire\Page(['fpd_mail_winner_subject' => '   ']), 'winner', 'subject'), 'blank: the configuration');
    }

    /** Message to the participants: subject and text per language, the default language as fallback */
    public function testMessageToTheParticipants(): void
    {
        $message = ['subject' => [0 => 'Hello', 1234 => 'Hallo'], 'body' => [0 => '<p>Text</p>']];
        $this->assertSame('Hallo', FrontendPrizeDraw::messageText($message, 'subject', 1234));
        $this->assertSame('Hello', FrontendPrizeDraw::messageText($message, 'subject', 1017), 'empty language: the default language');
        $this->assertSame('<p>Text</p>', FrontendPrizeDraw::messageText($message, 'body', 1234));
        $this->assertSame('', FrontendPrizeDraw::messageText([], 'body', 0));

        $GLOBALS['fpd_test_fuel'] = ['sanitizer' => new class {
            public function purify(string $html): string { return preg_replace('#<script.*?</script>#s', '', $html); }
        }];
        try {
            $clean = (new FrontendPrizeDraw())->normalizeMessage([
                'subject' => [0 => "  <b>Technical</b>\n problem  ", 1234 => '   '],
                'body' => [0 => '<p>Sorry</p><script>alert(1)</script>', 1234 => '<p>&nbsp;</p>'],
                'group' => 'winners',
            ]);
            $this->assertSame(['subject' => [0 => 'Technical problem'], 'body' => [0 => '<p>Sorry</p>'], 'group' => 'winners'], $clean,
                'tags out of the subject, the text purified, empty languages removed');
            $this->assertSame('confirmed', (new FrontendPrizeDraw())->normalizeMessage(['group' => 'everybody'])['group'], 'unknown group: the confirmed participants');
            $long = (new FrontendPrizeDraw())->normalizeMessage(['subject' => [str_repeat('a', 300)]]);
            $this->assertSame(250, mb_strlen($long['subject'][0]));
        } finally {
            unset($GLOBALS['fpd_test_fuel']);
        }
    }
}
