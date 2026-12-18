# LoLo investor room

The investor room accepts non-binding indications of interest. It does not collect funds, issue securities or promise an allocation. The initial post-money SAFE Note has a $350,000 target, $8,000,000 valuation cap, 20% discount and $10,000 minimum. Reservations can exceed the target.

## Hosting and investor access

Use the existing Laravel application at `/investor/first` for the initial round, and `/admin/fundraising` for founders. The [provider](../../app/Providers/FundraisingServiceProvider.php) registers both areas in the same deployment. Previously shared `/investors/first` links redirect to the new address. The [Nginx configuration](../../docs/deployment/nginx-carelolo.conf) already forwards these URLs to Laravel. Assets under `/investor/{roundId}/assets` and `/admin/fundraising/assets` use extensionless paths because requests ending in `.js` or `.css` normally go directly to the public directory. Keep module imports extensionless too.

Approved investors see a faint, repeating watermark containing their name and email on the room and supporting documents. This identifies the viewer in screenshots and printed copies. It cannot stop copying or deliberate removal. Keep screenshots with real identities private.

## After a reservation

The investor sees a confirmation and can manage their non-binding reservation in the Overview. The founder receives an alert and can review the investor’s email, amount and optional note in **Reservations**. A change of amount replaces the previous amount. A withdrawal removes the active reservation from the total. Any follow-up, meeting or later agreement is handled separately by the team.

**Schedule a call with the founding team** opens an email draft on the investor’s device. The draft asks for available times and omits the reservation amount, private notes and approval link. The investor must send the email and agree on a time with the team. Set `FUNDRAISING_CONTACT_EMAIL` to the public-facing call request inbox. It defaults to `hello@carelolo.com`.

## Laravel release checklist

- Keep `FUNDRAISING_ENABLED=false` until the release is ready. The [fundraising routes](../../routes/fundraising.php) return 404 by default. Include `resources/investors` and `resources/views/investors` in the application release outside the public web root. No standalone Node server is used in production.
- Run the [fundraising migration](../../database/migrations/2026_12_18_180000_create_fundraising_tables.php) in the normal release process. The initial round `first` starts as a draft with no contacts, questions or reservations.
- Use HTTPS, secure session cookies, a stable application key, shared persistent server-side sessions and shared cache across instances. Configure a working transactional mailer without a log fallback. Test delivery and expiry with an authorized inbox in staging. Disable debug output and redact submitted codes and investor details from request logs.
- Set `FUNDRAISING_FOUNDER_IDS` to a comma-separated list of active administrator IDs. Set `FUNDRAISING_ENABLED=true` and rebuild the configuration cache when ready. An authorized administrator can open `/admin/fundraising` after signing into the app. Review terms, claims, dated metrics and investor copy before opening the draft.
- Set `APP_URL` to the canonical HTTPS origin for email links. With one authorized founder, alerts go to that account’s email. With multiple founders, set `FUNDRAISING_NOTIFICATION_FOUNDER_ID` to the ID of the one active, authorized administrator who should receive alerts. No distribution list is used.
- Run a worker for the configured default queue if using asynchronous delivery. Restart workers after changes to code or configuration. Check failed jobs and application logs for delivery failures. One-time verification codes are sent immediately. The other emails are dispatched after the database commits. With the synchronous driver an unavailable mailer cannot retry automatically.
- Share `/investor/first` only when the round is open. Visitors enter a name and email and verify a single-use code sent to their inbox. A founder must approve each verified request for that round. Returning investors can sign in by email. Investors see aggregate interest and their own records only.
- Closing a round stops new requests, questions and reservations. Approved investors retain read access and can withdraw. Revoking access removes the reservation and stops future requests to the room for that session. Disabling the feature and refreshing the configuration cache hides both areas.

## Notification privacy

The founder receives a dashboard link for each new verified request and each new or changed reservation amount. A repeat login, duplicate submission, note-only edit or withdrawal sends no alert. The emails omit investor names, email addresses, amounts, notes and questions. Opening the dashboard requires an active staff account on the founder list.

Approving a request sends the investor a link to the round’s sign-in page. The URL contains no credential or investor ID. The original verified session can open the approved round. A different browser must verify an approved email address using a six-digit code that expires after ten minutes. Approval is rechecked when opening the room, requesting its materials or submitting an action. Revocation prevents further requests, but cannot retract copies of content already seen.

## Local review

Run `node resources/investors/serve.mjs` with Node 22 to inspect the [main Overview](http://127.0.0.1:8731/#overview/first) or [access form](http://127.0.0.1:8731/#access/first). This loopback-only design harness stores changes in the browser. Use fictional details only. Local activity is never imported into Laravel. Keep the harness off public networks.

The Overview, traction view and operating summary share a founder-reported [snapshot](./content.js) from mid-December 2026. Q4 is reported to date. The 84.62% measure combines customers with multiple visits and customers who arranged recurring care. The Meta Ads figures are costs per lead. The weekly customer figure is a separate average across the business. There is no live connection to the care database or ad account.

## Overview and sources

The [seven sections](http://127.0.0.1:8731/#overview/first/summary) and their source links are in [overview.js](./overview.js). Founders review the same content with the reservation action disabled. The target amount comes from the selected round.

The [market section](http://127.0.0.1:8731/#overview/first/market) separates published industry revenue, estimated care recipients and a fixed illustration of LoLo’s billings.

[IBISWorld](https://www.ibisworld.com/united-states/market-size/home-care-providers/1579/) estimates U.S. home care provider revenue of $191.6 billion in 2026, up 3.9% that year and 6.7% annually over 2021–26. [Its coverage](https://www.ibisworld.com/united-states/industry/home-care-providers/1579/) includes nursing, hospice and personal assistance. [Mordor Intelligence](https://www.mordorintelligence.com/industry-reports/united-states-home-healthcare-market) includes equipment and software in its $131.36 billion U.S. home healthcare estimate for 2026. These studies measure different markets. Neither revenue estimate enters LoLo’s billing calculations.

The U.S. population aged 65+ increased from 47,732,480 in [2015](https://data.census.gov/table/ACSDT1Y2015.B01001?g=010XX00US) to 64,775,018 in [2025](https://data.census.gov/table/ACSST1Y2025.S0103?g=010XX00US). This is demographic context only.

[Health Affairs, Exhibit 1](https://www.healthaffairs.org/doi/10.1377/hlthaff.2024.00978) provides the 2022 survey estimates for the first two tiers. The sample includes people in community and residential care settings, excludes nursing homes and does not isolate families paying privately. The survey measured use of care in the previous month.

| U.S. market | Basis | People |
|---|---|---:|
| TAM | Adults 65+ receiving family or unpaid help with daily activities | 12.6 million |
| SAM | 14.6% of that group also received paid help | About 1.84 million |
| SOM | Long-term scenario across 387 U.S. metro areas at the assumed Triangle booking rate | 56,776 weekly customers |

### National net revenue scenario

The $3 million annual family billing assumption for the Triangle is a planning hypothesis. We use the Raleigh-Cary (235,319 residents aged 65+) and Durham-Chapel Hill (119,901) metropolitan areas for a total of 355,220. Each weekly customer books five hours for 52 weeks at [LoLo’s standard $31 family invoice rate](https://carelolo.com/legal/payment-terms-and-cancellation-policy). At $8,060 per year that represents about 372 weekly customers, or 1.05 per 1,000 residents aged 65+.

To reproduce the population counts, join the 2025 American Community Survey one-year [B01001 estimates](https://www2.census.gov/programs-surveys/acs/summary_file/2025/table-based-SF/data/1YRData/acsdt1y2025-b01001.dat) to the [geography file](https://www2.census.gov/programs-surveys/acs/summary_file/2025/table-based-SF/documentation/Geos20251YR.txt) by GEO_ID. Keep U.S. metro areas (summary level 310, names ending in “Metro Area”, 50 states and DC). Exclude Puerto Rico and micropolitan areas. Sum B01001 estimates E020–E025 and E044–E049 for each of the 387 distinct metros. The Triangle uses metro IDs 39580 and 20500. Rank metros by 65+ count in descending order and sum the top 50, top 100 and all metros independently.

| Coverage | Residents 65+ | Weekly customers | Annual family billings | Annual net revenue |
|---|---:|---:|---:|---:|
| Triangle | 355,220 | 372 | $3M | $660K |
| Top 50 metros | 33,119,733 | 34,704 | $279.7M | $61.5M |
| Top 100 metros | 41,031,659 | 42,994 | $346.5M | $76.2M |
| All 387 metros | 54,184,477 | 56,776 | $457.6M | $100.7M |

Annual billings = $3 million × area population aged 65+ ÷ 355,220. Annual hours = billings ÷ $31. LoLo net revenue = annual hours × $6.82. Calculations retain full precision until display. The implied share of SAM (3.1%) is a comparison with the 2022 survey, independent of the population scaling calculation. Each row is a separate scenario, so the amounts cannot be added.

The model assumes uniform demand, pricing and caregiver availability across metro areas. It is separate from the December 2027 target of 500 weekly customers. The national case requires about 283,879 hours of weekly staffing. At $6.82 in modeled net revenue per hour, or 22% of $31, LoLo would earn $100.7M in annual net revenue. The $457.6M in annual family billings would equal about 0.24% of IBISWorld’s $191.6B industry revenue estimate for 2026. This comparison illustrates scale. The broader industry includes nursing and hospice services.

## Checks

### Full local flow with two browser sessions

Start a fresh isolated server from the repository root in PowerShell. Use this router only on loopback. It creates a private SQLite database, session directory and inbox under `.tmp`. It uses Laravel's array mailer and the normal investor verification controller. No email leaves the test process.

```powershell
$env:LOLO_INVESTOR_TEST_ID = [guid]::NewGuid().ToString('N')
php -S 127.0.0.1:8732 -t public tests/investors/laravel-router.php
```

In another terminal, run `node tests/investors/laravel-flow.mjs` against the empty draft. The test signs in, opens the round, requests and verifies access, approves the request, checks the minimum and confirms the reservation in both browser sessions. Screenshots are saved in `.tmp/investor-flow`.

To try it by hand, sign in at [staff login](http://127.0.0.1:8732/login) with the isolated fixture account `founder@example.test` and `LocalRound-777`. The login leads to [fundraising](http://127.0.0.1:8732/admin/fundraising). Open the round if still in draft. In another browser profile use [investor access](http://127.0.0.1:8732/investor/first) and a fictional address. Retrieve the code from the [test inbox](http://127.0.0.1:8732/_test/inbox) in a second tab of the same investor session. Refresh the founder dashboard, approve the request, then click **Check access** in the investor session. After reserving, refresh the founder dashboard and open **Reservations**.

Refresh the test inbox in the founder session for request and reservation alerts, and in the investor session for the approval email. Notices are retained for one hour. The test inbox displays simulated verification codes in the requesting session, so use only fictional accounts. The inbox is confined to this local server. Delivery to real inboxes must be tested separately in staging.

Stop the server with Ctrl+C. Generate a new test ID before running the automated flow again. The test routes and account are available only on this isolated server.

### Regression suites

Run `php artisan test tests/Feature/Fundraising` for route permissions, verification, approvals, privacy and round behavior. These tests use an in-memory SQLite database and simulate mail delivery.

Run `node --test tests/investors/model.test.mjs tests/investors/preview.test.mjs` for the investor interface. The browser tests use the project's Playwright Chromium installation and start a temporary server on a free local port.
