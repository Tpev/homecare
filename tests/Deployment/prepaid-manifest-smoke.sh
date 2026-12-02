#!/usr/bin/env bash
# Full current inventory validation in an isolated local copy. No app is booted.
set -Eeuo pipefail
PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TEMP_ROOT="$(cd "${TMPDIR:-/tmp}" && pwd -P)"
SANDBOX="$(mktemp -d "$TEMP_ROOT/homecare-prepaid-manifest.XXXXXX")"
SANDBOX="$(cd "$SANDBOX" && pwd -P)"
cleanup() {
  local resolved
  resolved="$(cd "$SANDBOX" && pwd -P)"
  [[ "$resolved" == "$SANDBOX" && "$resolved" == "$TEMP_ROOT"/homecare-prepaid-manifest.* ]] || exit 1
  rm -rf -- "$resolved"
}
trap cleanup EXIT
awk '/^case "\$MODE" in/ { found=1; exit } { print } END { if (!found) exit 2 }' \
  "$PROJECT_DIR/deploy.sh" > "$SANDBOX/functions.sh"
source "$SANDBOX/functions.sh"
fixture="$SANDBOX/release"
version="$(prepaid_manifest_contract "$PROJECT_DIR")"
while IFS= read -r path; do
  [[ "$path" != /* && "$path" != *..* ]] || exit 1
  mkdir -p "$(dirname "$fixture/$path")"
  cp -- "$PROJECT_DIR/$path" "$fixture/$path"
done < <(prepaid_compatibility_files_for_version "$version")
mkdir -p "$fixture/docs/deployment"
cp -- "$PROJECT_DIR/$PREPAID_MANIFEST" "$fixture/$PREPAID_MANIFEST"
[[ "$(prepaid_release_version "$fixture")" == "$version" ]]

reject() {
  if prepaid_release_version "$fixture" > "$SANDBOX/rejected.log" 2>&1; then
    printf 'Incomplete or changed prepaid package unexpectedly verified.\n' >&2; exit 1
  fi
  grep -q "$1" "$SANDBOX/rejected.log"
}
rm -- "$fixture/app/Livewire/Family/ManageCareRequest.php"
reject 'ManageCareRequest.php'
cp -- "$PROJECT_DIR/app/Livewire/Family/ManageCareRequest.php" "$fixture/app/Livewire/Family/ManageCareRequest.php"
rm -- "$fixture/app/Livewire/Admin/CareRequestShow.php"
reject 'CareRequestShow.php'
cp -- "$PROJECT_DIR/app/Livewire/Admin/CareRequestShow.php" "$fixture/app/Livewire/Admin/CareRequestShow.php"
rm -- "$fixture/app/Livewire/Admin/CareRequestsIndex.php"
reject 'CareRequestsIndex.php'
cp -- "$PROJECT_DIR/app/Livewire/Admin/CareRequestsIndex.php" "$fixture/app/Livewire/Admin/CareRequestsIndex.php"
rm -- "$fixture/app/Services/CareHours/PrepaidShortfallDisputeService.php"
reject 'PrepaidShortfallDisputeService.php'
cp -- "$PROJECT_DIR/app/Services/CareHours/PrepaidShortfallDisputeService.php" "$fixture/app/Services/CareHours/PrepaidShortfallDisputeService.php"
rm -- "$fixture/app/Services/CareHours/CareHourEligibilityService.php"
reject 'CareHourEligibilityService.php'
cp -- "$PROJECT_DIR/app/Services/CareHours/CareHourEligibilityService.php" "$fixture/app/Services/CareHours/CareHourEligibilityService.php"
rm -- "$fixture/app/Services/CareHours/CareHourAccess.php"
reject 'CareHourAccess.php'
cp -- "$PROJECT_DIR/app/Services/CareHours/CareHourAccess.php" "$fixture/app/Services/CareHours/CareHourAccess.php"
rm -- "$fixture/database/migrations/2026_10_26_000100_create_care_hour_request_preferences.php"
reject '2026_10_26_000100_create_care_hour_request_preferences.php'
cp -- "$PROJECT_DIR/database/migrations/2026_10_26_000100_create_care_hour_request_preferences.php" "$fixture/database/migrations/2026_10_26_000100_create_care_hour_request_preferences.php"
printf 'incompatible replacement\n' > "$fixture/app/Http/Controllers/CareHours/GiftClaimController.php"
reject 'GiftClaimController.php'
cp -- "$PROJECT_DIR/app/Http/Controllers/CareHours/GiftClaimController.php" "$fixture/app/Http/Controllers/CareHours/GiftClaimController.php"
for path in app/Services/Notifications/CustomerCareNotificationPolicy.php app/Services/CareHours/ManualCareHourCreditService.php database/migrations/2026_11_10_000100_add_customer_care_management.php; do
  rm -- "$fixture/$path"
  reject "$path"
  cp -- "$PROJECT_DIR/$path" "$fixture/$path"
done
if (( version >= 2 )); then
  # Staff invitation discovery and caregiver browsing depend on the distance
  # service, bundled ZIP data and views. Partial delivery must fail closed.
  for path in \
    app/Services/Marketplace/CaregiverDistanceFilter.php \
    resources/geo/us-zcta.csv \
    resources/views/livewire/customer-care/partials/caregiver-distance-filter.blade.php \
    resources/views/livewire/customer-care/partials/caregiver-distance-empty.blade.php \
    app/Livewire/Caregiver/Concerns/FiltersCareRequestsByDistance.php \
    resources/views/livewire/caregiver/partials/request-distance-filter.blade.php; do
    rm -- "$fixture/$path"
    reject "$(basename "$path")"
    cp -- "$PROJECT_DIR/$path" "$fixture/$path"
  done
  # The shared signed-event endpoint must retain its partner billing dependencies.
  for path in app/Services/Partners/PartnerBillingService.php app/Services/Partners/PartnerStripeGateway.php database/migrations/2026_11_18_000100_create_partner_billing_tables.php; do
    rm -- "$fixture/$path"
    reject "$(basename "$path")"
    cp -- "$PROJECT_DIR/$path" "$fixture/$path"
  done
  # Gift controllers, purchase reconciliation and the scheduler now require this
  # additive analytics/notification package. Reject partial release deliveries.
  for path in \
    app/Console/Commands/DispatchGiftOps.php \
    app/Jobs/SendGiftOpsNotification.php \
    app/Models/CareHourGiftEvent.php \
    app/Services/CareHours/GiftFunnelRecorder.php \
    app/Services/CareHours/GiftFunnelReport.php \
    app/Services/Ops/GiftOpsDelivery.php \
    database/migrations/2026_11_23_000100_create_care_hour_gift_events.php \
    resources/views/care-hours/admin/gift-funnel.blade.php; do
    rm -- "$fixture/$path"
    reject "$(basename "$path")"
    cp -- "$PROJECT_DIR/$path" "$fixture/$path"
  done
fi
if (( version >= 3 )); then
  for path in app/Services/Payments/ShiftEarningsTransferService.php app/Support/CaregiverCompensation.php database/migrations/2026_12_01_000001_add_shift_caregiver_pay.php resources/views/customer-care/caregiver-pay-guide.blade.php; do
    rm -- "$fixture/$path"
    reject "$(basename "$path")"
    cp -- "$PROJECT_DIR/$path" "$fixture/$path"
  done
  if print_prepaid_manifest "$fixture" 2 > "$SANDBOX/downgrade-manifest" 2> "$SANDBOX/downgrade.log"; then
    printf 'Custom caregiver pay was mislabeled as v2.\n' >&2; exit 1
  fi
  [[ ! -s "$SANDBOX/downgrade-manifest" ]]
  grep -q 'Custom caregiver pay requires manifest v3' "$SANDBOX/downgrade.log"
fi
if (( version >= 4 )); then
  for path in app/Console/Commands/ReconcileTanyaPayout.php app/Services/CareHours/TanyaPayoutGateway.php app/Services/CareHours/TanyaPayoutReconciliation.php; do
    rm -- "$fixture/$path"
    reject "$(basename "$path")"
    cp -- "$PROJECT_DIR/$path" "$fixture/$path"
  done
  if print_prepaid_manifest "$fixture" 3 > "$SANDBOX/downgrade-manifest" 2> "$SANDBOX/downgrade.log"; then
    printf 'Manual reconciliation was mislabeled as v3.\n' >&2; exit 1
  fi
  [[ ! -s "$SANDBOX/downgrade-manifest" ]]
  grep -q 'Manual payout reconciliation requires manifest v4' "$SANDBOX/downgrade.log"
fi
printf 'extra manifest entry\n'  >> "$fixture/$PREPAID_MANIFEST"
reject 'manifest version or inventory is unknown'
if [[ "$version" == 2 ]]; then
  cp -- "$PROJECT_DIR/$PREPAID_MANIFEST" "$fixture/$PREPAID_MANIFEST"
  for requested in default 1; do
    args=("$fixture")
    if [[ "$requested" != default ]]; then args+=("$requested"); fi
    if print_prepaid_manifest "${args[@]}" > "$SANDBOX/downgrade-manifest" 2> "$SANDBOX/downgrade.log"; then
      printf 'Family-wallet sources were mislabeled as v1.\n' >&2; exit 1
    fi
    [[ ! -s "$SANDBOX/downgrade-manifest" ]]
    grep -q 'family-wallet sources require manifest v2' "$SANDBOX/downgrade.log"
  done
  rm -- "$fixture/database/migrations/2026_10_30_000100_create_care_hour_family_wallets.php"
  reject '2026_10_30_000100_create_care_hour_family_wallets.php'
  # Remove every v2 migration so this specifically exercises the configuration guard,
  # including later additive managed-care migrations in the v2 inventory.
  while IFS= read -r path; do
    if [[ -e "$fixture/$path" ]]; then rm -- "$fixture/$path"; fi
  done < <(prepaid_wallet_compatibility_files | grep '^database/migrations/')
  if print_prepaid_manifest "$fixture" 1 > "$SANDBOX/downgrade-manifest" 2> "$SANDBOX/downgrade.log"; then
    printf 'Family-wallet configuration was mislabeled as v1.\n' >&2; exit 1
  fi
  [[ ! -s "$SANDBOX/downgrade-manifest" ]]
  grep -q 'family-wallet configuration requires manifest v2' "$SANDBOX/downgrade.log"
fi
printf 'Prepaid manifest smoke passed (full inventory, missing/changed sources, extra entry, family-wallet v1 generation rejected).\n'
