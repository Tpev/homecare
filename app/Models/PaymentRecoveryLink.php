<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentRecoveryLink extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['token', 'token_hash', 'fingerprint', 'stripe_payment_intent_id', 'previous_default_payment_method_id'];

    protected function casts(): array
    {
        return ['token' => 'encrypted', 'amount_cents' => 'integer', 'expires_at' => 'datetime',
            'revoked_at' => 'datetime', 'consented_at' => 'datetime', 'completed_at' => 'datetime',
            'default_card_consented_at' => 'datetime', 'default_card_saved_at' => 'datetime', 'default_card_superseded_at' => 'datetime'];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(CareBooking::class, 'care_booking_id');
    }

    public function smsMessage(): BelongsTo
    {
        return $this->belongsTo(SmsMessage::class);
    }

    public function usable(): bool
    {
        return ! $this->revoked_at && ! $this->completed_at && $this->expires_at->isFuture();
    }
}
