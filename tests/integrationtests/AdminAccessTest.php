<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\HookEvent;
use ProcessWire\ProcessFrontendPrizeDraw;
use ProcessWire\User;
use ProcessWire\WirePermissionException;

/**
 * Access in the admin: superusers and the role prizedraw-admin see every prize draw, prize draw managers only the
 * draws they manage, nobody else any. Works with own test users and roles, which are removed afterwards.
 */
final class AdminAccessTest extends TestCase
{
    use SeedsDraw;

    private const MANAGER_ROLE = 'fpd-test-access-manager';

    private array $adminRolesBefore = [];
    private ?User $current = null;

    protected function setUp(): void
    {
        $this->pauseLazyCron();
        $this->current = $this->api('user');
        $this->adminRolesBefore = (array)$this->module()->get('adminRoles');
        $role = $this->api('roles')->get(self::MANAGER_ROLE);
        if (!$role->id) {
            $role = $this->api('roles')->add(self::MANAGER_ROLE);
            $role->addPermission('page-edit');
            $this->api('roles')->save($role);
        }
        $this->setAdminRoles([self::MANAGER_ROLE]);
    }

    private function setAdminRoles(array $roles): void
    {
        $this->module()->set('adminRoles', $roles);
        // as after saving the module configuration: the users that can be chosen as manager
        (new \ReflectionMethod($this->module(), 'updateFieldSettings'))->invoke($this->module());
    }

    protected function tearDown(): void
    {
        $this->api('users')->setCurrentUser($this->current);
        $this->resumeLazyCron();
        $this->removeSeeds();
        foreach ($this->api('users')->find('name^=fpd-test-access-, include=all') as $user) {
            $this->api('users')->delete($user);
        }
        $this->setAdminRoles($this->adminRolesBefore);
    }

    public static function tearDownAfterClass(): void
    {
        $roles = \ProcessWire\wire('roles');
        $role = $roles->get(self::MANAGER_ROLE);
        if ($role->id) {
            $roles->delete($role);
        }
    }

    private function user(string $name, array $roles): User
    {
        $user = $this->api('users')->add('fpd-test-access-' . $name . '-' . bin2hex(random_bytes(3)));
        $user->of(false);
        $user->email = $name . '@example.com';
        foreach ($roles as $role) {
            $user->addRole($role);
        }
        $this->api('users')->save($user);
        return $this->api('users')->get($user->id);
    }

    private function as(User $user): void
    {
        $this->api('users')->setCurrentUser($user);
    }

    public function testRoleAndTemplateAccessAreInstalled(): void
    {
        $role = $this->api('roles')->get(FrontendPrizeDraw::ADMIN_ROLE);
        $this->assertGreaterThan(0, $role->id, 'the role is created on install and update');
        foreach (['page-edit', 'page-delete', FrontendPrizeDraw::PRIVACY_PERMISSION] as $name) {
            $this->assertTrue($role->hasPermission($name), $name);
        }
        $template = $this->api('templates')->get(FrontendPrizeDraw::TEMPLATE);
        $this->assertSame(1, (int)$template->useRoles, 'own access settings');
        $this->assertTrue($template->roles->has($role));
        $this->assertContains((int)$role->id, array_map('intval', (array)$template->editRoles));
        $this->assertContains((int)$role->id, array_map('intval', (array)$template->createRoles));
    }

    public function testAdministratorsManagersAndOthers(): void
    {
        $module = $this->module();
        $admin = $this->user('admin', [FrontendPrizeDraw::ADMIN_ROLE]);
        $manager = $this->user('manager', [self::MANAGER_ROLE]);
        $other = $this->user('other', [self::MANAGER_ROLE]);
        $own = $this->createDraw(['fpd_admin' => $manager]);
        $foreign = $this->createDraw(['fpd_admin' => $other]);
        $own = $this->api('pages')->getFresh($own->id);
        $foreign = $this->api('pages')->getFresh($foreign->id);
        $parent = $module->getDrawsParent();
        $data = fn(User $user) => ['wire' => $this->api(), 'page' => $parent, 'user' => $user, 'info' => []];

        // the module: who may open which draw
        $this->assertTrue($module->isPrizeDrawAdmin($admin));
        $this->assertFalse($module->isPrizeDrawAdmin($manager));
        $this->assertTrue($module->canAccessDraw($own, $admin) && $module->canAccessDraw($foreign, $admin), 'the role: every draw');
        $this->assertTrue($module->canAccessDraw($own, $manager), 'the manager: own draw');
        $this->assertFalse($module->canAccessDraw($foreign, $manager), 'the manager: not the draw of somebody else');
        $ids = $module->getAccessibleDraws($manager)->explode('id');
        $this->assertContains($own->id, $ids);
        $this->assertNotContains($foreign->id, $ids);
        $this->assertTrue(ProcessFrontendPrizeDraw::hasAccess($data($admin)));
        $this->assertTrue(ProcessFrontendPrizeDraw::hasAccess($data($manager)), 'managers open the admin page (only their draws)');
        $nobody = $this->user('nobody', [self::MANAGER_ROLE]);
        $this->assertFalse(ProcessFrontendPrizeDraw::hasAccess($data($nobody)), 'no draw: no access');
        $this->assertFalse(ProcessFrontendPrizeDraw::hasAccess($data($this->api('users')->getGuestUser())));
        $this->assertTrue($module->canHandlePrivacyRequests($admin));
        $this->assertFalse($module->canHandlePrivacyRequests($manager), 'data protection requests concern all draws');

        // without the allowed role a chosen manager has no access any more
        $module->set('adminRoles', ['fpd-no-such-role']);
        $this->assertFalse($module->canAccessDraw($own, $manager));
        $module->set('adminRoles', [self::MANAGER_ROLE]);

        // page editor: edit, delete, add
        $this->as($manager);
        $this->assertTrue($own->editable(), 'the manager edits the own draw');
        $this->assertFalse($foreign->editable(), 'but not other draws');
        $this->assertFalse($own->deleteable(), 'the manager does not delete draws');
        $this->assertFalse($parent->addable(), 'the manager does not add draws');
        $this->assertTrue($own->editable('title'), 'the other fields of the own draw');
        $this->assertFalse($own->editable('fpd_admin'), 'but not the managers: no access for other users');
        $inputfield = $this->api('fields')->get('fpd_admin')->getInputfield($own);
        $this->assertSame(\ProcessWire\Inputfield::collapsedNoLocked, (int)$inputfield->collapsed, 'shown, not changeable');
        $this->as($admin);
        $this->assertTrue($own->editable() && $foreign->editable(), 'the role edits every draw');
        $this->assertTrue($foreign->deleteable(), 'and can delete them');
        $this->assertTrue($parent->addable(), 'and add new ones');
        $this->assertTrue($own->editable('fpd_admin'), 'and choose the managers');
        $this->as($other);
        $this->assertFalse($own->editable());

        // drafts: the preview only for users with access to the draw
        $own->addStatus(\ProcessWire\Page::statusUnpublished);
        $this->as($manager);
        $this->assertTrue($module->isVisible($own));
        $this->as($other);
        $this->assertFalse($module->isVisible($own));
        $own->removeStatus(\ProcessWire\Page::statusUnpublished);
    }

    /** Technical supervision: copies of the manager emails, access to every draw, never shown as manager */
    public function testTechnicalSupervision(): void
    {
        $module = $this->module();
        $before = $module->get('supervisor');
        $mails = [];
        $hook = $this->api()->addHookBefore('WireMail::send', function (HookEvent $event) use (&$mails) {
            $event->replace = true;
            $event->return = 1;
            $mails[] = $event->object;
        }, ['priority' => 200]);
        try {
            $supervisor = $this->user('supervisor', [self::MANAGER_ROLE]);
            $manager = $this->user('manager', [self::MANAGER_ROLE]);
            $guestOnly = $this->user('guestonly', []);
            $draw = $this->api('pages')->getFresh($this->createDraw(['fpd_admin' => $manager])->id);
            $parent = $module->getDrawsParent();

            $this->assertTrue($module->canBeSupervisor($supervisor));
            $this->assertFalse($module->canBeSupervisor($guestOnly), 'only guest: not possible');
            $this->assertFalse($module->isPrizeDrawAdmin($supervisor), 'not chosen yet');
            $module->set('supervisor', $guestOnly->id);
            $this->assertNull($module->getSupervisor(), 'a user who cannot be chosen counts as none');

            $module->set('supervisor', (string)$supervisor->id);
            $this->assertSame($supervisor->id, $module->getSupervisor()->id);
            $this->assertTrue($module->isPrizeDrawAdmin($supervisor));
            $this->assertTrue($module->canAccessDraw($draw, $supervisor), 'every draw');
            $this->assertTrue(ProcessFrontendPrizeDraw::hasAccess(['wire' => $this->api(), 'page' => $parent, 'user' => $supervisor, 'info' => []]));
            $this->assertTrue($module->canHandlePrivacyRequests($supervisor));
            $this->assertSame([$manager->id], array_map(fn($user) => $user->id, $module->getManagers($draw)), 'not a manager');
            $this->as($supervisor);
            $this->assertTrue($draw->editable(), 'page editor');
            $this->as($this->current);

            // the emails to the managers: a copy with a note
            $this->assertTrue($module->notifyCancelled($draw, 0));
            $to = array_map(fn($mail) => array_key_first($mail->to), $mails);
            $this->assertSame(['manager@example.com', 'supervisor@example.com'], $to);
            $note = $this->t('You get a copy of this email as technical supervision of the prize draws.');
            $this->assertStringNotContainsString($note, $mails[0]->body);
            $this->assertStringContainsString($note, $mails[1]->body);
            $this->assertStringContainsString($supervisor->name, $mails[1]->body, 'greeted by name');

            // cannot be a manager at the same time: removed from the managers of a draw, not offered in the field
            $this->assertStringContainsString('id!=' . $supervisor->id, $module->getManagerSelector());
            $draw2 = $this->api('pages')->getFresh($this->createDraw(['fpd_admin' => $supervisor])->id);
            $this->assertSame([], $module->getManagers($draw2), 'removed on saving');
            $this->assertSame([], $module->drawsManagedBy((int)$supervisor->id));
            $draw->of(false);
            $draw->fpd_admin->add($supervisor);
            $draw->save();
            $this->assertSame([$manager->id], array_map(fn($user) => $user->id, $module->getManagers($this->api('pages')->getFresh($draw->id))), 'also when added later');

            // and the other way round: a manager cannot become the technical supervision
            $modules = $this->api('modules');
            $config = $modules->getConfig('FrontendPrizeDraw');
            try {
                $modules->saveConfig('FrontendPrizeDraw', array_merge($config, ['supervisor' => (string)$manager->id]));
                $this->assertSame((int)$supervisor->id, (int)($modules->getConfig('FrontendPrizeDraw')['supervisor'] ?? 0), 'not saved: the previous technical supervision stays');
                $this->assertSame([(string)$draw->getUnformatted('title')], $module->drawsManagedBy((int)$manager->id));
            } finally {
                $modules->saveConfig('FrontendPrizeDraw', $config);
                $module->set('supervisor', (string)$supervisor->id);
            }

            // a draw without managers: the copy, but no manager was informed
            $mails = [];
            $draw3 = $this->api('pages')->getFresh($this->createDraw()->id);
            $this->assertFalse($module->notifyCancelled($draw3, 0));
            $this->assertCount(1, $mails);
        } finally {
            $this->api()->removeHook($hook);
            $module->set('supervisor', $before);
        }
    }

    public function testManagementPageOnlyWithAccess(): void
    {
        $manager = $this->user('manager', [self::MANAGER_ROLE]);
        $own = $this->createDraw(['fpd_admin' => $manager]);
        $foreign = $this->createDraw();
        $process = $this->api('modules')->getModule('ProcessFrontendPrizeDraw', ['noPermissionCheck' => true]);
        $requested = new \ReflectionMethod($process, 'getRequestedDraw');
        $input = $this->api('input');
        $this->as($manager);
        try {
            $input->get->id = $own->id;
            $this->assertSame($own->id, $requested->invoke($process)->id);
            $input->get->id = $foreign->id;
            try {
                $requested->invoke($process);
                $this->fail('no access to the draw of somebody else');
            } catch (WirePermissionException $e) {
                $this->assertSame($this->t('You do not have access to this prize draw.', [], 'ProcessFrontendPrizeDraw.module'), $e->getMessage());
            }
            foreach (['executePartners', 'executeReport'] as $method) {
                try {
                    $process->$method();
                    $this->fail("$method: only for administrators");
                } catch (WirePermissionException $e) {
                    $this->assertNotSame('', $e->getMessage());
                }
            }
            $overview = $process->execute();
            $this->assertStringContainsString('./draw/?id=' . $own->id . '"', $overview, 'the own draw in the list');
            $this->assertStringNotContainsString('./draw/?id=' . $foreign->id . '"', $overview, 'not the others');
            $this->assertStringContainsString('/statistics/"', $overview, 'menu: statistics');
            foreach (['/partners/"', '/privacy/"', 'module/edit'] as $link) {
                $this->assertStringNotContainsString($link, $overview, "not in the menu: $link");
            }
            $statistics = $process->executeStatistics();
            $this->assertStringNotContainsString('data-fpd-prizevalues=', $statistics, 'no prize values');
            $this->assertStringNotContainsString('report/"', $statistics, 'no reports');
            $this->assertStringNotContainsString('page/add/', $overview, 'no new draws');

            // the module configuration: only superusers
            $access = new \ReflectionMethod($this->module(), 'hookModuleConfigAccess');
            $id = (string)$this->api('modules')->getModuleID('FrontendPrizeDraw');
            // GET, POST (ProcessModule prefers it), another spelling and the id of the module
            foreach ([['FrontendPrizeDraw', null], ['ProcessFrontendPrizeDraw', null], ['InputfieldText', 'FrontendPrizeDraw'],
                [null, 'FrontendPrizeDraw'], ['frontendprizedraw', null], [$id, null], ['InputfieldText', $id]] as [$getName, $postName]) {
                $input->get->name = $getName;
                $input->post->name = $postName;
                try {
                    $access->invoke($this->module(), new HookEvent());
                    $this->fail("no module configuration: GET $getName, POST $postName");
                } catch (WirePermissionException $e) {
                    $this->assertNotSame('', $e->getMessage());
                }
            }
            $input->get->name = 'InputfieldText';
            $input->post->name = null;
            $access->invoke($this->module(), new HookEvent()); // other modules: decided by ProcessWire
        } finally {
            $input->post->name = null;
            $input->get->id = null;
            $input->get->name = null;
        }
    }
}
