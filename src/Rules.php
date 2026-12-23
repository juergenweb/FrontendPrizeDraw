<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/*
 * Pure helper functions without ProcessWire dependencies:
 * state of a draw, prize question, tokens, placeholders.
 *
 * File name: Rules.php
 */

class Rules
{
    public const STATE_SCHEDULED = 'scheduled';
    public const STATE_RUNNING = 'running';
    public const STATE_ENDED = 'ended';

    /**
     * State of a draw at a given time
     * @param int $start timestamp (0 = no start)
     * @param int $end timestamp (0 = no end)
     * @param int|null $now
     * @return string one of the STATE_* constants
     */
    public static function drawState(int $start, int $end, ?int $now = null): string
    {
        $now ??= time();
        if ($start && $now < $start) {
            return self::STATE_SCHEDULED;
        }
        if ($end && $now > $end) {
            return self::STATE_ENDED;
        }
        return self::STATE_RUNNING;
    }

    /**
     * Time of the automatic deletion of the personal data: a number of days after the end of participation
     * @param int $end timestamp of the end (0 = no end: never)
     * @param int $days days after the end (0 = automatic deletion switched off)
     * @return int timestamp, 0 = never
     */
    public static function autoDeleteTime(int $end, int $days): int
    {
        return $end > 0 && $days > 0 ? $end + $days * 86400 : 0;
    }

    /**
     * Short name for the public list of winners: first name and the initial of the last name ("Max M.")
     * @param string $firstname
     * @param string $lastname
     * @return string
     */
    public static function shortName(string $firstname, string $lastname): string
    {
        $firstname = trim(preg_replace('/\s+/u', ' ', $firstname));
        $lastname = trim($lastname);
        $initial = $lastname !== '' ? mb_strtoupper(mb_substr($lastname, 0, 1)) . '.' : '';
        return trim($firstname . ' ' . $initial);
    }

    /**
     * Normalize an answer for comparing: lower case, no spaces at the start/end, single spaces
     * @param string $answer
     * @return string
     */
    public static function normalizeAnswer(string $answer): string
    {
        $answer = preg_replace('/[\s\x{00A0}]+/u', ' ', $answer) ?? $answer;
        return mb_strtolower(trim($answer), 'UTF-8');
    }

    /**
     * Read the answer options of a choice question: one per line, the correct one(s) start with "*"
     * @param string $text
     * @return array [['label' => 'Vienna', 'correct' => true], ...]
     */
    public static function parseAnswerOptions(string $text): array
    {
        $options = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);
            $correct = str_starts_with($line, '*');
            $label = trim($correct ? substr($line, 1) : $line);
            if ($label !== '') {
                $options[] = ['label' => $label, 'correct' => $correct];
            }
        }
        return $options;
    }

    /**
     * Read the correct answers of a free text question: alternatives separated by "|"
     * @param string $text
     * @return array normalized answers
     */
    public static function parseCorrectAnswers(string $text): array
    {
        $answers = array_map([self::class, 'normalizeAnswer'], explode('|', $text));
        return array_values(array_unique(array_filter($answers, fn($answer) => $answer !== '')));
    }

    /**
     * Check an answer
     * @param bool $freeText true: free text question, false: choice question
     * @param string $options answer options of a choice question (see parseAnswerOptions)
     * @param string $correctAnswers correct answers of a free text question (see parseCorrectAnswers)
     * @param string $given the answer: free text or the index of the chosen option
     * @return bool
     */
    public static function isCorrectAnswer(bool $freeText, string $options, string $correctAnswers, string $given): bool
    {
        if ($freeText) {
            return in_array(self::normalizeAnswer($given), self::parseCorrectAnswers($correctAnswers), true);
        }
        $parsed = self::parseAnswerOptions($options);
        if (!ctype_digit(trim($given))) {
            return false;
        }
        return (bool)($parsed[(int)$given]['correct'] ?? false);
    }

    /**
     * Create a random token for the confirmation link
     * @return array [string token for the link, string hash for the database]
     */
    public static function createToken(): array
    {
        $token = bin2hex(random_bytes(32));
        return [$token, self::hashToken($token)];
    }

    /**
     * Only the hash of a token is stored: a leaked database does not contain usable links
     * @param string $token
     * @return string 64 hex characters
     */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The salutation for the output: empty if none was given, its value is "none" or "Diverse"/"Divers"
     * (stored by older versions of FrontendForms; "Hello Diverse Doe" would read wrong)
     * @param string|null $gender stored value
     * @return string
     */
    public static function salutation(?string $gender): string
    {
        $gender = trim((string)$gender);
        return in_array(mb_strtolower($gender), self::NO_SALUTATION, true) ? '' : $gender;
    }

    /** Values of the salutation that are not shown (lower case) */
    public const NO_SALUTATION = ['none', 'diverse', 'divers'];

    /**
     * Replace placeholders like {firstname} in a text.
     * {gender} without salutation (empty or "none") is removed together with the space next to it,
     * e.g. "Hello {gender} {lastname}" gives "Hello Doe".
     * @param string $text
     * @param array $values name => value (values are inserted as they are)
     * @return string
     */
    public static function replacePlaceholders(string $text, array $values): string
    {
        if (array_key_exists('gender', $values)) {
            $values['gender'] = self::salutation((string)$values['gender']);
            if ($values['gender'] === '') {
                $text = preg_replace(['/\{gender\}[ \t]+/u', '/[ \t]+\{gender\}/u'], '', $text) ?? $text;
            }
        }
        $search = array_map(fn($key) => '{' . $key . '}', array_keys($values));
        return str_replace($search, array_values($values), $text);
    }

    /**
     * Decode HTML entities to plain text (translations of ProcessWire are entity encoded)
     * @param string $text
     * @return string
     */
    public static function plainText(string $text): string
    {
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public const CRON_ACTIVE = 'active';
    public const CRON_FALLBACK = 'fallback';
    public const CRON_NONE = 'none';

    /**
     * Does the real cron job run? It counts as active while its last run is at most three intervals
     * (at least 3 minutes) ago; afterwards LazyCron takes over (fallback). Never ran: none.
     * @param int $lastRun timestamp of the last run, 0 = never
     * @param int $intervalMinutes interval of the batches
     * @param int $now
     * @return string
     */
    public static function cronState(int $lastRun, int $intervalMinutes, int $now): string
    {
        if ($lastRun <= 0) {
            return self::CRON_NONE;
        }
        return $now - $lastRun <= max(3, 3 * $intervalMinutes) * 60 ? self::CRON_ACTIVE : self::CRON_FALLBACK;
    }

    /**
     * Pick random entries without repetition (partial Fisher-Yates shuffle with a cryptographically secure random generator).
     * The order of the result is the order of the draw: the first entry gets the 1st place.
     * @param array $items
     * @param int $count
     * @param callable|null $random function(int $min, int $max): int, default random_int (tests can pass their own)
     * @return array
     */
    public static function pickRandom(array $items, int $count, ?callable $random = null): array
    {
        $random ??= 'random_int';
        $items = array_values($items);
        $n = count($items);
        $count = max(0, min($count, $n));
        for ($i = 0; $i < $count; $i++) {
            $j = $random($i, $n - 1);
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
        }
        return array_slice($items, 0, $count);
    }

    /**
     * Create CSV content for Excel (UTF-8 with BOM, semicolon as separator)
     * @param array $header column titles
     * @param array $rows rows as arrays of values
     * @return string
     */
    public static function toCsv(array $header, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        foreach (array_merge([$header], $rows) as $row) {
            $row = array_map(function ($value) {
                $value = (string)$value;
                // phone numbers and postal codes (+43 664 ..., 0664 ..., 01067): Excel would calculate them or drop the
                // leading 0, so they become a text formula ="..." (only digits, spaces and / ( ) -, no injection possible)
                if (strlen($value) > 1 && preg_match('#^[+0][\d /()-]*\d$#', $value)) {
                    return '="' . $value . '"';
                }
                // prevent formula injection in Excel: values starting with =, +, -, @ are treated as text
                return preg_match('/^[=+\-@]/', $value) ? "'" . $value : $value;
            }, $row);
            fputcsv($handle, $row, ';', '"', '');
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);
        return "\xEF\xBB\xBF" . $csv;
    }

    /**
     * Does an HTML text (from an editor) contain any visible text? "<p>&nbsp;</p>" does not.
     * @param string $html
     * @return bool
     */
    public static function hasText(string $html): bool
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(str_replace("\u{00A0}", ' ', $text)) !== '';
    }

    /**
     * Plain text version of an HTML text (from an editor) for the text part of an email
     * @param string $html
     * @return string
     */
    /**
     * Title of a prize from its description (prizes of older versions without a title): the first line as plain text,
     * at most 120 characters
     * @param string $html
     * @return string
     */
    public static function prizeTitleFromDescription(string $html): string
    {
        // like htmlToText(), but links without their address
        $text = preg_replace('#<br\s*/?>|</(p|div|li|h[1-6]|blockquote)>#i', "\n", $html) ?? '';
        $text = str_replace("\u{00A0}", ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim(preg_replace('/\s+/u', ' ', ltrim($line, '- ')) ?? '');
            if ($line !== '') {
                return mb_strlen($line) > 120 ? rtrim(mb_substr($line, 0, 119)) . '…' : $line;
            }
        }
        return '';
    }

    public static function htmlToText(string $html): string
    {
        $text = preg_replace('#<br\s*/?>#i', "\n", $html);
        $text = preg_replace('#<li[^>]*>#i', '- ', $text);
        $text = preg_replace('#</(p|div|h[1-6]|ul|ol|blockquote)>#i', "\n\n", $text);
        $text = preg_replace('#</li>#i', "\n", $text);
        $text = preg_replace('#<a\s[^>]*href="([^"]*)"[^>]*>(.*?)</a>#is', '$2 ($1)', $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);
        $text = preg_replace("/[ \t]+\n/", "\n", $text);
        $text = preg_replace("/\n{3,}/", "\n\n", $text);
        return trim($text);
    }

    // ------------------------------------------------------------------ confirmation of the prize by the winner

    /**
     * Token of the link with which a winner confirms the prize: "{participant id}-{signature}".
     * The signature is computed from the ids and a secret of the site, so nothing has to be stored and every
     * email (winner email, reminders) contains the same link.
     * @param int $drawId
     * @param int $participantId
     * @param string $secret e.g. $config->userAuthSalt
     * @return string
     */
    public static function claimToken(int $drawId, int $participantId, string $secret): string
    {
        return self::signedToken('fpd-claim', $drawId, $participantId, $secret);
    }

    /**
     * Signed token "{participant id}-{signature}" for a purpose (claim, withdraw): a token of one purpose is not valid for another
     * @param string $purpose
     * @param int $drawId
     * @param int $participantId
     * @param string $secret
     * @return string
     */
    public static function signedToken(string $purpose, int $drawId, int $participantId, string $secret): string
    {
        return $participantId . '-' . substr(hash_hmac('sha256', $purpose . '|' . $drawId . '|' . $participantId, $secret), 0, 40);
    }

    /**
     * Token of the personal link with which a prize draw manager marks prizes as sent: "{participant id}-{user id}-{signature}"
     * @param int $drawId
     * @param int $participantId the winner who is preselected, 0: all open prizes of the draw
     * @param int $userId the prize draw manager
     * @param string $secret
     * @return string
     */
    public static function shipToken(int $drawId, int $participantId, int $userId, string $secret): string
    {
        return $participantId . '-' . $userId . '-' . substr(hash_hmac('sha256', 'fpd-ship|' . $drawId . '|' . $participantId . '|' . $userId, $secret), 0, 40);
    }

    /**
     * Participant and user of a valid token of the link to mark a prize as sent
     * @param int $drawId
     * @param string $token
     * @param string $secret
     * @return array [participant id (0: all open prizes), user id], [0, 0] if the token is invalid
     */
    public static function shipTokenIds(int $drawId, string $token, string $secret): array
    {
        if (!preg_match('/^(\d{1,10})-(\d{1,10})-[0-9a-f]{40}$/', $token, $match)) {
            return [0, 0];
        }
        [$participantId, $userId] = [(int)$match[1], (int)$match[2]];
        if (!$userId || !hash_equals(self::shipToken($drawId, $participantId, $userId, $secret), $token)) {
            return [0, 0];
        }
        return [$participantId, $userId];
    }

    /**
     * The shipping companies of the module configuration: one per line, "Name | tracking URL", {tracking} in the URL
     * stands for the tracking number. Lines without a name are skipped, URLs that are not http(s) are dropped.
     * @param string $text
     * @return array list of ['name' => string, 'url' => string]; the names are unique (first one wins)
     */
    public static function parseCarriers(string $text): array
    {
        $carriers = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $parts = explode('|', $line, 2);
            $name = mb_substr(trim($parts[0]), 0, 64);
            $url = trim($parts[1] ?? '');
            if ($name === '' || isset($carriers[mb_strtolower($name)])) {
                continue;
            }
            if (!preg_match('#^https?://[^\s<>"]+$#i', $url)) {
                $url = '';
            }
            $carriers[mb_strtolower($name)] = ['name' => $name, 'url' => $url];
        }
        return array_values($carriers);
    }

    /**
     * The tracking link of a shipment: {tracking} in the URL of the shipping company replaced by the tracking number
     * @param string $url URL of the shipping company ('' = none)
     * @param string $tracking
     * @return string '' without URL or tracking number; the URL as it is if it has no {tracking}
     */
    public static function trackingUrl(string $url, string $tracking): string
    {
        $tracking = trim($tracking);
        if ($url === '' || $tracking === '') {
            return '';
        }
        return str_replace('{tracking}', rawurlencode($tracking), $url);
    }

    /**
     * The participant id of a valid signed token
     * @param string $purpose
     * @param int $drawId
     * @param string $token
     * @param string $secret
     * @return int 0 if the token is invalid
     */
    public static function signedParticipantId(string $purpose, int $drawId, string $token, string $secret): int
    {
        if (!preg_match('/^(\d{1,10})-[0-9a-f]{40}$/', $token, $match)) {
            return 0;
        }
        $id = (int)$match[1];
        return $id > 0 && hash_equals(self::signedToken($purpose, $drawId, $id, $secret), $token) ? $id : 0;
    }

    /**
     * Token of the link with which a participant withdraws the participation (or a winner declines the prize)
     * @param int $drawId
     * @param int $participantId
     * @param string $secret
     * @return string
     */
    public static function withdrawToken(int $drawId, int $participantId, string $secret): string
    {
        return self::signedToken('fpd-withdraw', $drawId, $participantId, $secret);
    }

    /**
     * The participant id of a valid withdraw token
     * @param int $drawId
     * @param string $token
     * @param string $secret
     * @return int 0 if the token is invalid
     */
    public static function withdrawParticipantId(int $drawId, string $token, string $secret): int
    {
        return self::signedParticipantId('fpd-withdraw', $drawId, $token, $secret);
    }

    /**
     * The participant id of a valid claim token
     * @param int $drawId
     * @param string $token
     * @param string $secret
     * @return int 0 if the token is invalid
     */
    public static function claimParticipantId(int $drawId, string $token, string $secret): int
    {
        return self::signedParticipantId('fpd-claim', $drawId, $token, $secret);
    }

    /**
     * Which reminder to confirm the prize is due?
     * First reminder 7 days after the winner email (only if the deadline is more than 2 days away then),
     * last reminder 2 days before the deadline.
     * @param int $notified time of the winner email
     * @param int $deadline
     * @param int $reminded reminders sent so far (0, 1, 2)
     * @param int $now
     * @return int 0 = none, 1 = first reminder, 2 = last reminder
     */
    public static function claimReminderDue(int $notified, int $deadline, int $reminded, int $now): int
    {
        if (!$notified || !$deadline || $now >= $deadline || $reminded >= 2 || $now < $notified + 86400) {
            return 0; // never on the day of the winner email (short deadlines)
        }
        if ($now >= $deadline - 2 * 86400) {
            return 2;
        }
        return $reminded < 1 && $now >= $notified + 7 * 86400 ? 1 : 0;
    }

    /**
     * Key of an email address to find variants of the same mailbox: lower case, without a sub-address after "+"
     * (max+test@example.com), for Gmail also without the dots in the local part and with googlemail.com as gmail.com
     * @param string $email
     * @return string empty string for an address without "@"
     */
    public static function emailKey(string $email): string
    {
        $email = mb_strtolower(trim($email));
        $at = mb_strrpos($email, '@');
        if ($at === false || $at === 0) {
            return '';
        }
        $local = mb_substr($email, 0, $at);
        $domain = mb_substr($email, $at + 1);
        $plus = mb_strpos($local, '+');
        if ($plus !== false && $plus > 0) {
            $local = mb_substr($local, 0, $plus);
        }
        if ($domain === 'googlemail.com') {
            $domain = 'gmail.com';
        }
        if ($domain === 'gmail.com') {
            $local = str_replace('.', '', $local);
        }
        return $local . '@' . $domain;
    }

    /**
     * Tighter spacing between the two consent checkboxes (terms, privacy) of the participation form,
     * depending on the field wrapper class of the CSS framework set in FrontendForms.
     * Unknown or own classes (none, Pico, a changed class in FrontendForms) stay as they are.
     * @param string $wrapperClass the field wrapper class of FrontendForms (field_wrapperClass)
     * @return array{first: array{remove: string, add: string}, second: array{remove: string, add: string}}
     */
    public static function compactCheckboxClasses(string $wrapperClass): array
    {
        $keep = ['remove' => '', 'add' => ''];
        return match ($wrapperClass) {
            // UIkit: the gap is the larger margin of both wrappers, so both get the small margin
            'uk-margin' => [
                'first' => ['remove' => 'uk-margin', 'add' => 'uk-margin-small'],
                'second' => ['remove' => 'uk-margin', 'add' => 'uk-margin-small'],
            ],
            // Bootstrap: the margin below the first checkbox is the gap
            'mb-3' => ['first' => ['remove' => 'mb-3', 'add' => 'mb-1'], 'second' => $keep],
            // Bulma: the spacing helper (!important) overrides the margin of .field
            'field' => ['first' => ['remove' => '', 'add' => 'mb-2'], 'second' => $keep],
            default => ['first' => $keep, 'second' => $keep],
        };
    }

    /**
     * The end of participation as shown in texts: an end at exactly 0:00 (server time) is shown as 23:59 of the day
     * before, e.g. 25.12.2026 00:00 as 24.12.2026 23:59. Other times stay as they are.
     * @param int $end
     * @return int
     */
    public static function displayEnd(int $end): int
    {
        return $end > 0 && date('H:i:s', $end) === '00:00:00' ? $end - 60 : $end;
    }
}
