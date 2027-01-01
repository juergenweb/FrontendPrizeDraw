# FrontendPrizeDraw

Prize draw module for ProcessWire, based on FrontendForms: participation form with double opt-in, random draw,
winner emails, confirmation of the prizes with postal address, shipping with tracking, statistics, reports, and
everything the GDPR asks for (terms, privacy notice, deletion, data protection requests).

Status: version 1.16.2. Changes: see [CHANGELOG.md](CHANGELOG.md). All details (every option, placeholder and hook):
[docs/reference.md](docs/reference.md).

## Contents

- [Quick start](#quick-start)
- [Requirements and installation](#requirements-and-installation)
- [Showing a prize draw on the site](#showing-a-prize-draw-on-the-site)
- [Managing a prize draw](#managing-a-prize-draw)
- [Prizes: confirmation, shipping, letter](#prizes-confirmation-shipping-letter)
- [Emails](#emails)
- [Data protection](#data-protection)
- [Statistics and reports](#statistics-and-reports)
- [Configuration](#configuration)
- [Multi-language sites and translations](#multi-language-sites-and-translations)
- [Tests](#tests)

## Quick start

1. **Install** LazyCron, FrontendForms (3.2.0 or newer) and then **FrontendPrizeDraw**.
2. **Configure** under Modules > FrontendPrizeDraw: sender address (of the domain of the site), organizer, and the
   roles of the prize draw managers. The **setup check** at the top lists what is still missing, with a link to the field.
3. **Create a prize draw** under Setup > Prize draws > *Add new prize draw*: title, start, end, prizes, prize draw
   managers. Send yourself the **test emails** at the end of the page editor. Click *Publish* when it is ready
   (unpublished = draft, invisible for visitors).
4. **Show it on a page**: add the field `fpd_select_draw` ("Prize draw") to the template, choose the draw on the page
   and add one line to the template file:
   ```php
   echo $modules->get('FrontendPrizeDraw')->renderComplete();
   ```
   Or let the module create the page: choose the template and parent page once in the module configuration (tab
   *Participation*), then tick **Create a page for this prize draw** in the page editor of the draw.
5. **After the end**: draw the winners on the management page (or let the module do it automatically), then follow the
   card **To do** on Setup > Prize draws: notify the winners, send the confirmed prizes; the personal data is deleted
   automatically afterwards.

Recommended: a [cron job](#cron-job) every minute and a page with the privacy policy that outputs `renderDataPrivacy()`.

## Screenshots

| Participation form (UIkit 3) | Terms of participation in a modal window |
|---|---|
| ![Participation form](images/participation-form.png) | ![Terms of participation](images/terms-dialog.png) |

| Setup > Prize draws | Management page of a prize draw |
|---|---|
| ![List of the prize draws](images/prize-draws.png) | ![Management page](images/management.png) |

| Statistics | Page editor |
|---|---|
| ![Statistics](images/statistics.png) | ![Page editor](images/page-editor.png) |

## Requirements and installation

- ProcessWire 3.0.200 or newer (core modules FieldtypeRepeater and LazyCron; install LazyCron first)
- PHP 8.1 or newer (extension zip for the congratulation letter)
- FrontendForms 3.2.0 or newer

Install **FrontendPrizeDraw** (not "Prize draws"): the admin module `ProcessFrontendPrizeDraw` comes with it. Installed are:

- the admin page Setup > Prize draws, the role `prizedraw-admin` (access to every prize draw) and the permission
  `fpd-privacy` (data protection requests),
- the template `frontend-prizedraw` (every prize draw is a page below the admin page) and its fields (prefix `fpd_`),
- the tables `frontend_prizedraw_participants` and `frontend_prizedraw_statistics` (anonymous statistics kept after
  the deletion).

Uninstalling removes all of it, including all participants.

## Showing a prize draw on the site

```php
$prizeDraw = $modules->get('FrontendPrizeDraw');
echo $prizeDraw->renderComplete();      // description, countdown, form / winners, prizes of the chosen draw
echo $prizeDraw->renderComplete(1234);  // a certain draw (page id), without the field fpd_select_draw
echo $prizeDraw->render();              // only countdown, form, confirmation, winners
echo $prizeDraw->renderPrizes();        // only the list of the prizes
echo $prizeDraw->renderWinners(1234);   // only the winners
$draw = $prizeDraw->getDraw();          // the draw page (NullPage if none is chosen)
```

**Choose the draw on a page**: add the page reference field `fpd_select_draw` under Setup > Templates to the templates
that show a prize draw (the module never adds or removes it itself). Only draws that have not ended can be chosen.

**Own page per draw**: in the page editor of a draw, the box *Page of the prize draw* creates a page with the draw
already chosen when you save (optional: another title and parent page). Template and default parent are set in the
module configuration (tab *Participation*). The page stays unpublished while the draw is a draft and is published
together with it. It is created only once and never deleted automatically.

**What `render()` shows**: before the start a countdown to the start, while running a countdown to the end and the
form, after the end a message, after the draw the winners. The form asks for salutation (optional, configurable),
first and last name, email, the additional form fields of the draw (if set, see below), the minimum age (if set), the prize question (if set; one answer per line, the correct one
with `*`), the optional consent to publish the name, the terms and the privacy policy. The participant confirms with
the link in the email and a button on the page (double opt-in; email scanners open links). Only confirmed participants
with a correct answer take part; a wrong answer is accepted without telling. One entry per mailbox: `max+2@example.com`
and Gmail variants count as `max@example.com`; the management page marks possible double entries (same name).

**Additional form fields** (page editor, group "Participation"): one field per line, `label | type | * | options`, e.g.
`City | text | *`, `Comment | textarea`, `T-shirt size | select | * | S, M, L`, `I want the newsletter | checkbox`
(`*` = required). Only these four field types can be added: `text` (one line), `textarea` (several lines), `select`
(a choice of one option) and `checkbox`. Other types (date, number, file upload, several choices) are not possible.
Once the participation has started (or somebody has taken part), fields can no longer be added, removed or changed
(type, required, number of options); only labels and option texts can be corrected. They appear after the email
address and before the minimum age, are shown with the winners, in the winners CSV and in
the answer to a data protection request, and are listed in the data protection notice (`{extraitem}`).

> **Data protection:** only ask for data that is really needed for the prize draw (GDPR principle of data
> minimisation, Art. 5 (1) (c)). Every additional field is personal data that you have to justify, list in the data
> protection notice and delete again. Make fields required only if the draw cannot be carried out without them, and do
> not use a checkbox for consents that have nothing to do with the prize draw (e.g. a newsletter) without a separate,
> voluntary consent text: taking part must not depend on it. For a newsletter use the checkbox below.

**Newsletter checkbox** (optional, off by default): with the module FrontendNewsletter (0.21.0 or newer) the form can
offer a voluntary checkbox for the newsletter, before the terms: configuration > Participation > *Show the newsletter
checkbox in the participation form* (the setting is only shown if FrontendNewsletter is available). Text, privacy notice, storage and
confirmation email come from FrontendNewsletter. The registration only happens after the entry was saved, and an error
in it never affects the participation. The prize draw does not store whether the box was ticked, and the data stays
separate: deleting a draw or a participant does not end the subscription, and vice versa. The privacy notice mentions
it with `{newsletterrule}`; **add this placeholder to an own text yourself**.

**Winners on the page**: place, "Max M." and prize, only with the consent of the winner, otherwise
"Winner (anonymous)". The list stays after the deletion of the personal data (only place and short name).
Participants can withdraw the consent with a link in every email, managers with *Hide name*.

**HTML and CSS**: everything is inside `<div class="fpd-prizedraw fpd-prizedraw--running" id="prizedraw-{page}-{draw}">`
(status classes `--scheduled`, `--running`, `--ended`, `--cancelled`); inside `fpd-description`, `fpd-countdown`,
`fpd-form`, `fpd-winners`, `fpd-prizes-box`, `fpd-claim`, `fpd-withdraw`, `fpd-terms`, `fpd-privacy`.
Hooks: `renderCountdown`, `renderWinners`, `renderClaim`, `renderWithdraw`, `renderTerms`, `renderDataPrivacy`.

**Caching**: do not cache a page while it shows the form (FrontendForms keeps CSRF token, CAPTCHA and minimum time in
the session); the management page warns about it. After the draw the module saves the pages that show the draw, which
clears their template cache and ProCache (hook `clearPageCaches` for other pages). The countdown works on cached pages.

## Managing a prize draw

Setup > Prize draws lists all draws with their state and starts with the card **To do**: per draw what the managers
have to do now (draw, notify, check failed emails, send prizes) and what they wait for, each with a button to the place.
The menu above leads to **Statistics**, **Partner companies**, **Data protection** and **Settings** (depending on the access).

**Page editor** (what the draw *is*): period, prizes, question, managers, email texts, test emails, in groups. Its tab
**Management** links to the actions. **Management page** (what *happens*): click the title in the list.

- **Draft**: an unpublished draw is invisible for visitors, sends nothing and draws nothing; managers see a preview.
- **Draw winners** after the end (with `random_int()`), **Draw a replacement** for one place, **Notify winners**,
  **Download winners (CSV)** (Excel-ready), **Remove** a single participant, **Delete personal data**.
- **Draw automatically** (checkbox of the draw): drawn and notified at the end. If nobody draws a manual draw, the
  managers are reminded daily, the superusers informed after 3 days and the module draws itself after 7 days
  (configurable, 0 = off).
- **Cancel prize draw** (with a reason): all confirmed participants get an email, nothing is drawn any more.
- **Message to the participants**: an email about this draw (e.g. a changed date) to the confirmed participants,
  all participants or the winners, with a test email first.
- **Prize draw managers** (field of the draw; allowed roles in the configuration) get all notifications: weekly
  statistics, drawn, notified, reminders, problems. Hook `notifyManager()`.

All actions are written to the log `frontendprizedraw`. Hookable among others: `drawWinners()`, `replaceWinner()`,
`cancelDraw()`, `sendMessage()`, `withdrawParticipant()`, `deletePersonalData()`.

## Prizes: confirmation, shipping, letter

**Confirmation** (field *Days to confirm the prize*, default 14, 0 = none): the winner email contains a personal link
to a form for the postal address and an optional phone number. Reminders after 7 days and 2 days before the deadline;
after the deadline the place is drawn again. The managers get the address by email; it is shown on the management page
and in the CSV export.

**Kinds of prizes** (per prize): sent by post (default), **No shipping** (course, voucher code: no address asked) or
**Shipping by a partner company** (the partner gets name and address; named in the terms and the privacy notice). The
partner companies are managed once on the page *Partner companies* of the prize draw management and chosen at the
prize. Every draw shows a setup check at the top of its page editor.
With **Mark prizes as sent** on, the link in the email to the managers marks the data as transmitted by yourself or
sends name and address of the winners to the partner by email (email address of the partner company,
password and a check before sending); the status shows which way was used.

**Mark prizes as sent** (configuration, off by default): a button *Prize sent* per winner, with shipping company and
tracking number. The email about a confirmed prize contains a personal link for each manager: the page lists all open
prizes after the user's password and marks the checked ones as sent (5 wrong passwords lock the user's links for 15 minutes).
Optional:

- **Inform the winners about the shipping**: email with address, shipping company, tracking number and tracking link.
- **Shipping companies**: one per line, `Name | URL with {tracking}` (Österreichische Post, GLS, DPD, DHL preset).
- **Reminder about prizes not sent yet** (default every 3 days).

**Congratulation letter (Word)** (configuration, off by default): with every confirmed prize the managers get a letter
for window envelopes (DIN 5008 form B) with logo, sender, address, own text and the prize in a box. Also on the
management page: *Letter (Word)* per winner, *All letters (ZIP)* and *Sample letter*. Hook `buildLetter()`.

**Withdraw and decline**: every email contains a personal link to withdraw (data deleted at once) or, for winners,
to decline the prize (the place is drawn again at once). A confirmed prize can no longer be declined by the winner.

## Emails

- **Texts** (configuration > Emails): one fieldset per email with subject and text; empty = the text of the module
  (shown in grey). Winner and "not won" email can also be changed per draw. Placeholders are listed below each field,
  e.g. `{gender}`, `{firstname}`, `{lastname}`, `{title}`, `{place}`, `{prize}`, `{image}`, `{claimlink}`,
  `{declinelink}`, `{withdrawlink}`, `{tracking}`, `{trackinglink}`, `{contactemail}`.
- **Test emails**: on the management page and at the end of the page editor (*Save and send test emails*), with sample
  data to the current manager; subjects start with `[TEST]`.
- **Reminder to confirm the participation** after 24 hours (configurable, 0 = off).
- **Batches**: up to 10 winner emails at once, more in batches of 20 per minute (configurable), 3 tries each.
- **Address for returns and questions**: Return-Path and Reply-To of all emails, `{contactemail}`. Use addresses of
  the domain of the site (SPF/DMARC).
- **Email template** of FrontendForms (configurable).
- **Link addresses in emails**: web and email addresses in the text become clickable. Like the setting in FrontendForms
  (default), always or never. Needs FrontendForms 3.3.0 or newer.

### Cron job

Automatic draws, email batches, reminders, reports and the deletion run as scheduled task:

```
* * * * * php /path/to/site/modules/FrontendPrizeDraw/cron.php >/dev/null 2>&1
```

Without cron jobs: a webcron service calls `/?fpd_cron=KEY` (URL in the configuration) every minute. As long as no
cron job runs, LazyCron takes over on page views. A lock prevents two runs at the same time.

## Data protection

**Sample texts without guarantee: have them checked legally.**

**Terms of participation** (configuration > Participation): if a draw has no own page with terms, the form opens
generated terms in a modal window, filled with the values of the draw, followed by the data protection notice. Own text
per language possible, with placeholders such as `{title}`, `{organizer}`, `{start}`, `{end}`, `{prizes}`,
`{claimdays}` and sentences that are left out when they do not apply (`{agerule}`, `{claimrule}`, `{partnerrule}`,
`{costrule}`, `{lawrule}`, ...; all listed below the field). Settings: organizer (per draw overwritable), country of
residence, shipping country, applicable law, time zone. The modal uses the framework of FrontendForms (UIkit,
Bootstrap, Bulma, Pico, or a native `dialog`); own templates in `site/templates/FrontendPrizeDraw/modal/`.
`renderTerms($draw)`, `renderTermsAndPrivacy($draw)`.

**Privacy policy** (configuration > Privacy and deletion): the section about the prize draws for the privacy policy
of the site, in the "Sie" form:

```php
echo $modules->get('FrontendPrizeDraw')->renderDataPrivacy();
```

It follows what the draws really do: sentences such as `{ageitem}`, `{winneritem}`, `{shippingrule}`,
`{transportrule}` (transport and partner companies) are left out when no draw needs them. Further settings: storage
period of the server logs, competent data protection authority, data protection officer, optional page with the privacy
policy (linked from the terms).

Web and email addresses in the terms and the data protection notice are clickable on the website, email addresses are
protected against spambots. Needs FrontendForms 3.4.0 or newer; with an older version the texts stay as they are.

**Contact data from FrontendForms**: if the organizer, the data protection officer or the authority is empty in this
module, the value of FrontendForms (3.2.0 or newer, "Data privacy settings") is used. An own value always wins.

**Automatic deletion** (default 30 days after the end, 0 = off): all participants are deleted, the anonymous
statistics and the short names of the winners stay. The deletion waits for the draw, queued emails, open
confirmations and (with *Mark prizes as sent*) the shipping; meanwhile the data of the others is anonymized. If only
the shipping is missing, the managers are reminded and the data is deleted anyway after 30 more days.

**Data protection requests** (Setup > Prize draws > *Data protection*; superusers and permission
`fpd-privacy`): search an email address in all draws and

- **answer** (Art. 15 GDPR): PDF with the data and the privacy notice, JSON (Art. 20), download or send by email
  after a preview,
- **delete** (Art. 17 GDPR) per draw: non-winners are anonymized, winners with a sent prize deleted, winners with an
  open prize lose it (place drawn again) or are deleted after the shipping.

Logged with a code instead of the address. `getPrivacyRequestData()`, `buildPrivacyReport()`, `sendPrivacyReport()`,
`erasePrivacyData()` (hookable).

## Statistics and reports

- **Statistics** per draw: confirmation rate, correct answers, registrations per day and time, answers, pages, total
  prize value (charts of `FrontendForms\Chart` with a table each). They stay after the deletion. `getStatistics($draw)`.
- **Setup > Prize draws > Statistics**: comparison of the newest draws and the prize values per year.
- **Year and month report** as PDF (drawn prizes and values), downloadable or sent by email on the 1st of each month.
- **Warning threshold** for the drawn prizes per year (e.g. for taxes or permits), with an early warning.
- Date, time, time zone and currency are configurable, so the module also works outside the euro area.

## Configuration

Modules > FrontendPrizeDraw. Above the tabs, the **setup check** lists missing or risky settings, each with a link
that opens the field.

| Tab | Settings |
|---|---|
| General | sender, email address for questions, organizer, roles of the managers, date, time and currency |
| Participation | salutation, minimum time until submission, logged-in users (names prefilled from the user account), reminder to confirm, terms of participation |
| Drawing | reminder to draw, informing the superusers, automatic draw |
| Prizes and shipping | mark prizes as sent, shipping email, reminder, shipping companies, congratulation letter |
| Emails | email template, jump mark of the links, texts of the emails, batches and cron job |
| Privacy and deletion | automatic deletion, privacy policy |
| Reports and limits | PDF reports by email, warning threshold for the drawn prizes |

## Multi-language sites and translations

With LanguageSupportFields the texts of a draw (description, question, prizes, email texts) have one tab per language;
empty languages use the default language. Every participant gets the emails in the language of the registration
(`inLanguage($languageId, fn() => ...)` for own code). The answers of the prize question must be in the same order in
every language. For a translated title, change the field `title` to `PageTitleLanguage`.

German translations are included:

- `RockLanguage/DE/*.json`: used automatically with the module RockLanguage (language mapped to `DE`),
- `languages/de.csv`: Setup > Languages > German > *Import CSV*.

## Tests

```
composer install
vendor\bin\phpunit                                   # unit tests, without ProcessWire
vendor\bin\phpunit -c phpunit-integration.xml        # integration tests, on a development installation only
```

The integration tests use a real ProcessWire installation (`PW_ROOT`, default five folders up) and remove their
`fpd-test-...` pages. `PW_LIFECYCLE=1` also uninstalls and reinstalls the modules: only on a site without real draws.
GitHub runs both suites with PHP 8.1 to 8.5 (`.github/workflows/tests.yml`).

## License

MIT, see [LICENSE](LICENSE).
