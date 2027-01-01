<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/*
 * Database access for the participants of all prize draws.
 * Participants are stored in a custom table (not as pages), so they can be
 * queried fast and removed completely (GDPR) with a single statement.
 *
 * File name: ParticipantRepository.php
 */

use PDO;
use ProcessWire\Wire;

class ParticipantRepository extends Wire
{
    public const TABLE = 'frontend_prizedraw_participants';
    public const STATS_TABLE = 'frontend_prizedraw_statistics'; // anonymous statistics kept after the deletion of the participants

    public const STATUS_PENDING = 0; // registered, but email address not confirmed yet (double opt-in)
    public const STATUS_CONFIRMED = 1; // email address confirmed -> takes part in the draw

    /**
     * Create the participants table (called on module install)
     * @return void
     */
    public function createTable(): void
    {
        $config = $this->wire('config');
        $engine = $config->dbEngine ?: 'InnoDB';
        $charset = $config->dbCharset ?: 'utf8mb4';
        $table = self::TABLE;

        $sql = "CREATE TABLE IF NOT EXISTS `$table` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `draw_id` INT UNSIGNED NOT NULL,
            `email` VARCHAR(250) NOT NULL,
            `email_key` VARCHAR(250) NULL DEFAULT NULL,
            `firstname` VARCHAR(128) NOT NULL DEFAULT '',
            `lastname` VARCHAR(128) NOT NULL DEFAULT '',
            `gender` VARCHAR(64) NULL DEFAULT NULL,
            `birthdate` DATE NULL DEFAULT NULL,
            `answer` VARCHAR(255) NULL DEFAULT NULL,
            `answer_correct` TINYINT UNSIGNED NULL DEFAULT NULL,
            `extra` TEXT NULL DEFAULT NULL,
            `status` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `token` CHAR(64) NULL DEFAULT NULL,
            `is_winner` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `place` INT UNSIGNED NULL DEFAULT NULL,
            `excluded` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `drawn_at` DATETIME NULL DEFAULT NULL,
            `notified_at` DATETIME NULL DEFAULT NULL,
            `queued_at` DATETIME NULL DEFAULT NULL,
            `mail_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `mail_failed` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `consolation_queued_at` DATETIME NULL DEFAULT NULL,
            `consolation_sent_at` DATETIME NULL DEFAULT NULL,
            `page_id` INT UNSIGNED NULL DEFAULT NULL,
            `language_id` INT UNSIGNED NULL DEFAULT NULL,
            `publish_consent` TINYINT UNSIGNED NOT NULL DEFAULT 1,
            `name_hidden_by` VARCHAR(128) NULL DEFAULT NULL,
            `reminder_token` CHAR(64) NULL DEFAULT NULL,
            `reminded_at` DATETIME NULL DEFAULT NULL,
            `claim_deadline` DATETIME NULL DEFAULT NULL,
            `claim_reminded` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `claimed_at` DATETIME NULL DEFAULT NULL,
            `street` VARCHAR(250) NULL DEFAULT NULL,
            `zip` VARCHAR(20) NULL DEFAULT NULL,
            `city` VARCHAR(128) NULL DEFAULT NULL,
            `country` VARCHAR(128) NULL DEFAULT NULL,
            `phone` VARCHAR(64) NULL DEFAULT NULL,
            `shipped_at` DATETIME NULL DEFAULT NULL,
            `shipped_by` VARCHAR(128) NULL DEFAULT NULL,
            `tracking_number` VARCHAR(128) NULL DEFAULT NULL,
            `carrier` VARCHAR(64) NULL DEFAULT NULL,
            `partner_method` VARCHAR(16) NULL DEFAULT NULL,
            `partner_email` VARCHAR(250) NULL DEFAULT NULL,
            `forfeited_at` DATETIME NULL DEFAULT NULL,
            `erase_requested_at` DATETIME NULL DEFAULT NULL,
            `anonymized_at` DATETIME NULL DEFAULT NULL,
            `message_queued_at` DATETIME NULL DEFAULT NULL,
            `created` DATETIME NOT NULL,
            `confirmed_at` DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `draw_email` (`draw_id`, `email`),
            KEY `draw_email_key` (`draw_id`, `email_key`),
            UNIQUE KEY `token` (`token`),
            KEY `draw_status` (`draw_id`, `status`),
            KEY `draw_winner` (`draw_id`, `is_winner`),
            KEY `queued` (`queued_at`),
            KEY `consolation_queued` (`consolation_queued_at`),
            KEY `message_queued` (`message_queued_at`),
            KEY `reminder_token` (`reminder_token`)
        ) ENGINE=$engine DEFAULT CHARSET=$charset";

        $this->wire('database')->exec($sql);
        $this->addMissingColumns();
        $this->fillEmailKeys();
        $this->wire('database')->exec('CREATE TABLE IF NOT EXISTS `' . self::STATS_TABLE . '` (
            `draw_id` INT UNSIGNED NOT NULL,
            `data` MEDIUMTEXT NOT NULL,
            `created` DATETIME NOT NULL,
            PRIMARY KEY (`draw_id`)
        ) ENGINE=' . $engine . ' DEFAULT CHARSET=' . $charset);
    }

    /**
     * Columns added in later versions (tables created by older versions get them on upgrade)
     * @return array column name => definition
     */
    protected function laterColumns(): array
    {
        return [
            'answer' => "VARCHAR(255) NULL DEFAULT NULL AFTER `birthdate`",
            'answer_correct' => "TINYINT UNSIGNED NULL DEFAULT NULL AFTER `answer`",
            'extra' => "TEXT NULL DEFAULT NULL AFTER `answer_correct`", // additional form fields (JSON)
            'place' => "INT UNSIGNED NULL DEFAULT NULL AFTER `is_winner`",
            'excluded' => "TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `place`",
            'drawn_at' => "DATETIME NULL DEFAULT NULL AFTER `excluded`",
            'queued_at' => "DATETIME NULL DEFAULT NULL AFTER `notified_at`",
            'mail_attempts' => "TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `queued_at`",
            'mail_failed' => "TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `mail_attempts`",
            'consolation_queued_at' => "DATETIME NULL DEFAULT NULL AFTER `mail_failed`",
            'consolation_sent_at' => "DATETIME NULL DEFAULT NULL AFTER `consolation_queued_at`",
            'page_id' => "INT UNSIGNED NULL DEFAULT NULL AFTER `consolation_sent_at`",
            'reminder_token' => "CHAR(64) NULL DEFAULT NULL AFTER `page_id`, ADD KEY `reminder_token` (`reminder_token`)",
            'reminded_at' => "DATETIME NULL DEFAULT NULL AFTER `reminder_token`",
            // confirmation of the prize by the winner: deadline, reminders, postal address, shipping
            'claim_deadline' => "DATETIME NULL DEFAULT NULL AFTER `reminded_at`",
            'claim_reminded' => "TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `claim_deadline`",
            'claimed_at' => "DATETIME NULL DEFAULT NULL AFTER `claim_reminded`",
            'street' => "VARCHAR(250) NULL DEFAULT NULL AFTER `claimed_at`",
            'zip' => "VARCHAR(20) NULL DEFAULT NULL AFTER `street`",
            'city' => "VARCHAR(128) NULL DEFAULT NULL AFTER `zip`",
            'country' => "VARCHAR(128) NULL DEFAULT NULL AFTER `city`",
            'phone' => "VARCHAR(64) NULL DEFAULT NULL AFTER `country`",
            'shipped_at' => "DATETIME NULL DEFAULT NULL AFTER `phone`",
            'forfeited_at' => "DATETIME NULL DEFAULT NULL AFTER `shipped_at`",
            // language of the participant at the registration: every email goes out in this language
            'language_id' => "INT UNSIGNED NULL DEFAULT NULL AFTER `page_id`",
            // salutation from the select of FrontendForms (the option text in the language of the participant)
            'gender' => "VARCHAR(64) NULL DEFAULT NULL AFTER `lastname`",
            // unconfirmed registrations: personal data removed at the draw, the row stays for the anonymous statistics
            'anonymized_at' => "DATETIME NULL DEFAULT NULL AFTER `forfeited_at`",
            // the address without sub-address (+...) and Gmail dots: one entry per mailbox
            'email_key' => "VARCHAR(250) NULL DEFAULT NULL AFTER `email`, ADD KEY `draw_email_key` (`draw_id`, `email_key`)",
            // a message of the prize draw managers to the participants, sent through the mail queue
            'message_queued_at' => "DATETIME NULL DEFAULT NULL AFTER `anonymized_at`, ADD KEY `message_queued` (`message_queued_at`)",
            // consent to publish the first name and the initial of the last name as a winner (optional checkbox);
            // participants of older versions agreed with the terms of participation: 1
            'publish_consent' => "TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `language_id`",
            // the name was hidden in the management (name of the user): can be shown again if it was a mistake
            'name_hidden_by' => "VARCHAR(128) NULL DEFAULT NULL AFTER `publish_consent`",
            // who marked the prize as sent (name of the user)
            'shipped_by' => "VARCHAR(128) NULL DEFAULT NULL AFTER `shipped_at`",
            // tracking number of the shipment (optional, for the email to the winner)
            'tracking_number' => "VARCHAR(128) NULL DEFAULT NULL AFTER `shipped_by`",
            // shipping company of the shipment (name from the module configuration, for the tracking link)
            'carrier' => "VARCHAR(64) NULL DEFAULT NULL AFTER `tracking_number`",
            'erase_requested_at' => "DATETIME NULL DEFAULT NULL AFTER `forfeited_at`",
            // prizes of a partner company: how the data was passed on (manual, email) and to which address
            'partner_method' => "VARCHAR(16) NULL DEFAULT NULL AFTER `carrier`",
            'partner_email' => "VARCHAR(250) NULL DEFAULT NULL AFTER `partner_method`",
        ];
    }

    /**
     * Add the columns of newer versions to an existing table
     * @return void
     */
    public function addMissingColumns(): void
    {
        $database = $this->wire('database');
        $existing = $database->query('SHOW COLUMNS FROM `' . self::TABLE . '`')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($this->laterColumns() as $name => $definition) {
            if (!in_array($name, $existing, true)) {
                $database->exec('ALTER TABLE `' . self::TABLE . "` ADD `$name` $definition");
            }
        }
    }

    /**
     * Fill the email key of rows saved before the column existed
     * @return int number of updated rows
     */
    public function fillEmailKeys(): int
    {
        $database = $this->wire('database');
        $rows = $database->query('SELECT `id`, `email` FROM `' . self::TABLE . '` WHERE `email_key` IS NULL AND `anonymized_at` IS NULL')->fetchAll(PDO::FETCH_ASSOC);
        $update = $database->prepare('UPDATE `' . self::TABLE . '` SET `email_key` = :key WHERE `id` = :id');
        foreach ($rows as $row) {
            $update->execute([':key' => Rules::emailKey((string)$row['email']), ':id' => (int)$row['id']]);
        }
        return count($rows);
    }

    /**
     * Add a new (not yet confirmed) participant
     * @param int $drawId
     * @param array $data keys: email, firstname, lastname, birthdate (YYYY-MM-DD or null), answer, answer_correct (bool|null), extra (array: additional form fields, see Rules::decodeExtra), token (hash), page_id (page with the form),
     *     language_id (language of the participant, 0 = default), publish_consent (bool: the name may be published as a winner, default no)
     * @param int|null $now timestamp
     * @return int id of the new row
     */
    public function add(int $drawId, array $data, ?int $now = null): int
    {
        $sql = 'INSERT INTO `' . self::TABLE . '`
            (`draw_id`, `email`, `email_key`, `gender`, `firstname`, `lastname`, `birthdate`, `answer`, `answer_correct`, `extra`, `status`, `token`, `page_id`, `language_id`, `publish_consent`, `created`)
            VALUES (:draw, :email, :key, :gender, :firstname, :lastname, :birthdate, :answer, :correct, :extra, :status, :token, :page, :language, :publish, :created)';
        $correct = $data['answer_correct'] ?? null;
        $query = $this->wire('database')->prepare($sql);
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->bindValue(':email', mb_strtolower(trim((string)$data['email'])));
        $query->bindValue(':key', Rules::emailKey((string)$data['email']));
        $gender = Rules::salutation((string)($data['gender'] ?? '')); // "none": nothing stored
        $query->bindValue(':gender', $gender !== '' ? mb_substr($gender, 0, 64) : null);
        $query->bindValue(':firstname', trim((string)($data['firstname'] ?? '')));
        $query->bindValue(':lastname', trim((string)($data['lastname'] ?? '')));
        $query->bindValue(':birthdate', ($data['birthdate'] ?? '') !== '' ? $data['birthdate'] : null);
        $query->bindValue(':answer', ($data['answer'] ?? '') !== '' ? mb_substr((string)$data['answer'], 0, 255) : null);
        $query->bindValue(':correct', $correct === null ? null : (int)(bool)$correct, $correct === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $extra = array_values((array)($data['extra'] ?? []));
        $query->bindValue(':extra', $extra ? json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null, $extra ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $query->bindValue(':status', self::STATUS_PENDING, PDO::PARAM_INT);
        $query->bindValue(':token', $data['token'] ?? null);
        $page = (int)($data['page_id'] ?? 0);
        $query->bindValue(':page', $page ?: null, $page ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $language = (int)($data['language_id'] ?? 0);
        $query->bindValue(':language', $language ?: null, $language ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $query->bindValue(':publish', (int)!empty($data['publish_consent']), PDO::PARAM_INT);
        $query->bindValue(':created', date('Y-m-d H:i:s', $now ?? time()));
        $query->execute();
        return (int)$this->wire('database')->lastInsertId();
    }

    /**
     * Consent to publish the name as a winner: given or withdrawn
     * @param int $drawId
     * @param int $participantId
     * @param bool $consent
     * @param string $hiddenBy name of the user who hid the name in the management (empty: the participant withdrew the consent)
     * @return bool false if the participant does not exist or nothing changed
     */
    public function setPublishConsent(int $drawId, int $participantId, bool $consent, string $hiddenBy = ''): bool
    {
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `publish_consent` = :consent, `name_hidden_by` = :by WHERE `draw_id` = :draw AND `id` = :id');
        $query->bindValue(':consent', (int)$consent, PDO::PARAM_INT);
        $query->bindValue(':by', !$consent && $hiddenBy !== '' ? mb_substr($hiddenBy, 0, 128) : null, $consent || $hiddenBy === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->execute();
        return $query->rowCount() > 0;
    }

    /**
     * The participant whose participation is not confirmed yet, by the token of the confirmation link
     * @param int $drawId
     * @param string $tokenHash hash of the token (Rules::hashToken)
     * @return array|null null if the token is unknown or already confirmed
     */
    public function pendingByToken(int $drawId, string $tokenHash): ?array
    {
        $query = $this->wire('database')->prepare('SELECT * FROM `' . self::TABLE . '` WHERE `draw_id` = :draw AND (`token` = :token OR `reminder_token` = :token2) AND `status` = :status LIMIT 1');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->bindValue(':token', $tokenHash);
        $query->bindValue(':token2', $tokenHash);
        $query->bindValue(':status', self::STATUS_PENDING, PDO::PARAM_INT);
        $query->execute();
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Confirm a participation with the token from the confirmation link.
     * The token confirms only once; its hash is kept so that a second click can be recognized (confirmedByToken()).
     * @param int $drawId
     * @param string $tokenHash hash of the token (Rules::hashToken)
     * @param int|null $now
     * @return array|null the confirmed participant, null if the token is unknown or already used
     */
    public function confirm(int $drawId, string $tokenHash, ?int $now = null): ?array
    {
        $database = $this->wire('database');
        $query = $database->prepare('SELECT * FROM `' . self::TABLE . '` WHERE `draw_id` = :draw AND (`token` = :token OR `reminder_token` = :token2) AND `status` = :status LIMIT 1');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->bindValue(':token', $tokenHash);
        $query->bindValue(':token2', $tokenHash);
        $query->bindValue(':status', self::STATUS_PENDING, PDO::PARAM_INT);
        $query->execute();
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $update = $database->prepare('UPDATE `' . self::TABLE . '` SET `status` = :status, `confirmed_at` = :confirmed WHERE `id` = :id');
        $update->bindValue(':status', self::STATUS_CONFIRMED, PDO::PARAM_INT);
        $update->bindValue(':confirmed', date('Y-m-d H:i:s', $now ?? time()));
        $update->bindValue(':id', (int)$row['id'], PDO::PARAM_INT);
        $update->execute();
        $row['status'] = self::STATUS_CONFIRMED;
        return $row;
    }

    /**
     * The participant whose participation was already confirmed with this token (second click on the link)
     * @param int $drawId
     * @param string $tokenHash hash of the token (Rules::hashToken)
     * @return array|null null if the token is unknown or not confirmed yet
     */
    public function confirmedByToken(int $drawId, string $tokenHash): ?array
    {
        $query = $this->wire('database')->prepare('SELECT * FROM `' . self::TABLE . '` WHERE `draw_id` = :draw AND (`token` = :token OR `reminder_token` = :token2) AND `status` <> :status LIMIT 1');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->bindValue(':token', $tokenHash);
        $query->bindValue(':token2', $tokenHash);
        $query->bindValue(':status', self::STATUS_PENDING, PDO::PARAM_INT);
        $query->execute();
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Unconfirmed participants who registered at least $after seconds ago and got no reminder yet
     * @param int[] $drawIds only these draws (running, not drawn yet)
     * @param int $limit
     * @param int|null $now
     * @param int $after seconds after the registration
     * @return array rows, oldest first
     */
    public function dueReminders(array $drawIds, int $limit, ?int $now = null, int $after = 86400): array
    {
        $drawIds = array_values(array_filter(array_map('intval', $drawIds)));
        if (!$drawIds || $limit < 1) {
            return [];
        }
        $query = $this->wire('database')->prepare('SELECT * FROM `' . self::TABLE . '`
            WHERE `draw_id` IN (' . implode(',', $drawIds) . ') AND `status` = :status AND `reminded_at` IS NULL AND `anonymized_at` IS NULL AND `created` <= :before
            ORDER BY `created`, `id` LIMIT ' . $limit);
        $query->bindValue(':status', self::STATUS_PENDING, PDO::PARAM_INT);
        $query->bindValue(':before', date('Y-m-d H:i:s', ($now ?? time()) - $after));
        $query->execute();
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Remember the reminder: only one per participant; its link has a new token, the first link stays valid
     * @param int $participantId
     * @param string $tokenHash hash of the token in the reminder link
     * @param int|null $now
     * @return void
     */
    public function markReminded(int $participantId, string $tokenHash, ?int $now = null): void
    {
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `reminded_at` = :now, `reminder_token` = :token WHERE `id` = :id');
        $query->bindValue(':now', date('Y-m-d H:i:s', $now ?? time()));
        $query->bindValue(':token', $tokenHash);
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->execute();
    }

    /**
     * IDs of the pages on which the participants of a draw registered (the pages that show the draw), most used first
     * @param int $drawId
     * @return int[]
     */
    public function pageIds(int $drawId): array
    {
        $query = $this->wire('database')->prepare('SELECT `page_id`, COUNT(*) AS `n` FROM `' . self::TABLE . '`
            WHERE `draw_id` = :draw AND `page_id` IS NOT NULL GROUP BY `page_id` ORDER BY `n` DESC, `page_id`');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        return array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * The columns of the participants that the statistics need (no names, no email addresses)
     * @param int $drawId
     * @return array
     */
    public function statisticRows(int $drawId): array
    {
        $query = $this->wire('database')->prepare('SELECT `created`, `confirmed_at`, `reminded_at`, `status`, `answer`, `answer_correct`, `page_id`
            FROM `' . self::TABLE . '` WHERE `draw_id` = :draw');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Store the anonymous statistics of a draw (snapshot before the deletion of the participants)
     * @param int $drawId
     * @param array $statistics Statistics::aggregate()
     * @param int|null $now
     * @return void
     */
    public function saveStatistics(int $drawId, array $statistics, ?int $now = null): void
    {
        $database = $this->wire('database');
        $database->prepare('DELETE FROM `' . self::STATS_TABLE . '` WHERE `draw_id` = :draw')->execute([':draw' => $drawId]);
        $query = $database->prepare('INSERT INTO `' . self::STATS_TABLE . '` (`draw_id`, `data`, `created`) VALUES (:draw, :data, :created)');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->bindValue(':data', json_encode($statistics, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $query->bindValue(':created', date('Y-m-d H:i:s', $now ?? time()));
        $query->execute();
    }

    /**
     * The stored statistics of a draw
     * @param int $drawId
     * @return array|null null if there is no snapshot
     */
    public function loadStatistics(int $drawId): ?array
    {
        $query = $this->wire('database')->prepare('SELECT `data` FROM `' . self::STATS_TABLE . '` WHERE `draw_id` = :draw');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        $data = $query->fetchColumn();
        $statistics = is_string($data) ? json_decode($data, true) : null;
        if (is_array($statistics)) {
            unset($statistics['public_winners']); // not part of the statistics, see loadPublicWinners()
        }
        return is_array($statistics) ? $statistics : null;
    }

    /**
     * The public list of winners kept after the deletion of the participants (stored with the statistics):
     * only the place and the short name ("Max M.") of the winners who agreed to the publication
     * @param int $drawId
     * @return array [['place' => int, 'name' => string (empty: anonymous), 'hidden_by' => string|null (hidden in the management), 'hidden_name' => string], ...]
     */
    public function loadPublicWinners(int $drawId): array
    {
        $query = $this->wire('database')->prepare('SELECT `data` FROM `' . self::STATS_TABLE . '` WHERE `draw_id` = :draw');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        $data = $query->fetchColumn();
        $data = is_string($data) ? json_decode($data, true) : null;
        $winners = is_array($data) && is_array($data['public_winners'] ?? null) ? $data['public_winners'] : [];
        return array_values(array_map(fn($winner) => ['place' => (int)($winner['place'] ?? 0), 'name' => (string)($winner['name'] ?? ''),
            // hidden in the management: the name is kept, so it can be shown again if it was a mistake
            'hidden_by' => (string)($winner['hidden_name'] ?? '') !== '' ? (string)($winner['hidden_by'] ?? '') : null,
            'hidden_name' => (string)($winner['hidden_name'] ?? '')], $winners));
    }

    /**
     * Remove a name from the public list of winners kept after the deletion (the consent was withdrawn)
     * @param int $drawId
     * @param int $place
     * @param string $hiddenBy name of the user who hid it in the management: the name is kept hidden, so it can be shown
     *   again (restorePublicWinner()); empty: the name is removed
     * @return bool false if there is no published name for this place
     */
    public function hidePublicWinner(int $drawId, int $place, string $hiddenBy = ''): bool
    {
        return $this->changePublicWinner($drawId, $place, function (array $winner) use ($hiddenBy): ?array {
            if ((string)($winner['name'] ?? '') === '') {
                return null;
            }
            if ($hiddenBy !== '') {
                // hidden in the management: keep the name, so it can be shown again if it was a mistake
                $winner['hidden_name'] = $winner['name'];
                $winner['hidden_by'] = mb_substr($hiddenBy, 0, 128);
            } else {
                unset($winner['hidden_name'], $winner['hidden_by']);
            }
            $winner['name'] = '';
            return $winner;
        });
    }

    /**
     * Show a name of the public list again that was hidden in the management (see hidePublicWinner())
     * @param int $drawId
     * @param int $place
     * @return bool false if there is no hidden name for this place
     */
    public function restorePublicWinner(int $drawId, int $place): bool
    {
        return $this->changePublicWinner($drawId, $place, function (array $winner): ?array {
            if ((string)($winner['hidden_name'] ?? '') === '') {
                return null;
            }
            $winner['name'] = $winner['hidden_name'];
            unset($winner['hidden_name'], $winner['hidden_by']);
            return $winner;
        });
    }

    /**
     * Change one place of the public list of winners kept after the deletion
     * @param int $drawId
     * @param int $place
     * @param callable $change gets the entry, returns the changed entry or null for no change
     * @return bool true if something changed
     */
    protected function changePublicWinner(int $drawId, int $place, callable $change): bool
    {
        $database = $this->wire('database');
        $query = $database->prepare('SELECT `data` FROM `' . self::STATS_TABLE . '` WHERE `draw_id` = :draw');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        $data = $query->fetchColumn();
        $data = is_string($data) ? json_decode($data, true) : null;
        if (!is_array($data) || !is_array($data['public_winners'] ?? null)) {
            return false;
        }
        $changed = false;
        foreach ($data['public_winners'] as $i => $winner) {
            if ((int)($winner['place'] ?? 0) !== $place || !is_array($winner)) {
                continue;
            }
            $new = $change($winner);
            if ($new !== null) {
                $data['public_winners'][$i] = $new;
                $changed = true;
            }
        }
        if ($changed) {
            $update = $database->prepare('UPDATE `' . self::STATS_TABLE . '` SET `data` = :data WHERE `draw_id` = :draw');
            $update->bindValue(':data', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $update->bindValue(':draw', $drawId, PDO::PARAM_INT);
            $update->execute();
        }
        return $changed;
    }

    /**
     * Remove the stored statistics (the draw page was deleted)
     * @param int $drawId
     * @return void
     */
    public function deleteStatistics(int $drawId): void
    {
        $this->wire('database')->prepare('DELETE FROM `' . self::STATS_TABLE . '` WHERE `draw_id` = :draw')->execute([':draw' => $drawId]);
    }

    /**
     * Drop the participants table (called on module uninstall)
     * @return void
     */
    public function dropTable(): void
    {
        $this->wire('database')->exec('DROP TABLE IF EXISTS `' . self::TABLE . '`');
        $this->wire('database')->exec('DROP TABLE IF EXISTS `' . self::STATS_TABLE . '`');
    }

    /**
     * Number of participants of a draw, optionally filtered by status
     * @param int $drawId
     * @param int|null $status
     * @return int
     */
    public function countByDraw(int $drawId, ?int $status = null): int
    {
        $sql = 'SELECT COUNT(*) FROM `' . self::TABLE . '` WHERE `draw_id` = :draw';
        if ($status !== null) {
            $sql .= ' AND `status` = :status';
        }
        $query = $this->wire('database')->prepare($sql);
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        if ($status !== null) {
            $query->bindValue(':status', $status, PDO::PARAM_INT);
        }
        $query->execute();
        return (int)$query->fetchColumn();
    }

    /**
     * Statistics for all draws in one query
     * "eligible" = confirmed and the prize question answered correctly (or no question)
     * @return array [drawId => ['total' => int, 'confirmed' => int, 'eligible' => int, 'winners' => int]]
     */
    public function statsForAllDraws(): array
    {
        $sql = 'SELECT `draw_id`, COUNT(*) AS total,
                SUM(`status` = ' . self::STATUS_CONFIRMED . ') AS confirmed,
                SUM(`status` = ' . self::STATUS_CONFIRMED . ' AND (`answer_correct` IS NULL OR `answer_correct` = 1)) AS eligible,
                SUM(`is_winner` = 1) AS winners
                FROM `' . self::TABLE . '` GROUP BY `draw_id`';
        $stats = [];
        foreach ($this->wire('database')->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $stats[(int)$row['draw_id']] = [
                'total' => (int)$row['total'],
                'confirmed' => (int)$row['confirmed'],
                'eligible' => (int)$row['eligible'],
                'winners' => (int)$row['winners'],
            ];
        }
        return $stats;
    }

    /**
     * Check if an email address or a variant of it (max+1@example.com, m.a.x@gmail.com) already takes part in a draw
     * @param int $drawId
     * @param string $email
     * @return bool
     */
    public function emailExists(int $drawId, string $email): bool
    {
        $query = $this->wire('database')->prepare('SELECT 1 FROM `' . self::TABLE . '` WHERE `draw_id` = :draw AND (`email` = :email OR `email_key` = :key) LIMIT 1');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->bindValue(':email', mb_strtolower(trim($email)));
        $query->bindValue(':key', Rules::emailKey($email));
        $query->execute();
        return (bool)$query->fetchColumn();
    }

    /**
     * Delete all participants of a draw (GDPR)
     * @param int $drawId
     * @return int number of deleted rows
     */
    public function deleteByDraw(int $drawId): int
    {
        $query = $this->wire('database')->prepare('DELETE FROM `' . self::TABLE . '` WHERE `draw_id` = :draw');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        return $query->rowCount();
    }

    /**
     * Delete one participant (the participation is withdrawn)
     * @param int $drawId
     * @param int $participantId
     * @return bool false if the participant does not exist (any more)
     */
    public function deleteParticipant(int $drawId, int $participantId): bool
    {
        $query = $this->wire('database')->prepare('DELETE FROM `' . self::TABLE . '` WHERE `draw_id` = :draw AND `id` = :id');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->execute();
        return $query->rowCount() === 1;
    }

    // ------------------------------------------------------------------ draw

    /**
     * SQL condition for participants that take part in the draw:
     * confirmed, correct answer (or no question), not yet a winner, not excluded
     */
    protected const ELIGIBLE = '`status` = 1 AND (`answer_correct` IS NULL OR `answer_correct` = 1) AND `is_winner` = 0 AND `excluded` = 0 AND `anonymized_at` IS NULL';

    /**
     * Ids of all participants that can still be drawn
     * @param int $drawId
     * @return int[]
     */
    public function eligibleIds(int $drawId): array
    {
        $query = $this->wire('database')->prepare('SELECT `id` FROM `' . self::TABLE . '` WHERE `draw_id` = :draw AND ' . self::ELIGIBLE . ' ORDER BY `id`');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        return array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Make a participant the winner of a place
     * @param int $drawId
     * @param int $participantId
     * @param int $place
     * @param int|null $now
     * @return bool false if the participant cannot be drawn (anymore)
     */
    public function setWinner(int $drawId, int $participantId, int $place, ?int $now = null): bool
    {
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `is_winner` = 1, `place` = :place, `drawn_at` = :drawn
            WHERE `id` = :id AND `draw_id` = :draw AND ' . self::ELIGIBLE);
        $query->bindValue(':place', $place, PDO::PARAM_INT);
        $query->bindValue(':drawn', date('Y-m-d H:i:s', $now ?? time()));
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        return $query->rowCount() === 1;
    }

    /**
     * All winners of a draw, sorted by place
     * @param int $drawId
     * @return array rows
     */
    public function winners(int $drawId): array
    {
        $query = $this->wire('database')->prepare('SELECT * FROM `' . self::TABLE . '` WHERE `draw_id` = :draw AND `is_winner` = 1 ORDER BY `place`, `id`');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Get one participant of a draw
     * @param int $drawId
     * @param int $participantId
     * @return array|null
     */
    public function get(int $drawId, int $participantId): ?array
    {
        $query = $this->wire('database')->prepare('SELECT * FROM `' . self::TABLE . '` WHERE `draw_id` = :draw AND `id` = :id');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->execute();
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * All participants of a draw: winners first (by place), then by date of registration
     * @param int $drawId
     * @param int $limit
     * @return array rows
     */
    public function listByDraw(int $drawId, int $limit = 1000): array
    {
        $query = $this->wire('database')->prepare('SELECT * FROM `' . self::TABLE . '` WHERE `draw_id` = :draw AND `anonymized_at` IS NULL
            ORDER BY `is_winner` DESC, `place`, `created`, `id` LIMIT ' . max(1, $limit));
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * A winner gives up the place (does not answer, ...): no winner any more and excluded from further draws
     * @param int $drawId
     * @param int $participantId
     * @return int|null the place that is free now, null if the participant is no winner
     */
    public function removeWinner(int $drawId, int $participantId): ?int
    {
        $winner = $this->get($drawId, $participantId);
        if (!$winner || !(int)$winner['is_winner']) {
            return null;
        }
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `is_winner` = 0, `place` = NULL, `excluded` = 1, `queued_at` = NULL WHERE `id` = :id AND `is_winner` = 1');
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->execute();
        return $query->rowCount() === 1 ? (int)$winner['place'] : null; // null: another request was faster
    }

    /**
     * Remember that a winner was notified by email
     * @param int $participantId
     * @param int|null $now
     * @return void
     */
    public function markNotified(int $participantId, ?int $now = null): void
    {
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `notified_at` = :now, `queued_at` = NULL, `mail_failed` = 0 WHERE `id` = :id');
        $query->bindValue(':now', date('Y-m-d H:i:s', $now ?? time()));
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->execute();
    }

    // ------------------------------------------------------------------ mail queue (winner emails in batches)

    /** After this many failed attempts a winner email is not tried again */
    public const MAX_MAIL_ATTEMPTS = 3;

    /**
     * Put the winner emails of a draw into the queue
     * @param int $drawId
     * @param bool $onlyNew only winners who have not been informed yet
     * @param int|null $now
     * @return int number of queued emails
     */
    public function queueWinners(int $drawId, bool $onlyNew = true, ?int $now = null): int
    {
        $sql = 'UPDATE `' . self::TABLE . '` SET `queued_at` = :now, `mail_attempts` = 0, `mail_failed` = 0
            WHERE `draw_id` = :draw AND `is_winner` = 1 AND `queued_at` IS NULL' . ($onlyNew ? ' AND `notified_at` IS NULL' : '');
        $query = $this->wire('database')->prepare($sql);
        $query->bindValue(':now', date('Y-m-d H:i:s', $now ?? time()));
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        return $query->rowCount();
    }

    /**
     * The next queued winner emails of all draws, oldest first
     * @param int $limit
     * @return array rows of the participants table
     */
    public function queuedBatch(int $limit): array
    {
        $query = $this->wire('database')->prepare('SELECT * FROM `' . self::TABLE . '`
            WHERE `queued_at` IS NOT NULL AND `is_winner` = 1 ORDER BY `queued_at`, `draw_id`, `place`, `id` LIMIT ' . max(1, $limit));
        $query->execute();
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * A queued email could not be sent: count the attempt, give up after MAX_MAIL_ATTEMPTS
     * @param int $participantId
     * @return bool true if the email is given up (failed for good)
     */
    public function markMailAttempt(int $participantId): bool
    {
        $database = $this->wire('database');
        $query = $database->prepare('UPDATE `' . self::TABLE . '` SET `mail_attempts` = `mail_attempts` + 1 WHERE `id` = :id');
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->execute();
        $query = $database->prepare('UPDATE `' . self::TABLE . '` SET `mail_failed` = 1, `queued_at` = NULL
            WHERE `id` = :id AND `mail_attempts` >= ' . self::MAX_MAIL_ATTEMPTS);
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->execute();
        return $query->rowCount() === 1;
    }

    /**
     * State of the winner emails of a draw
     * @param int $drawId
     * @return array ['sent' => int, 'queued' => int, 'failed' => int, 'total' => int]
     */
    public function mailStats(int $drawId): array
    {
        $query = $this->wire('database')->prepare('SELECT COUNT(*) AS total,
                SUM(`notified_at` IS NOT NULL) AS sent,
                SUM(`queued_at` IS NOT NULL) AS queued,
                SUM(`mail_failed` = 1) AS failed
            FROM `' . self::TABLE . '` WHERE `draw_id` = :draw AND `is_winner` = 1');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        $row = $query->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'sent' => (int)($row['sent'] ?? 0),
            'queued' => (int)($row['queued'] ?? 0),
            'failed' => (int)($row['failed'] ?? 0),
            'total' => (int)($row['total'] ?? 0),
        ];
    }

    /**
     * Total number of queued emails of all draws
     * @return int
     */
    public function countQueued(): int
    {
        return (int)$this->wire('database')->query('SELECT COUNT(*) FROM `' . self::TABLE . '` WHERE `queued_at` IS NOT NULL AND `is_winner` = 1')->fetchColumn()
            + $this->countQueuedConsolations() + $this->countQueuedMessages();
    }

    // ------------------------------------------------------------------ messages of the managers to the participants

    /** Recipients of a message: all confirmed participants, also the unconfirmed ones, or only the winners */
    public const MESSAGE_GROUPS = [
        'confirmed' => '`status` = 1 AND `anonymized_at` IS NULL',
        'all' => '`anonymized_at` IS NULL',
        'winners' => '`is_winner` = 1 AND `anonymized_at` IS NULL',
    ];

    /**
     * Number of recipients of a message
     * @param int $drawId
     * @param string $group key of MESSAGE_GROUPS
     * @return int
     */
    public function countMessageRecipients(int $drawId, string $group): int
    {
        $condition = self::MESSAGE_GROUPS[$group] ?? self::MESSAGE_GROUPS['confirmed'];
        $query = $this->wire('database')->prepare('SELECT COUNT(*) FROM `' . self::TABLE . '` WHERE `draw_id` = :draw AND ' . $condition);
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        return (int)$query->fetchColumn();
    }

    /**
     * Put a message to a group of participants into the mail queue
     * @param int $drawId
     * @param string $group key of MESSAGE_GROUPS
     * @param int|null $now
     * @return int number of queued emails
     */
    public function queueMessage(int $drawId, string $group, ?int $now = null): int
    {
        $condition = self::MESSAGE_GROUPS[$group] ?? self::MESSAGE_GROUPS['confirmed'];
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `message_queued_at` = :now
            WHERE `draw_id` = :draw AND `message_queued_at` IS NULL AND ' . $condition);
        $query->bindValue(':now', date('Y-m-d H:i:s', $now ?? time()));
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        return $query->rowCount();
    }

    /**
     * The next queued messages of all draws, oldest first
     * @param int $limit
     * @return array rows of the participants table
     */
    public function queuedMessageBatch(int $limit): array
    {
        if ($limit < 1) {
            return [];
        }
        $query = $this->wire('database')->prepare('SELECT * FROM `' . self::TABLE . '`
            WHERE `message_queued_at` IS NOT NULL ORDER BY `message_queued_at`, `draw_id`, `id` LIMIT ' . $limit);
        $query->execute();
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * A message was sent (or could not be sent: it is not tried again)
     * @param int $participantId
     * @return void
     */
    public function markMessage(int $participantId): void
    {
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `message_queued_at` = NULL WHERE `id` = :id');
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->execute();
    }

    /**
     * Number of queued messages, of one draw or of all draws
     * @param int|null $drawId
     * @return int
     */
    public function countQueuedMessages(?int $drawId = null): int
    {
        $query = $this->wire('database')->prepare('SELECT COUNT(*) FROM `' . self::TABLE . '` WHERE `message_queued_at` IS NOT NULL'
            . ($drawId !== null ? ' AND `draw_id` = :draw' : ''));
        if ($drawId !== null) {
            $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        }
        $query->execute();
        return (int)$query->fetchColumn();
    }

    // ------------------------------------------------------------------ "Sorry, you have not won" emails (in the same queue, after the winners)

    /** Confirmed participants who did not win and were not removed as a winner */
    protected const NOT_WON = '`status` = 1 AND `is_winner` = 0 AND `excluded` = 0';

    /**
     * Put the "not won" emails of a draw into the queue: every confirmed participant who did not win, only once
     * @param int $drawId
     * @param int|null $now
     * @return int number of queued emails
     */
    public function queueConsolations(int $drawId, ?int $now = null): int
    {
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `consolation_queued_at` = :now
            WHERE `draw_id` = :draw AND ' . self::NOT_WON . ' AND `consolation_queued_at` IS NULL AND `consolation_sent_at` IS NULL');
        $query->bindValue(':now', date('Y-m-d H:i:s', $now ?? time()));
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        return $query->rowCount();
    }

    /**
     * The next queued "not won" emails of all draws, oldest first. Participants who became a winner in the meantime
     * (replacement draw) are not in it.
     * @param int $limit
     * @return array rows of the participants table
     */
    public function queuedConsolationBatch(int $limit): array
    {
        if ($limit < 1) {
            return [];
        }
        $query = $this->wire('database')->prepare('SELECT * FROM `' . self::TABLE . '`
            WHERE `consolation_queued_at` IS NOT NULL AND `is_winner` = 0 ORDER BY `consolation_queued_at`, `draw_id`, `id` LIMIT ' . $limit);
        $query->execute();
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * A "not won" email was sent, or could not be sent (it is not tried again)
     * @param int $participantId
     * @param bool $sent
     * @param int|null $now
     * @return void
     */
    public function markConsolation(int $participantId, bool $sent, ?int $now = null): void
    {
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `consolation_queued_at` = NULL'
            . ($sent ? ', `consolation_sent_at` = :now' : '') . ' WHERE `id` = :id');
        if ($sent) {
            $query->bindValue(':now', date('Y-m-d H:i:s', $now ?? time()));
        }
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->execute();
    }

    /**
     * State of the "not won" emails of a draw
     * @param int $drawId
     * @return array ['sent' => int, 'queued' => int]
     */
    public function consolationStats(int $drawId): array
    {
        $query = $this->wire('database')->prepare('SELECT SUM(`consolation_sent_at` IS NOT NULL) AS sent, SUM(`consolation_queued_at` IS NOT NULL AND `is_winner` = 0) AS queued
            FROM `' . self::TABLE . '` WHERE `draw_id` = :draw');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        $row = $query->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['sent' => (int)($row['sent'] ?? 0), 'queued' => (int)($row['queued'] ?? 0)];
    }

    /**
     * Number of queued "not won" emails of all draws
     * @return int
     */
    public function countQueuedConsolations(): int
    {
        return (int)$this->wire('database')->query('SELECT COUNT(*) FROM `' . self::TABLE . '` WHERE `consolation_queued_at` IS NOT NULL AND `is_winner` = 0')->fetchColumn();
    }

    // ------------------------------------------------------------------ confirmation of the prize by the winner

    /**
     * Start the time to confirm the prize: the deadline is set with the first winner email and kept afterwards
     * @param int $participantId
     * @param int $deadline timestamp
     * @return void
     */
    public function startClaim(int $participantId, int $deadline): void
    {
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `claim_deadline` = :deadline
            WHERE `id` = :id AND `is_winner` = 1 AND `claim_deadline` IS NULL AND `claimed_at` IS NULL');
        $query->bindValue(':deadline', date('Y-m-d H:i:s', $deadline));
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->execute();
    }

    /**
     * The winner confirms the prize and enters the postal address
     * @param int $drawId
     * @param int $participantId
     * @param array $data street, zip, city, country, phone
     * @param int|null $now
     * @return bool false if the participant is no winner (any more) or has already confirmed
     */
    public function claim(int $drawId, int $participantId, array $data, ?int $now = null): bool
    {
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `claimed_at` = :now,
            `street` = :street, `zip` = :zip, `city` = :city, `country` = :country, `phone` = :phone
            WHERE `id` = :id AND `draw_id` = :draw AND `is_winner` = 1 AND `claimed_at` IS NULL');
        $query->bindValue(':now', date('Y-m-d H:i:s', $now ?? time()));
        foreach (['street' => 250, 'zip' => 20, 'city' => 128, 'country' => 128, 'phone' => 64] as $name => $length) {
            $query->bindValue(':' . $name, mb_substr(trim((string)($data[$name] ?? '')), 0, $length));
        }
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        return $query->rowCount() === 1;
    }

    /**
     * Winners of a draw who have not confirmed their prize yet (with a deadline)
     * @param int $drawId
     * @return array rows
     */
    public function openClaims(int $drawId): array
    {
        $query = $this->wire('database')->prepare('SELECT * FROM `' . self::TABLE . '` WHERE `draw_id` = :draw AND `is_winner` = 1
            AND `claimed_at` IS NULL AND `claim_deadline` IS NOT NULL ORDER BY `place`, `id`');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Remember which reminder to confirm the prize was sent (1 = first, 2 = last)
     * @param int $participantId
     * @param int $level
     * @return void
     */
    public function markClaimReminded(int $participantId, int $level): void
    {
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `claim_reminded` = :level WHERE `id` = :id');
        $query->bindValue(':level', $level, PDO::PARAM_INT);
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->execute();
    }

    /**
     * The prize was not confirmed in time
     * @param int $participantId
     * @param int|null $now
     * @return void
     */
    public function markForfeited(int $participantId, ?int $now = null): void
    {
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `forfeited_at` = :now WHERE `id` = :id');
        $query->bindValue(':now', date('Y-m-d H:i:s', $now ?? time()));
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->execute();
    }

    /**
     * The prize has been sent to the winner (or not any more)
     * @param int $drawId
     * @param int $participantId
     * @param bool $shipped
     * @param int|null $now
     * @param string $by name of the user who marked it (stored with the date)
     * @param string $tracking tracking number of the shipment (optional)
     * @param string $carrier
     * @param string $partnerMethod prizes of a partner company: 'manual' (passed on by the manager) or 'email' (sent by the module)
     * @param string $partnerEmail address of the partner company the data was sent to
     * @return bool false if the participant is no winner
     */
    public function markShipped(int $drawId, int $participantId, bool $shipped, ?int $now = null, string $by = '', string $tracking = '', string $carrier = '', string $partnerMethod = '', string $partnerEmail = ''): bool
    {
        $tracking = trim($tracking);
        $carrier = trim($carrier);
        $partnerMethod = in_array($partnerMethod, ['manual', 'email'], true) ? $partnerMethod : '';
        $partnerEmail = $partnerMethod === 'email' ? trim($partnerEmail) : '';
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `shipped_at` = ' . ($shipped ? ':now' : 'NULL')
            . ', `shipped_by` = ' . ($shipped && $by !== '' ? ':by' : 'NULL')
            . ', `tracking_number` = ' . ($shipped && $tracking !== '' ? ':tracking' : 'NULL')
            . ', `carrier` = ' . ($shipped && $carrier !== '' ? ':carrier' : 'NULL')
            . ', `partner_method` = ' . ($shipped && $partnerMethod !== '' ? ':method' : 'NULL')
            . ', `partner_email` = ' . ($shipped && $partnerEmail !== '' ? ':pemail' : 'NULL')
            . ' WHERE `id` = :id AND `draw_id` = :draw AND `is_winner` = 1');
        if ($shipped) {
            $query->bindValue(':now', date('Y-m-d H:i:s', $now ?? time()));
            if ($by !== '') {
                $query->bindValue(':by', mb_substr($by, 0, 128));
            }
            if ($tracking !== '') {
                $query->bindValue(':tracking', mb_substr($tracking, 0, 128));
            }
            if ($carrier !== '') {
                $query->bindValue(':carrier', mb_substr($carrier, 0, 64));
            }
            if ($partnerMethod !== '') {
                $query->bindValue(':method', $partnerMethod);
            }
            if ($partnerEmail !== '') {
                $query->bindValue(':pemail', mb_substr($partnerEmail, 0, 250));
            }
        }
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        return $query->rowCount() === 1;
    }

    /**
     * Change the shipping company and the tracking number of a prize that is marked as sent (typing error)
     * @param int $drawId
     * @param int $participantId
     * @param string $carrier
     * @param string $tracking
     * @return bool false if the prize is not marked as sent
     */
    public function updateShipment(int $drawId, int $participantId, string $carrier, string $tracking): bool
    {
        $carrier = mb_substr(trim($carrier), 0, 64);
        $tracking = mb_substr(trim($tracking), 0, 128);
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `carrier` = :carrier, `tracking_number` = :tracking
            WHERE `id` = :id AND `draw_id` = :draw AND `is_winner` = 1 AND `shipped_at` IS NOT NULL');
        $query->bindValue(':carrier', $carrier !== '' ? $carrier : null, $carrier !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $query->bindValue(':tracking', $tracking !== '' ? $tracking : null, $tracking !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        if ($query->rowCount() === 1) {
            return true;
        }
        // MySQL counts only changed rows: unchanged values of a prize marked as sent are fine too
        $check = $this->wire('database')->prepare('SELECT COUNT(*) FROM `' . self::TABLE . '` WHERE `id` = :id AND `draw_id` = :draw AND `is_winner` = 1 AND `shipped_at` IS NOT NULL');
        $check->execute([':id' => $participantId, ':draw' => $drawId]);
        return (int)$check->fetchColumn() === 1;
    }

    /**
     * State of the confirmations of a draw
     * @param int $drawId
     * @return array ['claimed' => int, 'open' => int, 'shipped' => int, 'forfeited' => int]
     */
    public function claimStats(int $drawId): array
    {
        $query = $this->wire('database')->prepare('SELECT
            SUM(`is_winner` = 1 AND `claimed_at` IS NOT NULL) AS claimed,
            SUM(`is_winner` = 1 AND `claimed_at` IS NULL AND `claim_deadline` IS NOT NULL) AS open,
            SUM(`is_winner` = 1 AND `shipped_at` IS NOT NULL) AS shipped,
            SUM(`forfeited_at` IS NOT NULL) AS forfeited
            FROM `' . self::TABLE . '` WHERE `draw_id` = :draw');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        $row = $query->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['claimed' => (int)($row['claimed'] ?? 0), 'open' => (int)($row['open'] ?? 0),
            'shipped' => (int)($row['shipped'] ?? 0), 'forfeited' => (int)($row['forfeited'] ?? 0)];
    }

    /**
     * Remove the personal data of the registrations that were never confirmed (at the draw: they are no longer
     * needed). The rows stay without personal data for the anonymous statistics (registrations, confirmation rate).
     * @param int $drawId
     * @param int|null $now
     * @return int number of anonymized registrations
     */
    public function anonymizePending(int $drawId, ?int $now = null): int
    {
        $database = $this->wire('database');
        $query = $database->prepare('SELECT `id` FROM `' . self::TABLE . '` WHERE `draw_id` = :draw AND `status` = :status AND `anonymized_at` IS NULL');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->bindValue(':status', self::STATUS_PENDING, PDO::PARAM_INT);
        $query->execute();
        $ids = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
        $update = $database->prepare('UPDATE `' . self::TABLE . '` SET `email` = :email, `email_key` = NULL, `message_queued_at` = NULL, `firstname` = \'\', `lastname` = \'\', `gender` = NULL,
            `birthdate` = NULL, `extra` = NULL, `token` = NULL, `reminder_token` = NULL, `anonymized_at` = :now WHERE `id` = :id');
        foreach ($ids as $id) {
            $update->execute([':email' => 'anonymized-' . $id . '@invalid', ':now' => date('Y-m-d H:i:s', $now ?? time()), ':id' => $id]);
        }
        return count($ids);
    }

    /**
     * Remove the personal data of all participants of a draw that are not (or no longer) winners. The rows stay
     * for the anonymous statistics, but cannot be drawn any more. Used when only the shipping of the prizes delays
     * the deletion: the data of the winners is still needed, the data of the others not.
     * @param int $drawId
     * @param int|null $now
     * @return int number of anonymized participants
     */
    public function anonymizeNonWinners(int $drawId, ?int $now = null): int
    {
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `email` = CONCAT(\'anonymized-\', `id`, \'@invalid\'), `email_key` = NULL,
            `message_queued_at` = NULL, `firstname` = \'\', `lastname` = \'\', `gender` = NULL, `birthdate` = NULL, `extra` = NULL, `token` = NULL, `reminder_token` = NULL,
            `street` = NULL, `zip` = NULL, `city` = NULL, `country` = NULL, `phone` = NULL, `anonymized_at` = :now
            WHERE `draw_id` = :draw AND `is_winner` = 0 AND `anonymized_at` IS NULL');
        $query->bindValue(':now', date('Y-m-d H:i:s', $now ?? time()));
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        return $query->rowCount();
    }

    // ------------------------------------------------------------------ data protection requests

    /**
     * All entries of an email address in all prize draws (also variants of the address, e.g. with "+..." or dots
     * at Gmail, as the check for double entries), without anonymized ones
     * @param string $email
     * @return array rows, sorted by draw and id
     */
    public function findByEmail(string $email): array
    {
        $email = mb_strtolower(trim($email));
        if ($email === '') {
            return [];
        }
        $query = $this->wire('database')->prepare('SELECT * FROM `' . self::TABLE . '` WHERE (`email` = :email OR `email_key` = :key)
            AND `anonymized_at` IS NULL ORDER BY `draw_id`, `id`');
        $query->bindValue(':email', $email);
        $query->bindValue(':key', Rules::emailKey($email));
        $query->execute();
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Remove the personal data of one participant who is not a winner (data protection request). The row stays
     * without personal data for the anonymous statistics, but cannot be drawn any more.
     * @param int $drawId
     * @param int $participantId
     * @param int|null $now
     * @return bool false if there is no such participant (or it is a winner)
     */
    public function anonymizeParticipant(int $drawId, int $participantId, ?int $now = null): bool
    {
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `email` = CONCAT(\'anonymized-\', `id`, \'@invalid\'), `email_key` = NULL,
            `message_queued_at` = NULL, `consolation_queued_at` = NULL, `firstname` = \'\', `lastname` = \'\', `gender` = NULL, `birthdate` = NULL,
            `answer` = NULL, `extra` = NULL, `token` = NULL, `reminder_token` = NULL, `street` = NULL, `zip` = NULL, `city` = NULL, `country` = NULL, `phone` = NULL,
            `anonymized_at` = :now WHERE `draw_id` = :draw AND `id` = :id AND `is_winner` = 0 AND `anonymized_at` IS NULL');
        $query->bindValue(':now', date('Y-m-d H:i:s', $now ?? time()));
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->execute();
        return $query->rowCount() === 1;
    }

    /**
     * A winner asked for the deletion: the data is deleted as soon as the prize has been sent
     * @param int $drawId
     * @param int $participantId
     * @param int|null $now
     * @return bool
     */
    public function requestErase(int $drawId, int $participantId, ?int $now = null): bool
    {
        $query = $this->wire('database')->prepare('UPDATE `' . self::TABLE . '` SET `erase_requested_at` = :now
            WHERE `draw_id` = :draw AND `id` = :id AND `is_winner` = 1');
        $query->bindValue(':now', date('Y-m-d H:i:s', $now ?? time()));
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->bindValue(':id', $participantId, PDO::PARAM_INT);
        $query->execute();
        return $query->rowCount() === 1;
    }

    /**
     * Entries that could be the same person with different email addresses: same first and last name, case and spaces
     * ignored. Only a hint for the managers, no proof.
     * @param int $drawId
     * @return int[] ids of the participants with at least one possible double entry
     */
    public function possibleDuplicates(int $drawId): array
    {
        $query = $this->wire('database')->prepare('SELECT `id`, `firstname`, `lastname` FROM `' . self::TABLE . '`
            WHERE `draw_id` = :draw AND `anonymized_at` IS NULL');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        $groups = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $first = mb_strtolower(preg_replace('/\s+/u', ' ', trim((string)$row['firstname'])));
            $last = mb_strtolower(preg_replace('/\s+/u', ' ', trim((string)$row['lastname'])));
            if ($first === '' || $last === '') {
                continue;
            }
            $groups[$first . "\0" . $last][] = (int)$row['id'];
        }
        $ids = [];
        foreach ($groups as $group) {
            if (count($group) > 1) {
                array_push($ids, ...$group);
            }
        }
        sort($ids);
        return $ids;
    }

    /**
     * When did the last winner of a draw confirm the prize?
     * @param int $drawId
     * @return int timestamp, 0 if no winner has confirmed
     */
    public function lastClaimedAt(int $drawId): int
    {
        $query = $this->wire('database')->prepare('SELECT MAX(`claimed_at`) FROM `' . self::TABLE . '` WHERE `draw_id` = :draw AND `is_winner` = 1');
        $query->bindValue(':draw', $drawId, PDO::PARAM_INT);
        $query->execute();
        $last = $query->fetchColumn();
        return $last ? (int)strtotime((string)$last) : 0;
    }
}
