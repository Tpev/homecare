<div class="hpr" data-testid="homepage-care-request" x-cloak x-data="{ showPassword: false,
    initDay(day) {
        if (!this.$wire.form.day_schedule[day]) {
            this.$wire.form.day_schedule = { ...this.$wire.form.day_schedule,
                [day]: { start_time: this.$wire.form.start_time, duration: this.$wire.form.duration, custom_hours: this.$wire.form.custom_hours } };
        }
    }
}"
     x-on:homepage-request-step.window="$nextTick(() => { $refs.stepTitle.focus({ preventScroll: true }); $el.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth', block: 'start' }); })">
    <header class="hpr-header">
        <h1>Your care request</h1>
        <span class="hpr-kind">{{ $form['request_type'] === 'recurring' ? 'Regular care' : 'One-time care' }}</span>
    </header>
    <ol class="hpr-progress" aria-label="Care request progress">
        @foreach($steps as $index => $label)
            <li @if($step === $index + 1) aria-current="step" @endif class="{{ $step > $index + 1 ? 'is-complete' : '' }}">
                <span class="hpr-step-number" aria-hidden="true">{{ $step > $index + 1 ? '✓' : $index + 1 }}</span>
                <span>{{ $label }}</span>
            </li>
        @endforeach
    </ol>
    <div class="hpr-layout">
        <form wire:submit="{{ $step === 4 ? 'submit' : 'nextStep' }}" class="hpr-form" novalidate>
            <div class="hpr-form-body" wire:key="homepage-request-step-{{ $step }}">
                <h2 x-ref="stepTitle" tabindex="-1" class="hpr-step-title">{{ match($step) { 1 => 'What would you like help with?', 2 => 'When would you like care?', 3 => 'Who will we be helping?', 4 => 'Review & post your request' } }}</h2>
                @if($errors->any())
                    <div class="hpr-error-summary" role="alert" tabindex="-1" x-init="$nextTick(() => $el.focus())">
                        <strong>A quick check before you continue</strong><p>{{ $errors->first() }}</p>
                        @error('draft')<a href="{{ route('landing.request-care') }}">Reload saved request</a>@enderror
                    </div>
                @endif
                @if($step === 1)
                    <fieldset><legend>Choose all that would help</legend>
                        <div class="hpr-task-grid">
                            @forelse($tasks as $task)
                                <label class="hpr-choice"><input type="checkbox" wire:model="form.tasks" value="{{ $task->id }}"><span>{{ $task->name }}</span></label>
                            @empty
                                <p>Online requests are temporarily unavailable. Please contact the LoLo team for help.</p>
                            @endforelse
                        </div>
                        @error('form.tasks')<p class="hpr-error">{{ $message }}</p>@enderror
                    </fieldset>
                    <div class="hpr-grid hpr-lower-fields">
                        <fieldset><legend>Who is care for?</legend><div class="hpr-toggle">
                            <label><input type="radio" wire:model="form.care_for" value="self"><span>Myself</span></label>
                            <label><input type="radio" wire:model="form.care_for" value="other"><span>A loved one</span></label>
                        </div>@error('form.care_for')<p class="hpr-error">{{ $message }}</p>@enderror</fieldset>
                        <x-homepage-request-input label="ZIP code where care is needed" model="form.zip" inputmode="numeric" autocomplete="postal-code" maxlength="5" placeholder="e.g. 27601" />
                    </div>
                @elseif($step === 2)
                    <fieldset><legend>How often?</legend><div class="hpr-toggle">
                        <label><input type="radio" wire:model.live="form.request_type" value="one_time"><span>One visit</span></label>
                        <label><input type="radio" wire:model.live="form.request_type" value="recurring"><span>Every week</span></label>
                    </div></fieldset>
                    <p class="hpr-hint">Times are local to the care request ({{ config('app.timezone') === 'America/New_York' ? 'Eastern Time' : str_replace('_', ' ', config('app.timezone')) }}).</p>
                    @if($form['request_type'] === 'recurring')
                        <fieldset class="hpr-lower-fields"><legend>Which days each week?</legend><div class="hpr-weekdays">
                            @foreach([1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 0 => 'Sun'] as $day => $label)
                                <label><input type="checkbox" wire:model.live="form.days" value="{{ $day }}" x-on:change="if ($event.target.checked && $wire.form.different_hours) initDay({{ $day }})"><span>{{ $label }}</span></label>
                            @endforeach
                        </div>@error('form.days')<p class="hpr-error">{{ $message }}</p>@enderror</fieldset>
                    @endif
                    <div class="hpr-grid hpr-lower-fields">
                        <x-homepage-request-input :label="$form['request_type'] === 'recurring' ? 'Starting on or after' : 'Visit date'" model="form.start_date" type="date" :min="now()->toDateString()" />
                        @if($form['request_type'] === 'recurring')
                            <x-homepage-request-input label="Last date (optional)" model="form.end_date" type="date" :min="now()->toDateString()" hint="Leave blank for ongoing care." />
                        @endif
                    </div>
                    @if(!$form['different_hours'] || $form['request_type'] === 'one_time')
                        <div class="hpr-grid hpr-lower-fields">
                            <x-homepage-request-input label="Start time" model="form.start_time" type="time" step="900" />
                            <x-homepage-request-duration model="form.duration" custom-model="form.custom_hours" :recurring="$form['request_type'] === 'recurring'" />
                        </div>
                    @endif
                    @if($form['request_type'] === 'recurring')
                        <label class="hpr-checkbox hpr-lower-fields"><input type="checkbox" wire:model.live="form.different_hours" x-on:change="if ($event.target.checked) $wire.form.days.forEach(day => initDay(day))"><span>Use different hours on different days</span></label>
                        @if($form['different_hours'])
                            <div class="hpr-day-schedules">
                                @foreach([1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 0 => 'Sunday'] as $day => $label)
                                    @if(in_array($day, $form['days']))
                                        <div class="hpr-day-row" wire:key="homepage-day-{{ $day }}"><strong>{{ $label }}</strong>
                                            <x-homepage-request-input :label="$label.' start time'" :model="'form.day_schedule.'.$day.'.start_time'" type="time" step="900" />
                                            <x-homepage-request-duration :model="'form.day_schedule.'.$day.'.duration'" :custom-model="'form.day_schedule.'.$day.'.custom_hours'"
                                                :label="$label.' visit length'" :custom-label="$label.' total hours'" :recurring="true" />
                                        </div>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                    @endif
                @elseif($step === 3)
                    @if($form['care_for'] === 'other')
                        <div class="hpr-grid">
                            <x-homepage-request-input label="Care recipient’s name" model="form.recipient_name" autocomplete="off" maxlength="100" />
                            <div class="hpr-field"><label for="hpr-relationship">They are my…</label><select id="hpr-relationship" wire:model="form.relationship"><option value="">Choose relationship</option>@foreach($relationships as $relationship)<option>{{ $relationship }}</option>@endforeach</select>@error('form.relationship')<p class="hpr-error">{{ $message }}</p>@enderror</div>
                        </div>
                    @else
                        <p class="hpr-hint">Care is for you. We’ll use the name on your account.</p>
                    @endif
                    <fieldset class="hpr-lower-fields"><legend>Where will the visit take place?</legend>
                        <x-homepage-request-input label="Street address" model="form.address_line1" autocomplete="address-line1" maxlength="200" />
                        <div class="hpr-grid hpr-lower-fields">
                            <x-homepage-request-input label="Apartment or suite (optional)" model="form.address_line2" autocomplete="address-line2" maxlength="100" />
                            <x-homepage-request-input label="City" model="form.city" autocomplete="address-level2" maxlength="100" />
                        </div>
                        <div class="hpr-grid hpr-lower-fields">
                            <x-homepage-request-input label="State" model="form.state" autocomplete="address-level1" maxlength="2" hint="Two-letter abbreviation, e.g. NC." />
                            <x-homepage-request-input label="ZIP code" model="form.zip" autocomplete="postal-code" inputmode="numeric" maxlength="5" />
                        </div>
                    </fieldset>
                    <div class="hpr-field hpr-lower-fields"><label for="hpr-notes">Anything that would help a caregiver prepare? <span class="hpr-optional">(optional)</span></label>
                        <textarea id="hpr-notes" wire:model="form.notes" rows="3" maxlength="2000" placeholder="For example: a friendly morning visit, help with breakfast and a short walk."></textarea>
                        <p class="hpr-hint">Caregivers reviewing your request can see these notes.</p>
                    </div>
                @else
                <dl class="hpr-review">
                    <div><dt>Support <button type="button" wire:click="goToStep(1)" aria-label="Edit care needs">Edit</button></dt><dd>{{ $tasks->whereIn('id', $form['tasks'])->pluck('name')->implode(', ') }}</dd></div>
                    <div><dt>When <button type="button" wire:click="goToStep(2)" aria-label="Edit schedule">Edit</button></dt>
                        <dd>@if($summary){{ $form['request_type'] === 'recurring' ? 'Weekly, starting ' : '' }}{{ $summary['date'] }}<br>{{ $summary['when'] }}@if($summary['end'])<br>Through {{ $summary['end'] }}@endif
                            @else Please review your schedule. @endif</dd></div>
                    <div><dt>For <button type="button" wire:click="goToStep(3)" aria-label="Edit care details">Edit</button></dt><dd>{{ $form['care_for'] === 'self' ? 'You' : $form['recipient_name'] }}<br>{{ $form['address_line1'] }}@if($form['address_line2']), {{ $form['address_line2'] }}@endif<br>{{ $form['city'] }}, {{ $form['state'] }} {{ $form['zip'] }}</dd></div>
                    @if($form['notes'])<div><dt>Visit notes</dt><dd class="hpr-review-notes">{{ $form['notes'] }}</dd></div>@endif
                </dl>
                    @if(auth()->check())
                        @if(auth()->user()->role === 'family' && ! auth()->user()->access_revoked_at)
                            <div class="hpr-signed-in"><span aria-hidden="true">✓</span><div><strong>Signed in as {{ auth()->user()->name }}</strong><p>{{ auth()->user()->email }}</p></div></div>
                            <p class="hpr-intro">Review the details, then post your request to find caregivers for your family.</p>
                        @else
                            <p class="hpr-intro">You’re signed in with an account that cannot post family care requests.</p>
                            <button type="button" wire:click="switchAccount" class="hpr-secondary">Use a family account</button>
                        @endif
                    @else
                        <p class="hpr-intro">Create your account to post this request.</p>
                        <div class="hpr-auth-tabs" aria-label="Account options">
                            <button type="button" wire:click="setAuthMode('create')" aria-pressed="{{ $authMode === 'create' ? 'true' : 'false' }}">Create account</button>
                            <button type="button" wire:click="setAuthMode('login')" aria-pressed="{{ $authMode === 'login' ? 'true' : 'false' }}">Sign in</button>
                        </div>
                        <div class="hpr-account-fields">
                            @if($authMode === 'create')<x-homepage-request-input label="Your full name" model="name" autocomplete="name" maxlength="255" />@endif
                            <x-homepage-request-input label="Email address" model="email" type="email" autocomplete="email" maxlength="255" />
                            <div class="hpr-field"><label for="hpr-password">{{ $authMode === 'create' ? 'Create a password' : 'Password' }}</label>
                                <div class="hpr-password"><input id="hpr-password" :type="showPassword ? 'text' : 'password'" type="password" wire:model="password" autocomplete="{{ $authMode === 'create' ? 'new-password' : 'current-password' }}" maxlength="255"><button type="button" x-on:click="showPassword = !showPassword" :aria-label="showPassword ? 'Hide password' : 'Show password'" x-text="showPassword ? 'Hide' : 'Show'">Show</button></div>
                                @if($authMode === 'create')<p class="hpr-hint">Use at least 8 characters.</p>@endif
                                @error('password')<p class="hpr-error">{{ $message }}</p>@enderror
                            </div>
                            @if($authMode === 'create')
                                <x-homepage-request-input label="Phone number" model="phone" type="tel" autocomplete="tel" required aria-required="true" hint="For help coordinating this request." maxlength="30" />
                                <label class="hpr-checkbox"><input type="checkbox" wire:model="accept_terms"><span>I agree to the <a href="{{ route('legal.show', ['slug' => 'platform-terms-of-service']) }}" target="_blank" rel="noopener">Terms of Service</a>, <a href="{{ route('legal.show', ['slug' => 'client-and-family-terms']) }}" target="_blank" rel="noopener">Client & Family Terms</a>, and <a href="{{ route('legal.show', ['slug' => 'privacy-policy']) }}" target="_blank" rel="noopener">Privacy Policy</a>.</span></label>
                                <label class="hpr-checkbox"><input type="checkbox" wire:model="sms_opt_in"><span>Text me updates about my care request (optional). Message and data rates may apply. Reply STOP to opt out.</span></label>
                            @else
                                <a class="hpr-forgot" href="{{ route('password.request') }}" target="_blank" rel="noopener">Forgot password? Open password reset</a>
                            @endif
                        </div>
                    @endif
                @endif
            </div>
            <footer class="hpr-footer">
                @if($step > 1)<button type="button" wire:click="goToStep({{ $step - 1 }})" wire:loading.attr="disabled" class="hpr-back">← Back</button>@endif
                @if($step < 4 || !auth()->check() || (auth()->user()->role === 'family' && !auth()->user()->access_revoked_at))
                    <button class="hpr-primary" type="submit" wire:loading.attr="disabled" wire:target="nextStep,submit" @disabled($tasks->isEmpty())>
                        <span wire:loading.remove wire:target="nextStep,submit">{{ $step < 4 ? match($step) { 1 => 'Continue to schedule', 2 => 'Continue to care details', 3 => 'Review & finish' } : (auth()->check() ? 'Post care request' : ($authMode === 'create' ? 'Create account & post request' : 'Sign in & post request')) }} <span aria-hidden="true">→</span></span>
                        <span wire:loading wire:target="nextStep,submit">{{ $step < 4 ? 'Saving…' : 'Posting your request…' }}</span>
                    </button>
                @endif
            </footer>
        </form>
    </div>
</div>
