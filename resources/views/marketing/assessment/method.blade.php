@php($sources = \App\Services\HomeCareActivities::SOURCES)
<details class="method">
    <summary><svg aria-hidden="true"><use href="#i-help"/></svg>How the score and hours work<svg class="chevron" aria-hidden="true"><use href="#i-chevron"/></svg></summary>
    <div>
        <h3>How much assistance is involved?</h3>
        <p>LoLo counts 12 activities, including help already in place. Each activity scores 0 for independence, 1 for some help or 2 for extensive help. An unsure answer adds 0–2 possible points. A fall or a concern about being alone can change the recommendation even with a low score.</p>
        <h3>How much extra time might help?</h3>
        <p>We multiply uncovered visits per week by the time range for one visit. We count tasks done together once. We never assume a relative can help just because they live nearby. If timing or safety is unclear, the report suggests a review.</p>
        <h3>How do professionals assess independence?</h3>
        <p>Professionals look at basic self-care, such as bathing and dressing (<a href="{{ $sources['katz'] }}" target="_blank" rel="noreferrer">Katz ADL</a>), and more complex tasks like shopping and managing medicines (<a href="{{ $sources['lawton'] }}" target="_blank" rel="noreferrer">Lawton IADL</a>). Our questions also draw on <a href="{{ $sources['cms'] }}" target="_blank" rel="noreferrer">CMS guidance on personal goals</a> and how <a href="{{ $sources['nc'] }}" target="_blank" rel="noreferrer">NC Medicaid considers unmet needs</a>.</p>
        <p>A professional can observe tasks and check safety in person. LoLo’s own score and visit estimates haven’t been clinically validated and can’t determine medical needs or eligibility for benefits.</p>
    </div>
</details>
