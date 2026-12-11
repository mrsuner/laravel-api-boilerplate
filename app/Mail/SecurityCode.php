<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class SecurityCode extends Mailable
{
    public function __construct(public readonly string $code, public readonly string $purpose) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Confirm your account security operation');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.security-code');
    }
}
