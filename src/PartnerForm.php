<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/*
 * Step 1 of sending the data of winners to a partner company (link in the email to the prize draw managers about a
 * confirmed prize that a partner company sends): the open prizes of this partner, the choice between transmitting the
 * data yourself (the prizes are only marked) and sending it automatically by email, the email address of the partner
 * (only for the email: from the partner company, can be changed) and the password of the manager. Nothing is sent yet: step 2
 * (PartnerConfirmForm) shows recipient and data once more.
 *
 * File name: PartnerForm.php
 */

use FrontendForms\Button;
use FrontendForms\Form;
use FrontendForms\InputCheckboxMultiple;
use FrontendForms\Email;
use FrontendForms\Password;
use FrontendForms\InputRadioMultiple;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;
use ProcessWire\User;
use Valitron\Validator;

class PartnerForm extends Form
{
    protected FrontendPrizeDraw $module;
    protected array $open;

    /**
     * @param Page $draw
     * @param array $open the open prizes of the partner: participant id => ['label' => ..., 'winner' => row]
     * @param int $preselected participant id of the link (checked)
     * @param User $manager
     * @param FrontendPrizeDraw $module
     * @param string $action URL the form is sent to (the personal link)
     * @param string $token the token of the link (for the lock after wrong passwords)
     * @param string $partner name of the partner company
     * @param string $email email address of the partner company (may be empty)
     * @throws \Exception
     */
    public function __construct(Page $draw, array $open, int $preselected, User $manager, FrontendPrizeDraw $module, string $action, string $token, string $partner, string $email)
    {
        $this->module = $module;
        $this->open = $open;
        parent::__construct('fpd-partner-' . $draw->id);
        $this->setAttribute('action', $action);
        $this->disableCaptcha(); // the password protects the form
        $this->registerRules();

        $winners = new InputCheckboxMultiple('winners');
        $winners->setLabel(sprintf($this->_('Whose data should be sent to %s?'), $partner));
        $checked = [];
        foreach ($open as $id => $prize) {
            $winners->addOption((string)$prize['label'], (string)$id);
            if ((int)$id === $preselected || count($open) === 1) {
                $checked[] = (string)$id;
            }
        }
        if ($checked) {
            // as default value: setChecked() of an option is ignored when the page has GET parameters (the link)
            $winners->setDefaultValue($checked);
        }
        $winners->alignVertical();
        $winners->setRule('required');
        $winners->setRule('subset', array_map('strval', array_keys($open))); // only the open prizes of this form
        $this->add($winners);

        $method = new InputRadioMultiple('method');
        $method->setLabel($this->_('How do you want to transmit the data?'));
        $method->addOption($this->_('I want to transmit the data myself'), 'manual');
        $method->addOption($this->_('I want to transmit the data automatically by email now'), 'email');
        $method->setDefaultValue($email !== '' ? 'email' : 'manual');
        $method->alignVertical();
        $method->setRule('required');
        $method->setRule('in', ['manual', 'email']);
        $this->add($method);

        $address = new Email('email'); // predefined field of FrontendForms (rules email and emailDNS)
        $address->setLabel(sprintf($this->_('Email address of %s'), $partner));
        $address->setDefaultValue($email);
        $address->setNotes($email !== ''
            ? $this->_('From the partner company. You can change it here.')
            : $this->_('No email address is stored for this partner company.'));
        $address->showIf(['name' => 'method', 'operator' => 'is', 'value' => 'email']);
        if ((string)$this->wire('input')->post($this->getID() . '-method') === 'email') {
            $address->setRule('required');
        } else {
            // hidden: the address is not used
            $address->removeRule('email');
            $address->removeRule('emailDNS');
        }
        $address->setRule('lengthMax', 250);
        $this->add($address);

        $password = new Password('password'); // predefined field of FrontendForms
        $password->setLabel($this->_('Your password'));
        $password->setNotes(sprintf($this->_('The password of the user account "%s". For security reasons it is always asked, even if you are logged in, because it concerns personal data.'), (string)$manager->name));
        // the existing password of the account, not a new one: without the rules and the requirements text for new
        // passwords (an older or shorter password must still work); "required" and the maximum length come with the field
        $password->removeRule('meetsPasswordConditions');
        $password->removeRule('safePassword');
        $password->removeRule('lengthMin');
        $password->showPasswordRequirements(false);
        $password->setRule('fpdShipNotLocked', $token);
        $password->setRule('fpdManagerPassword', (int)$manager->id, $token);
        $password->setAttribute('autocomplete', 'current-password');
        $this->add($password);

        $button = new Button('submit');
        $button->setAttribute('value', $this->_('Continue'));
        $this->add($button);
    }

    /**
     * Validation rules (the same as for marking prizes as sent)
     * @return void
     */
    protected function registerRules(): void
    {
        $module = $this->module;
        Validator::addRule(
            'fpdShipNotLocked',
            fn($field, $value, array $params) => !$module->isShipLinkLocked((string)($params[0] ?? '')),
            $this->_('cannot be checked at the moment: too many wrong passwords. Please try again in 15 minutes.')
        );
        Validator::addRule(
            'fpdManagerPassword',
            function ($field, $value, array $params) use ($module): bool {
                $token = (string)($params[1] ?? '');
                if ($module->isShipLinkLocked($token)) {
                    return true; // only the message about the lock
                }
                return $module->checkShipPassword((int)($params[0] ?? 0), (string)$value, $token);
            },
            $this->_('is not correct.')
        );
    }

    /**
     * Validate step 1
     * @return array|null ['ids' => int[], 'method' => 'manual'|'email', 'email' => string] if valid (the form is then not rendered), otherwise null
     * @throws \Exception
     */
    public function process(): ?array
    {
        if (!$this->isValid()) {
            return null;
        }
        $ids = array_values(array_intersect(array_map('intval', (array)$this->getValue('winners')), array_map('intval', array_keys($this->open))));
        if ((string)$this->getValue('method') === 'manual') {
            return $ids ? ['ids' => $ids, 'method' => 'manual', 'email' => ''] : null;
        }
        $email = (string)$this->wire('sanitizer')->email((string)$this->getValue('email'));
        return $ids && $email !== '' ? ['ids' => $ids, 'method' => 'email', 'email' => $email] : null;
    }
}
