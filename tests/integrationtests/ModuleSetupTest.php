<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use FrontendPrizeDraw\ParticipantRepository;
use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\ProcessFrontendPrizeDraw;

/**
 * What the installation created: admin page, permission, template, fields, participants table.
 * Changes nothing.
 */
final class ModuleSetupTest extends TestCase
{
    use SeedsDraw;

    public function testBothModulesAreInstalled(): void
    {
        $this->assertTrue($this->api('modules')->isInstalled('FrontendPrizeDraw'));
        $this->assertTrue($this->api('modules')->isInstalled('ProcessFrontendPrizeDraw'));
    }

    public function testAdminPageUnderSetup(): void
    {
        $parent = $this->module()->getDrawsParent();
        $this->assertGreaterThan(0, $parent->id);
        $this->assertSame('admin', $parent->template->name);
        $this->assertSame('setup', $parent->parent->name);
    }

    public function testPermissionExists(): void
    {
        $this->assertGreaterThan(0, $this->api('permissions')->get(ProcessFrontendPrizeDraw::PERMISSION)->id);
    }

    public function testTemplate(): void
    {
        $template = $this->api('templates')->get(FrontendPrizeDraw::TEMPLATE);
        $this->assertNotNull($template);
        $this->assertSame(1, (int)$template->noChildren);
        $this->assertSame([$this->api('templates')->get('admin')->id], array_map('intval', $template->parentTemplates), 'draws are stored below the admin page only');
    }

    public function testAllFieldsAreInTheTemplateInTheDefinedOrder(): void
    {
        $definitions = (new \ReflectionMethod(FrontendPrizeDraw::class, 'getFieldDefinitions'))->invoke($this->module());
        $names = [];
        foreach ($this->api('templates')->get(FrontendPrizeDraw::TEMPLATE)->fieldgroup as $field) $names[] = $field->name;
        $this->assertSame(array_merge(['title'], array_keys($definitions)), $names);
    }

    /** With language support for fields the texts of the emails have one value per language */
    public function testEmailFieldsAreMultiLanguage(): void
    {
        $module = $this->module();
        $definitions = (new \ReflectionMethod(FrontendPrizeDraw::class, 'getFieldDefinitions'))->invoke($module)
            + (new \ReflectionMethod(FrontendPrizeDraw::class, 'getPrizeFieldDefinitions'))->invoke($module);
        $multi = $this->api('modules')->isInstalled('LanguageSupportFields');
        foreach (FrontendPrizeDraw::LANGUAGE_FIELDS as $name) {
            $type = $this->api('fields')->get($name)->type->className();
            $this->assertSame($definitions[$name]['type'], $type, $name);
            $this->assertSame($multi, str_ends_with($type, 'Language'), $name . ($multi ? ': one text per language' : ': one text'));
        }
        $this->assertStringEndsNotWith('Language', $this->api('fields')->get('fpd_cancel_reason')->type->className(), 'the reason stays one text');
        $this->assertSame(0, $module->convertLanguageFields(), 'nothing left to convert');
    }

    public function testDaysToConfirmThePrizeArePreset(): void
    {
        $this->assertSame('14', (string)$this->api('fields')->get('fpd_claim_days')->get('defaultValue'), 'new draws: 14 days in the field');
    }

    public function testPrizesRepeater(): void
    {
        $this->assertTrue($this->api('modules')->isInstalled('FieldtypeRepeater'));
        $field = $this->api('fields')->get('fpd_prizes');
        $this->assertSame('FieldtypeRepeater', $field->type->className());

        $template = $this->api('templates')->get((int)$field->get('template_id'));
        $this->assertNotNull($template, 'the repeater has its template');
        $names = [];
        foreach ($template->fieldgroup as $subfield) $names[] = $subfield->name;
        $this->assertSame(['fpd_prize_from', 'fpd_prize_to', 'fpd_prize_image', 'fpd_prize_description', 'fpd_prize_noshipping'], $names);
    }

    public function testParticipantsTable(): void
    {
        $columns = $this->api('database')->query('SHOW COLUMNS FROM `' . ParticipantRepository::TABLE . '`')->fetchAll(\PDO::FETCH_COLUMN);
        foreach (['id', 'draw_id', 'email', 'email_key', 'firstname', 'lastname', 'gender', 'birthdate', 'anonymized_at', 'message_queued_at', 'publish_consent', 'answer', 'answer_correct', 'status', 'token', 'is_winner', 'place', 'excluded', 'drawn_at', 'notified_at', 'created', 'confirmed_at'] as $column) {
            $this->assertContains($column, $columns);
        }
    }

    /** The update steps of this version ran (on Modules > Refresh or, as a safety net, on the next request) */
    public function testSchemaIsUpToDate(): void
    {
        $this->assertFalse($this->module()->needsSchemaUpdate());
        $config = $this->api('modules')->getConfig('FrontendPrizeDraw');
        $this->assertSame(FrontendPrizeDraw::SCHEMA_VERSION, (int)($config['schemaVersion'] ?? 0), 'saved in the module configuration');
    }

    public function testOneParticipationPerEmailIsEnforcedByTheDatabase(): void
    {
        $indexes = $this->api('database')->query('SHOW INDEX FROM `' . ParticipantRepository::TABLE . "` WHERE Key_name = 'draw_email'")->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(2, $indexes);
        $this->assertSame(0, (int)$indexes[0]['Non_unique']);
    }
}
