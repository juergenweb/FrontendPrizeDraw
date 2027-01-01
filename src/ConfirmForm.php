<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/*
 * The form with which a participant confirms the participation (double opt-in, FrontendForms).
 * It is shown on the page of the confirmation link of the email. The link itself changes nothing, because email
 * scanners open links: only the button confirms the participation.
 *
 * File name: ConfirmForm.php
 */

use FrontendForms\Button;
use FrontendForms\Form;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;

class ConfirmForm extends Form
{
    protected Page $draw;
    protected FrontendPrizeDraw $module;
    protected string $tokenHash;
    protected ?array $confirmed = null; // the participant after the confirmation during this request

    /**
     * @param Page $draw the prize draw
     * @param array $participant row of the participants table (not confirmed yet)
     * @param string $tokenHash hash of the token of the confirmation link
     * @param FrontendPrizeDraw $module
     * @param string $action URL the form is sent to (the confirmation link, so the token is sent again)
     * @throws \Exception
     */
    public function __construct(Page $draw, array $participant, string $tokenHash, FrontendPrizeDraw $module, string $action)
    {
        $this->draw = $draw;
        $this->module = $module;
        $this->tokenHash = $tokenHash;
        parent::__construct('fpd-confirm-' . $draw->id);
        $this->setMinTime(0); // only one click on a personal link: nobody has to wait
        $this->setAttribute('action', $action);

        $button = new Button('submit');
        $button->setAttribute('value', $this->_('Confirm participation'));
        $this->add($button);

        $this->setSuccessMsg(sprintf($this->_('Thank you, %s! Your participation is confirmed. Good luck!'),
            $this->wire('sanitizer')->entities((string)$participant['firstname']))); // the success message is output as HTML
    }

    /**
     * The participant if the participation was confirmed during this request
     * @return array|null
     */
    public function getConfirmed(): ?array
    {
        return $this->confirmed;
    }

    /**
     * Validate, confirm and render the button or the success message
     * @return string
     * @throws \Exception
     */
    public function render(): string
    {
        if ($this->isValid()) {
            $this->confirmed = $this->module->confirmParticipant($this->draw, $this->tokenHash);
            if (!$this->confirmed) {
                $this->setSuccessMsg($this->_('Your participation has already been confirmed.'));
                $this->alert->setText($this->getSuccessMsg()); // the alert got its text in isValid()
            }
        }
        return parent::render();
    }
}
