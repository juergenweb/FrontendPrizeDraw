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
        $this->assertSame(['fpd_prize_from', 'fpd_prize_to', 'fpd_prize_image', 'fpd_prize_title', 'fpd_prize_description', 'fpd_prize_value', 'fpd_prize_noshipping', 'fpd_prize_bypartner', 'fpd_prize_partner_ref'], $names);
    }

    /** Date and currency of the configuration: saving it updates the date fields and the label of the prize value */
    public function testFormatsOfTheConfiguration(): void
    {
        $modules = $this->api('modules');
        $before = $modules->getConfig('FrontendPrizeDraw');
        $inputfields = new \ProcessWire\InputfieldWrapper();
        $this->module()->getModuleConfigInputfields($inputfields);
        foreach (['dateFormat', 'timeFormat', 'showTimezone', 'currencySymbol', 'currencyPosition', 'numberFormat'] as $name) {
            $this->assertNotNull($inputfields->getChildByName($name), "field $name in the configuration");
        }
        try {
            $modules->saveConfig('FrontendPrizeDraw', array_merge($before, ['dateFormat' => 'Y-m-d', 'timeFormat' => 'g:i A', 'currencySymbol' => 'CHF']));
            $fields = $this->api('fields');
            $this->assertSame('Y-m-d', $fields->get('fpd_start')->get('dateInputFormat'));
            $this->assertSame('g:i A', $fields->get('fpd_end')->get('timeInputFormat'));
            $this->assertStringContainsString('(CHF)', (string)$fields->get('fpd_prize_value')->get('label'));
        } finally {
            $modules->saveConfig('FrontendPrizeDraw', $before); // restore the configuration and the fields
            foreach (['dateFormat', 'timeFormat', 'currencySymbol'] as $key) {
                $this->module()->set($key, $before[$key] ?? FrontendPrizeDraw::getDefaultConfig()[$key]);
            }
        }
        $this->assertSame($this->module()->getDateFormat(), $this->api('fields')->get('fpd_start')->get('dateInputFormat'), 'restored');
    }

    /** The fields of the module configuration on seven tabs, only the hidden schema version outside */
    public function testTabsOfTheConfiguration(): void
    {
        $inputfields = new \ProcessWire\InputfieldWrapper();
        $this->api()->wire($inputfields);
        $module = $this->module();
        $module->getModuleConfigInputfields($inputfields);
        $top = [];
        foreach ($inputfields->children() as $child) {
            $top[] = $child instanceof \ProcessWire\InputfieldHidden ? 'hidden:' . $child->attr('name')
                : ($child->attr('name') === 'setupCheck' ? 'setupCheck' : (string)$child->attr('id'));
        }
        $this->assertSame(array_merge(['hidden:schemaVersion', 'setupCheck'], array_map(fn($id) => 'FpdCfgTab_' . $id, array_keys($module->getConfigTabs()))), $top);
        foreach ($module->getConfigTabs() as $id => [$title, $names, $icon]) {
            $children = [];
            foreach ($inputfields->children() as $child) {
                if ((string)$child->attr('id') === 'FpdCfgTab_' . $id) {
                    $this->assertSame($title, (string)$child->attr('title'));
                    $this->assertTrue($child->hasClass('WireTab'));
                    $this->assertTrue($child->hasClass('FpdCfgTabIcon-' . $icon));
                    foreach ($child->children() as $field) {
                        $children[] = (string)$field->attr('name');
                    }
                }
            }
            $this->assertSame($names, $children, "fields of the tab $id, in this order");
        }
        $this->assertNotNull($inputfields->getChildByName('carriers'), 'fields on tabs are still found');
    }

    /** Contact data of FrontendForms in light grey in the empty fields, per language */
    public function testContactsOfFrontendFormsAsPlaceholders(): void
    {
        $module = $this->module();
        $names = ['organizer' => 'operator', 'privacyOfficer' => 'privacyofficer', 'authority' => 'authority'];
        $fields = function () use ($module): array {
            $inputfields = new \ProcessWire\InputfieldWrapper();
            $this->api()->wire($inputfields);
            $module->getModuleConfigInputfields($inputfields);
            return [$inputfields->getChildByName('organizer'), $inputfields->getChildByName('privacyOfficer'), $inputfields->getChildByName('authority')];
        };
        $saved = [];
        foreach (array_keys($names) as $field) {
            $saved[$field] = $module->get($field);
        }
        $contacts = $this->setFrontendFormsContacts();
        try {
            foreach (array_keys($names) as $field) {
                $module->set($field, '');
            }
            foreach ($fields() as $f) {
                $this->assertSame('', (string)$f->attr('placeholder'), 'nothing entered in FrontendForms');
            }

            $this->setFrontendFormsContacts(['operator' => 'Text operator', 'privacyofficer' => 'Text privacyofficer', 'authority' => 'Text authority']);
            $other = null;
            foreach ($this->api('languages') ?: [] as $language) {
                $other = $language->isDefault() ? $other : $language;
            }
            if ($other) {
                $this->api('modules')->get('FrontendForms')->set("input_operator__$other->id", 'Text andere Sprache');
            }
            foreach ($fields() as $f) {
                $name = $names[$f->attr('name')];
                $map = json_decode($f->wrapAttr('data-fpd-placeholders'), true);
                $this->assertSame("Text $name", $map['0']);
                $this->assertSame('', (string)$f->attr('value'), 'only shown, not filled in');
                $this->assertStringNotContainsString('data-fpd-insert-default', (string)$f->appendMarkup);
                if ($other) {
                    $this->assertSame($name === 'operator' ? 'Text andere Sprache' : "Text $name", $map[(string)$other->id]);
                }
            }

            if ($other) {
                $module->set('organizer', 'Own value');
                $map = json_decode($fields()[0]->wrapAttr('data-fpd-placeholders'), true);
                $this->assertSame('', $map[(string)$other->id], 'the own value of the default language is used');
            }
        } finally {
            $this->restoreFrontendFormsContacts($contacts);
            foreach ($saved as $key => $value) {
                $module->set($key, $value);
            }
        }
    }

    /** Setup check above the tabs: missing settings as warning or note, each with a link to its tab */
    public function testSetupCheck(): void
    {
        $module = $this->module();
        $saved = ['organizer' => $module->get('organizer'), 'privacyPage' => $module->get('privacyPage'), 'deleteAfterDays' => $module->get('deleteAfterDays')];
        $contacts = $this->setFrontendFormsContacts(); // no operator in FrontendForms
        // no warning without a privacy page: the modal shows the data protection notice right after the terms
        try {
            $module->set('organizer', '');
            $module->set('privacyPage', 0);
            $module->set('deleteAfterDays', 0);
            $checks = $module->getSetupChecks();
            $tabs = array_keys($module->getConfigTabs());
            foreach ($checks as $check) {
                $this->assertContains($check['level'], ['warning', 'info']);
                $this->assertTrue($check['tab'] === '' ? !empty($check['url']) : in_array($check['tab'], $tabs, true), 'a link to a tab or a page');
                if ($check['tab'] === '') {
                    $this->assertStringEndsWith('#find-fpd_admin', $check['url'], 'to the field of the managers in the page editor');
                }
            }
            $texts = array_column($checks, 'text');
            $this->assertNotContains($this->t('No page with the privacy policy chosen: the terms of participation cannot link to it.'), $texts);
            foreach (['No organizer entered: the terms of participation and the privacy notice show only the sender name.',
                         'The automatic deletion of the personal data is switched off: delete the data of ended prize draws by hand (GDPR).'] as $text) {
                $this->assertContains($this->t($text), $texts);
            }
            $inputfields = new \ProcessWire\InputfieldWrapper();
            $this->api()->wire($inputfields);
            $module->getModuleConfigInputfields($inputfields);
            $html = (string)$inputfields->getChildByName('setupCheck')->attr('value');
            $this->assertStringContainsString('href="#FpdCfgTab_privacy" data-fpd-tab="privacy" data-fpd-field="deleteAfterDays"', $html, 'the link goes to the field');
            foreach ($checks as $check) {
                if (!empty($check['field'])) {
                    $this->assertNotNull($inputfields->getChildByName($check['field']), "the field {$check['field']} exists");
                }
            }

            $module->set('organizer', 'Verein Beispiel');
            $module->set('deleteAfterDays', 30);
            $texts = array_column($module->getSetupChecks(), 'text');
            $this->assertNotContains($this->t('No organizer entered: the terms of participation and the privacy notice show only the sender name.'), $texts);
            $this->assertNotContains($this->t('The automatic deletion of the personal data is switched off: delete the data of ended prize draws by hand (GDPR).'), $texts);

            $module->set('organizer', '');
            $this->setFrontendFormsContacts(['operator' => 'Verein Beispiel']);
            $this->assertNotContains($this->t('No organizer entered: the terms of participation and the privacy notice show only the sender name.'), array_column($module->getSetupChecks(), 'text'), 'operator of FrontendForms');
        } finally {
            $this->restoreFrontendFormsContacts($contacts);
            foreach ($saved as $key => $value) {
                $module->set($key, $value);
            }
        }
    }

    /** Below the field of the own terms: every placeholder in an unordered list with an explanation */
    public function testPlaceholdersOfTheTermsAsList(): void
    {
        $inputfields = new \ProcessWire\InputfieldWrapper();
        $this->api()->wire($inputfields);
        $module = $this->module();
        $module->getModuleConfigInputfields($inputfields);
        $notes = (string)$inputfields->getChildByName('termsPlaceholders')->value;
        $info = $module->getTermsPlaceholderInfo();
        $this->assertSame(1, substr_count($notes, '<ul class="fpd-placeholders">'), 'an unordered list');
        $this->assertSame(count($info), substr_count($notes, '<li>'), 'one item per placeholder');
        foreach ($info as $name => $text) {
            $this->assertStringContainsString('<li><code>{' . $name . '}</code> – ' . $this->api('sanitizer')->entities($text) . '</li>', $notes, $name);
        }
        // every placeholder of the sample text is explained, and every explained one is replaced for a prize draw
        preg_match_all('/\{([a-z]+)\}/', $module->getSampleTermsTemplate(), $used);
        $this->assertSame([], array_diff(array_unique($used[1]), array_keys($info)), 'placeholders of the sample text without explanation');
        $draw = $this->createDraw();
        try {
            $this->assertSame([], array_diff(array_keys($info), array_keys($module->getTermsPlaceholders($draw))), 'explained, but not replaced');
        } finally {
            $this->api('pages')->delete($this->api('pages')->getFresh($draw->id), true);
        }
        $children = array_map(fn($f) => $f->attr('name'), iterator_to_array($inputfields->getChildByName('termsFieldset')->children()));
        $this->assertSame(array_search('termsTemplate', $children) + 1, array_search('termsPlaceholders', $children), 'directly below the field');
        $html = $inputfields->getChildByName('termsFieldset')->render();
        $this->assertStringContainsString('<ul class="fpd-placeholders"><li><code>{title}</code>', $html, 'rendered as list below the field');
        $this->assertStringNotContainsString('&lt;li&gt;', $html, 'the list is not shown as text');
        $this->assertContains('residenceCountry', $children, 'country of residence in the terms');
        $this->assertContains('lawCountry', $children, 'applicable law in the terms');
        $this->assertContains('shippingCountry', $children, 'shipping country in the terms');
        $this->assertContains('termsTimezone', $children, 'time zone in the terms');
        $this->assertStringContainsString((string)$this->api('config')->timezone, (string)$inputfields->getChildByName('termsTimezone')->notes, 'the time zone of the site as a hint');
        $privacy = array_map(fn($f) => $f->attr('name'), iterator_to_array($inputfields->getChildByName('privacyFieldset')->children()));
        $this->assertNotContains('privacyEuOnly', $privacy, 'the checkbox "Processing within the EU" was removed');
        $this->assertContains('privacyPage', $privacy, 'page with the privacy policy in the privacy section');
        $this->assertContains('serverLogDays', $privacy, 'storage period of the server logs in the privacy section');
    }

    /** The reference to the data protection notice in the terms links to the chosen page with the privacy policy */
    public function testPrivacyRuleLinksToThePrivacyPage(): void
    {
        $module = $this->module();
        $old = $module->get('privacyPage');
        try {
            $module->set('privacyPage', 0);
            $this->assertStringNotContainsString('<a ', $module->privacyRule(), 'no page: no link');
            $home = $this->api('pages')->get('/');
            $module->set('privacyPage', $home->id);
            $this->assertStringContainsString('<a href="' . $home->url . '">' . $this->t('data protection notice for the prize draw') . '</a>', html_entity_decode($module->privacyRule(), ENT_QUOTES, 'UTF-8'));
            $module->set('privacyPage', 999999999);
            $this->assertStringNotContainsString('<a ', $module->privacyRule(), 'a page that does not exist: no link');
        } finally {
            $module->set('privacyPage', $old);
        }
    }

    /** Every language can have its own date and time format; an empty language uses the default language */
    public function testDateFormatPerLanguage(): void
    {
        $languages = $this->api('languages');
        if (!$languages || count($languages) < 2) {
            $this->markTestSkipped('The site has only one language.');
        }
        $other = null;
        foreach ($languages as $language) {
            if (!$language->isDefault()) {
                $other = $language;
                break;
            }
        }
        $module = $this->module();
        $user = $this->api('user');
        $before = [$module->get('dateFormat'), $module->get('timeFormat'), $module->get('dateFormat__' . $other->id), $module->get('timeFormat__' . $other->id), $user->language];
        $time = mktime(20, 0, 0, 12, 19, 2026);
        try {
            // runtime only, nothing is saved
            $module->set('dateFormat', 'd.m.Y');
            $module->set('timeFormat', 'H:i');
            $module->set('dateFormat__' . $other->id, 'm/d/Y');
            $module->set('timeFormat__' . $other->id, 'g:i A');
            $this->assertSame('19.12.2026 20:00', $module->inLanguage(0, fn() => $module->formatDateTime($time)), 'default language');
            $this->assertSame('12/19/2026 8:00 PM', $module->inLanguage((int)$other->id, fn() => $module->formatDateTime($time)), 'other language');
            $this->assertSame('d.m.Y', $module->inLanguage((int)$other->id, fn() => $module->getDateFormat(true)), 'page editor: the default language');

            $module->set('dateFormat__' . $other->id, '');
            $this->assertSame('19.12.2026 8:00 PM', $module->inLanguage((int)$other->id, fn() => $module->formatDateTime($time)), 'empty: like the default language');

            $inputfields = new \ProcessWire\InputfieldWrapper();
            $module->getModuleConfigInputfields($inputfields);
            $this->assertNotNull($inputfields->getChildByName('dateFormat__' . $other->id), 'a select per language');
            $this->assertNotNull($inputfields->getChildByName('timeFormat__' . $other->id));
        } finally {
            $module->set('dateFormat', $before[0]);
            $module->set('timeFormat', $before[1]);
            $module->set('dateFormat__' . $other->id, $before[2]);
            $module->set('timeFormat__' . $other->id, $before[3]);
            $user->language = $before[4];
        }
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
