<?php

// A mail of the application that make.sh makes.

namespace App;

use Illuminate\Mail\Mailable;

class LensMail extends Mailable
{
    public function build(): self
    {
        return $this->subject('The order of Jane')->html('dear you');
    }
}
