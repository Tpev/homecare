<?php

namespace App\Mail\Fundraising;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use InvalidArgumentException;

final class FundraisingNotice extends Mailable
{
    public const REQUEST = 'request';

    public const APPROVED = 'approved';

    public const RESERVATION = 'reservation';

    private const NOTICES = [
        self::REQUEST => [
            'subject' => 'New investor access request · LoLo Care',
            'heading' => 'An investor requested access',
            'body' => 'An investor verified their email address. Sign in to the founder dashboard to review their request and approve or decline access.',
            'action' => 'Review access requests',
            'note' => 'Investor details are available in the dashboard.',
        ],
        self::APPROVED => [
            'subject' => 'Your access to the LoLo Care investor room is approved',
            'heading' => 'Welcome to the investor room',
            'body' => 'We’ve approved your request. You can now explore the round and ask our team questions.',
            'action' => 'View the round',
            'note' => 'On a new browser, enter the email address we approved and the one-time code we send you. Please don’t forward this email or share your code.',
        ],
        self::RESERVATION => [
            'subject' => 'Investor reservation update · LoLo Care',
            'heading' => 'Reservation activity',
            'body' => 'An investor made a new reservation or changed the amount of an existing one. Sign in to the founder dashboard to see the details.',
            'action' => 'Review reservations',
            'note' => 'Reservations are non-binding. No payment has been collected.',
        ],
    ];

    public function __construct(public readonly string $kind, public readonly string $url)
    {
        if (! isset(self::NOTICES[$kind])) {
            throw new InvalidArgumentException('Unknown fundraising notice.');
        }
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: self::NOTICES[$this->kind]['subject']);
    }

    public function content(): Content
    {
        return new Content(
            view: 'investors.notice',
            text: 'investors.notice-text',
            with: ['notice' => self::NOTICES[$this->kind]],
        );
    }
}
