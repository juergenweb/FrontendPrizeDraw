<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/*
 * Step 2 of sending the data of winners to a partner company: recipient and data once more, a warning if the address
 * differs from the one stored for the partner company, and a required confirmation. The data of step 1 comes signed in a hidden
 * field (see FrontendPrizeDraw::signPartnerPayload()), so the password is not asked again. "Back" opens step 1.
 *
 * File name: PartnerConfirmForm.php
 */

use FrontendForms\Button;
use FrontendForms\Form;
use FrontendForms\InputCheckbox;
use FrontendForms\InputHidden;
use FrontendForms\Markup;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;
use ProcessWire\User;

class PartnerConfirmForm extends Form
{
    protected Page $draw;
    protected FrontendPrizeDraw $module;
    protected User $manager;
    protected array $ids;
    protected string $email;

    public static function formId(Page $draw): string
    {
        return 'fpd-partner-confirm-' . $draw->id;
    }

    /**
     * @param Page $draw
     * @param FrontendPrizeDraw $module
     * @param User $manager
     * @param int[] $ids chosen participant ids
     * @param string $email address of the partner entered in step 1
     * @param string $stored address stored for the partner company (may be empty)
     * @param string $partner name of the partner company
     * @param string $signed the signed data of step 1
     * @param string $action URL of the personal link (also "Back")
     * @param array $open the open prizes of the partner: participant id => ['label' => ..., 'winner' => row]
     * @throws \Exception
     */
    public function __construct(Page $draw, FrontendPrizeDraw $module, User $manager, array $ids, string $email, string $stored, string $partner, string $signed, string $action, array $open)
    {
        $this->draw = $draw;
        $this->module = $module;
        $this->manager = $manager;
        $this->ids = $ids;
        $this->email = $email;
        parent::__construct(self::formId($draw));
        $this->setAttribute('action', $action);
        $this->disableCaptcha();

        $e = fn(string $text) => $this->wire('sanitizer')->entities($text);
        $items = '';
        foreach ($ids as $id) {
            if (!isset($open[$id])) {
                continue; // passed on in the meantime
            }
            $row = $open[$id]['winner'];
            $details = [str_replace("\n", ', ', $module->formatAddress($row))];
            if (trim((string)($row['phone'] ?? '')) !== '') {
                $details[] = sprintf($this->_('Phone: %s'), trim((string)$row['phone']));
            }
            $items .= '<li><strong>' . $e((string)$open[$id]['label']) . '</strong><br>' . $e(implode(' – ', $details)) . '</li>';
        }
        $warning = '';
        if ($stored === '') {
            $warning = $this->_('No email address is stored for this partner company. Please check the address very carefully.');
        } elseif (strtolower($stored) !== strtolower($email)) {
            $warning = sprintf($this->_('Caution: this address differs from the one stored for the partner company (%s).'), $stored);
        }
        $summary = new Markup();
        $summary->setMarkup('<div class="fpd-partner-summary">'
            . '<p>' . $e($this->_('Please check before sending: personal data is sent to this address.')) . '</p>'
            . '<p><strong>' . $e($this->_('Recipient:')) . '</strong> ' . $e($email) . ' (' . $e($partner) . ')</p>'
            . ($warning !== '' ? '<p class="fpd-partner-warning"><strong>' . $e($warning) . '</strong></p>' : '')
            . '<p>' . $e($this->_('Sent are prize, name, postal address and, if given, phone number of these winners:')) . '</p>'
            . '<ul>' . $items . '</ul></div>');
        $this->add($summary);

        $payload = new InputHidden('payload');
        $payload->setAttribute('value', $signed);
        $this->add($payload);

        $checked = new InputCheckbox('checked');
        $checked->setLabel($this->_('I have checked the address. This personal data may go to this recipient.'));
        $checked->setRule('required')->setCustomMessage($this->_('Please confirm that you have checked the address.'));
        $this->add($checked);

        $button = new Button('submit');
        $button->setAttribute('value', $this->_('Send data'));
        $this->add($button);

        $back = new Markup();
        $back->setMarkup('<p class="fpd-partner-back"><a href="' . $e($action) . '">' . $e($this->_('Back')) . '</a></p>');
        $this->add($back);
    }

    /**
     * Validate, send the data to the partner and render the form or the result
     * @return string
     * @throws \Exception
     */
    public function render(): string
    {
        if ($this->isValid()) {
            $sent = $this->module->sendPartnerData($this->draw, $this->ids, $this->email, $this->manager);
            $e = fn(string $text) => $this->wire('sanitizer')->entities($text);
            if (!$sent) {
                $this->alert->setCSSClass('alert_warningClass');
            }
            $this->alert->setText($sent
                ? $e(sprintf($this->_('The data has been sent to %s. These prizes are now marked as passed on:'), $this->email)) . '<ul><li>'
                    . implode('</li><li>', array_map($e, $sent)) . '</li></ul>'
                : $e($this->_('Nothing has been sent: the prizes may have been passed on by somebody else in the meantime, or the email could not be sent.')));
        }
        return parent::render();
    }
}
