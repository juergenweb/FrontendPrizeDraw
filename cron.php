<?php namespace ProcessWire;

/**
 * Cron job of FrontendPrizeDraw: automatic draws, winner emails in batches, daily reports, automatic deletion.
 * Run it every minute from the command line, e.g. (Linux crontab):
 *
 *   * * * * * php /path/to/site/modules/FrontendPrizeDraw/cron.php >/dev/null 2>&1
 *
 * As long as this cron job runs, LazyCron does nothing; if it stops, LazyCron takes over again.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403); // never through the browser (use the webcron URL of the module configuration instead)
    exit;
}

include dirname(__DIR__, 3) . '/index.php'; // bootstrap ProcessWire

/** @var FrontendPrizeDraw $prizeDraw */
$prizeDraw = $modules->get('FrontendPrizeDraw');
$result = $prizeDraw->runCron();
echo sprintf("%s FrontendPrizeDraw: %d draw(s), %d fallback draw(s), %d email(s), %d report(s), %d deletion(s), %d reminder(s), %d draw reminder(s), %d escalation(s), %d prize reminder(s), %d prize(s) drawn again\n", date('Y-m-d H:i:s'), $result['draws'], $result['fallbackDraws'], $result['mails'], $result['reports'], $result['deletions'], $result['reminders'], $result['drawReminders'], $result['escalations'], $result['claimReminders'], $result['claimRedraws']);
