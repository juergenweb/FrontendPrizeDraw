# FrontendPrizeDraw: full reference

All details of the module, for developers and for looking things up. The short overview is in the [README](../README.md).

## Requirements

- ProcessWire 3.0.200 or newer (with the core module FieldtypeRepeater, installed automatically)
- ProcessWire core module LazyCron (scheduled tasks: automatic draws, emails, reports, reminders,
  deletion; also the fallback when the real cron job stops). Install it before this module.
- PHP 8.1 or newer (extension zip for the congratulation letter as Word file)
- FrontendForms 3.2.0 or newer (`FrontendForms\Chart` for the statistics, `getPrivacyContact()` for the contact data)

## Installation

Install **FrontendPrizeDraw** (not "Prize draws"). The admin module `ProcessFrontendPrizeDraw` is installed automatically with it.
If you click install on the admin module first, ProcessWire installs both modules but logs a harmless
"Duplicate entry 'ProcessFrontendPrizeDraw'" error.

## What gets installed

- Module `FrontendPrizeDraw` (autoload) and admin page `Setup > Prize draws` (`ProcessFrontendPrizeDraw`)
- Role `prizedraw-admin` with access to every prize draw (see "Access in the admin") and the permission `fpd-privacy`
- Template `frontend-prizedraw`: each prize draw is a page below the admin page
- Fields (prefix `fpd_`): description, start, end, prizes (repeater: place from, place to, image, title (required, used in the emails, the letter, the terms and the lists), description as CKEditor (optional, only on the page), prize value in euros, no shipping; the number of winners is the number of places), minimum age, terms page, email texts, anonymous statistics
- Table `frontend_prizedraw_participants` for the participants
- Table `frontend_prizedraw_statistics` for the anonymous statistics kept after the deletion of the participants

Uninstalling removes all of it, including all participants and the role `prizedraw-admin`.

## Embedding a prize draw

The simplest way: choose the draw on the page (see "Choose the draw on a page") and add one line to the template file:

```php
echo $modules->get('FrontendPrizeDraw')->renderComplete();
```

This outputs everything of the draw chosen on the current page: the description, the countdown and the form (or the
confirmation, the winners, ...) and, while the draw runs, the prizes. Nothing is output if no draw is chosen.

For an own layout, the parts can be output separately. Without argument they use the draw chosen on the current page,
otherwise pass the draw (page or id) or a page with the field:

```php
$prizeDraw = $modules->get('FrontendPrizeDraw');
echo $prizeDraw->renderPrizes();  // list of the prizes (image, places, title, description)
echo $prizeDraw->render();        // countdown, form, confirmation, winners
echo $prizeDraw->render(1234);    // a certain draw (page id of the prize draw)
$draw = $prizeDraw->getDraw();    // the draw page, e.g. for $draw->fpd_description (NullPage if none is chosen)
```

`render()` shows

- before the start / after the end: a message instead of the form,
- while running: the form (salutation, first name, last name, email, checkbox "I am at least x years old" (required) if a minimum age is set, prize question if set,
  optional consent to the publication of the name as a winner, optional newsletter checkbox (see below), terms of participation (the page of the draw, otherwise
  the generated terms with the data protection notice), general privacy policy),
  the CAPTCHA of FrontendForms stands before these checkboxes; these get less space between them through the
  framework class of their wrapper (UIkit `uk-margin-small`, Bootstrap `mb-1`, Bulma `mb-2`; none/Pico unchanged)
  and the class `fpd-checkbox` for own CSS,
- after submitting: a message; the participant gets an email with a confirmation link (double opt-in),
- after clicking the link (`?fpd_draw=1234&fpd_confirm=...` on the same page): a page with the button "Confirm
  participation" (class `fpd-confirm`); only the button confirms, because email scanners open links. The page says
  that the participation is only complete after the click on the button.

Only confirmed participants with a correct answer (or without question) take part in the draw. A confirmation after
the end of participation still counts until the winners are drawn; after the draw the link only says that it came too
late. At the draw the personal data of the registrations that were never confirmed is removed (GDPR); the rows stay
without personal data for the anonymous statistics.

The salutation (select "Gender" of FrontendForms) is asked by default and available as placeholder `{gender}` in all
emails to the participants. Module configuration **Salutation**: switch it off, then nothing is stored. Without a
salutation (empty, "none", or "Diverse"/"Divers" of older versions of FrontendForms) `{gender}` is removed together with the space next to it ("Hello {gender} {lastname}"
gives "Hello Doe").

One entry per mailbox: variants of an address that already takes part are rejected as well, i.e. a sub-address after
`+` (`max+2@example.com` = `max@example.com`) and, at Gmail, dots and `googlemail.com`
(`m.a.x@googlemail.com` = `max@gmail.com`).

The list of participants on the management page marks **possible double entries**: the same first and last name with
different email addresses. Only a hint, the managers decide and remove entries themselves.

### Wrapper and CSS classes

`render()` and `renderComplete()` output everything of a draw inside one wrapper (with `renderComplete()` only once):

```html
<div class="fpd-prizedraw fpd-prizedraw--running" id="prizedraw-1098-3">...</div>
```

- id: `prizedraw-{id of the current page}-{id of the draw}`, also available via `$module->getWrapperId($draw)`,
- status class: `fpd-prizedraw--scheduled`, `--running`, `--ended` or `--cancelled`,
- inside: `fpd-description`, `fpd-countdown`, `fpd-form`, `fpd-winners`, `fpd-prizes-box`, ...,
- a cancelled draw: `div.fpd-cancelled` with the notice and the reason in `div.fpd-cancel-reason`.
A wrong answer is accepted without telling the participant, but does not take part in the draw.

Prize question: one answer option per line, the correct one marked with `*` at the beginning (e.g. `*Vienna`).

Additional form fields (field "Additional form fields" in the group "Participation"): one field per line,
`label | type | * | options`. Types: `text` (max. 255 characters), `textarea` (max. 2000), `select` (options separated
by commas, at least two, with "Please select") and `checkbox`. Only these four types can be added; other types (date,
number, email, file upload, several choices) are not possible. `*` makes the field required (a required checkbox must be
ticked). The parts after the type can be in any order. Examples:

```
City | text | *
Comment | textarea
T-shirt size | select | * | S, M, L
I want the newsletter | checkbox
```

As soon as a published draw has started or somebody has taken part, the fields are locked: no field can be added or
removed, and type, required field and number of options stay as they are, so that all participants answer the same
fields. Only the labels and the texts of the options can still be corrected. A change of the structure is undone when
the draw is saved, with an error message at the field; the field shows a hint while it is locked. A draft can be
changed until it is published.

The fields stand after the email address and before the confirmation of the minimum age. Wrong lines (unknown type, a
select with less than two options, a label twice) are reported when the draw is saved and are left out of the form.
The answers are stored as JSON in the column `extra` (label and chosen option in the default language, checkbox `1` or
empty) and appear with the winners on the management page (column "Details"), as one column per field in the winners
CSV and in the answer to a data protection request (PDF and JSON `additional_details`). They are deleted with the other
personal data. The data protection notice lists the labels with `{extraitem}`.

Data protection: only ask for data that is really needed for the prize draw (data minimisation, Art. 5 (1) (c) GDPR).
Every additional field is personal data that has to be justified, listed in the data protection notice and deleted
again. Make a field required only if the draw cannot be carried out without it. A consent that has nothing to do with
the prize draw (e.g. a newsletter) must stay voluntary: taking part must not depend on it, and its label has to say
clearly what the person agrees to.

### Countdown

While the draw runs, `render()` shows a countdown above the form ("Participation ends in 3 days 04:12:09").
Before the start it shows a countdown to the start instead of the form ("Participation starts in 2 days 10:00:00");
at the start the browser reloads the page once and the form appears.
It also works on cached pages (template cache, ProCache): the page only contains the fixed end time with time zone,
the browser counts down and hides the form at the end. Entries are always checked on the server, so nobody can take
part after the end, even with a wrong clock. Own markup: hook `FrontendPrizeDraw::renderCountdown`.

After the draw, a replacement draw and the deletion of the personal data, the module saves the pages that show the draw
(field `fpd_select_draw`) quietly, which clears their template cache and ProCache, so the list of winners appears at once.
Hook `FrontendPrizeDraw::clearPageCaches` for pages that show a draw in another way.

Do not cache a page while it shows the participation form: FrontendForms keeps the CSRF token, the CAPTCHA and the
minimum time in the session, so a cached form is rejected for every guest (logged-in users never get a cached page,
so you do not notice it yourself). While a draw is scheduled or running, its management page shows a warning if a page
that shows it uses the template cache or ProCache (`$module->getCachedShowingPages($draw)`, hookable). After the end
the cache is fine: the page then only shows the winners. Pages opened with a personal link (confirmation, prize,
withdrawal, link of the managers to mark prizes as sent) never use the template cache.

### Winners on the page

After the draw, `render()` shows the winners instead of the form, automatically: place, first name with the initial of
the last name ("Max M.") and the prize. Email addresses and full names are never shown. The name is only shown if the
winner ticked the optional checkbox "my first name and the initial of my last name may be published" (consent,
Art. 6 (1) (a) GDPR, voluntary, no influence on the participation); otherwise the list shows "Winner (anonymous)"
(class `fpd-winner-name--anonymous`). The consent can be withdrawn with an own personal link in the emails
(participants with consent get two links: "Withdraw participation" and "Do not publish my name"; each opens a page with
only its own button, the participant stays in the draw) or by the managers (button "Hide name" in the winners
table, and for participants who have not won yet in the list of all participants, e.g. after a request by email
before the draw); the CSV export has the column "Name may be published". Participants of versions before this option count as
consenting (they agreed with the terms). In code: `$module->setPublishConsent($draw, $participantId, false)` (hookable). Before the draw it shows
"The winners will be drawn soon". The list stays on the page after the deletion of the personal data: only the place
and the short name ("Max M.") of the winners with consent are kept (with the anonymous statistics). If a winner withdraws
the consent after the deletion (e.g. by email), click "Hide name" in the card "Winners on the page" of the prize draw
(in code: `$module->hidePublishedName($draw, $place)`, hookable).
A name hidden with "Hide name" by mistake can be published again with **Show name again** (after a question in the
browser; in code `showNameAgain($draw, $participantId)` and `showPublishedNameAgain($draw, $place)`, hookable). This only
works for names hidden in the management: a consent that the participant withdrew with the link or never gave cannot be
restored. After the deletion the hidden short name is kept for this, until it is shown again.
The list alone: `echo $prizeDraw->renderWinners(1234);` (hookable), the data: `$prizeDraw->getPublicWinners($draw)`.
If a draw has only one prize for one winner, the place is left out here, in `renderPrizes()` and in `{prizes}` of the
terms; in own templates: `if (!FrontendPrizeDraw::isSinglePrize($prizes)) echo FrontendPrizeDraw::placesLabel($prize);`.

### Choose the draw on a page

The module creates the page reference field `fpd_select_draw` ("Prize draw"). Add it under **Setup > Templates** to the
templates of the pages that should show a prize draw; editors then choose the draw on the page. Only draws that have
not ended yet are offered. The module never adds the field to a template or removes it (only on uninstall).
The module configuration lists the templates that have the field.

### Own page per draw

Module configuration, tab *Participation*, **Create a page together with a prize draw**: the template of the pages
(only templates with the field `fpd_select_draw`; empty: the only one) and the parent page (empty: the home page).
In the page editor of a draw, the box **Page of the prize draw** has the checkbox *Create a page for this prize draw*
and, optionally, another title (per language; empty: the title of the draw in every language) and another parent page.
When the draw is saved, the page is created with the draw chosen in `fpd_select_draw`:

- unpublished while the draw is a draft, published together with the draw (once: a page unpublished by hand later
  stays unpublished),
- only one page per draw; the box then shows the link to the page,
- never deleted automatically, also not with the draw. If it is deleted, the box offers to create it again.
- The family settings of the templates and the right to add pages below the parent are respected; otherwise an error
  message says why the page was not created.

API: `$module->createDrawPage($draw, [0 => 'Title'], $parentId)`, `$module->getCreatedPage($draw)`. The page id is
stored in the meta data of the draw (`$draw->meta('fpd_page')`).

Without the field, pass the ID of the draw: `echo $modules->get('FrontendPrizeDraw')->renderComplete(1234);`.
Everything works the same: the module remembers the page on which each participant registered, so the emails link to
that page and its cache is cleared after the draw.
In the template file:

```php
echo $modules->get('FrontendPrizeDraw')->renderComplete();
```


## Managing a prize draw

### Draft

A prize draw whose page is **unpublished** is a draft (a new prize draw is one until you click "Publish" in the page
editor): visitors do not see it, no emails are sent and nothing is drawn, whatever the dates say. Logged-in prize draw
managers and superusers see a preview on the page with a hint; entries are not saved there. The list of prize draws
shows the badge "Draft", the management page a note. As soon as somebody has taken part, the prize draw cannot be set
back to a draft (to stop it, cancel it). `$module->isDraft($draw)`, `$module->isVisible($draw)` (for own templates).
Prize draws of older versions are published once with the update, because the status had no meaning before.

### Actions

Setup > Prize draws > click on the title of a prize draw:

- **Draw winners** (after the end of participation, only once): one winner per place, drawn with `random_int()`
  (cryptographically secure) among the confirmed participants with a correct answer. Place 1 is drawn first.
- **Draw a replacement** for a single place (e.g. the winner does not answer): the winner is excluded and a new winner
  is drawn for the same place. If the winner emails have already been sent, the new winner gets the winner email at
  once (`$module->replaceWinner()`, hookable); before that, the email goes out with the others.
  While the winner can still confirm the prize, the browser asks first (with name and deadline); also if there is no
  deadline. Once the deadline has passed, the button draws at once.
- **Notify winners by email**: only winners that were not notified yet. Placeholders: `{gender}`, `{firstname}`, `{lastname}`,
  `{title}`, `{place}`, `{prize}`, `{image}`. `{image}` is the image of the prize, only in the HTML version (max. 560px wide,
  loaded from the web site, so the site must be publicly reachable for the recipient).
- **Inform the other participants** (checkbox per draw): when the winners are informed, all confirmed participants
  who did not win get an email ("unfortunately not won", own subject and text possible, placeholders `{firstname}`,
  `{lastname}`, `{title}`, `{winnerslink}`). The default text ends with a link to the page that shows the draw and its
  winners (the first published page with the draw in the field "Prize draw"; without such a page the sentence is left out). These emails always go through the mail queue, after the winner emails, one try each.
  A participant who is drawn as a replacement before the email was sent does not get it.
- **Download winners (CSV)**: UTF-8 with BOM and semicolons for Excel.
- **Remove** a single participant in the list of participants (e.g. somebody asks by phone or email to be deleted
  instead of using the withdraw link of the emails): after a confirmation in the browser the data is deleted at once,
  like with the withdraw link; a winner whose prize has not been sent yet is replaced by a new winner.
- **Delete personal data** (GDPR, only after the end of the draw): deletes all participants; the anonymous statistics (drawn at, number of participants,
  deleted at) are kept on the prize draw page, and the short names of the winners who agreed to the publication.

All actions are written to the log `frontendprizedraw`.

### Automatic draws

Check **Draw automatically** on a prize draw: after the end of participation the winners are drawn
and informed by email without anyone clicking a button.

If the winners cannot be drawn (for example no participants), the prize draw manager gets one email with the reason.

### Nobody draws the winners

If the winners have still not been drawn some days after the end, although the managers were reminded every day:

1. **Inform the superusers if nobody draws** (module configuration, default 3 days, 0 = off): all superusers with an
   email address get one email with the prize draw managers and the date of the automatic draw.
2. **Draw automatically if nobody draws** (default 7 days, 0 = never): the module draws and informs the winners itself,
   also for prize draws with manual draw. The managers and the superusers get an email why. The reminders to the
   managers and the management page show this date.

Prize draws without anybody in the draw are not drawn (the managers were told that no winners can be drawn).
Prize draws that ended before the update to this version count from the update, not from their end.
Hookable: `sendEscalations()`, `runFallbackDraws()`, `getSuperusers()`.

### Winners confirm their prize

The winner email contains a personal link (`?fpd_draw=1234&fpd_claim=...`) and a deadline. The link opens a form on
the page of the prize draw (FrontendForms): street and house number, postal code, city, country and, voluntarily, a phone number (data minimisation; the emails
show "–" without one). After sending it

- the winner gets an email with the entered address,
- the prize draw managers get an email with the postal address and the phone number,
- the management page shows the address in the list of winners; **Prize sent** marks the prize as sent,
- the CSV export contains the address, the phone number and the dates.

**Prizes without shipping** (e.g. a course, a voucher code or a download): check **No shipping** at the prize. The
form then only offers the voluntary phone number for questions, no postal address is stored, and the winner email, the
reminders, the confirmation email, the email to the managers and the terms of participation use texts without the
postal address. The texts for the winners can be changed in the module configuration ("Text for prizes without
shipping" at "Prize confirmed" and "Reminders to confirm the prize"). The list of winners marks these prizes with
"no shipping"; `$module->isShippedPlace($draw, $place)` and `$module->shippingOfPrizes($draw)` (all, none, some).

**Prizes sent by a partner company** (cooperation): the partner companies are managed on the page **Partner companies**
of the prize draw management (menu above the list of the draws; name, address, optional email address, optional contact person with salutation, first and last name for the salutation
of the email to the partner ("Hello Mr Muster,", without a name "Hello,"; `partnerGreeting($partner)`; questions go to
the managers of the prize draw, `partnerQuestionsText($draw)`); a
partner can only be deleted while no prize uses it, changes apply to every draw). At the prize, check **Shipping by a
partner company** (only shown without "No shipping") and choose the **Partner company** (`fpd_prize_bypartner`,
`fpd_prize_partner_ref`); without partners the field shows a hint with a link to the form for a new partner. API:
`$module->getPartners()`, `getPartner($id)`, `savePartner($data, $id)`, `deletePartner($id)`,
`getPartnerUsage($id)`. Older versions stored name and address as text at each prize: on the upgrade every text
becomes a partner company (the same text only once, with the email address of the prize) and the old fields are
removed (`migratePrizePartners()`). The terms of
participation mark the prize with "(shipping by …)" (name of the partner) and add `{partnerrule}`: the partner
sends the prize and receives name and postal address of the winner. `{shippingliabilityrule}` (own transport company)
is left out if the draw has only partner prizes. The data protection notice names the partner(s) with their address in
`{transportrule}` as recipients; the general privacy page lists the partners of all draws that are not in the trash.
The address is passed on by the organizer (list of winners or CSV export); `$module->getPrizePartners($draw)`.

**Setup check of a prize draw**: at the top of the page editor of every draw, like in the module configuration.
Warnings: no prize draw manager with an email address, start or end missing, end not after the start, no prize, a
prize without title, a prize sent by a partner company without a chosen partner (or no partners at all, with the link
to the page of the partners). Note: a partner company without email address while "Mark prizes as sent" is on. Each
entry links to the field (opens its tab and the prize). Without problems: "Everything is set up", collapsed.
`$module->getDrawChecks($draw)` (hookable).

The button **Prize sent** is optional: module configuration **Mark prizes as sent** (off by default). Switched off,
there is no button, no "Prize sent" column in the CSV export and no hint in the manager email, and the automatic
deletion does not wait for the shipping.
With **Mark prizes as sent** on, the second option **Inform the winners about the shipping** (off by default) sends
the winner an email when **Prize sent** is clicked (only for prizes sent by post): the prize is on its way, with the
delivery address. Text under "Texts of the emails to participants" (placeholders `{place}`, `{prize}`, `{address}`);
it is one of the test emails. `$module->sendShippedMail($draw, $winner)` (hookable).

Prizes sent by a partner company (field "Shipping by a partner company"): the button is **Passed on to partner** (with
date and company name), the email to the managers asks to pass on name and address to the partner, the email to the
winner says that the shipping details have been passed on (own subject and text, placeholder `{partner}`), and there is
no congratulation letter (nothing can be enclosed). The automatic deletion waits for the button as for other prizes.
`$module->prizePartner($draw, $place)`.

**Sending the data to the partner** (with **Mark prizes as sent** on): the email to the managers about a confirmed
partner prize contains the link "Send the data to the partner" (`fpd_partner=1`). The page asks for the password of the
manager first. Then step 1 lists all confirmed prizes of
the same partner that are not passed on yet (the prize of the link is checked), the choice **I want to transmit the
data myself** / **I want to transmit the data automatically by email now** (preselected: by email if an address is
stored for the partner), the email address of the partner (only shown and required for the email, with the field
dependencies of FrontendForms; prefilled from the partner company, can be changed). If not all winners of this partner have
confirmed yet, a hint above the form shows "1 of 2 winners of … have confirmed the prize" with the open winners and
their deadlines; sending is possible anyway, later confirmations can be passed on afterwards
(`$module->partnerProgress($draw, $partner)`). Transmitted yourself: the prizes are marked
at once (`$module->markPartnerDataManual($draw, $ids, $user)`, hookable), nothing is sent. By email: step 2 shows the recipient (with a warning if no address is stored or if it
differs from the stored one) and the data that is sent (prize, name, postal address, phone), and needs the checkbox "I
have checked the address". Step 1 is signed for 15 minutes, so step 2 needs no second password. Then one email goes to
the partner (subject "Prizes from …: addresses of the winners", with a note to use the data only for the shipping and
to delete it afterwards) and the prizes are marked as passed on; prizes that are already passed on are never sent again.
`$module->sendPartnerData($draw, $ids, $email, $user)` (hookable). Test email: "Addresses of the winners to the partner
company". The way is stored with the prize (columns `partner_method` = `manual` or `email` and `partner_email`): the
management page shows "passed on to … manually on …" or "sent to … automatically by email on …" (address in the
tooltip), the page of the link, the CSV export (column "Transmission to the partner company") and the information about
the stored data show it as well. The button **Passed on to partner** on the management page counts as transmitted
yourself; prizes marked with older versions keep the text "passed on".

With **Mark prizes as sent** on, the email about the confirmation of a prize contains a personal link for each prize
draw manager ("Prize sent? Mark it with this link", for partner prizes "Passed on to ..."). The page of the link
(`fpd_shipped`, on the page of the draw) asks for the password of the manager's user account first (no captcha,
independent of the settings of FrontendForms; nobody is logged in), so a forwarded email does not show the winners. Then it lists all confirmed prizes of the draw that are not marked yet, each with a
checkbox (the prize of the link is checked) and an optional tracking number (not for partner prizes). This form must be
sent within 60 minutes. Opening the link changes nothing. With the button, the checked prizes are marked as sent with the date and the
name of the user (shown on the management page with the tracking number, which is also in the CSV export), and the
winners get the shipping email if it is switched on (with the tracking number: placeholder `{tracking}`, without it a
sentence is added at the end). Everybody else then sees "This prize has already been
sent on ... by ...". After 5 wrong passwords all links of this user are locked for 15 minutes; wrong passwords are logged. The link
is only valid while the winner's data is stored and the user is still a manager of the draw (with the needed role).
Only the password is checked, not a two-factor login. Resetting to "not sent" is only possible on the management page.

**Shipping companies** (module configuration, with "Mark prizes as sent"): one per line, `Name | tracking URL`, where
`{tracking}` stands for the tracking number, for example `GLS | https://gls-group.com/AT/de/paket-verfolgen/?match={tracking}`.
Österreichische Post, GLS, DPD and DHL are filled in by default. When a prize is marked as sent, the shipping company is
chosen (the first one is preselected) and the tracking number entered: on the page of the link, and on the management
page, where "Prize sent" opens a small form (Save / Cancel). "Shipment" changes both later; a new email to the winner
is only sent with "Inform the winner again by email". The management page shows shipping company and tracking number
as a link to the tracking page, the CSV export has a column "Shipping company", and the shipping email contains
"Sent with GLS, tracking number: ..." and the tracking link (placeholders `{carrier}`, `{tracking}`, `{trackinglink}`).
Partner prizes have neither field.

**Reminder about prizes not sent yet** (module configuration, with "Mark prizes as sent", default 3 days, 0 = off):
if a confirmed prize has not been marked as sent after this number of days, the managers get an email with all open
prizes of the draw and their personal link to the page (again every this number of days). The reminder before the
automatic deletion contains the link too.
`getLinkType()` returns `shipped` on this page, and `partner` on the page that sends the winner data to a partner company.

Field **Days to confirm the prize** of a draw: empty = 14 days, 0 = no confirmation (no link in the winner email).
Not confirmed: a reminder 7 days after the winner email and a last one 2 days before the deadline. After the deadline
the prize is drawn again for the same place (the new winner gets the winner email with an own deadline), and the
managers get an email. The link is the same in every email (signed, nothing is stored). Placeholders of the winner
email: `{claimlink}`, `{claimdeadline}`; without `{claimlink}` the text about the confirmation is added at the end.
Mention the deadline in the terms of participation. CSS: `div.fpd-claim`, `div.fpd-claim-intro`, `div.fpd-claim-prize`.
Hookable: `renderClaim()`, `claimPrize()`, `processClaims()`, `sendClaimReminderMail()`, `sendClaimConfirmationMail()`.

#### Congratulation letter (Word)

Module configuration > **Congratulation letter (Word)** (off by default): when a winner confirms a prize that is sent
by post, the email to the managers contains a letter to the winner as Word file (.docx): logo (uploaded in the
configuration, PNG or JPEG up to 2 MB, stored in `site/assets/FrontendPrizeDraw/`) at the top left, name and address of the sender
at the top right next to it, its email address, phone and web address next to the address field (sender empty:
the organizer), the postal address of the winner in the address field of DIN 5008 form B for window envelopes (DL and
C5/6, 45 mm from the top, 25 mm from the left, with a return address line from the sender), place and date, subject,
text and closing (own texts per language with `{gender}`, `{firstname}`, `{lastname}`, `{title}`, `{place}`, `{prize}`;
empty: the texts of the module). If `{prize}` stands alone in a paragraph, the prize is shown centered, bold and large
in a highlighted box with a small label above ("Your prize", configurable) and the description of the prize below it (if any). Only name, postal address and prize, no email address or phone.
The file is created only for the email and deleted on the server afterwards. On the management page each winner with a
confirmed shipped prize has the button **Letter (Word)**; below the list of the winners **All letters (ZIP)**
downloads all of them at once (and, once some prizes are sent, a button for only the letters of the prizes not sent yet).
The draw card has **Sample letter (Word)** with sample data
to check the layout. With the letter, the privacy notice says that the postal address is also used for it. Needs the
PHP extension zip. Hookable: `buildLetter()`; class `src/WordLetter.php`.

### Withdraw the participation, decline the prize

Every email to a participant contains a personal link (`?fpd_draw=1234&fpd_withdraw=...`, signed, nothing is stored):

- confirmation email and reminder: **Withdraw participation** (`{withdrawlink}`); the email to the participants who
  did not win has no such text (the prize draw is over), an own text can still contain `{withdrawlink}`; the message
  to the participants contains only the message,
- winner email and reminders to confirm the prize: **Decline prize** (`{declinelink}`); the page to confirm the prize
  links to it as well.

Without the placeholder in an own text of the draw the sentence with the link is added at the end. The link opens a page
with a button: only the button changes something, because email scanners open links. After the click

- a participant: the data is deleted at once (GDPR: withdrawal of the consent),
- a winner whose prize has not been sent yet: the place is drawn again at once, the data is deleted, the new winner gets
  the winner email (if the winners were informed already, otherwise with the others) and the managers get an email.

A participant who has already received the email "unfortunately not won" and moves up (prize declined or not confirmed
in time) gets an own subject and an extra paragraph in the winner email that explains the change.
CSS: `div.fpd-withdraw`, `p.fpd-withdraw-intro`, `p.fpd-claim-decline`.
Hookable: `renderWithdraw()`, `withdrawParticipant()`.

### Winner emails in batches

Up to **Send at once up to** winners (default 10) the winner emails are sent at once. Above it they are
queued and sent in batches: **Emails per batch** (default 20) every **Interval** (default 1 minute), with a
short pause between two emails. A failed email is tried 3 times. When the queue of a draw is empty,
the prize draw manager gets one email with all informed winners. The management page shows the progress
and has a button **Send next batch now**.

### Cron job with LazyCron as fallback

Automatic draws, the email batches and the daily reports run in a scheduled task:

- **Cron job (recommended)**, every minute:
  ```
  * * * * * php /path/to/site/modules/FrontendPrizeDraw/cron.php >/dev/null 2>&1
  ```
- **Webcron** if the server has no cron jobs: a service like cron-job.org calls the URL shown in the
  module configuration (`/?fpd_cron=KEY`) every minute.
- **LazyCron** (on page views) works as long as no cron job runs. Every cron run stores a heartbeat;
  while it is younger than three intervals, LazyCron does nothing. If the cron job stops, LazyCron takes over.

A lock makes sure that two runs never send at the same time. The state (cron job active / fallback / LazyCron only)
is shown in the module configuration and on the management pages.

### Prize draw manager

Every prize draw can have one or more **Prize draw managers**. Each of them gets all notifications about the draw by email
(one email each, with their own name):

- a statistics email with the number of participants, on the weekdays checked in the draw (field "Statistics email to the managers", Friday by default, all days = daily; checkbox "No statistics email" switches it off for the draw), only while the participation form is shown (from the start to the end of participation) and the winners have not been drawn yet. If there are fewer participants in the draw than prizes, it recommends promoting the prize draw,
- when the winners have been drawn,
- when the winners have been informed (with the number of emails that could not be sent),
- when an automatic draw was not possible,
- a reminder to draw the winners 24 hours after the end of participation, repeated every 24 hours until the winners have been drawn (without participants in the draw: one email that no winners can be drawn). Module configuration > **Reminder to draw the winners**: number of hours (default 24, 0 = off),
- when the personal data was deleted automatically.

Which users can be chosen is set in the module configuration under **Roles of a prize draw manager**.
None checked: every user with a role other than guest. A prize draw manager whose role is no longer allowed
gets no more emails. All notifications go through the hookable method `notifyManager()`; `getManagers($draw)` returns the
managers of a draw.

### Access in the admin

- **Superusers** and users with the role **`prizedraw-admin`** (created on install and update, removed on uninstall) see every prize draw:
  create, edit and delete draws, the partner companies, the prize values and the year report, and (with the
  permission `fpd-privacy`, which the role gets) the data protection requests. Only they can change the prize draw
  managers of a draw.
- **Prize draw managers** only see the draws they are chosen for: in the list of Setup > Prize draws, on the management
  page and in the page editor. They see the field "Prize draw managers" locked, cannot add or delete draws and have no access to the partner companies, the
  reports or the data protection requests. To edit their draws in the page editor, their role needs the permission
  `page-edit`.
- The **technical supervision** (module configuration, tab General, one user with an email address and a role other than
  guest and registered) can do everything an administrator can, in every draw (also the data protection requests), e.g.
  to help a manager. It gets a copy of every email to the prize draw managers (with its own links, e.g. to mark a prize as
  sent, and the note "You get a copy of this email as technical supervision"), but is never shown as a manager (not in
  the list of managers, the terms or the email to the partner). It cannot be a prize draw manager at the same time:
  the module configuration does not save a manager of a draw as technical supervision (error message, the previous value
  stays), the field "Prize draw managers" does not offer it, and saving a draw removes it from the managers (error
  message). Methods: `getSupervisor()`, `isSupervisor($user)`, `canBeSupervisor($user)`, `drawsManagedBy($userId)`.
- **Everybody else** has no access, even with the permission `frontend-prizedraw` of older versions.
- The **module configuration** is only for superusers, even if a role has the permission `module-admin`.

The template `frontend-prizedraw` gets its own access settings for the role (view, edit, create). Methods:
`isPrizeDrawAdmin($user)`, `isManagerOf($draw, $user)`, `canAccessDraw($draw, $user)`, `getAccessibleDraws($user)`.

### Page editor and management page

Checks when a draw is saved in the page editor (not when it is saved with the API):

- End of participation not after the start: error, start and end keep the stored values.
- A prize "Shipping by a partner company" without a chosen partner company: error, the checkbox is unchecked.
- The page with the terms of participation is not public (unpublished or not visible for guests): warning.
- Publishing without a prize draw manager with an email address: error, the draw stays a draft. The last manager of a
  published draw cannot be removed (error, the managers stay).
- Publishing when the participation has already ended: warning.
- After the draw: start, end and places are locked (error, the stored values stay). Texts and values of the prizes can be
  corrected. `$module->isDrawn($draw)`
- Prize question with participants: only the texts can be corrected. The type, the number and order of the answers and the
  correct answers are locked, in every language. `$module->questionLocked($draw)`
- Published draw: start, end, prizes, prize question and additional form fields with an error keep the stored values. A
  draft can be saved with errors.
- Published draw with participants: warning if the end is moved into the past or the start into the future.
- Warnings: 1000 places or more, answers entered twice, all answers correct, correct answers separated by a comma or
  semicolon, options of an additional form field entered twice, parts of a line without an effect.

The action "Publish" in the page tree has the same checks (`$module->publishErrors($draw)`): with errors the draw stays a
draft. "Save + Publish" of a new draw creates a draft, because it only has a title yet. Publishing with the API has no
checks.

The message to the participants and the reason of a cancellation are only sent without unknown placeholders.

- **Page editor** (Pages tree or "Edit"): everything the prize draw *is*: period, prizes, question, texts of the emails,
  managers, weekdays of the statistics email, test emails. The fields are shown in groups: prize draw, prizes,
  participation, draw and winners, managers and statistics, email texts and test emails (collapsed), status (collapsed).
  The groups are only built in the editor (`$module->groupEditorFields()`, list in `FrontendPrizeDraw::EDITOR_GROUPS`):
  the template keeps its fields, own fields of the template stay outside the groups.
- **Management page** (Setup > Prize draws > the draw): everything that *happens* with the participants: draw, winner
  emails, participants, cancellation, deletion of the personal data, statistics.

The page editor of a draw has a tab **Management** with the phases, the participant check and links to the actions that
are possible now. Every link jumps to its card on the management page (`#fpd-card-draw`, `#fpd-card-cancel`,
`#fpd-card-gdpr`, ...). The actions themselves stay on the management page only: the page editor is a form itself.
`$module->getManageUrl($draw, 'cancel')` returns such a link.

### Cancel a prize draw

On the management page of a prize draw, **Cancel prize draw** stops a draw before the winners are drawn (e.g. because a
sponsor withdrew). A reason has to be entered in the editor first; the button is enabled only then, and the browser asks
once more before the draw is cancelled. Then:

- all confirmed participants get an email with the reason (placeholders `{gender}`, `{firstname}`, `{lastname}`), at once up to the
  threshold of the winner emails, above it in the batches of the cron job; unconfirmed registrations get nothing,
- the page shows "This prize draw has been cancelled." with the reason instead of the form,
- nothing is drawn or sent any more (no automatic draw, statistics emails or reminders),
- the prize draw managers get an email, the reason and the time are stored with the draw,
- the automatic deletion of the personal data counts from the cancellation.

In code: `$module->cancelDraw($draw, '<p>Reason</p>')` (hookable), `$module->isCancelled($draw)`.

### Message to the participants

The card **Message to the participants** on the management page sends an email to the participants of one draw, e.g.
about a technical problem or a changed date. Only for information about this draw: the participants gave their address
for the prize draw, not for advertising or newsletters.

- Subject and text (editor of the cancellation reason) per language; an empty language gets the default language.
  Placeholders `{gender}`, `{firstname}`, `{lastname}`, `{title}`; the email contains only the message (no link to
  withdraw).
- Recipients: all confirmed participants, all participants (also the unconfirmed ones) or only the winners. Anonymized
  registrations get nothing.
- **Send a test email** sends the message once with sample data to the same recipient as the test emails.
- **Send message** is enabled only when subject and text are filled, and the browser asks once more with the number of
  recipients. Every participant gets the message in the language of the registration: the first batch at once, the rest
  in the batches of the mail queue (after winner and "not won" emails).
- A new message can be sent when the previous one is finished; not in a draft and not after the personal data was
  deleted. The text being written is kept with every test email; the card lists the messages sent so far (time,
  subject, recipients, user, without email addresses).

In code: `$module->sendMessage($draw, ['subject' => [0 => '…'], 'body' => [0 => '<p>…</p>'], 'group' => 'confirmed'])`
(hookable; keys of the language ids, 0 = default language), `$module->sendTestMessage($draw, $message)`,
`$module->getMessageHistory($draw)`. Hook `FrontendPrizeDraw::sendMessageMail` to change the email per participant.

### Terms of participation

Module configuration > **Terms of participation**. If a prize draw has no page with terms (field "Terms of participation"),
the link in the form opens generated terms in a modal window: a sample text
that fits the way the module works (double opt-in, deadline to confirm the prize, new winner, declining, withdrawing,
deletion of the data), filled with the values of the draw. **Sample text without guarantee: have it checked legally.**

Without JavaScript the link opens the terms on the page of the draw (`?fpd_draw=1234&fpd_terms=1`, new tab); this address
can also be used to print or save them. Pages with GET parameters of the module (terms, confirmation, prize, withdraw)
are sent with `X-Robots-Tag: noindex`, so search engines don't index them as a copy of the page.
The modal window uses the CSS framework set in FrontendForms, with one template per framework in `templates/modal/`:

| FrontendForms | Template | Modal window |
|---|---|---|
| UIkit 3 | `uikit3.php` | component Modal (`UIkit.modal()`) |
| Bootstrap 5 | `bootstrap5.php` | component Modal (`bootstrap.Modal`) |
| Bulma 1 | `bulma1.php` | component Modal, opened and closed by the script of the module (also Esc) |
| Pico 2 | `pico2.php` | element `dialog` with `article`, styles of Pico |
| none / unknown | `none.php` | element `dialog` with the styles of the module |

Own markup: copy a template to `site/templates/FrontendPrizeDraw/modal/` (same file name); a `none.php` there is used
for every framework without own template. The root element needs the id and `data-fpd-modal` (`dialog`, `uikit`,
`bootstrap`, `bulma`), see the comment in the templates. If the script of the framework is not loaded on the page, the
link opens the terms with the GET parameter. Every root element has the class `fpd-terms-dialog`; without framework
also `.fpd-terms-dialog-head`, `-title`, `-close`, `-body` (the styles of the module use `:where()`, so every rule of
the template wins).

- **Organizer of the prize draws** (top of the configuration, one tab per language): name, address, email address and
  phone number (`{organizer}` in the terms and the data protection notice), empty: the operator of FrontendForms, without
  one the sender name. A prize draw can
  overwrite it in its field **Organizer** (group "Participation"), e.g. for a draw with a sponsor.
- **Own terms of participation** (CKEditor): empty = the sample text in the language of the visitor. On multi-language
  sites the organizer and own terms have one tab per language (stored as `termsTemplate__{language id}`, as in
  FrontendForms); an empty language uses the text of the default language. The sample text is shown below the field to
  copy it.
- Placeholders (in the configuration listed below the field, each with an explanation): `{title}`, `{organizer}`, `{start}`, `{end}`, `{drawdate}`, `{minage}`, `{claimdays}`, `{winners}`,
  `{contactemail}`, `{residencecountry}`, `{shippingcountry}`, `{lawcountry}`, `{prizes}` (list, prizes without shipping are marked if a
  draw has both kinds, prizes of a partner company with "(shipping by …)"), and the sentences `{eligibilityrule}` (natural persons, with country of residence and minimum age),
  `{residencerule}`, `{agerule}`, `{questionrule}`, `{drawrule}`,
  `{claimrule}`, `{deliveryrule}`, `{costrule}`, `{partnerrule}`, `{deletionrule}`, `{shippingliabilityrule}`, `{lawrule}`, `{privacyrule}`, which are left out if they do not
  apply to the draw (empty paragraphs are removed).
- **Country of residence of the participants** and **Applicable law** (text fields, one tab per language): e.g.
  "Austria". `{eligibilityrule}` becomes "Natural persons resident in Austria who have reached the age of 18 ... are eligible
  to participate." (empty: without a country), `{lawrule}`
  "Recourse to the courts is excluded. The law of Austria applies." (empty: only the first sentence).
- **Time zone in the terms** (text field, one tab per language): e.g. "Austrian local time", shown in brackets after
  the end of participation (`{timezone}`); empty: no brackets. The note below the field shows the time zone of the
  site. In the terms `{start}`, `{end}` and the date of an automatic draw are written as "17.12.2026, 16:27 Uhr"
  (German) or "17.12.2026, 16:27", without the abbreviation of the time zone.
- **Shipping country** (text field, one tab per language): `{costrule}` becomes "The shipping of the prize to an address
  in Austria is free of charge for the winner. Further costs ..."; empty: the country of residence, both empty: without
  a country. Draws without shipped prizes only get the sentence about further costs.
- An end of participation at exactly 0:00 is shown as 23:59 of the day before in all texts (terms, form, countdown,
  admin), e.g. "24.12.2026 23:59" instead of "25.12.2026 00:00"; the stored time does not change.
- The sample text contains what terms of a prize draw usually need: organizer, who may take part (minimum age, once per
  person), start and end, the prizes with the costs for the winners, the date of the draw (automatic draw: the end;
  otherwise at the latest the date of the fallback draw), the random draw among the confirmed participants, and the
  way the prizes are handed over (by post or by email/phone for prizes without shipping), the exclusion of employees
  of the organizer and their relatives, and a section "Liability and final provisions" (reservation to cancel or change
  the draw for an important reason, no liability for technical faults or circumstances beyond the control of the organizer,
  shipping by a transport company with the statutory provisions for transport damage (only if prizes are sent),
  liability for intent, gross negligence and injury to life, body or health unaffected, exclusion of legal recourse and the applicable law).
- Own place on the site: `echo $prizeDraw->renderTerms($draw);` (hookable). CSS: `div.fpd-terms`.

### Minimum time until submission

Module configuration > Participation > **Minimum time until submission (seconds)** (`minTime`, default 3, whole number
from 0 to 60): faster submissions of the participation form are rejected as spam.

- Empty: the value of FrontendForms applies (shown below the field). 0: no check. Any other number applies only to the
  participation form.
- After a submission with errors FrontendForms itself shortens the time for the next attempt, depending on how many
  required fields are filled in.
- The forms that are only one click on a personal link (confirm the participation, withdraw or decline, do not publish
  the name) and the summary before the confirmation of a prize never have a minimum time. All other forms (details of
  the winner, mark as sent, pass on to a partner company) use the value of FrontendForms.
- Methods: `getMinTime()` (null if empty), `getFormsMinTime()` (value of FrontendForms).

### Newsletter checkbox

Optional, with the module FrontendNewsletter 0.21.0 or newer (not in `requires`). Module configuration > Participation >
**Newsletter** (`newsletterOptIn`, off by default, only shown if FrontendNewsletter is installed and has `getOptIn()`).

- The form gets the field `newsletter` between the consent to the publication and the terms: `getOptIn()` for the default
  list, never preselected, not required. The dialog with the privacy notice of the newsletter is output after the form.
- After the entry was saved, `subscribeOptIn()` gets the email address (logged-in users: the address of the account), the
  first name, last name and salutation. FrontendNewsletter only uses what the newsletter asks for and sends its own
  confirmation email. Not in the preview of a draft and not if the entry could not be saved.
- Errors of FrontendNewsletter never affect the participation. The log `frontendprizedraw` gets the type and the place of
  the error, without its message, because it could contain personal data.
- The prize draw does not store whether the box was ticked. The data stays separate: deleting a draw or a participant
  does not end the subscription, and vice versa.
- Methods: `getNewsletterModule()` (null if not available), `hasNewsletterOptIn()`.

### Privacy policy

Module configuration > **Privacy policy**: a section about the prize draws for the privacy policy of the site (not a
whole privacy policy: hosting, cookies and the other forms of the site are not known to the module). Output it on the
page with the privacy policy:

```php
echo $modules->get('FrontendPrizeDraw')->renderDataPrivacy();
```

The sample text "Data protection notice for prize draws" follows a common legal template and describes what the module
does: the responsible organizer (`{organizer}`, name, address and phone number, and `{contactemail}`), 1. processing of
the data (data of the form, double opt-in, data of the winners, shipping company, legal basis Art. 6 (1) (b) GDPR, no
advertising, publication of the winners as "Max M." with the consent of the terms, Art. 6 (1) (a) GDPR), 2. storage
period with the automatic deletion and the withdrawal link, 3. the rights of the participants (Art. 15–20, 7 (3), 77
GDPR). The German translation uses "Sie", like the legal template. **Sample text without guarantee: have it
checked legally.**

- **Own text for the privacy policy** (CKEditor, one tab per language as the terms): empty = the sample text in the
  language of the visitor; the sample text is shown below the field to copy it.
- Placeholders: `{organizer}`, `{contactemail}`, `{deletiondays}`, and the sentences `{genderitem}`, `{ageitem}` (old name `{birthdateitem}` still works),
  `{answeritem}`, `{extraitem}` (labels of the additional form fields), `{winneritem}` (postal address and phone of the winners), `{winnerrule}`, `{shippingrule}` (shipping company and tracking number, with "Mark prizes as sent"), `{transportrule}` (transport company and partner companies), `{reminderrule}`, `{deletionrule}`, `{logrule}`, `{eurule}`, `{newsletterrule}` (newsletter checkbox, empty if the form does not show it; an own text needs the placeholder, it is not added automatically), `{datarequestrule}` (how to ask for the stored data or the deletion: by email if the organizer has an email address, otherwise at the address, empty without an organizer; own texts have to add it themselves). A sentence is left out (also an empty list item)
  if no prize draw of the site needs it, e.g. the confirmation of the minimum age if no draw has one. Without any draw
  everything is mentioned.
- **Page with the privacy policy** (optional): the page that outputs the data protection notice. The section "Data
  protection" of the sample terms only refers to the notice (`{privacyrule}`) and links to this page; empty: the sentence
  without a link.
- `{eurule}`: processing outside the EU cannot be ruled out for all technical services; if it takes place, it complies
  with Art. 44 et seq. GDPR.
- **Storage period of the server logs** (days, empty by default): the access logs of the web server are kept by the
  hoster, the module cannot delete them. With a number `{logrule}` says "… are deleted as a rule at the latest 14 days
  after they were collected …", without one that they are only kept as long as needed; both with the exception for
  security incidents and statutory retention obligations. The sample text also says that records of
  consents are only kept as long as needed (they are part of the participant data and deleted with it).
- The sample text also says that the data is required for participation (only the consent to the publication of the
  name is voluntary) and that the web server processes technically necessary access data (IP address, date and time;
  Art. 6 (1) (f) GDPR, with the legitimate interest).
- **Competent data protection authority** (textarea, optional, one tab per language): shown at the end of the data
  protection notice under "Competent data protection authority:", escaped, line breaks kept; also below an own text
  (or where it has `{authoritysection}`, or the value alone with `{authority}`). Empty: the authority of FrontendForms, without one no section at all.
- **Data protection officer** (textarea, optional, one tab per language): shown below the contact for data protection
  requests (`{privacyofficersection}`, or the value alone with `{privacyofficer}`) and after the greeting of the email to
  a data protection request. Empty: the officer of FrontendForms, without one no section in the notice, and the email
  only shows the organizer (own value or FrontendForms) without the heading (also if both are the same contact),
  without both nothing. The notice also leaves the section out if it is the same contact as the organizer shown above
  (a country in an own line does not matter).
- **Contact data from FrontendForms**: `$module->getPrivacyContact($name)` (`operator` = organizer, `privacyofficer`,
  `authority`) returns the own value (language of the user, then the default language), only without one the value of
  FrontendForms ("Data privacy settings", FrontendForms 3.2.0 or newer), otherwise an empty string. The text is not
  escaped: use `nl2br($sanitizer->entities($text))` for HTML. The configuration shows the value of FrontendForms in
  light grey in the empty field.
- The modal window with the generated terms (and the page with `?fpd_terms=1`) shows the data protection notice of the
  draw as its own section after the terms: `renderTermsAndPrivacy($draw)` (hookable); `renderTerms()` alone stays
  without it.
- **Links**: `renderTerms()` and `renderDataPrivacy()` make web addresses (`https://`, `http://`, `www.`; new tab) and
  email addresses clickable, also in own texts and the contact data. Email addresses are not in plain text in the
  source code, without JavaScript `name [at] domain.at` is shown. FrontendForms 3.4.0 or newer does this
  (`linkifyText()`), with an older version the texts stay as they are. The page needs a `</body>` tag, before it
  FrontendForms adds its script. The PDF for a data protection request and the emails keep the normal addresses.
- Only one draw: `renderDataPrivacy($draw)` (hookable). CSS: `div.fpd-privacy`. The text follows the draws and the
  configuration: if the page with the privacy policy is cached, clear its cache after a change.

### Address for returns and questions

Module configuration > **Email address for returns and questions** (optional). If an address is entered,

- it is the envelope sender (Return-Path) of all emails: undeliverable emails come back to it (with PHP `mail()`; an SMTP
  module or mail server may set the return address itself),
- it is the Reply-To address: replies of the participants go to it,
- the confirmation after a prize was confirmed ends with "contact us by email: {address}",
- every email text can show it with the placeholder `{contactemail}` (without an address: the sender address).

Use an address of the domain of the site (SPF/DMARC), otherwise the emails may land in spam.

### Test emails

On the management page of a prize draw, **Send test emails** sends the chosen emails of the draw (checkboxes, grouped by recipients, all checked by default) once with
sample data to the logged-in user if they are one of the prize draw managers, otherwise to the first prize draw manager
(without managers to the logged-in user): the confirmation email,
the winner email (also the one to a participant who moves up), the cancellation email with a sample reason and all notifications to the manager. The subjects start with `[TEST]`. Nothing is
stored, so this can be done before the draw goes online. In code: `$module->sendTestMails($draw, 'me@example.com')`, only some: `$module->sendTestMails($draw, null, ['winner', 'claimreminder'])` (keys of `getTestMailTypes()`).

The page editor of a prize draw has the same checkboxes and button at the end of the form, also for a new draw:
**Save and send test emails** saves the page and sends the chosen emails with the texts just entered.

### Logged-in users

Module configuration > **Logged-in users**: choose the text fields of the user template that hold the first and the
last name. For logged-in users they are filled in the participation form automatically (the participant can still
change them). The email address of the account is always used and cannot be changed.

### Reminder to confirm the participation

Participants who have not clicked the confirmation link 24 hours after their registration get one reminder with a new
link (the link of the first email stays valid). Only as long as the winners of the draw have not been drawn. The
cron job (or LazyCron) sends at most one batch per run. Module configuration > **Reminder to confirm the participation**:
number of hours (default 24, 0 = off).

### Statistics

The page of a prize draw shows anonymous statistics: confirmation rate, confirmations after the reminder, share of
correct answers and charts of the registrations per day, the answers to the prize question, the registrations by time
of day and (with several pages) per page. The overview compares the participants of the newest prize draws.
The charts use `FrontendForms\Chart` (Chart.js, shipped with FrontendForms 3.1.0, no CDN); every chart has a table with
its values. Before the personal data is deleted, the counts are stored (table `frontend_prizedraw_statistics`), so the
statistics stay. They contain no names, email addresses or free text answers. In code:
`$modules->get('FrontendPrizeDraw')->getStatistics($draw)` (hookable), own markup: hook
`ProcessFrontendPrizeDraw::renderStatistics`.

The statistics also show the total value of all prizes (field "Prize value" of every prize, whole amounts in the currency of the configuration; a prize for
several places counts once per place). The page **Statistics** (menu of Setup > Prize draws) has the card "Prize values": a bar chart with
the total value per prize draw, a filter for the year (year of the start of participation) and the number of prize
draws, the total value and the average value per prize draw. Own markup: hook
`ProcessFrontendPrizeDraw::renderPrizeValues`.
Date, time, time zone and currency are set in the module configuration (fieldset "Date, time and currency"), so the
module can be used outside the euro area: e.g. `12/19/2026 8:00 PM EST` and `$1,250.00`. Date and time format can be set per
language. In code:
`$prizeDraw->formatDateTime($timestamp)`, `$prizeDraw->formatDate($timestamp)`, `$prizeDraw->formatMoney($amount)`.

Below it, the **report** can be downloaded as PDF for every year with drawn prize draws, for the whole year or for one
month: the prize draws drawn in that period (the day of the draw decides) with their really drawn prizes, values and
sums, and the summary of the period (`ProcessFrontendPrizeDraw::buildYearReport($year)`, for a month
`buildYearReport($year, true, null, $month)`).

**Reports by email** (module configuration > Reports by email): switch on the month report and/or the year report and
enter the recipients, one email address per line (they need no user account). On the 1st of every month from 7:00 the
report of the previous month is sent as PDF attachment, on 1 January also the report of the previous year; periods
without a drawn prize draw send no email. The scheduled task (cron job or LazyCron) sends every period once and catches
up a missed sending until the 7th. With the checkbox "Send a test email to the recipients when saving" you can check
it at once. In code: `$prizeDraw->sendPeriodReport($year, $month)` (hookable, `$month = null` for the year).

**Warning threshold for the drawn prizes** (module configuration): in some countries a tax or a permit is due above a
certain total of drawn prizes per year (e.g. 10000 in Austria). Enter the amount (empty or 0: off) and optionally an
early warning in percent (default 80). The total counts like the year report (day of the draw, really drawn places).
When it is reached, the card "Prize values" and the year report show a note, and with the checkbox the recipients of
the reports get an email (once for the early warning, once for the threshold). The note is neutral and no legal advice.
In code: `$prizeDraw->prizeLimitStatus($year)`, `$prizeDraw->drawnPrizeTotal($year)`.
The PDF embeds the font Liberation Sans (`assets/fonts`, SIL Open Font License 1.1, see `assets/fonts/LICENSE-LiberationSans.txt`)
with only the used characters: Latin (also Central and Eastern European), Greek and Cyrillic. Chinese, Japanese,
Korean and right-to-left scripts are not supported.

### Automatic deletion of the personal data

Module configuration > **Delete personal data automatically**: number of days after the end of participation (default
30, 0 = off). The cron job (or LazyCron) then deletes all participants of the draw, like the button does, and keeps the
anonymous statistics. The deletion waits while the winners have not been drawn yet, winner emails are still queued,
a winner has not confirmed the prize yet or a confirmed prize has not been marked as sent (only with **Mark prizes as
sent**: the postal address is still needed). Existing installations keep their saved value.
If only the shipping is missing, the prize draw managers get a reminder every 7 days; after **Delete anyway after**
(default 30 days, counted from the planned deletion or the last confirmation of a prize, whichever is later) the data
is deleted anyway and the managers are informed. 0 = wait until all prizes are marked as sent.
While only the shipping is missing, the data of the participants who did not win is deleted on time (names, email
addresses and tokens are removed, the rows stay for the statistics and can no longer be drawn); only the data of the
winners waits. Until all winners have confirmed, everybody is kept, because substitute winners are drawn from them.
The page of the draw shows the date of the deletion. In code: `$module->runAutomaticDeletions()` (hookable).

### Data protection requests (access and erasure)

Setup > Prize draws > **Data protection** (menu above the list of the draws; superusers and users with the
role `prizedraw-admin` and the permission `fpd-privacy`): enter the email address of the person (variants with "+..." or
dots at Gmail are found too) and see all stored data in all prize draws, one card per draw.

- **Access (Art. 15 GDPR)**: download a PDF with the data and the data protection notice (purposes, legal bases,
  recipients, storage period, rights), a JSON file with the same data (data portability, Art. 20), or send both to
  the person by email (the email is shown before it is sent; in the language of the registration).
- **Deletion (Art. 17 GDPR)**, per draw: participants who did not win are anonymized (the count stays for the
  statistics); a winner whose prize has been sent is deleted; a winner whose prize has not been sent either loses the
  prize (the place is drawn again at once) or, if the prize was confirmed, is deleted automatically as soon as the
  prize is marked as sent (column `erase_requested_at`, schema 49).
- Search, answer and deletion are written to the log with a code (HMAC of the address) instead of the address.

In code: `getPrivacyRequestData($email)`, `buildPrivacyReport($email)`, `buildPrivacyJson($email)`,
`sendPrivacyReport($email)`, `erasePrivacyData($email, $modes, $ids)` (hookable); `src/PrivacyReport.php`.

## Configuration

Modules > FrontendPrizeDraw: sender email address (default: admin email of the site), sender name and email template
(default: the template of FrontendForms).

Above the tabs a setup check lists settings that are missing or may cause problems (e.g. a sender address of another
domain, no cron job, automatic deletion off), each with a link to its tab. The overview of the prize draws starts with a card
"To do": what the managers have to do for each draw, with a button to the place.

The settings are grouped on seven tabs:

| Tab | Settings |
|---|---|
| General | sender, email address for questions, organizer, roles of the managers, date, time and currency |
| Participation | salutation, newsletter checkbox (only with FrontendNewsletter), minimum time until submission, logged-in users, reminder to confirm, terms of participation, showing a draw on a page |
| Drawing | reminder to draw, informing the superusers, automatic draw |
| Prizes and shipping | mark prizes as sent, shipping email, reminder, shipping companies, congratulation letter |
| Emails | email template, jump mark of the links, texts of the emails, batches and cron job |
| Privacy and deletion | automatic deletion, privacy policy |
| Reports and limits | PDF reports by email, warning threshold for the drawn prizes |

The tabs look like a segmented control with an icon per group, always in one row (on narrow screens the other tabs
show only their icon). A tab with an error is marked with a red "!" and
opened; after saving, the last open tab is shown again.

### Checks when saving (`checkConfig($data)`)

Values with an error are **not saved** (the previous value stays); after saving they are shown again in their field
with the message, so nothing typed is lost:

- **Email texts and congratulation letter** (every language): unknown placeholders, e.g. a typing error like `{nmae}`
  (`unknownPlaceholders($text, $allowed)`); the confirmation of the participation and its reminder need `{confirmlink}`.
  The winner email and the reminders do not need `{claimlink}`: the text with the link is added. The same check for the
  own winner and "not won" email of a draw in the page editor (the stored text stays).
- **Shipping companies**: lines with a bar need an address starting with `https://` (or `http://`) with `{tracking}`;
  no empty or double names. A name without a bar (no tracking page) is fine.
- **Jump mark**: letters, digits, `-` and `_`, starting with a letter, without `#`.
- **Webcron key**: at least 16 characters of letters, digits, `-` and `_` (empty: a new key).
- **Number fields**: only whole numbers without separators ("10.000", "2,5" or "abc" are errors). Days 0 to 3650, hours
  0 to 720, emails per batch 1 to 500, "Send at once up to" 0 to 500, pause between two emails 0 to 5000 milliseconds,
  early warning 0 to 99 percent. Empty is only allowed for the warning threshold and the storage period of the server
  logs; elsewhere 0 switches the function off.
- **Email addresses and currency**: an invalid address, or an emptied required field, does not remove the saved value.
- **Own terms of participation and own text for the privacy policy** (every language): unknown placeholders.
- **Minimum time until submission**: whole number from 0 to 60, or empty.

Only warnings (saved anyway): the superusers are informed not before the automatic draw, the reminder to draw comes
not before the information or the automatic draw, "Delete anyway after" without automatic deletion or shorter than the
7 days of the reminder; own terms without `{organizer}` or `{end}`, an own privacy text without `{newsletterrule}` while
the newsletter checkbox is on; `{gender}` in a text while the salutation is not asked; pauses of a batch of more than 25
seconds in total; the email for the warning threshold without a threshold; a page with the privacy policy that visitors
cannot open; the same user field for the first and the last name.

Without a valid recipient the month report, the year report and the email for the warning threshold are **switched off**
when saving, with a message (`'off'` in the result of `checkConfig()`).

## Translations

German translations are included, in two formats with the same content:

- `RockLanguage/DE/*.json`: picked up automatically if the module RockLanguage is installed and the language is mapped to `DE`.
- `languages/de.csv`: Setup > Languages > German > Site translation files > **Import CSV** (one file for all three textdomains).

The page editor shows the field labels, descriptions and notes in the language of the user as soon as the translations
are installed (set at runtime, labels changed under Setup > Fields are replaced by the module texts).
The title of the admin page is set in every language after the next module upgrade; after importing translations later,
saving the module configuration sets it again.

### Texts of the emails to participants

Module configuration > **Texts of the emails to participants**: one fieldset per email with subject and text
(confirmation, reminder to confirm, winner email, winner email to a participant who moved up, "not won", prize
confirmed, reminders to confirm the prize, cancellation). An empty field uses the text of the module, which is shown in
light grey; the button below a field inserts it to edit it. The placeholders of every email are listed below it.
These texts apply to all prize draws. Only the winner email and the "not won" email can also be changed for a single
draw in its page editor (group **Email texts and test emails**, one fieldset per email, the text that is used in light
grey), e.g. for the handover of a prize. Order: text of the prize draw > text of the configuration > text of the module.
Links that are missing in an own text are added (withdraw; confirm and decline the prize).
`$module->getDrawMailText($draw, 'winner', 'subject')` returns the text that is used for a draw,
`$module->getMailText('winner', 'subject')` the text without a draw.

### Multi-language sites

- **Texts of a draw** in the page editor have one tab per language as soon as the module LanguageSupportFields is
  installed (existing fields are converted, the texts of the default language are kept): description, prize question,
  answer options, correct answers, title and description of the prizes (repeater) and subject and text of the winner and
  "not won" email. An empty language uses the text of the default language; an empty email text in the
  default language the text of the module in the language of the participant.
- **Prize question**: visitors see question and answers in their language and are checked against the answers of their
  language. The answer options need the same answers in the same order in every language (checked on saving): the
  chosen option is stored in the default language, so the statistics count the answers of all languages together.
- **Additional form fields**: the same lines in the same order in every language, only label and options translated;
  type and required field always come from the default language (checked on saving). An empty language uses the
  default language. The answers are stored in the default language.
- **Language of the participant**: stored at the registration (column `language_id`, the language of the visitor).
  Every email to a participant (confirmation, reminder, winner, "not won", prize confirmed, reminders to confirm the
  prize, cancellation) goes out in this language: texts of the module, texts of the draw and the links. Entries of
  older versions: the default language. `$module->inLanguage($languageId, fn() => ...)` runs own code the same way.
- **Title**: the draw uses the title field of the site. If it has only one language, the page editor shows a hint: change
  its type to `PageTitleLanguage` under Setup > Fields > title (the module does not change a field of the whole site).
- Images of the prizes: their description (alt text of the winner email) is per language with the language support
  of ProcessWire.
- The reason of a cancellation stays one text: it is entered once on the management page and sent at once.
- Emails to the prize draw managers and test emails use the language of the current user.

The tests (`TranslationsTest`) check that every translatable text has a German translation with the same placeholders.

## Tests

Two test suites, as in the other modules:

- **Unit tests** (`tests/unittests`, `phpunit.xml`): run without ProcessWire, with stand-ins for the core classes
  (`tests/unittests/stubs.php`) and an in-memory SQLite database.
- **Integration tests** (`tests/integrationtests`, `phpunit-integration.xml`): boot a real ProcessWire installation
  and use its database. Only run them on a development installation. Test pages are named `fpd-test-...` and removed afterwards.

Both suites run on GitHub with PHP 8.1 to 8.5 (`.github/workflows/tests.yml`): the scripts in `.github/ci` install a fresh
ProcessWire (branch `PW_REF`, default `dev`) with MySQL, FrontendForms (`FF_REF`, default `main`), LanguageSupportFields
and a second language with the German translations of the module, so the multi-language tests run too.

```
composer install
vendor\bin\phpunit
vendor\bin\phpunit -c phpunit-integration.xml
```

`PW_ROOT` sets the ProcessWire root for the integration tests (default: five folders up from `tests/integrationtests`).
`PW_LIFECYCLE=1` enables the destructive tests: really uninstalling and installing the modules, and removing/re-adding the prizes field (deletes the prizes of all draws). Only on a site without real prize draws.

## Ideas for later

- Optional own page per prize draw (postponed until after step 3): parent page, template and target field set once in the
  module configuration; checkbox "Create own page" per draw; form appended to the field or placed via `[[prizedraw]]`;
  title/name kept in sync; page moved to the trash when the draw is deleted.

## License

MIT, see [LICENSE](../LICENSE).
