<?php

namespace App\Services\Partners;

use App\Models\PartnerLeadCredit;
use App\Models\PartnerProfile;
use App\Models\User;
use App\Support\StaffAccess;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PartnerCreditGrantService
{
    public function grant(PartnerProfile $partner, User $actor, int $quantity, string $reason, string $requestKey): PartnerLeadCredit
    {
        $actor = $actor->fresh();
        abort_unless($actor?->isAdministrator() && StaffAccess::allowsUser($actor), 403);
        $reason = trim($reason);
        $requestKey = strtolower(trim($requestKey));
        Validator::make(compact('quantity', 'reason', 'requestKey'), [
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'reason' => ['required', 'string', 'max:1000'],
            'requestKey' => ['required', 'uuid'],
        ], ['reason.required' => 'Add a reason for this credit grant.'])->validate();

        try {
            return DB::transaction(function () use ($partner, $actor, $quantity, $reason, $requestKey): PartnerLeadCredit {
                // Use the same account lock as billing reconciliation and lead delivery.
                $partner = PartnerProfile::query()->lockForUpdate()->findOrFail($partner->id);
                $target = $partner->user;
                if ($target?->role !== 'partner' || ! StaffAccess::allowsUser($target)) {
                    throw ValidationException::withMessages(['grant' => 'Credits can only be granted to an active partner account.']);
                }
                $existing = PartnerLeadCredit::query()->where('manual_grant_key', $requestKey)->first();
                if ($existing) {
                    return $this->sameGrant($existing, $partner, $actor, $quantity, $reason);
                }

                return $partner->leadCredits()->create([
                    'source' => 'manual', 'manual_grant_key' => $requestKey,
                    'granted_at' => now(), 'granted_by_user_id' => $actor->id, 'grant_reason' => $reason,
                    'quantity' => $quantity, 'used_quantity' => 0,
                    'amount_cents' => 0, 'currency' => strtolower((string) config('partners.currency', 'usd')),
                    'partner_subscription_id' => null, 'stripe_invoice_id' => null,
                    'period_start' => null, 'period_end' => null, 'paid_at' => null,
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            // Separate partners do not share a row lock; the unique key closes that race.
            $existing = PartnerLeadCredit::query()->where('manual_grant_key', $requestKey)->first();
            if (! $existing) {
                throw $exception;
            }

            return $this->sameGrant($existing, $partner, $actor, $quantity, $reason);
        }
    }

    private function sameGrant(PartnerLeadCredit $credit, PartnerProfile $partner, User $actor, int $quantity, string $reason): PartnerLeadCredit
    {
        if ($credit->source !== 'manual' || (int) $credit->partner_profile_id !== (int) $partner->id
            || (int) $credit->granted_by_user_id !== (int) $actor->id
            || $credit->quantity !== $quantity || $credit->grant_reason !== $reason) {
            throw ValidationException::withMessages(['grant' => 'This grant request was already used with different details. Start a new grant.']);
        }

        return $credit;
    }
}
