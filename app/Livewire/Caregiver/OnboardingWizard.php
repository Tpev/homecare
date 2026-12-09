<?php

namespace App\Livewire\Caregiver;

use App\Livewire\Concerns\ManagesCaregiverBackground;
use App\Models\CaregiverModerationLog;
use App\Models\CaregiverProfile;
use App\Models\CaregiverProfileVersion;
use App\Models\Language;
use App\Models\Skill;
use App\Services\Caregiver\CaregiverBackgroundService;
use App\Services\Images\CaregiverProfilePhotoProcessor;
use App\Services\Ops\OpsAlertService;
use App\Support\CaregiverDemographics;
use App\Support\CaregiverOnboardingState;
use App\Support\FunnelTracker;
use App\Support\StaffAccess;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\WithFileUploads;
use RuntimeException;
use Throwable;

#[Layout('layouts.app')]
class OnboardingWizard extends Component
{
    use ManagesCaregiverBackground;
    use WithFileUploads;

    private const ACTIVE_PROFILE_ONBOARDING_BLOCKED = 'active_profile_onboarding_blocked';

    public int $step = 1;

    public int $totalSteps = 5;

    public ?string $profile_photo_path = null;

    public $profile_photo = null;

    public string $bio = '';

    public ?int $years_experience = null;

    public string $date_of_birth = '';

    public string $gender = '';

    #[Locked]
    public string $originalGender = '';

    #[Locked]
    public string $originalDateOfBirth = '';

    public string $city = '';

    public string $state = '';

    public string $service_area_zip = '';

    public ?int $service_radius_miles = 10;

    public bool $is_accepting_new_clients = true;

    public array $selectedSkills = [];

    public array $selectedLanguages = [];

    public array $skillOptions = [];

    public array $languageOptions = [];

    // availability[day][] = ['start' => '09:00', 'end' => '17:00']
    public array $availability = [];

    public CaregiverProfile $profile;

    public array $usStates = [
        'AL' => 'Alabama', 'AZ' => 'Arizona', 'AR' => 'Arkansas', 'CA' => 'California', 'CO' => 'Colorado',
        'CT' => 'Connecticut', 'DE' => 'Delaware', 'FL' => 'Florida', 'GA' => 'Georgia', 'ID' => 'Idaho',
        'IL' => 'Illinois', 'IN' => 'Indiana', 'IA' => 'Iowa', 'KS' => 'Kansas', 'KY' => 'Kentucky',
        'LA' => 'Louisiana', 'ME' => 'Maine', 'MD' => 'Maryland', 'MA' => 'Massachusetts', 'MI' => 'Michigan',
        'MN' => 'Minnesota', 'MS' => 'Mississippi', 'MO' => 'Missouri', 'MT' => 'Montana', 'NE' => 'Nebraska',
        'NV' => 'Nevada', 'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NM' => 'New Mexico', 'NY' => 'New York',
        'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio', 'OK' => 'Oklahoma', 'OR' => 'Oregon',
        'PA' => 'Pennsylvania', 'RI' => 'Rhode Island', 'SC' => 'South Carolina', 'SD' => 'South Dakota',
        'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah', 'VT' => 'Vermont', 'VA' => 'Virginia',
        'WA' => 'Washington', 'WV' => 'West Virginia', 'WI' => 'Wisconsin', 'WY' => 'Wyoming',
        'DC' => 'District of Columbia',
    ];

    public function boot(): void
    {
        $user = auth()->user()?->fresh();
        abort_unless($user?->role === 'caregiver' && StaffAccess::allowsUser($user), 403);
    }

    public function mount(): void
    {
        $user = auth()->user();
        abort_unless($user && $user->role === 'caregiver', 403);

        $this->profile = CaregiverProfile::firstOrCreate(
            ['user_id' => $user->id],
            ['status' => 'draft']
        );

        if ($this->redirectActiveProfileToDashboard()) {
            return;
        }

        $this->initializeCaregiverBackground($this->profile);

        $this->skillOptions = Skill::query()->orderBy('name')->get(['id', 'name'])->toArray();
        $this->languageOptions = Language::query()->orderBy('name')->get(['id', 'name'])->toArray();

        $this->bio = (string) $this->profile->bio;
        $this->years_experience = $this->profile->years_experience;
        $this->date_of_birth = CaregiverDemographics::birthDate($user->getRawOriginal('date_of_birth'))?->format('Y-m-d') ?? '';
        $this->originalDateOfBirth = $this->date_of_birth;
        $this->gender = (string) $this->profile->gender;
        $this->originalGender = $this->gender;
        $this->city = (string) $user->city;
        $this->state = (string) $user->state;
        $this->service_area_zip = (string) $this->profile->service_area_zip;
        $this->service_radius_miles = $this->profile->service_radius_miles ?: 10;
        $this->is_accepting_new_clients = (bool) $this->profile->is_accepting_new_clients;
        $this->profile_photo_path = $this->profile->profile_photo_path;

        $this->selectedSkills = $this->profile->skills()->pluck('skills.id')->all();
        $this->selectedLanguages = $this->profile->languages()->pluck('languages.id')->all();

        $this->availability = collect(range(0, 6))->mapWithKeys(
            fn (int $day) => [$day => []]
        )->toArray();

        foreach ($this->profile->availabilities()->orderBy('day_of_week')->orderBy('start_time')->get() as $slot) {
            $this->availability[$slot->day_of_week][] = [
                'start' => substr($slot->start_time, 0, 5),
                'end' => substr($slot->end_time, 0, 5),
            ];
        }

        $requestedStep = request()->integer('step');
        if ($requestedStep >= 1 && $requestedStep <= $this->totalSteps) {
            $this->step = $requestedStep;
        }

        app(CaregiverOnboardingState::class)->trackStepViewed($user, CaregiverOnboardingState::STEP_PROFILE_BASICS);
    }

    public function addRange(int $day): void
    {
        if ($this->redirectActiveProfileToDashboard()) {
            return;
        }

        $this->availability[$day][] = ['start' => '09:00', 'end' => '17:00'];
    }

    public function removeRange(int $day, int $index): void
    {
        if ($this->redirectActiveProfileToDashboard()) {
            return;
        }

        unset($this->availability[$day][$index]);
        $this->availability[$day] = array_values($this->availability[$day]);
    }

    public function nextStep(): void
    {
        $user = auth()->user();
        abort_unless($user && $user->role === 'caregiver', 403);

        if ($this->redirectActiveProfileToDashboard()) {
            return;
        }

        $completedStep = $this->step;

        try {
            $this->validateStep();
        } catch (ValidationException $exception) {
            app(CaregiverOnboardingState::class)->trackStepError(
                $user,
                $this->onboardingStepKey($completedStep),
                $exception->errors()
            );

            throw $exception;
        }

        $saveBackground = $completedStep === 2
            && ($this->profile->requiresCareBackground() || $this->caregiverBackgroundWasStarted());
        if (! $this->saveDraft(false, $saveBackground)) {
            return;
        }

        $this->step = min($this->step + 1, $this->totalSteps);

        FunnelTracker::track('caregiver_onboarding_step_completed', $user, $this->profile, [
            'step_number' => $completedStep,
            'flow' => $this->onboardingStepKey($completedStep),
        ]);
    }

    public function previousStep(): void
    {
        if ($this->redirectActiveProfileToDashboard()) {
            return;
        }

        $this->step = max($this->step - 1, 1);
    }

    public function submitForReview(): void
    {
        $user = auth()->user();
        abort_unless($user && $user->role === 'caregiver', 403);

        if ($this->redirectActiveProfileToDashboard()) {
            return;
        }

        $this->step = $this->totalSteps;
        try {
            $this->validateForSubmission();
        } catch (ValidationException $exception) {
            app(CaregiverOnboardingState::class)->trackStepError(
                $user,
                CaregiverOnboardingState::STEP_PROFILE_BASICS,
                $exception->errors()
            );

            throw $exception;
        }

        if (! $this->identityIsApproved()) {
            $this->addError('identity_verification', 'Please complete identity verification before submitting for review.');
            app(CaregiverOnboardingState::class)->trackStepError($user, CaregiverOnboardingState::STEP_PROFILE_BASICS, [
                'identity_verification' => ['identity_verification'],
            ]);

            return;
        }

        if (! $this->taskPreferencesAreComplete()) {
            $this->addError('task_preferences', 'Select the tasks you are comfortable with before submitting.');
            app(CaregiverOnboardingState::class)->trackStepError($user, CaregiverOnboardingState::STEP_PROFILE_BASICS, [
                'task_preferences' => ['task_preferences'],
            ]);

            return;
        }

        $saveBackground = $this->profile->requiresCareBackground()
            || $this->profile->careBackgroundIsAnswered()
            || $this->caregiverBackgroundWasStarted();
        if (! $this->saveDraft(true, $saveBackground)) {
            return;
        }

        app(OpsAlertService::class)->notifyCaregiverReadyForReview($user, $this->profile->fresh());
        FunnelTracker::track('caregiver_onboarding_submitted_for_review', $user, $this->profile->fresh());

        session()->flash('status', 'Profile submitted. Review usually takes up to 1 business day.');
        $this->redirect(route('caregiver.setup.index', absolute: false), navigate: true);
    }

    private function validateStep(): void
    {
        $rules = match ($this->step) {
            1 => [
                'bio' => ['required', 'string', 'min:40', 'max:2000'],
                'years_experience' => ['required', 'integer', 'min:0', 'max:60'],
                'date_of_birth' => $this->dateOfBirthRules(),
                'gender' => [Rule::requiredIf($this->profile->requiresDemographics()), 'nullable', Rule::in(array_keys(CaregiverDemographics::genderOptions()))],
                'city' => ['required', 'string', 'max:120'],
                'state' => ['required', Rule::in(array_keys($this->usStates))],
                'profile_photo' => $this->profilePhotoRules(),
                'selectedLanguages' => ['required', 'array', 'min:1'],
                'selectedLanguages.*' => ['integer', Rule::exists('languages', 'id')],
            ],
            2 => [],
            3 => [
                'service_area_zip' => ['required', 'string', 'max:15'],
                'service_radius_miles' => ['required', 'integer', 'min:1', 'max:60'],
            ],
            4 => [
                'availability' => ['required', 'array'],
            ],
            default => [
                'is_accepting_new_clients' => ['required', 'boolean'],
            ],
        };

        if ($rules !== []) {
            $this->validate($rules, $this->validationMessages());
        }

        if ($this->step === 2) {
            $this->validateCaregiverBackground($this->profile->requiresCareBackground());
        }

        if ($this->step === 4) {
            $this->validateAvailabilityRanges();
        }
    }

    private function isQuarterHour(string $hhmm): bool
    {
        if (! preg_match('/^\d{2}:\d{2}$/', $hhmm)) {
            return false;
        }

        [$h, $m] = array_map('intval', explode(':', $hhmm));

        return $h >= 0 && $h <= 23 && in_array($m, [0, 15, 30, 45], true);
    }

    private function toMinutes(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));

        return $h * 60 + $m;
    }

    private function validateAvailabilityRanges(): void
    {
        $enabledDays = 0;

        foreach ($this->availability as $day => $dayRanges) {
            if (count($dayRanges) === 0) {
                continue;
            }

            $enabledDays++;
            $windows = [];

            foreach ($dayRanges as $idx => $range) {
                $start = (string) Arr::get($range, 'start', '');
                $end = (string) Arr::get($range, 'end', '');

                if (! $this->isQuarterHour($start) || ! $this->isQuarterHour($end)) {
                    throw ValidationException::withMessages(["availability.$day.$idx" => 'Times must be in 15-minute increments.']);
                }

                $startMin = $this->toMinutes($start);
                $endMin = $this->toMinutes($end);

                if ($startMin >= $endMin) {
                    throw ValidationException::withMessages(["availability.$day.$idx" => 'End time must be after start time.']);
                }

                $windows[] = [$startMin, $endMin];
            }

            usort($windows, fn ($a, $b) => $a[0] <=> $b[0]);

            for ($i = 1; $i < count($windows); $i++) {
                if ($windows[$i][0] < $windows[$i - 1][1]) {
                    throw ValidationException::withMessages(["availability.$day" => 'Overlapping ranges are not allowed.']);
                }
            }
        }

        if ($enabledDays === 0) {
            throw ValidationException::withMessages(['availability' => 'Add at least one availability range.']);
        }
    }

    private function saveDraft(bool $submitForReview, bool $saveBackground): bool
    {
        $this->validate(['gender' => ['nullable', Rule::in(array_keys(CaregiverDemographics::genderOptions()))]]);
        $photoProcessor = app(CaregiverProfilePhotoProcessor::class);
        $backgroundService = app(CaregiverBackgroundService::class);
        $newProfilePhotoPath = null;
        $previousProfilePhotoPath = $this->profile_photo_path;
        $backgroundUploads = [];
        $obsoleteBackgroundPaths = [];

        try {
            if ($this->profile_photo) {
                $newProfilePhotoPath = $photoProcessor->store($this->profile_photo);
            }
            if ($saveBackground) {
                $backgroundUploads = $backgroundService->storeUploads(
                    $this->certificationDocuments,
                    $this->selectedCertificationTypeIds(),
                );
            }
        } catch (Throwable $exception) {
            $photoProcessor->deleteIfManaged($newProfilePhotoPath);
            $backgroundService->discardUploads($backgroundUploads);

            throw $exception;
        }

        try {
            DB::transaction(function () use (
                $submitForReview,
                $saveBackground,
                $newProfilePhotoPath,
                $backgroundUploads,
                $backgroundService,
                &$obsoleteBackgroundPaths,
            ) {
                $user = auth()->user();

                $persistedProfile = CaregiverProfile::query()
                    ->lockForUpdate()
                    ->where('user_id', $user->id)
                    ->findOrFail($this->profile->getKey());

                if ($persistedProfile->status === 'active') {
                    throw new RuntimeException(self::ACTIVE_PROFILE_ONBOARDING_BLOCKED);
                }

                // Never let a stale onboarding tab overwrite a newer moderation decision.
                $this->profile = $persistedProfile;

                if ($newProfilePhotoPath) {
                    $this->profile_photo_path = $newProfilePhotoPath;
                }

                $user->forceFill([
                    'city' => trim($this->city),
                    'state' => strtoupper($this->state),
                    'date_of_birth' => $this->date_of_birth ?: null,
                ])->save();

                $this->profile->user()->associate($user);

                if (! $this->profile->slug) {
                    $this->profile->slug = Str::slug($user->name.'-'.$user->id);
                }

                $this->profile->fill([
                    'profile_photo_path' => $this->profile_photo_path,
                    'bio' => trim($this->bio),
                    'years_experience' => $this->years_experience,
                    'service_area_zip' => trim($this->service_area_zip),
                    'service_radius_miles' => $this->service_radius_miles,
                    'is_accepting_new_clients' => $this->is_accepting_new_clients,
                ]);
                if ($this->gender !== $this->originalGender) {
                    $this->profile->gender = $this->gender ?: null;
                }

                if ($submitForReview) {
                    // Requesting a review must never remove an existing admin restriction.
                    if ($this->profile->status !== 'suspended') {
                        $this->profile->status = 'under_review';
                    }
                    $this->profile->review_submitted_at = now();
                    $this->profile->rejection_reason = null;

                    $user->forceFill([
                        'onboarding_completed_at' => now(),
                    ])->save();
                } elseif (! in_array($this->profile->status, ['active', 'under_review', 'suspended'], true)) {
                    $this->profile->status = 'draft';
                }

                $this->profile->save();

                $this->profile->skills()->sync($this->selectedSkills);
                $this->profile->languages()->sync($this->selectedLanguages);

                if ($saveBackground) {
                    $backgroundResult = $backgroundService->syncWithinTransaction(
                        $this->profile,
                        $this->selectedExperienceTypes,
                        $this->care_experience_notes,
                        $this->selectedCertificationTypes,
                        $this->certificationDetails,
                        $backgroundUploads,
                        $this->certificationDocumentsToRemove,
                    );
                    $obsoleteBackgroundPaths = $backgroundResult['obsolete_paths'];
                }

                $this->profile->availabilities()->delete();
                foreach ($this->availability as $day => $dayRanges) {
                    foreach ($dayRanges as $range) {
                        $this->profile->availabilities()->create([
                            'day_of_week' => (int) $day,
                            'start_time' => $range['start'],
                            'end_time' => $range['end'],
                        ]);
                    }
                }

                CaregiverProfileVersion::create([
                    'caregiver_profile_id' => $this->profile->id,
                    'user_id' => $user->id,
                    'reason' => $submitForReview ? 'submitted_for_review' : 'draft_save',
                    'snapshot' => [
                        'profile' => $this->profile->fresh()->toArray(),
                        'skills' => $this->profile->skills()->pluck('skills.id')->all(),
                        'languages' => $this->profile->languages()->pluck('languages.id')->all(),
                        'availability' => $this->availability,
                        'care_background' => $backgroundService->snapshot(
                            $this->profile->fresh(['careExperiences', 'certifications.type'])
                        ),
                    ],
                ]);

                if ($submitForReview) {
                    CaregiverModerationLog::create([
                        'caregiver_profile_id' => $this->profile->id,
                        'actor_user_id' => $user->id,
                        'action' => 'submitted',
                        'note' => 'Profile submitted for review',
                        'meta' => [
                            'status' => $this->profile->status,
                            'care_background_answered' => $this->profile->fresh()->careBackgroundIsAnswered(),
                        ],
                    ]);
                    app(\App\Services\Screening\CaregiverScreeningService::class)->sync($this->profile->fresh());
                }
            });
        } catch (Throwable $exception) {
            $photoProcessor->deleteIfManaged($newProfilePhotoPath);
            $backgroundService->discardUploads($backgroundUploads);

            if ($exception instanceof RuntimeException
                && $exception->getMessage() === self::ACTIVE_PROFILE_ONBOARDING_BLOCKED
            ) {
                $this->redirectActiveProfileToDashboard();

                return false;
            }

            throw $exception;
        }

        if ($newProfilePhotoPath) {
            $photoProcessor->deleteIfManaged($previousProfilePhotoPath);
            $this->profile_photo = null;
        }

        $backgroundService->deletePaths($obsoleteBackgroundPaths);
        if ($saveBackground) {
            $this->profile->refresh();
            $this->initializeCaregiverBackground($this->profile);
            $this->certificationDocuments = [];
            $this->certificationDocumentsToRemove = [];
        }

        $this->gender = (string) $this->profile->fresh()->gender;
        $this->originalGender = $this->gender;

        return true;
    }

    private function identityIsApproved(): bool
    {
        $this->profile->refresh();

        return (bool) $this->profile->identity_verified_at
            || $this->profile->identity_verification_status === 'approved';
    }

    private function taskPreferencesAreComplete(): bool
    {
        $this->profile->refresh();

        return $this->profile->skills()->exists();
    }

    private function insuranceIsComplete(): bool
    {
        $this->profile->refresh();

        return $this->profile->insuranceIsComplete();
    }

    private function validateForSubmission(): void
    {
        $this->validate([
            'bio' => ['required', 'string', 'min:40', 'max:2000'],
            'years_experience' => ['required', 'integer', 'min:0', 'max:60'],
            'date_of_birth' => $this->dateOfBirthRules(),
            'gender' => [Rule::requiredIf($this->profile->requiresDemographics()), 'nullable', Rule::in(array_keys(CaregiverDemographics::genderOptions()))],
            'city' => ['required', 'string', 'max:120'],
            'state' => ['required', Rule::in(array_keys($this->usStates))],
            'profile_photo' => $this->profilePhotoRules(),
            'selectedLanguages' => ['required', 'array', 'min:1'],
            'selectedLanguages.*' => ['integer', Rule::exists('languages', 'id')],
            'service_area_zip' => ['required', 'string', 'max:15'],
            'service_radius_miles' => ['required', 'integer', 'min:1', 'max:60'],
            'availability' => ['required', 'array'],
            'is_accepting_new_clients' => ['required', 'boolean'],
        ], $this->validationMessages());

        $this->validateAvailabilityRanges();
        $this->validateCaregiverBackground(
            $this->profile->requiresCareBackground() || $this->caregiverBackgroundWasStarted()
        );
    }

    private function onboardingStepKey(int $step): string
    {
        return $step === 2
            ? CaregiverOnboardingState::STEP_CARE_BACKGROUND
            : CaregiverOnboardingState::STEP_PROFILE_BASICS;
    }

    private function dateOfBirthRules(): array
    {
        $rules = ['required', 'date', 'before_or_equal:'.now()->subYears(18)->toDateString()];
        if ($this->profile->requiresDemographics() || $this->date_of_birth !== $this->originalDateOfBirth) {
            $rules[] = 'after:'.now()->subYears(121)->toDateString();
        }

        return $rules;
    }

    public function updatedProfilePhoto(): void
    {
        if ($this->redirectActiveProfileToDashboard()) {
            return;
        }

        $this->resetErrorBag('profile_photo');
        $this->validateOnly('profile_photo', ['profile_photo' => $this->profilePhotoRules()], $this->validationMessages());
    }

    private function redirectActiveProfileToDashboard(): bool
    {
        $user = auth()->user();
        if (! $user || $user->role !== 'caregiver') {
            return false;
        }

        $status = CaregiverProfile::query()
            ->where('user_id', $user->id)
            ->whereKey($this->profile->id)
            ->value('status');

        abort_if($status === null, 403);

        if ($status !== 'active') {
            return false;
        }

        session()->flash('status', 'Your caregiver profile is active. Use My Caregiver Profile to make updates.');
        $this->redirect(route('dashboard', absolute: false), navigate: true);

        return true;
    }

    private function profilePhotoRules(): array
    {
        return app(CaregiverProfilePhotoProcessor::class)->validationRules();
    }

    private function validationMessages(): array
    {
        return app(CaregiverProfilePhotoProcessor::class)->validationMessages('profile_photo');
    }

    public function render()
    {
        $onboarding = app(CaregiverOnboardingState::class)->build(auth()->user());

        return view('livewire.caregiver.onboarding-wizard', [
            'days' => ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'],
            'taskPreferencesComplete' => $this->taskPreferencesAreComplete(),
            'insuranceComplete' => $this->insuranceIsComplete(),
            'onboarding' => $onboarding,
        ]);
    }
}
