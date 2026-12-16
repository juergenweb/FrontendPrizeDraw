<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;

/**
 * Field texts and the admin page title in the other languages of the site (after the module upgrade).
 * Skipped on a site without multi-language fields or without a translated language.
 * Changes nothing.
 */
final class TranslationTest extends TestCase
{
    use SeedsDraw;

    /** language id => German/other text of "Description" (the label of fpd_description) */
    private function translatedLabels(): array
    {
        if (!$this->api('modules')->isInstalled('LanguageSupportFields')) {
            $this->markTestSkipped('LanguageSupportFields is not installed');
        }
        $method = new \ReflectionMethod(FrontendPrizeDraw::class, 'inAllLanguages');
        $definitions = new \ReflectionMethod(FrontendPrizeDraw::class, 'getFieldDefinitions');
        $labels = $method->invoke($this->module(), fn() => $definitions->invoke($this->module())['fpd_description']['label'] ?? '');
        $default = $labels[0];
        $translated = array_filter($labels, fn($label, $id) => $id && $label !== $default, ARRAY_FILTER_USE_BOTH);
        if (!$translated) {
            $this->markTestSkipped('no language with a translation of the module');
        }
        return $translated;
    }

    public function testFieldLabelsAreSetPerLanguage(): void
    {
        $field = $this->api('fields')->get('fpd_description');
        foreach ($this->translatedLabels() as $languageId => $label) {
            $this->assertSame($label, (string)$field->get('label' . $languageId), "language $languageId");
        }
    }

    public function testUserLanguageIsRestored(): void
    {
        $before = $this->api('user')->language?->id;
        $this->translatedLabels();
        $this->assertSame($before, $this->api('user')->language?->id);
    }

    public function testAdminPageTitlePerLanguage(): void
    {
        $page = $this->module()->getDrawsParent();
        $title = $page->getUnformatted('title');
        if (!is_object($title) || !method_exists($title, 'getLanguageValue')) {
            $this->markTestSkipped('title is not a multi-language field');
        }
        $file = $this->api('config')->paths->get('FrontendPrizeDraw') . 'ProcessFrontendPrizeDraw.module';
        $method = new \ReflectionMethod(FrontendPrizeDraw::class, 'inAllLanguages');
        $titles = $method->invoke($this->module(), fn() => html_entity_decode(\ProcessWire\__('Prize draws', $file), ENT_QUOTES, 'UTF-8'));
        foreach ($titles as $languageId => $text) {
            if ($languageId) {
                $this->assertSame($text, (string)$title->getLanguageValue($languageId), "language $languageId");
            }
        }
    }
}
