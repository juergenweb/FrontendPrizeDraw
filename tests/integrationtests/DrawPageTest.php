<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ProcessWire\Fieldgroup;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\LanguagesPageFieldValue;
use ProcessWire\Page;
use ProcessWire\Template;

/**
 * Own page per draw: created in the page editor of the draw, unpublished while the draw is a draft, published with it.
 * Works with its own test template; the template of the module configuration is only changed at runtime.
 */
final class DrawPageTest extends TestCase
{
    use SeedsDraw;

    private const TEST_TEMPLATE = 'fpd-test-drawpage';
    private string $savedTemplate = '';
    private int $savedParent = 0;

    protected function setUp(): void
    {
        $templates = $this->api('templates');
        if (!$templates->get(self::TEST_TEMPLATE)) {
            $fieldgroup = new Fieldgroup();
            $fieldgroup->name = self::TEST_TEMPLATE;
            $fieldgroup->add($this->api('fields')->get('title'));
            $fieldgroup->add($this->api('fields')->get(FrontendPrizeDraw::SELECT_FIELD));
            $fieldgroup->save();
            $template = new Template();
            $template->name = self::TEST_TEMPLATE;
            $template->fieldgroup = $fieldgroup;
            $template->save();
        }
        $module = $this->module();
        $this->savedTemplate = (string)$module->get('pageTemplate');
        $this->savedParent = (int)$module->get('pageParent');
        // only at runtime, the configuration in the database is not changed
        $module->set('pageTemplate', self::TEST_TEMPLATE);
        $module->set('pageParent', 0);
    }

    protected function tearDown(): void
    {
        $module = $this->module();
        $module->set('pageTemplate', $this->savedTemplate);
        $module->set('pageParent', $this->savedParent);
        $pages = $this->api('pages');
        foreach ($pages->find('template=' . self::TEST_TEMPLATE . ', include=all') as $page) {
            $pages->delete($page, true);
        }
        $templates = $this->api('templates');
        if ($template = $templates->get(self::TEST_TEMPLATE)) {
            $fieldgroup = $template->fieldgroup;
            $templates->delete($template);
            $this->api('fieldgroups')->delete($fieldgroup);
        }
        $this->removeSeeds();
    }

    private function createDraft(): Page
    {
        return $this->createDraw(['status' => Page::statusUnpublished, 'title' => 'FrontendPrizeDraw test page']);
    }

    public function testThePageOfADraftStaysUnpublishedUntilTheDrawIsPublished(): void
    {
        $module = $this->module();
        $draw = $this->createDraft();
        $page = $module->createDrawPage($draw);
        $this->assertInstanceOf(Page::class, $page);
        $this->assertSame(self::TEST_TEMPLATE, $page->template->name);
        $this->assertSame(1, (int)$page->parent_id, 'below the home page');
        $this->assertTrue($page->isUnpublished(), 'unpublished like the draft');
        $this->assertSame((int)$draw->id, (int)$page->getUnformatted(FrontendPrizeDraw::SELECT_FIELD)->id, 'the draw is chosen on the page');
        $this->assertSame('FrontendPrizeDraw test page', (string)$page->getUnformatted('title'));
        $this->assertSame((int)$page->id, (int)$module->getCreatedPage($draw)?->id);
        $this->assertSame((int)$page->id, (int)$module->createDrawPage($draw)->id, 'only one page per draw');
        $this->assertSame(1, $this->api('pages')->count('template=' . self::TEST_TEMPLATE . ', include=all'));

        // publish the draw: the page is published with it
        $draw->of(false);
        $draw->removeStatus(Page::statusUnpublished);
        $this->api('pages')->save($draw);
        $this->assertFalse($this->api('pages')->getFresh($page->id)->isUnpublished(), 'published together with the draw');

        // unpublished by hand afterwards: saving the draw does not publish it again
        $page = $this->api('pages')->getFresh($page->id);
        $page->of(false);
        $page->addStatus(Page::statusUnpublished);
        $this->api('pages')->save($page);
        $draw->title = 'FrontendPrizeDraw test page';
        $this->api('pages')->save($draw);
        $this->assertTrue($this->api('pages')->getFresh($page->id)->isUnpublished(), 'only published once');
    }

    public function testThePageOfAPublishedDrawIsPublishedAtOnce(): void
    {
        $draw = $this->createDraw();
        $page = $this->module()->createDrawPage($draw);
        $this->assertFalse($page->isUnpublished());
    }

    public function testTheEditorRequestCreatesThePageAfterSaving(): void
    {
        $draw = $this->createDraft();
        // another parent: a page with the test template (no family rules)
        $parent = $this->api('pages')->newPage(['template' => self::TEST_TEMPLATE, 'parent' => 1, 'name' => 'fpd-test-parent', 'title' => 'Parent']);
        $this->api('pages')->save($parent);
        $languages = $this->api('languages');
        $titles = [0 => 'Own title'];
        $other = null;
        foreach ($languages ?: [] as $language) {
            if (!$language->isDefault()) {
                $other = $language;
                $titles[(int)$language->id] = 'Eigener Titel';
            }
        }
        $draw->setQuietly('_fpdPageRequest', ['titles' => $titles, 'parent' => (int)$parent->id]);
        $this->api('pages')->save($draw);
        $page = $this->module()->getCreatedPage($this->api('pages')->getFresh($draw->id));
        $this->assertNotNull($page, 'created after saving');
        $this->assertSame((int)$parent->id, (int)$page->parent_id, 'below the chosen parent');
        $title = $page->getUnformatted('title');
        if ($title instanceof LanguagesPageFieldValue && $other) {
            $this->assertSame('Own title', $title->getDefaultValue());
            $this->assertSame('Eigener Titel', $title->getLanguageValue($other->id), 'own title per language');
            $this->assertTrue((bool)$page->get('status' . $other->id) || !$this->api('modules')->isInstalled('LanguageSupportPageNames'), 'active in the other language');
        } else {
            $this->assertSame('Own title', (string)$title);
        }
        $this->assertSame('own-title', $page->name);
    }

    public function testTheTitleOfTheDrawIsTakenInEveryLanguage(): void
    {
        $draw = $this->createDraft();
        $languages = $this->api('languages');
        $title = $draw->getUnformatted('title');
        if (!$title instanceof LanguagesPageFieldValue || !$languages || count($languages) < 2) {
            $this->markTestSkipped('single-language title');
        }
        $other = null;
        foreach ($languages as $language) {
            if (!$language->isDefault()) {
                $other = $language;
            }
        }
        $draw->of(false);
        $title->setLanguageValue($other, 'Testgewinnspiel');
        $draw->title = $title;
        $this->api('pages')->save($draw);
        $page = $this->module()->createDrawPage($draw);
        $this->assertSame('Testgewinnspiel', $page->getUnformatted('title')->getLanguageValue($other->id));
    }

    public function testNoPageWithoutTemplateOrIfTheFamilyRulesForbidIt(): void
    {
        $module = $this->module();
        $draw = $this->createDraft();
        $module->set('pageTemplate', 'fpd-no-such-template');
        $this->assertNull($module->getPageTemplate());
        $this->assertNull($module->createDrawPage($draw));

        $module->set('pageTemplate', self::TEST_TEMPLATE);
        $template = $this->api('templates')->get(self::TEST_TEMPLATE);
        $template->noParents = 1;
        $this->assertNotSame('', $module->pageParentProblem($template, $module->getPageParent()), 'no new pages allowed');
        $template->noParents = 0;
        $template->parentTemplates = [(int)$this->api('templates')->get(FrontendPrizeDraw::TEMPLATE)->id];
        $this->assertNotSame('', $module->pageParentProblem($template, $module->getPageParent()), 'not below the home page');
        $template->parentTemplates = [];
        $this->assertSame('', $module->pageParentProblem($template, $module->getPageParent()));
    }

    public function testTheEditorShowsTheFieldsOrTheLink(): void
    {
        $module = $this->module();
        $draw = $this->createDraft();
        $names = fn(array $inputfields) => array_map(fn($f) => (string)$f->attr('name'), $inputfields);
        $this->assertSame(['fpd_page_create', 'fpd_page_title', 'fpd_page_parent'], $names($module->buildPageInputfields($draw)));
        foreach ($module->buildPageInputfields($draw) as $inputfield) {
            $this->assertContains((string)$inputfield->attr('name'), FrontendPrizeDraw::EDITOR_GROUPS['fpd_group_page']);
        }

        $page = $module->createDrawPage($draw);
        $info = $module->buildPageInputfields($draw);
        $this->assertSame(['fpd_page_info'], $names($info));
        $this->assertStringContainsString($this->api('sanitizer')->entities($page->editUrl), $info[0]->value, 'link to edit the page');

        // the page was deleted: it can be created again
        $this->api('pages')->delete($page, true);
        $this->assertNull($module->getCreatedPage($draw));
        $this->assertSame('fpd_page_create', $names($module->buildPageInputfields($draw))[0]);

        $module->set('pageTemplate', 'fpd-no-such-template');
        $this->assertSame(['fpd_page_info'], $names($module->buildPageInputfields($draw)), 'hint to the module configuration');
    }
}
