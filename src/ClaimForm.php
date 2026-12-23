<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/*
 * The form with which a winner confirms the prize and enters the postal address and phone number (FrontendForms).
 * For a prize without shipping (course, voucher code, ...) only the phone number is asked.
 * The winner reaches it with the personal link of the winner email.
 *
 * File name: ClaimForm.php
 */

use FrontendForms\Button;
use FrontendForms\Form;
use FrontendForms\InputText;
use FrontendForms\Phone;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;

class ClaimForm extends Form
{
    protected Page $draw;
    protected FrontendPrizeDraw $module;
    protected array $winner;
    protected bool $claimed = false; // true after a valid submission was saved
    protected bool $shipping; // false: prize without shipping, no postal address

    /**
     * @param Page $draw the prize draw
     * @param array $winner row of the participants table
     * @param FrontendPrizeDraw $module
     * @param string $action URL the form is sent to (the personal link, so the token is sent again)
     * @param bool $shipping false for a prize without shipping: only the phone number is asked
     * @throws \Exception
     */
    public function __construct(Page $draw, array $winner, FrontendPrizeDraw $module, string $action, bool $shipping = true)
    {
        $this->draw = $draw;
        $this->winner = $winner;
        $this->module = $module;
        $this->shipping = $shipping;
        parent::__construct('fpd-claim-' . $draw->id);
        $this->setAttribute('action', $action);
        if ($shipping) {
            $this->addAddressFields();
        }

        $phone = new Phone('phone'); // predefined field of FrontendForms: type tel, rule noLetters
        // voluntary (data minimisation): only for questions about the handover
        $phone->setRule('lengthMax', 64);
        $phone->setNotes($shipping ? $this->_('Only for questions about the delivery of your prize.') : $this->_('Only for questions about your prize.'));
        $this->add($phone);

        $button = new Button('submit');
        $button->setAttribute('value', $this->_('Confirm prize'));
        $this->add($button);

        $this->setSuccessMsg($shipping
            ? $this->_('Thank you! Your prize is confirmed. We have sent you an email with your details and will send you the prize soon.')
            : $this->_('Thank you! Your prize is confirmed. We have sent you an email and will contact you soon about the handover of your prize.'));
    }

    /**
     * Street, postal code, city and country (prizes that are sent by post)
     * @return void
     * @throws \Exception
     */
    protected function addAddressFields(): void
    {
        $street = new InputText('street');
        $street->setLabel($this->_('Street and house number'));
        $street->setRule('required');
        $street->setRule('lengthMax', 250);
        $this->add($street);

        $zip = new InputText('zip');
        $zip->setLabel($this->_('Postal code'));
        $zip->setRule('required');
        $zip->setRule('lengthMax', 20);
        $this->add($zip);

        $city = new InputText('city');
        $city->setLabel($this->_('City'));
        $city->setRule('required');
        $city->setRule('lengthMax', 128);
        $this->add($city);

        $country = new InputText('country');
        $country->setLabel($this->_('Country'));
        $country->setRule('lengthMax', 128);
        $this->add($country);
    }

    /**
     * Was the prize confirmed during this request?
     * @return bool
     */
    public function isClaimed(): bool
    {
        return $this->claimed;
    }

    /**
     * Validate, save the address and render the form or the success message
     * @return string
     * @throws \Exception
     */
    public function render(): string
    {
        if ($this->isValid()) {
            $data = ['phone' => (string)$this->getValue('phone')];
            if ($this->shipping) {
                $data += [
                    'street' => (string)$this->getValue('street'),
                    'zip' => (string)$this->getValue('zip'),
                    'city' => (string)$this->getValue('city'),
                    'country' => (string)($this->getValue('country') ?? ''),
                ];
            }
            $this->claimed = $this->module->claimPrize($this->draw, $this->winner, $data);
            if (!$this->claimed) {
                $this->setSuccessMsg($this->_('Sorry, your prize could not be confirmed. The link may have expired.'));
                $this->alert->setText($this->getSuccessMsg()); // the alert got its text in isValid()
            }
        }
        return parent::render();
    }
}
