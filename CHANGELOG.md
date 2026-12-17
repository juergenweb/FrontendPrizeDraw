# Changelog

## 1.3.0 (2026-12-17)

### Added
- Privacy policy: a sample section about the prize draws for the privacy policy of the site, output with
  `renderDataPrivacy()`. It can be replaced by an own text per language in the module configuration; sentences that
  no prize draw needs (e.g. date of birth) are left out.
- The modal window with the generated terms of participation shows this data protection notice as its own section after
  the terms.
- Optional checkbox in the form: consent to publish the first name and the initial of the last name as a winner.
  Without it (or after withdrawing it with the link in the emails or by the managers) the list shows "Winner
  (anonymous)"; the participation does not depend on it. Column in the CSV export; older participants count as consenting.

### Changed
- Terms of participation (sample text): the date of the draw, the costs for the winners (shipping free, other costs
  such as travel) and the way the prizes are handed over (by post, or by email/phone for prizes without shipping);
  new placeholders `{drawdate}`, `{drawrule}`, `{costrule}`, `{deliveryrule}`.
- Only one prize for one winner: the place ("1st place", "1.", "1. prize") is no longer shown in the list of prizes,
  the list of winners and the terms of participation, only the prize itself. In templates:
  `FrontendPrizeDraw::isSinglePrize($prizes)`.
- Checkbox in the form with generated terms: "I accept the terms of participation and data protection notice" (with an
  own page for the terms it stays "I accept the terms of participation"). Shorter label of the optional checkbox for the
  publication of the name.
- Checkbox of the privacy policy of the site (FrontendForms) in the participation form: "I accept the general privacy
  policy", to tell it apart from the data protection notice of the draw.

## 1.2.0 (2026-12-17)

### Added
- Prizes without shipping (e.g. a course, a voucher code or a download): checkbox "No shipping" at the prize. The
  winner confirms the prize with a phone number for questions only, no postal address is asked or stored.
- Own texts for these prizes in the winner email, the reminders, the confirmation email, the email to the managers and
  the terms of participation; the texts for the winners can be changed in the module configuration.
- Draft: a prize draw with an unpublished page is not shown to visitors, sends no emails and is not drawn; prize draw
  managers see a preview. Once somebody has taken part, it cannot be set back to a draft (cancel it instead).
- Message to the participants: card on the management page with subject and text per language, recipients (confirmed,
  all or winners), test email and a question before sending. Sent in the language of each participant through the mail
  queue in batches, with the link to withdraw; the messages sent so far are listed.

### Changed
- Prize images in the list of prizes on the page: a smaller copy (max. 800 px wide) with width and height, so the page
  does not jump while loading.
- CSV export: phone numbers and postal codes (e.g. `+43 664 …`, `01067`) stay as they are in Excel, without an
  apostrophe, without a calculation and with the leading 0.

## 1.1.0 (2026-12-17)

### Added
- Salutation: the participation form asks for it with the `Gender` field of FrontendForms, and every email to the
  participants has the placeholder `{gender}`. It is on by default and can be switched off in the module configuration.
- Countdown to the start: before the participation begins, the page shows a countdown instead of the form and reloads
  once at the start.
- Remove a single participant in the list of participants, e.g. after a deletion request by phone or email. A winner
  whose prize has not been sent yet is replaced at once.
- Possible double entries (same first and last name, different email addresses) are marked in the list of participants.
- Warning on the management page if a page that shows the form is cached (template cache or ProCache), because cached
  forms are rejected for guests.
- "Delete anyway after" (default 30 days): if a prize is never marked as sent, the managers get a reminder every 7 days
  and the data is deleted anyway after this time.

### Changed
- "Mark prizes as sent" is now optional and off by default. Without it there is no button, no CSV column and no hint in
  the manager email, and the automatic deletion does not wait for the shipping.
- One entry per mailbox: variants of a registered address are rejected too (sub-address after `+`, Gmail dots and
  `googlemail.com`).
- The forms use the predefined fields of FrontendForms with their validators: `Name`, `Surname`, `Email` and `Privacy`,
  and `Phone` in the prize form.
- "Draw a replacement" sends the winner email to the new winner at once if the winner emails have already been sent.
- At the draw, the personal data of registrations that were never confirmed is removed. The rows stay without personal
  data for the anonymous statistics, and a confirmation link clicked after the draw says that it came too late.

## 1.0.0 (2026-12-15)

First complete version: from the participation to the shipping of the prizes.

### Participation
- Participation form (FrontendForms) with double opt-in, optional minimum age, prize question, terms of participation
  (they include the publication of the winners' names) and privacy policy; one entry per email address.
- The CAPTCHA stands before the two consent checkboxes, which have less space between them (UIkit `uk-margin-small`,
  Bootstrap `mb-1`, Bulma `mb-2`, class `fpd-checkbox`); no CSS in the template needed.
- Reminder to confirm the participation (once, after a configurable number of hours).
- Countdown, list of prizes and public list of winners; the draw can be chosen per page (field `fpd_select_draw`).
- Wrapper `div.fpd-prizedraw.fpd-prizedraw--{state}` with the id `prizedraw-{page id}-{draw id}`.
- Logged-in users: email address of the account, first and last name from the user template.
- Personal link in every email to withdraw the participation; the data is deleted at once.

### Draw and winners
- Manual or automatic draw with `random_int()`; replacement for a single place.
- Winner emails at once or in batches through a mail queue (cron job with LazyCron as fallback); optional email to the
  participants who did not win.
- Winners confirm their prize with a personal link and enter their postal address and phone number; reminders,
  deadline per draw, new winner after the deadline.
- Winners can decline their prize; the place is drawn again at once.
- Own winner email for participants who move up after the "not won" email.
- Prizes can be marked as sent; CSV export of the winners with address.

### Prize draw managers
- Optional address for returns and questions: Return-Path, Reply-To and placeholder `{contactemail}`.
- Several managers per draw; notifications when the winners are drawn and informed, when a prize is confirmed,
  declined or not confirmed in time.
- Statistics email on chosen weekdays (can be switched off per draw).
- Reminder to draw the winners, escalation to the superusers and automatic fallback draw.
- Management page and management tab in the page editor; cancellation of a draw with a reason and an email to the
  participants.
- Test emails with sample data, all or only the chosen ones (management page and page editor).
- Page editor with the fields in groups (fieldsets only in the editor, the template is not changed).
- Anonymous statistics with charts, kept after the deletion of the personal data.

### Terms of participation
- Sample terms of participation with placeholders, filled with the values of each prize draw; used when a draw has no
  page with terms. Own text and organizer in the module configuration.
- The generated terms open in a modal window of the CSS framework set in FrontendForms (UIkit, Bootstrap, Bulma,
  Pico; without framework the HTML element `dialog`), one template per framework in `templates/modal/`, own copies in
  `site/templates/FrontendPrizeDraw/modal/`; without JavaScript on the page of the draw.
- Pages with GET parameters of the module are not indexed (`X-Robots-Tag: noindex`).

### Data protection
- Deletion of the personal data manually or automatically after a number of days (default 30); waits for open prize
  confirmations and for confirmed prizes that are not marked as sent yet.
- The log contains ids only, no names or email addresses.

### Texts of the emails
- Own subject and text for every email to participants in the module configuration (one fieldset per email, one tab
  per language, the text of the module in light grey with a button to insert it); the texts of a draw come first.
- Per draw only the winner email and the "not won" email can be changed (page editor, one fieldset each); the
  confirmation email per draw is removed, its text is set in the module configuration.

### Languages
- Texts of a draw per language (LanguageSupportFields): description, prize question and answers, prizes, emails;
  every email to a participant in the language of the registration; answers of all languages counted together.

### Requirements
- ProcessWire 3.0.200+, PHP 8.1+, FrontendForms 3.1.0+, LazyCron.

### Development
- Unit and integration tests run on GitHub (PHP 8.1 to 8.5) on a fresh ProcessWire with MySQL, FrontendForms and a
  second language; `.editorconfig` and `.gitattributes` as in FrontendForms.
