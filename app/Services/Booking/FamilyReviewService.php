<?php

namespace App\Services\Booking;

use App\Models\CareBooking;
use App\Models\CaregiverProfile;
use App\Models\CareReview;
use App\Models\User;
use App\Services\FamilyAccounts\FamilyAccountContext;
use App\Services\Notifications\MarketplaceNotificationService;
use App\Support\FunnelTracker;
use App\Support\MarketplaceEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FamilyReviewService
{
    public function __construct(
        private readonly FamilyAccountContext $familyAccounts,
        private readonly BookingTrustService $trust,
        private readonly MarketplaceNotificationService $notifications,
    ) {}

    /** The caller authorizes the action. Only the family reviewer appears on the visit. */
    public function submit(CareBooking $booking, User $reviewer, int $rating, ?string $comment, ?string $source = null): CareReview
    {
        return DB::transaction(function () use ($booking, $reviewer, $rating, $comment, $source): CareReview {
            $booking = CareBooking::query()->lockForUpdate()->findOrFail($booking->id);
            abort_unless($reviewer->role === 'family' && $this->familyAccounts->canAccessRecord($reviewer, $booking), 403);

            if (! $booking->isEligibleForFamilyReview()) {
                throw ValidationException::withMessages(['review' => 'Only completed visits with approved hours and no open dispute can be reviewed.']);
            }

            $profile = CaregiverProfile::query()->where('user_id', $booking->caregiver_user_id)->lockForUpdate()->first();
            // A caregiver can review first, and several users can belong to the same family.
            if ($booking->reviews()->where('reviewee_user_id', $booking->caregiver_user_id)->lockForUpdate()->first(['id'])) {
                throw ValidationException::withMessages(['review' => 'This visit already has a family review.']);
            }

            $review = $booking->reviews()->create([
                'care_request_id' => $booking->care_request_id,
                'reviewer_user_id' => $reviewer->id,
                'reviewee_user_id' => $booking->caregiver_user_id,
                'rating' => $rating,
                'comment' => filled($comment) ? trim($comment) : null,
            ]);

            if ($profile) {
                // Use a current read even when the caller already opened a transaction.
                $ratings = CareReview::query()->where('reviewee_user_id', $booking->caregiver_user_id)->sharedLock()->pluck('rating');
                $profile->update(['average_rating' => round($ratings->avg(), 2), 'reviews_count' => $ratings->count()]);
            }

            $booking->update(['status' => CareBooking::STATUS_REVIEWED, 'reviewed_at' => now()]);
            $aiConfirmed = $source === 'ai_support_confirmed';
            $this->trust->recordEvent($booking, $reviewer->id, 'family', 'review_submitted_by_family',
                $aiConfirmed ? ['rating' => $rating, 'source' => $source] : ['rating' => $rating]);
            $this->trust->recomputeReliabilityForBooking($booking);

            if (! $aiConfirmed) {
                FunnelTracker::track('care_review_submitted', $reviewer, $booking, ['rating' => $rating]);
                DB::afterCommit(fn () => $this->notifications->notify(
                    recipients: $booking->caregiver,
                    eventKey: MarketplaceEvent::REVIEW_RECEIVED,
                    title: 'You received a new review',
                    body: $reviewer->name.' left feedback after visit #'.$booking->id.'.',
                    url: route('care-requests.apply', $booking->care_request_id),
                    payload: ['care_booking_id' => $booking->id, 'rating' => $rating],
                    subject: $booking,
                    dedupeKey: 'family-review:'.$review->id,
                ));
            }

            return $review;
        }, 3);
    }
}
