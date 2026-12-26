<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/*
 * The form with which a prize draw manager marks prizes as sent (or passed on to the partner company) with the
 * personal link of the emails (fpd_shipped): all confirmed prizes of the draw that are not marked yet, each with a
 * checkbox, the shipping company (from the module configuration) and an optional tracking number. The manager confirms once with the password of the user account; there is
 * no captcha (wrong passwords lock the link for a while instead). Nobody is logged in.
 *
 * File name: ShipForm.php
 */

use FrontendForms\Button;
use FrontendForms\Form;
use FrontendForms\InputCheckboxMultiple;
use FrontendForms\Password;
use FrontendForms\InputText;
use FrontendForms\Select;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;
use ProcessWire\User;
use Valitron\Validator;

class ShipForm extends Form
{
    protected Page $draw;
    protected FrontendPrizeDraw $module;
    protected array $open;
    protected User $manager;
    protected string $token;
    protected array $shipped = []; // labels of the prizes marked during this request

    /**
     * @param Page $draw the prize draw
     * @param array $open the open prizes: participant id => ['label' => ..., 'name' => ..., 'partner' => ...]
     * @param int $preselected participant id of the link (checked), 0: none
     * @param User $manager the prize draw manager of the link
     * @param FrontendPrizeDraw $module
     * @param string $action URL the form is sent to (the personal link, so the token is sent again)
     * @param string $token the token of the link (for the lock after wrong passwords)
     * @throws \Exception
     */
    public function __construct(Page $draw, array $open, int $preselected, User $manager, FrontendPrizeDraw $module, string $action, string $token)
    {
        $this->draw = $draw;
        $this->open = $open;
        $this->manager = $manager;
        $this->module = $module;
        $this->token = $token;
        parent::__construct('fpd-ship-' . $draw->id);
        $this->setAttribute('action', $action);
        $this->disableCaptcha(); // the password protects the form (independent of the settings of FrontendForms)
        $this->registerRules();

        $winners = new InputCheckboxMultiple('winners');
        $winners->setLabel($this->_('Which prizes have been sent?'));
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

        $carriers = $module->getCarriers();
        foreach ($open as $id => $prize) {
            if ((string)$prize['partner'] !== '') {
                continue; // the partner company sends it: no tracking number of ours
            }
            if ($carriers) {
                $carrier = new Select('carrier' . $id);
                $carrier->setLabel(sprintf($this->_('Shipping company for %s'), (string)$prize['name']));
                foreach ($carriers as $option) {
                    $carrier->addOption($option['name'], $option['name']);
                }
                $carrier->setDefaultValue($carriers[0]['name']);
                $carrier->setRule('in', array_column($carriers, 'name')); // only the companies of the current configuration
                $this->add($carrier);
            }
            $tracking = new InputText('tracking' . $id);
            $tracking->setLabel(sprintf($this->_('Tracking number for %s (optional)'), (string)$prize['name']));
            // only a rough check of the characters: every shipping company has its own format (empty is allowed)
            $tracking->setRule('regex', Rules::TRACKING_PATTERN)->setCustomMessage($this->module->trackingNumberRule());
            $this->add($tracking);
        }

        $password = new Password('password'); // predefined field of FrontendForms
        $password->setLabel($this->_('Your password'));
        $password->setNotes(sprintf($this->_('The password of the user account "%s". For security reasons it is always asked, even if you are logged in, so that nobody unauthorized can mark a prize as sent.'), (string)$manager->name));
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
        $button->setAttribute('value', $this->_('Mark as sent'));
        $this->add($button);
    }

    /**
     * Validation rules of this form (Valitron)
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
