#!/usr/bin/env bash
# Verify the CRM dependencies of paid partner deliveries without booting the app.
set -Eeuo pipefail
PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TEMP_ROOT="$(cd "${TMPDIR:-/tmp}" && pwd -P)"
SANDBOX="$(mktemp -d "$TEMP_ROOT/homecare-partner-crm-manifest.XXXXXX")"
SANDBOX="$(cd "$SANDBOX" && pwd -P)"
cleanup() {
  local resolved
  resolved="$(cd "$SANDBOX" && pwd -P)"
  [[ "$resolved" == "$SANDBOX" && "$resolved" == "$TEMP_ROOT"/homecare-partner-crm-manifest.* ]] || exit 1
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
printf 'Complete partner CRM release verified.\n'
while IFS= read -r path; do
  rm -- "$fixture/$path"
  if prepaid_release_version "$fixture" > "$SANDBOX/rejected.log" 2>&1; then
    printf 'Missing CRM dependency unexpectedly verified: %s\n' "$path" >&2
    exit 1
  fi
  grep -Fq "$path" "$SANDBOX/rejected.log"
  cp -- "$PROJECT_DIR/$path" "$fixture/$path"
  printf 'Missing CRM dependency rejected: %s\n' "$path"
done < <(partner_crm_compatibility_files)
printf 'Partner CRM manifest smoke passed.\n'
