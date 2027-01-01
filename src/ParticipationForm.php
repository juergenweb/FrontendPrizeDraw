<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/*
 * The participation form of a prize draw (FrontendForms)
 *
 * File name: ParticipationForm.php
 */

use FrontendForms\Button;
use FrontendForms\Email;
use FrontendForms\Form;
use FrontendForms\Gender;
use FrontendForms\InputCheckbox;
use FrontendForms\InputRadioMultiple;
use FrontendForms\InputText;
use FrontendForms\Link;
use FrontendForms\Name;
use FrontendForms\Privacy;
use FrontendForms\Select;
use FrontendForms\Surname;
use FrontendForms\Textarea;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;
use Valitron\Validator;

class ParticipationForm extends Form
{
    /** Longest first or last name (the names are part of the emails) */
    public const MAX_NAME_LENGTH = 50;

    protected Page $draw;
    protected FrontendPrizeDraw $module;
    protected bool $registered = false; // true after a valid submission was saved
    protected array $extraFields = []; // additional form fields of the draw, see FrontendPrizeDraw::getExtraFields()

    /**
     * @param Page $draw the prize draw
     * @param FrontendPrizeDraw $module
     * @throws \Exception
     */
    public function __construct(Page $draw, FrontendPrizeDraw $module)
    {
        $this->draw = $draw;
        $this->module = $module;
        parent::__construct('fpd-' . $draw->id);
        $minTime = $module->getMinTime();
        if ($minTime !== null) {
            $this->setMinTime($minTime); // own value of the module configuration, otherwise the one of FrontendForms
        }
        $this->registerRules();

        $userNames = $module->getUserNames(); // logged in: from the fields chosen in the module configuration

        // the predefined fields of FrontendForms with their labels and validators (salutation, first name, last name,
        // email, privacy policy); this module only adds what it needs on top
        if ($module->asksGender()) {
            $gender = new Gender('gender'); // salutation: select with "please select", required
            $gender->setAttribute('autocomplete', 'honorific-prefix'); // autofill of the browser
            $this->add($gender);
        }

        $firstname = new Name('firstname');
        $this->useNameRule($firstname);
        $firstname->setRule('required');
        $firstname->setRule('lengthMax', self::MAX_NAME_LENGTH);
        $firstname->setAttribute('autocomplete', 'given-name');
        if ($userNames['firstname'] !== '') {
            $firstname->setDefaultValue($userNames['firstname']);
        }
        $this->add($firstname);

        $lastname = new Surname('lastname');
        $this->useNameRule($lastname);
        $lastname->setRule('required');
        $lastname->setRule('lengthMax', self::MAX_NAME_LENGTH);
        $lastname->setAttribute('autocomplete', 'family-name');
        if ($userNames['lastname'] !== '') {
            $lastname->setDefaultValue($userNames['lastname']);
        }
        $this->add($lastname);

        $email = new Email('email');
        $email->setRule('required'); // rules email and emailDNS come with the class Email
        $email->setRule('lengthMax', 250);
        $email->setAttribute('autocomplete', 'email');
        $email->setRule('fpdNotParticipated', (int)$draw->id);
        $userEmail = $module->getUserEmail();
        if ($userEmail !== '') {
            // logged in: the email address of the user account is used and cannot be changed
            $email->setDefaultValue($userEmail);
            $email->setAttribute('readonly', 'readonly');
            $email->setNotes($this->_('The email address of your user account is used.'));
        }
        $this->add($email);

        // texts of the managers: FrontendForms prints labels and options as HTML, so they are encoded here
        $sanitizer = $this->wire('sanitizer');
        // additional form fields of the draw (before the minimum age)
        $this->extraFields = $module->getExtraFields($draw);
        foreach ($this->extraFields as $index => $field) {
            $name = 'extra' . $index;
            switch ($field['type']) {
                case 'textarea':
                    $input = new Textarea($name);
                    $input->setRule('lengthMax', 2000);
                    break;
                case 'select':
                    $input = new Select($name);
                    $input->addEmptyOption($this->_('Please select'));
                    foreach ($field['options'] as $option => $label) {
                        $input->addOption($sanitizer->entities((string)$label), (string)$option);
                    }
                    $input->setRule('in', array_map('strval', array_keys($field['options'])));
                    break;
                case 'checkbox':
                    $input = new InputCheckbox($name);
                    break;
                default:
                    $input = new InputText($name);
                    $input->setRule('lengthMax', 255);
            }
            $input->setLabel($sanitizer->entities((string)$field['label']));
            if ($field['required']) {
                $rule = $input->setRule('required');
                if ($field['type'] === 'checkbox') {
                    $rule->setCustomMessage($this->_('Please tick this box.'));
                }
            }
            $this->add($input);
        }

        $minAge = (int)$draw->getUnformatted('fpd_min_age');
        if ($minAge > 0) {
            // confirmation of the minimum age (no date of birth is asked or stored)
            $age = new InputCheckbox('age');
            $age->setLabel(sprintf($this->_('I am at least %d years old'), $minAge));
            $age->setRule('required')->setCustomMessage(sprintf($this->_('Please confirm that you are at least %d years old.'), $minAge));
            $this->add($age);
        }

        $question = trim((string)$draw->getUnformatted('fpd_question'));
        if ($question !== '') {
            if ($draw->getUnformatted('fpd_answer_free')) {
                $answer = new InputText('answer');
                $answer->setRule('lengthMax', 255);
            } else {
                $answer = new InputRadioMultiple('answer');
                $indexes = [];
                foreach (Rules::parseAnswerOptions((string)$draw->getUnformatted('fpd_answer_options')) as $index => $option) {
                    $answer->addOption($sanitizer->entities((string)$option['label']), (string)$index);
                    $indexes[] = (string)$index;
                }
                $answer->setRule('in', $indexes);
            }
            $answer->setLabel($sanitizer->entities($question));
            $hint = trim((string)$draw->getUnformatted('fpd_question_hint'));
            if (trim(html_entity_decode(strip_tags($hint, '<img>'), ENT_QUOTES, 'UTF-8'), " \t\n\r\0\x0B\u{A0}") !== '') { // not only an empty paragraph
                // optional tip of the prize draw (HTML of the editor) below the question
                $answer->setDescription('<div class="fpd-question-hint"><strong class="fpd-question-hint-label">' . $this->_('Hint:') . '</strong> '
                    . $hint . '</div>')->setPosition('afterLabel');
            }
            $answer->setRule('required')->setCustomMessage($this->_('Please answer the question.'));
            $this->add($answer);
        }

        // optional consent to the publication of the name as a winner (voluntary: no influence on the participation)
        $publish = new InputCheckbox('publish');
        $publish->setLabel($this->_('Optional: if I win, my name may be published (e.g. "Max M.")'));
        $this->add($publish);

        // optional newsletter checkbox of the module FrontendNewsletter with its own text and link (never preselected)
        $newsletter = $this->createNewsletterOptIn();
        if ($newsletter) {
            $this->add($newsletter);
        }

        // terms of participation: the page of the draw, otherwise the generated terms of the module configuration
        $link = new Link();
        $termsPage = $draw->getUnformatted('fpd_terms_page');
        if ($module->hasTermsPage($draw)) {
            $link->setPageLink($termsPage);
        } else {
            $link->setUrl($module->getTermsUrl($draw)); // without JavaScript: the terms with the GET parameter
            $link->setAttribute('data-fpd-terms', FrontendPrizeDraw::termsDialogId($draw)); // with JavaScript: the dialog
        }
        $link->setAttribute('target', '_blank');
        $terms = new InputCheckbox('terms');
        if ($module->hasTermsPage($draw)) {
            // own page with terms: only the terms
            $link->setLinkText($this->_('terms of participation'));
            $terms->setLabel(sprintf($this->_('I accept the %s'), $link->render()));
            $terms->setRule('required')->setCustomMessage($this->_('You have to accept the terms of participation.'));
        } else {
            // generated terms: the modal window shows the data protection notice of the draw after the terms
            $link->setLinkText($this->_('terms of participation and data protection notice'));
            $terms->setLabel(sprintf($this->_('I accept the %s'), $link->render()));
            $terms->setRule('required')->setCustomMessage($this->_('You have to accept the terms of participation and the data protection notice.'));
        }
        $this->add($terms);

        $privacy = new Privacy('privacy');
        // the general privacy policy of the site (the data protection notice of the draw is part of the terms above);
        // the link to the page of the privacy policy of FrontendForms stays
        $label = (string)$privacy->getLabel()->getText();
        $link = strpos($label, ' (<a');
        $privacy->setLabel($this->_('I accept the general privacy policy') . ($link !== false ? substr($label, $link) : ''));
        $this->add($privacy);

        // the CAPTCHA before the checkboxes, so that they stand together with less space between them
        // (FrontendForms always puts the privacy checkbox directly before the button: optional consent, newsletter, terms, privacy)
        $this->setCaptchaPosition('publish', 'before');
        if ($newsletter) {
            $this->compactCheckboxes($publish, $newsletter);
            $this->compactCheckboxes($newsletter, $terms);
        } else {
            $this->compactCheckboxes($publish, $terms);
        }
        $this->compactCheckboxes($terms, $privacy);

        $button = new Button('submit');
        $button->setAttribute('value', $this->_('Take part'));
        $this->add($button);

        // in paragraphs: thanks, what to do, why
        $this->setSuccessMsg(implode('<br><br>', [
            $this->_('Thank you for taking part!'),
            $this->_('We have sent you an email. Please confirm your email address with the link in it and then with the button on the page that opens.'),
            $this->_('Only then is your participation complete. Only confirmed entries take part in the draw.'),
        ]));
    }

    /**
     * The newsletter checkbox, if it is switched on and FrontendNewsletter is available
     * @return InputCheckbox|null
     */
    protected function createNewsletterOptIn(): ?InputCheckbox
    {
        if (!$this->module->hasNewsletterOptIn()) {
            return null;
        }
        try {
            return $this->module->getNewsletterModule()->getOptIn();
        } catch (\Throwable $error) {
            $this->module->logNewsletterError($error, $this->draw); // the form works without the checkbox too
            return null;
        }
    }

    /**
     * Register the participant for the newsletter if the checkbox was ticked. An error never affects the participation.
     * The prize draw does not store whether the checkbox was ticked.
     * @param array $data values of the participation
     * @return void
     */
    protected function subscribeNewsletter(array $data): void
    {
        if (!$this->getFormelementByName('newsletter')) {
            return;
        }
        try {
            $this->module->getNewsletterModule()?->subscribeOptIn($this, array_intersect_key($data, array_flip(['email', 'firstname', 'lastname', 'gender'])));
        } catch (\Throwable $error) {
            $this->module->logNewsletterError($error, $this->draw);
        }
    }

    /**
     * Less space between the consent checkboxes: the framework class of the field wrapper is exchanged
     * (UIkit uk-margin-small, Bootstrap mb-1, Bulma mb-2), both wrappers get the class fpd-checkbox.
     * @param InputCheckbox $first
     * @param InputCheckbox $second
     * @return void
     */
    protected function compactCheckboxes(InputCheckbox $first, InputCheckbox $second): void
    {
        $classes = Rules::compactCheckboxClasses((string)$first->getFieldWrapper()->getCSSClass('field_wrapperClass'));
        foreach (['first' => $first, 'second' => $second] as $key => $field) {
            $wrapper = $field->getFieldWrapper();
            if ($classes[$key]['remove'] !== '') {
                $wrapper->removeAttributeValue('class', $classes[$key]['remove']);
            }
            if ($classes[$key]['add'] !== '') {
                $wrapper->setAttribute('class', $classes[$key]['add']);
            }
            $wrapper->setAttribute('class', 'fpd-checkbox');
        }
    }

    /**
     * The rule firstAndLastname of FrontendForms only knows some letters with accents and would reject names such as
     * Dvořák, Şahin or Erdős: an own rule instead
     * @param InputText $field
     * @return void
     */
    protected function useNameRule(InputText $field): void
    {
        $field->removeRule('firstAndLastname');
        $field->setRule('fpdName');
    }

    /**
     * Validation rules of this module (Valitron)
     * @return void
     */
    protected function registerRules(): void
    {
        $module = $this->module;
        Validator::addRule(
            'fpdName',
            fn($field, $value) => trim((string)$value) === '' || Rules::isPersonName((string)$value),
            $this->_('can only contain letters, spaces, hyphens, dots and apostrophes and no web address (put a space after a dot).')
        );
        Validator::addRule(
            'fpdNotParticipated',
            fn($field, $value, array $params) => !$module->participants()->emailExists((int)($params[0] ?? 0), (string)$value),
            $this->_('or a variant of it (e.g. with +) has already been used for this prize draw.')
        );
    }

    /**
     * Was a valid entry saved during this request?
     * @return bool
     */
    public function isRegistered(): bool
    {
        return $this->registered;
    }

    /**
     * Validate, save the participant, send the confirmation email and render the form or the success message
     * @return string
     * @throws \Exception
     */
    public function render(): string
    {
        if ($this->isValid()) {
            $data = [
                'gender' => $this->module->asksGender() ? (string)($this->getValue('gender') ?? '') : '',
                'firstname' => (string)$this->getValue('firstname'),
                'lastname' => (string)$this->getValue('lastname'),
                // logged in: always the address of the account, even if the readonly field was manipulated
                'email' => $this->module->getUserEmail() ?: (string)$this->getValue('email'),
                'answer' => (string)($this->getValue('answer') ?? ''),
                'extra' => array_map(fn($index) => (string)($this->getValue('extra' . $index) ?? ''), array_keys($this->extraFields)),
                'publish' => !empty($this->getValue('publish')),
            ];
            $this->registered = $this->module->registerParticipant($this->draw, $data);
            if ($this->registered) {
                $this->subscribeNewsletter($data);
            } else {
                $this->setSuccessMsg($this->module->isDraft($this->draw)
                    ? $this->_('Preview of a draft: the entry was not saved.')
                    : $this->_('Sorry, your entry could not be saved. Please try again later.'));
                $this->getAlert()->setText($this->getSuccessMsg()); // the alert got its text in isValid()
            }
        }
        return parent::render();
    }
}
