<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/*
 * The first page behind the personal link of a prize draw manager (fpd_shipped): only the password of the user account.
 * The names and places of the winners are shown after the right password (ShipForm, PartnerForm), so that a forwarded
 * email does not show them. Wrong passwords lock the page for the user account for a while. Nobody is logged in: the
 * next form carries a signed proof (see FrontendPrizeDraw::signShipAccess()).
 *
 * File name: ShipPasswordForm.php
 */

use FrontendForms\Button;
use FrontendForms\Form;
use FrontendForms\Password;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;
use ProcessWire\User;
use Valitron\Validator;

class ShipPasswordForm extends Form
{
    protected FrontendPrizeDraw $module;

    /**
     * @param Page $draw the prize draw
     * @param User $manager the prize draw manager of the link
     * @param FrontendPrizeDraw $module
     * @param string $action URL the form is sent to (the personal link)
     * @throws \Exception
     */
    public function __construct(Page $draw, User $manager, FrontendPrizeDraw $module, string $action)
    {
        $this->module = $module;
        parent::__construct('fpd-shippass-' . $draw->id);
        $this->setAttribute('action', $action);
        $this->disableCaptcha(); // the lock after wrong passwords protects the form (independent of the settings of FrontendForms)
        $this->setMinTime(0); // a password manager and a single click are fast
        $this->registerRules();

        $password = new Password('password'); // predefined field of FrontendForms
        $password->setLabel($this->_('Your password'));
        $password->setNotes(sprintf($this->_('The password of the user account "%s". For security reasons it is always asked, even if you are logged in, because the next page shows personal data of the winners.'), (string)$manager->name));
        // the existing password of the account, not a new one: without the rules and the requirements text for new
        // passwords (an older or shorter password must still work); "required" and the maximum length come with the field
        $password->removeRule('meetsPasswordConditions');
        $password->removeRule('safePassword');
        $password->removeRule('lengthMin');
        $password->showPasswordRequirements(false);
        $password->setRule('fpdShipNotLocked', (int)$manager->id);
        $password->setRule('fpdManagerPassword', (int)$manager->id);
        $password->setAttribute('autocomplete', 'current-password');
        $this->add($password);

        $button = new Button('submit');
        $button->setAttribute('value', $this->_('Continue'));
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
            fn($field, $value, array $params) => !$module->isShipPasswordLocked((int)($params[0] ?? 0)),
            $this->_('cannot be checked at the moment: too many wrong passwords. Please try again in 15 minutes.')
        );
        Validator::addRule(
            'fpdManagerPassword',
            function ($field, $value, array $params) use ($module): bool {
                $userId = (int)($params[0] ?? 0);
                if ($module->isShipPasswordLocked($userId)) {
                    return true; // only the message about the lock
                }
                return $module->checkShipPassword($userId, (string)$value);
            },
            $this->_('is not correct.')
        );
    }
}
