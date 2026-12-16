<form id="report-access" class="card" method="post" action="{{ route('home-care-assessment.contact') }}" hidden>
    <p class="complete"><svg aria-hidden="true"><use href="#i-check"/></svg>Assessment complete</p>
    <h2 tabindex="-1" aria-describedby="preview">Your report is ready</h2>
    <div id="preview"></div>
    <p class="access-lede">Enter your details to see your weekly care estimate and a plan you can download.</p>
    <div class="access-fields">
        <label>Your first name
            <input name="name" autocomplete="given-name" maxlength="100" placeholder="First name" required>
        </label>
        <label>ZIP code for care
            <input name="zip" type="text" inputmode="numeric" pattern="[0-9]{5}" maxlength="5" autocomplete="postal-code"
                   placeholder="e.g. 27601" title="Five-digit ZIP code where care is needed" required>
        </label>
        <label>Contact email
            <input name="email" type="email" autocomplete="email" maxlength="254" placeholder="you@example.com" required>
        </label>
    </div>
    <label class="follow-up">
        <input type="checkbox" name="consent_to_contact">
        <span>I’d like LoLo to email me about care options in this area.</span>
    </label>
    <p class="error" role="alert"></p>
    <div class="controls">
        <button class="link" id="access-back" type="button"><svg class="left" aria-hidden="true"><use href="#i-arrow"/></svg>Back</button>
        <button type="submit" class="primary"><span>View full report</span><svg aria-hidden="true"><use href="#i-arrow"/></svg></button>
    </div>
    <p class="access-privacy"><svg aria-hidden="true"><use href="#i-lock"/></svg><span>LoLo saves your contact details separately from your answers. You can choose to email yourself a PDF on the next screen. <a href="{{ route('legal.show', 'privacy-policy') }}" target="_blank" rel="noopener">Privacy policy</a></span></p>
</form>
