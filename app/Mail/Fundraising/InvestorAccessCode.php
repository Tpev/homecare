<?php

namespace App\Mail\Fundraising;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class InvestorAccessCode extends Mailable
{
    public const MINUTES = 10;

    public function __construct(#[\SensitiveParameter] public readonly string $code) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your LoLo investor room verification code');
    }

    public function content(): Content
    {
        return new Content(text: 'investors.code', with: ['minutes' => self::MINUTES]);
    }
}
