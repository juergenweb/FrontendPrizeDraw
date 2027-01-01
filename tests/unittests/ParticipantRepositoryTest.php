<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use FrontendPrizeDraw\ParticipantRepository;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The queries of the participants table, run against an in-memory SQLite database.
 * (The CREATE TABLE statement itself is MySQL only and is tested in the integration tests.)
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class ParticipantRepositoryTest extends TestCase
{
    private PDO $db;
    private ParticipantRepository $repository;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('CREATE TABLE `' . ParticipantRepository::TABLE . '` (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            draw_id INTEGER NOT NULL,
            email TEXT NOT NULL,
            email_key TEXT NULL,
            firstname TEXT NOT NULL DEFAULT "",
            lastname TEXT NOT NULL DEFAULT "",
            gender TEXT NULL,
            birthdate TEXT NULL,
            answer TEXT NULL,
            answer_correct INTEGER NULL,
            extra TEXT NULL,
            status INTEGER NOT NULL DEFAULT 0,
            token TEXT NULL UNIQUE,
            is_winner INTEGER NOT NULL DEFAULT 0,
            place INTEGER NULL,
            excluded INTEGER NOT NULL DEFAULT 0,
            drawn_at TEXT NULL,
            notified_at TEXT NULL,
            queued_at TEXT NULL,
            mail_attempts INTEGER NOT NULL DEFAULT 0,
            mail_failed INTEGER NOT NULL DEFAULT 0,
            consolation_queued_at TEXT NULL,
            consolation_sent_at TEXT NULL,
            page_id INTEGER NULL,
            language_id INTEGER NULL,
            reminder_token TEXT NULL,
            reminded_at TEXT NULL,
            claim_deadline TEXT NULL,
            claim_reminded INTEGER NOT NULL DEFAULT 0,
            claimed_at TEXT NULL,
            street TEXT NULL,
            zip TEXT NULL,
            city TEXT NULL,
            country TEXT NULL,
            phone TEXT NULL,
            shipped_at TEXT NULL,
            shipped_by TEXT NULL,
            tracking_number TEXT NULL,
            carrier TEXT NULL,
            partner_method TEXT NULL,
            partner_email TEXT NULL,
            erase_requested_at TEXT NULL,
            forfeited_at TEXT NULL,
            anonymized_at TEXT NULL,
            message_queued_at TEXT NULL,
            publish_consent INTEGER NOT NULL DEFAULT 1,
            name_hidden_by TEXT NULL,
            created TEXT NULL,
            confirmed_at TEXT NULL,
            UNIQUE (draw_id, email)
        )');
        $this->db->exec('CREATE TABLE `' . ParticipantRepository::STATS_TABLE . '` (draw_id INTEGER PRIMARY KEY, data TEXT NOT NULL, created TEXT NOT NULL)');
        $GLOBALS['fpd_test_fuel'] = ['database' => $this->db];
        $this->repository = new ParticipantRepository();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['fpd_test_fuel']);
    }

    private function add(int $draw, string $email, int $status = ParticipantRepository::STATUS_CONFIRMED, int $winner = 0): void
    {
        $query = $this->db->prepare('INSERT INTO `' . ParticipantRepository::TABLE . '` (draw_id, email, status, is_winner) VALUES (?, ?, ?, ?)');
        $query->execute([$draw, $email, $status, $winner]);
    }

    public function testCountByDraw(): void
    {
        $this->add(10, 'a@example.com');
        $this->add(10, 'b@example.com', ParticipantRepository::STATUS_PENDING);
        $this->add(20, 'a@example.com');

        $this->assertSame(2, $this->repository->countByDraw(10));
        $this->assertSame(1, $this->repository->countByDraw(10, ParticipantRepository::STATUS_CONFIRMED));
        $this->assertSame(1, $this->repository->countByDraw(10, ParticipantRepository::STATUS_PENDING));
        $this->assertSame(0, $this->repository->countByDraw(99));
    }

    /** At the draw the unconfirmed registrations lose their personal data; the rows stay for the statistics */
    public function testAnonymizePending(): void
    {
        $this->repository->add(10, ['email' => 'pending@example.com', 'gender' => 'Frau', 'firstname' => 'Pia', 'lastname' => 'Pending', 'birthdate' => '2000-01-01', 'token' => 'p1']);
        $this->add(10, 'confirmed@example.com');
        $this->add(20, 'other@example.com', ParticipantRepository::STATUS_PENDING);
        $now = 1_800_000_000;
        $this->assertSame(1, $this->repository->anonymizePending(10, $now));
        $this->assertSame(0, $this->repository->anonymizePending(10, $now), 'only once');
        $row = $this->db->query('SELECT * FROM `' . ParticipantRepository::TABLE . '` WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('anonymized-1@invalid', $row['email']);
        $this->assertSame('', $row['firstname'] . $row['lastname']);
        $this->assertNull($row['gender']);
        $this->assertNull($row['birthdate']);
        $this->assertNull($row['token'], 'the confirmation link no longer works');
        $this->assertNull($row['email_key']);
        $this->assertFalse($this->repository->emailExists(10, 'pending@example.com'), 'the address is free again');
        $this->assertSame(date('Y-m-d H:i:s', $now), $row['anonymized_at']);
        $this->assertSame(2, $this->repository->countByDraw(10), 'the row stays for the statistics');
        $this->assertSame(['confirmed@example.com'], array_column($this->repository->listByDraw(10), 'email'), 'not in the list');
        $this->assertSame(1, $this->repository->countByDraw(20, ParticipantRepository::STATUS_PENDING), 'other draws unchanged');
    }

    public function testPossibleDuplicates(): void
    {
        $data = [
            ['a@example.com', 'Max', 'Muster', null], ['b@example.com', ' max ', 'MUSTER', null], // same name
            ['c@example.com', 'Eva', 'Muster', '1990-01-01'], ['d@example.com', 'Eva', 'Muster', '1991-01-01'], // old entries with a date of birth: only the name counts
            ['e@example.com', '', '', null], ['f@example.com', '', '', null], // no name
        ];
        foreach ($data as $i => [$email, $first, $last, $birth]) {
            $this->repository->add(10, ['email' => $email, 'firstname' => $first, 'lastname' => $last, 'birthdate' => $birth, 'token' => 't' . $i]);
        }
        $this->repository->add(20, ['email' => 'g@example.com', 'firstname' => 'Max', 'lastname' => 'Muster', 'token' => 'other']);
        $this->assertSame([1, 2, 3, 4], $this->repository->possibleDuplicates(10));
        $this->assertSame([], $this->repository->possibleDuplicates(20));
    }

    /** The last confirmation of a prize: the forced deletion of unsent prizes counts from it */
    public function testLastClaimedAt(): void
    {
        $this->add(10, 'a@example.com', ParticipantRepository::STATUS_CONFIRMED, 1);
        $this->add(10, 'b@example.com', ParticipantRepository::STATUS_CONFIRMED, 1);
        $this->add(20, 'c@example.com', ParticipantRepository::STATUS_CONFIRMED, 1);
        $now = 1_800_000_000;
        $this->assertSame(0, $this->repository->lastClaimedAt(10), 'nobody has confirmed');
        $this->assertTrue($this->repository->claim(10, 1, ['street' => 'X'], $now));
        $this->assertTrue($this->repository->claim(10, 2, ['street' => 'Y'], $now + 3600));
        $this->assertTrue($this->repository->claim(20, 3, ['street' => 'Z'], $now + 7200));
        $this->assertSame($now + 3600, $this->repository->lastClaimedAt(10));
    }

    /** The salutation of the form (select of FrontendForms) is stored; without one the column stays empty */
    public function testAddStoresTheSalutation(): void
    {
        $this->repository->add(10, ['email' => 'eva@example.com', 'gender' => ' Frau ', 'firstname' => 'Eva', 'lastname' => 'Muster', 'token' => 'a1']);
        $this->repository->add(10, ['email' => 'max@example.com', 'firstname' => 'Max', 'lastname' => 'Muster', 'token' => 'b2']);

        $rows = $this->db->query('SELECT email, gender FROM `' . ParticipantRepository::TABLE . '` ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame('Frau', $rows['eva@example.com'], 'trimmed');
        $this->assertNull($rows['max@example.com'], 'no salutation: NULL');
    }

    /** Only one participation per email address and draw; the same address may take part in another draw */
    public function testEmailExistsPerDraw(): void
    {
        $this->add(10, 'max@example.com');

        $this->assertTrue($this->repository->emailExists(10, 'max@example.com'));
        $this->assertTrue($this->repository->emailExists(10, '  MAX@Example.com '), 'upper case and spaces make no difference');
        $this->assertFalse($this->repository->emailExists(20, 'max@example.com'));
        $this->assertFalse($this->repository->emailExists(10, 'other@example.com'));
    }

    /** Variants of the same mailbox count as the same address: sub-address after "+", dots and googlemail.com at Gmail */
    public function testEmailVariantsOfTheSameMailbox(): void
    {
        $this->repository->add(10, ['email' => 'Max.Muster+gewinnspiel@gmail.com', 'token' => 'v1']);
        $this->repository->add(10, ['email' => 'anna@example.com', 'token' => 'v2']);
        $key = $this->db->query('SELECT email_key FROM `' . ParticipantRepository::TABLE . '` WHERE id = 1')->fetchColumn();
        $this->assertSame('maxmuster@gmail.com', $key);

        foreach (['maxmuster@gmail.com', 'max.muster@googlemail.com', 'm.a.x.muster+2@gmail.com', 'anna+test@example.com'] as $variant) {
            $this->assertTrue($this->repository->emailExists(10, $variant), $variant);
        }
        $this->assertFalse($this->repository->emailExists(10, 'a.nna@example.com'), 'dots count outside of Gmail');
        $this->assertFalse($this->repository->emailExists(20, 'anna+test@example.com'), 'other draw');
    }

    /** Rows saved before the column existed get their key at the update */
    public function testFillEmailKeys(): void
    {
        $this->add(10, 'old+x@example.com');
        $this->db->exec('UPDATE `' . ParticipantRepository::TABLE . '` SET email_key = NULL');
        $this->assertFalse($this->repository->emailExists(10, 'old@example.com'));
        $this->assertSame(1, $this->repository->fillEmailKeys());
        $this->assertSame(0, $this->repository->fillEmailKeys(), 'only once');
        $this->assertTrue($this->repository->emailExists(10, 'old@example.com'));
    }

    public function testStatsForAllDraws(): void
    {
        $this->add(10, 'a@example.com', ParticipantRepository::STATUS_CONFIRMED, 1);
        $this->add(10, 'b@example.com');
        $this->add(10, 'c@example.com', ParticipantRepository::STATUS_PENDING);
        $this->add(20, 'd@example.com', ParticipantRepository::STATUS_PENDING);

        $this->assertSame([
            10 => ['total' => 3, 'confirmed' => 2, 'eligible' => 2, 'winners' => 1],
            20 => ['total' => 1, 'confirmed' => 0, 'eligible' => 0, 'winners' => 0],
        ], $this->repository->statsForAllDraws());
    }

    /** GDPR: deleting removes every participant of that draw and nothing else */
    public function testDeleteByDrawOnlyDeletesThatDraw(): void
    {
        $this->add(10, 'a@example.com');
        $this->add(10, 'b@example.com');
        $this->add(20, 'a@example.com');

        $this->assertSame(2, $this->repository->deleteByDraw(10));
        $this->assertSame(0, $this->repository->countByDraw(10));
        $this->assertSame(1, $this->repository->countByDraw(20));
        $this->assertSame(0, $this->repository->deleteByDraw(10), 'deleting twice does no harm');
    }

    // ------------------------------------------------------------------ registration and double opt-in

    private function row(int $id): array
    {
        return $this->db->query('SELECT * FROM `' . ParticipantRepository::TABLE . '` WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
    }

    public function testAddAPendingParticipant(): void
    {
        $id = $this->repository->add(10, [
            'email' => '  Max@Example.COM ',
            'firstname' => ' Max ',
            'lastname' => 'Muster',
            'birthdate' => '2000-05-01',
            'answer' => 'Wien',
            'answer_correct' => true,
            'token' => str_repeat('a', 64),
        ], strtotime('2026-12-14 10:00:00'));

        $row = $this->row($id);
        $this->assertSame('max@example.com', $row['email'], 'stored in lower case');
        $this->assertSame('Max', $row['firstname']);
        $this->assertSame('2000-05-01', $row['birthdate']);
        $this->assertSame(1, (int)$row['answer_correct']);
        $this->assertSame(ParticipantRepository::STATUS_PENDING, (int)$row['status'], 'not confirmed yet');
        $this->assertSame('2026-12-14 10:00:00', $row['created']);
        $this->assertTrue($this->repository->emailExists(10, 'max@example.com'));
    }

    public function testWithoutQuestionAndBirthdateTheColumnsStayEmpty(): void
    {
        $id = $this->repository->add(10, ['email' => 'a@example.com', 'firstname' => 'A', 'lastname' => 'B', 'token' => 'x']);
        $row = $this->row($id);
        $this->assertNull($row['birthdate']);
        $this->assertNull($row['answer']);
        $this->assertNull($row['answer_correct']);
    }

    public function testConfirmWithTheToken(): void
    {
        $id = $this->repository->add(10, ['email' => 'a@example.com', 'firstname' => 'Anna', 'token' => 'hash-1']);

        $this->assertNull($this->repository->confirm(20, 'hash-1'), 'the token belongs to another draw');
        $this->assertNull($this->repository->confirm(10, 'wrong'));

        $participant = $this->repository->confirm(10, 'hash-1', strtotime('2026-12-14 11:00:00'));
        $this->assertSame('Anna', $participant['firstname']);
        $row = $this->row($id);
        $this->assertSame(ParticipantRepository::STATUS_CONFIRMED, (int)$row['status']);
        $this->assertSame('2026-12-14 11:00:00', $row['confirmed_at']);
        $this->assertSame('hash-1', $row['token'], 'the hash is kept to recognize a second click');

        $this->assertNull($this->repository->confirm(10, 'hash-1'), 'a link confirms only once');
        $this->assertSame('Anna', $this->repository->confirmedByToken(10, 'hash-1')['firstname'], 'second click: already confirmed');
        $this->assertNull($this->repository->confirmedByToken(20, 'hash-1'), 'another draw');
        $this->assertNull($this->repository->confirmedByToken(10, 'wrong'));

        $this->repository->add(10, ['email' => 'b@example.com', 'firstname' => 'Ben', 'token' => 'hash-2']);
        $this->assertNull($this->repository->confirmedByToken(10, 'hash-2'), 'not confirmed yet');
    }

    /** Only confirmed participants with a correct answer (or without question) take part in the draw */
    public function testEligibleParticipants(): void
    {
        foreach ([['a', true, 'h1'], ['b', false, 'h2'], ['c', null, 'h3'], ['d', true, 'h4']] as [$name, $correct, $token]) {
            $this->repository->add(10, ['email' => "$name@example.com", 'answer_correct' => $correct, 'token' => $token]);
        }
        foreach (['h1', 'h2', 'h3'] as $token) $this->repository->confirm(10, $token); // d stays unconfirmed

        $stats = $this->repository->statsForAllDraws()[10];
        $this->assertSame(4, $stats['total']);
        $this->assertSame(3, $stats['confirmed']);
        $this->assertSame(2, $stats['eligible'], 'a (correct) and c (no question)');
    }

    // ------------------------------------------------------------------ draw

    /** Adds a participant: confirmed = has clicked the link, correct = answer of the prize question */
    private function participant(string $name, bool $confirmed = true, ?bool $correct = null, int $draw = 10): int
    {
        $id = $this->repository->add($draw, ['email' => "$name@example.com", 'firstname' => $name, 'answer_correct' => $correct, 'token' => "t-$draw-$name"]);
        if ($confirmed) $this->repository->confirm($draw, "t-$draw-$name");
        return $id;
    }

    public function testOnlyConfirmedParticipantsWithACorrectAnswerCanBeDrawn(): void
    {
        $a = $this->participant('a');                  // no question
        $b = $this->participant('b', true, true);      // correct
        $this->participant('c', true, false);          // wrong answer
        $this->participant('d', false);                // not confirmed
        $this->participant('e', true, null, 20);       // other draw

        $this->assertSame([$a, $b], $this->repository->eligibleIds(10));
    }

    public function testWinnersAreSortedByPlaceAndCannotBeDrawnTwice(): void
    {
        $a = $this->participant('a');
        $b = $this->participant('b');
        $c = $this->participant('c');

        $this->assertTrue($this->repository->setWinner(10, $b, 1, strtotime('2026-12-20 10:00:00')));
        $this->assertTrue($this->repository->setWinner(10, $a, 2));
        $this->assertFalse($this->repository->setWinner(10, $b, 3), 'already a winner');
        $this->assertFalse($this->repository->setWinner(20, $c, 3), 'wrong draw');

        $winners = $this->repository->winners(10);
        $this->assertSame([$b, $a], array_map(fn($w) => (int)$w['id'], $winners));
        $this->assertSame(1, (int)$winners[0]['place']);
        $this->assertSame('2026-12-20 10:00:00', $winners[0]['drawn_at']);
        $this->assertSame([$c], $this->repository->eligibleIds(10), 'winners are not drawn again');
    }

    public function testRemoveWinnerExcludesFromFurtherDraws(): void
    {
        $a = $this->participant('a');
        $b = $this->participant('b');
        $this->repository->setWinner(10, $a, 3);

        $this->assertSame(3, $this->repository->removeWinner(10, $a), 'returns the free place');
        $this->assertSame([], $this->repository->winners(10));
        $this->assertSame([$b], $this->repository->eligibleIds(10), 'the replaced winner cannot be drawn again');
        $this->assertSame(1, (int)$this->repository->get(10, $a)['excluded']);
        $this->assertNull($this->repository->removeWinner(10, $b), 'no winner');
        $this->assertNull($this->repository->removeWinner(10, $a), 'only once');
    }

    public function testListWinnersFirst(): void
    {
        $a = $this->participant('a');
        $b = $this->participant('b');
        $c = $this->participant('c');
        $this->repository->setWinner(10, $c, 1);

        $this->assertSame([$c, $a, $b], array_map(fn($p) => (int)$p['id'], $this->repository->listByDraw(10)));
    }

    public function testMarkNotified(): void
    {
        $a = $this->participant('a');
        $this->repository->setWinner(10, $a, 1);
        $this->repository->markNotified($a, strtotime('2026-12-21 09:00:00'));
        $this->assertSame('2026-12-21 09:00:00', $this->repository->winners(10)[0]['notified_at']);
    }

    // ------------------------------------------------------------------ mail queue

    private function addWinner(int $draw, string $email, int $place, ?string $notified = null): int
    {
        $query = $this->db->prepare('INSERT INTO `' . ParticipantRepository::TABLE . '` (draw_id, email, status, is_winner, place, notified_at) VALUES (?, ?, 1, 1, ?, ?)');
        $query->execute([$draw, $email, $place, $notified]);
        return (int)$this->db->lastInsertId();
    }

    public function testQueueWinners(): void
    {
        $this->addWinner(10, 'a@example.com', 1);
        $this->addWinner(10, 'b@example.com', 2, '2026-12-14 10:00:00');
        $this->add(10, 'c@example.com'); // no winner
        $this->addWinner(20, 'd@example.com', 1);

        $this->assertSame(1, $this->repository->queueWinners(10), 'only the winner without email');
        $this->assertSame(0, $this->repository->queueWinners(10), 'already queued');
        $this->assertSame(['sent' => 1, 'queued' => 1, 'failed' => 0, 'total' => 2], $this->repository->mailStats(10));
        $this->assertSame(1, $this->repository->queueWinners(10, false), 'all winners: the informed one as well');
        $this->assertSame(2, $this->repository->countQueued());
    }

    public function testQueuedBatchIsOldestFirstAndLimited(): void
    {
        $a = $this->addWinner(10, 'a@example.com', 2);
        $b = $this->addWinner(10, 'b@example.com', 1);
        $c = $this->addWinner(20, 'c@example.com', 1);
        $this->repository->queueWinners(20, true, 1000);
        $this->repository->queueWinners(10, true, 2000);

        $ids = array_map(fn($row) => (int)$row['id'], $this->repository->queuedBatch(2));
        $this->assertSame([$c, $b], $ids, 'draw 20 was queued first, then place 1 of draw 10');
        $this->assertCount(3, $this->repository->queuedBatch(10));
        $this->assertNotContains($a, array_map(fn($row) => (int)$row['id'], $this->repository->queuedBatch(2)));
    }

    public function testMarkNotifiedRemovesFromTheQueue(): void
    {
        $id = $this->addWinner(10, 'a@example.com', 1);
        $this->repository->queueWinners(10);
        $this->repository->markNotified($id);
        $this->assertSame(0, $this->repository->countQueued());
        $this->assertSame(['sent' => 1, 'queued' => 0, 'failed' => 0, 'total' => 1], $this->repository->mailStats(10));
    }

    public function testFailedEmailsAreGivenUpAfterThreeAttempts(): void
    {
        $id = $this->addWinner(10, 'a@example.com', 1);
        $this->repository->queueWinners(10);
        $this->assertFalse($this->repository->markMailAttempt($id), '1st attempt');
        $this->assertFalse($this->repository->markMailAttempt($id), '2nd attempt');
        $this->assertSame(1, $this->repository->countQueued(), 'still queued');
        $this->assertTrue($this->repository->markMailAttempt($id), '3rd attempt: given up');
        $this->assertSame(['sent' => 0, 'queued' => 0, 'failed' => 1, 'total' => 1], $this->repository->mailStats(10));

        $this->assertSame(1, $this->repository->queueWinners(10), 'can be queued again');
        $this->assertSame(['sent' => 0, 'queued' => 1, 'failed' => 0, 'total' => 1], $this->repository->mailStats(10));
    }

    // ------------------------------------------------------------------ "not won" emails

    public function testConsolationsGoToConfirmedParticipantsWhoDidNotWin(): void
    {
        $winner = $this->addWinner(10, 'winner@example.com', 1);
        $this->add(10, 'lost@example.com');
        $this->add(10, 'pending@example.com', ParticipantRepository::STATUS_PENDING);
        $this->add(20, 'other@example.com');
        $removed = $this->participant('removed'); // was a winner, but was replaced
        $this->repository->setWinner(10, $removed, 2);
        $this->repository->removeWinner(10, $removed);

        $this->assertSame(1, $this->repository->queueConsolations(10, 1000), 'only the confirmed participant who did not win');
        $this->assertSame(0, $this->repository->queueConsolations(10), 'only once');
        $batch = $this->repository->queuedConsolationBatch(10);
        $this->assertSame(['lost@example.com'], array_column($batch, 'email'));
        $this->assertSame(1, $this->repository->countQueued(), 'in the same queue as the winner emails');

        $this->repository->markConsolation((int)$batch[0]['id'], true, strtotime('2026-12-21 09:00:00'));
        $this->assertSame(['sent' => 1, 'queued' => 0], $this->repository->consolationStats(10));
        $this->assertSame(0, $this->repository->queueConsolations(10), 'sent: never again');
        $this->assertSame(0, $this->repository->countQueued());
        $this->assertNotNull($winner);
    }

    public function testAReplacementWinnerGetsNoConsolation(): void
    {
        $id = $this->participant('late');
        $this->repository->queueConsolations(10);
        $this->repository->setWinner(10, $id, 1); // drawn as a replacement before the email was sent
        $this->assertSame([], $this->repository->queuedConsolationBatch(10));
        $this->assertSame(['sent' => 0, 'queued' => 0], $this->repository->consolationStats(10));
        $this->assertSame([], $this->repository->queuedConsolationBatch(0), 'no room left in the batch');
    }

    public function testAFailedConsolationIsNotTriedAgain(): void
    {
        $id = $this->participant('x');
        $this->repository->queueConsolations(10);
        $this->repository->markConsolation($id, false);
        $this->assertSame(['sent' => 0, 'queued' => 0], $this->repository->consolationStats(10));
    }

    /** Consent to publish the name as a winner: optional, default no, can be withdrawn */
    public function testPublishConsent(): void
    {
        $without = $this->repository->add(10, ['email' => 'no@example.com', 'token' => 'h-no']);
        $with = $this->repository->add(10, ['email' => 'yes@example.com', 'token' => 'h-yes', 'publish_consent' => true]);
        $this->assertSame(0, (int)$this->row($without)['publish_consent'], 'without the checkbox: no consent');
        $this->assertSame(1, (int)$this->row($with)['publish_consent']);
        $this->assertTrue($this->repository->setPublishConsent(10, $with, false));
        $this->assertSame(0, (int)$this->row($with)['publish_consent'], 'withdrawn');
        $this->assertFalse($this->repository->setPublishConsent(20, $without, true), 'only in the own draw');
        $this->assertNull($this->row($with)['name_hidden_by'], 'withdrawn by the participant');
        $this->assertTrue($this->repository->setPublishConsent(10, $without, false, 'manager'));
        $this->assertSame('manager', $this->row($without)['name_hidden_by'], 'hidden in the management');
        $this->assertTrue($this->repository->setPublishConsent(10, $without, true, 'manager'));
        $this->assertNull($this->row($without)['name_hidden_by'], 'shown again');
    }

    // ------------------------------------------------------------------ messages to the participants

    public function testMessageGroups(): void
    {
        $winner = $this->addWinner(10, 'winner@example.com', 1);
        $this->add(10, 'confirmed@example.com');
        $this->add(10, 'pending@example.com', ParticipantRepository::STATUS_PENDING);
        $this->add(20, 'other@example.com');

        $this->assertSame(2, $this->repository->countMessageRecipients(10, 'confirmed'));
        $this->assertSame(3, $this->repository->countMessageRecipients(10, 'all'));
        $this->assertSame(1, $this->repository->countMessageRecipients(10, 'winners'));
        $this->assertSame(2, $this->repository->countMessageRecipients(10, 'unknown'), 'an unknown group means the confirmed participants');

        $this->repository->anonymizePending(10);
        $this->assertSame(2, $this->repository->countMessageRecipients(10, 'all'), 'anonymized participants get no message');
        $this->assertNotNull($winner);
    }

    public function testQueueAndSendAMessage(): void
    {
        $this->add(10, 'a@example.com');
        $this->add(10, 'b@example.com');
        $this->add(10, 'pending@example.com', ParticipantRepository::STATUS_PENDING);
        $this->add(20, 'other@example.com');

        $this->assertSame(2, $this->repository->queueMessage(10, 'confirmed', 1000));
        $this->assertSame(0, $this->repository->queueMessage(10, 'confirmed', 2000), 'already in the queue');
        $this->assertSame(1, $this->repository->queueMessage(20, 'all', 3000));
        $this->assertSame(2, $this->repository->countQueuedMessages(10));
        $this->assertSame(3, $this->repository->countQueuedMessages());
        $this->assertSame(3, $this->repository->countQueued(), 'in the same queue as the winner emails');

        $batch = $this->repository->queuedMessageBatch(2);
        $this->assertSame(['a@example.com', 'b@example.com'], array_column($batch, 'email'), 'oldest first, limited');
        $this->assertSame([], $this->repository->queuedMessageBatch(0));

        foreach ($batch as $row) {
            $this->repository->markMessage((int)$row['id']);
        }
        $this->assertSame(0, $this->repository->countQueuedMessages(10));
        $this->assertSame(['other@example.com'], array_column($this->repository->queuedMessageBatch(10), 'email'));
        $this->assertSame(2, $this->repository->queueMessage(10, 'confirmed'), 'a later message can be sent again');
    }

    public function testAnonymizingRemovesTheQueuedMessage(): void
    {
        $this->add(10, 'pending@example.com', ParticipantRepository::STATUS_PENDING);
        $this->repository->queueMessage(10, 'all');
        $this->repository->anonymizePending(10);
        $this->assertSame(0, $this->repository->countQueuedMessages(10));
    }

    /** Reminder to confirm: once, 24 hours after the registration, only for the given draws */
    public function testDueReminders(): void
    {
        $now = strtotime('2026-12-15 12:00:00');
        $old = $this->repository->add(10, ['email' => 'old@example.com', 'firstname' => 'Olga', 'token' => 'h-old', 'page_id' => 77], $now - 90000);
        $this->repository->add(10, ['email' => 'new@example.com', 'token' => 'h-new'], $now - 3600);
        $this->repository->add(20, ['email' => 'other@example.com', 'token' => 'h-other'], $now - 90000);
        $confirmed = $this->repository->add(10, ['email' => 'done@example.com', 'token' => 'h-done'], $now - 90000);
        $this->repository->confirm(10, 'h-done');

        $due = $this->repository->dueReminders([10], 10, $now, 86400);
        $this->assertSame([$old], array_map(fn($row) => (int)$row['id'], $due), 'only unconfirmed, older than 24 hours, of draw 10');
        $this->assertSame(77, (int)$due[0]['page_id'], 'the page with the form is remembered');
        $this->assertSame([], $this->repository->dueReminders([], 10, $now), 'no draws');

        $this->repository->markReminded($old, 'h-reminder', $now);
        $this->assertSame([], $this->repository->dueReminders([10], 10, $now, 86400), 'only one reminder');

        $this->assertSame('Olga', $this->repository->confirm(10, 'h-reminder')['firstname'], 'the link of the reminder confirms');
        $this->assertNotNull($this->repository->confirmedByToken(10, 'h-old'), 'the first link knows it is confirmed');
        $this->assertNotNull($this->repository->confirmedByToken(10, 'h-reminder'));
        $this->assertSame(ParticipantRepository::STATUS_CONFIRMED, (int)$this->row($confirmed)['status']);
    }

    public function testTheFirstLinkStillWorksAfterTheReminder(): void
    {
        $id = $this->repository->add(10, ['email' => 'a@example.com', 'firstname' => 'Anna', 'token' => 'h-first']);
        $this->repository->markReminded($id, 'h-second');
        $this->assertSame('Anna', $this->repository->confirm(10, 'h-first')['firstname']);
        $this->assertNull($this->repository->confirm(10, 'h-second'), 'confirmed only once');
    }

    /** The pages that show a draw: where the participants registered, most used first */
    public function testPageIds(): void
    {
        $this->repository->add(10, ['email' => 'a@example.com', 'page_id' => 5]);
        $this->repository->add(10, ['email' => 'b@example.com', 'page_id' => 7]);
        $this->repository->add(10, ['email' => 'c@example.com', 'page_id' => 7]);
        $this->repository->add(10, ['email' => 'd@example.com']);
        $this->repository->add(20, ['email' => 'e@example.com', 'page_id' => 9]);
        $this->assertSame([7, 5], $this->repository->pageIds(10));
        $this->assertSame([], $this->repository->pageIds(30));
    }

    /** The snapshot of the statistics stays after the deletion of the participants */
    public function testStatisticsSnapshot(): void
    {
        $this->repository->add(10, ['email' => 'a@example.com', 'firstname' => 'Anna', 'answer' => 'Wien', 'answer_correct' => true, 'page_id' => 5]);
        $rows = $this->repository->statisticRows(10);
        $this->assertCount(1, $rows);
        $this->assertArrayNotHasKey('email', $rows[0], 'no personal data');
        $this->assertArrayNotHasKey('firstname', $rows[0]);

        $this->assertNull($this->repository->loadStatistics(10));
        $this->repository->saveStatistics(10, ['total' => 1, 'answers' => ['Wien' => 1]]);
        $this->repository->saveStatistics(10, ['total' => 2, 'answers' => ['Wien' => 2]]);
        $this->assertSame(['total' => 2, 'answers' => ['Wien' => 2]], $this->repository->loadStatistics(10), 'the newest snapshot');
        $this->repository->deleteByDraw(10);
        $this->assertSame(2, $this->repository->loadStatistics(10)['total'], 'kept after the deletion of the participants');
        $this->repository->deleteStatistics(10);
        $this->assertNull($this->repository->loadStatistics(10));
    }

    /** A winner confirms the prize with the postal address: once, only as a winner; the deadline is set only once */
    public function testConfirmationOfThePrize(): void
    {
        $this->add(10, 'win@example.com', ParticipantRepository::STATUS_CONFIRMED, 1);
        $this->add(10, 'lose@example.com');
        $winner = 1;
        $now = 1_800_000_000;

        $this->assertSame([], $this->repository->openClaims(10), 'no deadline yet: not open');
        $this->repository->startClaim($winner, $now + 14 * 86400);
        $this->repository->startClaim($winner, $now + 99 * 86400);
        $this->assertSame(date('Y-m-d H:i:s', $now + 14 * 86400), $this->repository->get(10, $winner)['claim_deadline'], 'the first deadline stays');
        $this->assertCount(1, $this->repository->openClaims(10));

        $this->assertFalse($this->repository->claim(10, 2, ['street' => 'X'], $now), 'no winner');
        $this->assertFalse($this->repository->claim(20, $winner, ['street' => 'X'], $now), 'other draw');
        $this->assertTrue($this->repository->claim(10, $winner, ['street' => ' Main Street 1 ', 'zip' => '1010', 'city' => 'Vienna', 'country' => '', 'phone' => '+43 1 234'], $now));
        $this->assertFalse($this->repository->claim(10, $winner, ['street' => 'Other'], $now), 'only once');
        $row = $this->repository->get(10, $winner);
        $this->assertSame('Main Street 1', $row['street'], 'trimmed');
        $this->assertSame('+43 1 234', $row['phone']);
        $this->assertSame([], $this->repository->openClaims(10), 'confirmed: not open any more');

        $this->assertTrue($this->repository->markShipped(10, $winner, true, $now));
        $this->assertFalse($this->repository->markShipped(10, 2, true, $now), 'only winners');
        $this->repository->markForfeited(2, $now);
        $this->assertSame(['claimed' => 1, 'open' => 0, 'shipped' => 1, 'forfeited' => 1], $this->repository->claimStats(10));
        $this->assertTrue($this->repository->markShipped(10, $winner, false));
        $this->assertSame(0, $this->repository->claimStats(10)['shipped']);

        // prizes of a partner company: how the data was passed on
        $this->repository->markShipped(10, $winner, true, $now, 'admin', '', '', 'email', ' partner@example.com ');
        $row = $this->repository->get(10, $winner);
        $this->assertSame(['email', 'partner@example.com'], [$row['partner_method'], $row['partner_email']]);
        $this->repository->markShipped(10, $winner, true, $now, 'admin', '', '', 'manual', 'partner@example.com');
        $row = $this->repository->get(10, $winner);
        $this->assertSame(['manual', null], [$row['partner_method'], $row['partner_email']], 'an address only with the email');
        $this->repository->markShipped(10, $winner, true, $now, 'admin', '', '', 'other');
        $this->assertNull($this->repository->get(10, $winner)['partner_method'], 'unknown method');
        $this->repository->markShipped(10, $winner, true, $now, 'admin', '', '', 'manual');
        $this->repository->markShipped(10, $winner, false);
        $this->assertNull($this->repository->get(10, $winner)['partner_method'], 'not sent: reset');

        $this->repository->markClaimReminded($winner, 2);
        $this->assertSame(2, (int)$this->repository->get(10, $winner)['claim_reminded']);
    }

    public function testTheLanguageOfTheParticipantIsStored(): void
    {
        $de = $this->repository->add(10, ['email' => 'de@example.com', 'token' => 'h-de', 'language_id' => 1017]);
        $default = $this->repository->add(10, ['email' => 'en@example.com', 'token' => 'h-en']);
        $this->assertSame(1017, (int)$this->repository->get(10, $de)['language_id']);
        $this->assertNull($this->repository->get(10, $default)['language_id'], 'default language: NULL');
    }
}
