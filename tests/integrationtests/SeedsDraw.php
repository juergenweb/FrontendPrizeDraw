<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use FrontendPrizeDraw\ParticipantRepository;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;

/**
 * Creates test draws and participants and removes them again.
 * All test pages are named "fpd-test-..."; removeSeeds() also removes left-overs of earlier, interrupted runs.
 */
trait SeedsDraw
{
    protected function api(?string $name = null)
    {
        return \FrontendPrizeDrawTestWire::api($name);
    }

    protected function module(): FrontendPrizeDraw
    {
        return $this->api('modules')->get('FrontendPrizeDraw');
    }

    /**
     * Set the contact data for privacy notices of FrontendForms for the test (runtime values, not saved)
     * @param array $values operator, privacyofficer, authority => text; missing ones are empty in every language
     * @return array the values before, for restoreFrontendFormsContacts()
     */
    protected function setFrontendFormsContacts(array $values = []): array
    {
        $frontendForms = $this->api('modules')->get('FrontendForms');
        $languages = $this->api('languages');
        $saved = [];
        foreach (['operator', 'privacyofficer', 'authority'] as $name) {
            $keys = ["input_$name"];
            foreach ($languages ?: [] as $language) {
                $keys[] = "input_{$name}__$language->id";
            }
            foreach ($keys as $i => $key) {
                $saved[$key] = $frontendForms->get($key);
                $frontendForms->set($key, $i === 0 ? ($values[$name] ?? '') : '');
            }
        }
        return $saved;
    }

    /** Restore the values returned by setFrontendFormsContacts() */
    protected function restoreFrontendFormsContacts(array $saved): void
    {
        foreach ($saved as $key => $value) {
            $this->api('modules')->get('FrontendForms')->set($key, $value);
        }
    }

    /** Heartbeat of the cron job before pauseLazyCron() (false: not paused) */
    private mixed $heartbeatBeforePause = false;

    /**
     * Keep the scheduled tasks of OTHER requests away from the test: while the site is open in the browser, LazyCron
     * runs the mail queue on page views and holds its lock (then the test sends nothing) or sends the queued emails of
     * the test draws. A fresh heartbeat of the cron job makes LazyCron pause; then wait until a running batch is done.
     */
    protected function pauseLazyCron(): void
    {
        $cache = $this->api('cache');
        $this->heartbeatBeforePause = $cache->get(FrontendPrizeDraw::CACHE_HEARTBEAT);
        $cache->save(FrontendPrizeDraw::CACHE_HEARTBEAT, time(), \ProcessWire\WireCache::expireNever);
        $file = $this->api('config')->paths->cache . 'FrontendPrizeDraw-mailqueue.lock';
        for ($i = 0; $i < 120 && is_file($file); $i++) {
            $handle = @fopen($file, 'c');
            if (!$handle) {
                break;
            }
            $free = flock($handle, LOCK_EX | LOCK_NB);
            if ($free) {
                flock($handle, LOCK_UN);
            }
            fclose($handle);
            if ($free) {
                break;
            }
            usleep(500000); // another request is sending a batch right now
        }
    }

    /** The heartbeat as before pauseLazyCron() */
    protected function resumeLazyCron(): void
    {
        if ($this->heartbeatBeforePause === false) {
            return;
        }
        $cache = $this->api('cache');
        $this->heartbeatBeforePause === null
            ? $cache->delete(FrontendPrizeDraw::CACHE_HEARTBEAT)
            : $cache->save(FrontendPrizeDraw::CACHE_HEARTBEAT, $this->heartbeatBeforePause, \ProcessWire\WireCache::expireNever);
        $this->heartbeatBeforePause = false;
    }

    /**
     * A text of the module in the language of the test run (the site may translate the module, e.g. German as default language)
     * @param string $text English source text
     * @param array $values placeholders {name} => value
     */
    protected function t(string $text, array $values = [], string $module = 'FrontendPrizeDraw.module'): string
    {
        $file = $this->api('config')->paths->get('FrontendPrizeDraw') . $module;
        $translated = html_entity_decode((string)\ProcessWire\__($text, $file), ENT_QUOTES, 'UTF-8');
        foreach ($values as $name => $value) {
            $translated = str_replace('{' . $name . '}', (string)$value, $translated);
        }
        return $translated;
    }

    /** A text of the admin module (ProcessFrontendPrizeDraw) in the language of the test run */
    protected function tAdmin(string $text, array $values = []): string
    {
        return $this->t($text, $values, 'ProcessFrontendPrizeDraw.module');
    }

    /** The line of a translated text that contains the placeholder {$key}, with the values filled in */
    protected function tLine(string $text, string $key, array $values): string
    {
        foreach (explode("\n", $this->t($text)) as $line) {
            if (str_contains($line, '{' . $key . '}')) {
                $map = [];
                foreach ($values as $name => $value) {
                    $map['{' . $name . '}'] = (string)$value;
                }
                return strtr($line, $map);
            }
        }
        $this->fail("no line with {{$key}} in: $text");
    }

    /** The first line of a translated text without placeholders */
    protected function tFirstFixedLine(string $text): string
    {
        foreach (explode("\n", $this->t($text)) as $line) {
            if (trim($line) !== '' && !str_contains($line, '{')) {
                return $line;
            }
        }
        $this->fail("no line without placeholders in: $text");
    }

    protected function createDraw(array $values = [], ?array $prizes = null): Page
    {
        $pages = $this->api('pages');
        $page = new Page();
        $page->template = FrontendPrizeDraw::TEMPLATE;
        $page->parent = $this->module()->getDrawsParent();
        $page->name = 'fpd-test-' . bin2hex(random_bytes(4));
        $page->title = 'FrontendPrizeDraw test';
        $page->fpd_start = time() - 3600;
        $page->fpd_end = time() + 3600;
        foreach ($values as $key => $value) $page->set($key, $value);
        $pages->save($page);
        if ($prizes === null) {
            $prizes = [[1, null, '1st prize'], [2, 3, '2nd <a href="https://example.com">prize</a>']];
        }
        foreach ($prizes as [$from, $to, $description]) {
            $this->addPrize($page, $from, $to, $description);
        }
        // load the draw again, as every other request would see it
        return $pages->getFresh($page->id);
    }

    /** Add a prize (repeater item) to a draw */
    protected function addPrize(Page $draw, int $from, ?int $to, string $description, int $value = 100): void
    {
        $draw->of(false);
        $item = $draw->fpd_prizes->getNew();
        $item->fpd_prize_from = $from;
        $item->fpd_prize_to = $to;
        $item->fpd_prize_description = $description;
        $item->fpd_prize_value = $value;
        $item->save();
        // getNew() already added the item to the repeater value: adding it again would list it twice
        $draw->save('fpd_prizes');
    }

    protected function addParticipant(int $drawId, string $email, int $status = ParticipantRepository::STATUS_CONFIRMED): void
    {
        $query = $this->api('database')->prepare('INSERT INTO `' . ParticipantRepository::TABLE . '`
            (draw_id, email, firstname, lastname, status, created) VALUES (:draw, :email, :first, :last, :status, NOW())');
        $query->execute([':draw' => $drawId, ':email' => $email, ':first' => 'Test', ':last' => 'Person', ':status' => $status]);
    }

    /** @var array|null the list of partner companies before the test (restored by removeSeeds) */
    private ?array $partnersBefore = null;

    /**
     * Add a partner company for the test (the list is restored by removeSeeds())
     * @return int id of the partner
     */
    protected function addPartner(string $name, string $address = "Teststraße 1\n4020 Linz", string $email = '', array $contact = []): int
    {
        $module = $this->module();
        if ($this->partnersBefore === null) {
            $this->partnersBefore = ['partnerCompanies' => $module->get('partnerCompanies'), 'partnerNextId' => $module->get('partnerNextId')];
            $module->set('partnerCompanies', []); // the test starts without the partners of the site
        }
        return $module->savePartner(['name' => $name, 'address' => $address, 'email' => $email] + $contact);
    }

    /** A prize sent by a partner company */
    protected function setPrizePartner(Page $item, int $partnerId): void
    {
        $item->of(false);
        $item->set('fpd_prize_bypartner', 1);
        $item->set('fpd_prize_partner_ref', $partnerId);
        $item->save();
    }

    protected function restorePartners(): void
    {
        if ($this->partnersBefore === null) {
            return;
        }
        $module = $this->module();
        foreach ($this->partnersBefore as $key => $value) {
            $module->set($key, $value);
            $this->api('modules')->saveConfig($module, $key, $value);
        }
        $this->partnersBefore = null;
    }

    protected function removeSeeds(): void
    {
        $this->restorePartners();
        $pages = $this->api('pages');
        foreach ($pages->find('template=' . FrontendPrizeDraw::TEMPLATE . ', name^=fpd-test-, include=all') as $page) {
            $pages->delete($page, true); // the module hook removes the participants as well
        }
    }
}
