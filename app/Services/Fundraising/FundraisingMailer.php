<?php

namespace App\Services\Fundraising;

use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

final class FundraisingMailer
{
    public static function send(string $address, Mailable $message): void
    {
        if (! self::canDeliver(config('mail.default'))) {
            throw new RuntimeException('A delivering mail transport is required for fundraising.');
        }

        try {
            Mail::to($address)->send($message);
        } catch (Throwable) {
            // Neither queue errors nor application logs should contain the message body or recipient.
            throw new RuntimeException('Fundraising mail delivery failed.');
        }
    }

    private static function canDeliver(string $mailer): bool
    {
        $config = config("mail.mailers.{$mailer}", []);
        $transport = $config['transport'] ?? $mailer;
        if ($transport === 'log' || ($transport === 'array' && ! app()->runningUnitTests())) {
            return false;
        }

        foreach ($config['mailers'] ?? [] as $child) {
            if (! self::canDeliver($child)) {
                return false;
            }
        }

        return true;
    }
}
