<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\HookEvent;
use ProcessWire\Page;

/**
 * Checking the setup of the prize question in the page editor.
 */
final class QuestionTest extends TestCase
{
    private function check(string $question, bool $free, string $options = '', string $answers = ''): array
    {
        return (new FrontendPrizeDraw())->checkQuestion($question, $free, $options, $answers);
    }

    public function testNoQuestionNeedsNothing(): void
    {
        $this->assertSame([], $this->check('', false));
        $this->assertSame([], $this->check('  ', true));
    }

    public function testChoiceQuestion(): void
    {
        $this->assertSame([], $this->check('Capital of Austria?', false, "Graz\n*Wien"));
        $this->assertArrayHasKey('fpd_answer_options', $this->check('Capital of Austria?', false, '*Wien'), 'only one option');
        $this->assertArrayHasKey('fpd_answer_options', $this->check('Capital of Austria?', false, "Graz\nWien"), 'no correct option');
    }

    public function testFreeTextQuestion(): void
    {
        $this->assertSame([], $this->check('Capital of Austria?', true, '', 'Wien|Vienna'));
        $this->assertArrayHasKey('fpd_correct_answers', $this->check('Capital of Austria?', true, '', ' | '));
    }

    /** The errors appear at the right field of the page editor */
    public function testErrorsInThePageEditor(): void
    {
        $inputfields = [];
        foreach (['fpd_prizes', 'fpd_answer_options', 'fpd_correct_answers'] as $name) {
            $inputfields[$name] = new class {
                public array $errors = [];
                public function error(string $text): void { $this->errors[] = $text; }
            };
        }
        $form = new class($inputfields) {
            public function __construct(private array $inputfields) {}
            public function getChildByName(string $name) { return $this->inputfields[$name] ?? null; }
        };
        $prize = new Page(['fpd_prize_from' => 1, 'fpd_prize_value' => 100]);
        $page = new Page([
            'template' => (object)['name' => FrontendPrizeDraw::TEMPLATE],
            'fpd_prizes' => [$prize],
            'fpd_question' => 'Capital of Austria?',
            'fpd_answer_free' => 0,
            'fpd_answer_options' => "Graz\nWien",
        ]);
        $event = new HookEvent();
        $event->object = new class($page) {
            public function __construct(private Page $page) {}
            public function getPage(): Page { return $this->page; }
        };
        $event->args = [$form, 0];

        (new \ReflectionMethod(FrontendPrizeDraw::class, 'hookValidateDraw'))->invoke(new FrontendPrizeDraw(), $event);

        $this->assertSame([], $inputfields['fpd_prizes']->errors);
        $this->assertCount(1, $inputfields['fpd_answer_options']->errors);
        $this->assertSame([], $inputfields['fpd_correct_answers']->errors);
    }

    /** Field descriptions are formatted with Markdown: a bare asterisk would start italics and disappear */
    public function testAsteriskInTheDescriptionIsShown(): void
    {
        $definitions = (new \ReflectionMethod(\ProcessWire\FrontendPrizeDraw::class, 'getFieldDefinitions'))->invoke(new \ProcessWire\FrontendPrizeDraw());
        $description = $definitions['fpd_answer_options']['description'];
        $this->assertSame(2, substr_count($description, '\\*'), 'both asterisks are escaped');
        $this->assertSame(0, preg_match('/(?<!\\\\)\\*/', $description), 'no bare asterisk');
    }
}
