<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/*
 * Step 2 of confirming a prize: the winner sees the entered data once more and confirms that it is correct, because it
 * cannot be changed afterwards. Only then is the prize confirmed. The data of step 1 comes signed in a hidden field
 * (see FrontendPrizeDraw::signClaimPayload()). "Change details" opens step 1 again with the entered values.
 *
 * File name: ClaimConfirmForm.php
 */

use FrontendForms\Button;
use FrontendForms\Form;
use FrontendForms\InputCheckbox;
use FrontendForms\InputHidden;
use FrontendForms\Markup;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;

class ClaimConfirmForm extends Form
{
    protected Page $draw;
    protected FrontendPrizeDraw $module;
    protected array $winner;
    protected array $data;
    protected bool $claimed = false; // true after the prize was confirmed in this request

    public static function formId(Page $draw): string
    {
        return 'fpd-claim-confirm-' . $draw->id;
    }

    /**
     * @param Page $draw
     * @param array $winner row of the participants table
     * @param FrontendPrizeDraw $module
     * @param array $data entered in step 1: street, zip, city, country, phone (prizes without shipping: phone only)
     * @param string $signed the signed data of step 1
     * @param string $action URL of the personal link
     * @throws \Exception
     */
    public function __construct(Page $draw, array $winner, FrontendPrizeDraw $module, array $data, string $signed, string $action)
    {
        $this->draw = $draw;
        $this->winner = $winner;
        $this->module = $module;
        $this->data = $data;
        parent::__construct(self::formId($draw));
        $this->setAttribute('action', $action);
        // the data comes signed from step 1, which already passed the spam protection (CAPTCHA, minimum time):
        // the winner does not have to solve the CAPTCHA twice or wait before confirming
        $this->disableCaptcha();
        $this->setMinTime(0);
        $shipping = array_key_exists('street', $data);

        $e = fn(string $text) => $this->wire('sanitizer')->entities($text);
        $rows = [$this->_('Name') => trim($winner['firstname'] . ' ' . $winner['lastname'])];
        if ($shipping) {
            $rows[$this->_('Street and house number')] = (string)$data['street'];
            $rows[$this->_('Postal code and city')] = trim($data['zip'] . ' ' . $data['city']);
            $rows[$this->_('Country')] = (string)$data['country'] !== '' ? (string)$data['country'] : $this->_('not given');
        }
        $rows[$this->_('Phone')] = (string)$data['phone'] !== '' ? (string)$data['phone'] : $this->_('not given');
        $list = '';
        foreach ($rows as $label => $value) {
            $list .= '<dt>' . $e($label) . '</dt><dd>' . $e($value) . '</dd>';
        }
        $summary = new Markup();
        $summary->setMarkup('<div class="fpd-claim-summary"><p><strong>'
            . $e($this->_('Please check your details. After the confirmation they cannot be changed any more.')) . '</strong></p>'
            . '<dl>' . $list . '</dl>'
            . ($shipping && Rules::missesHouseNumber((string)$data['street'])
                ? '<p class="fpd-claim-hint"><strong>' . $e($this->_('Is the house number missing? Use "Change details" to add it.')) . '</strong></p>' : '')
            . '</div>');
        $this->add($summary);

        $payload = new InputHidden('payload');
        $payload->setAttribute('value', $signed);
        $this->add($payload);

        $correct = new InputCheckbox('correct');
        $correct->setLabel($this->_('My details are correct.'));
        $correct->setRule('required')->setCustomMessage($this->_('Please confirm that your details are correct.'));
        $this->add($correct);

        $button = new Button('submit');
        $button->setAttribute('value', $this->_('Confirm prize'));
        $this->add($button);

        // back to step 1 with the entered values (handled by FrontendPrizeDraw::renderClaim() before this form)
        $change = new Button('change');
        $change->setAttribute('value', $this->_('Change details'));
        $this->add($change);

        $this->setSuccessMsg($shipping
            ? $this->_('Thank you! Your prize is confirmed. We have sent you an email with your details and will send you the prize soon.')
            : $this->_('Thank you! Your prize is confirmed. We have sent you an email and will contact you soon about the handover of your prize.'));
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
     * Validate, confirm the prize and render the summary or the success message
     * @return string
     * @throws \Exception
     */
    public function render(): string
    {
        if ($this->isValid()) {
            $this->claimed = $this->module->claimPrize($this->draw, $this->winner, $this->data);
            if (!$this->claimed) {
                $this->setSuccessMsg($this->_('Sorry, your prize could not be confirmed. The link may have expired.'));
                $this->alert->setText($this->getSuccessMsg()); // the alert got its text in isValid()
            }
        }
        return parent::render();
    }
}
