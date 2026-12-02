#!/usr/bin/env bash
# Run in the production Homecare terminal AFTER deploying the complete
# reconciliation release through deploy.sh (including its worker cutover).
# Default: preview, then ask for PAY 189 before sending exactly USD 189.
# Recovery: bash scripts/operations/pay-tanya-189.sh --reconcile
# Recovery only reads Stripe and completes the saved records; it never sends.
set -Eeuo pipefail

case "${1:---apply}" in
  --apply|--reconcile) mode="${1:---apply}" ;;
  *) printf 'Usage: bash scripts/operations/pay-tanya-189.sh [--apply|--reconcile]\n' >&2; exit 1 ;;
esac
[[ "$#" -le 1 ]] || exit 1
cd /var/www/homecare
if [[ ! -f app/Console/Commands/ReconcileTanyaPayout.php ]]; then
  printf 'The reconciliation command is not deployed. No payment attempted.\n' >&2
  exit 1
fi
exec php artisan care-hours:pay-tanya-189 --admin=1 "$mode"
