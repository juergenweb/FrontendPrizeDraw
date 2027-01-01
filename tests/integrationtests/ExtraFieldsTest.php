<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use FrontendPrizeDraw\ParticipantRepository;
use PHPUnit\Framework\TestCase;
use ProcessWire\HookEvent;

/**
 * Additional form fields of a draw: the form, the stored answers, the winners, the data protection request and the
 * data protection notice. Only test draws and test addresses (example.com).
 */
final class ExtraFieldsTest extends TestCase
{
    use SeedsDraw;

    private const FIELDS = "Wohnort | text | *\nAnmerkung | textarea\nT-Shirt-Größe | select | * | S, M, L\nIch möchte den Newsletter | checkbox";

    private string $hookId = '';

    protected function setUp(): void
    {
        $this->pauseLazyCron();
        $this->hookId = $this->api()->addHookBefore('WireMail::send', function (HookEvent $event) {
            $event->replace = true;
            $event->return = 1;
        }, ['priority' => 200]);
    }

    protected function tearDown(): void
    {
        $this->resumeLazyCron();
        $this->api()->removeHook($this->hookId);
        $this->removeSeeds();
    }

    private function row(int $drawId, string $email): array
    {
        $query = $this->api('database')->prepare('SELECT * FROM `' . ParticipantRepository::TABLE . '` WHERE draw_id = :draw AND email = :email');
        $query->execute([':draw' => $drawId, ':email' => $email]);
        return $query->fetch(\PDO::FETCH_ASSOC) ?: [];
    }

    /** The texts of the managers are text and not HTML: no script on the public page */
    public function testTextsOfTheManagersAreEncodedInTheForm(): void
    {
        $script = '<script>alert(1)</script>';
        $draw = $this->createDraw([
            'fpd_extra_fields' => "Feld $script | text\nWahl $script | select | | A $script, Tom & Co",
            'fpd_question' => "Frage $script",
            'fpd_answer_options' => "*Wien $script\nLinz",
        ]);
        $html = $this->module()->render($draw);
        $this->assertStringNotContainsString($script, $html);
        foreach (['Feld', 'Wahl', 'A', 'Frage', 'Wien'] as $text) {
            $this->assertStringContainsString("$text &lt;script&gt;alert(1)&lt;/script&gt;", $html, $text);
        }
        $this->assertStringContainsString('Tom &amp; Co', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html, 'not encoded twice');
        $this->assertStringNotContainsString('&amp;lt;', $html, 'not encoded twice');
    }

    public function testFormAndStoredAnswers(): void
    {
        $module = $this->module();
        $draw = $this->createDraw(['fpd_min_age' => 16, 'fpd_extra_fields' => self::FIELDS]);
        $this->assertCount(4, $module->getExtraFields($draw));

        $html = $module->render($draw);
        $prefix = 'fpd-' . $draw->id . '-';
        $this->assertMatchesRegularExpression('/<input[^>]+name="' . $prefix . 'extra0"[^>]*required|<input[^>]+required[^>]*name="' . $prefix . 'extra0"/', $html, 'text, required');
        $this->assertMatchesRegularExpression('/<textarea[^>]+name="' . $prefix . 'extra1"/', $html, 'textarea');
        $this->assertMatchesRegularExpression('/<select[^>]+name="' . $prefix . 'extra2"/', $html, 'select');
        $this->assertMatchesRegularExpression('/type="checkbox"[^>]*>\\s*Ich möchte den Newsletter<\\/label>/u', html_entity_decode($html, ENT_QUOTES, 'UTF-8'), 'checkbox with its label');
        $this->assertLessThan(strpos($html, 'name="' . $prefix . 'age"'), strpos($html, 'name="' . $prefix . 'extra3"'), 'before the minimum age');
        $this->assertGreaterThan(strpos($html, 'name="' . $prefix . 'email"'), strpos($html, 'name="' . $prefix . 'extra0"'), 'after the email address');

        $email = 'fpd-extra-' . bin2hex(random_bytes(4)) . '@example.com';
        $this->assertTrue($module->registerParticipant($draw, ['firstname' => 'Erika', 'lastname' => 'Muster', 'email' => $email,
            'extra' => [' Linz ', '', '1', 'on']]));
        $row = $this->row($draw->id, $email);
        $this->assertSame([
            ['label' => 'Wohnort', 'type' => 'text', 'value' => 'Linz'],
            ['label' => 'Anmerkung', 'type' => 'textarea', 'value' => ''],
            ['label' => 'T-Shirt-Größe', 'type' => 'select', 'value' => 'M'],
            ['label' => 'Ich möchte den Newsletter', 'type' => 'checkbox', 'value' => '1'],
        ], json_decode((string)$row['extra'], true), 'the option as text, not its index');
        $this->assertSame([['Wohnort', 'Linz'], ['Anmerkung', ''], ['T-Shirt-Größe', 'M'], ['Ich möchte den Newsletter', $this->t('yes')]], $module->extraDetails($row));

        // data protection request: only what was filled in
        $rows = $module->privacyDataRows($draw, $row);
        $this->assertContains(['Wohnort', 'Linz'], $rows);
        $this->assertContains(['Ich möchte den Newsletter', $this->t('yes')], $rows);
        $this->assertNotContains(['Anmerkung', ''], $rows);
        $json = json_decode($module->buildPrivacyJson($email), true);
        $this->assertSame('Linz', $json['prize_draws'][0]['additional_details']['Wohnort'] ?? null);
        $this->assertArrayNotHasKey('extra', $json['prize_draws'][0], 'not the raw column');

        $other = 'fpd-extra-' . bin2hex(random_bytes(4)) . '@example.com';
        $this->assertTrue($module->registerParticipant($draw, ['firstname' => 'Otto', 'lastname' => 'Muster', 'email' => $other, 'extra' => ['Wels', 'Hallo', '0', '']]));

        // winners: one column per field in the CSV
        $this->api('database')->prepare('UPDATE `' . ParticipantRepository::TABLE . '` SET is_winner = 1, place = 1 WHERE id = :id')->execute([':id' => $row['id']]);
        $csv = $module->winnersCsv($draw);
        $this->assertStringContainsString('Wohnort;Anmerkung;T-Shirt-Größe;"Ich möchte den Newsletter"', $csv);
        $this->assertStringContainsString(';Linz;;M;' . $this->t('yes') . ';', $csv);

        // deletion of a participant who is not a winner removes the answers as well
        $otherRow = $this->row($draw->id, $other);
        $this->assertStringContainsString('Wels', (string)$otherRow['extra']);
        $this->assertTrue($module->participants()->anonymizeParticipant($draw->id, (int)$otherRow['id']));
        $query = $this->api('database')->prepare('SELECT extra FROM `' . ParticipantRepository::TABLE . '` WHERE id = :id');
        $query->execute([':id' => $otherRow['id']]);
        $this->assertNull($query->fetchColumn());
    }

    public function testDataProtectionNotice(): void
    {
        $module = $this->module();
        $draw = $this->createDraw(['fpd_extra_fields' => self::FIELDS]);
        $html = html_entity_decode($module->renderDataPrivacy($draw->id), ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString(sprintf($this->t('Further details that you enter in the participation form: %s'), 'Wohnort, Anmerkung, T-Shirt-Größe, Ich möchte den Newsletter'), $html);
        $other = $this->createDraw();
        $html = html_entity_decode($module->renderDataPrivacy($other->id), ENT_QUOTES, 'UTF-8');
        $this->assertStringNotContainsString(sprintf($this->t('Further details that you enter in the participation form: %s'), ''), $html, 'a draw without fields');
    }

    /** A running draw keeps its fields: everybody answers the same ones */
    public function testNoNewFieldsInARunningDraw(): void
    {
        $module = $this->module();
        $running = $this->createDraw(['fpd_extra_fields' => "Wohnort | text | *"]);
        $this->assertTrue($module->extraFieldsLocked($running));
        $running->of(false);
        $running->set('fpd_extra_fields', "Wohnort | text | *\nAlter | text");
        $this->assertTrue($module->keepExtraFieldsOfRunningDraw($running), 'a new field is undone');
        $this->assertSame("Wohnort | text | *", (string)$module->inLanguage(0, fn() => $running->getUnformatted('fpd_extra_fields')));
        $running->set('fpd_extra_fields', "Wohnort | text");
        $this->assertTrue($module->keepExtraFieldsOfRunningDraw($running), 'no longer required: undone');
        $running->set('fpd_extra_fields', "Wohnsitz | text | *");
        $this->assertFalse($module->keepExtraFieldsOfRunningDraw($running), 'the label can be corrected');
        $this->assertSame("Wohnsitz | text | *", (string)$module->inLanguage(0, fn() => $running->getUnformatted('fpd_extra_fields')));

        $later = $this->createDraw(['fpd_start' => time() + 86400, 'fpd_end' => time() + 2 * 86400, 'fpd_extra_fields' => "Wohnort | text"]);
        $this->assertFalse($module->extraFieldsLocked($later), 'before the start: free');
        $this->addParticipant($later->id, 'fpd-extra-early-' . bin2hex(random_bytes(4)) . '@example.com');
        $this->assertTrue($module->extraFieldsLocked($later), 'somebody has already taken part');

        $draft = $this->createDraw(['fpd_extra_fields' => "Wohnort | text"]);
        $draft->addStatus(\ProcessWire\Page::statusUnpublished);
        $draft->save();
        $this->assertFalse($module->extraFieldsLocked($draft), 'a draft can still be changed');
    }

    public function testErrorsInThePageEditor(): void
    {
        $module = $this->module();
        $draw = $this->createDraw(['fpd_extra_fields' => "Wohnort | text\nFarbe | dropdown\nGröße | select | S"]);
        $this->assertSame([sprintf($this->t('Additional form fields, line %d: unknown type. Possible types: text, textarea, select, checkbox.'), 2),
            sprintf($this->t('Additional form fields, line %d: a select needs at least two options, separated by commas.'), 3)], $module->checkExtraFieldsInAllLanguages($draw));
        $this->assertCount(1, $module->getExtraFields($draw), 'only the valid fields in the form');
        $this->assertSame([], $module->checkExtraFieldsInAllLanguages($this->createDraw(['fpd_extra_fields' => self::FIELDS])));
    }
}
