<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use FrontendPrizeDraw\ParticipantRepository;
use PHPUnit\Framework\TestCase;

/**
 * A draw with participants: creating, finding, deleting (GDPR) and the module update.
 */
final class DrawLifecycleTest extends TestCase
{
    use SeedsDraw;

    protected function tearDown(): void
    {
        $this->removeSeeds();
    }

    public function testCreateAndFindADraw(): void
    {
        $draw = $this->createDraw();
        $this->assertSame($draw->id, $this->module()->getDraw($draw->id)->id);
        $this->assertSame($draw->id, $this->module()->getDraw($draw)->id);
        $this->assertCount(2, $draw->fpd_prizes, 'two repeater items are stored');
        $prizes = $this->module()->getPrizes($draw);
        $this->assertSame([[1, 1], [2, 3]], array_map(fn($p) => [$p['from'], $p['to']], $prizes));
        $this->assertSame('2nd <a href="https://example.com">prize</a>', $prizes[1]['description']);
        $this->assertSame(3, $this->module()->getNumberOfWinners($draw));
        $this->assertSame([], $this->module()->checkPlaces(array_map(fn($p) => [$p['from'], $p['to']], $prizes)));
        $this->assertTrue($this->module()->getDraws()->has($draw));
    }

    public function testGetDrawRejectsOtherPages(): void
    {
        $home = $this->api('pages')->get('/');
        $this->assertSame(0, $this->module()->getDraw($home)->id);
        $this->assertSame(0, $this->module()->getDraw(999999999)->id);
    }

    public function testParticipantsAndTheirStatistics(): void
    {
        $draw = $this->createDraw();
        $this->addParticipant($draw->id, 'a@example.com');
        $this->addParticipant($draw->id, 'b@example.com', ParticipantRepository::STATUS_PENDING);

        $repository = $this->module()->participants();
        $this->assertSame(2, $repository->countByDraw($draw->id));
        $this->assertTrue($repository->emailExists($draw->id, 'A@example.com'));
        $this->assertSame(['total' => 2, 'confirmed' => 1, 'eligible' => 1, 'winners' => 0], $repository->statsForAllDraws()[$draw->id]);
    }

    public function testTheDatabaseRejectsASecondParticipationWithTheSameEmail(): void
    {
        $draw = $this->createDraw();
        $this->addParticipant($draw->id, 'a@example.com');
        $this->expectException(\PDOException::class);
        $this->addParticipant($draw->id, 'a@example.com');
    }

    /** GDPR: deleting a draw page deletes its participants as well */
    public function testDeletingADrawDeletesItsParticipants(): void
    {
        $draw = $this->createDraw();
        $other = $this->createDraw();
        $this->addParticipant($draw->id, 'a@example.com');
        $this->addParticipant($other->id, 'a@example.com');
        $id = $draw->id;

        $this->api('pages')->delete($draw, true);

        $this->assertSame(0, $this->module()->participants()->countByDraw($id));
        $this->assertSame(1, $this->module()->participants()->countByDraw($other->id), 'other draws keep their participants');
    }

    /** An update of the module (Modules > Refresh) adds new fields at the right position */
    public function testUpgradeAddsMissingFields(): void
    {
        if (getenv('PW_LIFECYCLE') !== '1') {
            $this->markTestSkipped('Removes the prizes field from the template, which deletes the prizes of ALL draws: set PW_LIFECYCLE=1 on a site without real draws.');
        }
        $fieldgroup = $this->api('templates')->get(\ProcessWire\FrontendPrizeDraw::TEMPLATE)->fieldgroup;
        $fieldgroup->remove('fpd_prizes');
        $fieldgroup->save();
        try {
            $this->module()->upgrade('0.1.4', '0.2.0');
        } finally {
            $fieldgroup = $this->api('fieldgroups')->get(\ProcessWire\FrontendPrizeDraw::TEMPLATE);
            if (!$fieldgroup->hasField('fpd_prizes')) {
                $fieldgroup->add('fpd_prizes');
                $fieldgroup->save();
            }
        }
        $names = [];
        foreach ($fieldgroup as $field) $names[] = $field->name;
        $this->assertSame('fpd_prizes', $names[array_search('fpd_admin', $names, true) + 1]);
    }

    /** Update from 0.1.3: the field "number of winners" is removed from the template and deleted */
    public function testUpgradeRemovesTheNumberOfWinnersField(): void
    {
        $fields = $this->api('fields');
        $fieldgroup = $this->api('fieldgroups')->get(\ProcessWire\FrontendPrizeDraw::TEMPLATE);
        $field = new \ProcessWire\Field();
        $field->type = $this->api('modules')->get('FieldtypeInteger');
        $field->name = 'fpd_winners';
        $field->label = 'Number of winners';
        $fields->save($field);
        $fieldgroup->add($field);
        $fieldgroup->save();

        $this->module()->upgrade('0.1.4', '0.2.0');

        $this->assertNull($fields->get('fpd_winners'));
        $this->assertFalse($this->api('fieldgroups')->get(\ProcessWire\FrontendPrizeDraw::TEMPLATE)->hasField('fpd_winners'));
    }

    /** A prize may contain an image */
    public function testPrizeWithImage(): void
    {
        if (!function_exists('imagepng')) {
            $this->markTestSkipped('Needs the PHP extension gd to create a test image.');
        }
        $draw = $this->createDraw([], [[1, null, 'iPad']]);
        $item = $draw->fpd_prizes->first();
        $item->of(false);
        $file = tempnam(sys_get_temp_dir(), 'fpd') . '.png';
        imagepng(imagecreatetruecolor(10, 10), $file);
        try {
            $item->fpd_prize_image->add($file);
            $item->save('fpd_prize_image');
        } finally {
            @unlink($file);
        }
        $draw = $this->api('pages')->getFresh($draw->id);
        $prize = $this->module()->getPrizes($draw)[0];
        $this->assertInstanceOf(\ProcessWire\Pageimage::class, $prize['image']);
    }
}
