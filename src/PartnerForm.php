<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/*
 * Step 1 of sending the data of winners to a partner company (link in the email to the prize draw managers about a
 * confirmed prize that a partner company sends): the open prizes of this partner, the choice between transmitting the
 * data yourself (the prizes are only marked) and sending it automatically by email, the email address of the partner
 * (only for the email: from the partner company, can be changed). The password of the manager was entered on the page
 * before (ShipPasswordForm). Nothing is sent yet: step 2
 * (PartnerConfirmForm) shows recipient and data once more.
 *
 * File name: PartnerForm.php
 */

use FrontendForms\Button;
use FrontendForms\Form;
use FrontendForms\InputCheckboxMultiple;
use FrontendForms\Email;
use FrontendForms\InputHidden;
use FrontendForms\InputRadioMultiple;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;
use ProcessWire\User;

class PartnerForm extends Form
{
    protected FrontendPrizeDraw $module;
    protected array $open;

    public static function formId(Page $draw): string
    {
        return 'fpd-partner-' . $draw->id;
    }

    /**
     * @param Page $draw
     * @param array $open the open prizes of the partner: participant id => ['label' => ..., 'winner' => row]
     * @param int $preselected participant id of the link (checked)
     * @param User $manager
     * @param FrontendPrizeDraw $module
     * @param string $action URL the form is sent to (the personal link)
     * @param string $access signed proof that the password was entered (FrontendPrizeDraw::signShipAccess())
     * @param string $partner name of the partner company
     * @param string $email email address of the partner company (may be empty)
     * @throws \Exception
     */
    public function __construct(Page $draw, array $open, int $preselected, User $manager, FrontendPrizeDraw $module, string $action, string $access, string $partner, string $email)
    {
        $this->module = $module;
        $this->open = $open;
        parent::__construct(self::formId($draw));
        $this->setAttribute('action', $action);
        $this->disableCaptcha(); // the password on the page before protects the form
        $this->setMinTime(0); // a password manager and a single click are fast

        $sanitizer = $this->wire('sanitizer'); // FrontendForms prints labels and options as HTML
        $winners = new InputCheckboxMultiple('winners');
        $winners->setLabel(sprintf($this->_('Whose data should be sent to %s?'), $sanitizer->entities($partner)));
        $checked = [];
        foreach ($open as $id => $prize) {
            $winners->addOption($sanitizer->entities((string)$prize['label']), (string)$id);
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
        $address->setLabel(sprintf($this->_('Email address of %s'), $sanitizer->entities($partner)));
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

        $proof = new InputHidden('access'); // the password was entered on the page before
        $proof->setAttribute('value', $access);
        $this->add($proof);

        $button = new Button('submit');
        $button->setAttribute('value', $this->_('Continue'));
        $this->add($button);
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
