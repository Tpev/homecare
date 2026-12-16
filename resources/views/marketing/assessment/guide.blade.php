<section class="assessment-guide" aria-labelledby="guide-title">
    <div class="guide-copy">
        <p class="eyebrow"><span></span>Planning for care</p>
        <h2 id="guide-title">How do I know if my parent needs home care?</h2>
        <p>Look for a gap between what your parent wants to do and what they can manage with the help they have. Maybe getting dressed is easy, but groceries run out before the next family visit.</p>
        <p>Ask your parent, “What would make your week easier?” Then compare the answer with who can reliably help and when.</p>
        <div class="weekly-example" id="weekly-hours">
            <h3><svg aria-hidden="true"><use href="#i-clock"/></svg>Example of a weekly care estimate</h3>
            <p>If two or three visits are still needed each week and each takes two to three hours, plan for <strong>4–9 extra hours per week</strong>. A grocery trip and meal prep on the same visit count together.</p>
        </div>
    </div>
    <section id="faq" aria-labelledby="faq-title">
        <h2 id="faq-title">Home care assessment FAQs</h2>
        @foreach($faqs as $faq)
            <details @if($loop->first) open @endif>
                <summary>{{ $faq['question'] }}<svg class="chevron" aria-hidden="true"><use href="#i-chevron"/></svg></summary>
                <p>{{ $faq['answer'] }}</p>
            </details>
        @endforeach
    </section>
    <div class="guide-notes">
        <div>
            <h3>What informed the assessment?</h3>
            <p>LoLo drew on the <a href="{{ $sources['katz'] }}">Katz Index of Activities of Daily Living</a> and the <a href="{{ $sources['lawton'] }}">Lawton Instrumental Activities of Daily Living Scale</a>, along with guidance on <a href="{{ $sources['cms'] }}">personal goals from CMS</a> and <a href="{{ $sources['nc'] }}">unmet needs from NC Medicaid</a>. LoLo developed its own scoring and visit estimates.</p>
        </div>
        <div>
            <h3>Looking for help in North Carolina?</h3>
            <p>LoLo connects families with independent caregivers around Raleigh, Durham and Chapel Hill. Explore <a href="{{ route('seo.page', ['seoSlug' => 'raleigh-home-care']) }}">non-medical home care in Raleigh</a> and <a href="{{ route('seo.page', ['seoSlug' => 'home-care-cost-raleigh-nc']) }}">how much hourly care costs</a>.</p>
            <a class="link return-link" href="#title-subject">Start the free assessment<svg aria-hidden="true"><use href="#i-arrow"/></svg></a>
        </div>
    </div>
</section>
