<?php

// A notification of the application that make.sh makes.

namespace App;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class LensNotice extends Notification
{
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        return (new MailMessage)->subject('The invoice of Jane')->line('dear you');
    }
}
