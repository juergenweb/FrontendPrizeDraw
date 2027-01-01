<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/*
 * The form with which a participant withdraws the participation (or a winner declines the prize) (FrontendForms).
 * The participant reaches it with the personal link of the emails. The link itself changes nothing
 * (email scanners open links); only the button deletes the data.
 *
 * File name: WithdrawForm.php
 */

use FrontendForms\Button;
use FrontendForms\Form;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;

class WithdrawForm extends Form
{
    protected Page $draw;
    protected FrontendPrizeDraw $module;
    protected array $participant;
    protected bool $withdrawn = false; // true after the participation was withdrawn during this request

    /**
     * @param Page $draw the prize draw
     * @param array $participant row of the participants table
     * @param FrontendPrizeDraw $module
     * @param string $action URL the form is sent to (the personal link, so the token is sent again)
     * @param bool $decline true: a winner declines the prize (other button and message)
     * @throws \Exception
     */
    public function __construct(Page $draw, array $participant, FrontendPrizeDraw $module, string $action, bool $decline = false)
    {
        $this->draw = $draw;
        $this->participant = $participant;
        $this->module = $module;
        parent::__construct('fpd-withdraw-' . $draw->id);
        $this->setMinTime(0); // only one click on a personal link: nobody has to wait
        $this->setAttribute('action', $action);

        $button = new Button('submit');
        $button->setAttribute('value', $decline ? $this->_('Decline prize') : $this->_('Withdraw participation'));
        $this->add($button);

        $this->setSuccessMsg($decline
            ? $this->_('You have declined your prize. It goes to another participant, and your data has been deleted.')
            : $this->_('Your participation has been withdrawn and your data has been deleted.'));
    }

    /**
     * Was the participation withdrawn during this request?
     * @return bool
     */
    public function isWithdrawn(): bool
    {
        return $this->withdrawn;
    }

    /**
     * Validate, withdraw and render the button or the success message
     * @return string
     * @throws \Exception
     */
    public function render(): string
    {
        if ($this->isValid()) {
            $this->withdrawn = $this->module->withdrawParticipant($this->draw, (int)$this->participant['id']);
            if (!$this->withdrawn) {
                $this->setSuccessMsg($this->_('Your participation has already been withdrawn.'));
                $this->alert->setText($this->getSuccessMsg()); // the alert got its text in isValid()
            }
        }
        return parent::render();
    }
}
