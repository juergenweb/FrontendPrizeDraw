<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/*
 * The form with which a participant withdraws the consent to publish the name as a winner (FrontendForms).
 * It is shown on the page of its own personal link in the emails (fpd_hidename), as the only form of the page.
 * The participant stays in the prize draw; as a winner the list shows "Winner (anonymous)".
 *
 * File name: HideNameForm.php
 */

use FrontendForms\Button;
use FrontendForms\Form;
use ProcessWire\FrontendPrizeDraw;
use ProcessWire\Page;

class HideNameForm extends Form
{
    protected Page $draw;
    protected FrontendPrizeDraw $module;
    protected array $participant;
    protected bool $hidden = false; // true after the consent was withdrawn during this request

    /**
     * @param Page $draw the prize draw
     * @param array $participant row of the participants table
     * @param FrontendPrizeDraw $module
     * @param string $action URL the form is sent to (the personal link, so the token is sent again)
     * @throws \Exception
     */
    public function __construct(Page $draw, array $participant, FrontendPrizeDraw $module, string $action)
    {
        $this->draw = $draw;
        $this->participant = $participant;
        $this->module = $module;
        parent::__construct('fpd-hidename-' . $draw->id);
        $this->setMinTime(0); // only one click on a personal link: nobody has to wait
        $this->setAttribute('action', $action);

        $button = new Button('submit');
        $button->setAttribute('value', $this->_('Do not publish my name'));
        $this->add($button);

        $this->setSuccessMsg($this->_('Your name will not be published. If you win, you are listed as "Winner (anonymous)". You still take part in the prize draw.'));
    }

    /**
     * Was the consent withdrawn during this request?
     * @return bool
     */
    public function isHidden(): bool
    {
        return $this->hidden;
    }

    /**
     * Validate, withdraw the consent and render the button or the success message
     * @return string
     * @throws \Exception
     */
    public function render(): string
    {
        if ($this->isValid()) {
            $this->module->setPublishConsent($this->draw, (int)$this->participant['id'], false);
            $this->hidden = true;
        }
        return parent::render();
    }
}
