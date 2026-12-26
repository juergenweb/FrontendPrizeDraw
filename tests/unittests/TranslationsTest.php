<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use PHPUnit\Framework\TestCase;

/**
 * German translations (RockLanguage/DE/*.json and languages/de.csv):
 * every translatable text of the source files has a translation with the same placeholders.
 * Add the translation of a new text to both files, otherwise this test fails.
 */
final class TranslationsTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';
    private const SOURCES = ['FrontendPrizeDraw.module', 'ProcessFrontendPrizeDraw.module', 'src/ParticipationForm.php', 'src/ClaimForm.php', 'src/ClaimConfirmForm.php', 'src/WithdrawForm.php', 'src/HideNameForm.php'];

    /** Texts of _('...'), _n('...', '...', $n) and __('...') with literal arguments */
    private static function sourceTexts(string $file): array
    {
        $tokens = token_get_all((string)file_get_contents(self::ROOT . '/' . $file));
        $texts = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || $t[0] !== T_STRING || !in_array($t[1], ['_', '_n', '__'], true)) {
                continue;
            }
            $j = $i + 1;
            while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (($tokens[$j] ?? null) !== '(') {
                continue;
            }
            $args = [];
            $current = [];
            $depth = 0;
            for ($k = $j + 1; $k < $count; $k++) {
                $tk = $tokens[$k];
                if ($tk === '(') { $depth++; }
                if ($tk === ')' && $depth-- === 0) { $args[] = $current; break; }
                if ($tk === ',' && $depth === 0) { $args[] = $current; $current = []; continue; }
                if (!(is_array($tk) && $tk[0] === T_WHITESPACE)) { $current[] = $tk; }
            }
            $literal = fn(array $arg) => count($arg) === 1 && is_array($arg[0]) && $arg[0][0] === T_CONSTANT_ENCAPSED_STRING
                ? eval('return ' . $arg[0][1] . ';') : null;
            if ($t[1] === '__' && count($args) > 1) {
                continue; // explicit textdomain of another file (e.g. the Process module's page title)
            }
            foreach ($t[1] === '_n' ? [0, 1] : [0] as $n) {
                $text = isset($args[$n]) ? $literal($args[$n]) : null;
                if ($text !== null) {
                    $texts[$text] = true;
                }
            }
        }
        return array_keys($texts);
    }

    private static function textdomain(string $file): string
    {
        return str_replace(['/', '.'], ['--', '-'], strtolower('site/modules/FrontendPrizeDraw/' . $file));
    }

    private static function placeholders(string $text): array
    {
        preg_match_all('/\{[a-z]+\}|%(?:\d\$)?[sd]/', $text, $m);
        sort($m[0]);
        return $m[0];
    }

    public static function sources(): array
    {
        return array_combine(self::SOURCES, array_map(fn($file) => [$file], self::SOURCES));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sources')]
    public function testRockLanguageFileHasEveryText(string $file): void
    {
        $json = json_decode((string)file_get_contents(self::ROOT . '/RockLanguage/DE/' . self::textdomain($file) . '.json'), true);
        $this->assertIsArray($json, 'valid JSON');
        $this->assertSame(self::textdomain($file), $json['textdomain']);
        foreach (self::sourceTexts($file) as $text) {
            $hash = md5($text); // ProcessWire identifies a text by the md5 hash of the English text
            $this->assertArrayHasKey($hash, $json['translations'], "missing translation in $file: $text");
            $translation = $json['translations'][$hash]['text'];
            $this->assertNotSame('', trim($translation), $text);
            $this->assertSame(self::placeholders($text), self::placeholders($translation), "placeholders of: $text");
        }
    }

    public function testCsvHasTheSameTranslations(): void
    {
        $handle = fopen(self::ROOT . '/languages/de.csv', 'r');
        $this->assertSame(['en', 'de', 'description', 'file', 'hash'], fgetcsv($handle, null, ',', '"', ''));
        $csv = [];
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $this->assertSame(md5($row[0]), $row[4], 'hash of: ' . $row[0]);
            $csv[$row[3] . '|' . $row[4]] = $row[1];
        }
        fclose($handle);
        foreach (self::SOURCES as $file) {
            $json = json_decode((string)file_get_contents(self::ROOT . '/RockLanguage/DE/' . self::textdomain($file) . '.json'), true);
            foreach ($json['translations'] as $hash => $item) {
                $this->assertSame($item['text'], $csv['site/modules/FrontendPrizeDraw/' . $file . '|' . $hash] ?? null);
            }
        }
    }

    public function testAsteriskStaysEscapedInGerman(): void
    {
        $json = json_decode((string)file_get_contents(self::ROOT . '/RockLanguage/DE/' . self::textdomain('FrontendPrizeDraw.module') . '.json'), true);
        $german = $json['translations'][md5('One answer per line. Mark the correct answer with a \* at the beginning, e.g. "\*Vienna".')]['text'];
        $this->assertSame(2, substr_count($german, '\*'), 'Markdown: a bare * would start italics');
    }

    public function testTitleLabel(): void
    {
        $json = json_decode((string)file_get_contents(self::ROOT . '/RockLanguage/DE/' . self::textdomain('FrontendPrizeDraw.module') . '.json'), true);
        $this->assertSame('Titel für das Gewinnspiel', $json['translations'][md5('Title of the prize draw')]['text']);
    }
}
