<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/*
 * The form with which a winner confirms the prize and enters the postal address and phone number (FrontendForms).
 * For a prize without shipping (course, voucher code, ...) only the phone number is asked.
 * The winner reaches it with the personal link of the winner email. Step 1 of 2: a valid form leads to the summary
 * (ClaimConfirmForm), the prize is only confirmed there.
 *
 * File name: ClaimForm.php
 */

use FrontendForms\Button;
use FrontendForms\Form;
use FrontendForms\InputText;
use FrontendForms\Phone;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;
use Valitron\Validator;

class ClaimForm extends Form
{
    protected Page $draw;
    protected FrontendPrizeDraw $module;
    protected array $winner;
    protected bool $shipping; // false: prize without shipping, no postal address
    protected array $values; // prefilled values ("Change details" in the summary)

    /**
     * @param Page $draw the prize draw
     * @param array $winner row of the participants table
     * @param FrontendPrizeDraw $module
     * @param string $action URL the form is sent to (the personal link, so the token is sent again)
     * @param bool $shipping false for a prize without shipping: only the phone number is asked
     * @param array $values prefilled values: street, zip, city, country, phone
     * @throws \Exception
     */
    public function __construct(Page $draw, array $winner, FrontendPrizeDraw $module, string $action, bool $shipping = true, array $values = [])
    {
        $this->draw = $draw;
        $this->winner = $winner;
        $this->module = $module;
        $this->shipping = $shipping;
        $this->values = $values;
        parent::__construct('fpd-claim-' . $draw->id);
        $this->setAttribute('action', $action);
        if ($shipping) {
            $this->addAddressFields();
        }

        $phone = new Phone('phone'); // predefined field of FrontendForms: type tel, rule noLetters
        // voluntary (data minimisation): only for questions about the handover
        $phone->setRule('lengthMax', 64);
        Validator::addRule('fpdPhone', fn($field, $value) => Rules::isPhone((string)$value), $this->_('is too short: please enter the complete phone number.'));
        $phone->setRule('fpdPhone');
        $phone->setAttribute('autocomplete', 'tel');
        $phone->setNotes($shipping ? $this->_('Only for questions about the delivery of your prize.') : $this->_('Only for questions about your prize.'));
        $this->prefill($phone);
        $this->add($phone);

        $button = new Button('submit');
        $button->setAttribute('value', $this->_('Check details')); // the summary follows, nothing is saved yet
        $this->add($button);
    }

    /**
     * Prefill a field with its value of $values (back from the summary)
     * @param \FrontendForms\Inputfields $field
     * @return void
     */
    protected function prefill(\FrontendForms\Inputfields $field): void
    {
        $name = (string)$field->getAttribute('name'); // before add(): without the id of the form
        if (str_starts_with($name, $this->getID() . '-')) {
            $name = substr($name, strlen($this->getID()) + 1);
        }
        if (isset($this->values[$name])) {
            // as attribute: setDefaultValue() is ignored on POST requests (the summary was sent)
            $field->setAttribute('value', (string)$this->values[$name]);
        }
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
        $street->setAttribute('autocomplete', 'address-line1'); // autofill of the browser
        $this->prefill($street);
        $this->add($street);

        $zip = new InputText('zip');
        $zip->setLabel($this->_('Postal code'));
        $zip->setRule('required');
        // only a rough check (the country is free text): letters, digits, spaces and hyphens, 2 to 10 characters
        $zip->setRule('regex', Rules::ZIP_PATTERN)->setCustomMessage($this->_('Please enter a valid postal code.'));
        $zip->setAttribute('autocomplete', 'postal-code');
        $this->prefill($zip);
        $this->add($zip);

        $city = new InputText('city');
        $city->setLabel($this->_('City'));
        $city->setRule('required');
        $city->setRule('lengthMax', 128);
        $city->setRule('noNumbers'); // rule of FrontendForms: e.g. "4020 Linz" belongs into two fields
        $city->setAttribute('autocomplete', 'address-level2');
        $this->prefill($city);
        $this->add($city);

        $country = new InputText('country');
        $country->setLabel($this->_('Country'));
        $country->setRule('lengthMax', 128);
        $country->setRule('noNumbers'); // rule of FrontendForms: a country name has no digits
        $country->setAttribute('autocomplete', 'country-name');
        $shippingCountry = $this->module->getShippingCountry();
        if ($shippingCountry !== '') {
            $country->setDefaultValue($shippingCountry); // most winners live there, can be changed
        }
        $this->prefill($country);
        $this->add($country);
    }

    /**
     * The entered data if the form was sent and is valid (nothing is saved: the summary follows)
     * @return array|null street, zip, city, country, phone (prizes without shipping: phone only)
     * @throws \Exception
     */
    public function process(): ?array
    {
        if (!$this->isValid()) {
            return null;
        }
        $data = [];
        if ($this->shipping) {
            $data = [
                'street' => trim((string)$this->getValue('street')),
                'zip' => trim((string)$this->getValue('zip')),
                'city' => trim((string)$this->getValue('city')),
                'country' => trim((string)($this->getValue('country') ?? '')),
            ];
        }
        return $data + ['phone' => trim((string)$this->getValue('phone'))];
    }
}
