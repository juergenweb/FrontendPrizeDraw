<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/*
 * The form with which a prize draw manager marks prizes as sent (or passed on to the partner company) with the
 * personal link of the emails (fpd_shipped): all confirmed prizes of the draw that are not marked yet, each with a
 * checkbox, the shipping company (from the module configuration) and an optional tracking number. The password of the
 * user account was entered on the page before (ShipPasswordForm). Nobody is logged in.
 *
 * File name: ShipForm.php
 */

use FrontendForms\Button;
use FrontendForms\Form;
use FrontendForms\InputCheckboxMultiple;
use FrontendForms\InputHidden;
use FrontendForms\InputText;
use FrontendForms\Select;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;
use ProcessWire\User;

class ShipForm extends Form
{
    protected Page $draw;
    protected FrontendPrizeDraw $module;
    protected array $open;
    protected User $manager;
    protected array $shipped = []; // labels of the prizes marked during this request

    public static function formId(Page $draw): string
    {
        return 'fpd-ship-' . $draw->id;
    }

    /**
     * @param Page $draw the prize draw
     * @param array $open the open prizes: participant id => ['label' => ..., 'name' => ..., 'partner' => ...]
     * @param int $preselected participant id of the link (checked), 0: none
     * @param User $manager the prize draw manager of the link
     * @param FrontendPrizeDraw $module
     * @param string $action URL the form is sent to (the personal link, so the token is sent again)
     * @param string $access signed proof that the password was entered (FrontendPrizeDraw::signShipAccess())
     * @throws \Exception
     */
    public function __construct(Page $draw, array $open, int $preselected, User $manager, FrontendPrizeDraw $module, string $action, string $access)
    {
        $this->draw = $draw;
        $this->open = $open;
        $this->manager = $manager;
        $this->module = $module;
        parent::__construct(self::formId($draw));
        $this->setAttribute('action', $action);
        $this->disableCaptcha(); // the password on the page before protects the form (independent of the settings of FrontendForms)
        $this->setMinTime(0); // a password manager and a single click are fast

        $sanitizer = $this->wire('sanitizer'); // FrontendForms prints labels and options as HTML
        $winners = new InputCheckboxMultiple('winners');
        $winners->setLabel($this->_('Which prizes have been sent?'));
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

        $carriers = $module->getCarriers();
        foreach ($open as $id => $prize) {
            if ((string)$prize['partner'] !== '') {
                continue; // the partner company sends it: no tracking number of ours
            }
            if ($carriers) {
                $carrier = new Select('carrier' . $id);
                $carrier->setLabel(sprintf($this->_('Shipping company for %s'), $sanitizer->entities((string)$prize['name'])));
                foreach ($carriers as $option) {
                    $carrier->addOption($sanitizer->entities((string)$option['name']), $option['name']);
                }
                $carrier->setDefaultValue($carriers[0]['name']);
                $carrier->setRule('in', array_column($carriers, 'name')); // only the companies of the current configuration
                $this->add($carrier);
            }
            $tracking = new InputText('tracking' . $id);
            $tracking->setLabel(sprintf($this->_('Tracking number for %s (optional)'), $sanitizer->entities((string)$prize['name'])));
            // only a rough check of the characters: every shipping company has its own format (empty is allowed)
            $tracking->setRule('regex', Rules::TRACKING_PATTERN)->setCustomMessage($this->module->trackingNumberRule());
            $this->add($tracking);
        }

        $proof = new InputHidden('access'); // the password was entered on the page before
        $proof->setAttribute('value', $access);
        $this->add($proof);

        $button = new Button('submit');
        $button->setAttribute('value', $this->_('Mark as sent'));
        $this->add($button);
    }

    /**
     * Were prizes marked as sent during this request?
     * @return bool
     */
    public function isShipped(): bool
    {
        return $this->shipped !== [];
    }

    /**
     * Validate, mark the checked prizes as sent and render the form or the success message
     * @return string
     * @throws \Exception
     */
    public function render(): string
    {
        if ($this->isValid()) {
            $informed = false;
            foreach (array_map('intval', (array)$this->getValue('winners')) as $id) {
                if (!isset($this->open[$id])) {
                    continue; // not open any more (e.g. marked by somebody else in the meantime)
                }
                $own = (string)$this->open[$id]['partner'] === '';
                $tracking = $own ? trim((string)($this->getValue('tracking' . $id) ?? '')) : '';
                $carrier = $own ? (string)($this->getValue('carrier' . $id) ?? '') : '';
                if ($this->module->markPrizeShipped($this->draw, $id, true, $this->manager, $tracking, $carrier)) {
                    $this->shipped[] = (string)$this->open[$id]['label'];
                    $informed = $informed || $this->module->informsAboutShipping($this->draw, $this->open[$id]['winner']);
                }
            }
            $sanitizer = $this->wire('sanitizer');
            // the alert got its text in isValid(): set the result here
            if (!$this->shipped) {
                $this->alert->setCSSClass('alert_warningClass');
            }
            $this->alert->setText($this->shipped
                ? $sanitizer->entities($this->_('These prizes are now marked as sent:')) . '<ul><li>'
                    . implode('</li><li>', array_map(fn($label) => $sanitizer->entities($label), $this->shipped)) . '</li></ul>'
                    . ($informed ? $sanitizer->entities($this->_('The winners have been informed by email.')) : '')
                : $sanitizer->entities($this->_('The prizes could not be marked as sent. They may have been marked by somebody else in the meantime.')));
        }
        return parent::render();
    }
}
