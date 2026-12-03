# Partner onboarding and directory

Partners register at `/partner/register` in three steps: business and contact details, services and coverage, then account creation and review. Signup creates a `partner` user and one `partner_profiles` record in a transaction. New profiles start with status `new` and open their dashboard immediately. Existing partners can sign in at `/partner/login` or the normal login page.

The partner dashboard is at `/partner/dashboard`, with available lead credits, latest delivered leads, service coverage, saved payment-method information and package choices. `/partner/leads` provides an owner-scoped, searchable inbox with contact details for delivered leads. `/partner/profile` edits the signed-in partner's business, contact details, service categories and coverage. Business contact email is independent of the account's sign-in email. Account settings retain the existing password and sign-in email controls.

## Admin directory

Open **All tools → People → Partner directory** (`/admin/partners`). Search business/contact details or cities, counties and ZIP codes. Combine service-category, state and status filters. Open a profile to review its details, set **New**, **Approved** or **Paused**, and save internal notes. Notes are only available to admins. The signup-link button copies the public onboarding URL for sharing.

Partners can still access their workspace and update their profile while new or paused. Only approved partners can purchase packages or receive new lead deliveries. Signup and approval do not send messages.

The selected partner's directory panel also supports lead delivery. Search an existing family lead, select a requested service offered by the partner, and confirm permission to share the contact and coverage. Sending a lead consumes one available credit in the same transaction. A contact can be delivered only once per service category across all partners; other requested categories remain eligible. Delivery snapshots and durable phone/email/source identity claims preserve this rule through CRM deletion, reimport and documented duplicate merges. The partner sees contact details and the selected service request, never internal CRM notes.

**Add lead credits** grants a positive whole number of credits (up to 100,000 per grant) with a required internal reason. The balance updates immediately, and **Recent manual grants** shows the amount, granting admin, date, usage and reason for the last 20 grants. A grant creates no Stripe customer, payment, subscription or invoice, and its payment fields remain empty. Paid purchases and explicitly recorded manual grants both fund lead delivery; suspended or unpaid purchase credits remain unavailable. A request key prevents a repeated submission from issuing credits twice. New or paused partners can receive grants, but must be approved before leads can be delivered.

**Sign in as partner** switches the current browser session to the selected active partner account. The persistent banner identifies the partner and provides **Return to admin**, which restores the original admin and reopens that partner in the directory. Actions during impersonation affect the partner's real account. The server rechecks both identities on every request, including Livewire updates, and records the impersonating administrator in security logs. Changed or revoked admin access ends the session; changed partner access safely returns a still-authorized admin. Impersonation and return use fresh session/CSRF state, and the partner's other signed-in devices remain unaffected. The return action accepts no administrator ID from the browser.

## Admin lead inventory

Open **All tools → People → Partner leads** (`/admin/partner-leads`), or **View partner leads** in the partner directory. The inventory lists all family leads, their contact/location details and requested services, including leads with no recorded partner service. Search contacts or locations, filter by requested service, and switch between all leads, available leads, leads with deliveries and leads without a partner service request. Counts reflect the current search and service selection before the delivery-status filter; a partially delivered lead can be both available and sent.

Choose **Review lead** or a service chip to open the delivery panel. Previously sent categories show the recipient and delivery date when retained. The panel offers approved, active partners who provide the selected service and have available credits, with their coverage and balance shown for review. Select a partner, confirm permission to share and geographic coverage, then send the lead to their dashboard. Sending uses one credit and the existing transactional exclusivity checks; it does not send an email. Changing the service or recipient clears the confirmations.

Availability uses durable identity claims, including historical CRM merge identities. A deleted delivery snapshot never makes the category available again. Contact restrictions, invalid contact details and unsupported service requests remain visible but cannot be sent. Historical imported answer formats are parsed before pagination so service filters do not silently omit matching leads. This view adds no new database schema and does not change existing lead answers.

## Partner CRM

The **My leads** workspace (`/partner/leads`) combines LoLo introductions and contacts a partner adds themselves. List and kanban views share search, service, source, sales-stage and follow-up filters. Each delivered service is a separate opportunity, with fixed stages **New**, **Contacted**, **In progress**, **Won** and **Lost**. The board supports drag and drop and a status dropdown; each column can load more records without hiding later leads behind a global page limit.

Open a lead to see the contact and request information shared with that partner, update its stage or follow-up date, and add dated notes. The activity timeline records notes, stage changes and follow-up changes, with older entries available through **Load earlier activity**. Due dates are date-only values in the application's timezone. Closed opportunities keep their follow-up date for reference but do not appear in due/overdue queues. The overview's CRM counters include both lead sources; purchased-delivery counts and the latest LoLo introductions exclude manual contacts.

**Add lead** creates a private **Your own lead** record with a name, service (including **Other service**), at least one valid phone/email, and optional location and request details. Partners can edit their own manually entered contact details. Manual entry does not create an admin CRM lead, consume purchased credits, create delivery exclusivity claims, or assert LoLo's delivery/sharing confirmations. CRM stages and notes never refund a delivery or make its category available for another sale.

All CRM reads and changes are scoped to the currently signed-in partner account, including notes, deep links, board moves and manual edits. Active partners can manage their CRM while their profile is new, approved or paused; receiving purchased leads still requires approval. Delivered contact snapshots remain unchanged by the CRM. Internal admin notes and other partners' records are not exposed.

Apply `2026_12_03_000100_add_partner_lead_crm.php` through the normal deployment. It adds CRM columns and an activity table, defaults existing deliveries to **LoLo / New**, and permits null source/confirmation fields for manual contacts while retaining delivery uniqueness. Its rollback refuses to remove the schema if it contains manual leads or CRM working data.

## Billing and packages

`/partner/billing` uses the same Stripe-hosted card setup experience as family billing, with a separate partner Stripe customer. Saving a card verifies the Checkout session, successful SetupIntent and payment-method ownership before setting the default. Updating a card also updates the current monthly subscription's payment method. Card numbers and security codes never enter the app; only a display summary is cached for the dashboard.

Prices are defined on the server in `config/partners.php`:

| Package | Lead credits | Price | Renewal |
| --- | ---: | ---: | --- |
| One-time | 25 | $1,000 ($40/lead) | None |
| Monthly | 25 each month | $750/month ($30/lead) | Monthly until canceled |
| Annual | 300 | $7,500 upfront ($25/lead) | None |

Unused paid credits carry over until delivered and can be used across the partner's selected service categories. Annual credits are purchased upfront; delivery remains assigned by the team. Canceling monthly renewal takes effect at the end of the billing period and retains unused purchased credits. Recurring plans and pending checkouts are guarded against duplicate creation.

Invoices show the latest 50 records belonging to the partner's Stripe customer, with invoice status and Stripe-hosted PDF/receipt links. Billing lookup failures show a recoverable error rather than an empty-success state. Preview mode cannot create payments or paid credits.

Only verified paid-invoice webhooks issue purchase credits; manual admin grants are recorded separately and are never represented as paid invoices. Returning from checkout never issues credits. Unique invoice, billing-period and upfront-purchase constraints prevent duplicate allocations. Failed/unpaid invoices issue nothing. Refunds, disputes and early fraud warnings hold remaining affected purchase credits for review; delivery exclusivity is retained. Those holds require operator reconciliation before credit restoration.

## Deployment

Manual grants require `2026_12_04_000100_add_manual_partner_lead_credits.php`. Existing credits retain their Stripe source, invoice uniqueness and delivery links. The migration adds grant metadata and permits empty purchase fields for manual grants. Rollback refuses to remove the grant schema while manual grants or incomplete purchase records exist. No live Stripe action is part of this migration.

Apply the additive billing and lead-delivery migrations before using the new pages. Reuse the application's existing Stripe credentials and signed webhook endpoint. Its event subscription must include `checkout.session.completed`, `checkout.session.expired`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `invoice.paid`, `invoice.payment_failed`, `customer.subscription.created`, `customer.subscription.updated`, `customer.subscription.deleted`, `customer.updated`, `charge.refunded`, `refund.updated`, `refund.failed`, `charge.dispute.created`, `charge.dispute.updated`, `charge.dispute.closed`, and `radar.early_fraud_warning.created`. Existing family/prepaid event subscriptions remain required. Tax collection is not newly enabled by these package prices; Stripe Tax requires the account's tax setup and registrations to be verified separately.

## Data and access

- Categories are fixed keys in `PartnerOptions`: meal delivery, pharmacy pickup or delivery, home safety improvements, and estate planning and wills.
- Coverage combines one or more US states with either statewide coverage or specific cities, counties and ZIP codes entered as text. This is searchable profile information, not automated geographic matching.
- Only admins can access the directory or update status/internal notes. Partner components recheck role and account access and always retrieve the profile from the authenticated user.
- All signup fields are validated again on submission. Duplicate sign-in email addresses are rejected. Website links accept only HTTP(S).
- The additive migration `2026_11_17_000100_create_partner_profiles_table.php` must be applied before using these pages. No existing lead data is changed.

## Verification

`PartnerCreditGrantTest`, `Admin/PartnerAccountToolsTest` and `Admin/PartnerImpersonationTest` cover manual grant permissions, retries, audit fields, credit spending, account switching, safe return and access revocation. Keep the existing partner billing/delivery tests passing. The account-tools deployment smoke checks a complete release and rejects missing credit service, credit migration and impersonation middleware dependencies. Browser checks should use fictional local partners to grant credits, verify the balance, enter the partner workspace and return to the same admin profile panel.

`node --test tests/JavaScript/partner-session-handoff.test.mjs` verifies that native account switches ignore only stale navigation-refresh expiry responses while the old page is leaving. Normal session expiry, action failures and other Livewire components retain their usual handling.

CRM checks are in `PartnerCrmServiceTest` and `PartnerCrmWorkspaceTest`, including upgrading existing deliveries, preserved claims, isolated account access, manual entry without credit use, stage/history changes, due dates and board/list pagination. `tests/Deployment/partner-crm-manifest-smoke.sh` checks that the current release rejects missing CRM model/helper/migration dependencies. Browser checks should include manual create/edit, stage drag and dropdown changes, notes, dates, source filters, dashboard links and keyboard/mobile use.

Run the partner management, workspace, billing and lead-delivery feature suites, the family billing regressions, and `npm run build`. Browser review should cover signup, profile editing, directory delivery, dashboard/package pricing, lead filtering/details, billing failures, and narrow mobile layouts. Use an isolated preview database with fictional records and Stripe bypass; payment tests mock the provider.

Before committing changes to the shared dashboard, routes or authentication views, run `bash deploy.sh --check-prepaid-release "$PWD"`. If a reviewed change affects the prepaid source manifest, follow [local manifest maintenance](../deployment/zero-downtime-deployments.md#local-manifest-maintenance) and commit the refreshed manifest with the source changes.
