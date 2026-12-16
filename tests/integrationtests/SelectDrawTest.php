<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ProcessWire\Fieldgroup;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;
use ProcessWire\Template;

/**
 * The field to choose a draw on a frontend page (module configuration "Templates with a prize draw selection").
 * Works with its own test template, the templates of the site are not changed.
 */
final class SelectDrawTest extends TestCase
{
    use SeedsDraw;

    private const TEST_TEMPLATE = 'fpd-test-select';
    protected function setUp(): void
    {
        $templates = $this->api('templates');
        if (!$templates->get(self::TEST_TEMPLATE)) {
            $fieldgroup = new Fieldgroup();
            $fieldgroup->name = self::TEST_TEMPLATE;
            $fieldgroup->add($this->api('fields')->get('title'));
            $fieldgroup->save();
            $template = new Template();
            $template->name = self::TEST_TEMPLATE;
            $template->fieldgroup = $fieldgroup;
            $template->save();
        }
    }

    protected function tearDown(): void
    {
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

    /** What the developer does in Setup > Templates: add the field to the template */
    private function addFieldToTestTemplate(): void
    {
        $fieldgroup = $this->api('templates')->get(self::TEST_TEMPLATE)->fieldgroup;
        $fieldgroup->add($this->api('fields')->get(FrontendPrizeDraw::SELECT_FIELD));
        $fieldgroup->save();
    }

    private function hasField(): bool
    {
        return $this->api('templates')->get(self::TEST_TEMPLATE)->fieldgroup->hasField(FrontendPrizeDraw::SELECT_FIELD);
    }

    /** The module never adds or removes the field: saving the configuration keeps a field added by hand */
    public function testTheFieldIsAddedByTheDeveloper(): void
    {
        $this->assertNotNull($this->api('fields')->get(FrontendPrizeDraw::SELECT_FIELD), 'the field exists after the update');
        $this->assertFalse($this->hasField(), 'not added to a template by the module');
        $this->addFieldToTestTemplate();

        $modules = $this->api('modules');
        $modules->saveConfig('FrontendPrizeDraw', $modules->getConfig('FrontendPrizeDraw'));
        $this->module()->syncSelectField();
        $this->assertTrue($this->hasField(), 'still there after saving the module configuration');
    }

    public function testTheChosenDrawIsShown(): void
    {
        $draw = $this->createDraw();
        $other = $this->createDraw();
        $this->addFieldToTestTemplate();

        $page = new Page();
        $page->template = self::TEST_TEMPLATE;
        $page->parent = $this->api('pages')->get('/');
        $page->name = 'fpd-test-select-' . bin2hex(random_bytes(3));
        $page->title = 'Select test';
        $page->addStatus(Page::statusUnpublished);
        $this->api('pages')->save($page);
        $this->assertSame(0, $this->module()->getDrawForPage($page)->id, 'nothing chosen yet');

        $page->of(false);
        $page->set(FrontendPrizeDraw::SELECT_FIELD, $other);
        $this->api('pages')->save($page);
        $page = $this->api('pages')->getFresh($page->id);
        $this->assertSame($other->id, $this->module()->getDrawForPage($page)->id, 'the draw below the admin page can be chosen');
        $this->assertSame($other->id, $this->module()->getDraw($page)->id, 'getDraw() and all render methods accept the page with the field');

        $other->of(false);
        $other->set('fpd_description', '<p>Fpd test description</p>');
        $this->api('pages')->save($other, ['quiet' => true]);
        $html = $this->module()->renderComplete($page);
        $this->assertStringContainsString('Fpd test description', $html, 'description');
        $this->assertStringContainsString('class="fpd-prizes"', $html, 'prizes');
        $this->assertStringContainsString('<form', $html, 'participation form');
        $wrapper = 'id="' . $this->module()->getWrapperId($other) . '"';
        $this->assertStringContainsString($wrapper, $html, 'one wrapper around everything');
        $this->assertSame(1, substr_count($html, 'class="fpd-prizedraw '), 'render() inside renderComplete() adds no second wrapper');
        $this->assertStringStartsWith('<div class="fpd-prizedraw fpd-prizedraw--running" ' . $wrapper, $html);
        $this->assertMatchesRegularExpression('/^prizedraw-\d+-' . $other->id . '$/', $this->module()->getWrapperId($other), 'page id + draw id');
        $this->assertSame('', $this->module()->renderComplete($this->api('pages')->get('/')), 'a page without a chosen draw: nothing');
        $this->assertNull($this->module()->getDrawPage($other), 'an unpublished page is no link target for the emails');

        $selectable = $this->api('fields')->get(FrontendPrizeDraw::SELECT_FIELD)->getInputfield($page)->getSelectablePages($page);
        $this->assertTrue($selectable->has($draw), 'running draws are offered');

        $scheduled = $this->createDraw(['fpd_start' => time() + 3600, 'fpd_end' => time() + 7200]);
        $ended = $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 60]);
        $selectable = $this->api('fields')->get(FrontendPrizeDraw::SELECT_FIELD)->getInputfield($page)->getSelectablePages($page);
        $this->assertTrue($selectable->has($scheduled), 'draws that start later are offered');
        $this->assertFalse($selectable->has($ended), 'ended draws are not offered');
    }
}
