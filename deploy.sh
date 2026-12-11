#!/usr/bin/env bash
set -Eeuo pipefail
# homecare-deploy-handoff-v1
DEPLOY_DRIVER_SOURCE="${BASH_SOURCE[0]}"
CONTINUATION_COMMIT=""

APP_DIR="${HOMECARE_APP_DIR:-/var/www/homecare}"
DEPLOY_ROOT="${HOMECARE_DEPLOY_ROOT:-/var/www/homecare-deploy}"
RELEASES_DIR="$DEPLOY_ROOT/releases"
SHARED_DIR="$DEPLOY_ROOT/shared"
SHARED_ENV="$SHARED_DIR/.env"
SHARED_STORAGE="$SHARED_DIR/storage"
COMPATIBILITY_DIR="$DEPLOY_ROOT/compatibility"
PREPAID_FLOOR_FILE="$COMPATIBILITY_DIR/prepaid-care-hours.floor"
PREPAID_MANIFEST="docs/deployment/prepaid-care-hours-v1.sha256"
REPOSITORY_DIR="$DEPLOY_ROOT/repository.git"
PREVIOUS_LINK="$DEPLOY_ROOT/previous"
BRANCH="${HOMECARE_DEPLOY_BRANCH:-master}"
EXPECTED_COMMIT="${HOMECARE_EXPECTED_COMMIT:-}"
DEPLOY_USER="${HOMECARE_DEPLOY_USER:-ubuntu}"
WEB_GROUP="${HOMECARE_WEB_GROUP:-www-data}"
KEEP_RELEASES="${HOMECARE_KEEP_RELEASES:-5}"
PHP_BIN="${HOMECARE_PHP_BIN:-php}"
COMPOSER_BIN="${HOMECARE_COMPOSER_BIN:-composer}"
NPM_BIN="${HOMECARE_NPM_BIN:-npm}"
GO_BIN="${HOMECARE_GO_BIN:-/usr/local/go/bin/go}"
FPM_SERVICE="${HOMECARE_FPM_SERVICE:-php8.3-fpm}"
VOICE_AGENT_SERVICE="${HOMECARE_VOICE_AGENT_SERVICE:-homecare-voice-agent}"
CONTENT_MCP_SERVICE="${HOMECARE_CONTENT_MCP_SERVICE:-homecare-content-mcp}"
LOCK_FILE="${HOMECARE_DEPLOY_LOCK:-/tmp/homecare-deploy.lock}"
APP_HEALTH_HOST="${HOMECARE_APP_HEALTH_HOST:-carelolo.com}"
APP_HEALTH_URL="${HOMECARE_APP_HEALTH_URL:-https://carelolo.com/up}"
VOICE_HEALTH_URL="${HOMECARE_VOICE_HEALTH_URL:-http://127.0.0.1:8088/healthz}"
CONTENT_MCP_HEALTH_URL="${HOMECARE_CONTENT_MCP_HEALTH_URL:-http://127.0.0.1:8090/healthz}"
# This host-specific hook controls the real queue/scheduler topology. There is
# deliberately no guessed production worker unit or implicit queue:restart fallback.
RUNTIME_HOOK="${HOMECARE_RUNTIME_HOOK:-/usr/local/libexec/homecare-runtime-control}"
SCREENING_STAGE_ROOT="${HOMECARE_SCREENING_STAGE_ROOT:-/home/$DEPLOY_USER/.homecare-screening}"

MODE="${1:-deploy}"
SWITCHED=0
BOOTSTRAP_MOVED=0
OLD_RELEASE=""
NEW_RELEASE=""
LEGACY_RELEASE=""
DEPLOY_COMMIT=""
RUNTIME_PAUSED=0
FPM_STOPPED=0
SCREENING_FIRST_ROLLOUT=0
SCREENING_ACTIVATION_ATTEMPTED=0
DEPLOY_COMPLETED=0

log() {
  printf '%s\n' "$*"
}

die() {
  log "ERROR: $*"
  exit 1
}

usage() {
  cat <<'EOF'
Usage:
  ./deploy.sh             Build and atomically activate the latest master release.
  ./deploy.sh --rollback  Atomically return to the previously active release.
  ./deploy.sh --status    Show the current and previous releases without changing anything.
  ./deploy.sh --check-prepaid-release PATH
                         Verify a release's prepaid compatibility contract, without booting it.
  ./deploy.sh --prepaid-manifest PATH [1|2|3|4]
                         Print reviewed source fingerprints for an explicit manifest refresh.
  ./deploy.sh --screening-check REV
                         Stage runtime files from Git REV and inspect server setup only.
  ./deploy.sh --screening-setup REV --confirm-single-host-runtime --accept-existing-supervisor-stop-timeout
                         Apply the reviewed runtime setup without deploying application code.
  ./deploy.sh --screening-recovery-check REV BACKUP
                         Inspect an interrupted setup checkpoint without changing runtime state.
  ./deploy.sh --screening-resume-setup REV BACKUP --confirm-single-host-runtime --accept-existing-supervisor-stop-timeout
                         Resume a verified setup checkpoint without deploying application code.
  ./deploy.sh --help      Show this help.

The first normal deployment converts /var/www/homecare from an in-place checkout
to a stable symlink automatically. Screening releases require a configured
runtime-control hook. The first screening cutover briefly drains PHP-FPM so
legacy access can be finalized safely. No Laravel maintenance mode is used.
Once prepaid code is activated, every later release must retain prepaid support,
even with sales disabled. No deployment mode reverses database migrations.
The fetched branch tip is captured once and used for the whole deployment.
Normal deployment uses the driver from that same commit, preserving its lock.
HOMECARE_EXPECTED_COMMIT is optional; when set, a different fetched commit aborts.
Prepaid exposure must match a reviewed private pilot or public family-wallet release.
This release enables public prepaid access by default and preserves existing pauses.
Shared .env is never rewritten.
EOF
}

require_command() {
  command -v "$1" >/dev/null 2>&1 || die "Required command not found: $1"
}

screening_runtime_from_git() {
  local action="$1" revision="$2" commit driver_path expected_driver actual_driver
  local backup="${3:-}"
  local stage_root app_real deploy_real forbidden stage mode source entry
  local -a sources=(
    docs/deployment/screening-supervisor-setup.sh
    docs/deployment/screening-supervisor-runtime-control.sh
    docs/deployment/screening-runtime-entrypoint.sh
    scripts/deployment/check-screening-queue.php
  ) names=()

  for command_name in git readlink mktemp sha256sum stat sudo; do
    require_command "$command_name"
  done
  if [[ "$action" == recovery-check || "$action" == resume-setup ]]; then
    [[ "$backup" =~ ^/var/backups/homecare-screening-runtime/[0-9]{8}T[0-9]{6}Z-[0-9]+$ ]] \
      || die "Supply the exact private screening backup directory printed by setup."
  fi
  [[ -n "$revision" && "$revision" != -* ]] || die "Supply a locally available Git revision."
  [[ "$APP_DIR" == /* && "$DEPLOY_ROOT" == /* && -f "$APP_DIR/artisan" ]] \
    || die "Screening setup requires the existing application and absolute deployment paths."
  commit="$(git -C "$APP_DIR" rev-parse --verify --end-of-options "$revision^{commit}")" \
    || die "Git revision is unavailable. Fetch the deployment mirror first."
  [[ "$commit" =~ ^[0-9a-f]{40,64}$ ]] || die "Could not resolve one Git commit."
  driver_path="$(readlink -f -- "${BASH_SOURCE[0]}")"
  expected_driver="$(git -C "$APP_DIR" rev-parse --verify "$commit:deploy.sh")" \
    || die "The selected Git commit has no deployment driver."
  actual_driver="$(git -C "$APP_DIR" hash-object --no-filters -- "$driver_path")"
  [[ "$actual_driver" == "$expected_driver" ]] \
    || die "Running deploy.sh differs from the selected Git commit. Obtain the driver from that same commit."

  # Validate every source before creating staging files or invoking sudo. Git
  # objects, rather than the live or dirty worktree, are the delivery authority.
  for source in "${sources[@]}"; do
    entry="$(git -C "$APP_DIR" ls-tree "$commit" -- "$source")"
    [[ "$entry" == '100644 blob '* || "$entry" == '100755 blob '* ]] \
      || die "Git commit is missing a regular runtime file: $source"
    names+=("${source##*/}")
  done

  [[ "$SCREENING_STAGE_ROOT" == /* && ! -L "$SCREENING_STAGE_ROOT" ]] \
    || die "Screening staging must use an absolute directory, not a symbolic link."
  stage_root="$(readlink -m -- "$SCREENING_STAGE_ROOT")"
  app_real="$(readlink -f -- "$APP_DIR")"
  deploy_real="$(readlink -m -- "$DEPLOY_ROOT")"
  for forbidden in "$app_real" "$deploy_real"; do
    case "$stage_root/" in
      "$forbidden/"*) die "Screening staging must stay outside the application and deployment directories." ;;
    esac
  done
  if [[ ! -e "$stage_root" ]]; then
    (umask 077; mkdir -p -m 0700 -- "$stage_root")
  fi
  [[ -d "$stage_root" && ! -L "$stage_root" && -O "$stage_root" ]] \
    || die "Screening staging must be a directory owned by the calling account."
  mode="$(stat -c '%a' -- "$stage_root")"
  [[ "$mode" =~ ^[0-7]{3,4}$ && $((8#$mode & 077)) -eq 0 ]] \
    || die "Screening staging must have no group or other access (mode 0700)."
  stage="$(umask 077; mktemp -d "$stage_root/${commit:0:12}.XXXXXX")"
  for source in "${sources[@]}"; do
    (umask 077; git -C "$APP_DIR" show "$commit:$source" > "$stage/${source##*/}")
  done
  (umask 077; printf '%s\n' "$commit" > "$stage/REVISION")
  (cd "$stage"; umask 077; sha256sum -- "${names[@]}" > SHA256SUMS; sha256sum --check SHA256SUMS)
  bash -n "$stage/screening-supervisor-setup.sh"
  bash -n "$stage/screening-supervisor-runtime-control.sh"
  bash -n "$stage/screening-runtime-entrypoint.sh"
  log "Screening Git revision: $commit"
  log "Screening Git staging directory: $stage"
  case "$action" in
    check)
      log "Inspecting server setup only; application code, configuration and services stay unchanged."
      sudo bash "$stage/screening-supervisor-setup.sh" --check "$stage"
      ;;
    setup)
      sudo bash "$stage/screening-supervisor-setup.sh" --apply "$stage" \
        --confirm-single-host-runtime --accept-existing-supervisor-stop-timeout
      ;;
    recovery-check)
      log "Inspecting the interrupted setup checkpoint only; runtime state stays unchanged."
      sudo bash "$stage/screening-supervisor-setup.sh" --resume-check "$stage" "$backup"
      ;;
    resume-setup)
      sudo bash "$stage/screening-supervisor-setup.sh" --resume "$stage" "$backup" \
        --confirm-single-host-runtime --accept-existing-supervisor-stop-timeout
      ;;
    *) die "Unknown screening runtime action." ;;
  esac
}

resolved_path() {
  readlink -f -- "$1" 2>/dev/null || true
}

current_release() {
  if [[ -L "$APP_DIR" ]]; then
    resolved_path "$APP_DIR"
  elif [[ -d "$APP_DIR" ]]; then
    printf '%s\n' "$APP_DIR"
  fi
}

run_artisan() {
  local release="$1"
  shift
  (cd "$release" && "$PHP_BIN" artisan "$@")
}

is_screening_release() {
  [[ -f "$1/app/Console/Commands/ScreeningRollout.php" ]]
}

# Versions are reviewed financial compatibility contracts, not feature flags.
# Keep v1 stable so the bridge driver can verify retained recipient releases.
# Keep the inventory explicit: a partial checkout cannot certify its own omissions.
prepaid_compatibility_files() {
  cat <<'EOF'
deploy.sh
scripts/deployment/check-prepaid-release-config.php
app/Console/Commands/ReconcileCareHourPurchases.php
app/Console/Commands/ReconcileCareHourBookings.php
app/Console/Commands/CheckCareHoursHealth.php
app/Http/Controllers/StripeWebhookController.php
app/Http/Controllers/CareHours/AdminCareHoursController.php
app/Http/Controllers/CareHours/AdminGiftController.php
app/Http/Controllers/CareHours/ContributionController.php
app/Http/Controllers/CareHours/FamilyCareHoursController.php
app/Http/Controllers/CareHours/GiftClaimController.php
app/Http/Controllers/CareHours/GiftClaimEntryController.php
app/Http/Controllers/CareHours/GiftController.php
app/Http/Controllers/CareHours/ReadsCareHourPayment.php
app/Http/Middleware/CareHoursPrivacyHeaders.php
app/Livewire/Admin/CareRequestsIndex.php
app/Livewire/Admin/CareRequestShow.php
app/Livewire/Family/ManageCareRequest.php
app/Livewire/Family/NotificationsCenter.php
app/Livewire/Family/CreateCareRequestWizard.php
app/Livewire/Family/RegularCareComposer.php
app/Livewire/Family/RegularCareShow.php
app/Livewire/Dashboard/Home.php
app/Livewire/Caregiver/ApplyToCareRequest.php
app/Notifications/CareHourGiftNotification.php
app/Notifications/CareHourPurchaseNotification.php
app/Notifications/CareHourVerificationNotification.php
app/Models/CareHourAccount.php
app/Models/CareHourAllocation.php
app/Models/CareHourBookingFunding.php
app/Models/CareHourContributionLink.php
app/Models/CareHourContributionVerification.php
app/Models/CareHourGift.php
app/Models/CareHourGiftVerification.php
app/Models/CareHourLedgerEntry.php
app/Models/CareHourLot.php
app/Models/CareHourPaymentOperation.php
app/Models/CareHourPlanPreference.php
app/Models/CareHourRequestPreference.php
app/Models/CareHourPurchase.php
app/Models/CareHourRecipientLink.php
app/Models/CareHourSettlement.php
app/Models/CareBookingChangeRequest.php
app/Models/CarePricingAgreement.php
app/Services/CareHours/CareHourContributionService.php
app/Services/CareHours/CareHourGiftService.php
app/Services/CareHours/CareHourHealthService.php
app/Services/CareHours/CareHourIdentityService.php
app/Services/CareHours/CareHourLedgerService.php
app/Services/CareHours/CareHourNavigation.php
app/Services/CareHours/CareHourAccess.php
app/Services/CareHours/CareHourPaymentGateway.php
app/Services/CareHours/CareHourPurchaseService.php
app/Services/CareHours/CareHourEligibilityService.php
app/Services/CareHours/CareHourRequestFundingService.php
app/Services/CareHours/CareHourScheduleChangeFundingService.php
app/Services/CareHours/CareHourWebhookService.php
app/Services/CareHours/PrepaidBookingFundingService.php
app/Services/CareHours/PrepaidBookingSettlementService.php
app/Services/CareHours/PrepaidShortfallDisputeService.php
app/Services/CareHours/PrepaidTransferPlanner.php
app/Services/Payments/BookingPaymentService.php
app/Services/Payments/StripeClient.php
app/Services/Booking/BookingCorrectionService.php
app/Services/Booking/CareBookingTimeCorrectionService.php
app/Services/Booking/CaregiverCancellationService.php
app/Services/Marketplace/CareRequestHiringService.php
app/Services/AiSupport/FamilyCareOperationsActionService.php
app/Services/RegularCare/CareBookingCheckInPolicy.php
app/Services/RegularCare/CarePlanOccurrenceService.php
app/Services/RegularCare/CarePlanPaymentWindowService.php
app/Services/RegularCare/CarePlanService.php
app/Services/RegularCare/CarePlanHealthService.php
app/Support/MarketplacePricing.php
app/Support/MarketplaceNotificationPresentation.php
app/Support/MarketplaceEvent.php
app/Providers/AppServiceProvider.php
app/Console/Commands/DispatchMarketplaceNotifications.php
app/Support/CareHourGiftClaimIntent.php
app/Support/CareHourRequestHandoff.php
config/care_hours.php
database/migrations/2026_10_16_000100_create_care_hour_ledger.php
database/migrations/2026_10_16_000110_create_care_hour_purchase_tables.php
database/migrations/2026_10_16_000120_create_care_hour_booking_funding.php
database/migrations/2026_10_21_000100_create_care_hour_gifts.php
database/migrations/2026_10_21_000110_create_care_hour_gift_admin_checks.php
database/migrations/2026_10_26_000100_create_care_hour_request_preferences.php
database/migrations/2026_10_25_000001_add_family_wide_care_pricing_agreements.php
routes/care-hours.php
routes/console.php
routes/web.php
resources/views/care-hours/gifts/claim.blade.php
resources/views/care-hours/gifts/enter-code.blade.php
resources/views/care-hours/gifts/ready.blade.php
resources/views/care-hours/gifts/receipt.blade.php
resources/views/care-hours/gifts/receipt-access.blade.php
resources/views/care-hours/gifts/buy.blade.php
resources/views/care-hours/partials/purchase.blade.php
resources/views/care-hours/partials/packages.blade.php
resources/views/care-hours/partials/messages.blade.php
resources/views/care-hours/partials/gift-links.blade.php
resources/views/care-hours/partials/booking-summary.blade.php
resources/views/care-hours/family/show.blade.php
resources/views/care-hours/family/purchase.blade.php
resources/views/care-hours/family/packages.blade.php
resources/views/care-hours/family/index.blade.php
resources/views/care-hours/public/unavailable.blade.php
resources/views/care-hours/public/receipt.blade.php
resources/views/care-hours/public/receipt-verification.blade.php
resources/views/care-hours/public/contribute.blade.php
resources/views/care-hours/admin/show.blade.php
resources/views/care-hours/admin/operations.blade.php
resources/views/care-hours/admin/index.blade.php
resources/views/care-hours/admin/gifts.blade.php
resources/views/care-hours/admin/correction.blade.php
resources/views/components/care-hours-change-funding.blade.php
resources/views/components/care-hours-entry.blade.php
resources/views/components/care-hours-plan-funding.blade.php
resources/views/layouts/care-hours-public.blade.php
resources/views/layouts/guest.blade.php
resources/views/livewire/family/regular-care-composer.blade.php
resources/views/livewire/family/partials/time-correction-review.blade.php
resources/views/livewire/family/partials/recruitment-applicants.blade.php
resources/views/livewire/family/partials/care-workspace-header.blade.php
resources/views/livewire/family/partials/care-decision-review.blade.php
resources/views/livewire/family/partials/care-request-review.blade.php
resources/views/livewire/dashboard/partials/family-home.blade.php
resources/views/livewire/pages/auth/login.blade.php
resources/views/livewire/pages/auth/register.blade.php
EOF
}

prepaid_wallet_compatibility_files() {
  cat <<'EOF'
database/migrations/2026_10_30_000100_create_care_hour_family_wallets.php
database/migrations/2026_11_10_000100_add_customer_care_management.php
database/migrations/2026_11_27_000100_add_care_assistance_prepaid_credits.php
database/migrations/2026_11_30_000100_add_request_replacement_booking_link.php
app/Services/Booking/StaffCaregiverRemovalService.php
resources/views/livewire/admin/partials/caregiver-removal.blade.php
app/Console/Commands/CreateCustomerSuccessUser.php
app/Models/CareRequestConversation.php
app/Http/Controllers/CustomerCareController.php
app/Http/Middleware/EnsureCustomerCareAccess.php
app/Services/CustomerCare/CustomerCareAccess.php
app/Services/CustomerCare/ManagedCareService.php
app/Services/CustomerCare/ManagedCareRequestRemovalService.php
app/Jobs/ReleaseRemovedRequestPayment.php
app/Console/Commands/AutoApproveTimesheets.php
app/Services/CustomerCare/StaffRequestEditor.php
app/Livewire/CustomerCare/RequestActions.php
resources/views/livewire/customer-care/request-actions.blade.php
app/Services/CareHours/ManualCareHourCreditService.php
app/Services/Notifications/CustomerCareNotificationPolicy.php
routes/customer-care.php
resources/views/customer-care/show.blade.php
resources/views/customer-care/edit.blade.php
resources/views/customer-care/customer.blade.php
resources/views/customer-care/gifts.blade.php
resources/views/customer-care/index.blade.php
resources/views/customer-care/partials/visit-proposals.blade.php
resources/views/customer-care/partials/status.blade.php
resources/views/customer-care/partials/plan-changes.blade.php
resources/views/customer-care/partials/overview.blade.php
resources/views/customer-care/partials/caregivers.blade.php
resources/views/customer-care/partials/visits.blade.php
resources/views/customer-care/partials/messages.blade.php
resources/views/customer-care/partials/activity.blade.php
database/migrations/2026_11_10_000200_add_staff_request_archive.php
app/Services/CustomerOnboarding/CustomerOnboardingAccountService.php
app/Services/Marketplace/CareRequestRecruitmentService.php
app/Services/CareRequests/CareRequestLifecycleService.php
app/Services/Messaging/CareRequestChatService.php
app/Support/StaffAccess.php
app/Livewire/CustomerCare/ManageCareRequest.php
app/Services/RegularCare/SharedCareService.php
app/Models/CarePlan.php
app/Services/Marketplace/CareRequestInvitationService.php
app/Services/Marketplace/CaregiverInvitationDiscoveryService.php
app/Services/Marketplace/CaregiverDistanceFilter.php
app/Livewire/Caregiver/BrowseCareRequests.php
app/Livewire/Caregiver/WorkInbox.php
app/Livewire/Caregiver/Concerns/FiltersCareRequestsByDistance.php
resources/views/livewire/caregiver/work-inbox.blade.php
resources/views/livewire/caregiver/partials/request-distance-filter.blade.php
resources/views/livewire/caregiver/partials/request-distance-empty.blade.php
resources/views/components/care-distance.blade.php
resources/geo/us-zcta.csv
resources/views/livewire/customer-care/partials/caregiver-distance-filter.blade.php
resources/views/livewire/customer-care/partials/caregiver-distance-empty.blade.php
resources/views/customer-care/partials/remove-request.blade.php
resources/views/components/care-workspace-payment-prompt.blade.php
resources/views/livewire/family/partials/recruitment-header.blade.php
resources/views/livewire/family/partials/recruitment-discovery.blade.php
resources/views/livewire/family/partials/caregiver-invite-card.blade.php
resources/views/livewire/family/partials/caregiver-invite-panel.blade.php
resources/views/livewire/family/partials/caregiver-discovery-pagination.blade.php
app/Console/Commands/DispatchManagedCareOps.php
app/Jobs/SendManagedCareOpsNotification.php
app/Models/ManagedCareOpsEvent.php
app/Observers/ManagedCareOpsObserver.php
app/Services/Ops/ManagedCareOpsCatalog.php
app/Services/Ops/ManagedCareOpsContext.php
app/Services/Ops/ManagedCareOpsDelivery.php
app/Services/Ops/ManagedCareOpsRecorder.php
app/Services/Ops/SlackDeliveryException.php
app/Services/Ops/SlackOpsNotificationService.php
app/Jobs/SendSlackOpsNotification.php
app/Services/CareRequests/CareRequestExpirationService.php
database/migrations/2026_11_12_000100_create_managed_care_ops_events.php
app/Http/Controllers/PartnerBillingController.php
app/Http/Middleware/EnsurePartnerRole.php
app/Models/PartnerProfile.php
app/Models/PartnerSubscription.php
app/Models/PartnerLeadCredit.php
app/Models/PartnerLead.php
app/Services/Partners/PartnerBillingService.php
app/Services/Partners/PartnerStripeGateway.php
app/Services/Partners/PartnerLeadService.php
app/Support/PartnerOptions.php
config/partners.php
database/migrations/2026_11_17_000100_create_partner_profiles_table.php
database/migrations/2026_11_18_000100_create_partner_billing_tables.php
database/migrations/2026_11_18_000200_create_partner_leads_table.php
app/Console/Commands/DispatchGiftOps.php
app/Jobs/SendGiftOpsNotification.php
app/Models/CareHourGiftEvent.php
app/Services/CareHours/GiftFunnelRecorder.php
app/Services/CareHours/GiftFunnelReport.php
app/Services/Ops/GiftOpsDelivery.php
database/migrations/2026_11_23_000100_create_care_hour_gift_events.php
resources/views/care-hours/admin/gift-funnel.blade.php
app/Livewire/Admin/CareAssistanceApplicationShow.php
app/Livewire/Caregiver/InvitationsIndex.php
app/Livewire/Family/SharedCareShow.php
app/Models/CareAssistanceApplication.php
app/Models/CareRequest.php
app/Models/Concerns/HasCareAssistancePricing.php
app/Models/ContinuousCoveragePlan.php
app/Models/FamilyAccount.php
app/Models/User.php
app/Services/Admin/AdminUserDeletionService.php
app/Services/AiSupport/FamilyCareFinancialQuoteService.php
app/Services/Booking/AdminRecordedVisitService.php
app/Services/Booking/BookingTrustService.php
app/Services/ContinuousCoverage/ContinuousCoverageBookingAdapter.php
app/Services/ContinuousCoverage/ContinuousCoveragePricingService.php
app/Services/CustomerCare/CareAssistanceEnrollmentService.php
app/Services/Marketplace/CareRequestInvitationResponseService.php
app/Services/Marketplace/CareRequestRecruitmentEmail.php
app/Services/RegularCare/CompletedExtraVisitService.php
app/Support/CaregiverWorkInboxBuilder.php
database/migrations/2026_11_25_000100_add_care_assistance_enrollment.php
resources/views/components/care-assistance-badge.blade.php
resources/views/customer-care/partials/care-assistance.blade.php
resources/views/livewire/admin/care-assistance-application-show.blade.php
resources/views/livewire/admin/care-request-show.blade.php
resources/views/livewire/admin/care-requests-index.blade.php
resources/views/livewire/caregiver/apply-to-care-request.blade.php
resources/views/livewire/caregiver/browse-care-requests.blade.php
resources/views/livewire/caregiver/invitations-index.blade.php
resources/views/livewire/caregiver/regular-clients.blade.php
resources/views/livewire/caregiver/show-caregiver.blade.php
resources/views/livewire/family/create-care-request-wizard.blade.php
resources/views/livewire/family/manage-care-request.blade.php
resources/views/livewire/family/regular-care-show.blade.php
EOF
}

caregiver_pay_compatibility_files() {
  cat <<'FILES'
database/migrations/2026_12_01_000001_add_shift_caregiver_pay.php
app/Support/CaregiverCompensation.php
app/Services/CustomerCare/CaregiverPayService.php
app/Livewire/CustomerCare/CaregiverPay.php
app/Exceptions/Payments/DefinitiveTransferFailure.php
app/Services/Payments/ShiftEarningsTransferService.php
app/Services/Payments/BookingPaymentV2Service.php
app/Models/CareBooking.php
app/Models/CareBookingPayment.php
app/Services/AiSupport/AiSupportPricingTruth.php
resources/views/marketing/caregiver.blade.php
app/Models/CareRequestApplication.php
app/Models/CareRequestInvitation.php
app/Models/ContinuousCoverageShiftOffer.php
app/Services/ContinuousCoverage/ContinuousCoverageNotificationService.php
app/Services/Notifications/MarketplaceNotificationContextBuilder.php
app/Services/Reporting/ReportingCatalog.php
app/Services/Payments/DonFamilyPricingService.php
app/Services/Payments/DonLegacyPricingService.php
app/Livewire/Caregiver/ContinuousCoverageIndex.php
resources/views/livewire/customer-care/caregiver-pay.blade.php
resources/views/customer-care/caregiver-pay-guide.blade.php
resources/views/layouts/app.blade.php
FILES
}

prepaid_compatibility_files_for_version() {
  local version="$1"
  [[ "$version" == 1 || "$version" == 2 || "$version" == 3 || "$version" == 4 ]] || return 1
  prepaid_compatibility_files
  if (( version >= 2 )); then prepaid_wallet_compatibility_files; fi
  if (( version >= 3 )); then caregiver_pay_compatibility_files; fi
  if (( version >= 4 )); then manual_reconciliation_compatibility_files; fi
  if (( version >= 4 )); then partner_crm_compatibility_files; fi
  if (( version >= 4 )); then partner_account_tools_compatibility_files; fi
  if (( version >= 4 )); then caregiver_weekday_shift_compatibility_files; fi
  if (( version >= 4 )); then caregiver_profile_details_compatibility_files; fi
  if (( version >= 4 )); then payment_recovery_compatibility_files; fi
}

payment_recovery_compatibility_files() {
  cat <<'FILES'
app/Models/PaymentRecoveryLink.php
app/Services/Payments/PaymentRecoveryService.php
app/Http/Controllers/PublicPaymentRecoveryController.php
app/Livewire/CustomerCare/PaymentRecovery.php
database/migrations/2026_12_10_180000_create_payment_recovery_links.php
database/migrations/2026_12_10_210000_add_default_card_to_payment_recovery_links.php
resources/views/public/payment-recovery.blade.php
resources/views/livewire/customer-care/payment-recovery.blade.php
FILES
}

caregiver_profile_details_compatibility_files() {
  cat <<'FILES'
app/Models/CaregiverProfile.php
app/Support/CaregiverDemographics.php
app/Support/CaregiverPublicIdentity.php
database/migrations/2026_12_09_000100_add_caregiver_demographics.php
app/Services/Admin/CaregiverGenderService.php
app/Livewire/Admin/CaregiverGenderEditor.php
resources/views/livewire/admin/caregiver-gender-editor.blade.php
resources/views/components/caregiver-demographics-prompt.blade.php
resources/views/livewire/dashboard/home.blade.php
FILES
}

caregiver_weekday_shift_compatibility_files() {
  cat <<'FILES'
app/Services/CustomerCare/CaregiverWeekdayShifts.php
resources/views/livewire/customer-care/partials/caregiver-weekday-shifts.blade.php
resources/css/care-recruitment.css
FILES
}

partner_account_tools_compatibility_files() {
  cat <<'FILES'
bootstrap/app.php
app/Services/Partners/PartnerCreditGrantService.php
database/migrations/2026_12_04_000100_add_manual_partner_lead_credits.php
app/Services/Admin/PartnerImpersonation.php
app/Livewire/Actions/Logout.php
app/Http/Middleware/EnsurePartnerImpersonation.php
app/Http/Controllers/Admin/PartnerImpersonationController.php
resources/views/components/partner-impersonation-banner.blade.php
resources/js/app.js
resources/js/partner-session-handoff.js
FILES
}

partner_crm_compatibility_files() {
  cat <<'FILES'
app/Support/PartnerCrmOptions.php
app/Models/PartnerLeadActivity.php
database/migrations/2026_12_03_000100_add_partner_lead_crm.php
FILES
}

manual_reconciliation_compatibility_files() {
  cat <<'FILES'
app/Console/Commands/ReconcileTanyaPayout.php
app/Services/CareHours/TanyaPayoutGateway.php
app/Services/CareHours/TanyaPayoutReconciliation.php
app/Console/Commands/PayKeriMonday.php
app/Services/Payments/KeriMondayPayout.php
app/Services/Payments/KeriMondayPayoutGateway.php
app/Console/Commands/ReconcileJosefInvoice.php
app/Services/Payments/JosefInvoiceSettlement.php
app/Services/Payments/JosefInvoiceGateway.php
FILES
}

# The source hashes are verified separately. This narrow read is also used to
# recover a permanent floor from broken active code without booting that code.
prepaid_manifest_contract() {
  local release="$1" header
  [[ -f "$release/$PREPAID_MANIFEST" && -r "$release/$PREPAID_MANIFEST" && ! -L "$release/$PREPAID_MANIFEST" \
    && "$(resolved_path "$release/$PREPAID_MANIFEST")" == "$(resolved_path "$release")/$PREPAID_MANIFEST" ]] || return 1
  IFS= read -r header < "$release/$PREPAID_MANIFEST" || return 1
  case "${header%$'\r'}" in
    homecare-prepaid-care-hours-v1) printf '1\n' ;;
    homecare-prepaid-care-hours-v2) printf '2\n' ;;
    homecare-prepaid-care-hours-v3) printf '3\n' ;;
    homecare-prepaid-care-hours-v4) printf '4\n' ;;
    *) log "Prepaid compatibility: manifest version or inventory is unknown." >&2; return 1 ;;
  esac
}

prepaid_source_hash() {
  local release="$1" path="$2" resolved digest
  [[ -f "$release/$path" && -r "$release/$path" && ! -L "$release/$path" ]] || return 1
  resolved="$(resolved_path "$release/$path")"
  [[ "$resolved" == "$(resolved_path "$release")/"* ]] || return 1
  # Git checks these text sources out with LF in production. Normalize CRLF so
  # the same reviewed manifest can be checked from a Windows working tree.
  digest="$(sed 's/\r$//' "$release/$path" | sha256sum)" || return 1
  printf '%s' "${digest%% *}"
}

print_prepaid_manifest() {
  local release="$1" version="${2:-1}" path digest
  [[ "$version" == 1 || "$version" == 2 || "$version" == 3 || "$version" == 4 ]] || return 1
  if [[ "$version" == 1 ]]; then
    # A bridge uses the old committed application sources. Do not let old
    # regeneration instructions label a family-wallet tree as the v1 contract.
    # Shared model/service dependencies can also exist in legitimate v1 bridge sources.
    while IFS= read -r path; do
      if [[ -e "$release/$path" || -L "$release/$path" ]]; then
        log "Prepaid compatibility: family-wallet sources require manifest v2; generate v1 only from old-source bridge code." >&2
        return 1
      fi
    done < <(prepaid_wallet_compatibility_files | grep '^database/migrations/')
    if [[ -r "$release/config/care_hours.php" ]] \
      && grep -Eq "[\"']wallet_scope[\"'][[:space:]]*=>[[:space:]]*[\"']family[\"']" "$release/config/care_hours.php"; then
      log "Prepaid compatibility: family-wallet configuration requires manifest v2." >&2
      return 1
    fi
  fi
  if (( version < 3 )) && [[ -f "$release/database/migrations/2026_12_01_000001_add_shift_caregiver_pay.php" ]]; then
    log "Custom caregiver pay requires manifest v3 so rollback preserves accepted compensation." >&2
    return 1
  fi
  if (( version < 4 )) && [[ -f "$release/app/Services/CareHours/TanyaPayoutReconciliation.php" ]]; then
    log "Manual payout reconciliation requires manifest v4 so rollback retains duplicate-payment protection." >&2
    return 1
  fi
  printf 'homecare-prepaid-care-hours-v%s\n' "$version"
  while IFS= read -r path; do
    digest="$(prepaid_source_hash "$release" "$path")" || {
      log "Prepaid compatibility: missing, unreadable or unsafe required source: $path" >&2
      return 1
    }
    printf '%s  %s\n' "$digest" "$path"
  done < <(prepaid_compatibility_files_for_version "$version")
}

prepaid_release_version() {
  local release="$1" path digest line i version
  local -a lines=() paths=()
  [[ -d "$release" && -r "$release" && -x "$release" ]] || {
    log "Prepaid compatibility: release directory is unavailable." >&2; return 1;
  }
  if [[ -e "$release/$PREPAID_MANIFEST" || -L "$release/$PREPAID_MANIFEST" ]]; then
    [[ -f "$release/$PREPAID_MANIFEST" && -r "$release/$PREPAID_MANIFEST" && ! -L "$release/$PREPAID_MANIFEST" ]] || {
      log "Prepaid compatibility: manifest is not a readable regular file." >&2; return 1;
    }
    [[ "$(resolved_path "$release/$PREPAID_MANIFEST")" == "$(resolved_path "$release")/$PREPAID_MANIFEST" ]] || {
      log "Prepaid compatibility: manifest path traverses a symlink." >&2; return 1;
    }
    version="$(prepaid_manifest_contract "$release")" || return 1
    mapfile -t lines < <(sed 's/\r$//' "$release/$PREPAID_MANIFEST")
    mapfile -t paths < <(prepaid_compatibility_files_for_version "$version")
    [[ "${#lines[@]}" -eq "$((${#paths[@]} + 1))" ]] || {
      log "Prepaid compatibility: manifest version or inventory is unknown ($release has ${#lines[@]} lines; running driver expects $((${#paths[@]} + 1)) for v$version). Use the deployment driver from the selected commit." >&2; return 1;
    }
    for i in "${!paths[@]}"; do
      path="${paths[$i]}"
      line="${lines[$((i + 1))]}"
      digest="${line%% *}"
      [[ "$digest" =~ ^[0-9a-f]{64}$ && "$line" == "$digest  $path" ]] || {
        log "Prepaid compatibility: invalid manifest entry for $path." >&2; return 1;
      }
      [[ "$(prepaid_source_hash "$release" "$path")" == "$digest" ]] || {
        log "Prepaid compatibility: required source is missing or changed: $path" >&2; return 1;
      }
    done
    printf '%s\n' "$version"
    return 0
  fi
  for path in config/care_hours.php routes/care-hours.php app/Services/CareHours app/Models/CareHourPurchase.php app/Http/Controllers/CareHours app/Console/Commands/ReconcileCareHourPurchases.php; do
    if [[ -e "$release/$path" || -L "$release/$path" ]]; then
      log "Prepaid compatibility: partial prepaid release has no reviewed manifest." >&2
      return 1
    fi
  done
  printf '0\n'
}

prepaid_floor_version() {
  local -a floor_lines=()
  [[ ! -L "$DEPLOY_ROOT" && ( ! -e "$DEPLOY_ROOT" || ( -d "$DEPLOY_ROOT" && -r "$DEPLOY_ROOT" && -x "$DEPLOY_ROOT" ) ) ]] || {
    log "Prepaid compatibility: deployment state is inaccessible; refusing to infer an empty floor." >&2; return 1;
  }
  [[ ! -L "$COMPATIBILITY_DIR" && ( ! -e "$COMPATIBILITY_DIR" || ( -d "$COMPATIBILITY_DIR" && -r "$COMPATIBILITY_DIR" && -x "$COMPATIBILITY_DIR" ) ) ]] || {
    log "Prepaid compatibility: persistent state directory is unsafe or inaccessible." >&2; return 1;
  }
  if [[ -e "$PREPAID_FLOOR_FILE" || -L "$PREPAID_FLOOR_FILE" ]]; then
    [[ -f "$PREPAID_FLOOR_FILE" && -r "$PREPAID_FLOOR_FILE" && ! -L "$PREPAID_FLOOR_FILE" ]] \
      && mapfile -t floor_lines < "$PREPAID_FLOOR_FILE" \
      && [[ "${#floor_lines[@]}" -eq 1 && ( "${floor_lines[0]:-}" == homecare-prepaid-care-hours-v1 || "${floor_lines[0]:-}" == homecare-prepaid-care-hours-v2 || "${floor_lines[0]:-}" == homecare-prepaid-care-hours-v3 || "${floor_lines[0]:-}" == homecare-prepaid-care-hours-v4 ) ]] || {
        log "Prepaid compatibility: persistent floor is unreadable, unsafe or unknown; refusing to switch releases." >&2
        return 1
      }
    printf '%s\n' "${floor_lines[0]##*-v}"
  else
    printf '0\n'
  fi
}

persist_prepaid_floor() {
  local minimum="${1:-1}" floor temporary
  [[ "$minimum" == 1 || "$minimum" == 2 || "$minimum" == 3 || "$minimum" == 4 ]] || return 1
  floor="$(prepaid_floor_version)" || return 1
  if (( floor < minimum )); then
    [[ -d "$DEPLOY_ROOT" && -w "$DEPLOY_ROOT" ]] || {
      log "Prepaid compatibility: deployment state cannot persist the permanent floor." >&2; return 1;
    }
    # Unlike shared application storage, this parent is not web-group writable.
    sudo chmod 755 "$DEPLOY_ROOT" || return 1
    sudo mkdir -p "$COMPATIBILITY_DIR" || return 1
    sudo chown "$DEPLOY_USER:$WEB_GROUP" "$COMPATIBILITY_DIR" || return 1
    sudo chmod 750 "$COMPATIBILITY_DIR" || return 1
    temporary="$(mktemp "$COMPATIBILITY_DIR/.prepaid-care-hours.floor.XXXXXX")" || return 1
    if ! { printf 'homecare-prepaid-care-hours-v%s\n' "$minimum" > "$temporary" && chmod 644 "$temporary" && mv -T -- "$temporary" "$PREPAID_FLOOR_FILE"; }; then
      rm -f -- "$temporary"
      log "Prepaid compatibility: failed to persist the permanent floor." >&2
      return 1
    fi
    log "Pinned permanent prepaid compatibility floor v$minimum; older financial handlers cannot be selected."
  fi
  # Flush the rename before exposing code that can create financial obligations.
  sync -f "$COMPATIBILITY_DIR" || {
    log "Prepaid compatibility: cannot confirm durable floor persistence; refusing activation." >&2; return 1;
  }
}

require_prepaid_compatibility() {
  local current="$1" target="$2" pin="${3:-check}" current_version target_version floor
  floor="$(prepaid_floor_version)" || return 1
  target_version="$(prepaid_release_version "$target")" || {
    log "Prepaid compatibility: candidate verification failed: $target" >&2; return 1;
  }
  if (( floor > 0 )); then
    # A broken active handler must not prevent a verified compatible repair.
    # The durable floor is authoritative, but a newer/unknown declared contract
    # still requires a matching newer driver instead of a blind downgrade.
    current_version="$floor"
    if [[ -e "$current/$PREPAID_MANIFEST" || -L "$current/$PREPAID_MANIFEST" ]]; then
      current_version="$(prepaid_manifest_contract "$current")" || {
        log "Prepaid compatibility: active release declares an unknown contract; refusing downgrade." >&2; return 1;
      }
    fi
  else
    current_version="$(prepaid_release_version "$current")" || {
      log "Prepaid compatibility: active release cannot recover its missing floor: $current" >&2; return 1;
    }
  fi
  # Recover a missing floor from already active code, including before rollback.
  if (( current_version > floor )); then
    persist_prepaid_floor "$current_version" || return 1
    floor="$current_version"
  fi
  if (( target_version < floor || target_version < current_version )); then
    if [[ "$target_version" == 0 ]]; then
      log "Refusing a pre-prepaid release: durable prepaid compatibility requires a verified v$floor or later release." >&2
    else
      log "Refusing an older prepaid release: durable prepaid compatibility requires a verified v$floor or later release." >&2
    fi
    return 1
  fi
  if [[ "$pin" == activate && "$target_version" != 0 ]]; then
    persist_prepaid_floor "$target_version" || return 1
  fi
}

runtime_hook() {
  "$RUNTIME_HOOK" "$1" "$APP_DIR"
}

preflight_screening_runtime() {
  [[ "$RUNTIME_HOOK" == /* && -x "$RUNTIME_HOOK" ]] \
    || die "Screening deployment requires an executable HOMECARE_RUNTIME_HOOK (see docs/deployment/screening-runtime-control.md)."
  runtime_hook preflight
}

validate_screening_queue_config() {
  local release="$1"
  local checker="$release/scripts/deployment/check-screening-queue.php"
  [[ -f "$checker" ]] || die "Screening release is missing its queue configuration check."
  # The production Supervisor worker consumes database/default with timeout=120.
  # Inspect the warmed candidate cache, not the old live cache or just .env.
  "$PHP_BIN" "$checker" "$release/bootstrap/cache/config.php" 120 \
    || die "Screening queue configuration is unsafe; the release was not activated."
}

validate_prepaid_release_config() {
  local current="$1" release="$2" version
  local -a arguments=()
  [[ -f "$release/$PREPAID_MANIFEST" ]] || return 0
  # The source contract was already verified before preparing this candidate.
  # Keep this option compatible with installed drivers. The candidate checker
  # accepts disabled exposure, the reviewed pilot, or the public family-wallet release.
  if [[ ! -f "$current/$PREPAID_MANIFEST" ]]; then
    arguments+=(--require-disabled)
  fi
  version="$(prepaid_manifest_contract "$release")" || die "Prepaid configuration contract cannot be read."
  if (( version >= 2 )); then arguments+=(--contract-version "$version"); fi
  "$PHP_BIN" "$release/scripts/deployment/check-prepaid-release-config.php" \
    "$release/bootstrap/cache/config.php" "${arguments[@]}" \
    || die "Prepaid cached configuration is unsafe; the release was not activated."
}

validate_prepaid_rollback_config() {
  local current="$1" target="$2" version
  local -a arguments=()
  [[ -f "$target/$PREPAID_MANIFEST" ]] || return 0
  # Retained releases keep their own config caches. A rollback must not reopen
  # sales or undo another prepaid switch changed since that release was active.
  version="$(prepaid_manifest_contract "$target")" || return 1
  if (( version >= 2 )); then arguments+=(--contract-version "$version"); fi
  "$PHP_BIN" "$target/scripts/deployment/check-prepaid-release-config.php" \
    "$target/bootstrap/cache/config.php" --match-sales-state "$current/bootstrap/cache/config.php" "${arguments[@]}" || {
      log "Prepaid rollback configuration differs or cannot be verified; use a reviewed forward release." >&2
      return 1
    }
}

preflight_first_screening_cutover() {
  local signal kill_mode
  signal="$(systemctl show "$FPM_SERVICE" --property=KillSignal --value)"
  kill_mode="$(systemctl show "$FPM_SERVICE" --property=KillMode --value)"
  [[ "$signal" == SIGQUIT || "$signal" == 3 ]] \
    || die "$FPM_SERVICE must use KillSignal=SIGQUIT for the first screening drain."
  [[ "$kill_mode" == control-group || "$kill_mode" == mixed ]] \
    || die "$FPM_SERVICE must drain its complete process group."
  [[ "$(systemctl show "$FPM_SERVICE" --property=SendSIGKILL --value)" == no ]] \
    || die "$FPM_SERVICE must use SendSIGKILL=no to avoid killing in-flight approvals."
  [[ -z "$(systemctl show "$FPM_SERVICE" --property=ExecStop --value)" ]] \
    || die "$FPM_SERVICE has a custom ExecStop; configure a reviewed graceful stop before the first rollout."
  [[ -z "$(systemctl show "$FPM_SERVICE" --property=TriggeredBy --value)" ]] \
    || die "$FPM_SERVICE has an activation source; disable it before the first screening rollout."
}

pause_screening_runtime() {
  local fpm_cgroup
  # Set flags before side effects: a hook or stop can fail after partial success.
  RUNTIME_PAUSED=1
  log "Pausing scheduler starts and draining old queue workers..."
  runtime_hook pause
  if [[ "$SCREENING_FIRST_ROLLOUT" -eq 1 ]]; then
    FPM_STOPPED=1
    log "Briefly draining PHP-FPM to finalize legacy caregiver access..."
    sudo systemctl stop "$FPM_SERVICE"
    [[ "$(systemctl show "$FPM_SERVICE" --property=ActiveState --value)" == inactive \
      && "$(systemctl show "$FPM_SERVICE" --property=MainPID --value)" == 0 \
      && "$(systemctl show "$FPM_SERVICE" --property=ControlPID --value)" == 0 ]] \
      || die "PHP-FPM has not fully drained; legacy reconciliation was not run."
    fpm_cgroup="$(systemctl show "$FPM_SERVICE" --property=ControlGroup --value)"
    if [[ -n "$fpm_cgroup" ]]; then
      [[ "$fpm_cgroup" == /* && "$fpm_cgroup" != *'..'* \
        && -f "/sys/fs/cgroup$fpm_cgroup/cgroup.events" ]] \
        || die "Cannot verify PHP-FPM's remaining process group is empty."
      grep -qx 'populated 0' "/sys/fs/cgroup$fpm_cgroup/cgroup.events" \
        || die "PHP-FPM still has live child processes; legacy reconciliation was not run."
    fi
    run_artisan "$NEW_RELEASE" screening:rollout --prepare --no-interaction
  fi
}

prepare_screening_cutover() {
  local state
  is_screening_release "$NEW_RELEASE" || return 0
  state="$(run_artisan "$NEW_RELEASE" screening:rollout --status --no-interaction)"
  case "$state" in
    pending)
      SCREENING_FIRST_ROLLOUT=1
      preflight_first_screening_cutover
      ;;
    active) ;;
    *) die "Cannot determine the durable screening rollout state; refusing activation." ;;
  esac
  pause_screening_runtime
}

rollback_target_is_safe() {
  local state
  require_prepaid_compatibility "$NEW_RELEASE" "$OLD_RELEASE" || return 1
  validate_prepaid_rollback_config "$NEW_RELEASE" "$OLD_RELEASE" || return 1
  is_screening_release "$OLD_RELEASE" && return 0
  is_screening_release "$NEW_RELEASE" || return 0
  # A command can commit and then fail. Read the DB again; unknown state must
  # never restore an old release that bypasses screening decisions/new jobs.
  state="$(run_artisan "$NEW_RELEASE" screening:rollout --status --no-interaction 2>/dev/null)" || state=unknown
  if [[ "$state" != pending || "$SCREENING_ACTIVATION_ATTEMPTED" -ne 0 ]]; then
    log "Screening activation is committed or uncertain. Refusing rollback to a pre-screening release."
    return 1
  fi
}

atomic_symlink() {
  local target="$1"
  local link="$2"
  local temporary="${link}.next.$$"

  sudo rm -f -- "$temporary"
  sudo ln -s -- "$target" "$temporary"
  sudo mv -Tf -- "$temporary" "$link"
}

atomic_exchange() {
  local first="$1"
  local second="$2"

  sudo python3 - "$first" "$second" <<'PY'
import ctypes
import os
import sys

at_fdcwd = -100
rename_exchange = 2
libc = ctypes.CDLL(None, use_errno=True)
result = libc.renameat2(
    at_fdcwd,
    os.fsencode(sys.argv[1]),
    at_fdcwd,
    os.fsencode(sys.argv[2]),
    rename_exchange,
)
if result != 0:
    error = ctypes.get_errno()
    raise OSError(error, os.strerror(error), f"{sys.argv[1]} <-> {sys.argv[2]}")
PY
}

set_previous_release() {
  local target="$1"
  local temporary="${PREVIOUS_LINK}.next.$$"

  sudo rm -f -- "$temporary"
  sudo ln -s -- "$target" "$temporary"
  sudo mv -Tf -- "$temporary" "$PREVIOUS_LINK"
}

app_is_healthy() {
  curl --fail --silent --show-error \
    --connect-timeout 3 \
    --max-time 10 \
    --resolve "${APP_HEALTH_HOST}:443:127.0.0.1" \
    "$APP_HEALTH_URL" >/dev/null
}

voice_is_healthy() {
  curl --fail --silent --show-error \
    --connect-timeout 3 \
    --max-time 10 \
    "$VOICE_HEALTH_URL" >/dev/null
}

content_mcp_service_is_installed() {
  systemctl cat "$CONTENT_MCP_SERVICE" >/dev/null 2>&1
}

content_mcp_is_healthy() {
  curl --fail --silent --show-error \
    --connect-timeout 3 \
    --max-time 10 \
    "$CONTENT_MCP_HEALTH_URL" >/dev/null
}

wait_for_health() {
  local check="$1"
  local label="$2"
  local attempt

  for attempt in {1..20}; do
    if "$check"; then
      log "$label health check passed."
      return 0
    fi
    sleep 1
  done

  log "$label health check failed after 20 attempts."
  return 1
}

restart_runtime_for_active_release() {
  if [[ "$FPM_STOPPED" -eq 1 || "$(systemctl show "$FPM_SERVICE" --property=ActiveState --value)" == inactive ]]; then
    log "Starting PHP-FPM against the active release..."
    sudo systemctl start "$FPM_SERVICE"
    FPM_STOPPED=0
  else
    log "Gracefully reloading PHP-FPM..."
    sudo systemctl reload "$FPM_SERVICE"
  fi

  if [[ "$RUNTIME_PAUSED" -eq 1 ]]; then
    log "Starting drained queue workers and resuming the scheduler..."
    runtime_hook resume
    RUNTIME_PAUSED=0
  elif ! is_screening_release "$APP_DIR"; then
    run_artisan "$APP_DIR" queue:restart
  fi

  log "Restarting voice-agent..."
  sudo systemctl restart "$VOICE_AGENT_SERVICE"

  if content_mcp_service_is_installed; then
    log "Restarting the additive Content MCP service..."
    sudo systemctl restart "$CONTENT_MCP_SERVICE" \
      || log "Content MCP restart failed; the live Laravel release remains active. Inspect $CONTENT_MCP_SERVICE."
  else
    log "Content MCP systemd unit is not installed yet; skipping its optional restart."
  fi
}

rollback_after_failure() {
  local exit_code="$1"
  local actual_release activation_state
  trap - ERR EXIT
  [[ "$exit_code" -ne 0 ]] || return 0

  log "Deployment failed. The active release will be preserved."

  # A rename may have succeeded immediately before an interruption or a failed
  # wrapper returned. Inspect reality rather than only the post-rename flag.
  actual_release="$(current_release)"
  if [[ "$DEPLOY_COMPLETED" -eq 0 && -n "$NEW_RELEASE" && "$actual_release" == "$NEW_RELEASE" && -n "$OLD_RELEASE" ]]; then
    SWITCHED=1
    BOOTSTRAP_MOVED=0
  fi

  if [[ "$SWITCHED" -eq 1 && -n "$OLD_RELEASE" && -d "$OLD_RELEASE" ]]; then
    if rollback_target_is_safe; then
      # New producers may already have restarted consumers. Drain those before
      # switching back, just as on a forward deployment.
      if is_screening_release "$APP_DIR" && [[ "$RUNTIME_PAUSED" -eq 0 ]]; then
        RUNTIME_PAUSED=1
        if ! runtime_hook pause; then
          log "Cannot drain the current runtime; retaining the active release for recovery."
          SWITCHED=0
        fi
      fi
      if [[ "$SWITCHED" -eq 1 ]]; then
        log "Rolling the application symlink back to $OLD_RELEASE..."
        if atomic_symlink "$OLD_RELEASE" "$APP_DIR"; then
          log "Rollback selected. Database migrations were not reversed."
        else
          log "Automatic rollback failed; inspect the application symlink before recovery."
        fi
      fi
    else
      log "Rollback compatibility could not be verified. Keeping the active release for repair or a compatible forward fix."
    fi
  elif [[ "$BOOTSTRAP_MOVED" -eq 1 && -n "$LEGACY_RELEASE" ]]; then
    log "Restoring the bootstrap storage pointer; the original application stayed live."
    atomic_symlink "$APP_DIR/storage" "$SHARED_STORAGE" || true
    if [[ -L "$LEGACY_RELEASE" ]]; then
      sudo rm -f -- "$LEGACY_RELEASE" || true
    fi
  fi

  # A retry may return to an earlier screening release that was itself paused
  # before activation. Compatibility does not prove this DB boundary is active.
  if [[ "$SCREENING_FIRST_ROLLOUT" -eq 1 ]] && is_screening_release "$APP_DIR"; then
    activation_state="$(run_artisan "$APP_DIR" screening:rollout --status --no-interaction 2>/dev/null)" || activation_state=unknown
    if [[ "$activation_state" != active ]]; then
      log "Screening activation is not confirmed. PHP-FPM and background writers remain paused."
      log "Repair the database/activation error, then rerun this deployment script; do not resume old code."
      log "Failed release retained for inspection: $NEW_RELEASE"
      exit "$exit_code"
    fi
  fi

  if [[ "$RUNTIME_PAUSED" -eq 1 || "$FPM_STOPPED" -eq 1 || "$SWITCHED" -eq 1 ]]; then
    # Explicit checks are necessary here: the EXIT handler must keep reporting
    # recovery failures instead of exiting on the first unsuccessful operation.
    if [[ -f "$APP_DIR/artisan" ]]; then
      if [[ "$FPM_STOPPED" -eq 1 ]]; then
        sudo systemctl start "$FPM_SERVICE" || log "PHP-FPM recovery failed; operator action required."
      else
        sudo systemctl reload "$FPM_SERVICE" || log "PHP-FPM reload failed; operator action required."
      fi
      if [[ "$RUNTIME_PAUSED" -eq 1 ]]; then
        runtime_hook resume || log "Runtime recovery failed; use the hook's resume action after repair."
      fi
      sudo systemctl restart "$VOICE_AGENT_SERVICE" || true
      if content_mcp_service_is_installed; then
        sudo systemctl restart "$CONTENT_MCP_SERVICE" || true
      fi
      wait_for_health app_is_healthy "Application recovery" || true
    else
      log "Application path is unavailable; runtime remains paused pending operator recovery."
    fi
  fi

  if [[ -n "$NEW_RELEASE" ]]; then
    log "Failed release retained for inspection: $NEW_RELEASE"
  fi

  exit "$exit_code"
}

show_status() {
  local current
  local previous

  current="$(current_release)"
  previous="$(resolved_path "$PREVIOUS_LINK")"

  if [[ -L "$APP_DIR" ]]; then
    log "Deployment layout: atomic releases"
  elif [[ -d "$APP_DIR" ]]; then
    log "Deployment layout: legacy in-place checkout (the next deploy will convert it)"
  else
    log "Deployment layout: application path is missing"
  fi

  log "Current release: ${current:-none}"
  log "Previous release: ${previous:-none}"

  if [[ -d "$RELEASES_DIR" ]]; then
    log "Available releases:"
    find "$RELEASES_DIR" -mindepth 1 -maxdepth 1 -type d -printf '  %f\n' | sort -r
  fi
}

prepare_shared_state() {
  local shared_storage_real
  local screening_private

  sudo mkdir -p "$RELEASES_DIR" "$SHARED_DIR"
  sudo chown "$DEPLOY_USER:$WEB_GROUP" "$DEPLOY_ROOT" "$RELEASES_DIR" "$SHARED_DIR"
  sudo chmod 755 "$DEPLOY_ROOT"
  sudo chmod 775 "$RELEASES_DIR" "$SHARED_DIR"

  if [[ ! -f "$SHARED_ENV" ]]; then
    [[ -f "$APP_DIR/.env" ]] || die "Cannot initialize shared .env because $APP_DIR/.env is missing."
    log "Initializing the shared production environment file..."
    sudo install -m 640 -o "$DEPLOY_USER" -g "$WEB_GROUP" "$APP_DIR/.env" "$SHARED_ENV"
  fi

  if [[ -L "$SHARED_STORAGE" && ! -e "$SHARED_STORAGE" ]]; then
    die "Shared storage link is broken: $SHARED_STORAGE"
  fi

  if [[ ! -e "$SHARED_STORAGE" ]]; then
    [[ -d "$APP_DIR/storage" && ! -L "$APP_DIR/storage" ]] \
      || die "Cannot initialize shared storage from $APP_DIR/storage."

    log "Initializing a stable pointer to the current durable storage..."
    sudo ln -s -- "$APP_DIR/storage" "$SHARED_STORAGE"
  fi

  [[ "$APP_DIR/storage" -ef "$SHARED_STORAGE" ]] \
    || die "$APP_DIR/storage must point to $SHARED_STORAGE before an atomic deployment."

  shared_storage_real="$(resolved_path "$SHARED_STORAGE")"
  [[ -n "$shared_storage_real" && -d "$shared_storage_real" ]] \
    || die "Shared storage target is unavailable: $SHARED_STORAGE"

  sudo mkdir -p \
    "$SHARED_STORAGE/app/public" \
    "$SHARED_STORAGE/logs" \
    "$SHARED_STORAGE/framework/cache/data" \
    "$SHARED_STORAGE/framework/sessions" \
    "$SHARED_STORAGE/framework/testing" \
    "$SHARED_STORAGE/framework/views"
  sudo touch "$SHARED_STORAGE/logs/laravel.log"
  screening_private="$shared_storage_real/app/private/screening"
  [[ ! -L "$shared_storage_real/app" && ! -L "$shared_storage_real/app/private" && ! -L "$screening_private" ]] \
    || die "Private screening storage must not traverse a symlink."
  sudo mkdir -p -m 2770 "$screening_private"
  [[ -z "$(sudo find "$screening_private" -type l -print -quit)" ]] \
    || die "Private screening storage contains a symlink; inspect it before deploying."

  # Never run the generic public-storage modes over evidence, even briefly.
  sudo chown -R "$DEPLOY_USER:$WEB_GROUP" "$screening_private"
  sudo find "$screening_private" -type d -exec chmod 2770 {} +
  sudo find "$screening_private" -type f -exec chmod 660 {} +
  sudo find "$shared_storage_real" -path "$screening_private" -prune -o -exec chown -h "$DEPLOY_USER:$WEB_GROUP" {} +
  sudo find "$shared_storage_real" -path "$screening_private" -prune -o -type d -exec chmod 775 {} +
  sudo find "$shared_storage_real" -path "$screening_private" -prune -o -type f -exec chmod 664 {} +
}

validate_expected_commit() {
  [[ -z "$EXPECTED_COMMIT" || "$EXPECTED_COMMIT" =~ ^([0-9a-f]{40}|[0-9a-f]{64})$ ]] \
    || die "HOMECARE_EXPECTED_COMMIT must be a full lowercase Git commit SHA."
}

prepare_repository() {
  local source_release="$1"
  local origin_url

  DEPLOY_COMMIT=""
  if [[ ! -d "$REPOSITORY_DIR" ]]; then
    origin_url="$(git -C "$source_release" remote get-url origin)"
    [[ -n "$origin_url" ]] || die "The current checkout has no origin remote."
    log "Initializing the local deployment repository..."
    git clone --mirror "$origin_url" "$REPOSITORY_DIR" \
      || die "Could not initialize the deployment repository. No release was selected."
  fi

  log "Fetching the latest $BRANCH commit..."
  git --git-dir="$REPOSITORY_DIR" fetch --prune origin \
    "+refs/heads/$BRANCH:refs/heads/$BRANCH" \
    || die "Could not fetch $BRANCH. No release was selected."
  DEPLOY_COMMIT="$(git --git-dir="$REPOSITORY_DIR" rev-parse --verify "refs/heads/$BRANCH^{commit}")" \
    || die "Could not resolve the fetched $BRANCH commit. No release was selected."
  if [[ -n "$EXPECTED_COMMIT" && "$DEPLOY_COMMIT" != "$EXPECTED_COMMIT" ]]; then
    die "Fetched $BRANCH is $DEPLOY_COMMIT, not reviewed commit $EXPECTED_COMMIT. No release was built."
  fi
  log "Selected immutable deployment commit $DEPLOY_COMMIT"
}

selected_deployment_driver_blob() {
  local entry resolved_commit
  [[ "$DEPLOY_COMMIT" =~ ^([0-9a-f]{40}|[0-9a-f]{64})$ ]] || die "Invalid captured deployment commit." >&2
  resolved_commit="$(git --git-dir="$REPOSITORY_DIR" rev-parse --verify "$DEPLOY_COMMIT^{commit}")" \
    || die "Captured deployment commit is unavailable." >&2
  [[ "$resolved_commit" == "$DEPLOY_COMMIT" ]] || die "Captured deployment commit changed." >&2
  entry="$(git --git-dir="$REPOSITORY_DIR" ls-tree "$DEPLOY_COMMIT" -- deploy.sh)"
  [[ "$entry" == '100644 blob '* || "$entry" == '100755 blob '* ]] \
    || die "Selected commit must contain a regular deployment driver." >&2
  git --git-dir="$REPOSITORY_DIR" rev-parse --verify "$DEPLOY_COMMIT:deploy.sh"
}

deployment_driver_blob() {
  # Match Git's LF text on both the server and local Windows rehearsals.
  sed 's/\r$//' "$1" | git --git-dir="$REPOSITORY_DIR" hash-object --stdin
}

verify_deployment_continuation() {
  local expected actual
  [[ "$LOCK_FILE" -ef /dev/fd/9 ]] || die "Deployment continuation requires the inherited deployment lock."
  [[ -z "$EXPECTED_COMMIT" || "$EXPECTED_COMMIT" == "$DEPLOY_COMMIT" ]] \
    || die "Captured deployment commit differs from HOMECARE_EXPECTED_COMMIT."
  expected="$(selected_deployment_driver_blob)" || return 1
  actual="$(deployment_driver_blob "$DEPLOY_DRIVER_SOURCE")" || return 1
  [[ "$actual" == "$expected" ]] || die "Deployment continuation driver differs from the selected Git commit."
}

handoff_deployment_driver() {
  local expected actual stage driver
  expected="$(selected_deployment_driver_blob)" || return 1
  actual="$(deployment_driver_blob "$DEPLOY_DRIVER_SOURCE")" || return 1
  [[ "$actual" != "$expected" ]] || return 0
  [[ "$LOCK_FILE" -ef /dev/fd/9 ]] || die "Driver handoff requires the inherited deployment lock."
  [[ -d "$DEPLOY_ROOT" && ! -L "$DEPLOY_ROOT" && ( -O "$DEPLOY_ROOT" || "$EUID" -eq 0 ) ]] \
    || die "Driver staging requires an operator-owned deployment directory."
  stage="$(umask 077; mktemp -d "$DEPLOY_ROOT/.driver-$DEPLOY_COMMIT.XXXXXX")"
  driver="$stage/deploy.sh"
  # Extract the executable from the captured Git object, never from the live
  # checkout or an unchecked candidate. Keep it outside web-writable releases.
  (umask 077; git --git-dir="$REPOSITORY_DIR" show "$DEPLOY_COMMIT:deploy.sh" > "$driver")
  [[ "$(deployment_driver_blob "$driver")" == "$expected" ]] \
    || die "Staged deployment driver differs from the selected Git commit."
  grep -Fxq '# homecare-deploy-handoff-v1' "$driver" \
    || die "Selected driver predates safe handoff. Use a compatible forward release."
  bash -n "$driver" || die "Selected deployment driver has invalid shell syntax."
  log "Handing deployment to the verified driver from $DEPLOY_COMMIT (same lock; no second fetch)."
  # exec retains descriptor 9 and its flock. The new driver verifies both the
  # descriptor and its own Git blob, then resumes without reopening the lock,
  # re-fetching the branch, or running shared-state preparation a second time.
  exec bash "$driver" --deploy-selected "$DEPLOY_COMMIT"
}

create_release() {
  local current="$1"
  local release_name
  local compiled_views

  release_name="$(date -u +%Y%m%d%H%M%S)-${DEPLOY_COMMIT:0:12}-$$"
  NEW_RELEASE="$RELEASES_DIR/$release_name"
  [[ ! -e "$NEW_RELEASE" ]] || die "Release already exists: $NEW_RELEASE"

  log "Creating release $release_name..."
  git clone --shared --no-checkout "$REPOSITORY_DIR" "$NEW_RELEASE"
  git -C "$NEW_RELEASE" checkout --detach "$DEPLOY_COMMIT"

  # Reject downgrade/partial candidates before dependencies, migrations or drains.
  require_prepaid_compatibility "$current" "$NEW_RELEASE" \
    || die "Prepaid deployment compatibility check failed."
  if is_screening_release "$NEW_RELEASE"; then
    preflight_screening_runtime
  elif is_screening_release "$current"; then
    die "Refusing to deploy a pre-screening release over a screening-enabled application."
  fi

  case "$(resolved_path "$NEW_RELEASE")" in
    "$(resolved_path "$RELEASES_DIR")"/*) ;;
    *) die "Refusing to prepare a release outside $RELEASES_DIR." ;;
  esac

  rm -rf -- "$NEW_RELEASE/storage"
  ln -s "$SHARED_STORAGE" "$NEW_RELEASE/storage"
  ln -s "$SHARED_ENV" "$NEW_RELEASE/.env"

  compiled_views="$NEW_RELEASE/bootstrap/cache/views"
  mkdir -p "$compiled_views" "$NEW_RELEASE/voice-agent/bin"
  chmod 775 "$NEW_RELEASE/bootstrap/cache" "$compiled_views" "$NEW_RELEASE/voice-agent/bin"

  log "Installing PHP dependencies in the inactive release..."
  (cd "$NEW_RELEASE" && "$COMPOSER_BIN" install \
    --no-dev \
    --prefer-dist \
    --no-interaction \
    --optimize-autoloader)

  log "Installing Node dependencies in the inactive release..."
  (cd "$NEW_RELEASE" && "$NPM_BIN" ci --no-audit --no-fund)

  log "Building frontend assets in the inactive release..."
  (cd "$NEW_RELEASE" && "$NPM_BIN" run build)

  log "Installing locked Content MCP dependencies in the inactive release..."
  (cd "$NEW_RELEASE/integrations/lolo-content-mcp" && "$NPM_BIN" ci --no-audit --no-fund)

  log "Building the hosted Content MCP in the inactive release..."
  (cd "$NEW_RELEASE/integrations/lolo-content-mcp" && "$NPM_BIN" run build)

  if [[ -d "$current/public/build/assets" && -d "$NEW_RELEASE/public/build/assets" ]]; then
    log "Retaining the previous hashed assets for in-flight browser requests..."
    cp -a -n "$current/public/build/assets/." "$NEW_RELEASE/public/build/assets/"
  fi

  if [[ ! -L "$NEW_RELEASE/public/storage" ]]; then
    ln -s ../storage/app/public "$NEW_RELEASE/public/storage"
  fi

  log "Building voice-agent in the inactive release..."
  (cd "$NEW_RELEASE/voice-agent" && "$GO_BIN" build -o bin/voice-agent ./cmd/server)
  chmod 775 "$NEW_RELEASE/voice-agent/bin/voice-agent"

  log "Running backward-compatible database migrations while the current release stays live..."
  run_artisan "$NEW_RELEASE" migrate --force

  log "Generating responsive caregiver photos against shared storage..."
  run_artisan "$NEW_RELEASE" caregiver-photos:generate-variants --no-interaction

  log "Building Laravel caches in the inactive release..."
  # view:cache starts by clearing compiled views. Persist a release-local path
  # so warming this release cannot delete templates still used by live workers.
  VIEW_COMPILED_PATH="$compiled_views" run_artisan "$NEW_RELEASE" config:cache
  validate_prepaid_release_config "$current" "$NEW_RELEASE"
  if is_screening_release "$NEW_RELEASE"; then
    validate_screening_queue_config "$NEW_RELEASE"
  fi
  run_artisan "$NEW_RELEASE" route:cache
  run_artisan "$NEW_RELEASE" view:cache

  sudo chown -R "$DEPLOY_USER:$WEB_GROUP" "$NEW_RELEASE/bootstrap/cache" "$NEW_RELEASE/voice-agent/bin"
  sudo find "$NEW_RELEASE/bootstrap/cache" -type d -exec chmod 775 {} \;
  sudo find "$NEW_RELEASE/bootstrap/cache" -type f -exec chmod 664 {} \;

  [[ -f "$NEW_RELEASE/public/build/manifest.json" ]] \
    || die "The release has no Vite manifest."
  [[ -x "$NEW_RELEASE/voice-agent/bin/voice-agent" ]] \
    || die "The release has no executable voice-agent binary."
  [[ -f "$NEW_RELEASE/integrations/lolo-content-mcp/dist/http.js" ]] \
    || die "The release has no hosted Content MCP build."

  log "Validating the inactive Laravel release..."
  run_artisan "$NEW_RELEASE" route:list --json >/dev/null
  run_artisan "$NEW_RELEASE" migrate:status >/dev/null
  sudo nginx -t
}

activate_release() {
  local current="$1"

  OLD_RELEASE="$current"

  # Persist the floor before either atomic switch. A failed first activation is
  # intentionally repaired forward; zero sales is not a reason to relax it.
  require_prepaid_compatibility "$current" "$NEW_RELEASE" activate \
    || die "Prepaid activation compatibility check failed."

  if [[ -L "$APP_DIR" ]]; then
    set_previous_release "$OLD_RELEASE"
    log "Atomically activating $NEW_RELEASE..."
    atomic_symlink "$NEW_RELEASE" "$APP_DIR"
    SWITCHED=1
    return
  fi

  LEGACY_RELEASE="$RELEASES_DIR/legacy-$(date -u +%Y%m%d%H%M%S)-$(git -C "$APP_DIR" rev-parse --short=12 HEAD)"
  [[ ! -e "$LEGACY_RELEASE" ]] || die "Legacy release target already exists: $LEGACY_RELEASE"

  log "Preparing the one-time atomic conversion of $APP_DIR into the stable release symlink..."
  cd "$DEPLOY_ROOT"
  sudo ln -s -- "$NEW_RELEASE" "$LEGACY_RELEASE"
  BOOTSTRAP_MOVED=1

  # Before the exchange, only the inactive release follows SHARED_STORAGE.
  # After the exchange, LEGACY_RELEASE is the old physical application
  # directory, so this same pointer keeps uploads, sessions, and logs intact.
  atomic_symlink "$LEGACY_RELEASE/storage" "$SHARED_STORAGE"

  OLD_RELEASE="$LEGACY_RELEASE"
  log "Atomically exchanging the live directory with the prepared release..."
  atomic_exchange "$APP_DIR" "$LEGACY_RELEASE"
  SWITCHED=1
  BOOTSTRAP_MOVED=0
  set_previous_release "$OLD_RELEASE"
}

safe_remove_release() {
  local release="$1"
  local current="$2"
  local previous="$3"
  local resolved_release

  resolved_release="$(resolved_path "$release")"
  case "$resolved_release" in
    "$(resolved_path "$RELEASES_DIR")"/*) ;;
    *) log "Skipping unsafe release cleanup target: $release"; return ;;
  esac

  if [[ "$resolved_release" == "$current" || "$resolved_release" == "$previous" ]]; then
    return
  fi

  if [[ ! -L "$release/storage" ]]; then
    log "Skipping $release because its storage directory is not a symlink."
    return
  fi

  log "Removing old release $release..."
  sudo rm -rf --one-file-system -- "$release"
}

cleanup_old_releases() {
  local current
  local previous
  local release
  local kept=0
  local -a releases=()

  current="$(resolved_path "$APP_DIR")"
  previous="$(resolved_path "$PREVIOUS_LINK")"
  mapfile -t releases < <(
    find "$RELEASES_DIR" -mindepth 1 -maxdepth 1 -type d -printf '%T@ %p\n' \
      | sort -nr \
      | cut -d' ' -f2-
  )

  for release in "${releases[@]}"; do
    if [[ "$release" == "$current" || "$release" == "$previous" || "$kept" -lt "$KEEP_RELEASES" ]]; then
      kept=$((kept + 1))
      continue
    fi
    safe_remove_release "$release" "$current" "$previous"
  done
}

perform_rollback() {
  local current
  local previous

  [[ -L "$APP_DIR" ]] || die "Rollback requires the atomic release layout. Run one normal deploy first."
  current="$(resolved_path "$APP_DIR")"
  previous="$(resolved_path "$PREVIOUS_LINK")"
  [[ -n "$previous" && -d "$previous" ]] || die "No previous release is available."
  [[ "$current" != "$previous" ]] || die "Current and previous releases are identical."

  require_prepaid_compatibility "$current" "$previous" \
    || die "Prepaid rollback compatibility check failed."
  validate_prepaid_rollback_config "$current" "$previous" \
    || die "Prepaid rollback configuration check failed."

  if is_screening_release "$current" && ! is_screening_release "$previous"; then
    die "Rollback to a pre-screening release is disabled: it would bypass screening decisions and cannot consume screening jobs."
  fi

  OLD_RELEASE="$current"
  NEW_RELEASE="$previous"
  if is_screening_release "$previous"; then
    preflight_screening_runtime
    validate_screening_queue_config "$previous"
    prepare_screening_cutover
  fi
  require_prepaid_compatibility "$current" "$previous" activate \
    || die "Prepaid rollback activation compatibility check failed."
  log "Atomically rolling back from $current to $previous..."
  atomic_symlink "$previous" "$APP_DIR"
  SWITCHED=1
  set_previous_release "$current"
  if [[ "$SCREENING_FIRST_ROLLOUT" -eq 1 ]]; then
    SCREENING_ACTIVATION_ATTEMPTED=1
    run_artisan "$APP_DIR" screening:rollout --activate --no-interaction
  fi
  restart_runtime_for_active_release
  wait_for_health app_is_healthy "Application"
  wait_for_health voice_is_healthy "Voice-agent"
  if content_mcp_service_is_installed; then
    wait_for_health content_mcp_is_healthy "Content MCP" \
      || log "Content MCP is unavailable after rollback; the Laravel application and voice service are healthy."
  fi
  SWITCHED=0
  log "Rollback complete. Database migrations were intentionally not reversed."
}

case "$MODE" in
  --check-prepaid-release|--prepaid-manifest)
    [[ ( "$#" -eq 2 || ( "$MODE" == --prepaid-manifest && "$#" -eq 3 && ( "$3" == 1 || "$3" == 2 || "$3" == 3 || "$3" == 4 ) ) ) && -d "$2" ]] || die "Usage: deploy.sh $MODE RELEASE_DIRECTORY [1|2|3|4 for manifest generation]"
    for command_name in sha256sum sed readlink; do require_command "$command_name"; done
    if [[ "$MODE" == --prepaid-manifest ]]; then
      print_prepaid_manifest "$2" "${3:-1}"
    else
      version="$(prepaid_release_version "$2")" || die "Prepaid release verification failed."
      [[ "$version" == 1 || "$version" == 2 || "$version" == 3 || "$version" == 4 ]] || die "The release has no prepaid compatibility contract."
      log "Prepaid release compatibility v$version verified."
    fi
    exit 0
    ;;
  --screening-check)
    [[ "$#" -eq 2 ]] || die "Usage: deploy.sh --screening-check REV"
    screening_runtime_from_git check "$2"
    exit 0
    ;;
  --screening-setup)
    [[ "$#" -eq 4 && "$3" == --confirm-single-host-runtime && "$4" == --accept-existing-supervisor-stop-timeout ]] \
      || die "Usage: deploy.sh --screening-setup REV --confirm-single-host-runtime --accept-existing-supervisor-stop-timeout"
    screening_runtime_from_git setup "$2"
    exit 0
    ;;
  --screening-recovery-check)
    [[ "$#" -eq 3 ]] || die "Usage: deploy.sh --screening-recovery-check REV BACKUP"
    screening_runtime_from_git recovery-check "$2" "$3"
    exit 0
    ;;
  --screening-resume-setup)
    [[ "$#" -eq 5 && "$4" == --confirm-single-host-runtime && "$5" == --accept-existing-supervisor-stop-timeout ]] \
      || die "Usage: deploy.sh --screening-resume-setup REV BACKUP --confirm-single-host-runtime --accept-existing-supervisor-stop-timeout"
    screening_runtime_from_git resume-setup "$2" "$3"
    exit 0
    ;;
  --help|-h)
    usage
    exit 0
    ;;
  --status)
    show_status
    exit 0
    ;;
  --deploy-selected)
    [[ "$#" -eq 2 && "$2" =~ ^([0-9a-f]{40}|[0-9a-f]{64})$ ]] \
      || die "Invalid deployment continuation arguments."
    CONTINUATION_COMMIT="$2"
    MODE=deploy
    ;;
  deploy|--rollback)
    ;;
  *)
    usage
    die "Unknown option: $MODE"
    ;;
esac

[[ "$KEEP_RELEASES" =~ ^[0-9]+$ && "$KEEP_RELEASES" -ge 2 ]] \
  || die "HOMECARE_KEEP_RELEASES must be an integer of at least 2."
validate_expected_commit

for command_name in curl flock git grep mktemp python3 readlink sed sha256sum sudo sync systemctl; do
  require_command "$command_name"
done

if [[ -n "$CONTINUATION_COMMIT" ]]; then
  DEPLOY_COMMIT="$CONTINUATION_COMMIT"
  verify_deployment_continuation || die "Deployment continuation could not be verified."
else
  exec 9>"$LOCK_FILE"
fi
flock -n 9 || die "Another deploy is already running."
trap 'rollback_after_failure "$?"' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

if [[ "$MODE" == "--rollback" ]]; then
  perform_rollback
  trap - EXIT INT TERM
  exit 0
fi

for command_name in "$PHP_BIN" "$COMPOSER_BIN" "$NPM_BIN"; do
  require_command "$command_name"
done

if [[ ! -x "$GO_BIN" ]]; then
  GO_BIN="$(command -v go || true)"
fi
[[ -n "$GO_BIN" && -x "$GO_BIN" ]] \
  || die "Go binary not found. Install Go or set HOMECARE_GO_BIN."

[[ -d "$APP_DIR" ]] || die "Application directory not found: $APP_DIR"

log "Starting HomeCare atomic deployment..."
log "The current release stays live during the build; first screening activation includes a brief request drain."

CURRENT_RELEASE="$(current_release)"
if [[ -n "$CONTINUATION_COMMIT" ]]; then
  [[ -d "$RELEASES_DIR" && -f "$SHARED_ENV" && "$CURRENT_RELEASE/storage" -ef "$SHARED_STORAGE" ]] \
    || die "Prepared deployment state is unavailable after driver handoff."
  log "Continuing immutable deployment commit $DEPLOY_COMMIT with its matching driver."
else
  prepare_shared_state
  prepare_repository "$CURRENT_RELEASE"
  handoff_deployment_driver
fi
create_release "$CURRENT_RELEASE"
prepare_screening_cutover
activate_release "$CURRENT_RELEASE"
if [[ "$SCREENING_FIRST_ROLLOUT" -eq 1 ]]; then
  SCREENING_ACTIVATION_ATTEMPTED=1
  run_artisan "$APP_DIR" screening:rollout --activate --no-interaction
fi
restart_runtime_for_active_release
wait_for_health app_is_healthy "Application"
wait_for_health voice_is_healthy "Voice-agent"
if content_mcp_service_is_installed; then
  wait_for_health content_mcp_is_healthy "Content MCP" \
    || log "Content MCP is unavailable; the Laravel application release remains active."
fi

SWITCHED=0
BOOTSTRAP_MOVED=0
DEPLOY_COMPLETED=1
cleanup_old_releases
trap - EXIT INT TERM

log "Deployment complete at commit $DEPLOY_COMMIT"
log "Active release: $(resolved_path "$APP_DIR")"
log "No Laravel maintenance mode or deployment-long 503 was used."
if is_screening_release "$APP_DIR"; then
  log "Screening rollout is active. Dataset imports and Didit identity backfill were not run by deployment."
fi

if [[ "$OLD_RELEASE" == "$LEGACY_RELEASE" && -n "$LEGACY_RELEASE" ]]; then
  log "One-time setup complete. Run 'cd /var/www/homecare' before your next server command."
fi
