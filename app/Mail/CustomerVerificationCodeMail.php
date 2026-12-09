<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class CustomerVerificationCodeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $code,
        public string $purpose = 'recovery',
    ) {}

    public function build(): self
    {
        return $this->markdown('emails.customerVerificationCode')
            ->subject('Your PahatudFood password reset code');
    }
}
