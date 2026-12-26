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
}
