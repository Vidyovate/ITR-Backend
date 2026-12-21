<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OtpMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $code, public string $purpose, public int $minutes, public string $name = '')
    {
    }

    public function envelope(): Envelope
    {
        $subject = $this->purpose === 'reset'
            ? 'TaxSaathi: password reset code ' . $this->code
            : 'TaxSaathi: your verification code ' . $this->code;

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.otp');
    }
}
