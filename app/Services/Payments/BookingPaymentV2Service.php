<?php

namespace App\Services\Payments;

use App\Exceptions\Payments\PaymentActionRequiredException;
use App\Exceptions\Payments\PaymentException;
use App\Models\CareBooking;
use App\Models\CareBookingCorrection;
use App\Models\CareBookingPayment;
use App\Models\CareBookingPaymentAttempt;
use App\Models\CareBookingPaymentOperation;
use App\Models\CaregiverPayout;
use App\Models\CaregiverPayoutItem;
use App\Support\MarketplacePricing;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class BookingPaymentV2Service
{
    public function __construct(
        private readonly StripeClient $stripe,
        private readonly MarketplacePricing $pricing,
    ) {}

    public function capture(CareBooking $booking, CareBookingPayment $payment, ?int $reviewedCredit = null): CareBookingPayment
    {
        return $this->withLockedPayment($payment, function (CareBooking $booking, CareBookingPayment $payment) use ($reviewedCredit): CareBookingPayment {
            Oct17RecoveryPaymentGuard::assertV2PaymentAllowed($booking, $payment);
            if ($booking->id === LynVisitCredit::BOOKING) {
                if (! $reviewedCredit || $reviewedCredit !== LynVisitCredit::receipt($booking)) {
                    LynVisitCredit::requireReview($booking);
                }
                LynVisitCredit::assertVisit($booking, $payment);
                if ($payment->amount_captured_cents || $payment->captured_at) {
                    LynVisitCredit::assertLedger($payment);

                    return $payment;
                }
                LynVisitCredit::assertUnpaid($booking, $payment);
            }
            if ($payment->hasPrepaidVisitHold()) {
                PrepaidVisitPaymentGuard::assertActualVisitCompleted($booking, $payment);

                return $payment;
            }

            return $this->captureUnlocked($booking, $payment);
        });
    }

    private function captureUnlocked(CareBooking $booking, CareBookingPayment $payment): CareBookingPayment
    {
        if ($this->pricing->hasUnappliedAgreement($booking)) {
            throw new PaymentException('This visit needs its agreed pricing restored before payment. Contact LoLo support.');
        }
        $booking->loadMissing(['caregiver.caregiverProfile']);
        $oct17Recovery = Oct17RecoveryPaymentGuard::isActiveTarget($payment);
        $recoveredAuthorization = $this->isOct3RecoveryIntent($payment);
        if ($recoveredAuthorization) {
            $this->assertOct3RecoveryVisitUnchanged($booking, $payment);
        }
        $workedMinutes = (int) ($booking->worked_minutes ?: $this->estimatedMinutes($booking));
        $quote = $this->pricing->quoteForCurrentBooking($booking, $workedMinutes);
        $targetCents = (int) $quote['total_charge_cents'];
        $authorizedCents = (int) ($payment->amount_authorized_cents ?? 0);

        if ($targetCents <= 0 || $authorizedCents <= 0) {
            throw new PaymentException('The approved payment amount is invalid for this shift.');
        }

        $primaryCents = min($targetCents, $authorizedCents);
        $primaryCharge = $this->chargeOperation($payment, 'primary');
        $renewed = data_get($payment->metadata, 'authorization_purpose') === 'expired_hold';
        if ($renewed && ($authorizedCents !== $targetCents || $booking->dispute_opened_at
            || $booking->cancelled_at || ! $booking->timesheet_submitted_at || $booking->worked_minutes <= 0
            || ! in_array($booking->status, [CareBooking::STATUS_COMPLETED, CareBooking::STATUS_REVIEWED], true)
            || $booking->timeCorrections()->active()->exists())) {
            throw new PaymentException('This visit changed after payment review. Contact LoLo support before paying.');
        }

        if ($oct17Recovery && ($targetCents !== Oct17RecoveryPaymentGuard::TARGET_CHARGE_CENTS
            || $primaryCents !== Oct17RecoveryPaymentGuard::TARGET_CHARGE_CENTS
            || (int) $quote['caregiver_gross_amount_cents'] !== 31365)) {
            throw new PaymentException('The October 17 quote no longer matches the reviewed payment. Stop and reconcile the recovery.');
        }

        if ($recoveredAuthorization && ($targetCents !== 37252 || $primaryCents !== 37252
            || (int) $quote['caregiver_gross_amount_cents'] !== 32445
            || ($primaryCharge && ((int) $primaryCharge->amount_cents !== 37252
                || $primaryCharge->stripe_parent_object_id !== $payment->stripe_payment_intent_id)))) {
            throw new PaymentException('The recovered authorization no longer matches the reviewed payment. Contact LoLo support.');
        }

        if (! $primaryCharge) {
            if ($booking->id === LynVisitCredit::BOOKING) {
                LynVisitCredit::assertQuote($quote);
                $capture = app(LynVisitStripeReview::class)->unpaidHold($payment, resume: true);
                if ($capture['status'] === 'requires_capture') {
                    $capture = $this->stripe->capturePaymentIntent(
                        LynVisitCredit::INTENT, LynVisitCredit::TOTAL, $this->key($payment, 'capture-primary', LynVisitCredit::TOTAL)
                    );
                }
                // Never interpret a missing or unexpected capture as an overage to collect.
                LynVisitCredit::assertCaptured($capture);
            } elseif ($renewed) {
                $capture = $this->captureRenewedHold($payment, $primaryCents);
            } elseif ($oct17Recovery) {
                $capture = $this->captureOct17Authorization($payment);
            } elseif ($recoveredAuthorization) {
                $capture = $this->captureRecoveredAuthorization($payment, $primaryCents);
            } else {
                $capture = $this->stripe->capturePaymentIntent(
                    (string) $payment->stripe_payment_intent_id,
                    $primaryCents,
                    $this->key($payment, 'capture-primary', $primaryCents),
                );
            }
            $primaryCharge = $this->recordChargeResult($payment, $capture, 'primary', $primaryCents);
            CareBookingPaymentAttempt::query()
                ->where('stripe_payment_intent_id', $payment->stripe_payment_intent_id)
                ->update([
                    'status' => CareBookingPayment::STATUS_CAPTURED,
                    'captured_at' => now(),
                    'last_error' => null,
                ]);
        }

        $primaryCaptured = (int) $primaryCharge->amount_cents;
        if ($booking->id === LynVisitCredit::BOOKING) {
            LynVisitCredit::assertLedger($payment);
        }
        $overageCents = max(0, $targetCents - $primaryCaptured);
        $overageCharge = $this->chargeOperation($payment, 'overage');

        if ($overageCents > 0 && ! $overageCharge && $payment->stripe_overage_payment_intent_id) {
            try {
                $financials = $this->stripe->retrievePaymentIntentFinancials(
                    (string) $payment->stripe_overage_payment_intent_id,
                    $overageCents,
                );
                if ((string) ($financials['status'] ?? '') === 'succeeded') {
                    $overageCharge = $this->recordChargeResult($payment, $financials, 'overage', $overageCents);
                }
            } catch (PaymentException) {
                // The same stable idempotency key below safely resumes the charge.
            }
        }

        if ($overageCents > 0 && ! $overageCharge) {
            try {
                $overage = $this->stripe->createAndConfirmCharge(
                    $booking,
                    (string) $payment->stripe_customer_id,
                    (string) $payment->stripe_payment_method_id,
                    $overageCents,
                    (string) $payment->currency,
                    $this->stripeMetadata($payment, 'overage'),
                    $this->key($payment, 'capture-overage', $overageCents),
                );
                $overageCharge = $this->recordChargeResult($payment, $overage, 'overage', $overageCents);
            } catch (PaymentActionRequiredException $exception) {
                $payment->forceFill(array_merge($this->snapshotAttributes($booking, $quote), [
                    'status' => CareBookingPayment::STATUS_CAPTURED,
                    'amount_captured_cents' => $primaryCaptured,
                    'stripe_overage_payment_intent_id' => $exception->paymentIntentId,
                    'stripe_payment_intent_client_secret' => $exception->clientSecret,
                    'overage_pending_cents' => $overageCents,
                    'captured_at' => $payment->captured_at ?: now(),
                    'last_error' => $exception->userMessage,
                ]))->save();

                $this->finalizeFeesAndTransfers($payment->fresh());

                return $payment->fresh();
            } catch (PaymentException $exception) {
                $payment->forceFill(array_merge($this->snapshotAttributes($booking, $quote), [
                    'status' => CareBookingPayment::STATUS_CAPTURED,
                    'amount_captured_cents' => $primaryCaptured,
                    'overage_pending_cents' => $overageCents,
                    'captured_at' => $payment->captured_at ?: now(),
                    'last_error' => $exception->userMessage,
                ]))->save();

                $this->finalizeFeesAndTransfers($payment->fresh());

                return $payment->fresh();
            }
        }

        $capturedCents = (int) $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_CHARGE)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->sum('amount_cents');
        $overageCaptured = $overageCharge ? (int) $overageCharge->amount_cents : 0;

        $payment->forceFill(array_merge($this->snapshotAttributes($booking, $quote), [
            'status' => CareBookingPayment::STATUS_CAPTURED,
            'amount_captured_cents' => $capturedCents,
            'amount_overage_cents' => $overageCaptured,
            'overage_pending_cents' => max(0, $targetCents - $capturedCents),
            'stripe_overage_payment_intent_id' => $overageCharge
                ? (string) data_get($overageCharge->metadata, 'payment_intent_id')
                : $payment->stripe_overage_payment_intent_id,
            'captured_at' => $payment->captured_at ?: now(),
            'failed_at' => null,
            'last_error' => null,
        ]))->save();

        return $this->finalizeFeesAndTransfers($payment->fresh());
    }

    public function finalizeFeesAndTransfers(CareBookingPayment $payment): CareBookingPayment
    {
        return $this->withLockedPayment($payment, function (CareBooking $booking, CareBookingPayment $payment): CareBookingPayment {
            Oct17RecoveryPaymentGuard::assertV2PaymentAllowed($booking, $payment);
            if ($payment->hasPrepaidVisitHold()) {
                return $payment;
            }

            return $this->finalizeFeesAndTransfersUnlocked($payment);
        });
    }

    private function finalizeFeesAndTransfersUnlocked(CareBookingPayment $payment): CareBookingPayment
    {
        $payment->loadMissing(['booking.caregiver.caregiverProfile']);
        $booking = $payment->booking;
        if (! $booking || ! $this->usesV2($payment)) {
            return $payment;
        }
        if ($booking->id === LynVisitCredit::BOOKING) {
            if (! $payment->captured_at) {
                return $payment;
            }
            LynVisitCredit::assertVisit($booking, $payment);
            LynVisitCredit::assertLedger($payment);
        }
        if ($this->isOct3RecoveryIntent($payment)) {
            $this->assertOct3RecoveryVisitUnchanged($booking, $payment);
        }

        if (! $this->classifyStoredRefundOperations($payment)) {
            $payment->forceFill([
                'last_error' => 'Stripe refund accounting classification is not available yet.',
            ])->save();
            $this->syncPayoutRecord($payment, false);

            return $payment->fresh();
        }

        $this->refreshMissingFees($payment);
        $charges = $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_CHARGE)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->orderBy('id')
            ->get();
        if ($this->isOct3RecoveryIntent($payment) && $charges->isNotEmpty()
            && ($charges->count() !== 1 || (int) $charges->first()->amount_cents !== 37252
                || $charges->first()->stripe_parent_object_id !== $payment->stripe_payment_intent_id)) {
            throw new PaymentException('The recovered payment ledger does not match the reviewed charge. Contact LoLo support.');
        }
        $capturedCents = (int) $charges->sum('amount_cents');
        $feeCents = $this->processingFeeCents($payment);
        $feesFinalized = $charges->isNotEmpty()
            && $charges->every(fn (CareBookingPaymentOperation $charge): bool => $payment->operations()
                ->where('type', CareBookingPaymentOperation::TYPE_PROCESSING_FEE)
                ->where('parent_operation_id', $charge->id)
                ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
                ->exists());
        $quote = $this->pricing->quoteForCurrentBooking(
            $booking,
            (int) ($payment->worked_minutes ?: $this->estimatedMinutes($booking)),
            $feeCents,
        );
        if ($booking->id === LynVisitCredit::BOOKING) {
            LynVisitCredit::assertQuote($quote);
        }

        $payment->forceFill([
            'amount_captured_cents' => $capturedCents,
            'stripe_processing_fee_cents' => $feeCents,
            'caregiver_gross_amount_cents' => (int) $quote['caregiver_gross_amount_cents'],
            'caregiver_amount_cents' => (int) $quote['caregiver_amount_cents'],
            'platform_fee_cents' => (int) $quote['platform_fee_cents'],
            'platform_margin_cents' => (int) $quote['platform_margin_cents'],
            'platform_contribution_cents' => (int) $quote['platform_contribution_cents'],
            'fee_finalization_status' => $feesFinalized ? 'finalized' : 'pending',
            'fee_finalized_at' => $feesFinalized ? ($payment->fee_finalized_at ?: now()) : null,
        ])->save();

        if ($feesFinalized) {
            $grossCents = (int) $quote['caregiver_gross_amount_cents'];
            $earningKey = $this->key(
                $payment,
                'earning-'.$grossCents.'-fee-'.$feeCents,
                (int) $quote['caregiver_amount_cents'],
            );
            CareBookingPaymentOperation::query()->firstOrCreate(
                ['idempotency_key' => $earningKey],
                array_merge($this->baseOperationAttributes($payment), [
                    'type' => CareBookingPaymentOperation::TYPE_EARNING,
                    'status' => CareBookingPaymentOperation::STATUS_SUCCEEDED,
                    'amount_cents' => $grossCents,
                    'metadata' => [
                        'processing_fee_cents' => $this->pricing->caregiverProcessingFeeCents($booking, $feeCents),
                        'stripe_processing_fee_cents' => $feeCents,
                        'net_earnings_cents' => (int) $quote['caregiver_amount_cents'],
                        'policy' => $booking->caregiver_fee_policy === \App\Models\CarePricingAgreement::PLATFORM_PAYS_PROCESSING
                            ? 'platform_pays_processing'
                            : 'caregiver_gross_less_successful_charge_processing_fees',
                    ],
                    'occurred_at' => now(),
                    'processed_at' => now(),
                ]),
            );
        }

        if (! $feesFinalized || (int) $payment->overage_pending_cents > 0) {
            $this->syncPayoutRecord($payment, false);

            return $payment->fresh();
        }

        $payment = $this->transferEarnings($payment->fresh(), $charges);
        $transferCompleted = $payment->status === CareBookingPayment::STATUS_TRANSFERRED;
        $this->reconcileStoredRefundTransferReversals($payment->fresh());
        $this->refreshRefundTotals($payment->fresh());
        $this->syncPayoutRecord($payment->fresh(), $transferCompleted);

        return $payment->fresh();
    }

    public function refund(
        CareBooking $booking,
        CareBookingPayment $payment,
        ?int $amountCents,
        string $reason,
        ?int $caregiverReversalCents = null,
        ?string $operationReference = null,
    ): CareBookingPayment {
        return $this->withLockedPayment($payment, function (CareBooking $booking, CareBookingPayment $payment) use ($amountCents, $reason, $caregiverReversalCents, $operationReference): CareBookingPayment {
            Oct17RecoveryPaymentGuard::assertNormalPaymentFlowAllowed($payment);
            PrepaidVisitPaymentGuard::assertNotHeld($payment);

            return $this->refundUnlocked($booking, $payment, $amountCents, $reason, $caregiverReversalCents, $operationReference);
        });
    }

    private function refundUnlocked(
        CareBooking $booking,
        CareBookingPayment $payment,
        ?int $amountCents,
        string $reason,
        ?int $caregiverReversalCents,
        ?string $operationReference,
    ): CareBookingPayment {
        if ($booking->caregiver_pay_key && $caregiverReversalCents === null) {
            // A family refund alone does not revoke the caregiver's earned compensation.
            $caregiverReversalCents = 0;
        }
        $remaining = max(0, (int) $payment->amount_captured_cents - (int) $payment->amount_refunded_cents);
        $requestedCents = $amountCents === null ? $remaining : min(max(0, $amountCents), $remaining);
        if ($requestedCents <= 0) {
            return $payment;
        }

        $targetRefundTotal = (int) $payment->amount_refunded_cents + $requestedCents;
        $left = $requestedCents;
        $caregiverReversalLeft = $caregiverReversalCents === null
            ? null
            : max(0, $caregiverReversalCents);
        $charges = $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_CHARGE)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->orderBy('id')
            ->get();

        foreach ($charges as $charge) {
            if ($left <= 0) {
                break;
            }

            $alreadyRefunded = (int) $payment->operations()
                ->where('type', CareBookingPaymentOperation::TYPE_REFUND)
                ->where('parent_operation_id', $charge->id)
                ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
                ->sum('amount_cents');
            $chargeRemaining = max(0, (int) $charge->amount_cents - $alreadyRefunded);
            $part = min($left, $chargeRemaining);
            if ($part <= 0) {
                continue;
            }

            $reasonKey = $operationReference ?: 'refund-'.$targetRefundTotal;
            $plannedCaregiverReversal = null;
            if ($caregiverReversalLeft !== null) {
                $plannedCaregiverReversal = $part === $left
                    ? $caregiverReversalLeft
                    : min(
                        $caregiverReversalLeft,
                        (int) round($caregiverReversalCents * ($part / max(1, $requestedCents))),
                    );
            }
            $key = $this->key($payment, $reasonKey.'-'.$charge->id, $part);
            $operation = $this->pendingOperation(
                $payment,
                CareBookingPaymentOperation::TYPE_REFUND,
                $part,
                $key,
                $charge,
                [
                    'reason' => $reason,
                    'adjustment_reference' => $operationReference,
                    'classification' => 'customer_refund',
                    'caregiver_reversal_cents' => $plannedCaregiverReversal,
                    'reversal_policy' => $plannedCaregiverReversal === null ? 'proportional' : 'exact',
                ],
            );
            if ($operation->status !== CareBookingPaymentOperation::STATUS_SUCCEEDED) {
                $refund = $this->stripe->createRefundForCharge(
                    (string) $charge->stripe_object_id,
                    $part,
                    $reason,
                    $this->stripeMetadata($payment, 'refund'),
                    $key,
                );
                $operation->forceFill([
                    'status' => (string) ($refund['status'] ?? '') === 'succeeded'
                        ? CareBookingPaymentOperation::STATUS_SUCCEEDED
                        : CareBookingPaymentOperation::STATUS_PENDING,
                    'stripe_object_id' => (string) ($refund['id'] ?? ''),
                    'processed_at' => (string) ($refund['status'] ?? '') === 'succeeded' ? now() : null,
                    'last_error' => null,
                ])->save();
            }

            if ($operation->fresh()->status === CareBookingPaymentOperation::STATUS_SUCCEEDED) {
                // The family refund is already final at this point. Persist that fact before
                // attempting the independently retryable caregiver transfer reversal.
                $this->refreshRefundTotals($payment->fresh());
                $actualReversal = $this->reverseTransferForCharge(
                    $payment,
                    $charge,
                    $part,
                    $reasonKey,
                    $plannedCaregiverReversal,
                );
                if ($caregiverReversalLeft !== null) {
                    $caregiverReversalLeft = max(0, $caregiverReversalLeft - $actualReversal);
                }
                $left -= $part;
            }
        }

        $feeCents = $this->processingFeeCents($payment);
        $quote = $this->pricing->quoteForCurrentBooking(
            $booking,
            (int) ($booking->worked_minutes ?: $payment->worked_minutes ?: $this->estimatedMinutes($booking)),
            $feeCents,
        );
        $payment->forceFill(array_merge($this->snapshotAttributes($booking, $quote), [
            'stripe_processing_fee_cents' => $feeCents,
            'caregiver_amount_cents' => (int) $quote['caregiver_amount_cents'],
        ]))->save();
        $this->refreshRefundTotals($payment->fresh());
        $this->syncPayoutRecord($payment->fresh(), $payment->fresh()->status === CareBookingPayment::STATUS_TRANSFERRED);

        return $payment->fresh();
    }

    public function chargeAdjustment(
        CareBooking $booking,
        CareBookingPayment $payment,
        int $amountCents,
        string $adjustmentReference,
    ): CareBookingPayment {
        return $this->withLockedPayment($payment, function (CareBooking $booking, CareBookingPayment $payment) use ($amountCents, $adjustmentReference): CareBookingPayment {
            Oct17RecoveryPaymentGuard::assertNormalPaymentFlowAllowed($payment);
            PrepaidVisitPaymentGuard::assertNotHeld($payment);

            LynVisitCredit::requireReview($booking);

            return $this->chargeAdjustmentUnlocked($booking, $payment, $amountCents, $adjustmentReference);
        });
    }

    /** Record one explicitly authorized prepaid adjustment. Never calls Stripe or releases funds. */
    public function recordHeldVisitAdjustment(CareBookingPayment $payment, CareBookingCorrection $receipt, array $result): CareBookingPayment
    {
        return $this->withLockedPayment($payment, function (CareBooking $booking, CareBookingPayment $payment) use ($receipt, $result): CareBookingPayment {
            $receipt = $receipt->fresh();
            if (! $payment->hasPrepaidVisitHold() || ! $this->usesV2($payment)
                || (int) data_get($payment->metadata, 'prepaid_visit_recovery.adjustment_correction_id') !== $receipt->id
                || (int) $receipt->care_booking_id !== $booking->id
                || $receipt->action !== CareBookingCorrection::ACTION_ADJUST_PREPAID
                || $receipt->status !== CareBookingCorrection::STATUS_PROCESSING
                || (string) ($result['status'] ?? '') !== 'succeeded'
                || (int) ($result['amount_received'] ?? 0) !== (int) $receipt->payment_delta_cents
                || data_get($receipt->provider_payload, 'charge.id') !== ($result['id'] ?? null)
                || (int) $receipt->payment_delta_cents <= 0
                || empty($result['id']) || empty($result['latest_charge_id'])) {
                throw new PaymentException('The held charge does not match its authorized correction receipt.');
            }
            $existing = CareBookingPaymentOperation::query()->where('type', CareBookingPaymentOperation::TYPE_CHARGE)
                ->where('stripe_object_id', $result['latest_charge_id'])->first();
            if ($existing && ((int) $existing->care_booking_payment_id !== $payment->id
                || (int) $existing->amount_cents !== (int) $receipt->payment_delta_cents
                || $existing->stripe_parent_object_id !== $result['id']
                || data_get($existing->metadata, 'kind') !== 'prepaid-adjustment-'.$receipt->id)) {
                throw new PaymentException('This Stripe charge already belongs to another ledger entry.');
            }
            $fee = CareBookingPaymentOperation::query()->where('type', CareBookingPaymentOperation::TYPE_PROCESSING_FEE)
                ->where('stripe_object_id', $result['balance_transaction_id'] ?? '')->first();
            if ($fee && ((int) $fee->care_booking_payment_id !== $payment->id
                || $fee->stripe_parent_object_id !== $result['latest_charge_id'])) {
                throw new PaymentException('This processing fee belongs to another charge.');
            }
            $quote = $this->pricing->quoteForCurrentBooking($booking, (int) $booking->worked_minutes);
            if ((int) $quote['total_charge_cents'] !== (int) $receipt->target_charge_cents) {
                throw new PaymentException('The approved price changed. Keep the payment held for review.');
            }

            $charge = $this->recordChargeResult($payment, $result, 'prepaid-adjustment-'.$receipt->id, (int) $receipt->payment_delta_cents);
            $charges = $payment->operations()->where('type', CareBookingPaymentOperation::TYPE_CHARGE)
                ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)->get();
            $feeCents = $this->processingFeeCents($payment);
            $feesFinalized = $charges->every(fn ($entry): bool => $payment->operations()
                ->where('type', CareBookingPaymentOperation::TYPE_PROCESSING_FEE)
                ->where('parent_operation_id', $entry->id)->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)->exists());
            $quote = $this->pricing->quoteForCurrentBooking($booking, (int) $booking->worked_minutes, $feeCents);
            $payment->forceFill(array_merge($this->snapshotAttributes($booking, $quote), [
                'status' => CareBookingPayment::STATUS_CAPTURED,
                'amount_captured_cents' => (int) $charges->sum('amount_cents'),
                'amount_overage_cents' => (int) $charge->amount_cents,
                'overage_pending_cents' => 0,
                'stripe_overage_payment_intent_id' => $result['id'],
                'stripe_overage_charge_id' => $charge->stripe_object_id,
                'stripe_processing_fee_cents' => $feeCents,
                'caregiver_amount_cents' => (int) $quote['caregiver_amount_cents'],
                'fee_finalization_status' => $feesFinalized ? 'finalized' : 'pending',
                'fee_finalized_at' => $feesFinalized ? now() : null,
                'last_error' => null,
            ]))->save();
            if ($feesFinalized) {
                $gross = (int) $quote['caregiver_gross_amount_cents'];
                $payment->operations()->firstOrCreate([
                    'idempotency_key' => $this->key($payment, 'earning-'.$gross.'-fee-'.$feeCents, (int) $quote['caregiver_amount_cents']),
                ], array_merge($this->baseOperationAttributes($payment), [
                    'type' => CareBookingPaymentOperation::TYPE_EARNING,
                    'status' => CareBookingPaymentOperation::STATUS_SUCCEEDED,
                    'amount_cents' => $gross,
                    'metadata' => [
                        'processing_fee_cents' => (int) $quote['caregiver_processing_fee_cents'],
                        'stripe_processing_fee_cents' => $feeCents,
                        'net_earnings_cents' => (int) $quote['caregiver_amount_cents'],
                        'care_booking_correction_id' => $receipt->id,
                    ],
                    'occurred_at' => now(), 'processed_at' => now(),
                ]));
            }
            $this->syncPayoutRecord($payment->fresh(), false);

            return $payment->fresh();
        });
    }

    private function chargeAdjustmentUnlocked(
        CareBooking $booking,
        CareBookingPayment $payment,
        int $amountCents,
        string $adjustmentReference,
    ): CareBookingPayment {
        if ($amountCents <= 0) {
            return $payment;
        }

        $key = $this->key($payment, 'charge-adjustment-'.$adjustmentReference, $amountCents);
        try {
            $result = $this->stripe->createAndConfirmCharge(
                $booking,
                (string) $payment->stripe_customer_id,
                (string) $payment->stripe_payment_method_id,
                $amountCents,
                (string) $payment->currency,
                array_merge($this->stripeMetadata($payment, 'charge_adjustment'), [
                    'adjustment_reference' => $adjustmentReference,
                ]),
                $key,
            );
        } catch (PaymentActionRequiredException $exception) {
            $payment->forceFill([
                'status' => CareBookingPayment::STATUS_CAPTURED,
                'stripe_overage_payment_intent_id' => $exception->paymentIntentId,
                'stripe_payment_intent_client_secret' => $exception->clientSecret,
                'overage_pending_cents' => $amountCents,
                'last_error' => $exception->userMessage,
            ])->save();

            throw $exception;
        }
        $charge = $this->recordChargeResult(
            $payment,
            $result,
            'adjustment-'.$adjustmentReference,
            $amountCents,
        );
        $workedMinutes = (int) ($booking->worked_minutes ?: $payment->worked_minutes ?: $this->estimatedMinutes($booking));
        $quote = $this->pricing->quoteForCurrentBooking($booking, $workedMinutes);
        $payment->forceFill(array_merge($this->snapshotAttributes($booking, $quote), [
            'status' => CareBookingPayment::STATUS_CAPTURED,
            'stripe_overage_payment_intent_id' => (string) data_get($charge->metadata, 'payment_intent_id'),
            'stripe_overage_charge_id' => (string) $charge->stripe_object_id,
            'amount_overage_cents' => (int) $payment->amount_overage_cents + (int) $charge->amount_cents,
            'overage_pending_cents' => 0,
            'last_error' => null,
        ]))->save();

        return $this->finalizeFeesAndTransfers($payment->fresh());
    }

    public function recordSucceededPaymentIntent(CareBookingPayment $payment, array $object): CareBookingPayment
    {
        return $this->withLockedPayment($payment, function (CareBooking $booking, CareBookingPayment $payment) use ($object): CareBookingPayment {
            Oct17RecoveryPaymentGuard::assertV2PaymentAllowed($booking, $payment);
            // The operator reconciles this reserved charge explicitly. A webhook arriving before
            // its local charge receipt must not mistake the adjustment for the original payment.
            if ($payment->hasPrepaidVisitHold() && data_get($payment->metadata, 'prepaid_visit_recovery.adjustment_correction_id')) {
                return $payment;
            }

            return $this->recordSucceededPaymentIntentUnlocked($payment, $object);
        });
    }

    private function recordSucceededPaymentIntentUnlocked(CareBookingPayment $payment, array $object): CareBookingPayment
    {
        if (! $this->usesV2($payment) || (string) ($object['status'] ?? '') !== 'succeeded') {
            return $payment;
        }

        $kind = (string) ($object['id'] ?? '') === (string) $payment->stripe_overage_payment_intent_id
            ? 'overage'
            : 'primary';
        $fallback = $kind === 'overage'
            ? (int) $payment->overage_pending_cents
            : min((int) $payment->amount_authorized_cents, (int) ($object['amount_received'] ?? 0));
        $financials = $object;
        if (! isset($financials['latest_charge_id'])) {
            $financials = $this->stripe->retrievePaymentIntentFinancials(
                (string) $object['id'],
                max(0, $fallback),
            );
        }
        if ($this->isOct3RecoveryIntent($payment)) {
            $this->assertRecoveredChargeResult($payment, $financials);
        }
        if (Oct17RecoveryPaymentGuard::isActiveTarget($payment)) {
            Oct17RecoveryPaymentGuard::assertTargetChargeResult($payment, $financials);
        }
        if ($payment->care_booking_id === LynVisitCredit::BOOKING) {
            // A webhook may be the first receipt after a lost capture response.
            $booking = $payment->booking;
            LynVisitCredit::assertVisit($booking, $payment);
            LynVisitCredit::assertCaptured($financials);
            if (! $payment->captured_at) {
                LynVisitCredit::assertUnpaid($booking, $payment);
                $quote = $this->pricing->quoteForCurrentBooking($booking, LynVisitCredit::MINUTES);
                LynVisitCredit::assertQuote($quote);
                $payment->forceFill(array_merge($this->snapshotAttributes($booking, $quote), [
                    'status' => CareBookingPayment::STATUS_CAPTURED, 'captured_at' => now(),
                    'amount_captured_cents' => LynVisitCredit::TOTAL,
                ]))->save();
            }
        }
        $this->recordChargeResult($payment, $financials, $kind, max(0, $fallback));
        if ($kind === 'overage') {
            $payment->forceFill(['overage_pending_cents' => 0, 'last_error' => null])->save();
        }

        return $this->finalizeFeesAndTransfers($payment->fresh());
    }

    public function handleDispute(array $object): void
    {
        $chargeId = is_array($object['charge'] ?? null)
            ? (string) data_get($object, 'charge.id', '')
            : (string) ($object['charge'] ?? '');
        $disputeId = (string) ($object['id'] ?? '');
        if ($chargeId === '' || $disputeId === '') {
            return;
        }

        $charge = CareBookingPaymentOperation::query()
            ->where('type', CareBookingPaymentOperation::TYPE_CHARGE)
            ->where('stripe_object_id', $chargeId)
            ->first();
        if (! $charge) {
            return;
        }

        $payment = $charge->payment;
        $status = (string) ($object['status'] ?? 'needs_response');
        $operation = CareBookingPaymentOperation::query()->updateOrCreate(
            [
                'type' => CareBookingPaymentOperation::TYPE_DISPUTE,
                'stripe_object_id' => $disputeId,
            ],
            array_merge($this->baseOperationAttributes($payment), [
                'parent_operation_id' => $charge->id,
                'status' => $status === 'won'
                    ? CareBookingPaymentOperation::STATUS_REVERSED
                    : ($status === 'lost' ? CareBookingPaymentOperation::STATUS_SUCCEEDED : CareBookingPaymentOperation::STATUS_PENDING),
                'amount_cents' => max(0, (int) ($object['amount'] ?? 0)),
                'stripe_parent_object_id' => $chargeId,
                'metadata' => ['stripe_status' => $status, 'reason' => $object['reason'] ?? null],
                'occurred_at' => now(),
                'processed_at' => in_array($status, ['won', 'lost'], true) ? now() : null,
            ]),
        );

        // Keep the caregiver's completed-shift earnings intact while a dispute is
        // only pending. Reverse the source-linked transfer only if Stripe makes
        // the dispute loss final; a later "won" event then needs no compensating
        // transfer back to the caregiver.
        if ($status === 'lost') {
            try {
                $this->reverseTransferForCharge(
                    $payment,
                    $charge,
                    min((int) $charge->amount_cents, (int) $operation->amount_cents),
                    'dispute-'.$disputeId,
                );
            } catch (Throwable $exception) {
                Log::error('payment.dispute_transfer_reversal_failed', [
                    'care_booking_payment_id' => $payment->id,
                    'stripe_dispute_id' => $disputeId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $payment->forceFill([
            'metadata' => array_merge((array) $payment->metadata, [
                'latest_dispute_id' => $disputeId,
                'latest_dispute_status' => $status,
            ]),
        ])->save();
        $this->syncPayoutRecord($payment->fresh(), false);
    }

    public function handleChargeRefund(array $object): bool
    {
        $chargeId = (string) ($object['id'] ?? '');
        $charge = CareBookingPaymentOperation::query()
            ->where('type', CareBookingPaymentOperation::TYPE_CHARGE)
            ->where('stripe_object_id', $chargeId)
            ->first();
        if (! $charge) {
            return false;
        }

        $handled = true;
        $changed = false;
        foreach ((array) data_get($object, 'refunds.data', []) as $refund) {
            if (is_array($refund)) {
                $result = $this->recordClassifiedRefundWebhookObject($charge, $refund);
                $handled = $handled && $result['handled'];
                $changed = $changed || $result['changed'];
            }
        }
        if ($changed) {
            $this->refreshRefundTotals($charge->payment);
            $this->finalizeFeesAndTransfers($charge->payment->fresh());
        }
        $this->syncPayoutRecord($charge->payment->fresh(), false);

        return $handled;
    }

    public function handleRefund(array $object): bool
    {
        $chargeId = is_array($object['charge'] ?? null)
            ? (string) data_get($object, 'charge.id', '')
            : (string) ($object['charge'] ?? '');
        $charge = CareBookingPaymentOperation::query()
            ->where('type', CareBookingPaymentOperation::TYPE_CHARGE)
            ->where('stripe_object_id', $chargeId)
            ->first();
        if (! $charge) {
            return false;
        }

        $result = $this->recordClassifiedRefundWebhookObject($charge, $object);
        if ($result['changed']) {
            $this->refreshRefundTotals($charge->payment);
            $this->finalizeFeesAndTransfers($charge->payment->fresh());
        }
        $this->syncPayoutRecord($charge->payment->fresh(), false);

        return $result['handled'];
    }

    public function retryPendingTransferReversals(CareBookingPayment $payment): CareBookingPayment
    {
        if (! $this->usesV2($payment)) {
            return $payment;
        }

        $operations = $payment->operations()
            ->with('parent')
            ->where('type', CareBookingPaymentOperation::TYPE_TRANSFER_REVERSAL)
            ->whereIn('status', [
                CareBookingPaymentOperation::STATUS_PENDING,
                CareBookingPaymentOperation::STATUS_FAILED,
            ])
            ->orderBy('id')
            ->get();

        foreach ($operations as $operation) {
            $transfer = $operation->parent;
            if (! $transfer?->stripe_object_id) {
                $operation->forceFill([
                    'status' => CareBookingPaymentOperation::STATUS_FAILED,
                    'failed_at' => now(),
                    'last_error' => 'The source Stripe transfer reference is missing.',
                ])->save();

                continue;
            }

            try {
                $reversal = $this->stripe->createTransferReversal(
                    (string) $transfer->stripe_object_id,
                    (int) $operation->amount_cents,
                    $this->stripeMetadata($payment, 'earnings_adjustment_retry'),
                    (string) $operation->idempotency_key,
                );
                $succeeded = (string) ($reversal['status'] ?? '') === 'succeeded';
                $operation->forceFill([
                    'status' => $succeeded
                        ? CareBookingPaymentOperation::STATUS_SUCCEEDED
                        : CareBookingPaymentOperation::STATUS_PENDING,
                    'stripe_object_id' => (string) ($reversal['id'] ?? $operation->stripe_object_id),
                    'stripe_parent_object_id' => (string) $transfer->stripe_object_id,
                    'processed_at' => $succeeded ? now() : null,
                    'failed_at' => null,
                    'last_error' => null,
                ])->save();
                if ((string) ($reversal['id'] ?? '') !== '') {
                    $payment->forceFill([
                        'stripe_last_transfer_reversal_id' => (string) $reversal['id'],
                    ])->save();
                }
            } catch (PaymentException $exception) {
                $operation->forceFill([
                    'status' => CareBookingPaymentOperation::STATUS_FAILED,
                    'failed_at' => now(),
                    'last_error' => $exception->userMessage,
                ])->save();
            }
        }

        $remaining = $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_TRANSFER_REVERSAL)
            ->whereIn('status', [
                CareBookingPaymentOperation::STATUS_PENDING,
                CareBookingPaymentOperation::STATUS_FAILED,
            ])
            ->exists();
        $this->syncPayoutRecord($payment->fresh(), ! $remaining);
        if ($remaining) {
            throw new PaymentException('The caregiver Stripe transfer reversal is still pending. Retry shortly.');
        }

        return $payment->fresh();
    }

    public function usesV2(CareBookingPayment $payment): bool
    {
        return trim((string) $payment->pricing_version) !== '';
    }

    public function recordAuthorization(CareBookingPayment $payment): void
    {
        if (! $this->usesV2($payment) || ! $payment->stripe_payment_intent_id) {
            return;
        }

        CareBookingPaymentOperation::query()->firstOrCreate(
            [
                'type' => CareBookingPaymentOperation::TYPE_AUTHORIZATION,
                'stripe_object_id' => (string) $payment->stripe_payment_intent_id,
            ],
            array_merge($this->baseOperationAttributes($payment), [
                'status' => $payment->status === CareBookingPayment::STATUS_AUTHORIZED
                    ? CareBookingPaymentOperation::STATUS_SUCCEEDED
                    : CareBookingPaymentOperation::STATUS_PENDING,
                'amount_cents' => max(0, (int) $payment->amount_authorized_cents),
                'idempotency_key' => $this->key(
                    $payment,
                    'ledger-authorization-'.substr(hash('sha256', (string) $payment->stripe_payment_intent_id), 0, 12),
                    (int) $payment->amount_authorized_cents,
                ),
                'metadata' => ['capture_method' => 'manual'],
                'occurred_at' => $payment->authorized_at ?: now(),
                'processed_at' => $payment->status === CareBookingPayment::STATUS_AUTHORIZED ? now() : null,
            ]),
        );
    }

    /** @return array<string, mixed> */
    public function paymentSnapshotAttributes(CareBooking $booking): array
    {
        return [
            'financial_reference' => (string) $booking->financial_reference,
            'pricing_version' => (string) $booking->pricing_version,
            'pricing_agreement_id' => $booking->pricing_agreement_id,
            'caregiver_fee_policy' => $booking->caregiver_fee_policy,
            'family_care_rate_cents' => (int) $booking->family_care_rate_cents,
            'family_processing_fee_rate_cents' => (int) $booking->family_processing_fee_rate_cents,
            'caregiver_gross_rate_cents' => (int) $booking->caregiver_gross_rate_cents,
            'caregiver_pay_revision' => (int) $booking->caregiver_pay_revision,
            'stripe_transfer_group' => 'LOLO_'.(string) $booking->financial_reference,
        ];
    }

    private function transferEarnings(CareBookingPayment $payment, $charges): CareBookingPayment
    {
        if ($payment->booking->caregiver_pay_key || $payment->care_booking_id === LynVisitCredit::BOOKING) {
            return app(ShiftEarningsTransferService::class)->transfer($payment, $charges);
        }
        $booking = $payment->booking;
        $profile = $booking?->caregiver?->caregiverProfile;
        $netCents = max(0, (int) $payment->caregiver_amount_cents);
        if ($netCents <= 0) {
            $this->syncPayoutRecord($payment, true);

            return $payment;
        }
        if (! $profile?->stripeConnectIsReady() || ! $profile->stripe_connect_account_id) {
            $payment->forceFill([
                'status' => CareBookingPayment::STATUS_TRANSFER_FAILED,
                'last_error' => 'Caregiver Stripe balance is not ready to receive earnings.',
            ])->save();
            $this->syncPayoutRecord($payment, false);

            return $payment->fresh();
        }

        $alreadyTransferred = (int) $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_TRANSFER)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->sum('amount_cents');
        $remaining = max(0, $netCents - $alreadyTransferred);
        $transferRemainingTarget = $remaining;
        $untransferredCharges = $charges->filter(fn (CareBookingPaymentOperation $charge): bool => ! $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_TRANSFER)
            ->where('parent_operation_id', $charge->id)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->exists())->values();
        // A later Stripe fee credit can increase caregiver net after the first transfer.
        // In that case all charges already have a transfer, so use the primary charge for
        // an idempotent top-up instead of silently leaving the caregiver short.
        $transferCharges = $untransferredCharges->isNotEmpty()
            ? $untransferredCharges
            : $charges->take(1)->values();
        $allocationBase = max(1, (int) $transferCharges->sum('amount_cents'));
        $transferIds = $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_TRANSFER)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->pluck('stripe_object_id')->filter()->values()->all();
        foreach ($transferCharges as $index => $charge) {
            $allocation = $index === $transferCharges->count() - 1
                ? $remaining
                : min($remaining, (int) floor($transferRemainingTarget * ((int) $charge->amount_cents / $allocationBase)));
            $remaining -= $allocation;
            if ($allocation <= 0) {
                continue;
            }

            $key = $this->key($payment, 'transfer-'.$charge->id.'-target-'.$netCents, $allocation);
            $operation = $this->pendingOperation(
                $payment,
                CareBookingPaymentOperation::TYPE_TRANSFER,
                $allocation,
                $key,
                $charge,
                ['source_charge_id' => $charge->stripe_object_id],
            );
            if ($operation->status !== CareBookingPaymentOperation::STATUS_SUCCEEDED) {
                try {
                    $transfer = $this->stripe->createTransferForCharge(
                        (string) $profile->stripe_connect_account_id,
                        (string) $charge->stripe_object_id,
                        (string) $payment->stripe_transfer_group,
                        $allocation,
                        (string) $payment->currency,
                        $this->stripeMetadata($payment, 'caregiver_earnings'),
                        $key,
                    );
                    $operation->forceFill([
                        'status' => CareBookingPaymentOperation::STATUS_SUCCEEDED,
                        'stripe_object_id' => (string) $transfer['id'],
                        'stripe_parent_object_id' => (string) $charge->stripe_object_id,
                        'processed_at' => now(),
                        'failed_at' => null,
                        'last_error' => null,
                    ])->save();
                } catch (PaymentException $exception) {
                    $operation->forceFill([
                        'status' => CareBookingPaymentOperation::STATUS_FAILED,
                        'failed_at' => now(),
                        'last_error' => $exception->userMessage,
                    ])->save();
                    $payment->forceFill([
                        'status' => CareBookingPayment::STATUS_TRANSFER_FAILED,
                        'last_error' => $exception->userMessage,
                    ])->save();
                    $this->syncPayoutRecord($payment, false);

                    return $payment->fresh();
                }
            }
            $transferIds[] = (string) $operation->fresh()->stripe_object_id;
        }

        $allTransferred = (int) $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_TRANSFER)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->sum('amount_cents') >= $netCents;
        $payment->forceFill([
            'status' => $allTransferred ? CareBookingPayment::STATUS_TRANSFERRED : CareBookingPayment::STATUS_TRANSFER_FAILED,
            'stripe_transfer_id' => $transferIds[0] ?? $payment->stripe_transfer_id,
            'transferred_at' => $allTransferred ? ($payment->transferred_at ?: now()) : null,
            'last_error' => $allTransferred ? null : 'Caregiver earnings transfer is incomplete.',
        ])->save();
        $this->syncPayoutRecord($payment->fresh(), $allTransferred);

        return $payment->fresh();
    }

    private function refreshMissingFees(CareBookingPayment $payment): void
    {
        $charges = $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_CHARGE)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->get();
        foreach ($charges as $charge) {
            $intentId = (string) data_get($charge->metadata, 'payment_intent_id', '');
            if ($intentId === '') {
                continue;
            }
            try {
                $financials = $this->stripe->retrievePaymentIntentFinancials($intentId, (int) $charge->amount_cents);
                $this->recordProcessingFee($payment, $charge, $financials);
            } catch (PaymentException $exception) {
                Log::warning('payment.processing_fee_reconciliation_pending', [
                    'care_booking_payment_id' => $payment->id,
                    'stripe_payment_intent_id' => $intentId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    private function recordChargeResult(
        CareBookingPayment $payment,
        array $result,
        string $kind,
        int $fallbackAmountCents,
    ): CareBookingPaymentOperation {
        $intentId = (string) ($result['id'] ?? $result['payment_intent_id'] ?? '');
        $chargeId = (string) ($result['latest_charge_id'] ?? '');
        if ($intentId === '' || $chargeId === '') {
            throw new PaymentException(
                'The family charge succeeded, but its Stripe charge reference is still being finalized. Please retry shortly.'
            );
        }
        $amount = max(0, (int) ($result['amount_received'] ?? $fallbackAmountCents));
        $operation = CareBookingPaymentOperation::query()->firstOrCreate(
            ['type' => CareBookingPaymentOperation::TYPE_CHARGE, 'stripe_object_id' => $chargeId],
            array_merge($this->baseOperationAttributes($payment), [
                'status' => CareBookingPaymentOperation::STATUS_SUCCEEDED,
                'amount_cents' => $amount,
                'stripe_parent_object_id' => $intentId,
                'idempotency_key' => $this->key($payment, 'ledger-charge-'.$kind, $amount),
                'metadata' => [
                    'kind' => $kind,
                    'payment_intent_id' => $intentId,
                    'balance_transaction_id' => $result['balance_transaction_id'] ?? null,
                ],
                'occurred_at' => now(),
                'processed_at' => now(),
            ]),
        );
        $this->recordProcessingFee($payment, $operation, $result);

        if ($kind === 'primary' || $kind === 'overage') {
            $payment->forceFill([
                $kind === 'overage' ? 'stripe_overage_charge_id' : 'stripe_primary_charge_id' => $chargeId,
            ])->save();
        }

        return $operation;
    }

    private function recordProcessingFee(
        CareBookingPayment $payment,
        CareBookingPaymentOperation $charge,
        array $result,
    ): void {
        if (! ($result['fee_finalized'] ?? false) || ! is_numeric($result['processing_fee_cents'] ?? null)) {
            return;
        }

        $balanceTransactionId = (string) ($result['balance_transaction_id'] ?? data_get($charge->metadata, 'balance_transaction_id', ''));
        if ($balanceTransactionId === '') {
            return;
        }

        $operation = CareBookingPaymentOperation::query()->firstOrNew([
            'type' => CareBookingPaymentOperation::TYPE_PROCESSING_FEE,
            'stripe_object_id' => $balanceTransactionId,
        ]);
        $attributes = array_merge($this->baseOperationAttributes($payment), [
            'parent_operation_id' => $charge->id,
            'status' => CareBookingPaymentOperation::STATUS_SUCCEEDED,
            'amount_cents' => max(0, (int) $result['processing_fee_cents']),
            'stripe_parent_object_id' => (string) $charge->stripe_object_id,
            'metadata' => [
                'policy' => 'final_charge_and_refund_balance_transactions',
                'components' => (array) ($result['processing_fee_components'] ?? []),
            ],
            'occurred_at' => $operation->occurred_at ?: now(),
            'processed_at' => now(),
            'failed_at' => null,
            'last_error' => null,
        ]);
        if (! $operation->exists) {
            $attributes['idempotency_key'] = $this->key($payment, 'ledger-fee-'.$charge->id);
        }
        $operation->forceFill($attributes)->save();
    }

    private function reverseTransferForCharge(
        CareBookingPayment $payment,
        CareBookingPaymentOperation $charge,
        int $familyAdjustmentCents,
        string $reasonKey,
        ?int $exactReversalCents = null,
    ): int {
        $transfers = $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_TRANSFER)
            ->where('parent_operation_id', $charge->id)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->orderBy('id')
            ->get();
        if ($transfers->isEmpty() || $familyAdjustmentCents <= 0 || (int) $charge->amount_cents <= 0) {
            return 0;
        }

        $transferredCents = (int) $transfers->sum('amount_cents');
        $target = $exactReversalCents === null
            ? (int) round($transferredCents * ($familyAdjustmentCents / (int) $charge->amount_cents))
            : max(0, $exactReversalCents);
        $transferIds = $transfers->pluck('id');
        $existingReversals = $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_TRANSFER_REVERSAL)
            ->whereIn('parent_operation_id', $transferIds)
            ->get();
        $reasonReversals = $existingReversals->filter(
            fn (CareBookingPaymentOperation $operation): bool => data_get($operation->metadata, 'reason') === $reasonKey,
        );
        $reservedForReason = (int) $reasonReversals
            ->whereIn('status', [
                CareBookingPaymentOperation::STATUS_SUCCEEDED,
                CareBookingPaymentOperation::STATUS_PENDING,
                CareBookingPaymentOperation::STATUS_FAILED,
            ])
            ->sum('amount_cents');
        $remaining = max(0, min($transferredCents, max(0, $target)) - $reservedForReason);
        $allocated = $reservedForReason;
        foreach ($transfers as $transfer) {
            if ($remaining <= 0) {
                break;
            }
            $alreadyReserved = (int) $existingReversals
                ->where('parent_operation_id', $transfer->id)
                ->whereIn('status', [
                    CareBookingPaymentOperation::STATUS_SUCCEEDED,
                    CareBookingPaymentOperation::STATUS_PENDING,
                    CareBookingPaymentOperation::STATUS_FAILED,
                ])
                ->sum('amount_cents');
            $amount = min(max(0, (int) $transfer->amount_cents - $alreadyReserved), $remaining);
            if ($amount <= 0) {
                continue;
            }

            $key = $this->key($payment, 'reversal-'.$reasonKey.'-'.$transfer->id, $amount);
            $operation = $this->pendingOperation(
                $payment,
                CareBookingPaymentOperation::TYPE_TRANSFER_REVERSAL,
                $amount,
                $key,
                $transfer,
                ['reason' => $reasonKey],
            );
            if ($operation->status !== CareBookingPaymentOperation::STATUS_SUCCEEDED) {
                try {
                    $reversal = $this->stripe->createTransferReversal(
                        (string) $transfer->stripe_object_id,
                        $amount,
                        $this->stripeMetadata($payment, 'earnings_adjustment'),
                        $key,
                    );
                } catch (PaymentException $exception) {
                    $operation->forceFill([
                        'status' => CareBookingPaymentOperation::STATUS_FAILED,
                        'failed_at' => now(),
                        'last_error' => $exception->userMessage,
                    ])->save();

                    throw $exception;
                }
                $operation->forceFill([
                    'status' => (string) ($reversal['status'] ?? '') === 'succeeded'
                        ? CareBookingPaymentOperation::STATUS_SUCCEEDED
                        : CareBookingPaymentOperation::STATUS_PENDING,
                    'stripe_object_id' => (string) ($reversal['id'] ?? ''),
                    'stripe_parent_object_id' => (string) $transfer->stripe_object_id,
                    'processed_at' => (string) ($reversal['status'] ?? '') === 'succeeded' ? now() : null,
                ])->save();
                if ((string) ($reversal['id'] ?? '') !== '') {
                    $payment->forceFill([
                        'stripe_last_transfer_reversal_id' => (string) $reversal['id'],
                    ])->save();
                }
            }

            $allocated += (int) $operation->amount_cents;
            $remaining -= (int) $operation->amount_cents;
        }

        return $allocated;
    }

    private function refreshRefundTotals(CareBookingPayment $payment): void
    {
        $refunds = $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_REFUND)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->orderBy('id')
            ->get()
            ->filter(fn (CareBookingPaymentOperation $operation): bool => $this->isConfirmedCustomerRefund($operation));
        $refunded = (int) $refunds->sum('amount_cents');
        $captured = (int) $payment->amount_captured_cents;
        $status = $payment->status;
        if ($refunded >= $captured && $captured > 0) {
            $status = CareBookingPayment::STATUS_REFUNDED;
        } elseif ($refunded > 0) {
            $status = CareBookingPayment::STATUS_PARTIALLY_REFUNDED;
        } elseif (in_array($status, [
            CareBookingPayment::STATUS_PARTIALLY_REFUNDED,
            CareBookingPayment::STATUS_REFUNDED,
        ], true)) {
            $status = $payment->operations()
                ->where('type', CareBookingPaymentOperation::TYPE_TRANSFER)
                ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
                ->exists()
                    ? CareBookingPayment::STATUS_TRANSFERRED
                    : CareBookingPayment::STATUS_CAPTURED;
        }
        $payment->forceFill([
            'amount_refunded_cents' => $refunded,
            'status' => $status,
            'stripe_last_refund_id' => $refunds->last()?->stripe_object_id,
        ])->save();
    }

    /** @return array{handled:bool,changed:bool} */
    private function recordClassifiedRefundWebhookObject(
        CareBookingPaymentOperation $charge,
        array $refund,
    ): array {
        $refundId = (string) ($refund['id'] ?? '');
        if ($refundId === '') {
            return ['handled' => true, 'changed' => false];
        }

        $existing = CareBookingPaymentOperation::query()
            ->where('type', CareBookingPaymentOperation::TYPE_REFUND)
            ->where('stripe_object_id', $refundId)
            ->first();
        if ((string) ($refund['status'] ?? '') !== 'succeeded') {
            if ($existing && $this->isConfirmedCustomerRefund($existing)) {
                $this->recordRefundWebhookObject($charge, $refund, [
                    'classification' => 'customer_refund',
                    'reporting_category' => (string) data_get($existing->metadata, 'reporting_category', 'refund'),
                    'balance_transaction_id' => (string) data_get($existing->metadata, 'balance_transaction_id', ''),
                    'fee_impact_cents' => null,
                ]);

                return ['handled' => true, 'changed' => true];
            }

            return ['handled' => true, 'changed' => false];
        }
        if ($existing && $this->isConfirmedCustomerRefund($existing)) {
            $classification = [
                'classification' => 'customer_refund',
                'reporting_category' => (string) data_get($existing->metadata, 'reporting_category', 'refund'),
                'balance_transaction_id' => (string) data_get($existing->metadata, 'balance_transaction_id', ''),
                'fee_impact_cents' => null,
            ];
        } else {
            $classification = $this->stripe->refundFinancialClassification($refund);
        }

        if ($classification['classification'] === 'authorization_release') {
            if ($existing) {
                $existing->forceFill([
                    'metadata' => array_merge((array) $existing->metadata, [
                        'classification' => 'authorization_release',
                        'reporting_category' => $classification['reporting_category'],
                        'balance_transaction_id' => $classification['balance_transaction_id'],
                        'fee_impact_cents' => $classification['fee_impact_cents'],
                    ]),
                ])->save();
            }
            $this->recordAuthorizationReleaseWebhookObject($charge, $refund, $classification);

            return [
                'handled' => $this->reconcileProcessingFeeForCharge($charge),
                'changed' => true,
            ];
        }

        if ($classification['classification'] !== 'customer_refund') {
            return ['handled' => false, 'changed' => false];
        }

        $this->recordRefundWebhookObject($charge, $refund, $classification);

        return ['handled' => true, 'changed' => true];
    }

    /** @param array{classification:string,reporting_category:string,balance_transaction_id:string,fee_impact_cents:?int} $classification */
    private function recordAuthorizationReleaseWebhookObject(
        CareBookingPaymentOperation $charge,
        array $refund,
        array $classification,
    ): void {
        $refundId = (string) ($refund['id'] ?? '');
        CareBookingPaymentOperation::query()->updateOrCreate(
            [
                'type' => CareBookingPaymentOperation::TYPE_AUTHORIZATION_RELEASE,
                'stripe_object_id' => $refundId,
            ],
            array_merge($this->baseOperationAttributes($charge->payment), [
                'parent_operation_id' => $charge->id,
                'status' => CareBookingPaymentOperation::STATUS_SUCCEEDED,
                'amount_cents' => max(0, (int) ($refund['amount'] ?? 0)),
                'stripe_parent_object_id' => (string) $charge->stripe_object_id,
                'metadata' => [
                    'classification' => 'authorization_release',
                    'reporting_category' => $classification['reporting_category'],
                    'balance_transaction_id' => $classification['balance_transaction_id'],
                    'fee_impact_cents' => $classification['fee_impact_cents'],
                ],
                'occurred_at' => now(),
                'processed_at' => now(),
                'failed_at' => null,
                'last_error' => null,
            ]),
        );
    }

    /** @param array{classification:string,reporting_category:string,balance_transaction_id:string,fee_impact_cents:?int} $classification */
    private function recordRefundWebhookObject(
        CareBookingPaymentOperation $charge,
        array $refund,
        array $classification,
    ): void {
        $refundId = (string) ($refund['id'] ?? '');
        if ($refundId === '') {
            return;
        }

        $stripeStatus = (string) ($refund['status'] ?? 'pending');
        $status = match ($stripeStatus) {
            'succeeded' => CareBookingPaymentOperation::STATUS_SUCCEEDED,
            'failed', 'canceled' => CareBookingPaymentOperation::STATUS_FAILED,
            default => CareBookingPaymentOperation::STATUS_PENDING,
        };
        $operation = CareBookingPaymentOperation::query()->firstOrNew([
            'type' => CareBookingPaymentOperation::TYPE_REFUND,
            'stripe_object_id' => $refundId,
        ]);
        $operation->forceFill(array_merge($this->baseOperationAttributes($charge->payment), [
            'parent_operation_id' => $charge->id,
            'status' => $status,
            'amount_cents' => max(0, (int) ($refund['amount'] ?? 0)),
            'stripe_parent_object_id' => (string) $charge->stripe_object_id,
            'metadata' => array_merge($charge->payment->booking?->caregiver_pay_key
                ? ['caregiver_reversal_cents' => 0, 'reversal_policy' => 'exact'] : [], (array) $operation->metadata, [
                    'stripe_status' => $stripeStatus,
                    'classification' => 'customer_refund',
                    'reporting_category' => $classification['reporting_category'],
                    'balance_transaction_id' => $classification['balance_transaction_id'],
                ]),
            'occurred_at' => $operation->occurred_at ?: now(),
            'processed_at' => $status === CareBookingPaymentOperation::STATUS_SUCCEEDED ? now() : null,
            'failed_at' => $status === CareBookingPaymentOperation::STATUS_FAILED ? now() : null,
            'last_error' => $status === CareBookingPaymentOperation::STATUS_FAILED
                ? (string) ($refund['failure_reason'] ?? 'Stripe refund failed.')
                : null,
        ]))->save();
    }

    private function ensureRefundTransferReversal(CareBookingPaymentOperation $charge): bool
    {
        $payment = $charge->payment;
        $refunds = $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_REFUND)
            ->where('parent_operation_id', $charge->id)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->get()
            ->filter(fn (CareBookingPaymentOperation $operation): bool => $this->isConfirmedCustomerRefund($operation));
        if ($refunds->isEmpty()) {
            return true;
        }

        $transfers = $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_TRANSFER)
            ->where('parent_operation_id', $charge->id)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->get();
        if ($transfers->isEmpty() || (int) $charge->amount_cents <= 0) {
            return false;
        }

        $exactTargetCents = 0;
        $proportionalRefundCents = 0;
        foreach ($refunds as $refund) {
            $exact = data_get($refund->metadata, 'caregiver_reversal_cents');
            if (is_numeric($exact)) {
                $exactTargetCents += max(0, (int) $exact);
            } else {
                $proportionalRefundCents += max(0, (int) $refund->amount_cents);
            }
        }
        $transferredCents = (int) $transfers->sum('amount_cents');
        $targetReversalCents = min($transferredCents, $exactTargetCents + (int) round(
            $transferredCents
            * (min($proportionalRefundCents, (int) $charge->amount_cents) / (int) $charge->amount_cents)
        ));
        $reversalQuery = $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_TRANSFER_REVERSAL)
            ->whereIn('parent_operation_id', $transfers->pluck('id'));
        $alreadyReversedCents = (int) (clone $reversalQuery)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->sum('amount_cents');
        $reservedReversalCents = (int) (clone $reversalQuery)
            ->whereIn('status', [
                CareBookingPaymentOperation::STATUS_PENDING,
                CareBookingPaymentOperation::STATUS_FAILED,
            ])
            ->sum('amount_cents');
        $reversalCents = max(
            0,
            $targetReversalCents - $alreadyReversedCents - $reservedReversalCents,
        );
        if ($reversalCents <= 0) {
            return true;
        }

        $this->reverseTransferForCharge(
            $payment,
            $charge,
            max(1, (int) $refunds->sum('amount_cents')),
            'confirmed-refunds-charge-'.$charge->id.'-target-'.$targetReversalCents,
            $reversalCents,
        );

        return true;
    }

    private function reconcileStoredRefundTransferReversals(CareBookingPayment $payment): bool
    {
        $handled = true;
        $charges = $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_CHARGE)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->get();
        foreach ($charges as $charge) {
            $handled = $this->ensureRefundTransferReversal($charge) && $handled;
        }

        return $handled;
    }

    private function reconcileProcessingFeeForCharge(CareBookingPaymentOperation $charge): bool
    {
        $intentId = (string) data_get($charge->metadata, 'payment_intent_id', '');
        if ($intentId === '') {
            return false;
        }

        $financials = $this->stripe->retrievePaymentIntentFinancials($intentId, (int) $charge->amount_cents);
        if (! ($financials['fee_finalized'] ?? false)) {
            return false;
        }
        $this->recordProcessingFee($charge->payment, $charge, $financials);

        return true;
    }

    private function classifyStoredRefundOperations(CareBookingPayment $payment): bool
    {
        $refunds = $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_REFUND)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->get();
        foreach ($refunds as $refund) {
            $knownClassification = (string) data_get($refund->metadata, 'classification', '');
            if (in_array($knownClassification, ['customer_refund', 'authorization_release'], true)) {
                continue;
            }
            if (trim((string) $refund->idempotency_key) !== '') {
                $refund->forceFill([
                    'metadata' => array_merge((array) $refund->metadata, [
                        'classification' => 'customer_refund',
                        'classification_source' => 'application_idempotency_key',
                    ]),
                ])->save();

                continue;
            }

            $charge = $refund->parent()
                ->where('type', CareBookingPaymentOperation::TYPE_CHARGE)
                ->first();
            $refundId = (string) $refund->stripe_object_id;
            if (! $charge || $refundId === '') {
                return false;
            }

            $classification = $this->stripe->refundFinancialClassification(['id' => $refundId]);
            if ($classification['classification'] === 'unknown') {
                return false;
            }
            $refund->forceFill([
                'metadata' => array_merge((array) $refund->metadata, [
                    'classification' => $classification['classification'],
                    'reporting_category' => $classification['reporting_category'],
                    'balance_transaction_id' => $classification['balance_transaction_id'],
                    'fee_impact_cents' => $classification['fee_impact_cents'],
                    'classification_source' => 'stripe_balance_transaction',
                ]),
            ])->save();
            if ($classification['classification'] === 'authorization_release') {
                $this->recordAuthorizationReleaseWebhookObject($charge, [
                    'id' => $refundId,
                    'amount' => (int) $refund->amount_cents,
                ], $classification);
            }
        }

        return true;
    }

    private function isConfirmedCustomerRefund(CareBookingPaymentOperation $operation): bool
    {
        $classification = (string) data_get($operation->metadata, 'classification', '');

        return $classification === 'customer_refund'
            || ($classification === '' && trim((string) $operation->idempotency_key) !== '');
    }

    private function processingFeeCents(CareBookingPayment $payment): int
    {
        return max(0, (int) $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_PROCESSING_FEE)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->sum('amount_cents'));
    }

    private function syncPayoutRecord(CareBookingPayment $payment, bool $transferred): void
    {
        if (KeriMondayPayout::guarded((int) $payment->care_booking_id) || KeriAdrianPayout::guarded((int) $payment->care_booking_id)) {
            return;
        }
        $booking = $payment->booking;
        if (! $booking || (int) $payment->caregiver_gross_amount_cents <= 0) {
            return;
        }

        $transferredCents = (int) $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_TRANSFER)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->sum('amount_cents');
        $reversedCents = (int) $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_TRANSFER_REVERSAL)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->sum('amount_cents');
        $netCents = $transferredCents > 0
            ? max(0, $transferredCents - $reversedCents)
            : max(0, (int) $payment->caregiver_amount_cents);
        $fullyReversed = $transferredCents > 0 && $netCents === 0;
        $hasUnresolvedSettlement = $payment->operations()
            ->whereIn('type', [
                CareBookingPaymentOperation::TYPE_TRANSFER,
                CareBookingPaymentOperation::TYPE_TRANSFER_REVERSAL,
            ])
            ->whereIn('status', [
                CareBookingPaymentOperation::STATUS_PENDING,
                CareBookingPaymentOperation::STATUS_FAILED,
            ])
            ->exists();
        $settled = ! $hasUnresolvedSettlement
            && ($fullyReversed || $transferredCents > 0 || $transferred);
        $transferIds = $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_TRANSFER)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->pluck('stripe_object_id')
            ->filter()
            ->values()
            ->all();

        DB::transaction(function () use ($booking, $payment, $settled, $fullyReversed, $netCents, $transferIds): void {
            $item = CaregiverPayoutItem::query()->where('care_booking_id', $booking->id)->first();
            $payout = $item?->payout ?: CaregiverPayout::query()->create([
                'caregiver_user_id' => $booking->caregiver_user_id,
                'period_start_on' => ($booking->completed_at ?: now())->toDateString(),
                'period_end_on' => ($booking->completed_at ?: now())->toDateString(),
                'scheduled_for' => now(),
                'paid_at' => $settled ? now() : null,
                'status' => $settled ? CaregiverPayout::STATUS_PAID : CaregiverPayout::STATUS_PROCESSING,
                'currency' => strtoupper((string) $payment->currency),
                'gross_amount' => 0,
                'adjustments_amount' => 0,
                'net_amount' => 0,
                'provider_reference' => null,
                'notes' => 'Stripe balance transfers for '.$payment->financial_reference,
            ]);

            CaregiverPayoutItem::query()->updateOrCreate(
                ['care_booking_id' => $booking->id],
                [
                    'caregiver_payout_id' => $payout->id,
                    'caregiver_user_id' => $booking->caregiver_user_id,
                    'care_booking_payment_id' => $payment->id,
                    'financial_reference' => $payment->financial_reference,
                    'status' => $fullyReversed
                        ? CaregiverPayoutItem::STATUS_REVERSED
                        : ($settled ? CaregiverPayoutItem::STATUS_PAID : CaregiverPayoutItem::STATUS_SCHEDULED),
                    'currency' => strtoupper((string) $payment->currency),
                    'gross_amount' => round((int) $payment->caregiver_gross_amount_cents / 100, 2),
                    'processing_fee_amount' => round($this->pricing->caregiverProcessingFeeCents($booking, (int) $payment->stripe_processing_fee_cents) / 100, 2),
                    'amount' => round($netCents / 100, 2),
                    'stripe_transfer_ids' => $transferIds,
                    'included_at' => now(),
                    'paid_at' => $settled ? now() : null,
                    'notes' => $fullyReversed
                        ? 'Stripe balance transfer fully reversed'
                        : ($settled
                            ? 'Earnings transferred to Stripe balance'
                            : 'Awaiting processing-fee finalization or Stripe balance transfer'),
                ],
            );

            $items = $payout->items()->with('payment')->get();
            $gross = (float) $items->sum(function (CaregiverPayoutItem $payoutItem): float {
                $firstRecordedGrossCents = $payoutItem->payment?->operations()
                    ->where('type', CareBookingPaymentOperation::TYPE_EARNING)
                    ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
                    ->oldest('id')
                    ->value('amount_cents');

                return is_numeric($firstRecordedGrossCents)
                    ? ((int) $firstRecordedGrossCents / 100)
                    : (float) $payoutItem->gross_amount;
            });
            $net = (float) $items->sum('amount');
            $payout->forceFill([
                'status' => $settled ? CaregiverPayout::STATUS_PAID : CaregiverPayout::STATUS_PROCESSING,
                'paid_at' => $settled ? ($payout->paid_at ?: now()) : null,
                'gross_amount' => $gross,
                'adjustments_amount' => $net - $gross,
                'net_amount' => $net,
                'provider_reference' => $transferIds === [] ? null : implode(',', $transferIds),
            ])->save();
        });
    }

    private function chargeOperation(CareBookingPayment $payment, string $kind): ?CareBookingPaymentOperation
    {
        return $payment->operations()
            ->where('type', CareBookingPaymentOperation::TYPE_CHARGE)
            ->where('status', CareBookingPaymentOperation::STATUS_SUCCEEDED)
            ->where('metadata->kind', $kind)
            ->first();
    }

    private function pendingOperation(
        CareBookingPayment $payment,
        string $type,
        int $amountCents,
        string $idempotencyKey,
        ?CareBookingPaymentOperation $parent = null,
        array $metadata = [],
    ): CareBookingPaymentOperation {
        return CareBookingPaymentOperation::query()->firstOrCreate(
            ['idempotency_key' => $idempotencyKey],
            array_merge($this->baseOperationAttributes($payment), [
                'parent_operation_id' => $parent?->id,
                'type' => $type,
                'status' => CareBookingPaymentOperation::STATUS_PENDING,
                'amount_cents' => max(0, $amountCents),
                'stripe_parent_object_id' => $parent?->stripe_object_id,
                'metadata' => $metadata,
                'occurred_at' => now(),
            ]),
        );
    }

    /** @return array<string, mixed> */
    private function baseOperationAttributes(CareBookingPayment $payment): array
    {
        return [
            'care_booking_payment_id' => $payment->id,
            'care_booking_id' => $payment->care_booking_id,
            'family_account_id' => $payment->family_account_id,
            'financial_reference' => (string) $payment->financial_reference,
            'currency' => strtolower((string) $payment->currency),
        ];
    }

    /** @return array<string, mixed> */
    private function snapshotAttributes(CareBooking $booking, array $quote): array
    {
        return array_merge($this->paymentSnapshotAttributes($booking), [
            'worked_minutes' => (int) $quote['worked_minutes'],
            'family_care_amount_cents' => (int) $quote['family_care_amount_cents'],
            'family_processing_fee_cents' => (int) $quote['family_processing_fee_cents'],
            'caregiver_gross_amount_cents' => (int) $quote['caregiver_gross_amount_cents'],
            'platform_fee_cents' => (int) $quote['platform_fee_cents'],
            'platform_margin_cents' => (int) $quote['platform_margin_cents'],
            'platform_contribution_cents' => (int) $quote['platform_contribution_cents'],
        ]);
    }

    /** @return array<string, string> */
    private function stripeMetadata(CareBookingPayment $payment, string $operation): array
    {
        return [
            'care_booking_id' => (string) $payment->care_booking_id,
            'care_booking_payment_id' => (string) $payment->id,
            'financial_reference' => (string) $payment->financial_reference,
            'pricing_version' => (string) $payment->pricing_version,
            'operation' => $operation,
        ];
    }

    private function estimatedMinutes(CareBooking $booking): int
    {
        if ((int) $booking->expected_minutes > 0) {
            return (int) $booking->expected_minutes;
        }

        if ($booking->scheduled_start_at && $booking->scheduled_end_at) {
            return max(1, (int) $booking->scheduled_start_at->diffInMinutes($booking->scheduled_end_at, false));
        }

        return 60;
    }

    private function key(CareBookingPayment $payment, string $action, int $amountCents = 0): string
    {
        return 'payment-v2:'.$payment->id.':'.$action.':'.$amountCents;
    }

    private function isOct3RecoveryIntent(CareBookingPayment $payment): bool
    {
        $intentId = (string) $payment->stripe_payment_intent_id;

        return $intentId !== ''
            && data_get($payment->metadata, 'oct3_payment_recovery.new_payment_intent_id') === $intentId
            && (int) data_get($payment->metadata, 'oct3_payment_recovery.target_charge_cents') === 37252
            && data_get($payment->metadata, 'oct3_payment_recovery.state') !== 'complete';
    }

    private function assertOct3RecoveryVisitUnchanged(CareBooking $booking, CareBookingPayment $payment): void
    {
        if (! in_array(data_get($payment->metadata, 'oct3_payment_recovery.state'), ['authorized', 'capture_unknown'], true)) {
            throw new PaymentException('The recovered authorization still needs provider verification. Contact LoLo support before recovering payment.');
        }
        if ((int) $booking->id !== 239 || (int) $payment->id !== 120
            || (int) $booking->care_request_id !== 227 || (int) $payment->care_booking_id !== 239
            || (int) $booking->family_account_id !== 3 || (int) $payment->family_account_id !== 3
            || (int) $booking->family_user_id !== 335 || (int) $payment->family_user_id !== 335
            || (int) $booking->caregiver_user_id !== 349 || (int) $payment->caregiver_user_id !== 349
            || (int) $payment->worked_minutes !== 721 || (int) $payment->amount_authorized_cents !== 37252
            || $payment->currency !== 'usd' || $booking->pricing_version !== '2026-08-v2'
            || $payment->pricing_version !== $booking->pricing_version || $booking->pricing_agreement_id
            || (int) $booking->family_care_rate_cents !== 3000 || (int) $booking->family_processing_fee_rate_cents !== 100
            || (int) $booking->caregiver_gross_rate_cents !== 2700
            || $booking->caregiver_fee_policy !== 'successful_charge_balance_transaction'
            || $booking->status !== CareBooking::STATUS_COMPLETED || $booking->care_plan_id
            || (int) $booking->worked_minutes !== 721 || (int) $booking->total_paused_seconds !== 0
            || $booking->paused_at || $booking->cancelled_at || $booking->dispute_opened_at
            || $booking->dispute_status !== 'none' || $booking->no_show_flag || $booking->late_cancel_flag
            || $booking->timeCorrections()->exists() || $booking->corrections()->exists()
            || $booking->changeRequests()->exists() || (int) $payment->amount_refunded_cents !== 0
            || $payment->stripe_last_refund_id || $payment->stripe_last_transfer_reversal_id
            || $payment->stripe_overage_payment_intent_id
            || $payment->operations()->whereIn('type', [CareBookingPaymentOperation::TYPE_REFUND,
                CareBookingPaymentOperation::TYPE_TRANSFER_REVERSAL, CareBookingPaymentOperation::TYPE_DISPUTE])->exists()) {
            throw new PaymentException('The reviewed October 3 visit changed. Contact LoLo support before recovering payment.');
        }
        foreach (['started_at' => '2026-10-03 19:09:52', 'completed_at' => '2026-10-04 07:11:42',
            'timesheet_submitted_at' => '2026-10-04 07:11:42', 'scheduled_start_at' => '2026-10-03 19:00:00',
            'scheduled_end_at' => '2026-10-04 07:00:00'] as $field => $expected) {
            if ($booking->$field?->copy()->setTimezone('America/New_York')->format('Y-m-d H:i:s') !== $expected) {
                throw new PaymentException('The reviewed October 3 timestamps changed. Contact LoLo support before recovering payment.');
            }
        }
    }

    /** Capture the existing, verified authorization; never replace it or charge overage. */
    private function captureOct17Authorization(CareBookingPayment $payment): array
    {
        $intentId = (string) $payment->stripe_payment_intent_id;
        $result = $this->stripe->retrievePaymentIntent($intentId);
        if (($result['id'] ?? null) !== Oct17RecoveryPaymentGuard::PAYMENT_INTENT_ID
            || (string) $payment->stripe_customer_id === ''
            || ($result['customer_id'] ?? null) !== $payment->stripe_customer_id
            || ($result['currency'] ?? null) !== 'usd' || ($result['livemode'] ?? null) !== true) {
            throw new PaymentException('The October 17 Stripe authorization identity changed. Stop and reconcile the recovery.');
        }
        if (($result['status'] ?? null) === 'requires_capture') {
            if ((int) ($result['amount'] ?? 0) !== 42780
                || (int) ($result['amount_received'] ?? -1) !== 0
                || (int) ($result['amount_capturable'] ?? 0) < Oct17RecoveryPaymentGuard::TARGET_CHARGE_CENTS
                || (! empty($result['authorization_expires_at']) && ! Carbon::parse($result['authorization_expires_at'])->isFuture())) {
                throw new PaymentException('The October 17 authorization no longer covers the reviewed USD 360.12.');
            }
            $result = $this->stripe->capturePaymentIntent(
                $intentId,
                Oct17RecoveryPaymentGuard::TARGET_CHARGE_CENTS,
                $this->key($payment, 'capture-oct17-'.$intentId.'-'.data_get($payment->metadata, 'oct17_payment_recovery.request_id'), Oct17RecoveryPaymentGuard::TARGET_CHARGE_CENTS),
            );
        }
        // A capture response can be lost after Stripe succeeds. Reconcile that same
        // charge on replay instead of issuing another capture or authorization.
        Oct17RecoveryPaymentGuard::assertTargetChargeResult($payment, $result);

        return $result;
    }

    /** An ambiguous capture must resume the same intent, including after a lost response. */
    private function captureRenewedHold(CareBookingPayment $payment, int $amountCents): array
    {
        $id = (string) $payment->stripe_payment_intent_id;
        $result = $this->stripe->retrievePaymentIntent($id);
        if (($result['id'] ?? null) !== $id || ($result['amount'] ?? null) !== $amountCents
            || ($result['care_booking_id'] ?? null) !== $payment->care_booking_id
            || ($result['currency'] ?? null) !== $payment->currency
            || ($result['customer_id'] ?? null) !== $payment->stripe_customer_id
            || ($result['payment_method_id'] ?? null) !== $payment->stripe_payment_method_id) {
            throw new PaymentException('The renewed authorization does not match this visit. Contact LoLo support.');
        }
        if (($result['status'] ?? null) === 'requires_capture' && ($result['amount_received'] ?? null) === 0
            && ($result['amount_capturable'] ?? null) === $amountCents) {
            $result = $this->stripe->capturePaymentIntent(
                $id, $amountCents, $this->key($payment, 'capture-renewed-'.$id, $amountCents),
            );
        }
        if (($result['id'] ?? null) !== $id || ($result['status'] ?? null) !== 'succeeded'
            || ($result['amount_received'] ?? null) !== $amountCents || empty($result['latest_charge_id'])) {
            throw new PaymentException('The reviewed payment is not confirmed. Check its status before trying again.');
        }

        return $result;
    }

    /** Resume only the exact authorization identified by the reviewed recovery receipt. */
    private function captureRecoveredAuthorization(CareBookingPayment $payment, int $amountCents): array
    {
        $intentId = (string) $payment->stripe_payment_intent_id;
        // A previous capture may have succeeded before its response or ledger write arrived.
        $result = $this->stripe->retrievePaymentIntentFinancials($intentId, $amountCents);
        if (($result['id'] ?? null) !== $intentId) {
            throw new PaymentException('The recovered Stripe payment reference does not match. Contact LoLo support.');
        }
        if (($result['status'] ?? null) === 'requires_capture' && (int) ($result['amount_received'] ?? -1) === 0) {
            $result = $this->stripe->capturePaymentIntent(
                $intentId,
                $amountCents,
                $this->key($payment, 'capture-primary-recovery-'.$intentId, $amountCents),
            );
        }
        $this->assertRecoveredChargeResult($payment, $result);

        return $result;
    }

    private function assertRecoveredChargeResult(CareBookingPayment $payment, array $result): void
    {
        $intentId = (string) $payment->stripe_payment_intent_id;
        if (($result['id'] ?? null) !== $intentId || ($result['status'] ?? null) !== 'succeeded'
            || (int) ($result['amount_received'] ?? 0) !== 37252 || empty($result['latest_charge_id'])) {
            throw new PaymentException('The recovered Stripe payment is not confirmed for the reviewed amount. Contact LoLo support.');
        }

        $existingCharge = CareBookingPaymentOperation::query()
            ->where('type', CareBookingPaymentOperation::TYPE_CHARGE)
            ->where('stripe_object_id', $result['latest_charge_id'])->first();
        if ($existingCharge && ((int) $existingCharge->care_booking_payment_id !== $payment->id
            || (int) $existingCharge->amount_cents !== 37252
            || $existingCharge->stripe_parent_object_id !== $intentId
            || data_get($existingCharge->metadata, 'kind') !== 'primary')) {
            throw new PaymentException('The recovered Stripe charge conflicts with an existing ledger entry. Contact LoLo support.');
        }
        if (! empty($result['balance_transaction_id'])) {
            $existingFee = CareBookingPaymentOperation::query()
                ->where('type', CareBookingPaymentOperation::TYPE_PROCESSING_FEE)
                ->where('stripe_object_id', $result['balance_transaction_id'])->first();
            if ($existingFee && ((int) $existingFee->care_booking_payment_id !== $payment->id
                || $existingFee->stripe_parent_object_id !== $result['latest_charge_id'])) {
                throw new PaymentException('The recovered processing fee conflicts with an existing charge. Contact LoLo support.');
            }
        }
    }

    /** Serialize reset and money movement, always locking booking before payment. */
    private function withLockedPayment(CareBookingPayment $payment, callable $action): CareBookingPayment
    {
        $paymentFailure = null;
        $result = DB::transaction(function () use ($payment, $action, &$paymentFailure): CareBookingPayment {
            $booking = CareBooking::query()->lockForUpdate()->findOrFail($payment->care_booking_id);
            $currentPayment = $booking->payment()->lockForUpdate()->findOrFail($payment->id);
            $currentPayment->setRelation('booking', $booking);

            // A manual settlement is authoritative even when an old job or webhook arrives later.
            if (KeriMondayPayout::guarded((int) $booking->id) || KeriAdrianPayout::guarded((int) $booking->id)) {
                return $currentPayment;
            }

            try {
                Oct17RecoveryPaymentGuard::assertSourceNotReassigned($currentPayment);

                return $action($booking, $currentPayment);
            } catch (PaymentException $exception) {
                // A provider action may have succeeded before a later action failed.
                // Keep its idempotent ledger receipt instead of rolling it back.
                $paymentFailure = $exception;

                return $currentPayment->fresh();
            }
        });
        if ($paymentFailure) {
            throw $paymentFailure;
        }

        return $result;
    }
}
