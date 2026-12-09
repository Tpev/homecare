<?php

namespace App\Livewire\Auth;

use App\Models\CaregiverProfile;
use App\Models\User;
use App\Services\Caregiver\CaregiverBackgroundService;
use App\Services\Caregiver\CaregiverOnboardingEmailService;
use App\Support\CaregiverDemographics;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.guest')]
class CaregiverRegister extends Component
{
    public string $name = '';

    public string $email = '';

    public string $phone = '';

    public string $city = '';

    public string $state = '';

    public string $password = '';

    public string $password_confirmation = '';

    public bool $accept_terms = false;

    public bool $sms_opt_in = false;

    public bool $accept_independent_contractor = false;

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

    public function register(): void
    {
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'phone' => ['nullable', 'string', 'max:30'],
            'city' => ['required', 'string', 'max:120'],
            'state' => ['required', Rule::in(array_keys($this->usStates))],
            'password' => ['required', 'string', 'confirmed', Rules\Password::defaults()],
            'accept_terms' => ['accepted'],
            'accept_independent_contractor' => ['accepted'],
            'sms_opt_in' => ['boolean'],
        ]);

        $validated['phone'] = filled($validated['phone'] ?? null) ? trim($validated['phone']) : null;
        $validated['sms_opt_in'] = $validated['sms_opt_in'] && filled($validated['phone']);
        $validated['sms_opted_in_at'] = $validated['sms_opt_in'] ? now() : null;
        $validated['sms_opt_in_phone'] = $validated['sms_opt_in'] ? $validated['phone'] : null;
        $validated['role'] = 'caregiver';
        $validated['state'] = strtoupper($validated['state']);
        $validated['password'] = Hash::make($validated['password']);

        unset($validated['accept_terms'], $validated['accept_independent_contractor']);

        event(new Registered($user = User::create($validated)));

        CaregiverProfile::firstOrCreate(
            ['user_id' => $user->id],
            [
                'status' => 'draft',
                'care_background_schema_version' => CaregiverBackgroundService::SCHEMA_VERSION,
                'demographics_schema_version' => CaregiverDemographics::SCHEMA_VERSION,
            ]
        );
        app(CaregiverOnboardingEmailService::class)->sendWelcome($user);

        Auth::login($user);

        $this->redirect(route('dashboard', absolute: false), navigate: true);
    }

    public function render()
    {
        return view('livewire.auth.caregiver-register');
    }
}
