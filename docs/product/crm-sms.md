# CRM SMS

Open a lead in either `/admin/crm` or `/admin/family-leads` and choose **Send SMS**. **Free text** is selected by default: type directly into **Message** and choose **Send text**. To start from a saved message, select **Use a template**. Switching back to free text keeps your current draft editable. The composer uses the lead's saved phone number and the existing `TWILIO_SMS_FROM` / `TWILIO_PHONE_NUMBER` configuration. Admin, sales, and SDR CRM users can send messages and manage shared templates. Selecting a template copies its text into an editable draft; later template edits and deletion do not change sent messages.

Outgoing text, sender, recipient, sending user, delivery status, errors, and incoming replies appear in the lead activity timeline. The visible timeline refreshes every 15 seconds. The admin SMS console remains available with its existing controls and also displays CRM messages.

Incoming texts use the existing signed Twilio webhook. A uniquely matching normalized lead phone is associated automatically. When multiple leads share a phone, the latest existing CRM SMS conversation determines the lead; ambiguous messages without a prior conversation stay in the admin inbox. Messages to a different sending number are not automatically attached to a CRM lead. Incoming texts generate an email to eligible users whose current role is `admin` or `sdr`. `peverelli.t@gmail.com` is excluded even if it belongs to an admin or SDR account. Accounts and email addresses blocked by staff offboarding are excluded, including when an older queued message reaches the mail transport. Recipient addresses are deduplicated so each address receives one copy. The email includes the message, lead details when matched, phone numbers, timestamp, attachments, a CRM link, and up to ten previous messages. Unknown senders are still emailed.

Duplicate incoming callbacks preserve the original timestamp and do not duplicate timeline entries or completed email notifications. CRM sends have a request key to prevent duplicate submissions. Delivery callbacks retain the latest state even if they arrive out of order or before the send API responds. Existing do-not-contact flags block CRM sending.

Timeouts, server errors, or incomplete send responses are shown as **Awaiting confirmation**, because Twilio may already have accepted the text. CRM retains the original attempt and blocks identical recipient/text retries while its outcome is unknown, including after a reload or from another CRM lead sharing that number. A signed delivery callback resolves the attempt. Only a definite rejection permits an ordinary replacement send; an unresolved attempt needs provider review rather than an automatic resend.

## Photos and attachments

The family/referral CRM, caregiver CRM, and admin SMS inbox display image previews and download cards in their existing message history. Incoming messages containing only media are supported. Notification emails link to the authenticated LoLo attachment endpoint. Historical messages with saved Twilio media URLs also work, provided Twilio still retains the file.

**Add files** accepts up to five JPG, PNG, GIF or PDF files, with a 10 MB per-file and 20 MB combined limit. The composer shows previews, filenames, sizes, upload progress, remove controls, and the delivery method before sending. Text is optional when a file is attached. Photos with a combined size at or below 4.5 MB use MMS. PDFs and larger photo collections use download links valid for 30 days. The complete transport text, including links, must fit Twilio's 1,600-character limit; the form asks the sender to shorten the text when necessary. CRM keeps the original text and attachment cards instead of displaying long download URLs.

Uploaded files and retrieved incoming media use the private local disk under `storage/app/private/crm-sms`. Incoming media is fetched on first open/preview with server-side Twilio authentication, then cached privately. The server verifies the account/message/media URL and bounds download size; credentials never follow a CDN redirect. Media retrieval failures show a retry/resend explanation without losing the message. Staff downloads require current CRM permission for the associated contact; unmatched messages remain admin-only. Recipient links require an unmodified expiring signature and only serve outgoing attachments. MMS fetch URLs expire after two days; recipient document/photo download links expire after 30 days. Staff can still download the retained file after a recipient link expires.

Attachments participate in the existing request-key and uncertain-send safeguards, including retries after a reload. The admin inbox uses these same safeguards. Do-not-contact checks, staff attribution and delivery callbacks remain in place. A failed send retains its draft attachments so staff can correct a definite rejection; uncertain sends wait for provider confirmation.

No additional database migration or messaging provider is needed for attachments. The existing Twilio number must be MMS-capable for picture messages. `APP_URL` must be the public HTTPS application origin so Twilio and recipients can fetch signed outgoing links. Keep the private storage directory persistent across releases (the existing shared-storage deployment does this). PHP-FPM must accept at least 10 MB files and 25 MB POST requests; `public/.user.ini` supplies limits consistent with the existing Livewire allowance. Pool-level `php_admin_value` overrides or disabled user INI support need equivalent server settings. The checked-in Nginx configuration already accepts 25 MB requests. Livewire and form validation still enforce the smaller CRM limits. Confirm MMS send/receive with a staff test phone after deployment; automated verification uses simulated Twilio responses and sends no real messages.

## Deployment

Run `php artisan migrate --force` before serving the updated application. The migration adds SMS templates and lead/message links, and backfills the normalized phone index for existing leads. Use the existing Twilio credentials, Messaging Service, sender number, inbound webhook, and status callback configuration; no new credentials are needed.

Incoming alerts run through `SendIncomingSmsAlert` on the default queue, with five attempts and increasing delays. Keep the application's queue worker running and restart workers with the deployment. Failed email jobs can be retried with the application's normal queue retry workflow. With the synchronous queue driver, delivery happens in the webhook request. No production SMS or email is sent by the automated tests.

## Missing incoming messages

In Twilio's Messaging Logs, open the incoming Message SID and check **Request Inspector**. The inbound URL is `https://carelolo.com/webhooks/twilio/sms`. A `401` response with `Invalid Twilio signature` means the app rejected the request before saving it. Twilio webhook form fields must retain their exact whitespace and empty strings during signature verification; the app exempts only Twilio webhook routes from Laravel's input normalization. Signature verification remains required. `TWILIO_WEBHOOK_BASE_URL`, when set, must match the public origin used by Twilio.

After deployment, an operator can preview and recover missing messages on the application server:

```bash
php artisan sms:sync-inbound --days=7 --dry-run
php artisan sms:sync-inbound --days=7
```

Recovery reads incoming SMS/MMS for the configured account and app number, preserves original timestamps and attachments, and deduplicates by Message SID. It creates inbox and matching CRM activity entries without sending SMS or historical alert emails. One message can also be recovered with `php artisan sms:recover-inbound SM...`. The bulk command returns a nonzero status if any message or page could not be recovered; rerunning is safe. It supports 1–30 days and `--max-pages=1..100` (default 20 pages of 100 records). A page-limit error requires a larger limit or a narrower date window.

With live Twilio credentials and the sender configured, the existing Laravel scheduler runs `sms:sync-inbound --days=3` every five minutes, without overlapping scheduled runs. This catches missed callbacks after short outages. The scheduler must be running; after a longer outage, run a wider manual catch-up. Check the command summary and application warnings for incomplete syncs. Normal signed webhook deliveries still create real-time alerts.

## Verification

- `php artisan test tests/Feature/Admin/CrmSmsMessagingTest.php tests/Feature/Admin/AdminSmsMessagesTest.php`
- `php artisan test tests/Feature/Admin/InboundSmsSyncTest.php tests/Feature/Admin/InboundSmsRecoveryTest.php tests/Feature/Admin/CrmSmsRetrySafetyTest.php`
- `php artisan test tests/Feature/Admin/CrmSmsMediaTest.php`
- `npm run build`
- `npx playwright test --config=playwright.crm-sms.config.ts`

Browser tests use a guarded, separate SQLite database and media directory, simulated Twilio sends/media retrieval, captured emails, and desktop/mobile Edge. They cover template management, personalized and free-text sends, photo/PDF selection and removal, attachment-only messages, incoming image previews, downloads, inbox replies, and viewport overflow.
