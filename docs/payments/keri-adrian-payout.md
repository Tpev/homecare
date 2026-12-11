# Keri / Adrian December 9 settlement

Booking 528, payment 294, Keri Battles (347), Adrian Wilson (502 / family account 52).
Adrian already paid $62.00. Keri earned $54.00 for two hours at $27/hour; the actual
Stripe processing fee is $2.10. The authorized transfer is **$51.90 USD** from the
platform's available balance. LoLo retains $8.00 before overhead. The command
does not charge or refund Adrian, change shift times, or change the $270.40
settlement for Timothy's booking 477.

Deploy this complete release through `deploy.sh` before applying. No new database
migration is required. The deployment inventory includes the command, provider
gateway, and reconciliation service together with the existing transfer guards.

Preview (read-only; it does not refresh the app's account flags):

```bash
cd /var/www/homecare &&
php artisan payments:pay-keri-adrian --admin=1
```

Apply (prints a fresh preview and requires typing `PAY 51.90`):

```bash
cd /var/www/homecare &&
php artisan payments:pay-keri-adrian --admin=1 --apply
```

Expected success: `status: paid_and_reconciled`, `booking_id: 528`,
`paid_cents: 5190`, a Stripe transfer ID, `stripe_status_refreshed: true`,
`automatic_repayments_blocked: true`, and `customer_money_sent_or_refunded: 0`.
This transfers money to Keri's Stripe balance; her bank payout follows Stripe's
payout schedule.

If the process stops after reservation or a provider response is uncertain:

```bash
php artisan payments:pay-keri-adrian --admin=1 --reconcile
```

Recovery never sends money. Do not separately pay Keri or clear the receipt/hold.
Every subsequent apply becomes recovery-only, even after Stripe's idempotency
retention expires. If no transfer can be confirmed, the hold remains for review.

## Checks and receipt

- Confirm the platform, live mode, Keri's account, v2 transfer capability, and
  current Stripe account flags before reserving. Mirror the live flags into her
  existing profile; do not blindly enable them.
- Verify Adrian's captured PaymentIntent and charge, no refund/dispute, and the
  actual balance transaction amount and fee. The original charge authorization
  is $74.40, but the captured amount is $62.00.
- Inspect the complete destination transfer list and the app payment ledger.
  Any unexpected transfer, prior attempt, paid payout, or changed amount blocks
  dispatch for review. The three previously verified transfers are allowlisted.
- Lock booking then payment, matching normal workers. Recheck Stripe while those
  locks are held. Create the receipt and payment hold, then refresh account flags.
  All reservation and profile changes commit together before dispatching the one
  transfer.
- Receipt UUID `69595009-f065-4977-b7b0-1f30f03dc56c`, action
  `keri_adrian_dec9_payout`; fixed Stripe idempotency key derives from that UUID.
- On verified success, atomically save the transfer operation, payment status,
  paid payout item and payout totals, account refresh, and audit event.
- Background payment handlers and central transfer/reversal methods respect the
  permanent receipt. A compatibility hold also stops previously deployed v2
  workers that survive briefly during deployment. A future refund or adjustment
  to this settlement requires reviewing the manual receipt.
- An unrelated manual transfer from the Stripe Dashboard cannot be serialized by
  the app's database lock. Do not create a separate transfer while running this
  command. New transfers discovered during reconciliation stop it for review.

The command operates only on booking 528. Refreshing Keri's account status also
allows normal scheduled processing of any other eligible unpaid shifts; the
existing receipt continues to protect her already settled Timothy shift.
