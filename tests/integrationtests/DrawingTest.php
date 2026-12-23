<?php

declare(strict_types=1);

namespace FrontendPrizeDraw\Tests\Integration;

use FrontendPrizeDraw\ParticipantRepository;
use PHPUnit\Framework\TestCase;
use ProcessWire\HookEvent;
use ProcessWire\Page;
use ProcessWire\WireException;

/**
 * Drawing the winners, drawing a replacement, winner emails, CSV export and deleting the personal data.
 * No email is really sent: WireMail::send() is replaced and the mails are collected in $this->mails.
 */
final class DrawingTest extends TestCase
{
    use SeedsDraw;

    /** @var \ProcessWire\WireMail[] */
    private array $mails = [];
    private string $hookId = '';

    protected function setUp(): void
    {
        $this->pauseLazyCron();
        $this->mails = [];
        $this->hookId = $this->api()->addHookBefore('WireMail::send', function (HookEvent $event) {
            $event->replace = true;
            $event->return = 1;
            $this->mails[] = $event->object;
        }, ['priority' => 200]); // after FrontendForms rendered the HTML email template
    }

    protected function tearDown(): void
    {
        $this->resumeLazyCron();
        $this->api()->removeHook($this->hookId);
        $this->removeSeeds();
    }

    /** An ended draw with prizes for 3 places (1, 2-3) */
    private function endedDraw(): Page
    {
        return $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 3600]);
    }

    /** @return int[] ids of the confirmed participants */
    private function confirmedParticipants(Page $draw, int $count, ?bool $correct = null): array
    {
        $repository = $this->module()->participants();
        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            $token = bin2hex(random_bytes(8));
            $ids[] = $repository->add($draw->id, [
                'email' => "fpd-$i-" . bin2hex(random_bytes(3)) . '@example.com', 'gender' => 'Diverse', 'firstname' => "First$i", 'lastname' => "Last$i",
                'answer_correct' => $correct, 'token' => $token, 'publish_consent' => true,
            ]);
            $repository->confirm($draw->id, $token);
        }
        return $ids;
    }

    // ------------------------------------------------------------------ public list of winners

    public function testTheWinnersAreShownAfterTheDraw(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 5);
        $this->assertSame('', $this->module()->renderWinners($draw), 'not drawn yet');
        $this->assertStringContainsString($this->t('This prize draw has ended. The winners will be drawn soon.'), html_entity_decode($this->module()->render($draw), ENT_QUOTES, 'UTF-8'));

        $this->module()->drawWinners($draw);
        $draw = $this->api('pages')->getFresh($draw->id);
        $html = $this->module()->render($draw);
        $this->assertStringContainsString('class="fpd-winners"', $html, 'shown automatically after the end');
        foreach ($this->module()->participants()->winners($draw->id) as $winner) {
            $short = $winner['firstname'] . ' ' . mb_substr($winner['lastname'], 0, 1) . '.';
            $this->assertStringContainsString('<span class="fpd-winner-name">' . $short . '</span>', $html);
            $this->assertStringNotContainsString($winner['lastname'], $html, 'never the full last name');
            $this->assertStringNotContainsString($winner['email'], $html, 'never the email address');
        }
        $this->assertStringContainsString('– 1st prize', $html);
        $this->assertCount(3, $this->module()->getPublicWinners($draw));

        // without consent (or withdrawn): no name, place and prize stay
        $first = $this->module()->participants()->winners($draw->id)[0];
        $this->assertTrue($this->module()->setPublishConsent($draw, (int)$first['id'], false));
        $html = $this->module()->renderWinners($draw);
        $this->assertStringContainsString('<span class="fpd-winner-name fpd-winner-name--anonymous">' . $this->t('Winner (anonymous)') . '</span>', html_entity_decode($html, ENT_QUOTES, 'UTF-8'));
        $this->assertStringNotContainsString($first['firstname'] . ' ', $html, 'the name is gone');
        $this->assertTrue($this->module()->getPublicWinners($draw)[0]['anonymous']);
        $this->assertStringContainsString('– 1st prize', $html, 'the prize stays');
        $this->assertStringContainsString($this->t('Name may be published'), $this->module()->winnersCsv($draw), 'column in the CSV export');

        $named = array_slice($this->module()->participants()->winners($draw->id), 1);
        $this->module()->deletePersonalData($draw);
        $draw = $this->api('pages')->getFresh($draw->id);
        $this->assertSame(0, $this->module()->participants()->countByDraw($draw->id), 'the personal data is deleted');
        // the short names of the winners with consent stay on the page, the anonymous winner stays anonymous
        $html = $this->module()->render($draw);
        $this->assertStringContainsString('class="fpd-winners"', $html, 'the winners stay on the page after the deletion');
        $this->assertSame(1, substr_count(html_entity_decode($html, ENT_QUOTES, 'UTF-8'), $this->t('Winner (anonymous)')));
        foreach ($named as $winner) {
            $this->assertStringContainsString('<span class="fpd-winner-name">' . $winner['firstname'] . ' ' . mb_substr($winner['lastname'], 0, 1) . '.</span>', $html);
            $this->assertStringNotContainsString($winner['lastname'], $html);
        }
        $this->assertStringContainsString('– 1st prize', $html);
        // the consent is withdrawn after the deletion: the name of this place is removed
        $place = (int)$named[0]['place'];
        $this->assertTrue($this->module()->hidePublishedName($draw, $place));
        $this->assertFalse($this->module()->hidePublishedName($draw, $place), 'already hidden');
        $this->assertSame(2, substr_count(html_entity_decode($this->module()->renderWinners($draw), ENT_QUOTES, 'UTF-8'), $this->t('Winner (anonymous)')));
        $this->assertStringNotContainsString($named[0]['firstname'] . ' ', $this->module()->renderWinners($draw));
        $this->assertArrayNotHasKey('public_winners', $this->module()->getStatistics($draw), 'not part of the statistics');
    }

    // ------------------------------------------------------------------ draw

    public function testDrawWinners(): void
    {
        $draw = $this->endedDraw();
        $ids = $this->confirmedParticipants($draw, 10);

        $this->assertSame(3, $this->module()->drawWinners($draw));

        $winners = $this->module()->participants()->winners($draw->id);
        $this->assertSame([1, 2, 3], array_map(fn($w) => (int)$w['place'], $winners));
        $this->assertSame([], array_diff(array_map(fn($w) => (int)$w['id'], $winners), $ids));

        $draw = $this->api('pages')->getFresh($draw->id);
        $this->assertGreaterThan(0, (int)$draw->getUnformatted('fpd_drawn_at'));
        $this->assertSame(10, (int)$draw->getUnformatted('fpd_participants_total'));
    }

    public function testOnlyEligibleParticipantsWin(): void
    {
        $draw = $this->endedDraw();
        $right = $this->confirmedParticipants($draw, 3, true);
        $this->confirmedParticipants($draw, 5, false); // wrong answers
        $this->module()->participants()->add($draw->id, ['email' => 'pending@example.com', 'token' => 'pending-' . $draw->id]);

        $this->module()->drawWinners($draw);
        $winnerIds = array_map(fn($w) => (int)$w['id'], $this->module()->participants()->winners($draw->id));
        sort($winnerIds);
        $this->assertSame($right, $winnerIds);
    }

    public function testNotBeforeTheEnd(): void
    {
        $draw = $this->createDraw(); // running
        $this->confirmedParticipants($draw, 5);
        $this->expectException(WireException::class);
        $this->module()->drawWinners($draw);
    }

    public function testOnlyOnce(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 10);
        $this->module()->drawWinners($draw);
        try {
            $this->module()->drawWinners($draw);
            $this->fail('A second draw must not be possible');
        } catch (WireException $e) {
            $this->assertCount(3, $this->module()->participants()->winners($draw->id), 'the winners did not change');
        }
    }

    /** Only one prize: no "1." in the list of winners and no "1st place" above the prize */
    public function testSinglePrizeWithoutPlace(): void
    {
        $draw = $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 3600], [[1, null, 'Thermomix']]);
        $prizes = $this->module()->renderPrizes($draw);
        $this->assertStringContainsString('Thermomix', $prizes);
        $this->assertStringNotContainsString('fpd-prize-places', $prizes, 'no place above the prize');
        $this->confirmedParticipants($draw, 3);
        $this->assertSame(1, $this->module()->drawWinners($draw));
        $html = $this->module()->renderWinners($this->api('pages')->getFresh($draw->id));
        $this->assertStringContainsString('– Thermomix', $html);
        $this->assertStringNotContainsString('fpd-winner-place', $html, 'no "1." before the name');

        // several prizes: with places
        $draw = $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 3600]);
        $this->assertStringContainsString('fpd-prize-places', $this->module()->renderPrizes($draw));
    }

    public function testFewerParticipantsThanPlaces(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 2);
        $this->assertSame(2, $this->module()->drawWinners($draw));
        $this->assertSame([1, 2], array_map(fn($w) => (int)$w['place'], $this->module()->participants()->winners($draw->id)));
    }

    /** 3 participants and 5 places: the button is available, places 1 to 3 get a winner */
    public function testThreeParticipantsForFivePlaces(): void
    {
        $draw = $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 3600], [[1, null, '1st prize'], [2, 5, 'Other prize']]);
        $this->confirmedParticipants($draw, 3);
        $this->assertSame(5, $this->module()->getNumberOfWinners($draw));
        $this->assertSame([], $this->module()->drawBlockers($draw), 'fewer participants than places do not block the draw');
        $this->assertSame(3, $this->module()->drawWinners($draw));
    }

    /** The reasons shown under the disabled button */
    public function testReasonsWhyTheWinnersCannotBeDrawn(): void
    {
        $running = $this->createDraw(); // ends in the future, no participants
        $reasons = $this->module()->drawBlockers($running);
        $this->assertCount(2, $reasons);
        $this->assertStringContainsString(rtrim($this->t('The winners can only be drawn after the end of participation.'), '.'), $reasons[0]);
        $this->assertSame($this->t('There are no participants who can be drawn (confirmed and with the correct answer).'), $reasons[1]);

        $ended = $this->endedDraw();
        $this->confirmedParticipants($ended, 1, false);
        $this->assertCount(1, $this->module()->drawBlockers($ended), 'only participants with a wrong answer');

        $this->confirmedParticipants($ended, 1);
        $this->assertSame([], $this->module()->drawBlockers($ended), 'one participant is enough');
        $this->module()->drawWinners($ended);
        $this->assertSame([$this->t('The winners have already been drawn.')], $this->module()->drawBlockers($ended));
    }

    public function testNoParticipants(): void
    {
        $this->expectException(WireException::class);
        $this->module()->drawWinners($this->endedDraw());
    }

    // ------------------------------------------------------------------ replacement

    public function testDrawAReplacementForAPlace(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 4);
        $this->module()->drawWinners($draw);
        $old = $this->module()->participants()->winners($draw->id)[1]; // place 2

        $new = $this->module()->redrawPlace($draw, (int)$old['id']);

        $this->assertNotNull($new);
        $this->assertSame(2, (int)$new['place']);
        $this->assertNotSame((int)$old['id'], (int)$new['id']);
        $this->assertSame(1, (int)$this->module()->participants()->get($draw->id, (int)$old['id'])['excluded']);
        $this->assertCount(3, $this->module()->participants()->winners($draw->id));

        // the last remaining participant, then nobody is left
        $this->assertNull($this->module()->redrawPlace($draw, (int)$new['id']));
        $this->assertCount(2, $this->module()->participants()->winners($draw->id), 'place 2 stays empty');
    }

    /** The button "Draw a replacement": the new winner gets the winner email at once if the emails have already been sent */
    public function testReplaceWinnerSendsTheEmailOnlyAfterTheWinnerEmails(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 5);
        $module = $this->module();
        $module->drawWinners($draw);

        // before the winner emails: no email, the new winner gets it with the others
        $this->mails = [];
        $result = $module->replaceWinner($draw, (int)$module->participants()->winners($draw->id)[0]['id']);
        $this->assertNotNull($result['winner']);
        $this->assertFalse($result['notified']);
        $this->assertCount(0, $this->mails, 'no email yet');
        $this->assertEmpty($module->participants()->get($draw->id, (int)$result['winner']['id'])['notified_at']);

        // after the winner emails: the new winner is notified at once
        $module->sendWinnerMails($draw);
        $this->mails = [];
        $old = $module->participants()->winners($draw->id)[1];
        $result = $module->replaceWinner($draw, (int)$old['id']);
        $this->assertTrue($result['notified']);
        $this->assertCount(1, $this->mails);
        $this->assertArrayHasKey(strtolower($result['winner']['email']), array_change_key_case($this->mails[0]->to));
        $new = $module->participants()->get($draw->id, (int)$result['winner']['id']);
        $this->assertNotEmpty($new['notified_at'], 'marked as notified');
        $this->assertSame((int)$old['place'], (int)$new['place']);
    }

    // ------------------------------------------------------------------ winner emails and CSV

    public function testWinnerEmails(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 5);
        $this->module()->drawWinners($draw);

        $this->assertSame(3, $this->module()->sendWinnerMails($draw));
        $this->assertCount(3, $this->mails);
        $this->assertStringContainsString((string)$draw->title, $this->mails[0]->subject);
        $this->assertStringContainsString('1.', $this->mails[0]->body, 'the place');
        $this->assertStringContainsString('1st prize', $this->mails[0]->body, 'the prize as text');
        $this->assertStringContainsString('<a href="https://example.com">prize</a>', $this->mails[1]->bodyHTML, 'the prize with its link');

        $this->assertSame(0, $this->module()->sendWinnerMails($draw), 'already notified winners get no second email');
        foreach ($this->module()->participants()->winners($draw->id) as $winner) {
            $this->assertNotNull($winner['notified_at']);
        }
    }

    /** Winner emails are sent from the admin, where no form exists: the HTML template of FrontendForms is used anyway */
    public function testWinnerEmailsUseTheHtmlTemplateOfFrontendForms(): void
    {
        $module = $this->module();
        $before = $module->get('emailTemplate');
        $module->set('emailTemplate', 'template_1.html');
        try {
            $draw = $this->endedDraw();
            $this->confirmedParticipants($draw, 1);
            $module->drawWinners($draw);
            $module->sendWinnerMails($draw);
        } finally {
            $module->set('emailTemplate', $before);
        }
        $this->assertCount(1, $this->mails);
        $html = (string)$this->mails[0]->bodyHTML;
        $this->assertMatchesRegularExpression('/<html/i', $html, 'the body is embedded in the template');
        $this->assertStringContainsString('1st prize', $html);
        $this->assertStringNotContainsString('[[', $html, 'all placeholders of the template are replaced');
    }

    /** The winners confirm their prize with the link of the winner email; without a confirmation in time the prize is drawn again */
    /** A prize without shipping (e.g. a course): the winner confirms it with a phone number only, no postal address */
    public function testPrizeWithoutShipping(): void
    {
        $module = $this->module();
        $managerMails = [];
        $hook = $this->api()->addHookBefore('FrontendPrizeDraw::notifyManager', function (HookEvent $event) use (&$managerMails) {
            $event->replace = true;
            $event->return = true;
            $managerMails[] = ['body' => (string)$event->arguments(2), 'values' => (array)$event->arguments(3), 'html' => (array)$event->arguments(4)];
        });
        $get = $this->api('input')->get;
        try {
            $draw = $this->createDraw(['fpd_start' => time() - 7200, 'fpd_end' => time() - 3600], [[1, null, 'Online cooking course'], [2, null, 'Bike']]);
            foreach ($draw->fpd_prizes as $item) {
                if ((int)$item->fpd_prize_from === 1) {
                    $item->of(false);
                    $item->fpd_prize_noshipping = 1;
                    $item->save('fpd_prize_noshipping');
                }
            }
            $draw = $this->api('pages')->getFresh($draw->id);
            $this->assertFalse($module->isShippedPlace($draw, 1));
            $this->assertTrue($module->isShippedPlace($draw, 2));
            $this->assertSame('some', $module->shippingOfPrizes($draw));

            $this->confirmedParticipants($draw, 4);
            $module->drawWinners($draw);
            $module->sendWinnerMails($draw);
            $winners = $module->participants()->winners($draw->id);
            $mailTo = function (array $winner): string {
                foreach ($this->mails as $mail) {
                    if (array_key_exists(strtolower($winner['email']), array_change_key_case($mail->to))) {
                        return html_entity_decode((string)$mail->body, ENT_QUOTES, 'UTF-8');
                    }
                }
                return '';
            };
            [$course, $bike] = $winners;
            $deadline = date('d.m.Y H:i', strtotime((string)$course['claim_deadline']));
            $noShipping = strtr(explode('{claimlink}', $this->t('Please confirm your prize by {claimdeadline} by clicking the link. You will then be taken to a short form where you can voluntarily enter a phone number for questions about the handover of your prize:' . "\n\n{claimlink}\n\n" . 'If you do not confirm your prize in time, it goes to another participant.'))[0], ['{claimdeadline}' => $deadline]);
            $this->assertStringContainsString(trim($noShipping), $mailTo($course), 'the winner email of the course: no postal address');
            $this->assertStringNotContainsString(trim($noShipping), $mailTo($bike), 'the bike: the text with the postal address');
            // the sentence about the handover ({handover}): by contact for the course, by post for the bike
            $this->assertStringContainsString($this->t('We will contact you soon about the handover of your prize.'), $mailTo($course), 'course: handover by contact');
            $this->assertStringContainsString($this->t('We will send your prize to you by post.'), $mailTo($bike), 'bike: sent by post');
            $this->assertStringNotContainsString($this->t('We will contact you soon about the handover of your prize.'), $mailTo($bike), 'bike: no handover');
            $this->assertStringNotContainsString('{handover}', $mailTo($bike), 'placeholder replaced');

            // the form: phone only
            $url = $module->getClaimUrl($draw, $course);
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            $get->set(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM, $query[\ProcessWire\FrontendPrizeDraw::DRAW_PARAM]);
            $get->set(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM, $query[\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM]);
            $html = $module->render($draw);
            $this->assertStringContainsString('name="fpd-claim-' . $draw->id . '-phone"', $html);
            foreach (['street', 'zip', 'city', 'country'] as $name) {
                $this->assertStringNotContainsString('name="fpd-claim-' . $draw->id . '-' . $name . '"', $html, $name);
            }
            $this->assertStringContainsString(sprintf($this->t('Congratulations, %1$s! You have won the %2$s prize. Please confirm it by %3$s; you can voluntarily enter a phone number for questions about the handover.'), $course['firstname'], '1.', $deadline),
                html_entity_decode($html, ENT_QUOTES, 'UTF-8'));

            // confirmed with the phone number: the winner and the managers get the texts without address
            $this->mails = [];
            $this->assertTrue($module->claimPrize($draw, $course, ['phone' => '+43 732 999888']));
            $row = $module->participants()->get($draw->id, (int)$course['id']);
            $this->assertSame('+43 732 999888', $row['phone']);
            $this->assertSame('', (string)$row['street'] . (string)$row['zip'] . (string)$row['city'], 'no postal address stored');
            $this->assertCount(1, $this->mails);
            $confirmation = html_entity_decode((string)$this->mails[0]->body, ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString('+43 732 999888', $confirmation);
            $this->assertStringContainsString(strtr(explode('{phone}', $this->t("Hello {firstname},\n\nthank you for confirming your prize in \"{title}\". We will contact you soon about the handover of your prize. Your phone number for questions: {phone}"))[0],
                ['{firstname}' => $course['firstname'], '{title}' => $draw->title, "\n" => '']), str_replace("\n", '', $confirmation));
            $manager = end($managerMails);
            $this->assertStringStartsWith(explode('{prize}', $this->t("Hello {name},\n\n{winner} ({email}) has confirmed the {place} prize of \"{title}\":\n\n{prize}\n\nThis prize is not sent by post, so there is no postal address. Phone for questions: {phone}\n\nPlease hand over the prize now, e.g. send the access details or the voucher code to {email}."))[0], $manager['body']);
            $this->assertSame('+43 732 999888', $manager['values']['phone']);
            $this->assertArrayNotHasKey('address', $manager['html']);

            // the reminder of the bike winner still asks for the postal address
            $this->mails = [];
            $this->assertTrue($module->sendClaimReminderMail($draw, $bike, 1));
            $this->assertStringNotContainsString(trim($noShipping), html_entity_decode((string)$this->mails[0]->body, ENT_QUOTES, 'UTF-8'));
        } finally {
            $this->api()->removeHook($hook);
            $get->remove(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM);
            $get->remove(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM);
        }
    }

    public function testWinnersConfirmTheirPrize(): void
    {
        $module = $this->module();
        $managerMails = [];
        $hook = $this->api()->addHookBefore('FrontendPrizeDraw::notifyManager', function (HookEvent $event) use (&$managerMails) {
            $event->replace = true;
            $event->return = true;
            $managerMails[] = (string)$event->arguments(1) . "\n" . json_encode([$event->arguments(3), $event->arguments(4)], JSON_UNESCAPED_UNICODE);
        });
        $get = $this->api('input')->get;
        try {
            $draw = $this->endedDraw();
            $this->confirmedParticipants($draw, 5);
            $module->drawWinners($draw);
            $now = time();
            $module->sendWinnerMails($draw);
            $this->assertCount(3, $this->mails);
            $winners = $module->participants()->winners($draw->id);
            $first = $winners[0];
            $this->assertEqualsWithDelta($now + 14 * 86400, strtotime((string)$first['claim_deadline']), 60, '14 days by default');
            $url = $module->getClaimUrl($draw, $first);
            $this->assertStringContainsString($url, $this->mails[0]->body, 'the personal link in the winner email');
            $this->assertStringContainsString(date('d.m.Y', strtotime((string)$first['claim_deadline'])), $this->mails[0]->body, 'the deadline');

            // the page with the link shows the form
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            $get->set(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM, $query[\ProcessWire\FrontendPrizeDraw::DRAW_PARAM]);
            $get->set(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM, $query[\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM]);
            $html = $module->render($draw);
            $this->assertStringContainsString('class="fpd-claim"', $html);
            foreach (['street', 'zip', 'city', 'country', 'phone'] as $name) {
                $this->assertStringContainsString('name="fpd-claim-' . $draw->id . '-' . $name . '"', $html, $name);
            }
            $this->assertMatchesRegularExpression('/<input[^>]+type="tel"[^>]+name="fpd-claim-' . $draw->id . '-phone"|<input[^>]+name="fpd-claim-' . $draw->id . '-phone"[^>]+type="tel"/', $html, 'the phone field of FrontendForms');
            $this->assertDoesNotMatchRegularExpression('/<input[^>]+name="fpd-claim-' . $draw->id . '-phone"[^>]*required/', $html, 'the phone number is voluntary');
            $this->assertMatchesRegularExpression('/<input[^>]+name="fpd-claim-' . $draw->id . '-street"[^>]*required|<input[^>]+required[^>]+name="fpd-claim-' . $draw->id . '-street"/', $html, 'the postal address is required');
            $this->assertStringContainsString($query[\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM], $html, 'the form is sent to the personal link');

            // confirmed: the winner gets a confirmation, the managers get the address
            $this->mails = [];
            $address = ['street' => 'Hauptstraße 1', 'zip' => '4020', 'city' => 'Linz', 'country' => 'Österreich', 'phone' => '+43 732 123456'];
            $this->assertTrue($module->claimPrize($draw, $first, $address));
            $this->assertFalse($module->claimPrize($draw, $first, $address), 'only once');
            $this->assertCount(1, $this->mails);
            $this->assertStringContainsString('Hauptstraße 1', $this->mails[0]->body, 'confirmation with the address');
            $this->assertStringContainsString('4020 Linz', end($managerMails), 'the managers get the address');
            $this->assertStringContainsString('+43 732 123456', end($managerMails));
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString(sprintf($this->t('%s, you have already confirmed your prize. You do not need to do anything else.'), $first['firstname']), $html);
            $get->set(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM, $first['id'] . '-' . str_repeat('0', 40));
            $this->assertStringContainsString($this->t('This link is invalid.'), html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8'));

            // the other two winners: reminders, then new winners after the deadline
            $draws = new \ProcessWire\PageArray();
            $draws->add($draw);
            $this->mails = [];
            $this->assertSame(['reminders' => 0, 'redraws' => 0], $module->processClaims($now + 6 * 86400, $draws), 'not yet');
            $this->assertSame(['reminders' => 2, 'redraws' => 0], $module->processClaims($now + 8 * 86400, $draws), 'first reminder after 7 days');
            $this->assertStringContainsString($url = $module->getClaimUrl($draw, $winners[1]), $this->mails[0]->body, 'the same link again');
            $this->assertSame(['reminders' => 0, 'redraws' => 0], $module->processClaims($now + 9 * 86400, $draws), 'only once');
            $this->assertSame(['reminders' => 2, 'redraws' => 0], $module->processClaims($now + 12 * 86400 + 600, $draws), 'last reminder 2 days before the deadline');

            $this->mails = [];
            $managerMails = [];
            $this->assertSame(['reminders' => 0, 'redraws' => 2], $module->processClaims($now + 15 * 86400, $draws));
            $this->assertCount(2, $this->mails, 'the new winners get the winner email');
            $this->assertCount(2, array_filter($managerMails, fn($mail) => str_contains($mail, $this->t('A prize was not confirmed in time'))));
            $old = $module->participants()->get($draw->id, (int)$winners[1]['id']);
            $this->assertNotEmpty($old['forfeited_at']);
            $this->assertSame(0, (int)$old['is_winner']);
            $this->assertSame(['claimed' => 1, 'open' => 2, 'shipped' => 0, 'forfeited' => 2], $module->participants()->claimStats($draw->id));
            foreach ($module->participants()->openClaims($draw->id) as $new) {
                $this->assertEqualsWithDelta($now + 29 * 86400, strtotime((string)$new['claim_deadline']), 60, 'the new winners get their own 14 days');
            }
            $get->set(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM, \FrontendPrizeDraw\Rules::claimToken($draw->id, (int)$old['id'], (string)($this->api('config')->userAuthSalt ?: $module->getCronKey())));
            $this->assertStringContainsString(sprintf($this->t('Sorry, %s: the time to confirm your prize has expired, so it has gone to another participant.'), $old['firstname']),
                html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8'), 'the old link');

            $this->assertTrue($module->markPrizeShipped($draw, (int)$first['id']));
            $this->assertSame(1, $module->participants()->claimStats($draw->id)['shipped']);
            $csv = $module->winnersCsv($draw);
            $this->assertStringContainsString('Hauptstraße 1', $csv, 'the address in the CSV');
        } finally {
            $this->api()->removeHook($hook);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM);
        }
    }

    public function testWithoutConfirmationOfThePrize(): void
    {
        $draw = $this->endedDraw();
        $draw->of(false);
        $draw->set('fpd_claim_days', 0);
        $this->api('pages')->save($draw, ['quiet' => true]);
        $draw = $this->api('pages')->getFresh($draw->id);
        $this->confirmedParticipants($draw, 1);
        $this->module()->drawWinners($draw);
        $this->module()->sendWinnerMails($draw);
        $this->assertStringNotContainsString('fpd_claim=', $this->mails[0]->body, '0 days: no link');
        $this->assertSame([], $this->module()->participants()->openClaims($draw->id));
    }

    // ------------------------------------------------------------------ withdraw the participation / decline the prize

    /** The personal link shows a button; only the button deletes the data */
    public function testParticipantsWithdrawTheirParticipation(): void
    {
        $module = $this->module();
        $draw = $this->createDraw(); // running
        [$id] = $this->confirmedParticipants($draw, 2);
        $participant = $module->participants()->get($draw->id, $id);
        $url = $module->getWithdrawUrl($draw, $participant);
        $this->assertStringContainsString(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM . '=' . $id . '-', $url);
        $page = $module->getParticipantPage($draw, $participant);
        $this->assertStringEndsWith('#prizedraw-' . ($page ? $page->id : $draw->id) . '-' . $draw->id, $url, 'the jump mark: the prize draw');
        $before = $module->get('emailLinkAnchor');
        try {
            $module->set('emailLinkAnchor', '#formular"x');
            $this->assertStringEndsWith('#formularx', $module->getWithdrawUrl($draw, $participant), 'the jump mark of the configuration, cleaned');
            $this->assertStringEndsWith('#formularx', $module->getHideNameUrl($draw, $participant));
            $this->assertStringEndsWith('#formularx', $module->getClaimUrl($draw, $participant));
        } finally {
            $module->set('emailLinkAnchor', $before);
        }

        $get = $this->api('input')->get;
        try {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            $get->set(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM, $query[\ProcessWire\FrontendPrizeDraw::DRAW_PARAM]);
            $get->set(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM, $query[\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM]);
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString('class="fpd-withdraw"', $html);
            $this->assertStringContainsString('fpd-withdraw-' . $draw->id, $html, 'the form with the button');
            $this->assertStringContainsString(sprintf($this->t('%1$s, do you want to withdraw your participation in "%2$s"? Your data will then be deleted, and you no longer take part in the draw.'), 'First1', (string)$draw->title), $html);
            $this->assertNotNull($module->participants()->get($draw->id, $id), 'opening the link deletes nothing (email scanners)');
            $this->assertStringNotContainsString('fpd-hidename-', $html, 'only one form on the page: the name has its own link');
            $this->assertSame('withdraw', $module->getLinkType($draw), 'the type of the link for the heading of the template');

            // the own link to withdraw only the consent to the publication of the name: one form, the participant stays
            $hideUrl = $module->getHideNameUrl($draw, $participant);
            $this->assertStringContainsString(\ProcessWire\FrontendPrizeDraw::HIDENAME_PARAM . '=' . $id . '-', $hideUrl);
            parse_str((string)parse_url($hideUrl, PHP_URL_QUERY), $hideQuery);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM);
            $get->set(\ProcessWire\FrontendPrizeDraw::HIDENAME_PARAM, $hideQuery[\ProcessWire\FrontendPrizeDraw::HIDENAME_PARAM]);
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertStringContainsString('fpd-hidename-' . $draw->id, $html, 'with consent: the form to only hide the name');
            $this->assertStringContainsString($this->t('Do not publish my name', [], 'src/HideNameForm.php'), $html);
            $this->assertStringNotContainsString('fpd-withdraw-' . $draw->id, $html, 'only one form on the page');
            $this->assertSame('hidename', $module->getLinkType($draw));
            $this->assertSame(1, (int)$module->participants()->get($draw->id, $id)['publish_consent'], 'opening the link changes nothing');
            $module->setPublishConsent($draw, $id, false);
            $html = html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8');
            $this->assertStringNotContainsString('fpd-hidename-', $html, 'without consent: no form');
            $this->assertStringContainsString($this->t('Your name is not published. If you win, you are listed as "Winner (anonymous)".'), $html);
            $this->assertSame(0, (int)$module->participants()->get($draw->id, $id)['publish_consent']);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::HIDENAME_PARAM);
            $get->set(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM, $query[\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM]);

            $this->assertTrue($module->withdrawParticipant($draw, $id));
            $this->assertNull($module->participants()->get($draw->id, $id), 'the data is deleted');
            $this->assertSame(1, $module->participants()->countByDraw($draw->id), 'the others stay');
            $this->assertFalse($module->withdrawParticipant($draw, $id), 'only once');
            $this->assertStringContainsString($this->t('This link is invalid, or the participation has already been withdrawn.'),
                html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8'), 'the link afterwards');
            $get->set(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM, \FrontendPrizeDraw\Rules::claimToken($draw->id, $id, (string)($this->api('config')->userAuthSalt ?: $module->getCronKey())));
            $this->assertStringContainsString($this->t('This link is invalid, or the participation has already been withdrawn.'),
                html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8'), 'a claim link does not withdraw');
        } finally {
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::HIDENAME_PARAM);
        }
    }

    /** The email to the participants who did not win has no text about withdrawing, only with an own {withdrawlink} */
    public function testEmailToTheOthersWithoutTheLinkToWithdraw(): void
    {
        $module = $this->module();
        $draw = $this->endedDraw();
        [$id] = $this->confirmedParticipants($draw, 1);
        $participant = $module->participants()->get($draw->id, $id);
        $this->assertTrue($module->sendConsolationMail($draw, $participant));
        $this->assertStringNotContainsString($module->getWithdrawUrl($draw, $participant), $this->mails[0]->body, 'the prize draw is over: no link');
        $this->assertStringNotContainsString($this->tFirstFixedLine($module->getWithdrawMailText()), $this->mails[0]->body, 'and no text');

        $this->mails = [];
        $draw->of(false);
        $draw->set('fpd_mail_loser_body', "Hello {firstname},\n\nsorry.\n\nWithdraw: {withdrawlink}");
        $draw->save();
        $this->assertTrue($module->sendConsolationMail($this->api('pages')->getFresh($draw->id), $participant));
        $this->assertStringContainsString($module->getWithdrawUrl($draw, $participant), $this->mails[0]->body, 'own text with {withdrawlink}');
    }

    /** A winner declines: the place is drawn again at once, the new winner and the managers are informed */
    public function testWinnerDeclinesThePrize(): void
    {
        $module = $this->module();
        $managerMails = [];
        $hook = $this->api()->addHookBefore('FrontendPrizeDraw::notifyManager', function (HookEvent $event) use (&$managerMails) {
            $event->replace = true;
            $event->return = true;
            $managerMails[] = (string)$event->arguments(1);
        });
        $get = $this->api('input')->get;
        try {
            $draw = $this->endedDraw();
            $this->confirmedParticipants($draw, 5);
            $module->drawWinners($draw);
            $module->sendWinnerMails($draw);
            $first = $module->participants()->winners($draw->id)[0];
            $url = $module->getWithdrawUrl($draw, $first);
            $this->assertStringContainsString($url, $this->mails[0]->body, 'the link to decline in the winner email');

            // the claim page links to it, the page of the link shows the button to decline
            parse_str((string)parse_url($module->getClaimUrl($draw, $first), PHP_URL_QUERY), $query);
            $get->set(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM, $query[\ProcessWire\FrontendPrizeDraw::DRAW_PARAM]);
            $get->set(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM, $query[\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM]);
            $this->assertStringContainsString('class="fpd-claim-decline"', $module->render($draw));
            $this->assertSame('claim', $module->getLinkType($draw));
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM);
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            $get->set(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM, $query[\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM]);
            $this->assertStringContainsString(sprintf($this->t('%1$s, you have won the %2$s prize in "%3$s". If you decline the prize, it goes to another participant at once and your data is deleted.'), $first['firstname'], '1.', (string)$draw->title),
                html_entity_decode($module->render($draw), ENT_QUOTES, 'UTF-8'));
            $this->assertSame('decline', $module->getLinkType($draw), 'a winner declines');

            $this->mails = [];
            $managerMails = []; // only the emails about the decline
            $this->assertTrue($module->withdrawParticipant($draw, (int)$first['id']));
            $this->assertNull($module->participants()->get($draw->id, (int)$first['id']), 'the data is deleted');
            $winners = $module->participants()->winners($draw->id);
            $this->assertCount(3, $winners, 'the place is drawn again');
            $new = $winners[0];
            $this->assertSame(1, (int)$new['place']);
            $this->assertNotSame((int)$first['id'], (int)$new['id']);
            $this->assertNotEmpty($new['notified_at'], 'the new winner is informed at once');
            $this->assertCount(1, $this->mails);
            $this->assertSame([$new['email']], array_keys($this->mails[0]->to));
            $this->assertNotEmpty($new['claim_deadline'], 'with an own deadline');
            $this->assertSame([$this->t('A winner has declined the prize')], $managerMails);
        } finally {
            $this->api()->removeHook($hook);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::DRAW_PARAM);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::CLAIM_PARAM);
            $get->offsetUnset(\ProcessWire\FrontendPrizeDraw::WITHDRAW_PARAM);
        }
    }

    /** A winner who declines before the winner emails: the new winner gets the email with the others */
    public function testWinnerDeclinesBeforeTheWinnerEmails(): void
    {
        $module = $this->module();
        $hook = $this->api()->addHookBefore('FrontendPrizeDraw::notifyManager', function (HookEvent $event) {
            $event->replace = true;
            $event->return = true;
        });
        try {
            $draw = $this->endedDraw();
            $this->confirmedParticipants($draw, 5);
            $module->drawWinners($draw);
            $first = $module->participants()->winners($draw->id)[0];
            $this->assertTrue($module->withdrawParticipant($draw, (int)$first['id']));
            $this->assertCount(0, $this->mails, 'no winner email yet');
            $this->assertSame(3, $module->sendWinnerMails($draw), 'the new winner with the others');
        } finally {
            $this->api()->removeHook($hook);
        }
    }

    /** A participant who got the "not won" email and moves up gets an own winner email */
    public function testWinnerEmailToAParticipantWhoMovesUp(): void
    {
        $module = $this->module();
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 4);
        $module->drawWinners($draw);
        $repository = $module->participants();
        $repository->queueConsolations($draw->id);
        foreach ($repository->listByDraw($draw->id) as $row) {
            if (!(int)$row['is_winner']) {
                $repository->markConsolation((int)$row['id'], true);
            }
        }
        $old = $repository->winners($draw->id)[0];
        $new = $module->redrawPlace($draw, (int)$old['id']);
        $this->assertNotEmpty($new['consolation_sent_at']);
        $this->assertTrue($module->sendWinnerMail($draw, $new));
        $this->assertSame($this->t('Good news: you have moved up as a winner in "{title}"', ['title' => (string)$draw->title]), $this->mails[0]->subject);
        $this->assertStringContainsString($this->t('You recently received an email saying that you had not won. A winner has not taken their prize, so you have moved up.'), $this->mails[0]->body);

        $this->mails = [];
        $this->assertTrue($module->sendWinnerMail($draw, $repository->winners($draw->id)[1]));
        $this->assertStringNotContainsString($this->t('You recently received an email saying that you had not won. A winner has not taken their prize, so you have moved up.'), $this->mails[0]->body, 'normal winners get the normal email');
    }

    // ------------------------------------------------------------------ address for returns and questions

    /** Optional address of the module configuration: Return-Path, Reply-To and {contactemail} */
    public function testAddressForReturnsAndQuestions(): void
    {
        $module = $this->module();
        $before = $module->get('returnEmail');
        $hook = $this->api()->addHookBefore('FrontendPrizeDraw::notifyManager', function (HookEvent $event) {
            $event->replace = true;
            $event->return = true;
        });
        try {
            $draw = $this->endedDraw();
            $this->confirmedParticipants($draw, 1);
            $module->drawWinners($draw);
            $winner = $module->participants()->winners($draw->id)[0];
            $address = ['street' => 'Hauptstraße 1', 'zip' => '4020', 'city' => 'Linz', 'country' => '', 'phone' => '+43 732 123456'];

            // without: no Reply-To, no envelope sender, the sender address in the text
            $module->set('returnEmail', '');
            $this->assertSame('', $module->getReturnEmail());
            $this->assertSame($module->getSenderEmail(), $module->getContactEmail(), 'the sender address as contact');
            $this->assertTrue($module->sendClaimConfirmationMail($draw, array_merge($winner, $address)));
            $mail = $this->mails[0];
            $this->assertEmpty($mail->replyTo);
            $this->assertStringContainsString($this->t('If something is wrong, please contact us by email at the following address: {contactemail}', ['contactemail' => $module->getSenderEmail()]), $mail->body);

            // with: Reply-To, envelope sender and the address in the text
            $this->mails = [];
            $module->set('returnEmail', 'gewinnspiel@beispiel.at');
            $this->assertSame('gewinnspiel@beispiel.at', $module->getContactEmail());
            $this->assertTrue($module->sendClaimConfirmationMail($draw, array_merge($winner, $address)));
            $mail = $this->mails[0];
            $this->assertSame('gewinnspiel@beispiel.at', $mail->replyTo, 'replies go to the address');
            $this->assertContains('-fgewinnspiel@beispiel.at', (array)$mail->param, 'undeliverable emails come back to the address');
            $this->assertStringContainsString($this->t('If something is wrong, please contact us by email at the following address: {contactemail}', ['contactemail' => 'gewinnspiel@beispiel.at']), $mail->body);

            // the placeholder in an own text of the draw
            $this->mails = [];
            $draw->of(false);
            $draw->set('fpd_mail_winner_body', "Hallo {firstname}\nFragen an {contactemail}");
            $this->api('pages')->save($draw, ['quiet' => true]);
            $draw = $this->api('pages')->getFresh($draw->id);
            $this->assertTrue($module->sendWinnerMail($draw, $winner));
            $this->assertStringContainsString('Fragen an gewinnspiel@beispiel.at', $this->mails[0]->body);

            $module->set('returnEmail', 'no address');
            $this->assertSame('', $module->getReturnEmail(), 'invalid: ignored');
        } finally {
            $module->set('returnEmail', $before);
            $this->api()->removeHook($hook);
        }
    }

    public function testCsv(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 5);
        $this->module()->drawWinners($draw);

        $lines = explode("\n", trim(substr($this->module()->winnersCsv($draw), 3)));
        $this->assertCount(4, $lines, 'header + 3 winners');
        $this->assertStringStartsWith('1;"1st prize";Diverse;First', $lines[1], 'with the salutation');
        $this->assertStringStartsWith('3;"2nd prize";', $lines[3]);
    }

    // ------------------------------------------------------------------ GDPR

    public function testPersonalDataCannotBeDeletedBeforeTheEnd(): void
    {
        $draw = $this->createDraw(); // running
        $this->confirmedParticipants($draw, 2);
        $this->assertFalse($this->module()->canDeletePersonalData($draw));
        try {
            $this->module()->deletePersonalData($draw);
            $this->fail('Deleting must not be possible while people can still take part');
        } catch (WireException $e) {
            $this->assertSame(2, $this->module()->participants()->countByDraw($draw->id), 'nothing was deleted');
            $this->assertSame(0, (int)$this->api('pages')->getFresh($draw->id)->getUnformatted('fpd_deleted_at'));
        }
        $this->assertTrue($this->module()->canDeletePersonalData($draw, (int)$draw->getUnformatted('fpd_end') + 1), 'possible after the end');
    }

    public function testDeletePersonalData(): void
    {
        $draw = $this->endedDraw();
        $this->confirmedParticipants($draw, 5);
        $this->module()->drawWinners($draw);

        $this->assertSame(5, $this->module()->deletePersonalData($draw));

        $this->assertSame(0, $this->module()->participants()->countByDraw($draw->id));
        $draw = $this->api('pages')->getFresh($draw->id);
        $this->assertGreaterThan(0, (int)$draw->getUnformatted('fpd_deleted_at'));
        $this->assertSame(5, (int)$draw->getUnformatted('fpd_participants_total'), 'the anonymous statistics are kept');

        $this->expectException(WireException::class);
        $this->module()->drawWinners($draw);
    }
}
