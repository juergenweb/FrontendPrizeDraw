<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ProcessWire\FieldtypeRepeater;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\InputfieldMarkup;
use ProcessWire\InputfieldSelect;
use ProcessWire\Page;
use ProcessWire\WireException;

/**
 * Partner companies of the prize draw management: the list, the choice at the prize, the setup check of a prize draw
 * and the takeover of the partner texts of older versions. Only test draws; the list of partners is restored.
 */
final class PartnerCompaniesTest extends TestCase
{
    use SeedsDraw;

    protected function setUp(): void
    {
        $this->pauseLazyCron();
    }

    protected function tearDown(): void
    {
        $this->resumeLazyCron();
        $this->removeSeeds();
    }

    private function firstItem(Page $draw): Page
    {
        return $this->module()->getPrizes($draw)[0]['item'];
    }

    public function testPartnersAreSavedAndChecked(): void
    {
        $module = $this->module();
        $suffix = bin2hex(random_bytes(3));
        $id = $this->addPartner("Zeta $suffix", "Hauptstraße 9\n4020 Linz", 'zeta@example.com');
        $other = $this->addPartner("Alpha $suffix");
        $this->assertGreaterThan($id, $other, 'new ids');
        $this->assertSame(['id' => $id, 'name' => "Zeta $suffix", 'address' => "Hauptstraße 9\n4020 Linz", 'email' => 'zeta@example.com',
            'salutation' => '', 'firstname' => '', 'lastname' => ''], $module->getPartner($id));
        $names = array_column($module->getPartners(), 'name');
        $this->assertLessThan(array_search("Zeta $suffix", $names, true), array_search("Alpha $suffix", $names, true), 'sorted by name');
        $this->assertSame("Zeta $suffix\nHauptstraße 9\n4020 Linz", FrontendPrizeDraw::partnerText($module->getPartner($id)));

        foreach ([['name' => ' ', 'address' => 'A'], ['name' => "zeta $suffix", 'address' => 'A'], ['name' => 'X', 'address' => 'A', 'email' => 'no-address'], ['name' => 'Without address'], ['name' => 'Spaces only', 'address' => " \n "]] as $data) {
            try {
                $module->savePartner($data);
                $this->fail('not valid: ' . json_encode($data));
            } catch (WireException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        // contact person: salutation of the emails
        $this->assertSame($this->t('Hello,'), $module->partnerGreeting($module->getPartner($id)), 'without a contact person');
        $module->savePartner(['name' => "Zeta $suffix", 'address' => 'A', 'salutation' => 'ms', 'firstname' => 'Erika', 'lastname' => 'Muster', 'email' => 'zeta@example.com'], $id);
        $partner = $module->getPartner($id);
        $this->assertSame(['ms', 'Erika', 'Muster'], [$partner['salutation'], $partner['firstname'], $partner['lastname']]);
        $this->assertSame(sprintf($this->t('Hello Ms %s,'), 'Muster'), $module->partnerGreeting($partner));
        $this->assertSame(sprintf($this->t('Ms %s'), 'Erika Muster'), $module->partnerContactName($partner));
        $this->assertSame(sprintf($this->t('Hello Mr %s,'), 'Muster'), $module->partnerGreeting(['salutation' => 'mr', 'lastname' => 'Muster']));
        $this->assertSame(sprintf($this->t('Hello %s,'), 'Erika Muster'), $module->partnerGreeting(['salutation' => '', 'firstname' => 'Erika', 'lastname' => 'Muster']), 'no salutation: the full name');
        $this->assertSame(sprintf($this->t('Hello %s,'), 'Erika'), $module->partnerGreeting(['salutation' => 'mr', 'firstname' => 'Erika']), 'salutation without last name: the first name');
        $module->savePartner(['name' => "Zeta $suffix", 'address' => 'A', 'salutation' => 'xx'], $id);
        $this->assertSame('', $module->getPartner($id)['salutation'], 'only known salutations');
        $module->savePartner(['name' => "Zeta $suffix", 'address' => 'Neue Straße 1', 'email' => ''], $id);
        $this->assertSame(['Neue Straße 1', ''], [$module->getPartner($id)['address'], $module->getPartner($id)['email']], 'changed, same name allowed for itself');

        // used by a prize: cannot be deleted
        $draw = $this->createDraw();
        $this->setPrizePartner($this->firstItem($draw), $id);
        $draw = $this->api('pages')->getFresh($draw->id);
        $this->assertSame([(int)$draw->id], array_keys($module->getPartnerUsage($id)));
        $prize = $module->getPrizes($draw)[0];
        $this->assertSame([$id, "Zeta $suffix\nNeue Straße 1", ''], [$prize['partner_id'], $prize['partner'], $prize['partner_email']]);
        $this->assertSame("Zeta $suffix", $module->prizePartner($draw, 1));
        $this->assertFalse($module->deletePartner($id));
        $this->assertTrue($module->deletePartner($other));
        $this->assertNull($module->getPartner($other));
        $this->assertGreaterThan($other, $this->addPartner("Beta $suffix"), 'ids are not used again');

        // the checkbox alone is not enough, without shipping no partner
        $item = $this->firstItem($draw);
        $item->of(false);
        $item->set('fpd_prize_noshipping', 1);
        $item->save();
        $this->assertSame('', $module->getPrizes($this->api('pages')->getFresh($draw->id))[0]['partner']);
    }

    public function testChoiceAtThePrize(): void
    {
        $module = $this->module();
        $draw = $this->createDraw();
        $item = $this->firstItem($draw);
        $field = $this->api('fields')->get('fpd_prize_partner_ref');

        // no partners yet: a hint with the link to the form on the page of the partners
        $this->addPartner('Placeholder ' . bin2hex(random_bytes(3))); // remembers the list for the restore
        $module->set('partnerCompanies', []);
        $inputfield = $field->getInputfield($item);
        $this->assertInstanceOf(InputfieldMarkup::class, $inputfield);
        $this->assertStringContainsString($module->getPartnersUrl(FrontendPrizeDraw::PARTNER_FORM_ANCHOR), $inputfield->markupText);
        $this->assertStringContainsString("#" . FrontendPrizeDraw::CARD_ANCHOR . FrontendPrizeDraw::PARTNER_FORM_ANCHOR, $inputfield->markupText);
        $inputfield->attr("value", "98765");
        $this->assertStringNotContainsString("98765", $inputfield->render(), "only the hint, not the stored id");
        $this->assertStringContainsString('fpd_prize_bypartner=1', (string)$inputfield->showIf, 'only with the checkbox');

        // with partners: a select
        $id = $this->addPartner('Muster ' . bin2hex(random_bytes(3)), "Hauptstraße 9\n4020 Linz", 'muster@example.com');
        $this->setPrizePartner($item, $id);
        $item = $this->firstItem($this->api('pages')->getFresh($draw->id));
        $inputfield = $field->getInputfield($item);
        $this->assertInstanceOf(InputfieldSelect::class, $inputfield);
        $this->assertArrayHasKey((string)$id, $inputfield->getOptions());
        $this->assertSame((string)$id, (string)$inputfield->attr('value'));
        $this->assertStringContainsString('muster@example.com', $inputfield->getOptions()[(string)$id]);
    }

    public function testSetupCheckOfADraw(): void
    {
        $module = $this->module();
        $before = [];
        foreach (['trackShipping', 'adminRoles', 'supervisor'] as $key) {
            $before[$key] = $module->get($key);
        }
        try {
            $module->set('trackShipping', 1);
            // independent of the configuration of the site: the admin of the last check must be allowed as manager
            $module->set('adminRoles', []);
            $module->set('supervisor', 0);
            $draw = $this->createDraw(['fpd_end' => time() - 7200]);
            $item = $this->firstItem($draw);
            $item->of(false);
            $item->set('fpd_prize_bypartner', 1);
            $item->save();
            $draw = $this->api('pages')->getFresh($draw->id);
            $this->addPartner('Placeholder ' . bin2hex(random_bytes(3)));
            $checks = $module->getDrawChecks($draw);
            $texts = array_column($checks, 'text');
            $this->assertContains($this->t('No prize draw manager with an email address is chosen: nobody gets the emails about this prize draw.'), $texts);
            $this->assertContains($this->t('The end of the participation is not after its start.'), $texts);
            $label = $module->getPrizeLabel(1, null);
            $missing = array_values(array_filter($checks, fn($check) => $check['text'] === sprintf($this->t('The %s is sent by a partner company, but no partner company is chosen.'), $label)));
            $this->assertCount(1, $missing);
            $this->assertSame('fpd_prize_partner_ref_repeater' . $item->id, $missing[0]['field'], 'the link goes to the field of the prize');

            // no partners at all: the link to the page of the partners
            $module->set('partnerCompanies', []);
            $checks = $module->getDrawChecks($draw);
            $none = array_values(array_filter($checks, fn($check) => $check['text'] === sprintf($this->t('The %s is sent by a partner company, but no partner companies have been created yet.'), $label)));
            $this->assertSame($module->getPartnersUrl(FrontendPrizeDraw::PARTNER_FORM_ANCHOR), $none[0]['url']);

            // a partner without email address: a note
            $name = 'Without email ' . bin2hex(random_bytes(3));
            $this->setPrizePartner($this->firstItem($draw), $this->addPartner($name));
            $checks = $module->getDrawChecks($this->api('pages')->getFresh($draw->id));
            $note = array_values(array_filter($checks, fn($check) => $check['level'] === 'info'));
            $this->assertSame(sprintf($this->t('The partner company %s has no email address: the data of the winners can only be transmitted by yourself.'), $name), $note[0]['text']);

            // everything set up
            $fine = $this->createDraw(['fpd_admin' => $this->api('users')->get('admin')]);
            $this->api('users')->get('admin')->email || $this->markTestIncomplete('the admin has no email address');
            $this->assertSame([], $module->getDrawChecks($fine));
        } finally {
            foreach ($before as $key => $value) {
                $module->set($key, $value);
            }
        }
    }

    /** Partner texts at the prizes of older versions become partner companies, the old fields are removed */
    public function testOldPartnerTextsAreTakenOver(): void
    {
        $module = $this->module();
        $fields = $this->api('fields');
        $repeater = $fields->get('fpd_prizes');
        /** @var FieldtypeRepeater $type */
        $type = $repeater->type;
        $fieldgroup = $type->_getRepeaterTemplate($repeater)->fieldgroup;
        $this->addPartner('Placeholder ' . bin2hex(random_bytes(3)));
        $suffix = bin2hex(random_bytes(3));
        $old = [];
        foreach (['fpd_prize_partner' => 'FieldtypeTextarea', 'fpd_prize_partner_email' => 'FieldtypeEmail'] as $name => $fieldtype) {
            $this->assertNull($fields->get($name), 'removed on the upgrade');
            $field = new \ProcessWire\Field();
            $field->type = $this->api('modules')->get($fieldtype);
            $field->name = $name;
            $fields->save($field);
            $fieldgroup->add($field);
            $old[] = $field;
        }
        $fieldgroup->save();
        try {
            $draw = $this->createDraw([], [[1, null, 'Bike'], [2, null, 'Voucher'], [3, null, 'Book']]);
            $items = array_column($module->getPrizes($draw), 'item');
            foreach ([[0, "Muster $suffix\nHauptstraße 9\n4020 Linz", ''], [1, "Muster $suffix\r\nHauptstraße 9\n4020 Linz ", 'muster@example.com'], [2, "Verlag $suffix", '']] as [$i, $text, $email]) {
                $items[$i]->of(false);
                $items[$i]->set('fpd_prize_partner', $text);
                $items[$i]->set('fpd_prize_partner_email', $email);
                $items[$i]->save();
            }
            $this->assertSame(3, $module->migratePrizePartners());
            $this->assertNull($fields->get('fpd_prize_partner'));
            $this->assertNull($fields->get('fpd_prize_partner_email'));
            $prizes = $module->getPrizes($this->api('pages')->getFresh($draw->id));
            $this->assertSame($prizes[0]['partner_id'], $prizes[1]['partner_id'], 'the same text only once');
            $this->assertSame("Muster $suffix\nHauptstraße 9\n4020 Linz", $prizes[0]['partner']);
            $this->assertSame('muster@example.com', $prizes[0]['partner_email'], 'the email address of the other prize');
            $this->assertSame("Verlag $suffix", $prizes[2]['partner']);
            $this->assertSame(0, $module->migratePrizePartners(), 'only once');
        } finally {
            foreach ($old as $field) {
                if ($fields->get($field->name)) {
                    $fieldgroup->remove($field);
                    $fieldgroup->save();
                    $fields->delete($field);
                }
            }
        }
    }

    public function testPageOfThePartners(): void
    {
        $module = $this->module();
        $name = 'Muster ' . bin2hex(random_bytes(3));
        $id = $this->addPartner($name, "Hauptstraße 9\n4020 Linz", 'muster@example.com');
        $unused = $this->addPartner('Unused ' . bin2hex(random_bytes(3)));
        $draw = $this->createDraw();
        $this->setPrizePartner($this->firstItem($draw), $id);
        $process = $this->api('modules')->get('ProcessFrontendPrizeDraw');
        $html = html_entity_decode($process->renderPartnersPage(), ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString($name, $html);
        $this->assertStringContainsString("Hauptstraße 9<br>\n4020 Linz", $html);
        $this->assertStringContainsString($draw->editUrl(), $html, 'where it is used');
        $this->assertStringContainsString('id="' . FrontendPrizeDraw::CARD_ANCHOR . FrontendPrizeDraw::PARTNER_FORM_ANCHOR . '"', $html, 'the anchor of the form');
        $this->assertMatchesRegularExpression('/<tr id=["\']' . FrontendPrizeDraw::CARD_ANCHOR . 'partner-' . $id . '["\']/', $html, 'jump mark of the row after saving');
        $this->assertStringContainsString('id="' . FrontendPrizeDraw::CARD_ANCHOR . 'partners"', $html, 'jump mark of the list after deleting');
        $this->assertSame(1, substr_count($html, 'value="delete"'), 'only the unused partner can be deleted');
        $this->assertStringContainsString('name="fpd_partner" value="' . $unused . '"', $html);

        $html = $process->renderPartnersPage($id);
        $this->assertStringContainsString('value="muster@example.com"', $html, 'the form to edit');
        $this->assertStringContainsString('name="fpd_partner" value="' . $id . '"', $html);
    }
}
