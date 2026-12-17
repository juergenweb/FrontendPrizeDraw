<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use FrontendPrizeDraw\Rules;
use PHPUnit\Framework\TestCase;

/**
 * Helper functions: age check, state of a draw, prize question, tokens, placeholders.
 */
final class RulesTest extends TestCase
{
    private function day(string $date): int
    {
        return (new \DateTimeImmutable($date . ' 12:00:00'))->getTimestamp();
    }

    // ------------------------------------------------------------------ age

    public function testAge(): void
    {
        $this->assertSame(18, Rules::age('2008-12-14', $this->day('2026-12-14')), '18th birthday today');
        $this->assertSame(17, Rules::age('2008-12-15', $this->day('2026-12-14')), 'birthday tomorrow');
        $this->assertSame(0, Rules::age('2026-12-14', $this->day('2026-12-14')));
    }

    public function testBornOnTheTwentyNinthOfFebruary(): void
    {
        $this->assertSame(17, Rules::age('2008-02-29', $this->day('2026-02-28')));
        $this->assertSame(18, Rules::age('2008-02-29', $this->day('2026-03-01')));
    }

    public function testInvalidOrFutureDates(): void
    {
        $this->assertNull(Rules::age('2030-01-01', $this->day('2026-12-14')), 'in the future');
        $this->assertNull(Rules::age('14.12.2008'), 'wrong format');
        $this->assertNull(Rules::age('2008-02-30'), 'does not exist');
        $this->assertNull(Rules::age(''));
    }

    public function testMinimumAge(): void
    {
        $now = $this->day('2026-12-14');
        $this->assertTrue(Rules::isOldEnough('2008-12-14', 18, $now));
        $this->assertFalse(Rules::isOldEnough('2008-12-15', 18, $now));
        $this->assertFalse(Rules::isOldEnough('nonsense', 18, $now));
        $this->assertTrue(Rules::isOldEnough('', 0, $now), 'no age check');
    }

    // ------------------------------------------------------------------ state of a draw

    public function testDrawState(): void
    {
        $this->assertSame(Rules::STATE_SCHEDULED, Rules::drawState(200, 300, 100));
        $this->assertSame(Rules::STATE_RUNNING, Rules::drawState(200, 300, 200), 'from the start');
        $this->assertSame(Rules::STATE_RUNNING, Rules::drawState(200, 300, 300), 'until the end');
        $this->assertSame(Rules::STATE_ENDED, Rules::drawState(200, 300, 301));
        $this->assertSame(Rules::STATE_RUNNING, Rules::drawState(0, 0, 100), 'no period');
    }

    // ------------------------------------------------------------------ prize question

    public function testNormalizeAnswer(): void
    {
        $this->assertSame('wien', Rules::normalizeAnswer('  WIEN '));
        $this->assertSame('st. pölten', Rules::normalizeAnswer("St.  PÖLTEN\t"));
    }

    public function testAnswerOptions(): void
    {
        $this->assertSame([
            ['label' => 'Graz', 'correct' => false],
            ['label' => 'Wien', 'correct' => true],
            ['label' => 'Linz', 'correct' => false],
        ], Rules::parseAnswerOptions("Graz\r\n* Wien\n\n  Linz  \n"));
    }

    public function testChoiceAnswer(): void
    {
        $options = "Graz\n*Wien\nLinz";
        $this->assertTrue(Rules::isCorrectAnswer(false, $options, '', '1'));
        $this->assertFalse(Rules::isCorrectAnswer(false, $options, '', '0'));
        $this->assertFalse(Rules::isCorrectAnswer(false, $options, '', '7'), 'option does not exist');
        $this->assertFalse(Rules::isCorrectAnswer(false, $options, '', 'Wien'), 'the index is sent, not the text');
    }

    public function testFreeTextAnswer(): void
    {
        $this->assertSame(['wien', 'vienna'], Rules::parseCorrectAnswers('Wien| Vienna ||wien'));
        $this->assertTrue(Rules::isCorrectAnswer(true, '', 'Wien|Vienna', '  vienna '));
        $this->assertTrue(Rules::isCorrectAnswer(true, '', 'St. Pölten', 'st.  pölten'));
        $this->assertFalse(Rules::isCorrectAnswer(true, '', 'Wien|Vienna', 'Graz'));
        $this->assertFalse(Rules::isCorrectAnswer(true, '', '', ''), 'no correct answer set');
    }

    // ------------------------------------------------------------------ tokens and placeholders

    public function testTokens(): void
    {
        [$token, $hash] = Rules::createToken();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        $this->assertSame(Rules::hashToken($token), $hash);
        $this->assertNotSame($token, $hash, 'only the hash is stored');
        $this->assertNotSame($token, Rules::createToken()[0], 'every token is new');
    }

    public function testPlaceholders(): void
    {
        $this->assertSame('Hello Max, welcome to Quiz!', Rules::replacePlaceholders('Hello {firstname}, welcome to {title}!', ['firstname' => 'Max', 'title' => 'Quiz']));
        $this->assertSame('{unknown}', Rules::replacePlaceholders('{unknown}', ['firstname' => 'Max']));
    }

    // ------------------------------------------------------------------ random draw and CSV

    public function testPickRandomWithoutRepetition(): void
    {
        $items = range(1, 50);
        for ($run = 0; $run < 20; $run++) {
            $picked = Rules::pickRandom($items, 10);
            $this->assertCount(10, $picked);
            $this->assertCount(10, array_unique($picked), 'nobody wins twice');
            $this->assertSame([], array_diff($picked, $items));
        }
    }

    public function testPickRandomWithFewerItemsThanPlaces(): void
    {
        $picked = Rules::pickRandom([7, 8], 5);
        sort($picked);
        $this->assertSame([7, 8], $picked);
        $this->assertSame([], Rules::pickRandom([], 3));
        $this->assertSame([], Rules::pickRandom([1, 2], 0));
    }

    /** With a fixed "random" generator the result is predictable: the generator decides, nothing else */
    public function testPickRandomUsesTheGenerator(): void
    {
        $always = fn(int $min, int $max) => $max;   // always swap with the last entry
        $this->assertSame([4, 1, 2], Rules::pickRandom([1, 2, 3, 4], 3, $always)); // swap 0<->3, 1<->3, 2<->3
        $first = fn(int $min, int $max) => $min;     // always keep the order
        $this->assertSame([1, 2], Rules::pickRandom([1, 2, 3, 4], 2, $first));
    }

    /** Every participant has the same chance (rough statistical check) */
    public function testPickRandomIsFair(): void
    {
        $counts = array_fill(1, 4, 0);
        for ($i = 0; $i < 4000; $i++) {
            $counts[Rules::pickRandom([1, 2, 3, 4], 1)[0]]++;
        }
        foreach ($counts as $count) {
            $this->assertGreaterThan(800, $count);
            $this->assertLessThan(1200, $count);
        }
    }

    public function testCsvForExcel(): void
    {
        $csv = Rules::toCsv(['Platz', 'Name'], [[1, 'Müller; Max'], [2, 'Eva "Evi" B']]);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv, 'UTF-8 BOM for Excel');
        $lines = explode("\n", trim(substr($csv, 3)));
        $this->assertSame('Platz;Name', $lines[0]);
        $this->assertSame('1;"Müller; Max"', $lines[1]);
        $this->assertSame('2;"Eva ""Evi"" B"', $lines[2]);
    }

    public function testCsvPreventsFormulas(): void
    {
        $csv = Rules::toCsv(['Name'], [['=HYPERLINK("x")'], ['+43 664 =1+1'], ['@SUM'], ['-2+3']]);
        $this->assertStringNotContainsString("\n=", $csv);
        $this->assertStringContainsString("'+43 664 =1+1", $csv, 'not only digits: a plus at the start is text');
        $this->assertStringContainsString("'@SUM", $csv);
        $this->assertStringContainsString("'-2+3", $csv);
    }

    /** Phone numbers and postal codes stay as they are in Excel: no apostrophe, no calculation, the leading 0 stays */
    public function testCsvPhoneNumbersAndPostalCodes(): void
    {
        $values = ['+43 664 1234567', '0664/123-456', '01067', '+49 (0)30 123', '0', '1010', '4020 Linz'];
        $lines = explode("\n", trim(substr(Rules::toCsv(['Value'], array_map(fn($value) => [$value], $values)), 3)));
        $this->assertSame('"=""+43 664 1234567"""', $lines[1]);
        $this->assertSame('"=""0664/123-456"""', $lines[2]);
        $this->assertSame('"=""01067"""', $lines[3], 'German postal code with a leading 0');
        $this->assertSame('"=""+49 (0)30 123"""', $lines[4]);
        $this->assertSame('0', $lines[5]);
        $this->assertSame('1010', $lines[6]);
        $this->assertSame('"4020 Linz"', $lines[7], 'an address stays as it is');
    }

    // ------------------------------------------------------------------ translations

    /** ProcessWire returns translations entity encoded: the module works with plain text and escapes once on output */
    public function testPlainText(): void
    {
        $this->assertSame('thank you for taking part in "{title}".', Rules::plainText('thank you for taking part in &quot;{title}&quot;.'));
        $this->assertSame("Grüße & 'Viel Glück'", Rules::plainText('Gr&uuml;&szlig;e &amp; &#039;Viel Gl&uuml;ck&#039;'));
        $this->assertSame('already plain "text"', Rules::plainText('already plain "text"'));
    }

    public function testModuleTranslationsArePlainText(): void
    {
        $module = new \ProcessWire\FrontendPrizeDraw();
        $this->assertSame('"quoted"', $module->_('&quot;quoted&quot;'));
        $this->assertSame('2 "winners"', sprintf($module->_n('%d &quot;winner&quot;', '%d &quot;winners&quot;', 2), 2));
    }

    /** The real cron job counts as active for three intervals (at least 3 minutes), then LazyCron takes over */
    public function testAutoDeleteTime(): void
    {
        $this->assertSame(1000 + 30 * 86400, Rules::autoDeleteTime(1000, 30));
        $this->assertSame(0, Rules::autoDeleteTime(1000, 0), 'switched off');
        $this->assertSame(0, Rules::autoDeleteTime(0, 30), 'no end');
    }

    public function testShortName(): void
    {
        $this->assertSame('Max M.', Rules::shortName('Max', 'Mustermann'));
        $this->assertSame('Anna-Lena Ö.', Rules::shortName(' Anna-Lena ', 'österreicher'), 'multibyte initial, upper case');
        $this->assertSame('Max', Rules::shortName('Max', ''));
        $this->assertSame('Jean Paul B.', Rules::shortName("Jean  Paul", 'Bauer'));
    }

    public function testCronState(): void
    {
        $now = 1_800_000_000;
        $this->assertSame(Rules::CRON_NONE, Rules::cronState(0, 1, $now), 'never ran');
        $this->assertSame(Rules::CRON_ACTIVE, Rules::cronState($now - 60, 1, $now));
        $this->assertSame(Rules::CRON_ACTIVE, Rules::cronState($now - 180, 1, $now), '3 minutes');
        $this->assertSame(Rules::CRON_FALLBACK, Rules::cronState($now - 181, 1, $now));
        $this->assertSame(Rules::CRON_ACTIVE, Rules::cronState($now - 14 * 60, 5, $now), 'interval 5 minutes: 15 minutes');
        $this->assertSame(Rules::CRON_FALLBACK, Rules::cronState($now - 16 * 60, 5, $now));
    }

    public function testReasonOfTheCancellation(): void
    {
        $this->assertFalse(Rules::hasText(''));
        $this->assertFalse(Rules::hasText('<p>&nbsp;</p><p> </p>'), 'an empty editor');
        $this->assertTrue(Rules::hasText('<p>The sponsor withdrew.</p>'));

        $html = '<p>Hello,</p><p>the <strong>sponsor</strong> withdrew &amp; we stop.<br>Sorry!</p><ul><li>One</li><li>Two</li></ul><p><a href="https://example.com">More</a></p>';
        $this->assertSame("Hello,\n\nthe sponsor withdrew & we stop.\nSorry!\n\n- One\n- Two\n\nMore (https://example.com)", Rules::htmlToText($html));
    }

    public function testLinkToConfirmThePrize(): void
    {
        $token = Rules::claimToken(5, 42, 'secret');
        $this->assertMatchesRegularExpression('/^42-[0-9a-f]{40}$/', $token);
        $this->assertSame($token, Rules::claimToken(5, 42, 'secret'), 'always the same link (winner email and reminders)');
        $this->assertSame(42, Rules::claimParticipantId(5, $token, 'secret'));
        $this->assertSame(0, Rules::claimParticipantId(6, $token, 'secret'), 'other draw');
        $this->assertSame(0, Rules::claimParticipantId(5, $token, 'other secret'), 'other site');
        $this->assertSame(0, Rules::claimParticipantId(5, '43' . substr($token, 2), 'secret'), 'other participant');
        $this->assertSame(0, Rules::claimParticipantId(5, 'test', 'secret'));
        $this->assertSame(0, Rules::claimParticipantId(5, '', 'secret'));
    }

    public function testLinkToWithdrawTheParticipation(): void
    {
        $token = Rules::withdrawToken(5, 42, 'secret');
        $this->assertMatchesRegularExpression('/^42-[0-9a-f]{40}$/', $token);
        $this->assertSame(42, Rules::withdrawParticipantId(5, $token, 'secret'));
        $this->assertSame(0, Rules::withdrawParticipantId(6, $token, 'secret'), 'other draw');
        $this->assertSame(0, Rules::withdrawParticipantId(5, $token, 'other secret'), 'other site');
        $this->assertSame(0, Rules::withdrawParticipantId(5, 'test', 'secret'));
        $this->assertNotSame(Rules::claimToken(5, 42, 'secret'), $token, 'not the same as the link to confirm the prize');
        $this->assertSame(0, Rules::claimParticipantId(5, $token, 'secret'), 'a withdraw link does not confirm a prize');
        $this->assertSame(0, Rules::withdrawParticipantId(5, Rules::claimToken(5, 42, 'secret'), 'secret'), 'a claim link does not withdraw');
    }

    public function testRemindersToConfirmThePrize(): void
    {
        $day = 86400;
        $notified = 1_800_000_000;
        $deadline = $notified + 14 * $day;
        $this->assertSame(0, Rules::claimReminderDue($notified, $deadline, 0, $notified + 6 * $day), 'not yet');
        $this->assertSame(1, Rules::claimReminderDue($notified, $deadline, 0, $notified + 7 * $day), 'first reminder after 7 days');
        $this->assertSame(0, Rules::claimReminderDue($notified, $deadline, 1, $notified + 8 * $day), 'only once');
        $this->assertSame(2, Rules::claimReminderDue($notified, $deadline, 1, $deadline - 2 * $day), 'last reminder 2 days before the deadline');
        $this->assertSame(2, Rules::claimReminderDue($notified, $deadline, 0, $deadline - $day), 'the cron job missed the first one: only the last');
        $this->assertSame(0, Rules::claimReminderDue($notified, $deadline, 2, $deadline - $day), 'nothing after the last reminder');
        $this->assertSame(0, Rules::claimReminderDue($notified, $deadline, 0, $deadline), 'expired: no reminder');
        $short = $notified + 2 * $day;
        $this->assertSame(0, Rules::claimReminderDue($notified, $short, 0, $notified + 3600), 'short deadline: not on the day of the winner email');
        $this->assertSame(2, Rules::claimReminderDue($notified, $short, 0, $notified + $day), 'short deadline: one last reminder');
        $this->assertSame(0, Rules::claimReminderDue(0, $deadline, 0, $deadline - $day), 'no winner email yet');
    }

    public function testEmailKey(): void
    {
        $this->assertSame('max@example.com', Rules::emailKey(' Max@Example.com '));
        $this->assertSame('max@example.com', Rules::emailKey('max+gewinnspiel@example.com'), 'sub-address removed');
        $this->assertSame('max.muster@example.com', Rules::emailKey('max.muster@example.com'), 'dots stay outside of Gmail');
        $this->assertSame('maxmuster@gmail.com', Rules::emailKey('Max.Muster+1@googlemail.com'), 'Gmail: dots and googlemail.com');
        $this->assertSame('+max@example.com', Rules::emailKey('+max@example.com'), 'a plus at the start stays');
        $this->assertSame('', Rules::emailKey('no-address'));
    }

    public function testCompactCheckboxClassesPerFramework(): void
    {
        $uikit = Rules::compactCheckboxClasses('uk-margin');
        $this->assertSame(['remove' => 'uk-margin', 'add' => 'uk-margin-small'], $uikit['first']);
        $this->assertSame(['remove' => 'uk-margin', 'add' => 'uk-margin-small'], $uikit['second'], 'UIkit: both margins count');
        $bootstrap = Rules::compactCheckboxClasses('mb-3');
        $this->assertSame(['remove' => 'mb-3', 'add' => 'mb-1'], $bootstrap['first']);
        $this->assertSame(['remove' => '', 'add' => ''], $bootstrap['second'], 'Bootstrap: space before the button stays');
        $bulma = Rules::compactCheckboxClasses('field');
        $this->assertSame(['remove' => '', 'add' => 'mb-2'], $bulma['first'], 'Bulma: keep the class field');
        $keep = ['first' => ['remove' => '', 'add' => ''], 'second' => ['remove' => '', 'add' => '']];
        $this->assertSame($keep, Rules::compactCheckboxClasses('fieldwrapper'), 'none and Pico: unchanged');
        $this->assertSame($keep, Rules::compactCheckboxClasses('my-own-class'), 'own class in FrontendForms: unchanged');
        $this->assertSame($keep, Rules::compactCheckboxClasses(''));
    }
}
