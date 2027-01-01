<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\InputfieldForm;
use ProcessWire\Page;
use ProcessWire\User;

/**
 * Checks when a draw is saved in the page editor: end before start, partner shipping without partner company, public
 * terms page, publishing only with a prize draw manager, hint for an ended participation. Only test draws and users.
 */
final class DrawEditorChecksTest extends TestCase
{
    use SeedsDraw;

    private const ROLE = 'fpd-test-editorchecks';

    private array $adminRolesBefore = [];

    protected function setUp(): void
    {
        $this->pauseLazyCron();
        $this->adminRolesBefore = (array)$this->module()->get('adminRoles');
        $this->api('notices')->removeAll();
    }

    protected function tearDown(): void
    {
        $this->resumeLazyCron();
        $this->removeSeeds();
        foreach ($this->api('users')->find('name^=fpd-test-editorchecks-, include=all') as $user) {
            $this->api('users')->delete($user);
        }
        $role = $this->api('roles')->get(self::ROLE);
        if ($role->id) {
            $this->api('roles')->delete($role);
        }
        $this->setAdminRoles($this->adminRolesBefore);
        $this->api('notices')->removeAll();
    }

    private function setAdminRoles(array $roles): void
    {
        $this->module()->set('adminRoles', $roles);
        (new \ReflectionMethod($this->module(), 'updateFieldSettings'))->invoke($this->module());
    }

    private function manager(): User
    {
        $role = $this->api('roles')->get(self::ROLE)->id ? $this->api('roles')->get(self::ROLE) : $this->api('roles')->add(self::ROLE);
        $this->setAdminRoles([self::ROLE]);
        $user = $this->api('users')->add('fpd-test-editorchecks-' . bin2hex(random_bytes(3)));
        $user->of(false);
        $user->email = 'manager@example.com';
        $user->addRole($role);
        $this->api('users')->save($user);
        return $this->api('users')->get($user->id);
    }

    /** The check of the page editor with a form that has these fields; returns the form */
    private function validate(Page $draw): InputfieldForm
    {
        $form = $this->api('modules')->get('InputfieldForm');
        foreach (['fpd_end', 'fpd_prizes', 'fpd_terms_page'] as $name) {
            $f = $this->api('modules')->get('InputfieldText');
            $f->attr('name', $name);
            $form->add($f);
        }
        (new \ReflectionMethod($this->module(), 'validateDraw'))->invoke($this->module(), $draw, $form);
        return $form;
    }

    private function notices(string $class): string
    {
        $texts = [];
        foreach ($this->api('notices') as $notice) {
            if ($notice instanceof $class) {
                $texts[] = $notice->text;
            }
        }
        return implode("\n", $texts);
    }

    public function testEndBeforeStartIsNotSaved(): void
    {
        $start = time() - 3600;
        $end = time() + 3600;
        $draw = $this->createDraw(['fpd_start' => $start, 'fpd_end' => $end]);
        $draw->of(false);
        $draw->set('fpd_start', time() + 7200);
        $draw->set('fpd_end', time() + 3000);
        $form = $this->validate($draw);
        $this->assertSame([$this->t('The end of the participation must be after its start. Start and end were not saved.')], $form->getChildByName('fpd_end')->getErrors(true));
        $this->assertSame([$start, $end], [(int)$draw->getUnformatted('fpd_start'), (int)$draw->getUnformatted('fpd_end')], 'the stored values');

        $draw->set('fpd_end', time() + 9000);
        $this->assertSame([], $this->validate($draw)->getChildByName('fpd_end')->getErrors(true));
    }

    public function testPartnerShippingNeedsAPartner(): void
    {
        $draw = $this->createDraw();
        $item = $this->module()->getPrizes($draw)[0]['item'];
        $item->of(false);
        $item->set('fpd_prize_bypartner', 1);
        $item->save();
        $draw = $this->api('pages')->getFresh($draw->id);
        $form = $this->validate($draw);
        $errors = $form->getChildByName('fpd_prizes')->getErrors(true);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString($this->module()->getPrizeLabel(1, 1), $errors[0]);
        $draw->save();
        $this->assertSame(0, (int)$this->api('pages')->getFresh($item->id)->getUnformatted('fpd_prize_bypartner'), 'not saved');

        // with a partner company: fine
        $draw = $this->api('pages')->getFresh($draw->id);
        $this->setPrizePartner($this->module()->getPrizes($draw)[0]['item'], $this->addPartner('Check AG ' . bin2hex(random_bytes(3))));
        $this->assertSame([], $this->validate($this->api('pages')->getFresh($draw->id))->getChildByName('fpd_prizes')->getErrors(true));
    }

    public function testTermsPageMustBePublic(): void
    {
        // an own template: the site may not have a template "basic-page"
        $templateName = 'fpd-test-terms';
        $templates = $this->api('templates');
        if (!$templates->get($templateName)) {
            $fieldgroup = new \ProcessWire\Fieldgroup();
            $fieldgroup->name = $templateName;
            $fieldgroup->add($this->api('fields')->get('title'));
            $fieldgroup->save();
            $template = new \ProcessWire\Template();
            $template->name = $templateName;
            $template->fieldgroup = $fieldgroup;
            $template->save();
        }
        $terms = new Page();
        $terms->template = $templateName;
        $terms->parent = $this->api('pages')->get('/');
        $terms->name = 'fpd-test-terms-' . bin2hex(random_bytes(3));
        $terms->title = 'Terms';
        $terms->addStatus(Page::statusUnpublished);
        $this->api('pages')->save($terms);
        try {
            $draw = $this->createDraw();
            $draw->of(false);
            $draw->set('fpd_terms_page', $terms); // as chosen in the page editor
            $this->validate($draw);
            $this->assertStringContainsString(sprintf($this->t('The page "%s" with the terms of participation is not public (unpublished or not visible for guests): the participants cannot read the terms.'), 'Terms'), $this->notices(\ProcessWire\NoticeWarning::class));

            $this->api('notices')->removeAll();
            $terms->removeStatus(Page::statusUnpublished);
            $this->api('pages')->save($terms);
            $draw->set('fpd_terms_page', $this->api('pages')->getFresh($terms->id));
            $this->validate($draw);
            $this->assertSame('', $this->notices(\ProcessWire\NoticeWarning::class));
        } finally {
            $this->api('pages')->delete($terms);
            if ($template = $templates->get($templateName)) {
                $fieldgroup = $template->fieldgroup;
                $templates->delete($template);
                $this->api('fieldgroups')->delete($fieldgroup);
            }
        }
    }

    public function testPublishingNeedsAManager(): void
    {
        $draw = $this->createDraw(['status' => Page::statusUnpublished]);
        $this->assertTrue($draw->isUnpublished());
        $draw->of(false);
        $this->validate($draw);
        $draw->removeStatus(Page::statusUnpublished);
        $draw->save();
        $this->assertTrue($this->api('pages')->getFresh($draw->id)->isUnpublished(), 'stays a draft');
        $this->assertStringContainsString($this->t('The prize draw was not published: choose at least one prize draw manager with an email address first.'), $this->notices(\ProcessWire\NoticeError::class));

        // with a manager: published; the participation has already ended: a hint
        $this->api('notices')->removeAll();
        $manager = $this->manager();
        $draw = $this->api('pages')->getFresh($draw->id);
        $draw->of(false);
        $draw->fpd_admin->add($manager);
        $draw->set('fpd_start', time() - 7200);
        $draw->set('fpd_end', time() - 3600);
        $this->validate($draw);
        $draw->removeStatus(Page::statusUnpublished);
        $draw->save();
        $draw = $this->api('pages')->getFresh($draw->id);
        $this->assertFalse($draw->isUnpublished());
        $this->assertStringContainsString(sprintf($this->t('The participation already ended on %s: nobody can take part any more.'), $this->module()->formatEnd(time() - 3600)), $this->notices(\ProcessWire\NoticeWarning::class));

        // the last manager of a published draw cannot be removed
        $draw->of(false);
        $draw->fpd_admin->removeAll();
        $this->validate($draw);
        $draw->save();
        $this->assertSame([$manager->id], array_map(fn($user) => $user->id, $this->module()->getManagers($this->api('pages')->getFresh($draw->id))));
        $this->assertStringContainsString($this->t('A published prize draw needs at least one prize draw manager with an email address: the prize draw managers were not changed.'), $this->notices(\ProcessWire\NoticeError::class));

        // without the page editor (API): no check
        $draw = $this->api('pages')->getFresh($draw->id);
        $draw->of(false);
        $draw->fpd_admin->removeAll();
        $draw->save();
        $this->assertSame([], $this->module()->getManagers($this->api('pages')->getFresh($draw->id)));
    }

    // ------------------------------------------------------------------ locks and values that stay

    /** The check with all fields of the draw; returns [errors, warnings] per field */
    private function validateAll(Page $draw): array
    {
        $this->api('notices')->removeAll();
        $form = $this->api('modules')->get('InputfieldForm');
        foreach (['fpd_start', 'fpd_end', 'fpd_prizes', 'fpd_question', 'fpd_answer_free', 'fpd_answer_options', 'fpd_correct_answers', 'fpd_extra_fields'] as $name) {
            $f = $this->api('modules')->get('InputfieldText');
            $f->attr('name', $name);
            $form->add($f);
        }
        (new \ReflectionMethod($this->module(), 'validateDraw'))->invoke($this->module(), $draw, $form);
        $errors = [];
        foreach ($form->children() as $f) {
            if ($messages = $f->getErrors(true)) {
                $errors[$f->attr('name')] = implode("\n", $messages);
            }
        }
        return [$errors, $this->notices(\ProcessWire\NoticeWarning::class)];
    }

    private function fresh(Page $draw): Page
    {
        $draw = $this->api('pages')->getFresh($draw->id);
        $draw->of(false);
        return $draw;
    }

    private function places(Page $draw): array
    {
        return array_map(fn($prize) => [$prize['from'], $prize['to']], array_values($this->module()->getPrizes($this->fresh($draw))));
    }

    /** Change the prizes like the page editor does: in memory, not saved yet */
    private function changePrizes(Page $draw, int $to): void
    {
        $prizes = $draw->getUnformatted('fpd_prizes');
        $first = $prizes->first();
        $last = $prizes->last();
        $last->of(false);
        $last->set('fpd_prize_to', $to);
        $prizes->remove($first);
        // a new item is a stored, hidden page first and is only published when the draw is saved
        $field = $this->api('fields')->get('fpd_prizes');
        $new = $field->type->getNextReadyPage($draw, $field, $prizes);
        $new->removeStatus(Page::statusHidden);
        $new->removeStatus(Page::statusUnpublished);
        $prizes->add($new);
        $new->set('fpd_prize_from', $to + 1);
        $new->set('fpd_prize_value', 5);
        $draw->trackChange('fpd_prizes');
    }

    public function testDatesAndPlacesAreLockedAfterTheDraw(): void
    {
        $draw = $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 3600]);
        $this->addParticipant($draw->id, 'locked@example.com');
        $draw = $this->fresh($draw);
        $draw->setAndSave('fpd_drawn_at', time() - 1800);
        $end = (int)$draw->getUnformatted('fpd_end');
        $this->assertTrue($this->module()->isDrawn($draw));

        $draw = $this->fresh($draw);
        $draw->set('fpd_end', time() + 7200);
        $this->changePrizes($draw, 9);
        [$errors] = $this->validateAll($draw);
        $this->assertSame(['fpd_end', 'fpd_prizes'], array_keys($errors));
        $draw->save();
        $this->assertSame($end, (int)$this->fresh($draw)->getUnformatted('fpd_end'));
        $this->assertSame([[1, 1], [2, 3]], $this->places($draw), 'changed, removed and new prizes are undone');

        // two prizes swap their places: the winners would get another prize
        $draw = $this->fresh($draw);
        $prizes = $draw->getUnformatted('fpd_prizes');
        foreach ([[$prizes->first(), 3, 3], [$prizes->last(), 1, 2]] as [$item, $from, $to]) {
            $item->of(false);
            $item->set('fpd_prize_from', $from);
            $item->set('fpd_prize_to', $to);
        }
        $this->assertSame(['fpd_prizes'], array_keys($this->validateAll($draw)[0]));
        $draw->save();
        $this->assertSame([[1, 1], [2, 3]], $this->places($draw));

        // texts and values of the prizes can still be corrected
        $draw = $this->fresh($draw);
        $item = $draw->getUnformatted('fpd_prizes')->first();
        $item->of(false);
        $item->set('fpd_prize_description', 'Corrected');
        $draw->set('fpd_end', $end - $end % 60); // the input in the editor has no seconds
        $this->assertSame([], $this->validateAll($draw)[0]);
        $this->assertSame($end, (int)$draw->getUnformatted('fpd_end'));

        // a new end by code: the form stays closed, nobody can join
        $draw = $this->fresh($draw);
        $draw->setAndSave('fpd_end', time() + 7200);
        $draw = $this->fresh($draw);
        $this->assertFalse($this->module()->registerParticipant($draw, ['firstname' => 'Late', 'lastname' => 'Person', 'email' => 'late@example.com']));
        $this->assertStringNotContainsString('<form', $this->module()->render($draw));
    }

    public function testQuestionIsLockedWithParticipants(): void
    {
        $draw = $this->createDraw(['fpd_question' => 'Capital?', 'fpd_answer_options' => "Graz\n*Wien\nLinz"]);
        $draw = $this->fresh($draw);
        $draw->set('fpd_answer_options', "*Graz\nWien\nLinz");
        $this->assertSame([], $this->validateAll($draw)[0], 'nobody has taken part');

        $this->addParticipant($draw->id, 'question@example.com');
        [$errors] = $this->validateAll($draw);
        $this->assertSame(['fpd_question'], array_keys($errors));
        $draw->save();
        $this->assertSame("Graz\n*Wien\nLinz", str_replace("\r", '', (string)$this->fresh($draw)->getUnformatted('fpd_answer_options')));

        $draw = $this->fresh($draw);
        $draw->set('fpd_question', 'What is the capital?');
        $draw->set('fpd_answer_options', "Graz\n*Wien (Vienna)\nLinz");
        $this->assertSame([], $this->validateAll($draw)[0], 'corrections of the texts');
        $draw->save();
        $this->assertSame('What is the capital?', (string)$this->fresh($draw)->getUnformatted('fpd_question'));
    }

    public function testPublishedDrawKeepsItsValues(): void
    {
        $draw = $this->fresh($this->createDraw(['fpd_question' => 'Capital?', 'fpd_answer_options' => "Graz\n*Wien", 'fpd_extra_fields' => 'City | text']));
        $end = (int)$draw->getUnformatted('fpd_end');
        $draw->set('fpd_end', '');
        $draw->set('fpd_answer_options', "Graz\nWien");
        $draw->set('fpd_extra_fields', 'Size | select');
        $this->changePrizes($draw, 5);
        [$errors] = $this->validateAll($draw);
        $this->assertSame(['fpd_end', 'fpd_prizes', 'fpd_answer_options', 'fpd_extra_fields'], array_keys($errors));
        $draw->save();
        $saved = $this->fresh($draw);
        $this->assertSame($end, (int)$saved->getUnformatted('fpd_end'));
        $this->assertSame("Graz\n*Wien", str_replace("\r", '', (string)$saved->getUnformatted('fpd_answer_options')));
        $this->assertSame('City | text', (string)$saved->getUnformatted('fpd_extra_fields'));
        $this->assertSame([[1, 1], [2, 3]], $this->places($draw));

        // a draft can be saved step by step
        $draw = $this->fresh($this->createDraw(['status' => Page::statusUnpublished, 'fpd_question' => 'Capital?', 'fpd_answer_options' => "Graz\n*Wien"]));
        $draw->set('fpd_answer_options', "Graz\nWien");
        $this->assertSame(['fpd_answer_options'], array_keys($this->validateAll($draw)[0]));
        $draw->save();
        $this->assertSame("Graz\nWien", str_replace("\r", '', (string)$this->fresh($draw)->getUnformatted('fpd_answer_options')));
    }

    public function testDateWarningsOfARunningDraw(): void
    {
        $draw = $this->fresh($this->createDraw());
        $past = $this->t('The end of the participation is now in the past: nobody can take part any more, and the winners can be drawn at once.');
        $draw->set('fpd_end', time() - 60);
        $this->assertStringNotContainsString($past, $this->validateAll($draw)[1], 'without participants');
        $this->addParticipant($draw->id, 'dates@example.com');
        [$errors, $warnings] = $this->validateAll($draw);
        $this->assertSame([], $errors);
        $this->assertStringContainsString($past, $warnings);

        $draw = $this->fresh($draw);
        $start = time() + 600;
        $draw->set('fpd_start', $start);
        $this->assertStringContainsString(sprintf($this->t('The start of the participation is now in the future, although there are already participants: the form is not shown until %s.'), $this->module()->formatDateTime($start)), $this->validateAll($draw)[1]);
    }

    public function testHints(): void
    {
        $draw = $this->fresh($this->createDraw(['status' => Page::statusUnpublished], [[1, 5000, 'Many']]));
        $draw->set('fpd_question', 'Capital?');
        $draw->set('fpd_answer_options', "*Wien\n*wien");
        $draw->set('fpd_extra_fields', "City | text | pflicht\nSize | select | S, S");
        [$errors, $warnings] = $this->validateAll($draw);
        $this->assertSame([], $errors);
        foreach ([
            sprintf($this->t('This prize draw has %d places, so just as many winners are drawn. Please check the field "To place".'), 5000),
            $this->t('All answers are marked as correct: everybody takes part in the draw.'),
            sprintf($this->t('Additional form fields, line %1$d: "%2$s" has no effect. A required field is marked with *.'), 1, 'pflicht'),
            sprintf($this->t('Additional form fields, line %1$d: the option "%2$s" is entered more than once.'), 2, 'S'),
        ] as $hint) {
            $this->assertStringContainsString($hint, html_entity_decode($warnings, ENT_QUOTES));
        }
        $draw->set('fpd_answer_free', 1);
        $draw->set('fpd_correct_answers', 'Wien, Vienna');
        $comma = $this->t('Several correct answers are separated by |. With a comma or semicolon the whole text counts as one answer.');
        $this->assertStringContainsString($comma, $this->validateAll($draw)[1]);
        foreach (['3,5', 'Wien|Vienna'] as $fine) {
            $draw->set('fpd_correct_answers', $fine);
            $this->assertStringNotContainsString($comma, $this->validateAll($draw)[1], $fine);
        }
    }

    public function testPublishingInThePageTree(): void
    {
        require_once $this->api('config')->paths->modules . 'Process/ProcessPageList/ProcessPageListActions.php';
        $userBefore = $this->api('user');
        $this->api('users')->setCurrentUser($this->api('users')->get('roles=superuser, include=all'));
        try {
            $actions = $this->api()->wire(new \ProcessWire\ProcessPageListActions());
            $draw = $this->fresh($this->createDraw(['status' => Page::statusUnpublished]));
            $result = $actions->processAction($draw, 'pub');
            $this->assertFalse($result['success']);
            $this->assertStringContainsString($this->t('The prize draw was not published: choose at least one prize draw manager with an email address first.'), $result['message']);
            $this->assertTrue($this->fresh($draw)->isUnpublished());

            $draw = $this->fresh($draw);
            $draw->fpd_admin->add($this->manager());
            $draw->save();
            $this->assertTrue($actions->processAction($this->fresh($draw), 'pub')['success']);
            $this->assertFalse($this->fresh($draw)->isUnpublished());
        } finally {
            $this->api('users')->setCurrentUser($userBefore);
        }
    }

    // ------------------------------------------------------------------ emails and names

    public function testUnknownPlaceholdersAreNotSent(): void
    {
        $draw = $this->createDraw();
        $this->addParticipant($draw->id, 'placeholder@example.com');
        foreach ([
            fn() => $this->module()->sendMessage($draw, ['subject' => [0 => 'Subject'], 'body' => [0 => 'Hello {fristname}']]),
            fn() => $this->module()->cancelDraw($draw, 'Sorry {name}'),
        ] as $send) {
            try {
                $send();
                $this->fail('sent');
            } catch (\ProcessWire\WireException $e) {
                $this->assertStringContainsString($this->t('Nothing was sent.'), $e->getMessage());
            }
        }
        $this->assertSame(0, (int)$this->fresh($draw)->getUnformatted('fpd_cancelled_at'));
    }
}
