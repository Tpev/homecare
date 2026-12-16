# Atomic Production Deployments

Status: Current production deployment procedure

Owner: Engineering

Last updated: November 10, 2026

## Outcome

`deploy.sh` builds a complete release while the current application remains live, then switches `/var/www/homecare` to the prepared release atomically. It never runs `php artisan down`. The **first caregiver-screening activation** briefly drains PHP-FPM after the build so approvals completed on old code receive legacy access. Requests during that short cutover may receive a gateway error; it is not a zero-downtime cutover. Subsequent screening deployments use a graceful reload and drain queue/scheduler consumers before switching.

Nginx, the scheduler, queues and voice agent use the stable `/var/www/homecare` path. Screening deployments require an operator-configured runtime hook that stops scheduler triggers, waits for running jobs, drains old queue workers, and verifies resumed workers. The inspected production host uses [the Supervisor and root-cron setup](screening-supervisor-rollout.md). A separate [systemd example](screening-runtime-control.md) is available for hosts with that topology.

## First screening rollout prerequisites

Deliver screening runtime preparation through Git and the two explicit `deploy.sh` modes. `--screening-check <full-Git-revision>` stages reviewed helpers outside the active application and inspects server configuration without changing it. `--screening-setup <full-Git-revision> --confirm-single-host-runtime --accept-existing-supervisor-stop-timeout` applies the separately authorized runtime preparation while keeping the same application release selected. Neither mode runs a deployment, imports datasets, or performs Didit backfill. Use the pinned-revision commands in the [Supervisor rollout runbook](screening-supervisor-rollout.md); do not upload an archive or copy runtime files manually. The new modes must be committed and pushed before those commands can be used on the server.

Install the runtime hook outside the releases at `/usr/local/libexec/homecare-runtime-control`, or set `HOMECARE_RUNTIME_HOOK` to its absolute executable path. Keep the hook and its parent directory operator-owned and unwritable by the web account. Configure the actual full worker/scheduler inventory. Use the Supervisor adapter for the inspected production host; the systemd example requires a timer and direct `queue:work` services. Horizon, remote workers and long-lived `schedule:work` require another adapter. Do not leave duplicate schedulers running.

Screening releases validate their warmed configuration cache before pausing production, including during a manual rollback. The current production contract is `database` / `default`, worker timeout `120`, and `DB_QUEUE_RETRY_AFTER=180` (strictly greater than the timeout). A stale or unsafe cached retry interval aborts activation. The one-time Supervisor setup updates both the shared environment and the existing release's cached retry interval, preserving its compiled-view path and other cached settings. Changing the topology or job timeout requires reviewing the adapter and this deployment check together.

Configure the effective PHP-FPM service to drain requests gracefully. The first-cutover preflight requires `KillSignal=SIGQUIT`, `KillMode=control-group` or `mixed`, `SendSIGKILL=no`, no custom `ExecStop`, and no socket/timer/path activation source. Review the installed unit and its helper commands before applying a drop-in. A typical drop-in for the actual configured FPM unit contains:

```ini
[Service]
KillSignal=SIGQUIT
KillMode=control-group
SendSIGKILL=no
TimeoutStopSec=120
```

Reload systemd after changing its configuration. An unfinished drain fails the deployment before reconciliation; the script never force-kills in-flight approvals. The request pause begins only after old background jobs finish. Long imports can cause the runtime hook to time out before the site is paused, so schedule those separately.

Ensure the deploy, FPM, queue and scheduler identities share the trusted `HOMECARE_WEB_GROUP` (default `www-data`). Private screening directories use `2770`, files `0660`, and group inheritance. Test read/write access as the actual Linux service users before the rollout; the general `775`/`664` storage pass explicitly excludes this subtree. Keep it out of Nginx aliases and public symlinks.

The first rollout follows this order: build and additive migrations while old code runs; drain background writers; gracefully stop FPM; DB-only legacy reconciliation; atomic application switch; durable activation; start FPM and resume the configured runtime; health checks. Profiles activated by old code during the build are included. The permanent activation row prevents repeat deployments from granting legacy access to new caregivers. Neither dataset imports nor `screening:sync --refresh-identities` is called by this flow.

## Release layout

```text
/var/www/homecare -> /var/www/homecare-deploy/releases/<active-release>
/var/www/homecare-deploy/
  repository.git/       local deployment mirror
  releases/             prepared and retained application releases
    <release>/bootstrap/cache/views/  compiled Blade views for that release
  shared/.env           production environment file
  shared/storage -> ... durable uploads, logs, sessions, and framework state
  compatibility/prepaid-care-hours.floor  permanent minimum prepaid contract
  previous -> ...       immediately preceding release
```

The deployment keeps at least five recent releases. It never deletes the active release, the previous release, or a directory containing non-symlinked durable storage.

The deployment root uses `0755`, and its operator-owned `compatibility` directory uses `0750`. The permanent prepaid floor is outside web-writable shared application storage. Back it up and restore it together with the deployment metadata and database. Do not remove it when pruning releases or restoring application files.

Compiled Blade views are stored separately for each release. During `config:cache`, the script sets `VIEW_COMPILED_PATH` to that release's `bootstrap/cache/views` directory; Laravel saves the absolute path in its configuration cache. Subsequent web requests and Artisan commands use that cached path without changing the shared `.env`. Directory ownership and permissions follow the existing `bootstrap/cache` rules so PHP-FPM workers can compile views when needed.

This isolation matters because `view:cache` first runs `view:clear`. Preparing a new release must not clear templates used by the active release. Existing sessions, uploads, application cache and logs remain in shared storage; the legacy shared compiled-view directory is left intact for any previous release that still uses it. Rollback restores the previous release and its own cached view path. Avoid clearing the production configuration cache outside this deployment procedure, because an uncached application falls back to the shared environment's configured view path.

## First deployment

The inspected October 13 server already uses this atomic release layout. Its first screening rollout requires the Git-delivered runtime preparation above before a separately authorized application deployment. The legacy conversion instructions below apply only to a server that has not yet adopted the atomic deployment layout.

The screening check and setup leave the old `/var/www/homecare/deploy.sh` unchanged. After runtime setup is verified and the first screening application deployment is separately authorized, invoke the new Git-extracted driver using the full path recorded during the check:

```bash
(
  set -eu
  screening_driver='<deploy driver path from the successful check>'
  bash "$screening_driver"
)
```

This is a real deployment that fetches the current remote `master`; confirm it contains the intended reviewed application release before authorizing the command. It is not part of the read-only check. Use the active checkout's `./deploy.sh` for subsequent deployments only after a release containing the new driver is active.

If the server still has the legacy in-place deployment script, obtain only the new deployment script first. Do not pull the whole application into the live checkout:

```bash
cd /var/www/homecare
git fetch origin master
git restore --source=origin/master -- deploy.sh
./deploy.sh
cd /var/www/homecare
./deploy.sh --status
```

Fetching does not change the live checkout, and restoring only `deploy.sh` does not alter code or assets served by the application. The new script then prepares the complete latest release away from the live path before the atomic switch.

The first run:

1. copies `.env` to the protected shared directory;
2. establishes a stable shared-storage pointer without copying or recreating production data;
3. builds and validates the new release away from the live path;
4. uses Linux `RENAME_EXCHANGE` to atomically exchange the original directory and the prepared symlink;
5. keeps the original checkout as the previous release and durable-storage owner; and
6. starts/reloads PHP-FPM and resumes the configured runtime before checking Laravel and voice-agent health, following the first-screening drain rules above.

The final `cd` is needed only because the shell that launched the first deployment still has the original directory as its working directory after the atomic exchange.

### First prepaid deployment

The deployment fetches Git; it cannot deploy uncommitted working-tree files. Use a reviewed, committed and pushed release containing the complete feature, all six additive migrations (including request funding preferences), the matching manifest and the updated driver. Include any subsequent access changes in that same reviewed release. This public-launch release enables prepaid care hours, gifts and private-link contributions through the normal deployment, while preserving any existing pauses.

Use the updated driver for the first prepaid deployment. An older already-running `deploy.sh` does not acquire the new checks when it fetches new application code. Use the existing Git-delivery procedure above to obtain only the reviewed driver, or use the matching Git-extracted driver prepared by the screening procedure. Do not pull the whole feature into the live checkout. This one-time driver update cannot be performed by a newer script that has not yet been installed.

Run `./deploy.sh` as usual. The driver fetches the selected branch once, logs the resulting full commit SHA, and builds that immutable commit throughout the run. A later branch update cannot change the release already selected. A failed fetch aborts rather than using an old local branch tip.

Optionally set `HOMECARE_EXPECTED_COMMIT` to a full lowercase SHA when an operator needs an exact release constraint. A malformed value or different fetched branch tip aborts before dependencies, migrations or runtime drains. The optional pin does not select an alternate revision.

The first prepaid candidate may have both `care_hours.enabled=false` and `care_hours.gifts_enabled=false`, retain the exact approved private pilot, or enable the reviewed public family-wallet release described below. The driver checks the newly warmed configuration and refuses missing/malformed settings, other pilot lists, or public exposure under the older recipient-wallet contract. It does not rewrite the shared `.env`. The introduction applies the additive migrations and pins the permanent compatibility floor before switching code. Prepare the compatible recovery procedure described below before deployment.

### Public prepaid launch

Once this release has been reviewed, committed and pushed, run the usual `./deploy.sh`; no manual environment edit or separate activation command is needed. The code sets `care_hours.pilot_only=false`, `care_hours.pilot_emails=[]` and `care_hours.wallet_scope=family`. Family accounts can discover and buy prepaid hours, visitors can buy gifts after email verification, and private contribution links accept outside contributors. Existing card bookings retain their payment method. Existing paid entitlements and financial recovery remain supported if new sales are later paused.

`CARE_HOURS_PUBLIC_ENABLED` is the public release's master pause control and defaults to true when absent. The existing `CARE_HOURS_PRIVATE_PILOT_ENABLED` pause is also honored: both controls must resolve to boolean true for exposure and new gift sales to be enabled. Explicit false or a malformed value on either control keeps sales disabled, including across redeployments. An existing pause is never silently cleared to launch publicly. Legacy `CARE_HOURS_ENABLED`, `CARE_HOURS_GIFTS_ENABLED`, `CARE_HOURS_PILOT_ONLY` and `CARE_HOURS_PILOT_EMAILS` settings do not override the reviewed release configuration.

To pause later, the operator sets `CARE_HOURS_PUBLIC_ENABLED=false` in the protected shared environment and runs the usual deployment. Do not clear/rebuild the active release's cache manually: the deployment preserves each release's compiled-view path. Existing `CARE_HOURS_ENROLLMENT_ENABLED`, `CARE_HOURS_SALES_ENABLED`, `CARE_HOURS_CONTRIBUTIONS_ENABLED` and `CARE_HOURS_WELCOME_BONUS_ENABLED` controls continue to honor their per-action pauses. Deployment itself never rewrites `.env`.

The deployment checker requires boolean exposure flags, a boolean `pilot_only` and a valid email list in every warmed cache. It accepts public exposure for the v2 and v3 family-wallet contracts with `pilot_only=false` and an empty pilot list. The exact former single-family pilot remains valid for retained releases. The older installed v2 driver already invokes the candidate release's checker with `--contract-version 2`, so the original public-launch change requires no separate driver bridge. The existing `--require-disabled` checker argument remains compatible with installed drivers and also recognizes the reviewed public family-wallet release.

On the first public cutover, the preceding pilot cache has different access settings. Manual rollback and automatic failure recovery deliberately refuse that target. If the new release fails after activation, repair forward with the public access settings preserved; do not bypass the check or rewrite the old cache. Once two compatible public releases exist with matching pause and promotion settings, the usual rollback remains available between them. A failure before activation leaves the pilot release selected.

Deploying this code does not create a staging platform or make production accounts use Stripe test mode. Purchases use the payment environment configured on the deployed app. The deployment owner runs the rollout; this runbook does not authorize agent access to the production server or unrequested live purchases. Before inviting the public, verify the normal buyer email-verification/receipt delivery and a paid gift's claim journey using the deployed mail/payment setup; local captured-mail tests do not establish inbox delivery.

### Customer Success and offline prepaid credits

The November 10 release extends the v2 dependency inventory for staff-managed care and offline credit lots. Drivers predating automatic handoff must be bootstrapped once from the deployment mirror’s freshly fetched upstream, as described in the Customer Success rollout. Active release clones point their origin at that local mirror; a fetch inside the active release does not fetch GitHub. Earlier v2 releases lack the new inventory and are not valid rollback targets after activation. See [Customer Success rollout](customer-success-rollout.md) for deployment, staff access and operating instructions.

### Custom caregiver pay

The December 1 custom caregiver-pay release uses compatibility contract **v3**. The normal driver handoff selects the driver from the fetched commit automatically. No new environment variable or feature flag is required. Its additive migration adds nullable overrides, accepted-offer snapshots and pay history; existing requests, authorizations, family rates and caregiver rates are preserved.

Once v3 activation starts, the durable compatibility floor prevents selecting a v1/v2 release, including automatic rollback after a health-check failure. Use a compatible forward repair if the first v3 activation fails; do not remove the floor or roll back the database migration. Later rollback between verified v3 releases remains available when the existing configuration and screening checks also pass. Before activation, a build, migration or cache-warm-up failure leaves the existing release selected.

### Recovering from a stale deployment driver

`Prepaid compatibility: manifest version or inventory is unknown` can mean that the already-running driver knows an older dependency inventory. Fetching new application sources does not replace that process. The compatibility check remains strict: do not edit the manifest or remove the prepaid floor to get past it.

For an existing atomic server still running an older driver, bootstrap the reviewed driver once directly from the deployment mirror’s upstream:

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
```

This fetch is deliberately run against `repository.git`, not against the active release’s local-mirror origin. Subsequent normal deployments use the automatic handoff. `--deploy-selected` is an internal continuation: it requires the inherited lock descriptor and a script matching the captured Git blob; operators should use the normal entrypoint.

## Normal deployment

Once the updated driver is installed, use the usual command:

```bash
cd /var/www/homecare
./deploy.sh
```

The optional `HOMECARE_EXPECTED_COMMIT` constraint is available for both prepaid and legacy releases. Normal subsequent prepaid deployments validate the cached exposure flags and reviewed public or private-pilot access shape. They preserve the public pause, legacy private-pilot pause and existing per-action pauses loaded from the shared `.env`; they neither reopen paused access nor require a manual activation edit. Normal deployment verifies the selected commit’s driver directly from Git and hands execution to it when needed, retaining the same lock and captured commit. The continuation never performs a second fetch or changes the live driver. The private staged script is kept under the operator-owned deployment root for inspection. Rollback uses the current driver and keeps its existing compatibility restrictions.

The script performs these operations in order:

1. acquires an exclusive deployment lock;
2. fetches the selected branch (default `master`) into the local mirror, verifies the expected commit, and hands execution to that commit’s verified driver when the installed driver differs;
3. creates a new inactive release at the captured commit and verifies its prepaid source contract;
4. links the protected `.env` and durable storage;
5. installs production Composer and npm dependencies;
6. builds frontend, hosted Content MCP, and voice-agent artifacts;
7. retains the previous hashed frontend assets for in-flight browser requests;
8. runs database migrations and photo generation while the old release remains live;
9. builds Laravel configuration, route, and view caches inside the inactive release, with a release-specific compiled-view path, and checks prepaid flags in the warmed configuration before activation;
10. validates Laravel routes, migration state, the Vite manifest, the voice binary, and Nginx configuration;
11. drains configured scheduler/queue workers and atomically changes the active symlink, including the first-screening reconciliation and activation when needed;
12. starts/reloads PHP-FPM, resumes verified workers and scheduler, restarts the voice agent, and restarts the Content MCP when its additive systemd unit is installed;
13. checks `https://carelolo.com/up` through local Nginx and the local voice-agent health endpoint, then checks Content MCP health when installed without risking the healthy website release if only MCP is unavailable; and
14. removes only eligible old releases.

Screening releases require the runtime hook; `queue:restart` alone cannot prove old workers have stopped and is not used for these releases. Dataset imports and Didit backfill remain separate commands in the [screening runbook](../caregiver-screening.md).

## Status and rollback

Read the active layout without changing it:

```bash
./deploy.sh --status
```

Return to the immediately preceding application release:

```bash
./deploy.sh --rollback
```

Rollback atomically changes the symlink, gracefully reloads PHP-FPM, restarts the runtime workers, and repeats application/voice health checks plus the optional Content MCP check. It intentionally does **not** reverse database migrations.

For prepaid releases, manual and automatic rollback require the retained target's cached prepaid switches to match the currently active values: `enabled`, `enrollment_enabled`, `sales_enabled`, `contributions_enabled`, `gifts_enabled`, `welcome_enabled` and `pilot_only`. The effective `pilot_emails` set must match too; whitespace, capitalization, duplicates and ordering are normalized before comparison. A rollback must not reopen paused sales, change an authorized promotion or expand pilot access. The check refuses missing, malformed or different values before switching; it rewrites neither cache nor the shared `.env`. If the active cache is damaged or the retained release has different settings, use a reviewed forward release built from the intended shared configuration instead of bypassing the check. Normal forward deployment remains available for this repair.

If a failure happens before the switch, the prior release remains selected and paused services are restored where safe. Failure recovery runs on nonzero exit and INT/TERM, inspects the actual symlink target, and retains failed releases for inspection. If a failure happens after switching, the script drains and returns to a compatible prior release.

**After first screening activation, rollback to pre-screening code is prohibited**, including automatic rollback after a failed health check. That code would bypass new access controls and cannot consume screening jobs. The new release stays selected for repair or a screening-compatible replacement. If the activation command fails after possibly committing, recovery rechecks the durable DB state. An unknown/pending boundary keeps PHP-FPM and background writers paused; fix the database/application error and rerun `deploy.sh` to recover. Do not manually start old code, delete the hook's saved state, reverse migrations or discard audit files. SIGKILL, host failure and reboot cannot be recovered by shell traps; inspect release, DB boundary and persistent hook state before restarting services.

### Permanent prepaid compatibility floor

Before activating the first prepaid-compatible release, the driver atomically records and flushes `compatibility/prepaid-care-hours.floor` with contract `homecare-prepaid-care-hours-v1`. This is deliberately more conservative than counting purchases: **pre-prepaid rollback is prohibited even with sales disabled and before the first sale**. Sampling the database cannot prove that no in-flight payment, webhook, gift claim, reserved hours or payout will create an obligation after the check. The floor does not depend on a feature switch, database availability, current balances, or a later refund.

Manual rollback, automatic failure recovery and forward deployment to an older branch all require a verified compatible target once the floor is pinned. A failed health check on the first prepaid release therefore retains that release for repair; it cannot return to the preceding pre-prepaid release. A failure to flush the floor aborts before the switch, leaves the old release selected, and retains any recorded floor. The next attempt must use compatible code. Prepare and review a prepaid-compatible recovery release or a forward repair procedure **before** the first prepaid deployment. A zero-downtime or automatic return to pre-prepaid code is not promised for this boundary.

The checked-in `docs/deployment/prepaid-care-hours-v1.sha256` contains the fixed inventory and fingerprints of required handlers, payment/ledger/claim/dispute services, the pilot access guard, models, all six prepaid migrations plus the pricing-agreement dependency, recovery commands, scheduler and HTTP routes, gift authentication and rendering dependencies, and the shared family/admin/booking/regular-care integrations. The driver validates paths, version, inventory and normalized text hashes without booting Laravel or querying the database. A marker alone does not establish compatibility. Missing, changed or partial target sources fail before migrations or runtime drains. A retained package without the pilot access guard cannot satisfy the current inventory. The screening checks remain cumulative: satisfying the prepaid contract never bypasses a screening activation restriction.

A missing floor can be reconstructed from an independently verified active prepaid release. With an intact v1 floor, a damaged active source file does not prevent switching to an independently verified v1 repair. Unknown floor contents, unsafe state paths, or a newer/unknown declared contract fail closed; the v1 driver does not guess compatibility. There is no bypass or floor-reset flag. The driver never reverses database migrations, deletes ledger history, clears holds, or changes feature switches.

#### Family wallet contract v2

The family wallet release uses `homecare-prepaid-care-hours-v2`. The manifest remains at `docs/deployment/prepaid-care-hours-v1.sha256` so older installed drivers see the unfamiliar header and reject the release before preparation. The v2 inventory includes the unchanged v1 inventory plus `2026_10_30_000100_create_care_hour_family_wallets.php`. The warmed configuration must explicitly contain `care_hours.wallet_scope=family`; a v1 release uses `recipient` (including older caches where the setting is absent).

Before activating v2, the reviewed driver atomically upgrades and flushes the permanent floor to v2. It never lowers that floor. Every later target, including automatic rollback after a health failure, must be a verified v2 release with matching cached exposure and ownership scope. A v1 repair cannot safely handle pooled family obligations. If first v2 activation fails, repair forward with a verified v2 release. No rollback reverses the additive migration or alters old financial rows.

The currently installed v1-only driver cannot deploy v2 in one invocation: fetching a new script does not replace the script already running. Deliver the transition as two reviewed releases, each using the ordinary `./deploy.sh` command:

1. Publish and deploy a **bridge** containing the new deployment driver/checker, their tests, and a regenerated **v1** manifest. All financial/application sources and configuration must remain at the last recipient-based release. Do not publish the wallet changes to the deployment branch until the operator confirms this bridge is installed.
2. Publish and deploy the **wallet release**, with the additive wallet mapping migration, reviewed family-wallet code, `wallet_scope=family`, and a **v2** manifest. The now-installed bridge driver understands v2 and pins its floor before switching.

The original bridge and family-wallet releases used the private-pilot restriction and shared environment without manual `.env` edits. The later public launch retains the same v2 financial contract. Do not label wallet code v1 to avoid the bridge, remove the floor, or change the manifest header without the matching reviewed behavior. When preparing these releases from concurrent local work, construct the bridge from the last committed application sources plus only the deployment changes; regenerating a v1 manifest over the full uncommitted wallet working tree would be unsafe. `tests/Deployment/prepaid-wallet-bridge-smoke.sh` checks the format transition using the actual prior v1 driver and isolated copies.

These checks protect the supported deployment path, not arbitrary root or operator actions. Do not invoke an older deployment driver, manually retarget the application symlink, restore only an old code tree while discarding the floor, or edit a manifest merely to make an incompatible target pass. Those actions bypass the safety boundary. A future contract version requires an explicitly reviewed driver and migration/recovery plan. Source hashes establish reviewed package integrity, not a proof of business semantics; changes still need their normal tests and review.

#### Local manifest maintenance

The current validation work is local only. The user has explicitly prohibited assistant SSH or production-server access; this document does not authorize such access or request an operator-run server check. Production deployment, filesystem durability, service permissions and server state were not verified by these tests.

Run `php artisan test tests/Feature/Deployment/AtomicDeploymentScriptTest.php` to list all stale sources in one pass. The deployment check stops at the first mismatch. Shared files such as `routes/web.php` and `app/Providers/AppServiceProvider.php` are protected even when a change is unrelated to payments.

Review each changed source for prepaid compatibility and run its relevant tests. In a local checkout containing the intended release sources, use Bash (Git Bash on Windows) to regenerate the manifest. The filename stays the same across contract versions. Read the version from the first line. The deployment never repairs a candidate's manifest automatically.

```bash
manifest=docs/deployment/prepaid-care-hours-v1.sha256
version=$(sed -n '1s/^homecare-prepaid-care-hours-v//p' "$manifest")
bash deploy.sh --prepaid-manifest . "$version" > "$manifest.next" &&
  mv -- "$manifest.next" "$manifest" &&
  git diff -- "$manifest"
```

For routine changes, confirm that only the expected hashes changed. Check the staged diff for unrelated edits and missing sources. Run both checks below before pushing and commit the reviewed manifest with the matching code and driver.

```bash
php artisan test tests/Feature/Deployment/AtomicDeploymentScriptTest.php
bash deploy.sh --check-prepaid-release .
```

Version `4` protects manual payout reconciliation. Earlier versions cover custom caregiver pay (v3), family wallets (v2) and the original bridge (v1). Keep historical inventories stable. The generator rejects downgrades that would omit required protections. The warmed-cache scope check also rejects a family cache under v1. Text fingerprints normalize CRLF to LF for Windows/Linux checkouts. Run the deployment smoke tests when changing the contract or driver.

A deployment-root filesystem must support atomic rename and `sync -f`. Failure aborts activation. The offline Windows harness mocks that durability call and does not establish Linux filesystem or permission behavior.

## Required migration rule

Every migration executed by this deployment must be compatible with both the old and new application release during the short overlap. Use expand-and-contract changes:

1. add new tables, columns, or indexes and deploy code that tolerates both schemas;
2. migrate or backfill data separately when needed; and
3. remove obsolete schema only in a later deployment after no active release uses it.

Do not combine a destructive rename/drop with code that requires the new schema in one deployment. A symlink rollback cannot undo a database migration.

## What users may notice

On normal deployments the website remains available and no maintenance page is enabled. A request already being processed finishes on its existing PHP-FPM worker; new requests use the new release after the graceful reload. The first screening cutover includes the brief request drain described above. Existing sessions and uploads remain in shared storage.

The voice agent and hosted Content MCP are still restarted after the application switch, so an inbound voice or Codex request arriving at that exact moment may see a very short interruption. This does not make the website unavailable. An MCP-only failure is logged as an additive-service problem and does not roll the healthy Laravel release back.

## Configuration

Defaults reflect the previously documented production host; this local audit has not verified its current state. Operators may override them with scoped environment variables such as `HOMECARE_KEEP_RELEASES`, `HOMECARE_FPM_SERVICE`, or `HOMECARE_GO_BIN`. Do not repurpose system environment variables or put secrets in the script; production secrets remain only in the shared `.env`.

## Offline deployment regression check

`bash tests/Deployment/screening-git-delivery-smoke.sh` verifies the check/setup modes against a temporary Git repository with mocked elevation. It checks pinned revisions, matching deployment drivers, private Git staging, argument handling, and refusal paths. No server setup or application deployment is performed by the local test.

`bash tests/Deployment/atomic-deploy-smoke.sh` uses temporary repositories and mocked PHP, npm, Composer, Go, service and health commands. It checks atomic conversion, release-local views, durable sessions/evidence, normal rollback, missing runtime configuration, partial drains, interrupted/failed preparation, uncertain activation, recovery retries, blocked old-code rollback and compatible rollback. It asserts that deployment never invokes imports or Didit backfill. On Windows, directory junctions model directory links and the immutable test `.env` is copied; Unix permission assertions run on Linux only. The real Linux `renameat2` call, systemd services and production account permissions are not exercised by this offline harness.

For a focused check of the ordinary command, `HOMECARE_DEPLOY_SMOKE_FOCUS=plain-prepaid bash tests/Deployment/atomic-deploy-smoke.sh` verifies a complete prepaid deployment without a commit override, preserves the prior live release and durable data during preparation, then rejects an invalid next package and rollback to pre-prepaid code. The default invocation still runs the full failure matrix.

The historical `private-pilot` focus uses the previously shipped `27a5307c` driver with the actual private-pilot configuration from `f030f0a2` and the current checker. It checks automatic activation despite stale legacy settings, exact account access, an unchanged shared environment, and a pause preserved across redeployments and rollback attempts. The `private-pilot-forward` focus checks that installed driver's configuration validation from its original disabled prepaid cache to the enabled pilot. These modes require the referenced Git history and local PHP (`HOMECARE_SMOKE_REAL_PHP` can specify its path); other runtime/provider operations stay mocked.

`HOMECARE_SMOKE_REAL_PHP=/path/to/php bash tests/Deployment/prepaid-public-forward-smoke.sh` verifies the public cutover through the actual already-shipped `6151c795` driver's configuration-validation functions. It uses the actual old and current configuration sources with Laravel's environment parsing, the candidate-owned checker, stale legacy environment values, both master pauses, public redeployment, allowed matching-state rollback and refused pilot/public or paused/unpaused rollback. Cached files and the fixture shared environment must remain unchanged. The test isolates the configuration handoff; full source-manifest integrity and real Laravel cache warming are covered by the separate checks below.

The same harness exercises first prepaid activation with a failed durable flush and failed health check, incompatible manual rollback and forward deployment, missing/unknown floor state, compatible repair of damaged active handlers, and rejection of missing handler, claim-view and migration dependencies. It runs without a commit override by default and also checks invalid/mismatched explicit pins, rejection of unsafe first-introduction cached settings before drains, and refusal of manual/automatic rollback when cached switches differ. `bash tests/Deployment/deploy-selection-smoke.sh` isolates immutable commit selection, optional pins, branch movement and fetch failure using local Git repositories. Its original legacy-only and screening cases remain in the suite. `bash tests/Deployment/prepaid-rollback-state-smoke.sh` isolates floor/contract failures, safe repairs and cumulative screening decisions using small synthetic files. These tests do not deploy an application, access production, or run real migrations, payments or service commands.

`php tests/Deployment/prepaid-release-config-smoke.php` tests the actual cached-config helper, including missing/unreadable/malformed caches, strict boolean flags, disabled or exact-private-pilot first adoption, public exposure only under the family-wallet contract, rejected wider pilot lists, preserved pauses, rejected pilot/public rollback transitions and sanitized error output. It does not boot Laravel or contact a database/provider.

`php tests/Deployment/prepaid-laravel-warmup-smoke.php` runs real package discovery, fresh SQLite migrations, config/route/view caches, route/command/scheduler discovery and the read-only health command in a disposable `tmp/` environment. It verifies the effective public defaults and pause behavior, checks hashes of the main environment/database/bootstrap caches, and disables PHP network functions for the child processes. It uses installed local dependencies; it does not certify a fresh production Composer installation, MySQL behavior, real Linux service control or current production configuration.

`bash tests/Deployment/prepaid-manifest-smoke.sh` copies the current required sources into a disposable local directory, verifies the real checked-in manifest, and proves that a missing shared booking writer, either admin cancellation writer, the shortfall dispute handler, a changed gift-claim handler or an unexpected manifest entry cannot pass the contract. It uses the complete current inventory rather than the small state-machine fixture.

`bash tests/Deployment/screening-runtime-hook-smoke.sh` separately tests the example hook with mock services and a fake cgroup tree. Application tests under `tests/Feature/Screening/ScreeningRolloutTest.php` use an isolated SQLite database to test legacy reconciliation, retries and permanent activation closure.

`bash tests/Deployment/screening-rollout-recovery-smoke.sh` exercises seven isolated recovery cases, including retrying an earlier paused screening release, unknown/committed activation and a symlink swap interrupted before its in-memory flag is set. It sources only deployment function definitions and replaces all service, Artisan and network actions with fixtures.
