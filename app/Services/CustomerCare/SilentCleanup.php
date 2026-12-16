<?php

namespace App\Services\CustomerCare;

use App\Models\CareArrangement;
use App\Models\CareArrangementNeed;
use App\Models\CareBooking;
use App\Models\CaregiverRoster;
use App\Models\CaregiverRosterEntry;
use App\Models\CarePlan;
use App\Models\CarePlanScheduleChange;
use App\Models\CareRequest;
use App\Models\CareRequestApplication;
use App\Models\CareRequestInvitation;
use App\Models\CareRequestRecruitment;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SilentCleanup
{
    public const BATCH_SIZE = 150;

    public function __construct(private readonly PastVisitReview $visits) {}

    public static function authorize(User $actor): void
    {
        CustomerCareAccess::authorize($actor);
        abort_unless($actor->fresh()?->canCleanUpCare(), 403);
    }

    public static function wasArchivedSilently(int $id): bool
    {
        return DB::table('customer_care_actions')->where('care_request_id', $id)
            ->whereIn('action', ['silent_request_cleanup', 'request_archived', 'request_removed_with_care'])
            ->latest('id')->value('action') === 'silent_request_cleanup';
    }

    /** The encrypted approval contains IDs, actor and a digest only. Never accept a client-supplied patch. */
    public function preview(User $actor, ?int $requestId, array $ids = []): array
    {
        self::authorize($actor);
        $review = DB::transaction(fn () => $this->build($requestId, $ids));
        $token = $review->canApply() ? Crypt::encryptString(json_encode([
            'actor' => $actor->id, 'until' => now()->addMinutes(15)->timestamp, 'request' => $requestId,
            'ids' => $ids, 'hash' => $review->fingerprint(),
        ], JSON_THROW_ON_ERROR)) : null;

        return compact('review', 'token');
    }

    public function confirm(User $actor, string $token, string $reason): CleanupReview
    {
        self::authorize($actor);
        try {
            $input = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            $this->stale();
        }
        abort_unless(($input['actor'] ?? null) === $actor->id, 403);

        return DB::transaction(function () use ($actor, $input, $reason) {
            $review = $this->build($input['request'], $input['ids']);
            if ($input['until'] <= now()->timestamp || ! $review->canApply()
                || ! hash_equals($input['hash'], $review->fingerprint())) {
                $this->stale();
            }
            self::authorize($actor);
            Model::withoutEvents(fn () => $review->apply($actor, $reason));

            return $review;
        }, 3);
    }

    private function stale(): never
    {
        throw ValidationException::withMessages(['preview' => 'The preview expired or the records changed. Nothing was changed. Review a new preview.']);
    }

    private function build(?int $requestId, array $ids): CleanupReview
    {
        if ($requestId !== null) {
            $root = CareRequest::where('is_system_generated', false)->lockForUpdate()->findOrFail($requestId);
            $review = new CleanupReview($root);
            $this->archive($review, $root);

            return $review;
        }

        $review = new CleanupReview(null);
        $bookings = CareBooking::whereKey($ids)->orderBy('id')->lockForUpdate()->get();
        if (! $ids || count($ids) > self::BATCH_SIZE || count($ids) !== $bookings->count()) {
            $this->stale();
        }
        $requests = CareRequest::whereKey($bookings->pluck('care_request_id'))->orderBy('id')->lockForUpdate()->get();
        $review->watch($requests);
        $review->requests = $requests->keyBy('id')->all();
        $this->visits->inspect($bookings, $review, true);

        return $review;
    }

    private function archive(CleanupReview $review, CareRequest $root): void
    {
        if ($root->staff_archived_at) {
            $review->blocked[] = 'This request is already archived.';

            return;
        }

        $arrangements = CareArrangement::where('source_care_request_id', $root->id)->orderBy('id')->lockForUpdate()->get();
        $plans = CarePlan::forSourceRequest($root)->orderBy('id')->lockForUpdate()->get();
        $needs = CareArrangementNeed::whereIn('care_arrangement_id', $arrangements->modelKeys())->orderBy('id')->lockForUpdate()->get();
        $offers = CarePlanScheduleChange::where('status', 'pending')->where(fn ($q) => $q
            ->whereIn('care_plan_id', $plans->modelKeys())->orWhereIn('care_arrangement_need_id', $needs->modelKeys()))
            ->orderBy('id')->lockForUpdate()->get();

        $posts = CareRequest::where(fn ($q) => $q->whereKey($root->id)
            ->orWhereIn('id', $plans->pluck('source_care_request_id'))
            ->orWhere(fn ($q) => $q->where('is_system_generated', true)->where(fn ($q) => $q
                ->whereIn('care_plan_id', $plans->modelKeys())->orWhereIn('care_arrangement_id', $arrangements->modelKeys()))))
            ->orderBy('id')->lockForUpdate()->get();
        $bookings = CareBooking::where(fn ($q) => $q->whereIn('care_request_id', $posts->modelKeys())
            ->orWhereIn('care_plan_id', $plans->modelKeys())->orWhereIn('care_arrangement_need_id', $needs->modelKeys()))
            ->orderBy('id')->lockForUpdate()->get();

        foreach ([$posts, $plans, $arrangements, $bookings] as $set) {
            foreach ($set as $row) {
                if ($row->family_account_id != $root->family_account_id || ! $root->family_account_id) {
                    $review->blocked[] = 'Inconsistent household links. Review with an administrator.';

                    return;
                }
            }
            $review->watch($set);
        }
        $review->watch($needs);
        $review->watch($offers);
        $review->requests = $posts->keyBy('id')->all();
        foreach ($posts as $post) {
            if (($post->id !== $root->id && ! $post->is_system_generated)
                || ($post->care_plan_id && ! $plans->contains($post->care_plan_id))
                || ($post->care_arrangement_id && ! $arrangements->contains($post->care_arrangement_id))) {
                $review->blocked[] = 'Request #'.$post->id.' is linked to another schedule. Review its original posting.';
            }
            if (! $post->staff_archived_at) {
                $status = $post->status === 'expired' ? 'expired' : 'cancelled';
                $review->change($post, 'Request', $status, 'Archive · '.$post->title, ['staff_archived_at' => now()]);
            }
        }
        foreach ($bookings as $booking) {
            if (! isset($review->requests[$booking->care_request_id])
                || ($booking->care_plan_id && ! $plans->contains($booking->care_plan_id))) {
                $review->blocked[] = 'Visit #'.$booking->id.' spans another posting or plan.';
            }
        }
        foreach ($plans as $plan) {
            if (in_array($plan->status, ['ended', 'cancelled', 'expired', 'declined'])) {
                $review->preserved[] = 'Plan #'.$plan->id.' · '.$plan->status;
            } elseif (! $plan->ends_on || $plan->ends_on->gte(today()) || $plan->next_booking_id) {
                $review->blocked[] = 'Plan #'.$plan->id.' ('.$plan->status.') still has an active schedule or next visit.';
            } else {
                $review->change($plan, 'Plan', 'ended', 'Schedule ended '.$plan->ends_on->toDateString(),
                    ['ended_at' => now(), 'resumes_on' => null]);
            }
        }
        foreach ($arrangements as $arrangement) {
            if ($arrangement->status === 'active') {
                $review->change($arrangement, 'Arrangement', 'ended', 'Retire the linked coverage schedule.');
            }
        }
        foreach ($needs as $need) {
            if ($need->status === 'needed' && $need->ends_at?->isFuture()) {
                $review->change($need, 'Coverage need', 'waived', 'Unassigned · '.$need->starts_at?->format('M j, Y H:i'));
            }
        }
        foreach ($offers as $offer) {
            $review->blocked[] = 'Resolve pending schedule offer #'.$offer->id.' before archiving.';
        }
        $this->outreach($review);
        $this->visits->inspect($bookings, $review, true);
    }

    private function outreach(CleanupReview $review): void
    {
        $ids = array_keys($review->requests);
        $rosters = CaregiverRoster::whereIn('care_request_id', $ids)->orderBy('id')->lockForUpdate()->get(['id', 'status', 'care_request_id']);
        $entries = CaregiverRosterEntry::whereIn('caregiver_roster_id', $rosters->modelKeys())
            ->whereIn('dispatch_status', ['queued', 'sending'])->with('caregiver:id,name')->orderBy('id')->lockForUpdate()->get();
        $review->watch($rosters);
        $review->watch($entries);
        foreach ($entries as $entry) {
            if ($entry->dispatch_status === 'sending') {
                $review->blocked[] = 'Roster message #'.$entry->id.' is already being sent. Recheck after it finishes.';

                continue;
            }
            $review->change($entry, 'Roster outreach', 'blocked',
                'Roster #'.$entry->caregiver_roster_id.' · '.$entry->caregiver?->name.($entry->send_sms ? ' · Includes SMS' : ''),
                ['dispatch_note' => 'Request archived silently by staff.'], 'dispatch_status');
        }
        foreach ([
            [CareRequestApplication::class, ['applied', 'shortlisted'], 'Application', 'not_selected'],
            [CareRequestInvitation::class, ['pending'], 'Invitation', 'cancelled'],
            [CareRequestRecruitment::class, ['queued', 'sending'], 'Recruitment email', 'skipped'],
        ] as [$model, $states, $label, $to]) {
            $rows = $model::whereIn('care_request_id', $ids)->whereIn('status', $states)->with('caregiver:id,name')
                ->orderBy('id')->lockForUpdate()->get();
            $review->watch($rows);
            foreach ($rows as $item) {
                if ($item->status === 'sending') {
                    $review->blocked[] = 'Recruitment email #'.$item->id.' is already being sent. Recheck after it finishes.';

                    continue;
                }
                $review->change($item, $label, $to, 'Request #'.$item->care_request_id.' · '.$item->caregiver?->name,
                    match ($model) {
                        CareRequestInvitation::class => ['expires_at' => now()],
                        CareRequestRecruitment::class => ['status_reason' => 'Request archived silently by staff.'],
                        default => [],
                    });
            }
        }
    }
}
