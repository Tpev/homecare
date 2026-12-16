<div class="report-top">
    <p class="eyebrow"><span></span>Home care report for {{ $report['person'] }}</p>
    <time datetime="{{ now()->toDateString() }}">{{ now()->format('M j, Y') }}</time>
    <button type="button" class="link" id="edit"><svg class="left" aria-hidden="true"><use href="#i-arrow"/></svg>Edit answers</button>
    <a class="link jump-save" href="#save-report"><svg aria-hidden="true"><use href="#i-mail"/></svg>Email or download</a>
</div>
<div class="report-intro">
    @include('marketing.assessment.summary', ['isResult' => true])
    <img class="illustration" src="{{ asset('images/marketing/assessment/together-640.webp') }}" width="640" height="320" alt="">
</div>
@include('marketing.assessment.overview')
<div class="report-grid">
    <div class="report-content card">
        @include('marketing.assessment.details')
    </div>
    <aside>
        <div class="card save" id="save-report" tabindex="-1">
            <svg class="envelope" aria-hidden="true"><use href="#i-mail"/></svg>
            <h2>Keep your report</h2>
            <p>Get a PDF with the full assessment, your weekly plan and the reasoning behind your results.</p>
            <form id="email-report" method="post" action="{{ route('home-care-assessment.email') }}">
                <label for="email">Your email address</label>
                <input id="email" name="email" placeholder="you@example.com" type="email" autocomplete="email" maxlength="254" required>
                <button class="primary" type="submit"><span>Email my report</span><svg aria-hidden="true"><use href="#i-arrow"/></svg></button>
                <small>Use a private inbox you control. This sends one email and doesn’t sign you up for marketing.</small>
                <p class="error" role="alert"></p>
            </form>
            <p id="sent" role="status" hidden><svg aria-hidden="true"><use href="#i-check"/></svg>Your report was sent. Check your inbox and spam folder.</p>
            <button type="button" class="link" data-download="{{ route('home-care-assessment.download') }}">
                <svg aria-hidden="true"><use href="#i-download"/></svg><span>Download PDF</span>
            </button>
            <p class="error" role="alert" id="download-error"></p>
        </div>
        <div class="contact">
            <details class="estimate" @if($report['hours']['low'] > 0) open @endif>
                <summary>Estimate weekly cost<svg class="chevron" aria-hidden="true"><use href="#i-chevron"/></svg></summary>
                @if($report['hours']['low'] > 0 && ! $report['hours']['shortVisits'])
                    @php
                        $lowCost = $report['hours']['low'] * ($careCents + $feeCents) / 100;
                        $highCost = $report['hours']['high'] * ($careCents + $feeCents) / 100;
                    @endphp
                    <p class="cost-range">If all {{ $report['hours']['display'] }} were booked at LoLo’s standard rate, the estimate would be <strong>${{ number_format($lowCost, 2) }}–${{ number_format($highCost, 2) }} per week.</strong></p>
                @elseif($report['hours']['shortVisits'] ?? false)
                    <p class="cost-range">A short check-in may fit a call or neighbor visit. LoLo bookings start at one hour per visit.</p>
                @endif
                <label for="hours">Hours of care per week</label>
                <div>
                    <input type="number" id="hours" placeholder="Hours" min="1" max="168" step="0.5" inputmode="decimal" data-cents="{{ $careCents + $feeCents }}">
                    <output for="hours" aria-live="polite"></output>
                </div>
                <small>LoLo’s standard hourly rate includes ${{ number_format($careCents / 100, 2) }} for care and ${{ number_format($feeCents / 100, 2) }} for processing. Your booking total may vary.</small>
            </details>
            <h2>Talk it through</h2>
            <p>Looking for help around Raleigh, Durham or Chapel Hill? Talk with LoLo about the support you have in mind.</p>
            <a class="link" href="{{ route('landing.get-care') }}" target="_blank" rel="noopener noreferrer">Request a call<svg aria-hidden="true"><use href="#i-arrow"/></svg></a>
        </div>
    </aside>
</div>
<div class="restart">
    <button type="button" class="link" id="restart">Start a new assessment</button>
</div>
