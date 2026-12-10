# Customer payment recovery

In **Customer Success**, open the family's request. A **Payment needs attention** card lists visits with a failed payment, missing bank confirmation, expired authorization or remaining balance. Recurring and shared recurring visits appear under their source request.

1. Click **Send recovery link** on the affected visit.
2. Check the visit date, amount and whether this is a temporary authorization or a payment.
3. Edit the SMS, keeping its secure link, then click **Send SMS**. Alternatively use **Copy link**. **Preview customer page** opens the same limited page the family receives.
4. The delivery status appears in the dialog. The payment card refreshes automatically after Stripe confirms recovery. The resolved visit drops out of the attention list.

The customer does not log in. They see the visit date, recorded hours when applicable, and their own amount. Stripe collects card details and handles bank verification. An authorization is labeled as a temporary hold, not a charge. A completed visit explicitly asks the customer to confirm its recorded hours and payment. A balance link collects only the remaining amount. The page explains that the confirmed card becomes the household's default for future care payments, including recurring visits. Once Stripe verifies the authorization or payment, recovery saves that card and updates the billing summary. Future recurring authorizations automatically use it; existing valid holds are unchanged.

Failed or unfinished confirmations leave the default unchanged. Browser return and signed webhooks both finish saving the default, with duplicate protection. If saving temporarily fails after payment, **Check payment status** retries without charging again. A newer default selected through billing or another recovery takes precedence over a delayed callback. Previously completed recovery links do not change defaults retroactively.

Links are scoped to one family and dated visit, expire after three days, and stop accepting new recovery actions after completion. Reopening the dialog reuses the active link. Use **Revoke link** to disable it; a new action can then generate a replacement. A changed schedule, hours or amount requires an updated link. A link never grants account access or exposes caregiver compensation. Expiry/revocation does not reverse a payment already confirmed with Stripe or cancel care.

Disputed visits, active time corrections, prepaid-hour funding and existing audited reconciliation holds retain their dedicated review flows. Their card explains why a standard recovery link is unavailable. Transfer failures after the customer has already paid do not ask the customer to pay again. Uncertain Stripe results must be reconciled before a replacement payment can be created.

## Operation and testing

Deploy the `payment_recovery_links` migration and `2026_12_10_210000_add_default_card_to_payment_recovery_links`. The existing signed Stripe webhook endpoint must receive `payment_intent.amount_capturable_updated`, `payment_intent.succeeded`, `payment_intent.payment_failed`, `payment_intent.canceled` and `payment_intent.requires_action`. Recovery completes through that handler even if the customer's browser closes. The browser only requests server-side verification; query-string success flags cannot settle a payment. Card confirmation uses Stripe's [setup_future_usage=off_session](https://docs.stripe.com/api/payment_intents/update#update_payment_intent-setup_future_usage), then verifies the attached payment method's customer before setting `invoice_settings.default_payment_method`.

The existing Stripe publishable/secret keys and Twilio SMS configuration are used. No new credentials are required. Guest pages have no analytics, private cache headers and a restricted content security policy. Tokens are random, hashed for lookup, encrypted at rest and omitted from serialized models. CS methods recheck staff access and request ownership. SMS uses the existing delivery tracking and duplicate-send protections; it honors a family's do-not-contact restriction and allows copying the link when texting is unavailable.

`PaymentRecoveryLinkTest` covers guest access, authorization, failed cards, existing bank verification, payment capture, balance recovery, webhook completion, privacy, stale links, request scoping and SMS. The `payment recovery` scenarios in `playwright.customer-care-actions.config.ts` exercise CS and guest views on desktop/mobile with isolated fixtures and outbound payment/SMS disabled. Local bypass deliberately displays an unavailable-preview message; it never invents a successful guest payment.
