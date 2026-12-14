# Customer Success and prepaid care rollout

Status: implemented locally; deployment is performed by the owner after the reviewed changes are committed and pushed to master.

## Deployment

Do not deploy an uncommitted checkout. On an existing atomic server whose active driver predates automatic handoff, run this once after the reviewed fix is on master. Fetch the deployment mirror’s upstream directly: active release clones have the local mirror as their origin, so fetching inside the active checkout can retrieve the previous driver again. The bootstrap extracts the selected script to a private temporary file without overwriting the active release.

```bash
(
  set -eu
  repo=/var/www/homecare-deploy/repository.git
  git --git-dir="$repo" fetch --prune origin '+refs/heads/master:refs/heads/master'
  revision="$(git --git-dir="$repo" rev-parse --verify 'refs/heads/master^{commit}')"
  driver="$(mktemp /tmp/homecare-deploy.XXXXXX)"
  trap 'rm -f -- "$driver"' EXIT
  git --git-dir="$repo" show "$revision:deploy.sh" > "$driver"
  HOMECARE_EXPECTED_COMMIT="$revision" bash "$driver"
)
cd /var/www/homecare
./deploy.sh --status
php artisan care-hours:health --json
```

After this release is active, use `cd /var/www/homecare && ./deploy.sh` normally. The driver captures one fetched commit and hands execution to that commit’s verified driver while keeping the deployment lock. It does not fetch a second time or relax manifest checks.

Use the existing production runtime setup described in [Atomic Production Deployments](zero-downtime-deployments.md). The driver applies the migration and prepares configuration, routes, views, assets and workers. No agent production access is needed.

Prepaid purchases, gift purchases and contributions already default to public access in this release. No separate activation command is required. Existing pauses remain authoritative: CARE_HOURS_PUBLIC_ENABLED and CARE_HOURS_PRIVATE_PILOT_ENABLED must both resolve to true (both default true when absent); enrollment, sales, contributions and welcome-bonus switches retain their own pauses. The driver does not edit the shared environment. If an intentional pause exists, the owner must decide whether to remove it before redeploying. Legacy CARE_HOURS_ENABLED / CARE_HOURS_GIFTS_ENABLED flags do not control this public release.

The new migration adds durable staff management, internal audit records, manual credit records and staff conversation read state; it allows credit lots without an online purchase. Do not reverse this migration. The matching driver rejects retained releases missing these dependencies, because older code cannot preserve customer silence or settle offline credits safely. Repair forward after the first activation; rollback becomes available only to another compatible release with matching prepaid exposure settings.

## Staff access

The workspace is at **/admin/customer-care**, under **Work queues → Customer Success** or **All tools → Care operations → Customer Success** for admins. Gift purchases and prepaid hours are grouped under **All tools → Communications & money**. SDRs use the **Customer care** menu; dedicated Customer Success staff have their care tools in the main navigation. Active admin and SDR accounts already have access. Dedicated Customer Success accounts use the customer_success role and land directly in the workspace.

To prepare a new staff login, run this interactively after deployment:

```bash
php artisan customer-care:create-user teammate@example.com --name="Teammate Name"
```

The command prompts for the initial password without echoing it and sends no email. It refuses to convert an existing customer account or revive revoked/blocked staff. Existing eligible staff retain their role and password. Give the teammate their login through your normal secure onboarding process. No real staff accounts are created by deployment.

Customer Success has customer search/account preparation, manual prepaid credits, managed requests and read-only gift purchase status. Refunds, claim secrets, payment recovery and broader administrator billing controls remain in the existing admin area.

## Fast request and caregiver actions

Admins and Customer Success can use **Edit request** and **Remove caregiver** directly from `/admin/customer-care/requests/{id}`. The request list includes customer-managed requests too. These actions do not require taking over a request and do not change its customer notification policy. The existing explicit takeover action remains under Customer notification settings.

Edits use one panel and one Save. Posted and hired requests keep their status and assignment. Care details flow through to active/upcoming visits and future recurring visits; completed visits keep their history. Unchanged past dates do not block care-detail corrections. Visit rows offer **Edit visit**, with **This visit only** or **All upcoming visits with this caregiver** for recurring care. Schedule changes apply immediately, with overlap checks and existing funding reconciliation. Shared-care assignments for other days remain assigned.

Caregiver removal takes one confirmation in the panel, with an optional note. Scheduled visits reopen for replacement; the recurring scope can release one visit or the caregiver's upcoming agreement. **End visit & reopen care** completes active care at the current time, retains worked minutes and existing funding for hours review, and opens the remaining scheduled time for replacement. Ending an active recurring agreement also opens a separate remainder-of-today request, linked in the success message. No recorded care or earned payment is erased. Already-completed visits use the existing hours review tools.

Current staff access and booking ownership are rechecked on every action. Stale edit forms cannot overwrite later changes. Audits are automatic. The tests use fake external delivery; browser checks use their own guarded SQLite database:

```bash
php vendor/bin/phpunit tests/Feature/CustomerCare/CustomerCareQuickActionsTest.php tests/Feature/Admin/StaffCaregiverRemovalTest.php
npm run build
npx playwright test --config playwright.customer-care-actions.config.ts
```

## Removing a request

Admins and Customer Success use **Remove request → End care & remove request** on a managed request. One confirmation closes the posting and invitations, ends all linked recurring schedules (including shared care), cancels unstarted visits, and stops running visits with their recorded hours intact. The note is optional. Old unfinished visits and outstanding reviews do not block removal. Affected caregivers are informed; the family receives no notification. Other SDR accounts retain the existing guarded archive action.

Unused prepaid reservations are returned through the ledger. Unused card authorizations are released by a retryable queue job; captured payments remain for financial review. Funding associated with disputed hours or an open time correction remains attached for review. Archived visits are excluded from automatic timesheet approval. Removal does not approve hours, resolve disputes, refund completed care, or erase financial history.

Removal archives the request from active staff lists. Visit, payment, conversation, and audit records are retained. **Archived requests** is available on the workspace and each family account. **Restore request** returns it to those lists for hours/payment review without reopening the posting, restarting recurring care, or notifying the family. The existing `staff_archived_at` column is reused; this action needs no new migration.

## Team workflow

1. Find a customer, or prepare an account without sending an invitation.
2. Record offline payment hours, amount received in USD, a payment reference and a reason. Credits have an immutable staff audit trail. The same family/payment reference or form submission cannot add hours twice. Credits do not create a Stripe charge or send a receipt. They also do not deposit the offline funds into Stripe; existing caregiver payouts need available platform funds.
3. Create a request, save a draft or post it immediately. Requests remain owned by the customer's family account and retain the actual staff creator. Staff creation does not record customer acceptance of terms.
4. Search/invite eligible caregivers, review and shortlist applicants, or record a placement agreed with a caregiver. Use the same hire review and card/prepaid selector as the family. Saved-card hiring uses the family account’s existing payment method and authorization flow. Existing screening and work-eligibility rules apply.
5. The request page follows the family workflow from finding caregivers through hiring. Booked visits use the same family view for hours, changes and support. The care team toolbar contains Edit, Remove, Messages, Internal notes, Prepaid hours, and Visit tools / Recurring care. Visit tools retain offline placement, actual-time recording, disputes and recurring plan pause/resume/end, schedule proposals and extra visits. Open an individual visit to use its family view. Staff actions keep the real staff author and the selected family’s payment details. Staff cannot accept family terms.
6. Use the workspace's caregiver reply inbox and attention queue for follow-up. Opening Messages updates staff read state without marking it read for the customer. Recurring-visit conversations are grouped into the originating request.

### Booking the same caregiver again

On an approved, completed one-time visit, select **Book [name] again**. SDR, Customer Success and admin users can do this for a family the team manages. Check the copied details, select a future date, start time and duration, and edit the message if needed. For a weekly request, select **Repeat weekly** and include the first visit’s weekday. All selected days use the same time and duration.

Sending the invitation creates a private, staff-managed request for that family. The previous visit stays unchanged. After the caregiver accepts, open the new request to review the offer and confirm the hire and payment method.

### Recording a family review

In **Visit tools** or **Recurring care**, find the correct caregiver and date under **Visits & follow-up**. Customer Success and admins can select **Record family review** after hours are approved on a completed, undisputed visit. Each visit can have one family review, even if several people manage the family account.

Choose phone, text or email, enter the family's explicit star rating and optionally their own words, and confirm permission to share. Use **Internal notes** for private feedback or follow-up if permission or a rating is missing. The caregiver sees the usual family review and notification. The profile includes the rating in its average and count. Staff identity, channel and permission stay in team activity. Recording a review does not change hours or payment.

### Hiring after the request schedule changes

Open the caregiver's hire review in the Customer Success workspace. For recurring applications, the review shows the current available days, hours, first visit and price. If the schedule differs from the application, an informational notice asks staff to confirm the dates and times with the caregiver by text or phone. After that conversation, click **Confirm hire**. The caregiver does not need to resubmit their application. The current offer and staff confirmation are saved in the audit history as part of the hire.

The review retains the caregiver's selected weekdays that are still available. If the request moved entirely to different weekdays, it shows the current available days instead; check the displayed schedule with the caregiver before confirming. Days assigned to another caregiver are excluded. If the request changes again while the review is open, confirmation refreshes the schedule for another review before hiring.

This confirmation is available only through authorized staff access to a managed request. Family hiring retains the application schedule checks. A withdrawn application, an unavailable caregiver, a schedule conflict, no future visits, or a payment problem still requires resolution; confirming a schedule change does not override those conditions.

Managed requests suppress customer email, in-app/database and broadcast notifications at creation and queued delivery. The setting follows future recurring visits. Taking over an existing request suppresses future messages, including queued messages; already delivered communications cannot be recalled. Customer login/security notifications and unrelated requests are unchanged. This is notification suppression, not hiding account records from their owner.

Customer Success uses the family’s existing hiring, Stripe confirmation, and card capture handlers. There is no separate CS card-charging system. Selecting card uses the family account’s saved method; selecting care hours uses its prepaid balance. Staff can approve card-funded visits, retry authorization, review time corrections, and cancel visits through the existing payment services. Taking over a request preserves its existing payment method. Provider-required verification and finalized payment adjustments retain the same behavior as the family flow. Notification suppression covers application messages; it does not control messages from a bank or payment provider.

## Owner verification after deployment

- Sign in with an existing admin/SDR or the newly prepared Customer Success account and open /admin/customer-care.
- Confirm the new customer, request, credit and gift-status pages load.
- Confirm care-hours:health reports the expected public settings and healthy payment configuration.
- Verify gift purchase, buyer email verification, receipt delivery and redemption with your deployed mail/payment setup when ready. Local tests use captured mail and payment stubs and do not prove live inbox delivery or provider availability.

Local validation covers staff authorization, duplicate-credit protection, card/prepaid hiring and settlement, saved-card ownership, confirmation isolation, recurring changes, queued notification suppression, isolated staff inbox state and preservation of existing customer/payment workflows. Desktop/mobile browser checks use a separate SQLite fixture with provider calls disabled.

## URL directory

These URLs are derived from the application routes and the production hostname in the checked-in Nginx configuration. They have not been opened or checked on production. New routes become available after deployment. Sign in at [carelolo.com/login](https://carelolo.com/login).

There is no standalone /admin landing page; use [the dashboard](https://carelolo.com/dashboard) or the workspace links below.

| Page | URL | Access |
| --- | --- | --- |
| AI support overview | [admin/ai-support](https://carelolo.com/admin/ai-support) | Admin |
| AI support activity | [admin/ai-support/activity](https://carelolo.com/admin/ai-support/activity) | Admin |
| AI knowledge library | [admin/ai-support/knowledge](https://carelolo.com/admin/ai-support/knowledge) | Admin |
| Create knowledge entry | [admin/ai-support/knowledge/create](https://carelolo.com/admin/ai-support/knowledge/create) | Admin |
| AI support pilots | [admin/ai-support/pilots](https://carelolo.com/admin/ai-support/pilots) | Admin |
| Redirect to AI support settings | [admin/ai-support/readiness](https://carelolo.com/admin/ai-support/readiness) | Admin |
| AI support settings | [admin/ai-support/settings](https://carelolo.com/admin/ai-support/settings) | Admin |
| Care coverage calendar | [admin/analytics/care-coverage-calendar](https://carelolo.com/admin/analytics/care-coverage-calendar) | Admin |
| Caregiver coverage map | [admin/analytics/caregiver-map](https://carelolo.com/admin/analytics/caregiver-map) | Admin |
| Funnel analytics | [admin/analytics/funnel](https://carelolo.com/admin/analytics/funnel) | Admin |
| Usage analytics | [admin/analytics/usage](https://carelolo.com/admin/analytics/usage) | Admin |
| Care assistance applications | [admin/care-assistance](https://carelolo.com/admin/care-assistance) | Admin |
| Admin prepaid balances and operations | [admin/care-hours](https://carelolo.com/admin/care-hours) | Admin |
| Admin gift purchases and management | [admin/care-hours/gifts](https://carelolo.com/admin/care-hours/gifts) | Admin |
| Recurring care plans | [admin/care-plans](https://carelolo.com/admin/care-plans) | Admin |
| Caregiver moderation history | [admin/caregivers/moderation-logs](https://carelolo.com/admin/caregivers/moderation-logs) | Admin |
| Caregiver reviews and screening | [admin/caregivers/reviews](https://carelolo.com/admin/caregivers/reviews) | Admin |
| Content media library | [admin/content/media](https://carelolo.com/admin/content/media) | Content permission |
| Content posts | [admin/content/posts](https://carelolo.com/admin/content/posts) | Content permission |
| Content settings | [admin/content/settings](https://carelolo.com/admin/content/settings) | Content permission |
| Continuous coverage (feature access required) | [admin/continuous-coverage](https://carelolo.com/admin/continuous-coverage) | Admin |
| CRM | [admin/crm](https://carelolo.com/admin/crm) | CRM permission |
| Customer Success workspace / customer search | [admin/customer-care](https://carelolo.com/admin/customer-care) | Admin, SDR, Customer Success |
| Customer Success gift purchase status (read-only) | [admin/customer-care/gifts](https://carelolo.com/admin/customer-care/gifts) | Admin, SDR, Customer Success |
| Customer onboarding directory | [admin/customer-onboarding](https://carelolo.com/admin/customer-onboarding) | Admin, SDR, Customer Success |
| Family acquisition overview | [admin/family-acquisition](https://carelolo.com/admin/family-acquisition) | Admin |
| Family leads | [admin/family-leads](https://carelolo.com/admin/family-leads) | SDR permission |
| Family onboarding records | [admin/family-onboarding](https://carelolo.com/admin/family-onboarding) | Admin, SDR, Customer Success |
| CRM alias | [admin/leads](https://carelolo.com/admin/leads) | CRM permission |
| Admin notifications | [admin/notifications](https://carelolo.com/admin/notifications) | Admin |
| Payment operations | [admin/payments/ops](https://carelolo.com/admin/payments/ops) | Admin |
| Provider outreach AI | [admin/provider-outreach-ai](https://carelolo.com/admin/provider-outreach-ai) | Admin |
| All care requests | [admin/requests](https://carelolo.com/admin/requests) | Admin |
| Record a past visit | [admin/requests/record-past](https://carelolo.com/admin/requests/record-past) | Admin |
| SDR outreach | [admin/sdr-outreach](https://carelolo.com/admin/sdr-outreach) | Admin |
| SMS inbox | [admin/sms](https://carelolo.com/admin/sms) | Admin |
| Support tickets | [admin/support/tickets](https://carelolo.com/admin/support/tickets) | Admin |
| User directory | [admin/users](https://carelolo.com/admin/users) | Admin |
| Voice AI console | [admin/voice-ai](https://carelolo.com/admin/voice-ai) | Admin |

### Individual records

Open the corresponding list or customer page to select a real record. Replace braces with its identifier; gift purchases use the purchase public ID, not its database ID. Content previews additionally require a signed link generated by the app.

| Route | Purpose |
| --- | --- |
| /admin/ai-support/knowledge/{entry}/edit | Edit AI knowledge entry |
| /admin/care-assistance/{application} | Care assistance application |
| /admin/care-hours/gifts/{purchase} | Gift purchase details and admin controls |
| /admin/care-hours/{account} | Prepaid account audit and payment operations |
| /admin/care-plans/{carePlan} | Admin recurring plan details |
| /admin/caregivers/screening/{screeningCase}/audit | Screening audit export |
| /admin/content/posts/{blogPost}/edit | Edit content post |
| /admin/content/posts/{blogPost}/preview | Signed content preview |
| /admin/customer-care/customers/{customer} | Customer details, balance, manual prepaid credit form, request history |
| /admin/customer-care/customers/{customer}/requests/create | Create a managed request for this customer |
| /admin/customer-care/requests/{careRequest} | Manage the complete request workspace |
| /admin/customer-care/requests/{careRequest}/edit | Edit an eligible draft/open request |
| /admin/family-onboarding/{onboarding} | Family onboarding record |
| /admin/requests/recorded-visits/{recordedVisit} | Recorded visit details |
| /admin/requests/{careRequest} | Admin request details |
| /admin/support/tickets/{ticket} | Support ticket |
| /admin/users/{user} | User details |

### Related customer and public pages

| Page | URL |
| --- | --- |
| Prepaid information | [Prepaid care hours](https://carelolo.com/prepaid-care-hours) |
| Gift information | [Care gift cards](https://carelolo.com/care-gift-cards) |
| Buy a gift | [Gift checkout](https://carelolo.com/care-hours/gifts) |
| Redeem a gift | [Gift redemption](https://carelolo.com/care-hours/claim) |
| Customer prepaid balance | [Family care hours](https://carelolo.com/family/care-hours) |
| Buy prepaid hours | [Family prepaid purchase](https://carelolo.com/family/care-hours/buy) |

For manual credits, start in Customer Success, select the customer, then use **Add hours from an offline payment**. The credit endpoint is a POST form action, not a separate page. Contribution links and receipt links are generated for each transaction; do not invent or share their private tokens.
