# Changelog

## 1.16.3 (2027-01-01)

### Fixed
- New installation: the weekdays of the statistics email (field `fpd_report_days`) were missing until the next update of
  the module. Sites that were installed with an older version get them with this update.

## 1.16.2 (2026-12-31)

### Security
- Several variants of an address (e.g. `max+1@`, `max+2@`) sent at the same moment: only one entry is saved.
- Links of the managers ("Mark prize as sent", "Send the data to the partner"): the password is asked first, the names and
  cities of the winners are only shown after it. The form must then be sent within 60 minutes.
- 5 wrong passwords lock all links of this user for 15 minutes, before only the one link.

### Changed
- `isShipLinkLocked($token)` is now `isShipPasswordLocked($userId)`, `checkShipPassword()` has no parameter `$token` any more.

## 1.16.1 (2026-12-31)

### Security
- Template cache: the page behind the link of the managers ("Mark prize as sent") is not cached any more. Before, visitors
  of the normal page could get the cached copy with the names and cities of the winners. If a page with a prize draw uses
  the template cache or ProCache, clear this cache once after the update.
- Prize question, answers, additional form fields, prizes, shipping companies and partner companies are encoded in the
  forms: HTML or JavaScript in these texts is shown as text and not executed.
- Drawing, replacing and declining at the same time (double click, manager and cron job) cannot draw too many winners
  any more: one lock per prize draw.
- First and last name: no web addresses and at most 50 characters (before 128), because the names are part of the emails.
  "J.R.", "J.Smith" and "Dr. Max" are still accepted, "Dr.Max" needs a space.
- Module configuration: users with the permission `module-admin` who are not superusers could open and save it with a
  prepared request.

## 1.16.0 (2026-12-31)

### Added
- Page editor, after the draw: start, end and places of the prizes are locked. Before, a new end showed the form again
  and accepted participants who could not win any more. Texts and values of the prizes can still be corrected.
- Page editor, prize question: as soon as somebody has taken part, the type of the question, the number and order of the
  answers and the correct answers are locked. The texts can still be corrected.
- Page editor, published draw: start, end, prizes, prize question and additional form fields with an error are not
  saved, the previous value stays. A draft can still be saved step by step.
- Publishing in the page tree has the same checks as in the page editor. "Save + Publish" of a new draw creates a draft.
- Message to the participants and reason of a cancellation: with an unknown placeholder nothing is sent.
- New warnings (saved anyway): end moved into the past or start into the future while there are participants, 1000 places
  or more, answers entered twice, all answers marked as correct, correct answers separated by a comma instead of `|`,
  options of an additional form field entered twice, parts of an additional form field without an effect.
- Prize claim: hint in the summary if the house number is probably missing.

### Changed
- First and last name of the participation form have an own rule: names such as Dvořák, Şahin, Erdős, Đorđević or O’Brien
  are accepted, at least one letter is required. FrontendForms is not changed.
- Prize claim: a phone number needs at least 5 digits, a ZIP code at least one digit.
- A tracking number needs at least one digit.

## 1.15.0 (2026-12-31)

### Added
- Module configuration, more checks when saving. Values with an error are not saved, the previous value stays:
  - Number fields only accept whole numbers in their range (days up to 3650, hours up to 720, emails per batch up to 500).
    Before, "10.000" became 10, "2,5" became 2 and "abc" became empty without a message.
  - Unknown placeholders in the own terms of participation and the own text for the privacy policy, in every language.
- New warnings (saved anyway): own terms without `{organizer}` or `{end}`, own privacy text without `{newsletterrule}` while
  the newsletter checkbox is on, `{gender}` while the salutation is not asked, long pauses in a batch, email for the
  warning threshold without a threshold, page with the privacy policy not public, same user field for first and last name.

### Changed
- Emptied number fields are an error: before, this switched the automatic deletion off or sent only one email per batch.
  0 still switches a function off. The warning threshold and the storage period of the server logs may stay empty.
- An invalid sender or return address, or an emptied required field (return address, currency), no longer deletes the
  saved value.
- Reports and the email for the warning threshold are switched off when saving without a valid recipient.

## 1.14.0 (2026-12-31)

### Added
- Module configuration > Participation: "Minimum time until submission (seconds)" for the participation form, 0 to 60.
  Empty: the value of FrontendForms applies. 0: no check.

### Changed
- **After the update the participation form uses 3 seconds** instead of the value of FrontendForms, also on existing
  sites. To keep the value of FrontendForms, empty the new field.
- No minimum time any more for forms that are only one click on a personal link: confirm the participation, withdraw or
  decline, do not publish the name.

## 1.13.0 (2026-12-30)

### Added
- Terms of participation and data protection notice on the website: web and email addresses are clickable, email addresses
  are protected against spambots. Needs FrontendForms 3.4.0 or newer, with older versions the texts stay as they are. The
  PDF for data protection requests and the emails keep the normal addresses.

## 1.12.0 (2026-12-30)

### Added
- Data protection notice, sample text: sentence below the rights on how to ask for the stored data or the deletion.
  Own texts stay unchanged and can use the placeholder `{datarequestrule}`.
- Module configuration > Emails: "Link addresses in emails" makes web and email addresses in all emails of the module
  clickable. Like FrontendForms (default), always or never. Needs FrontendForms 3.3.0 or newer, older versions ignore it.
- Setup > Prize draws: menu above every page (Prize draws, Statistics, Partner companies, Data protection, Settings), like
  in FrontendNewsletter. Everybody only sees the pages they may open.

### Changed
- Comparison, prize values and PDF reports moved from the overview to the new page "Statistics". The buttons "Partner
  companies" and "Data protection requests" below the list are now in the menu.

### Fixed
- Email with the answer to a data protection request: without a data protection officer the organizer is shown without
  the heading "Data protection officer:"; without both nothing is added. The same contact in both fields counts as no
  data protection officer, as in the data protection notice.

## 1.11.0 (2026-12-30)

### Added
- Optional newsletter checkbox in the participation form with the module FrontendNewsletter (0.21.0 or newer), off by default.
- Data protection notice: placeholder `{newsletterrule}`. Own texts need it if the newsletter checkbox is shown.
- Module configuration: organizer, data protection officer and data protection authority show the value of FrontendForms
  in light grey while the field is empty.

### Changed
- German email to the partner company in the "Sie" form.
- `getLinkType()` returns `partner` on the page that sends the winner data to a partner company (own heading in the template).

### Fixed
- Participation form: the preview of a draft and an entry that could not be saved no longer show "Thank you for taking part!".
- Withdrawal: if the participation was withdrawn in the meantime (e.g. in a second tab), the message says so.
- Data protection notice: the data protection officer is left out if it is the same contact as the organizer above it.

## 1.10.0 (2026-12-29)

### Added
- Organizer, data protection officer and data protection authority: an empty field uses the value of FrontendForms
  ("Data privacy settings"); an own value always wins.

### Changed
- Requires FrontendForms 3.2.0 or newer.
- Page editor, "At a glance": day of the draw and a badge "Drawn" / "Not drawn yet" below the type of draw.
- Management page: an ended draw without participants shows "No draw" instead of the notes about the automatic draw.

## 1.9.0 (2026-12-28)

### Added
- Data protection officer in the module configuration (privacy notice and privacy email; empty: the organizer).
- Privacy email: subject and text can be edited before sending.
- Prize confirmation in two steps (summary, then confirm).
- Browser autofill in the participation and prize confirmation forms.
- Country in the prize confirmation prefilled with the shipping country.
- Optional hint for the prize question.
- Validation of postal code, city, country and tracking number.
- Checks in the page editor of a draw and when saving the module configuration.
- Technical supervision: one user gets copies of all manager emails and full access.
- Partner companies: own admin page, data transfer by email and test email.
- "Show name again" for hidden names.

### Changed
- Page editor of a draw: status bar, tabs, info icons, "More settings" and an "At a glance" column.
- Jump marks: actions and email links return to the matching card.
- "Edit" and the management link in emails only for users who may open them.
- Privacy requests: "Send by email" jumps to the preview with a highlighted note; "Open" jumps to winners or participants.
- Delete personal data: button on its own line.
- Partner companies: address is required.
- New default texts of the claim confirmation email and the partner email.
- Form rules tightened; password and partner email use the predefined FrontendForms fields.
- Access: only superusers and the role `prizedraw-admin` see all draws.
- "Draw a replacement" asks first while the winner can still confirm.

### Fixed
- Statistics email after the draw.
- Link "Prize has been sent" checks the prize again.
- Partner prize email: winner name no longer shown twice.
- "Change details" works with the slider CAPTCHA.
- Tests independent of site language, templates and real draws.

## 1.8.1 (2026-12-24)

### Changed
- Email "Prize sent" to the winner: the HTML version shows the tracking link as a plain link "Track the shipment" on its
  own line with an empty line above it instead of a button, and the tracking number in bold.
- Email to the managers after a winner has confirmed the prize: "Prize has been sent" ("Prize has been passed on") is
  a plain link on its own line with an empty line above it instead of a button.
  The text no longer says the same twice: "You can send the prize now. Then mark it as sent with the following link
  (you will be asked for your password)." (partner prizes: "Then mark it as passed on with the following link ...").
  The hint to the attached congratulation letter says why it must be deleted (personal data), once printed and the
  prize has been sent, also from the trash and the download folder.
- Winner email (prizes sent by post): the text about the confirmation is split into paragraphs (deadline, form,
  use of the data).
- Confirmation to the winner after the prize was confirmed (prizes sent by post): "please contact us immediately" and
  a new line "Once the prize has been sent, unfortunately no changes are possible any more.", followed by "Your prize will
  be sent in the next few days."
- Email to the other participants: the HTML version shows the link to the winners on its own line with an
  empty line above it.
- Emails about the cancellation of a prize draw: only one empty line after the reason (the paragraphs of the reason are
  no longer blocks with their own margins in the HTML version).
- Email "Automatic draw failed": the sentence "Please check the prize draw in the admin." was removed.
- Email to the managers after a winner has confirmed the prize: the hint to the congratulation letter is split into two
  paragraphs.
- Email "Prizes not marked as sent yet": new text explaining the link (password, choose the prizes that have been
  sent); the HTML version shows the short link "Mark prize(s) as sent" on its own line with an empty line above it.
  Subject, text and link are in the singular for one prize and in the plural for several.

## 1.8.0 (2026-12-24)

### Added
- Additional form fields per prize draw (page editor, group "Participation"): text, textarea, select and checkbox, one
  per line as `label | type | * | options`, optionally required, multi-language like the answer options of the prize
  question. They stand before the confirmation of the minimum age; the answers appear with the winners, in the winners
  CSV and in the answer to a data protection request, and the data protection notice lists them (new placeholder
  `{extraitem}`). New column `extra` (schema 50). Once the participation has started (or somebody has taken part), no
  field can be added, removed or changed any more; only labels and option texts can be corrected. README: hint to ask only for data that is really needed.
- Own page per prize draw: the new box "Page of the prize draw" in the page editor creates a page that shows the draw
  when it is saved (optional own title per language and parent page). Template and parent page are set in the module
  configuration (tab "Participation"). The page stays unpublished while the draw is a draft, is published together
  with it and is never deleted automatically.

### Changed
- Email to the managers after a winner has confirmed the prize: instead of the long link to mark the prize as sent, the
  HTML version shows a button "Prize has been sent" ("Prize has been passed on" for partner prizes) on its own line
  with space above and below; the text version keeps the link.
- Email "Prize sent" to the winner: the sentence "If something is wrong, please contact us ..." was removed from the
  sample texts, and the HTML version shows a button "Track the shipment" on its own line instead of the long tracking
  link (the text version keeps the link). The tracking number always stands as text above the button, also with an own
  text that only contains `{trackinglink}`, so that it can be entered by hand.
- Form to mark prizes as sent: the hint below the password says why the password is always asked, also when logged in.

## 1.7.0 (2026-12-23)

### Changed
- README shortened to an overview with a quick start in 5 steps and a table of contents; all details moved to
  `docs/reference.md`.

### Added
- Data protection requests (Setup > Prize draws > Data protection requests, superusers and the new permission
  `fpd-privacy`): all data of an email address in all prize draws; answer as PDF (data and data protection notice) and
  JSON, downloaded or sent to the person by email after a preview; deletion per draw depending on the status
  (anonymized, deleted, prize forfeited and drawn again, or deleted after the shipping: new column
  `erase_requested_at`, schema 49). Logged with a code instead of the address. `src/PrivacyReport.php`.

## 1.6.1 (2026-12-23)

### Changed
- Sample terms: winners can decline their prize only as long as they have not confirmed it yet (as the module works).
- Sample data protection notice: new list item `{winneritem}` (postal address and phone of the winners) and sentence
  `{shippingrule}` (with "Mark prizes as sent": shipping company, tracking number and date of shipping are stored; the
  tracking link leads to the website of the shipping company). Own texts can use the new placeholders.
- The links of the setup check open the tab and go straight to the field: collapsed fieldsets around it are opened,
  the cursor is put into it and the field is marked with an orange frame for 10 seconds, which then fades out. The
  link of a draw without a manager goes to the field "Prize draw managers" in the page editor (`#find-fpd_admin`).

## 1.6.0 (2026-12-23)

### Changed
- The module configuration is grouped on seven tabs: General, Participation, Drawing, Prizes and shipping, Emails,
  Privacy and deletion, Reports and limits (ProcessWire's WireTabs, `assets/admin/config-tabs.js`). A tab with an
  error is marked and opened, after saving the last open tab is shown again. The tabs look like a segmented control
  (grey bar, the open tab white with shadow, an icon per tab in the color of its group), always in one row: on narrow
  screens the other tabs show only their icon. `getConfigTabs()`.
- Requires FrontendForms 3.1.1 or newer.

### Added
- All congratulation letters of a draw at once: below the list of the winners a button downloads the letters of all
  confirmed prizes as ZIP file (named by place, e.g. `01-glueckwunschbrief-muster.docx`), and a second one only those of
  the prizes not marked as sent yet (`ProcessFrontendPrizeDraw::___executeLetters()`).
- Card "To do" at the top of the prize draw overview: per draw what the managers have to do (draw the winners, notify
  them, check failed winner emails, send confirmed prizes) and what they wait for (open confirmations with the next
  deadline, an automatic deletion that is blocked), each with a button to the card on the page of the draw
  (`ProcessFrontendPrizeDraw::getTodos()`).
- Setup check above the tabs of the module configuration: warnings and notes about settings that are missing or may
  cause problems (sender or return address of another domain, no manager with an email address, a draw without a
  manager, no organizer, no cron job, automatic deletion off, letter without the PHP extension zip),
  each with a link to its tab (`FrontendPrizeDraw::getSetupChecks()`, hookable).
- Module configuration **Inform the winners about the shipping** (with "Mark prizes as sent", off by default): when a
  prize sent by post is marked as sent, the winner gets an email that the prize is on its way, with the delivery
  address (own text per language, test email "Prize sent"). `sendShippedMail()`, `sendsShippingMails()`,
  `informsAboutShipping()`.
- Prizes sent by a partner company: the button on the management page is "Passed on to partner" (badge with date and
  company name), the email to the managers asks to pass on name and address to the partner, the shipping email to the
  winner says that the details have been passed on to the partner (own subject and text, `{partner}`), and no
  congratulation letter is created for them. `prizePartner()`.
- "Prize sent" link in the email about the confirmation of a prize (with "Mark prizes as sent"): every prize draw
  manager gets a personal link; the page asks for the password of the user account (no captcha, nobody is logged in)
  and then marks the prize as sent (or passed on to the partner) with the date and the name of the user. Others then
  see who has sent it. 5 wrong passwords lock the link for 15 minutes. The management page shows the name too (new
  column `shipped_by`, schema 46, 47). `getShippedUrl()`, `renderShipped()`, `src/ShipForm.php`, `Rules::shipToken()`.
- The page of the "Prize sent" link lists all confirmed prizes of the draw that are not marked yet: check the sent
  ones and enter the password once. Optional tracking number per prize (not for partner prizes): stored, shown on the
  management page and in the CSV export, and sent to the winner in the shipping email (`{tracking}`).
- Module configuration **Shipping companies** ("Name | tracking URL with {tracking}", one per line; Österreichische
  Post, GLS, DPD and DHL by default). The shipping company is chosen when a prize is marked as sent, on the page of the
  link and on the management page ("Prize sent" opens a small form with shipping company and tracking number;
  "Shipment" changes them later, a new email only with "Inform the winner again by email"). The shipping email contains
  the clickable tracking link (`{carrier}`, `{trackinglink}`), the management page links the tracking number, the CSV
  export has a column "Shipping company". Column `carrier`, schema 48. `getCarriers()`, `trackingUrl()`,
  `updatePrizeShipment()`, `Rules::parseCarriers()`, `Rules::trackingUrl()`.
- Module configuration **Reminder about prizes not sent yet** (default 3 days, 0 = off): the managers get an email with
  the open prizes and their personal link (`sendShipReminders()` in the cron job, test email "Prizes not marked as sent
  yet"). The reminder before the automatic deletion contains the link too.
- Prizes have a title (required, one line, per language), e.g. "Thermomix TM7": the emails (bold in the HTML
  version), the terms of participation, the lists of the winners, the management page, the CSV export and the year
  report use only the title. The description is optional and shown on the page of the prize draw below the title
  (`div.fpd-prize-title`, `div.fpd-prize-description`; the page with the link to confirm the prize too) and in the
  congratulation letter below the title. The update fills the title of existing prizes from the first line of their description (in every
  language); a description of only this line is emptied, so that the page does not show it twice. `getPrizes()`
  returns `title` and `ownTitle`; `Rules::prizeTitleFromDescription()`.
- Congratulation letter (Word) to the winners: when a winner confirms a prize that is sent by post, the email to the
  managers contains a letter as .docx (logo, sender, address of the winner, place and date, subject, text, closing),
  set in the module configuration (off by default, texts per language with placeholders). Download per winner
  ("Letter (Word)") and with sample data ("Sample letter (Word)") on the management page. The privacy notice mentions
  the letter when it is switched on. New `src/WordLetter.php` (without external library, needs the PHP extension zip),
  `buildLetter()` (hookable), `sendsLetters()`, `getLetterText()`, `sampleClaimWinner()`; `notifyManager()` takes
  attachments.
- The congratulation letter places the address of the winner in the address field of DIN 5008 form B, so that it can
  be read in the window of standard envelopes (DL, C5/6), with a return address line from the sender; the logo is at the
  top left, name and address of the sender at the top right next to it, email, phone and web address next to the
  address field (a table without borders with rows of exact height, so that Word and LibreOffice
  show the same layout). The prize is highlighted (box, centered, bold, larger, label "Your prize" above, its description
  below in normal size if the prize has its own title). Next to the address: the contact details of the sender
  (email, phone, web address, also a bare domain like "beispiel.at"); without an own web address, the address of the
  website (full, e.g. "https://www.beispiel.at") is added after the email address (`getLetterWebAddress()`, hookable).
  The logo is uploaded in the module configuration (PNG or JPEG up to 2 MB, `site/assets/FrontendPrizeDraw/`).

### Fixed
- The message "Your participation has already been confirmed." and the message when a prize could not be confirmed
  were not shown (FrontendForms sets the text of the alert during the validation); now they are.
- A winner who has accepted (confirmed) the prize can no longer decline it with the link of the emails: the page shows
  a note with the contact address instead of the button (the managers can still remove the winner). `acceptedPrize()`.
- Without a salutation (empty or the value "none"; also "Diverse"/"Divers" of older versions of FrontendForms) nothing is shown for `{gender}` anywhere (emails, pages, the
  congratulation letter, the CSV export): the placeholder is removed together with the space next to it ("Hello
  {gender} {lastname}" gives "Hello Doe"); these values are not stored. `Rules::salutation()`.
- Upload of the logo of the congratulation letter: the form of the module configuration is sent as multipart form data
  (ProcessModule does not set it, so the file was not sent).
- The page of a cancelled prize draw removes the placeholder {gender} of the reason too (it was shown as "{gender}").

### Security
- The success message "Thank you, … Your participation is confirmed" escapes the first name (the message is output as HTML; the name rule of FrontendForms already allows only letters and a few punctuation marks).

## 1.5.0 (2026-12-23)

### Changed
- The success message of the participation form is split into paragraphs (thanks, what to do, why).
- Two links in the emails for participants who agreed to the publication of the name: "Withdraw participation" and,
  after a short hint, "Do not publish my name" (new personal link `fpd_hidename`, `getHideNameUrl()`, page
  `renderHideName()`, hookable). Each link opens a page with only its own form; the page of the link to withdraw no
  longer shows the form for the name. Without the consent only the link to withdraw. The default text of the
  confirmation email says "you can withdraw your participation with the following link".

### Added
- The links in the emails (confirm, withdraw, name, prize, winners) have a jump mark: by default the prize draw itself, or the id set in the new setting "Jump mark of the links in the emails" (e.g. the box with the heading). New methods `getParticipantPage()` and `addLinkAnchor()`.
- `getLinkType($draw)`: which personal link of the emails opened the page (confirm, withdraw, decline, hidename, claim
  or empty), e.g. for a fitting heading in the template.

### Security
- The confirmation link of the email (double opt-in) no longer confirms by itself: it opens a page with the button
  "Confirm participation", and only the button confirms (email scanners open links, so a link alone could confirm an
  address that somebody else entered). The page says that the participation is only complete after the click on the
  button; the emails, the success message of the form, the terms and the privacy notice say so too. New
  `confirmParticipant()` (hookable), `ParticipantRepository::pendingByToken()`, form `src/ConfirmForm.php`.

## 1.4.0 (2026-12-21)

### Added
- The phone number in the form to confirm a prize is voluntary now (data minimisation); the emails show "–" without
  one. The winner emails, the terms and the notes say so; the privacy notice names the purposes of the phone number
  (questions about the delivery, shipping problems, coordinating the handover) the legal basis (consent, Art. 6 (1) (a) GDPR),
  the withdrawal and that not giving it has no influence on the claim to the prize.
- Terms: if a notification of a prize cannot be delivered, the organizer may make a further attempt at delivery (no obligation) before excluding the winner.
- The list of winners stays on the page after the deletion of the personal data: only the place and the short name
  ("Max M.") of the winners who agreed to the publication are kept with the anonymous statistics. New card "Winners on the
  page" with the button "Hide name" for a withdrawal after the deletion (`hidePublishedName($draw, $place)`, hookable).
  Terms and privacy notice: the publication stays visible as long as the page of the prize draw is online and is removed
  at the request of the winner or after a withdrawal; the storage period of the privacy notice says that the
  publication is based on the consent alone, independently of the storage of the other data.
- Privacy notice: new section "2. Recipients and technical service providers" with the list of the service providers (hosting, storage and database, email), access only as far as necessary and Art. 28 GDPR, the transport company and the partner companies, other recipients only with a legal obligation or another legal basis, and the sentence about third countries. The storage period and the rights are now sections 3 and 4.
- Privacy notice: the paragraph on the data of the winners now says explicitly that data required because of retention obligations or legal claims is excepted from the deletion after the delivery.
- Terms of participation: sentence that the draw is carried out automatically with a random generator and every
  eligible person has the same chance.
- Terms of participation and data protection notice: the same paragraph about the publication of the winners' names in
  both (the notice adds the legal basis).
- Admin, list of all participants: button "Hide name" for participants with consent to the publication who have not
  won (yet), e.g. after a withdrawal by email before the draw; if they win, the page shows "Winner (anonymous)".
- Data protection notice: new wording of the paragraph about the publication of the winners' names (how long it is
  visible, removal after a withdrawal).
- Terms of participation: new wording of the reservation to cancel, interrupt or adapt the prize draw (objective
  reason, interests of the participants, information in good time).
- Data protection notice: `{winnerrule}` now says for which purposes the phone number and the postal address of the
  winners are processed.
- Data protection notice: `{eurule}` now always says that processing outside the EU cannot be ruled out for all
  technical services and complies with Art. 44 et seq. GDPR. The checkbox "Processing within the EU" and the sentence
  "The data is processed exclusively within the EU." were removed.
- Data protection notice: new wording of the paragraph about the storage of the winners' data (deletion without delay
  after the delivery, legal claims).
- Data protection notice: new wording of the legal basis Art. 6 (1) (b) GDPR.
- Data protection notice, storage period: the deletion period now refers to the participants who were not determined
  as winners; `{logrule}` names IP addresses, date and time and the exception for security incidents; the records of
  consents also mention legitimate interests. The paragraph about the winners adds that documents kept by law are only
  stored to the extent necessary and for the period prescribed by law.
- Data protection notice: the beginning is now the section "Contact for data protection requests" with the organizer
  (name, address, email, phone from the field "Organizer"); the address for returns and questions is no longer added
  there (`{contactemail}` still works in own texts).
- Data protection notice: the list of rights now includes the right to object (Art. 21 GDPR) for processing based on
  legitimate interests.
- Data protection notice: new wording about the required data and the voluntary consent to the publication of the
  name (no disadvantages, otherwise listed as "Winner (anonymous)").
- Data protection notice: new paragraphs at the end of the storage period about the server logs (`{logrule}`) and the
  records of consents. New field "Storage period of the server logs" (days) in the privacy fieldset: with a number the
  sentence names it, otherwise it says that the logs are deleted when they are no longer needed.
- Data protection notice: the sentence about the web server now names the access data (IP address, date and time)
  and the legitimate interest (secure operation, detecting and preventing attacks and misuse).
- Automatic deletion: if only the shipping of confirmed prizes delays the deletion, the personal data of the
  participants who did not win is now deleted at the planned time; only the data of the winners waits until the
  prizes are marked as sent (before, all participants waited).
- Data protection notice, storage period: new texts. `{deletionrule}` now says that the data of the participants is
  deleted "as a rule at the latest" {deletiondays} days after the end of participation; new paragraph about the data
  of the winner (kept as long as needed for the confirmation, handling and delivery of the prize); new wording for
  unconfirmed registrations and for ending the participation.
- Prizes sent by a partner company: new field "Shipping by a partner company" (name and address) per prize. The terms
  mark the prize with "(shipping by …)" and get the new placeholder `{partnerrule}`; `{shippingliabilityrule}` is left
  out if the organizer does not ship any prize itself; `{transportrule}` of the data protection notice names the
  partner companies as recipients of name and postal address of the winner.
- Organizer per prize draw: new field "Organizer" (group "Participation") overwrites the organizer of the module
  configuration for this draw (`{organizer}` in its terms and data protection notice). The organizer of the
  configuration is now at the top of the configuration (before in the fieldset of the terms).
- Competent data protection authority: new field in the fieldset "Privacy policy" of the module configuration (one
  tab per language). It is shown at the end of the data protection notice under "Competent data protection authority:"
  (also below an own text, placeholders `{authority}` and `{authoritysection}`); empty: the section is left out.
- Prize value: new required field "Prize value" in every prize (repeater, whole amounts only, at least 1). A new
  prize without a value is not saved, and the page editor shows an error for every prize without a value. Input such
  as "12,50" or "12.5" is rejected instead of being turned into 1250 or 13. `getPrizes()` returns the key `value`.
  Existing prizes have no value yet: enter it in the page editor.
- Statistics of a prize draw: "Total value of all prizes" (e.g. 250,00 €), calculated from the prizes on every call,
  also before the first participation. A prize for several places counts once per place.
- Overview of the prize draws: new card "Prize values" with a bar chart of the total value of the prizes of every
  draw (highest first, value next to the bar), a filter for the year (year of the start of participation; current
  year by default, otherwise the last year with prize draws; "All years") and the key figures number of prize draws,
  total value and average value per prize draw. The filter updates figures and chart at once.
- Year report as PDF (overview of the prize draws, card "Prize values"): choose a year with drawn prize draws and
  download the report (A4 portrait). It lists every prize draw whose winners were drawn in that year, in the order of
  the draw, with the date of the draw, a table of the really drawn prizes (one row per drawn place; places without
  a participant are left out) with their values and the sum, and at the end the summary of the year (drawn prize
  draws, drawn prizes, total value). Created on the server without an external library (`src/PdfDocument.php`,
  `src/YearReport.php`, `src/TrueTypeFont.php`); new pages with page numbers, tables continue on the next page with
  their heading. The font Liberation Sans (`assets/fonts`, SIL Open Font License 1.1) is embedded with only the used
  characters, so titles and prizes in Central and Eastern European languages, Greek and Cyrillic are shown correctly
  (and can be copied and searched). Without the font files the standard font Helvetica is used.
- PDF report also per month: next to the year a month can be chosen ("Whole year" or January to December). The month
  report lists the prize draws whose winners were drawn in that month (the day of the draw decides), with the same
  tables and a summary of the month. The section is now called "Reports as PDF", the button "Export report as PDF".
- Reports by email (module configuration, new fieldset "Reports by email", off by default): the month report of the
  previous month on the 1st of every month from 7:00, the year report of the previous year on 1 January from 7:00, as
  PDF attachment. Recipients in a textarea, one address per line (any address, no user account needed); invalid
  entries are rejected, at least one address is required while a report is switched on. No email for a period
  without drawn prize draws. Every period is sent only once; a missed sending is caught up until the 7th of the month
  (cron job or LazyCron). Checkbox "Send a test email to the recipients when saving" (subject with "[TEST]"). The
  cron output and `runScheduledTasks()` have the new count `periodReports`.
- Warning threshold for the drawn prizes (module configuration, new fieldset, off by default): a maximum total value of
  the drawn prizes per calendar year (e.g. a tax-free limit; the amount is free, in the currency of the configuration)
  and an optional early warning (default 80 %). Counted like the year report: by the day of the draw, only the really
  drawn places. When reached, a note appears in the card "Prize values" (amber: early warning, red: reached) and below
  the summary of the year report; optionally an email to the recipients of the reports (once per year for the early
  warning and once for the threshold, checked hourly by the scheduled task). Neutral wording for every country
  ("Check possible tax or legal obligations"), no legal advice. New count `prizeLimitMails` in `runScheduledTasks()`.
- Module configuration, terms of participation: the placeholders are listed below the field as a list, each with an
  explanation (`getTermsPlaceholderInfo()`), instead of one line in the notes.
- PDF reports: the heading contains the domain of the site, e.g. "Year report prize draws on example.com" (without
  "www."; in the cron job the first host of `$config->httpHosts`). A long heading gets a smaller font.
- Module configuration, new fieldset "Date, time and currency" (for organizers outside the euro area): date format
  (19.12.2026, 19/12/2026, 12/19/2026, 2026-12-19, 19-12-2026), time format (20:00 or 8:00 PM), optional time zone
  after every time (e.g. "20:00 CET"), currency symbol or code, its position (250,00 € or $250.00) and the number
  format (1.250,00 / 1,250.00 / 1'250.00 / 1 250,00). Used in the emails, on the pages of the prize draws, in the
  page editor (date fields), on the admin pages, in the chart of the prize values and in the year report. The
  defaults are the formats used so far (19.12.2026 20:00, 250,00 €). The field "Prize value" shows the chosen
  currency in its label. On multi-language sites every language can have its own date and time format (empty:
  like the default language); the emails use the language of the participant, the date fields of the page editor
  the format of the default language.
- Cancel prize draw: button "Send a test email to ..." (as in "Message to the participants"). It sends the email
  of the cancellation with the reason entered so far and sample data for the placeholders, only to the test address
  (subject with "[TEST]"). The prize draw is not changed, the reason stays in the form, the browser only asks before
  the real cancellation.
- Terms of participation: new fields "Country of residence of the participants" and "Applicable law" (fieldset
  "Terms of participation", one tab per language) with the placeholders `{residencecountry}`, `{lawcountry}`,
  `{residencerule}` ("Persons resident in … may take part.", left out without a country) and `{lawrule}` ("Recourse to
  the courts is excluded. The law of … applies.", without a country only the first sentence).
- Sample terms: "The prize draw runs from {start} up to and including {end}{timezone}." New field "Time zone in the
  terms" (e.g. "Austrian local time", placeholder `{timezone}` in brackets, empty: none). In the terms the dates are
  written as "17.12.2026, 16:27 Uhr" (`formatTermsDateTime()`, `formatTermsEnd()`), without the abbreviation of the time
  zone.
- Sample terms: one sentence about who may take part (`{eligibilityrule}`): natural persons, with the country of
  residence and the minimum age at the time of participation, if set. `{residencerule}` and `{agerule}` stay for own
  texts.
- Data protection notice: recipients named: technical service providers (hosting, storage, sending of the emails) as
  processors, the transport company only if prizes are sent by post (`{transportrule}`), no further passing on unless
  there is a legal obligation.
- Sample terms and data protection notice: consistent wording (German: "Gewinn" instead of "Preis", "versendet",
  "Transportunternehmen", "Bestätigungs-E-Mail", "Gewinnbenachrichtigung", "zum Beispiel"; the same sentence about the
  substitute winner when a winner declines; the consent to the publication can also be withdrawn by email; the data
  protection notice speaks as "we" throughout).
- Sample terms: reservation reworded (cancel, interrupt or adapt for an important reason; the participants are informed
  about essential changes or a cancellation).
- Sample terms: liability reworded: no liability for technical faults or other circumstances beyond the control of the
  organizer; shipping by a transport company with the statutory provisions for transport damage (`{shippingliabilityrule}`,
  only if prizes are sent by post); liability for intent, gross negligence and injury to life, body or health and
  mandatory statutory provisions unaffected.
- Sample terms: new field "Shipping country" (placeholder `{shippingcountry}`, empty: the country of residence):
  "The shipping of the prize to an address in … is free of charge for the winner." Reworded: no cash payment, exchange
  or transfer of the prize to other persons; further costs of the use of the prize are borne by the winner.
- Sample terms: more precise section "Exclusion" (employees of the organizer and of the companies involved and their
  relatives in the same household; the reasons for an exclusion as a list; what happens to excluded participants and
  their prizes: reclaimed only if already handed over, within the limits of the law); new section "Liability and final
  provisions" (reservation, liability, `{lawrule}`).
- Sample terms: the section "Data protection" no longer repeats parts of the data protection notice, it only refers
  to it (`{privacyrule}`). New optional field "Page with the privacy policy" (fieldset "Privacy policy"): the
  reference links to it. `{deletionrule}` stays available for own texts.
- Privacy policy: new checkbox "Processing within the EU" (on by default) with the placeholder `{eurule}`; the sample
  text also says that the data is required for participation and that the web server processes the IP address
  (Art. 6 (1) (f) GDPR).

### Changed
- An end of participation at exactly 0:00 is shown as 23:59 of the day before in every text (terms, form, countdown,
  admin), e.g. "24.12.2026 23:59" instead of "25.12.2026 00:00" (`formatEnd()`, `Rules::displayEnd()`).
- Sample terms: the two sentences about the draw are merged into one (`{drawrule}`): the winners are drawn among all
  eligible persons who have confirmed their email address (and answered the prize question correctly, only if the draw
  has one); the winners give their postal
  address and a phone number for questions. The deadline to confirm the prize counts from the delivery of the
  notification of the prize; if it is not confirmed in time, the claim
  expires and a substitute winner is drawn; new paragraph about undeliverable notifications of a prize (substitute
  winner at random).
- Withdrawal: the sample terms only say how to end the participation (link in an email about the prize draw or
  email to the organizer); the data protection notice says the same and that the data is deleted at once, unless
  statutory retention obligations or other lawful reasons require further storage.
- Minimum age: the form no longer asks for the date of birth. Instead a required checkbox "I am at least x years old"
  (x = the minimum age of the draw) is shown, only if the draw has a minimum age. No date of birth is stored any more
  (the column stays for older entries and is still emptied by the deletion). Adapted texts: `{agerule}` ("... and
  confirm this when taking part"), the sentence about true details in the sample terms, the privacy item `{ageitem}`
  (the old name `{birthdateitem}` still works) and the description of the field "Minimum age". The winners CSV export
  has no column "Date of birth" any more; possible double entries only compare first and last name.
  Removed: `Rules::age()`, `Rules::isOldEnough()` and the validation rule `fpdMinAge`.
- German texts: "Gewinner-E-Mail" instead of "Gewinnermail", "ausgelost" instead of "gezogen".
- Module configuration: the email address for returns and questions is now required (error message and HTML
  attribute `required`).
- Confirmation email (double opt-in, default text): instead of "If you did not take part, simply ignore this email"
  it explains the link to withdraw (`{withdrawlink}`, now in the text) and the one reminder; the sentence about
  withdrawing is no longer added at the end.
- Terms of participation (sample text): "The organizer of the prize draw "{title}" is:" with the organizer in the next
  line (name, address and contact data as a block).
- Winner email: the sentence about the handover of the prize is now the placeholder `{handover}` and depends on the
  prize: "We will send your prize to you by post." for prizes that are sent, "We will contact you soon about the
  handover of your prize." for prizes without shipping (without confirmation of the prize: "We will contact you soon
  to send you your prize."). Own texts in the configuration keep their wording; add `{handover}` there if wanted.
- Email to the participants who did not win: without the text and link to withdraw the participation at the end (the
  prize draw is over); an own text can still contain `{withdrawlink}`.
- Message to the participants: only the message, without the text and link to withdraw the participation.
- Test emails of the cancellation: the sample reason no longer contains "We are very sorry, {firstname}, ..." (not a
  reason, and the placeholder stayed visible in the email to the managers).
- Emails to the managers about the drawn and the informed winners: singular and plural ("1 winner has been drawn",
  "3 winners have been drawn", "1 winner has been informed").
- Email "automatic draw failed" without participants: own paragraph "If there are no participants in the prize draw,
  nothing can be given away. The prize draw therefore ends without a draw."
- Reminder to draw the winners: "... they are drawn automatically on {fallback} (provided that the automatic draw works
  technically)."
- Email with the current numbers: "This message is only for information about the progress of the registrations for
  this prize draw." as own paragraph before the link to the management page.
- Cancellation email (default text): after the reason "All the personal data you gave us will of course be deleted
  within the next {deletiondays} days." (new placeholder `{deletiondays}`: days of the automatic deletion, 30 if it is off).
- Email after the confirmation of the prize: always "If something is wrong, please contact us by email at the following
  address: {contactemail}" (without return address: the sender address).
- Winner email (prizes with shipping): the sentence about the form to confirm the prize says why the postal address
  and phone number are needed (contact at short notice if anything is unclear) and that the data is only used for the
  prize draw and deleted afterwards.

### Fixed
- Winner email to a participant who moved up: the text after the inserted paragraph starts with a capital letter
  ("Herzlichen Glückwunsch!"); the default paragraph starts in lower case after the greeting ("Hallo Max, du hast ...").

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
