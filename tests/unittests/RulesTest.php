<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests;

use FrontendPrizeDraw\Rules;
use PHPUnit\Framework\TestCase;

/**
 * Helper functions: state of a draw, prize question, tokens, placeholders.
 */
final class RulesTest extends TestCase
{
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

    /** An end at exactly 0:00 is shown as 23:59 of the day before, every other time unchanged */
    public function testDisplayEnd(): void
    {
        $this->assertSame(strtotime('2026-12-24 23:59'), Rules::displayEnd(strtotime('2026-12-25 00:00')));
        $this->assertSame(strtotime('2026-12-25 00:01'), Rules::displayEnd(strtotime('2026-12-25 00:01')));
        $this->assertSame(strtotime('2026-06-30 18:00'), Rules::displayEnd(strtotime('2026-06-30 18:00')));
        $this->assertSame(0, Rules::displayEnd(0), 'no end');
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

    public function testNoSalutationIsRemovedWithItsSpace(): void
    {
        $this->assertSame('', Rules::salutation('none'));
        $this->assertSame('', Rules::salutation(' None '));
        $this->assertSame('', Rules::salutation(null));
        $this->assertSame('', Rules::salutation('Diverse'));
        $this->assertSame('', Rules::salutation('Divers'));
        $this->assertSame('Frau', Rules::salutation('Frau'));
        foreach (['', 'none', 'NONE'] as $gender) {
            $values = ['gender' => $gender, 'firstname' => 'Eva', 'lastname' => 'Muster'];
            $this->assertSame('Hallo Muster,', Rules::replacePlaceholders('Hallo {gender} {lastname},', $values), $gender);
            $this->assertSame('Liebe Eva Muster', Rules::replacePlaceholders('Liebe {gender} {firstname} {lastname}', $values));
            $this->assertSame('Sehr geehrte/r Muster', Rules::replacePlaceholders('Sehr geehrte/r {gender} {lastname}', $values));
            $this->assertSame("Hallo,\nDanke", Rules::replacePlaceholders("Hallo {gender},\nDanke", $values));
            $this->assertSame('<p>Sorry Eva.</p>', Rules::replacePlaceholders('<p>Sorry {firstname}. {gender}</p>', $values));
        }
        $this->assertSame('Hallo Frau Muster,', Rules::replacePlaceholders('Hallo {gender} {lastname},', ['gender' => 'Frau', 'lastname' => 'Muster']));
        $this->assertSame('Hallo {gender}', Rules::replacePlaceholders('Hallo {gender}', ['firstname' => 'Eva']), 'only if the value is given');
    }

    public function testShippingCompaniesAndTrackingLinks(): void
    {
        $carriers = Rules::parseCarriers("Post | https://post.example.com/?snr={tracking}\r\n\n | https://nameless.example.com\nGLS|https://gls.example.com/{tracking}\npost | https://twice.example.com\nCourier\nBad | javascript:alert(1)");
        $this->assertSame([
            ['name' => 'Post', 'url' => 'https://post.example.com/?snr={tracking}'],
            ['name' => 'GLS', 'url' => 'https://gls.example.com/{tracking}'],
            ['name' => 'Courier', 'url' => ''],
            ['name' => 'Bad', 'url' => ''],
        ], $carriers, 'no line without name, the first of the same name, only http(s) addresses');
        $this->assertSame([], Rules::parseCarriers(''));
        $this->assertSame('https://gls.example.com/AB%2012%2F3', Rules::trackingUrl('https://gls.example.com/{tracking}', ' AB 12/3 '), 'the number encoded');
        $this->assertSame('https://example.com/track', Rules::trackingUrl('https://example.com/track', '123'), 'an address without {tracking}');
        $this->assertSame('', Rules::trackingUrl('', '123'));
        $this->assertSame('', Rules::trackingUrl('https://gls.example.com/{tracking}', ''));
    }

    /** Postal code: only a rough check for every country */
    public function testZip(): void
    {
        foreach (['4020', '10115', '8001', 'SW1A 1AA', '1012 AB', 'A-4020', 'H3Z 2Y7', '00-950'] as $zip) {
            $this->assertTrue(Rules::isZip($zip), $zip);
        }
        foreach (['', '4', ' -4020', '12345678901', 'https://x.example.com', '40_20', '<b>4020</b>', 'Wien, 1010'] as $zip) {
            $this->assertFalse(Rules::isZip($zip), $zip);
        }
        $this->assertStringNotContainsString('i', Rules::ZIP_PATTERN, 'FrontendForms removes every "i" from the HTML5 pattern');
    }

    /** Tracking number: only a rough check of the characters, 5 to 40 */
    public function testTrackingNumber(): void
    {
        foreach (['', 'RR123456785AT', '1Z 999 AA1 01 2345 6784', '00340434161094042557', 'AB-12', str_repeat('9', 40)] as $tracking) {
            $this->assertTrue(Rules::isTrackingNumber($tracking), $tracking);
        }
        foreach (['1234', str_repeat('9', 41), 'https://track.example.com/123', 'AB_123', 'AB/123', '<b>12345</b>', 'Nummer: 12345', 'ÄÖÜ12345'] as $tracking) {
            $this->assertFalse(Rules::isTrackingNumber($tracking), $tracking);
        }
        $this->assertStringNotContainsString('i', Rules::TRACKING_PATTERN, 'FrontendForms removes every "i" from the HTML5 pattern');
    }

    public function testTheTokenOfTheLinkPrizeSent(): void
    {
        $token = Rules::shipToken(5, 42, 7, 'secret');
        $this->assertMatchesRegularExpression('/^42-7-[0-9a-f]{40}$/', $token);
        $this->assertSame([42, 7], Rules::shipTokenIds(5, $token, 'secret'));
        $this->assertSame([0, 0], Rules::shipTokenIds(6, $token, 'secret'), 'other draw');
        $this->assertSame([0, 0], Rules::shipTokenIds(5, $token, 'other secret'), 'other site');
        $this->assertSame([0, 0], Rules::shipTokenIds(5, str_replace('42-7-', '42-8-', $token), 'secret'), 'other user');
        $this->assertSame([0, 0], Rules::shipTokenIds(5, Rules::withdrawToken(5, 42, 'secret'), 'secret'), 'a withdraw link does not ship');
        $this->assertSame([0, 0], Rules::shipTokenIds(5, 'test', 'secret'));
    }

    public function testInlineParagraphs(): void
    {
        $this->assertSame('Our sponsor has <strong>withdrawn</strong>.', Rules::inlineParagraphs('<p>Our sponsor has <strong>withdrawn</strong>.</p>'), 'no block: no extra gap in the email');
        $this->assertSame('First.<br><br>Second.', Rules::inlineParagraphs("<p>First.</p>\n<p>Second.</p>"), 'an empty line between paragraphs');
        $this->assertSame('Plain text', Rules::inlineParagraphs('Plain text'));
        $this->assertSame('<div><ul><li>a</li></ul></div>', Rules::inlineParagraphs('<ul><li>a</li></ul>'), 'lists stay blocks');
        $this->assertSame('<div><p>a</p><ul><li>b</li></ul></div>', Rules::inlineParagraphs('<p>a</p><ul><li>b</li></ul>'));
        $this->assertSame('', Rules::inlineParagraphs('  '));
    }

    // ------------------------------------------------------------------ entries of the forms

    public function testPersonNames(): void
    {
        foreach (['Dvořák', 'Şahin', 'Erdős', 'Đorđević', 'O’Brien', "O'Brien", 'Anna-Lena', 'Müller sen.', 'Łukasz', 'Нина', '李', 'J.R.', 'J.Smith', 'H.-P. Müller', 'Dr. Max', 'Martin Luther jun.'] as $name) {
            $this->assertTrue(Rules::isPersonName($name), $name);
        }
        foreach (['-', '...', '', 'Max1', 'a@b', '<b>', 'http://x.at', "Max\nMuster",
            'www.example.com', 'WWW.Example', 'Gewonnen, jetzt www . example', 'example.com', 'Visit boese-seite.at now', 'shop.x.at', 'boese-s.at'] as $name) {
            $this->assertFalse(Rules::isPersonName($name), $name);
        }
    }

    public function testPhoneAndHouseNumber(): void
    {
        $this->assertTrue(Rules::isPhone(''), 'voluntary');
        $this->assertTrue(Rules::isPhone('+43 732 12 34'));
        $this->assertFalse(Rules::isPhone('+43 1'));
        $this->assertFalse(Rules::isPhone('---- ()'));
        $this->assertTrue(Rules::missesHouseNumber('Hauptstraße'));
        $this->assertFalse(Rules::missesHouseNumber('Hauptstraße 5a'));
        $this->assertFalse(Rules::missesHouseNumber(''));
    }

    public function testZipAndTrackingNumberNeedADigit(): void
    {
        foreach (['4020', 'SW1A 1AA', '110 00', '1234 AB'] as $zip) {
            $this->assertSame(1, preg_match(Rules::ZIP_PATTERN, $zip), $zip);
        }
        $this->assertSame(0, preg_match(Rules::ZIP_PATTERN, 'Linz'));
        $this->assertSame(1, preg_match(Rules::TRACKING_PATTERN, 'JJD 0003-12'));
        $this->assertSame(0, preg_match(Rules::TRACKING_PATTERN, 'unknown'));
    }

    // ------------------------------------------------------------------ hints and locks

    public function testExtraFieldHints(): void
    {
        $this->assertSame([], Rules::extraFieldHints("Ort* | text\nGröße | select | S, M, L"));
        $this->assertSame([['line' => 2, 'problem' => 'twice', 'text' => 'M']], Rules::extraFieldHints("Ort* | text\nGröße | select | S, M, M"));
        $this->assertSame([['line' => 1, 'problem' => 'unknown', 'text' => 'pflicht']], Rules::extraFieldHints('Ort | text | pflicht'));
    }

    public function testQuestionChanged(): void
    {
        $choice = fn(string $options, string $question = 'Capital?') => Rules::questionStructure($question, false, $options, '');
        $old = $choice("Graz\n*Wien\nLinz");
        $this->assertFalse(Rules::questionChanged($old, $choice("Graz (Styria)\n*Wien\nLinz", 'Which capital?')), 'only texts');
        $this->assertTrue(Rules::questionChanged($old, $choice("*Graz\nWien\nLinz")), 'other correct answer');
        $this->assertTrue(Rules::questionChanged($old, $choice("Graz\n*Linz\nWien")), 'swapped texts');
        $this->assertTrue(Rules::questionChanged($old, $choice("Graz\n*Wien")), 'answer removed');
        $this->assertTrue(Rules::questionChanged($old, $choice("Graz\n*Wien\nLinz", '')), 'question removed');
        $text = fn(string $correct) => Rules::questionStructure('Capital?', true, '', $correct);
        $this->assertFalse(Rules::questionChanged($text('Wien|Vienna'), $text('vienna | WIEN')));
        $this->assertTrue(Rules::questionChanged($text('Wien'), $text('Wien|Graz')));
    }
}
