<?php

namespace App\Services\Family;

use App\Models\CareRequest;
use App\Models\CareTask;
use App\Models\FamilyAccount;
use App\Models\FamilyHouseholdProfile;
use App\Models\FamilyRecipientProfile;
use App\Models\User;
use App\Services\FamilyAccounts\FamilyAccountContext;
use App\Support\FunnelTracker;
use App\Support\WeeklySchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HomepageCareRequestService
{
    public const STEPS = ['Care needs', 'Schedule', 'Care details', 'Finish'];

    public static function defaults(): array
    {
        return ['care_for' => '', 'tasks' => [], 'zip' => '', 'request_type' => 'one_time',
            'start_date' => now(config('app.timezone'))->addDay()->toDateString(), 'start_time' => '09:00',
            'duration' => '120', 'custom_hours' => '', 'days' => [],
            'different_hours' => false, 'day_schedule' => [], 'end_date' => '',
            'recipient_name' => '', 'relationship' => '', 'address_line1' => '', 'address_line2' => '',
            'city' => '', 'state' => 'NC', 'notes' => ''];
    }

    /** Validate each step on the server, including all steps again before publication. */
    public function validate(array $input, ?int $step = null): array
    {
        $form = array_replace(self::defaults(), Arr::only($input, array_keys(self::defaults())));
        foreach ($form as $key => $value) {
            if (is_string($value)) {
                $form[$key] = trim($value);
            }
        }
        if (is_string($form['state'])) {
            $form['state'] = strtoupper($form['state']);
        }
        $rules = [
            1 => ['care_for' => ['required', Rule::in(['self', 'other'])], 'zip' => ['required', 'regex:/^\d{5}$/'],
                'tasks' => ['required', 'array', 'min:1', 'max:20'], 'tasks.*' => ['required', 'integer', 'distinct', 'exists:care_tasks,id']],
            2 => ['request_type' => ['required', Rule::in(['one_time', 'recurring'])], 'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
                'start_time' => ['required', 'date_format:H:i'], 'duration' => ['required', Rule::in([...range(60, 720, 30), '12_plus'])],
                'custom_hours' => $form['duration'] === '12_plus' && ($form['request_type'] !== 'recurring' || ! $form['different_hours'])
                    ? ['required', 'numeric', 'min:12.5', 'max:24', 'multiple_of:0.5'] : ['nullable'],
                'different_hours' => ['required', 'boolean'], 'days' => ['array', 'max:7'], 'days.*' => ['integer', 'distinct', Rule::in(range(0, 6))],
                'day_schedule' => ['array', 'max:7'],
                'end_date' => $form['request_type'] === 'recurring' ? ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'] : ['nullable']],
            3 => ['recipient_name' => [Rule::requiredIf($form['care_for'] !== 'self'), 'nullable', 'string', 'min:2', 'max:100'],
                'relationship' => [Rule::requiredIf($form['care_for'] !== 'self'), 'nullable', Rule::in(FamilyOnboardingService::RELATIONSHIPS)],
                'address_line1' => ['required', 'string', 'max:200'], 'address_line2' => ['nullable', 'string', 'max:100'],
                'city' => ['required', 'string', 'max:100'],
                'state' => ['required', Rule::in(explode(' ', 'AL AK AZ AR CA CO CT DE FL GA HI ID IL IN IA KS KY LA ME MD MA MI MN MS MO MT NE NV NH NJ NM NY NC ND OH OK OR PA RI SC SD TN TX UT VT VA WA WV WI WY DC'))],
                'notes' => ['nullable', 'string', 'max:2000']],
        ];
        if ($form['request_type'] === 'recurring') {
            $rules[2]['days'] = ['required', 'array', 'min:1', 'max:7'];
            if ($form['different_hours'] && is_array($form['days'])) {
                $days = array_filter($form['days'], fn ($day) => is_int($day) || (is_string($day) && ctype_digit($day)));
                foreach (array_intersect(range(0, 6), array_map('intval', $days)) as $day) {
                    $rules[2]['day_schedule.'.$day.'.start_time'] = ['required', 'date_format:H:i'];
                    $rules[2]['day_schedule.'.$day.'.duration'] = ['required', Rule::in([...range(60, 720, 30), '12_plus'])];
                    $rules[2]['day_schedule.'.$day.'.custom_hours'] = data_get($form, 'day_schedule.'.$day.'.duration') === '12_plus'
                        ? ['required', 'numeric', 'min:12.5', 'max:24', 'multiple_of:0.5'] : ['nullable'];
                }
            }
        }
        $selected = $step ? $rules[$step] : array_merge(...array_values($rules));
        // Prefix fields for Livewire while keeping cross-field validation references valid.
        $selected = collect($selected)->mapWithKeys(fn ($value, $key) => ['form.'.$key => array_map(
            fn ($rule) => $rule === 'after_or_equal:start_date' ? 'after_or_equal:form.start_date' : $rule, $value)])->all();
        Validator::make(['form' => $form], $selected, [
            'form.care_for.required' => 'Choose who the care is for.', 'form.tasks.required' => 'Choose at least one kind of help.',
            'form.tasks.min' => 'Choose at least one kind of help.', 'form.zip.regex' => 'Enter a five-digit ZIP code.',
            'form.days.required' => 'Choose at least one day each week.', 'form.days.min' => 'Choose at least one day each week.',
            'form.start_date.after_or_equal' => 'Choose today or a future date.', 'form.end_date.after_or_equal' => 'The end date must be on or after the start date.',
            'form.custom_hours.required' => 'Enter the total number of hours for this visit.',
            'form.custom_hours.multiple_of' => 'Use half-hour increments, such as 12.5 or 13 hours.',
            'form.day_schedule.*.custom_hours.required' => 'Enter the total number of hours for this day.',
            'form.day_schedule.*.custom_hours.multiple_of' => 'Use half-hour increments, such as 12.5 or 13 hours.',
        ], ['form.start_date' => 'start date', 'form.start_time' => 'start time', 'form.duration' => 'visit length',
            'form.custom_hours' => 'total hours', 'form.day_schedule.*.custom_hours' => 'total hours',
            'form.recipient_name' => 'care recipient’s name', 'form.address_line1' => 'street address', 'form.city' => 'city',
            'form.relationship' => 'relationship', 'form.zip' => 'ZIP code'])->validate();
        if ($step === null || $step === 2) {
            $this->schedule($form);
        }

        return $form;
    }

    public function schedule(array $form): array
    {
        $zone = config('app.timezone');
        if ($form['request_type'] === 'one_time') {
            $start = CarbonImmutable::parse($form['start_date'].' '.$form['start_time'], $zone);
            if ($start->format('Y-m-d H:i') !== $form['start_date'].' '.$form['start_time']) {
                throw ValidationException::withMessages(['form.start_time' => 'This local time is unavailable because the clocks change. Choose another start time.']);
            }
            if (! $start->isFuture()) {
                throw ValidationException::withMessages(['form.start_time' => 'Choose a start time that is still in the future.']);
            }

            return ['requested_start_at' => $start, 'requested_end_at' => $start->addMinutes($this->durationMinutes($form))];
        }
        $slots = [];
        foreach (array_unique(array_map('intval', $form['days'])) as $day) {
            $time = $form['different_hours'] ? $form['day_schedule'][$day]['start_time'] : $form['start_time'];
            $duration = $this->durationMinutes($form['different_hours'] ? $form['day_schedule'][$day] : $form);
            $minutes = WeeklySchedule::timeToMinutes($time) + $duration;
            if ($minutes >= 1440) {
                $field = $form['different_hours'] ? 'form.day_schedule.'.$day.'.start_time' : 'form.start_time';
                throw ValidationException::withMessages([$field => 'Recurring visits need to finish on the same day. Choose an earlier start or shorter visit.']);
            }
            $slots[] = ['day' => $day, 'start_time' => $time, 'end_time' => sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60)];
        }
        $slots = WeeklySchedule::normalize($slots);
        $firstDate = CarbonImmutable::parse($form['start_date'], $zone)->startOfDay();
        $firstVisit = null;
        for ($offset = 0; $offset <= 7 && ! $firstVisit; $offset++) {
            $date = $firstDate->addDays($offset);
            foreach ($slots as $slot) {
                $visit = $date->setTimeFromTimeString($slot['start_time']);
                if ($date->dayOfWeek === $slot['day'] && $visit->isFuture()) {
                    $firstVisit = $visit;
                    break;
                }
            }
        }
        if (! $firstVisit || ($form['end_date'] && $firstVisit->toDateString() > $form['end_date'])) {
            throw ValidationException::withMessages(['form.end_date' => 'These dates do not include a future visit on your selected days.']);
        }

        return ['recurring_days' => WeeklySchedule::days($slots), 'recurring_schedule' => $slots,
            'recurring_start_time' => $slots[0]['start_time'], 'recurring_end_time' => $slots[0]['end_time'],
            'recurring_starts_on' => $firstVisit->toDateString(), 'recurring_ends_on' => $form['end_date'] ?: null];
    }

    public function publish(User $actor, array $input, string $key): CareRequest
    {
        $actor = $actor->fresh();
        abort_unless($actor?->role === 'family' && ! $actor->access_revoked_at, 403);
        Validator::make(['key' => $key], ['key' => ['required', 'uuid']])->validate();
        $accounts = app(FamilyAccountContext::class);

        return DB::transaction(function () use ($actor, $input, $key, $accounts) {
            $ownership = $accounts->ownershipAttributes($actor);
            FamilyAccount::whereKey($ownership['family_account_id'])->lockForUpdate()->firstOrFail();
            // Recheck access after obtaining the household lock.
            abort_unless($accounts->canAccessAccount($actor, $ownership['family_account_id']), 403);
            $existing = CareRequest::where('homepage_submission_key', $key)->first();
            if ($existing) {
                abort_unless($existing->created_by_user_id === $actor->id && $accounts->canAccessRecord($actor, $existing), 403);

                return $existing;
            }
            $form = $this->validate($input);
            $tasks = CareTask::whereIn('id', $form['tasks'])->orderBy('name')->get();
            $scope = $tasks->pluck('name')->implode(', ');
            $request = new CareRequest([
                ...$ownership, 'created_by_user_id' => $actor->id, 'title' => ($form['request_type'] === 'recurring' ? 'Recurring care' : 'Care visit').' in '.$form['city'],
                'scope_of_work' => $scope, 'additional_info' => $form['notes'] ?: null,
                'time_expectations' => 'Please follow the requested schedule.', 'home_access_notes' => 'Home access details will be shared after hire.',
                'preferred_response_hours' => 12, 'status' => CareRequest::STATUS_OPEN, 'is_private' => false,
                'request_type' => $form['request_type'], ...$this->schedule($form),
                ...Arr::only($form, ['address_line1', 'address_line2', 'city', 'state', 'zip']),
            ]);
            $request->forceFill(['homepage_submission_key' => $key])->save();
            $request->tasks()->sync($tasks->modelKeys());
            $self = $form['care_for'] === 'self';
            $recipient = ['recipient_is_requester' => $self, 'full_name' => $self ? $actor->name : $form['recipient_name'],
                'relationship_to_family' => $self ? 'Self' : $form['relationship'], 'care_notes' => $form['notes'] ?: null];
            $request->recipient()->create($recipient);
            // Existing families may be posting for a different relative; retain their saved defaults.
            FamilyHouseholdProfile::firstOrCreate(['family_account_id' => $ownership['family_account_id']],
                [...$ownership, ...Arr::only($form, ['address_line1', 'address_line2', 'city', 'state', 'zip'])]);
            FamilyRecipientProfile::firstOrCreate(['family_account_id' => $ownership['family_account_id']], [...$ownership, ...$recipient]);
            app(FamilyOnboardingService::class)->completeFromPostedRequest($actor, $request);
            FunnelTracker::track('care_request_published', $actor, $request, ['source' => 'homepage', 'request_type' => $request->request_type,
                'tasks_count' => $tasks->count(), 'is_private' => false]);

            return $request;
        }, 3);
    }

    private function durationMinutes(array $schedule): int
    {
        return $schedule['duration'] === '12_plus'
            ? (int) round((float) $schedule['custom_hours'] * 60)
            : (int) $schedule['duration'];
    }
}
