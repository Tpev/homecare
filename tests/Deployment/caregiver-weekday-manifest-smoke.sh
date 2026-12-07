#!/usr/bin/env bash
# Verify the actual staff-view package locally; never boot or deploy the app.
set -Eeuo pipefail
PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TEMP_ROOT="$(cd "${TMPDIR:-/tmp}" && pwd -P)"
SANDBOX="$(mktemp -d "$TEMP_ROOT/homecare-weekday-manifest.XXXXXX")"
SANDBOX="$(cd "$SANDBOX" && pwd -P)"
cleanup() {
  local resolved
  resolved="$(cd "$SANDBOX" && pwd -P)"
  [[ "$resolved" == "$SANDBOX" && "$resolved" == "$TEMP_ROOT"/homecare-weekday-manifest.* ]] || exit 1
  rm -rf -- "$resolved"
}
trap cleanup EXIT
awk '/^case "\$MODE" in/ { found=1; exit } { print } END { if (!found) exit 2 }' \
  "$PROJECT_DIR/deploy.sh" > "$SANDBOX/functions.sh"
source "$SANDBOX/functions.sh"
fixture="$SANDBOX/release"
version="$(prepaid_manifest_contract "$PROJECT_DIR")"
[[ "$version" == 4 ]]
bash "$PROJECT_DIR/deploy.sh" --check-prepaid-release "$PROJECT_DIR"

# Check the complete real package above, then isolate tamper cases in a small
# inventory using the same verifier. This keeps Windows shell checks practical.
weekday_sources=(
  app/Services/CustomerCare/CaregiverWeekdayShifts.php
  resources/views/livewire/customer-care/partials/caregiver-weekday-shifts.blade.php
  resources/views/livewire/family/partials/recruitment-applicants.blade.php
)
inventory="$(prepaid_compatibility_files_for_version "$version")"
for path in "${weekday_sources[@]}"; do
  [[ "$(printf '%s\n' "$inventory" | grep -Fxc "$path")" == 1 ]]
  [[ "$path" != /* && "$path" != *..* ]] || exit 1
  mkdir -p "$(dirname "$fixture/$path")"
  cp -- "$PROJECT_DIR/$path" "$fixture/$path"
done
prepaid_compatibility_files_for_version() { printf '%s\n' "${weekday_sources[@]}"; }
mkdir -p "$fixture/docs/deployment"
print_prepaid_manifest "$fixture" "$version" > "$fixture/$PREPAID_MANIFEST"
[[ "$(prepaid_release_version "$fixture")" == "$version" ]]
printf 'Complete weekday-indicator release verified.\n'

reject() {
  local path="$1"
  if prepaid_release_version "$fixture" > "$SANDBOX/rejected.log" 2>&1; then
    printf 'Missing or changed weekday dependency unexpectedly verified: %s\n' "$path" >&2
    exit 1
  fi
  grep -Fq "$path" "$SANDBOX/rejected.log"
}
for path in \
  app/Services/CustomerCare/CaregiverWeekdayShifts.php \
  resources/views/livewire/customer-care/partials/caregiver-weekday-shifts.blade.php; do
  rm -- "$fixture/$path"
  reject "$path"
  cp -- "$PROJECT_DIR/$path" "$fixture/$path"
  printf 'Missing weekday dependency rejected: %s\n' "$path"
done

# Reproduce the reported failure: a changed applicant template with stale hashes
# must still be rejected. Updating the package must not weaken that protection.
path=resources/views/livewire/family/partials/recruitment-applicants.blade.php
printf '\nchanged applicant template\n' >> "$fixture/$path"
reject "$path"
printf 'Changed applicant template rejected.\n'
printf 'Caregiver weekday manifest smoke passed.\n'
