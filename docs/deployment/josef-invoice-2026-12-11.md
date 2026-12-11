# Joseph Jones: reviewed invoice collection

Invoice `in_1UlaIQ6ewFB76RHFQGaQympo`, customer `cus_VZxOOKGlxyrVBW`, live platform `acct_1TdVro6ewFB76RHF`.
The invoice was prepared as an unsent draft with automatic advancement disabled.

| Visit | Date | Recorded minutes | Care | Family processing | Total |
| --- | --- | ---: | ---: | ---: | ---: |
| 359 | November 6, 2026 | 104 | $52.00 | $1.73 | $53.73 |
| 360 | November 7, 2026 | 142 | $71.00 | $2.37 | $73.37 |
| Total | | 246 | $123.00 | $4.10 | $127.10 |

Deploy this complete release through `deploy.sh` before sending the invoice. The included visit-specific guard blocks authorizations, recovery charges, overages and captures for visits 359/360, including stale payment jobs. It does not change billing for Joseph's other visits.

In the deployed server directory, preview:

```bash
php artisan payments:reconcile-josef-invoice
```

Then activate the invoice mapping and cancel the three audited, unpaid Stripe attempts:

```bash
php artisan payments:reconcile-josef-invoice --apply
```

This never charges a customer, sends an invoice, refunds money or transfers caregiver funds. It checks the current Stripe invoice, payment history and app records; it refuses changed hours, collected/capturable funds or conflicting ledger receipts. It can resume after an interrupted cancellation. Confirm `old_attempts_canceled: true` and `records_updated: true` before manually finalizing/sending the invoice in Stripe.

The existing production webhook endpoint subscribes to `invoice.paid` and `invoice.payment_succeeded`. The handler reads Stripe afresh and verifies the exact customer, invoice, line amounts, mode, amount collected, InvoicePayment/PaymentIntent/Charge relationship and absence of refunds/disputes. One paid invoice produces two idempotent local charge allocations totaling $127.10. Old failed/canceled callbacks cannot overwrite them. An unpaid, partial, externally marked-paid, refunded or disputed payment is not accepted as a verified full settlement.

To recover a missed webhook after payment:

```bash
php artisan payments:reconcile-josef-invoice --reconcile
```

The invoice payment settles the family's debt only. Princess's payout and actual Stripe processing-fee allocation require a separate review; this command neither pays her nor marks her paid. The original worked times, prior attempts and correction audit remain preserved. The outstanding time correction is routed to admin review to prevent further collection retries. Do not remove the visit guard to release caregiver pay or handle a refund; reconcile those separately against this invoice receipt.
