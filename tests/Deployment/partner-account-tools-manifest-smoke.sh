#!/usr/bin/env bash
# Check shared-runtime and credit dependencies without booting the application.
set -Eeuo pipefail
PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TEMP_ROOT="$(cd "${TMPDIR:-/tmp}" && pwd -P)"
SANDBOX="$(mktemp -d "$TEMP_ROOT/homecare-partner-tools-manifest.XXXXXX")"
SANDBOX="$(cd "$SANDBOX" && pwd -P)"
cleanup() {
  local resolved
  resolved="$(cd "$SANDBOX" && pwd -P)"
  [[ "$resolved" == "$SANDBOX" && "$resolved" == "$TEMP_ROOT"/homecare-partner-tools-manifest.* ]] || exit 1
  rm -rf -- "$resolved"
}
trap cleanup EXIT
awk '/^case "\$MODE" in/ { found=1; exit } { print } END { if (!found) exit 2 }' \
  "$PROJECT_DIR/deploy.sh" > "$SANDBOX/functions.sh"
source "$SANDBOX/functions.sh"
fixture="$SANDBOX/release"
version="$(prepaid_manifest_contract "$PROJECT_DIR")"
[[ "$version" == 4 ]]
while IFS= read -r path; do
  [[ "$path" != /* && "$path" != *..* ]] || exit 1
  mkdir -p "$(dirname "$fixture/$path")"
  cp -- "$PROJECT_DIR/$path" "$fixture/$path"
done < <(prepaid_compatibility_files_for_version "$version")
mkdir -p "$fixture/docs/deployment"
cp -- "$PROJECT_DIR/$PREPAID_MANIFEST" "$fixture/$PREPAID_MANIFEST"
[[ "$(prepaid_release_version "$fixture")" == "$version" ]]
printf 'Complete partner account tools release verified.\n'
for path in app/Services/Partners/PartnerCreditGrantService.php database/migrations/2026_12_04_000100_add_manual_partner_lead_credits.php app/Http/Middleware/EnsurePartnerImpersonation.php; do
  rm -- "$fixture/$path"
  if prepaid_release_version "$fixture" > "$SANDBOX/rejected.log" 2>&1; then
    printf 'Missing account tools dependency unexpectedly verified: %s\n' "$path" >&2
    exit 1
  fi
  grep -Fq "$path" "$SANDBOX/rejected.log"
  cp -- "$PROJECT_DIR/$path" "$fixture/$path"
  printf 'Missing account tools dependency rejected: %s\n' "$path"
done
printf 'Partner account tools manifest smoke passed.\n'
