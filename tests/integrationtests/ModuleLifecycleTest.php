<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use FrontendPrizeDraw\ParticipantRepository;
use PHPUnit\Framework\TestCase;
use ProcessWire\FrontendPrizeDraw;

/**
 * Installing and uninstalling both modules.
 *
 * The first test checks the "installs"/"requires" chain and changes nothing.
 * The second one really uninstalls and installs the modules again. That DELETES ALL PRIZE DRAWS AND PARTICIPANTS,
 * so it only runs when PW_LIFECYCLE=1 is set AND the site has no prize draw (use a development installation).
 */
final class ModuleLifecycleTest extends TestCase
{
    use SeedsDraw;

    protected function tearDown(): void
    {
        // whatever a test did: the modules are installed again afterwards
        $modules = $this->api('modules');
        if (!$modules->isInstalled('FrontendPrizeDraw')) {
            $modules->refresh();
            $modules->install('FrontendPrizeDraw');
        }
    }

    public function testTheMainModuleInstallsTheAdminModule(): void
    {
        $modules = $this->api('modules');
        $this->assertSame(['ProcessFrontendPrizeDraw'], array_values($modules->getModuleInfo('FrontendPrizeDraw')['installs']));
        $this->assertStringContainsString('FrontendPrizeDraw', (string)json_encode($modules->getModuleInfo('ProcessFrontendPrizeDraw')['requires']));
    }

    public function testLazyCronIsRequired(): void
    {
        $modules = $this->api('modules');
        // the module info of the file, not the cached one (ProcessWire updates its cache only on Modules > Refresh)
        $this->assertContains('LazyCron', FrontendPrizeDraw::getModuleInfo()['requires']);
        $this->assertTrue($modules->isInstalled('LazyCron'), 'LazyCron runs the scheduled tasks');
    }

    public function testUninstallAndInstallAgain(): void
    {
        if (getenv('PW_LIFECYCLE') !== '1') {
            $this->markTestSkipped('Uninstalls the modules for real: set PW_LIFECYCLE=1 and use a site without prize draws.');
        }
        $draws = $this->api('pages')->count('template=' . FrontendPrizeDraw::TEMPLATE . ', include=all');
        if ($draws) {
            $this->markTestSkipped("The site has $draws prize draw(s): uninstalling would delete them.");
        }

        $modules = $this->api('modules');
        $database = $this->api('database');
        $tableExists = fn(): bool => (bool)$database->query("SHOW TABLES LIKE '" . ParticipantRepository::TABLE . "'")->fetchColumn();

        $modules->uninstall('FrontendPrizeDraw');
        $this->api('pages')->uncacheAll(); // like a new request: the deleted role is still in the cache
        $this->assertFalse($modules->isInstalled('FrontendPrizeDraw'));
        $this->assertFalse($modules->isInstalled('ProcessFrontendPrizeDraw'), 'the admin module is removed with the main module');
        $this->assertNull($this->api('templates')->get(FrontendPrizeDraw::TEMPLATE));
        $this->assertNull($this->api('fields')->get('fpd_prizes'));
        $this->assertFalse($tableExists());
        $this->assertSame(0, (int)$this->api('roles')->get(FrontendPrizeDraw::ADMIN_ROLE)->id, 'the role is removed');

        // one call installs both modules
        $modules->refresh();
        $modules->install('FrontendPrizeDraw');
        $this->assertTrue($modules->isInstalled('ProcessFrontendPrizeDraw'));
        $this->assertNotNull($this->api('templates')->get(FrontendPrizeDraw::TEMPLATE));
        $this->assertTrue($tableExists());
        $days = $this->api('fields')->get('fpd_report_days');
        $this->assertCount(7, $days->type->getOptions($days), 'the weekdays of the statistics email are there at once, not only after an update');
        $this->assertGreaterThan(0, (int)$this->api('roles')->get(FrontendPrizeDraw::ADMIN_ROLE)->id, 'the role is created again');
        $this->assertGreaterThan(0, $this->createDraw()->id);
        $this->removeSeeds();
    }
}
