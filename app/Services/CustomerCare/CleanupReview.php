<?php

namespace App\Services\CustomerCare;

use App\Models\CareBooking;
use App\Models\CarePlan;
use App\Models\CarePlanEvent;
use App\Models\CareRequest;
use App\Models\User;
use App\Services\Booking\BookingTrustService;
use Illuminate\Database\Eloquent\Model;

/** The preview and the writer use the same list of explicit, history-preserving transitions. */
final class CleanupReview
{
    public array $changes = [];

    public array $blocked = [];

    public array $visits = [];

    public array $preserved = [];

    public array $requests = [];

    private array $versions = [];

    private array $writes = [];

    public function __construct(public readonly ?CareRequest $root) {}

    public function watch(iterable $records): void
    {
        foreach ($records as $record) {
            $this->versions[$record->getTable().':'.$record->getKey()] = $record->getRawOriginal();
        }
    }

    public function change(Model $record, string $label, string $to, string $detail, array $fields = [], string $column = 'status'): void
    {
        $key = $record->getTable().':'.$record->getKey();
        $this->changes[$key] = [
            'label' => $label, 'id' => $record->getKey(), 'from' => $record->{$column},
            'to' => $to, 'detail' => $detail,
        ];
        $this->writes[$key] = [$record, [$column => $to] + $fields];
    }

    public function fingerprint(): string
    {
        ksort($this->versions);

        return hash('sha256', serialize([$this->versions, $this->changes, $this->visits, $this->blocked]));
    }

    public function canApply(): bool
    {
        return ! $this->blocked && count($this->writes) > 0;
    }

    public function visitCount(): int
    {
        return count(array_filter($this->visits, fn ($row) => $row['action'] === 'Cancel'));
    }

    /** Called only after locking and matching the exact approved preview. */
    public function apply(User $actor, string $reason): void
    {
        $byRequest = [];
        foreach ($this->writes as $key => [$model, $attributes]) {
            $previous = $this->changes[$key]['from'];
            if ($model instanceof CareBooking) {
                $attributes += ['cancelled_at' => now(), 'cancelled_by_user_id' => $actor->id,
                    'cancellation_reason' => 'Administrative cleanup of an unused past visit.'];
                $byRequest[$model->care_request_id][] = $model->id;
            }
            // Never call live cancellation, withdrawal or payment flows here. Even after-commit
            // model observers can enqueue messages. Retain the audit trail explicitly instead.
            $model->forceFill($attributes)->saveQuietly();
            if ($model instanceof CareBooking) {
                app(BookingTrustService::class)->recordEvent($model, $actor->id, $actor->role,
                    'silent_cleanup', ['previous_status' => $previous, 'care_request_id' => $model->care_request_id]);
            } elseif ($model instanceof CarePlan) {
                CarePlanEvent::create(['care_plan_id' => $model->id, 'actor_user_id' => $actor->id,
                    'event_type' => 'silent_cleanup', 'reason' => 'Past schedule archived by staff.',
                    'payload' => ['previous_status' => $previous, 'care_request_id' => $this->root->id]]);
            }
        }

        $care = app(ManagedCareService::class);
        if ($this->root) {
            foreach ($this->requests as $request) {
                if ($request->id !== $this->root->id && isset($this->writes['care_requests:'.$request->id])) {
                    $care->audit($actor, $request, 'silent_request_cleanup', $reason, ['source_request_id' => $this->root->id]);
                }
            }
            $care->audit($actor, $this->root, 'silent_request_cleanup', $reason, [
                'request_ids' => array_keys($this->requests), 'archived' => true,
                'changes' => array_map(fn ($entry) => array_diff_key($entry, ['detail' => true]), $this->changes),
            ]);
        } else {
            foreach ($byRequest as $id => $bookingIds) {
                $care->audit($actor, $this->requests[$id], 'silent_booking_cleanup', $reason, [
                    'cancelled_booking_ids' => $bookingIds, 'previous_status' => 'scheduled',
                ]);
            }
        }
    }
}
