<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class MemorySignInCode extends Mailable
{
    public function __construct(#[\SensitiveParameter] public string $code) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your Play for Memories sign-in code');
    }

    public function content(): Content
    {
        return new Content(html: 'emails.memory-sign-in', text: 'emails.memory-sign-in-text');
    }
}
