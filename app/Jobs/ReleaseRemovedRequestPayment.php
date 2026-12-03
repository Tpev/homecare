<?php

namespace App\Jobs;

use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Services\Payments\BookingPaymentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

class ReleaseRemovedRequestPayment implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 60;

    public function __construct(public int $bookingId)
    {
        $this->onConnection('database');
        $this->afterCommit();
    }

    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    public function handle(BookingPaymentService $payments): void
    {
        $booking = CareBooking::find($this->bookingId);
        if (! $booking || $booking->status !== CareBooking::STATUS_CANCELLED) {
            return;
        }
        $payment = $booking->payment;
        // Captured payments and transfers remain available for explicit financial review.
        if (! $payment || $payment->amount_captured_cents || $payment->captured_at
            || $payment->stripe_transfer_id || $payment->transferred_at) {
            return;
        }
        if ($payment->status === CareBookingPayment::STATUS_DRAFT && ! $payment->stripe_payment_intent_id) {
            $payment->update(['status' => CareBookingPayment::STATUS_CANCELLED]);

            return;
        }
        if (! in_array($payment->status, ['authorized', 'authorization_required', 'reauth_required', 'failed'], true)) {
            return;
        }
        $payments->cancelForBooking($booking);
        if ($payment->fresh()->status !== CareBookingPayment::STATUS_CANCELLED) {
            throw new RuntimeException('The removed request still has a card authorization awaiting release.');
        }
    }
}
