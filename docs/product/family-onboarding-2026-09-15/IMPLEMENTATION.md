# Family onboarding implementation

## What is implemented

- Real Livewire wizard at `/family/onboarding`, using the approved centered design.
- Explicit enrollment in regular family registration only. No backfill, invitation enrollment, or inference from missing profiles.
- One database record per family account. Each step saves on Continue / Back; interrupted attempts resume. Revision checks prevent older tabs from replacing newer answers.
- Owner and originating-user authorization on every save. Members and former owners cannot read or modify the enrollment. Ownership transfer exempts unfinished onboarding.
- Signup, login, verification, dashboard and request-creation guards. Account, support and invitation access remain available.
- Final submission atomically saves recipient and address profiles, the submitted snapshot, a welcome-visit request if selected, completion state, and admin email delivery records.
- Both optional answers fill the simple care profile shown in request creation, without copying them into generic care notes. Either answer is enough; blank answers leave the profile optional. Posting with sharing acknowledged makes the same draft ready and attaches its version, preserving other profile details. Revision checks protect edits made elsewhere. Onboarding itself does not mark a profile ready to share.
- First request prefill preserves homepage tasks/schedule and lead context. New-family request edits are saved as Livewire updates arrive; the saved handoff is consumed when the first request is published.
- Morning / Noon / Afternoon with server-side validation at least 24 elapsed hours before the window starts, using `America/New_York` by default. UTC instants preserve daylight-saving behavior independently of the app timezone.
- Phone correction and normalization for text confirmation. Welcome visits remain free one-hour requests, separate from paid care bookings.
- Admin queue at `/admin/family-onboarding`, linked from Acquire families and the existing family-user page. Filters include incomplete forms, visits needing contact, and email problems.
- Admin visibility includes active family accounts without an enrollment, explicitly labeled **Not enrolled**, plus their latest non-system request. Search by name, email (including active invited members), or account ID. Missing records are not treated as completed forms or silently backfilled.
- Staff can record contact, agreed time, confirmation by text, completion, cancellation or unavailability. Changes record actor, timestamp and an account activity event. Recording confirmation does not itself send an SMS; use the existing SMS inbox.

## CRM visibility for website signups

Normal family registration now links one CRM lead to the family account immediately, even when the family did not come through a lead-ad email. New leads use the `website_signup` source and start in **New**. Matching existing family leads by email preserves their original campaign, owner, activity, and follow-up information. Campaign parameters and a tracked landing-page referrer are retained when available; an unknown source is labeled Website signup.

Submitting onboarding adds one readable timeline note containing the submitted answers, updates phone/city/ZIP, and advances early stages (New, Trying to reach, Contacted) to **Qualified**. Callback, nurture, scheduled, terminal, and do-not-contact records keep their staff-managed stage. Requested welcome visits stay unconfirmed; confirming a time in the onboarding admin page advances eligible early/qualified leads to **Assessment scheduled** and records the visit update. Neither event marks a lead Converted. Reconciliation does not reapply an already-recorded transition or overwrite subsequent staff contact edits.

The family CRM shows onboarding progress and supports Website signup, Account created, and Onboarding completed filters. Onboarding answers remain readable in both CRM timelines. Invited family members and caregiver registrations do not create separate family leads.

Staff can manually move a family lead to **Onboarding visit completed**, immediately before **Converted**. This stage records a completed visit without setting the conversion date. It remains eligible for an explicitly queued follow-up call, and onboarding reconciliation preserves the staff-selected stage.

After deploying the additive `family_account_id` migration and new code, run the CRM backfill against existing onboarding records:

```bash
php artisan family-crm:sync-signups --dry-run
php artisan family-crm:sync-signups
```

The command is safe to repeat, reuses matching leads/notes, and sends no registration or campaign emails. It skips closed accounts, exempted onboarding, and records whose original registrant is no longer the owner. It does not create onboarding records for older families who were never enrolled or infer their answers from care requests. Standard CRM follow-up/escalation rules still apply to the resulting leads.

## Admin email delivery

The immutable submitted snapshot supplies every form answer and account contact detail. Emails use the existing operations recipients plus `MARKETPLACE_FAMILY_OPS_ALERT_RECIPIENTS` (default `customer-success@carelolo.com`), with the existing replacement rules and LoLo template. The separate new-family registration alert uses the same combined recipient list. Addresses are deduplicated case-insensitively; other operations alerts retain their existing recipients.

Delivery intents commit with the form; jobs contain only their delivery ID. A scheduled recovery command dispatches pending work if the initial queue dispatch fails. Database claiming and per-submission/per-recipient uniqueness prevent normal duplicate sends. A ten-minute dispatch lease limits redundant queue jobs during an outage.

| Status | Meaning / action |
| --- | --- |
| pending | Waiting for a worker |
| sending | Claimed by a worker |
| accepted | Mail provider accepted the message; inbox delivery is not guaranteed |
| failed | Preparation failure or explicit SMTP rejection; automatic retry with backoff, at most five attempts |
| blocked | Missing recipients or a non-delivering log/array mailer; fix configuration and recovery resumes it |
| unconfirmed | Timeout, interrupted worker, or another uncertain transport outcome; check the provider before staff records acceptance or retries |
| superseded | Replaced a missing-recipient placeholder after configuration was repaired |

Mail content is never written to application logs by the onboarding sender. Capture mailers are blocked instead of logging care notes or claiming a delivery. Staff reconciliation requires a recorded reason. No automated resend of uncertain messages is attempted.

## Deployment and activation

Onboarding is **always on for new normal family registrations** after deployment. There is no enrollment or enforcement feature flag. Existing accounts receive no new rows, and invitation registrations remain excluded. Old `FAMILY_ONBOARDING_ENROLLMENT_ENABLED` / `FAMILY_ONBOARDING_ENFORCEMENT_ENABLED` values are ignored, including `false` values left in `.env` or cached configuration.

1. Deploy the two additive migrations before serving the new code (`php artisan migrate --force`). The second migration expands full-name capacity to match signup's 255-character limit. It preserves that capacity on rollback to avoid truncating names; the preferred display name remains bounded at 80 characters.
2. Verify `MARKETPLACE_OPS_ALERT_RECIPIENTS` and the actual production mail transport.
3. Confirm the queue worker consumes `FAMILY_ONBOARDING_QUEUE_CONNECTION` (default `database`) on the default queue. The job timeout is 60 seconds; queue retry-after must exceed that. Restart workers after deploying job changes.
4. Keep the Laravel scheduler running. `family-onboarding:dispatch-emails` is scheduled every minute with overlap protection. It can also be run manually.
5. On staging, complete normal and invited registrations, verify an existing account, inspect the submitted admin record, and verify a real mail delivery using staging recipients. Automated tests use SQLite and fake mail/transports; no production email was sent during development.
6. Deploy using the standard atomic release process (`./deploy.sh`), which runs migrations, rebuilds cached configuration, and reloads the application. No `.env` activation step is needed.

Rollback uses the standard code-release rollback. Keep schema and saved onboarding data in place. Deploying this release never enrolls older accounts or resets completed accounts.

### Diagnosing a missing admin record

Having a request or a simple care profile does not prove that the onboarding wizard was submitted. The same details can be entered directly in request creation. Earlier releases used an enrollment flag that defaulted off, so families could register without a record. The admin list previously started from enrollment records only, hiding those families entirely; it now starts from family accounts and labels missing records accurately.

Do not fabricate completion records from care requests: they cannot recover a welcome-visit choice, submission time, or original answers. Existing families and invitees remain excluded. Completed forms and profile data commit together in the same transaction; publishing a request does not delete the completed onboarding record.

Configuration:

```dotenv
FAMILY_ONBOARDING_TIMEZONE=America/New_York
FAMILY_ONBOARDING_QUEUE_CONNECTION=database
```

The timezone represents the current operating area. Expanding service into other timezones requires adding location-based timezone resolution before offering visits there.

## Local review

Run `./docs/product/family-onboarding-2026-09-15/local-preview.ps1` from PowerShell. This starts the real app at `http://127.0.0.1:8033` with a separate SQLite database, synthetic users, a separate session cookie and non-delivering mail capture. It does not use the application's usual MySQL database. The setup refuses any other database target.

| Login | Purpose |
| --- | --- |
| onboarding.preview@example.test | New family with unfinished onboarding |
| existing.preview@example.test | Existing family, no onboarding enrollment |
| onboarding.admin@example.test | Admin review and follow-up |

Local-only password for these fixtures: `LoLoPreview!2026`. You can also register a new synthetic family at `/register`. Do not use these fixture accounts or password outside this isolated preview.

The original static design remains available at `/previews/family-onboarding/`; it does not save information.

The isolated preview uses the same seven-option care-task catalog as the main database seeder.

## Validation artifacts

- Automatic-onboarding release: **169 tests / 1,200 assertions passed**, covering registration (including stale disabled settings), login, verification, invitations, account sharing, onboarding, homepage/lead handoff, care requests/profiles, and admin/mail views. Nine browser checks passed across `admin-visibility-qa.mjs` and `profile-handoff-qa.mjs`.
- `tests/Feature/Family/FamilyOnboardingTest.php`: focused authorization, enrollment, persistence, transaction, date/DST, request-handoff, delivery and admin tests.
- `phpunit-onboarding.xml`: 32 focused tests and 181 assertions passed.
- `phpunit-regression.xml`: 126 existing registration, authentication, verification, invitation/account, homepage, lead, request, recipient-profile and admin/mail tests; 910 assertions passed.
- `integrated-qa.mjs`, `admin-qa.mjs` and `integrated-validation.json`: browser checks against the isolated app; screenshots in `screenshots/integrated-*.png`.
- `npm run build`: passed. Existing large-chunk and runtime-font-resolution notices remain; the font files are present and used by the preview.
- Simple-profile handoff correction: 84 tests / 639 assertions passed across `FamilyOnboardingTest`, `CareRecipientProfileTest`, and `CareRequestFlowTest`. Covers the full task catalog, prefilled answers, refresh/skip behavior, optional answers, sharing acknowledgment, reuse of the existing draft, and concurrent edits.
- `profile-handoff-qa.mjs`: browser verification of all seven help choices, both prefilled questions, saved edits after refresh, and mobile layout.

Local verification does not perform production migrations, book real welcome visits, send SMS, or deliver external admin email.
