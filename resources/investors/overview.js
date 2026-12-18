import { dollars, esc, icon } from './ui';
import { asOf, repeatShare, hours, weeklyCustomers, caregiverAccounts, costBars, comparison } from './content';

const chapters = [
    ['summary', 'Summary', 'Executive summary'],
    ['market', 'Market', 'Market sizing'],
    ['opportunity', 'Opportunity', 'Problem & opportunity'],
    ['model', 'Business model', 'Our business model'],
    ['traction', 'Traction', 'Current traction'],
    ['plan', '2027 plan', 'The 2027 plan'],
    ['vision', 'Vision', 'Our ambition'],
];

const sources = {
    industry: ['IBISWorld · U.S. home care, 2026', 'https://www.ibisworld.com/united-states/market-size/home-care-providers/1579/'],
    triangle: ['Census · Triangle metros', 'https://data.census.gov/table/ACSDT1Y2025.B01001?g=310XX00US20500,39580'],
    metros: ['Census · 2025 ACS metro data', 'https://data.census.gov/table/ACSDT1Y2025.B01001?g=310XX00US'],
    industryScope: ['IBISWorld · Industry coverage', 'https://www.ibisworld.com/united-states/industry/home-care-providers/1579/'],
    healthcare: ['Mordor Intelligence · U.S. home healthcare, 2026', 'https://www.mordorintelligence.com/industry-reports/united-states-home-healthcare-market'],
    earlier: ['2015 Census ACS', 'https://data.census.gov/table/ACSDT1Y2015.B01001?g=010XX00US'],
    table: ['2025 Census ACS', 'https://data.census.gov/table/ACSST1Y2025.S0103?g=010XX00US'],
    careStudy: ['Health Affairs · 2022 NHATS, Exhibit 1', 'https://www.healthaffairs.org/doi/10.1377/hlthaff.2024.00978'],
    providers: ['San Francisco Fed · Home care providers', 'https://www.frbsf.org/research-and-insights/publications/community-development-research-briefs/rapidly-growing-home-care-sector-and-labor-force-participation/'],
    demand: ['BLS · Employment outlook', 'https://www.bls.gov/ooh/healthcare/home-health-aides-and-personal-care-aides.htm'],
    package: ['Rhythms · Four-hour package', 'https://rhythmshomecare.com/senior-in-home-care/post-hospital-in-home-care/'],
    minimums: ['Grace Givers · Minimum hours', 'https://gracegivershomecare.com/scope-of-services-sign-up-process/'],
    wages: ['Right at Home · Weekend caregiver', 'https://www.rightathome.net/woodstock/jobs/weekend-caregivers'],
    visits: ['LoLo · Visit options', 'https://carelolo.com/faq'],
    assistance: ['Care Assistance Program', 'https://carelolo.com/care-assistance'],
    costs: ['CareScout · 2025 Cost of Care Survey', 'https://www.carescout.com/cost-of-care'],
    pricing: ['LoLo · Payment terms, sections 3 and 5', 'https://carelolo.com/legal/payment-terms-and-cancellation-policy'],
};

function source(key) {
    const [label, url] = sources[key];
    return `<a class="source" href="${url}" target="_blank" rel="noopener noreferrer">${label} ${icon('diagonal', 13)}</a>`;
}

function chapterLabel(id) {
    const index = chapters.findIndex(([key]) => key === id);
    return `<div class="chapter-label"><span>0${index + 1}</span> ${chapters[index][2]}</div>`;
}

function chapterNav(route) {
    return `<div class="chapter-nav">
        <div role="navigation" aria-label="Overview sections">${chapters.map(([id, title]) =>
            `<a href="${route}/${id}" data-jump="${id}">${title}</a>`).join('')}</div>
        <select aria-label="Jump to section" data-section-picker>${chapters.map(([id, , label]) =>
            `<option value="${id}">${label}</option>`).join('')}</select>
        <a class="round-link" href="${route}" data-jump="">Back to round ${icon('arrow', 15)}</a>
    </div>`;
}

// U.S. Census, ACS one-year estimates. Demographic context only.
const population65 = { in2015: 47_732_480, in2025: 64_775_018 };
const integer = n => n.toLocaleString('en-US');
const millions = (n, precision = 1) => (n / 1_000_000).toFixed(precision);
const compactDollars = new Intl.NumberFormat('en-US', {
    style: 'currency', currency: 'USD', notation: 'compact', maximumFractionDigits: 1,
});

const usProviderRevenue2026 = 191_600_000_000;
const price = { care: 30, fee: 1 };
const familyRate = price.care + price.fee;
const assistanceRate = 23;
const caregiverRange = '$24–$27';
const netRevenuePerHour = 6.82;
const netRevenuePercent = Math.round(netRevenuePerHour / familyRate * 100);
const weeklyCustomerTarget = 500;
const careHoursGrowth = ((hours.q4ToDate / hours.q3 - 1) * 100).toFixed(1);

// Health Affairs, Exhibit 1. Both estimates describe the same 2022 cohort.
// The national scenario below is calculated independently of the survey.
const familyHelp = 12_600_000;
const paidHelpPercent = 14.6;
const paidHelp = Math.round(familyHelp * paidHelpPercent / 100);
const weeklyHours = 5;
const annualHours = weeklyHours * 52;
const annualInvoice = familyRate * annualHours;

// 2025 ACS B01001. The Triangle comprises Raleigh-Cary and Durham-Chapel Hill.
// Apply the assumed Triangle billings per resident aged 65+ to each footprint.
// Keep full precision until display so customer rounding never changes billings.
const triangle65 = 235_319 + 119_901;
const triangleBillings = 3_000_000;
const footprints = [
    ['Triangle', triangle65],
    ['Top 50 metros', 33_119_733],
    ['Top 100 metros', 41_031_659],
    ['All 387 metros', 54_184_477],
].map(([name, population]) => {
    const billings = triangleBillings * population / triangle65;
    const hours = billings / familyRate;
    return { name, population, billings, hours, customers: billings / annualInvoice, netRevenue: hours * netRevenuePerHour };
});
const triangle = footprints[0];
const national = footprints.at(-1);

function metroComparison() {
    const rate = (1000 * triangle.customers / triangle.population).toFixed(2);
    const scalePercent = (100 * national.billings / usProviderRevenue2026).toFixed(2);
    return `<div class="metro-comparison">
        <h3>The path to $100M in annual net revenue</h3>
        <p>In the Triangle, about <strong>${integer(Math.round(triangle.customers))} weekly customers</strong> would generate ${compactDollars.format(triangle.billings)} in annual family billings. That’s ${rate} customers per 1,000 residents aged 65+. The table shows what that same rate would mean across U.S. metro areas, ranked by their 65+ population.</p>
        <table aria-label="Annual scenarios at the assumed Triangle booking rate">
            <thead><tr><th scope="col">Coverage</th><th scope="col">Residents 65+</th><th scope="col">Weekly customers</th><th scope="col">Family billings</th><th scope="col">Net revenue</th></tr></thead>
            <tbody>${footprints.map(row => `<tr>
                <th scope="row">${row.name}</th>
                <td>${integer(row.population)}</td><td>${integer(Math.round(row.customers))}</td>
                <td>${compactDollars.format(row.billings)}</td>
                <td><span style="--volume:${100 * row.netRevenue / national.netRevenue}%">${compactDollars.format(row.netRevenue)}</span></td>
            </tr>`).join('')}</tbody>
        </table>
        <p class="market-note">Serving all 387 metros would require about <strong>${integer(Math.round(national.hours / 52))} staffed hours each week</strong>.</p>
        <div class="evidence market-scale"><b>${scalePercent}%</b>
            <div><strong>${compactDollars.format(national.billings)} in annual family billings</strong> would amount to less than a quarter of one percent of the <strong>${compactDollars.format(usProviderRevenue2026)}</strong> in revenue IBISWorld projects for U.S. home care providers in 2026. That industry total includes nursing and hospice care.</div>
        </div>
    </div>`;
}

function marketSection() {
    const growth = Math.round((population65.in2025 / population65.in2015 - 1) * 100);
    const tiers = [
        ['TAM', 'Total addressable market', `${millions(familyHelp)}M`, 'Older adults receiving help',
            'U.S. adults aged 65+ who received help with daily activities from family or other unpaid caregivers in 2022.'],
        ['SAM', 'Serviceable available market', `${millions(paidHelp, 2)}M`, 'Recipients of paid help',
            `${paidHelpPercent}% of those older adults also received paid assistance alongside family care.`],
        ['SOM', 'Serviceable obtainable market', integer(Math.round(national.customers)), 'Weekly customers at scale',
            `A long-term scenario across all 387 U.S. metro areas, equivalent to ${(100 * national.customers / paidHelp).toFixed(1)}% of SAM.`],
    ];
    return `<section class="chapter market" data-chapter="market" tabindex="-1">
        ${chapterLabel('market')}
        <h2>U.S. home care revenue could reach ${compactDollars.format(usProviderRevenue2026)} in 2026.</h2>
        <p>From 2015 to 2025, the U.S. population aged 65 and older grew by <strong>${millions(population65.in2025 - population65.in2015, 0)} million people</strong>. LoLo’s opportunity is to serve families across the country who need someone they trust to help a parent with meals, errands and appointments week after week.</p>
        ${source('industry')}
        <div class="market-estimates">
            <div class="market-basis">
                <h3>Who could use LoLo?</h3>
                <span><b>${millions(population65.in2025)} million</b> U.S. residents were 65+ in 2025</span>
            </div>
            <div class="market-tiers">
                ${tiers.map(([code, title, size, label, description]) => `<div class="market-tier">
                    <h4><b>${code}</b> ${title}</h4>
                    <strong>${size}</strong>
                    <div>${label}</div>
                    <small>${description}</small>
                </div>`).join('')}
            </div>
            <div class="market-target">
                <div><h4>National scenario · Annual figures</h4>
                    <span>${weeklyHours} hours a week × 52 weeks × ${dollars(familyRate)}/hour</span></div>
                <div><b>${compactDollars.format(national.billings)}</b>
                    <span>Family billings</span></div>
                <div><b>${compactDollars.format(national.netRevenue)}</b>
                    <span>Net revenue at ${dollars(netRevenuePerHour)}/hour (${netRevenuePercent}%)</span></div>
            </div>
        </div>
        ${metroComparison()}
        <details class="method">
            <summary>Sources &amp; assumptions ${icon('down')}</summary>
            <div>
                <div><h3>U.S. industry revenue</h3>
                    <p>IBISWorld projects 3.9% revenue growth in 2026 for U.S. home care providers, bringing the industry to ${compactDollars.format(usProviderRevenue2026)}. That represents 6.7% compound annual growth from 2021 to 2026. The estimate spans nursing, hospice and personal assistance.</p>
                    ${source('industryScope')}
                    <p>Mordor Intelligence’s $131.36 billion U.S. home healthcare estimate for 2026 also counts equipment and software. The two reports measure different markets.</p>
                    ${source('healthcare')}
                    <p>The U.S. population aged 65+ grew ${growth}% from ${integer(population65.in2015)} in 2015 to ${integer(population65.in2025)} in 2025.</p>
                    <div class="source-list">${source('earlier')} ${source('table')}</div>
                </div>
                <div><h3>From care recipients to customers</h3>
                    <p>In the 2022 National Health and Aging Trends Study, ${millions(familyHelp)} million adults aged 65+ received family or unpaid help in the previous month. Of these, ${paidHelpPercent}% also used paid help. The survey includes residential care and does not isolate private-pay families, so our reachable market may be smaller.</p>
                    ${source('careStudy')}
                    <p>We use the Raleigh-Cary and Durham-Chapel Hill metros for the Triangle (${integer(triangle65)} residents aged 65+). The 2025 Census survey counts ${integer(national.population)} residents aged 65+ across 387 U.S. metros. We scale the assumed Triangle billings by those population ratios, rounding only for display.</p>
                    <div class="source-list">${source('triangle')} ${source('metros')}</div>
                    <p>The Triangle’s ${compactDollars.format(triangleBillings)} in annual billings is a planning estimate. At ${weeklyHours} hours per week and ${dollars(familyRate)} per hour, a family would pay ${dollars(annualInvoice)} annually. The model uses ${dollars(netRevenuePerHour)} in LoLo net revenue per hour and assumes the same demand, pricing and caregiver availability across markets.</p>
                    ${source('pricing')}
                </div>
            </div>
        </details>
    </section>`;
}

function opportunitySection() {
    const agencyRate = 45;
    const minimumHours = 4;
    return `<section class="chapter opportunity" data-chapter="opportunity" tabindex="-1">
        <div>${chapterLabel('opportunity')}
            <h2>One platform for a fragmented home care market.</h2>
            <p>Demand for home care is rising. A San Francisco Fed study found that <strong>63% of home care locations had fewer than 20 employees</strong>. In our view, most small operators still coordinate visits by hand and lack a clear sales funnel to track which leads turn into recurring care.</p>
            <p><span class="kicker">LoLo’s assumptions about local competitors</span>
                Most agencies require a four-hour minimum and a recurring schedule. At ${dollars(agencyRate)} an hour, that’s <strong>${dollars(agencyRate * minimumHours)} for a visit</strong> even if a parent only needs help making dinner. Meanwhile, most caregiver jobs start at just <strong>$11 an hour</strong>.</p>
        </div>
        <div>
            <h3>How LoLo makes short visits work</h3>
            <p>Our team brings experience in operations and software to home care. We automate recurring schedules, visit reminders and payments to keep overhead low, charge families less and pay caregivers more. The same technology lets one team coordinate visits across cities as we grow. Families can book once or every week, with <strong>no monthly commitment</strong>.</p>
            <p>We’re already seeing families come to LoLo after other agencies turn them away for needing too few hours. They start with an hour here and there for a ride to a doctor’s appointment or help with errands. As a parent grows older and needs more care, <strong>the family already knows and trusts us</strong>. Often, they simply book more hours with LoLo without looking elsewhere.</p>
            <dl class="visit-rates" aria-label="LoLo visit terms and typical caregiver earnings">
                <div><dt>Minimum visit</dt><dd>1 hour</dd></div>
                <div><dt>Family pays</dt><dd>${dollars(familyRate)}/hr</dd></div>
                <div><dt>Typical caregiver pay</dt><dd>${caregiverRange}/hr</dd></div>
            </dl>
            <small>LoLo today · Independent caregiver earnings are before processing fees.</small>
        </div>
        <div class="care-by-text">
            <div>
                <h3>For many older adults, the best app is <em>no app.</em></h3>
                <p>Caregivers use the LoLo app to find nearby requests, apply and manage visits. Older adults can <strong>text LoLo</strong> to ask questions, request care and review the profiles of caregivers who apply.</p>
                <p>Our hybrid platform connects those text conversations to the caregiver app. LoLo automates routine messages and updates so our team can support more families without coordinating every visit by hand.</p>
            </div>
            <figure class="text-example">
                <figcaption class="kicker">${icon('chat', 16)} Example text conversation</figcaption>
                <p>Can someone take me to my appointment on Friday at 10?</p>
                <p><b>LoLo</b>Two caregivers have applied for Friday. Would you like to see their profiles?</p>
                <p>Yes, please.</p>
            </figure>
            <div class="visit-safeguards">
                <div>
                    <h4>${icon('shield', 19)} Caregiver screening</h4>
                    <p>LoLo combines bank-grade identity verification with automated background checks. Caregivers verify their identity with a photo ID and a selfie.</p>
                </div>
                <div>
                    <h4>${icon('pin', 19)} Secure billing</h4>
                    <p>Caregivers use GPS to clock in and out securely. LoLo records the exact time and location of both events so we can verify the hours billed to families.</p>
                </div>
                <div>
                    <h4>${icon('users', 19)} Two-way ratings</h4>
                    <p>After each visit, families and caregivers can rate each other. Their feedback helps us curate the caregiver network and improve future matches.</p>
                </div>
            </div>
        </div>
        <details class="method">
            <summary>Sources &amp; rate comparisons ${icon('down')}</summary>
            <div>
                <div><h3>Demand and provider size</h3>
                    <p>The Bureau of Labor Statistics projects 18% employment growth for home health and personal care aides from 2025 to 2035. The provider size figures come from the San Francisco Fed’s 2022 study of U.S. home care.</p>
                    <div class="source-list">${source('demand')} ${source('providers')}</div>
                    <h3>LoLo’s current terms</h3>
                    <p>Families can request a one-hour visit, subject to availability. The standard ${dollars(familyRate)} includes the processing fee. LoLo reports typical gross earnings of ${caregiverRange} per hour for independent caregivers. We model ${dollars(netRevenuePerHour)} in net revenue per hour at scale.</p>
                    <div class="source-list">${source('visits')} ${source('pricing')}</div>
                </div>
                <div><h3>Agency examples</h3>
                    <p>Rates and minimums vary by provider and service. Rhythms lists a four-hour post-hospital care package at ${dollars(agencyRate * minimumHours)} plus mileage. Grace Givers requires at least four hours per visit and eight hours per week for ongoing care.</p>
                    <div class="source-list">${source('package')} ${source('minimums')}</div>
                    <p>Right at Home in Woodstock, Georgia, advertises $11–$15 per hour plus paid time off for weekend caregivers. Employee benefits and expenses differ from those of independent caregivers on LoLo.</p>
                    ${source('wages')}
                </div>
            </div>
        </details>
    </section>`;
}

function businessSection() {
    return `<section class="chapter business" data-chapter="model" tabindex="-1">
        <div>${chapterLabel('model')}
            <h2>How LoLo earns money on each hour of care.</h2>
            <p>Families pay by the hour. LoLo handles scheduling and payments and earns a fee on every completed visit.</p>
            <p>At our standard family rate of ${dollars(familyRate)} per hour, we model <strong>${dollars(netRevenuePerHour)} in net revenue per hour</strong> for LoLo. That’s ${netRevenuePercent}% of family billings.</p>
            <p>We’re also developing partnerships that could generate revenue beyond our hourly fees.</p>
            <p>For context, CareScout reported a $35 national median hourly rate for non-medical caregivers in 2025. Local prices and services vary.</p>
            <div class="source-list">${source('pricing')} ${source('costs')}</div>
        </div>
        <div class="panel economics">
            <div class="kicker">One hour of care · At scale</div>
            <div class="spread"><h3>Family pays</h3><b>${dollars(familyRate)}</b></div>
            <p>${dollars(price.care)} for care + ${dollars(price.fee)} processing fee</p>
            <div class="split" aria-hidden="true"><div style="width:${netRevenuePercent}%"></div></div>
            <dl><div><dt>LoLo net revenue</dt><dd>${dollars(netRevenuePerHour)}</dd></div>
            <div><dt>Share of family billings</dt><dd>${netRevenuePercent}%</dd></div></dl>
            <small>A family booking ${weeklyHours} hours a week would pay ${dollars(weeklyHours * familyRate)}. At ${netRevenuePercent}%, LoLo would earn $${(weeklyHours * netRevenuePerHour).toFixed(2)} in weekly net revenue.</small>
        </div>
        <aside class="community-care">
            <div>
                <div class="kicker">Community impact</div>
                <h3>Making home care more affordable for our neighbors.</h3>
                <p>We reduce our own fee and work with local caregivers to help families facing financial hardship. Through our ${source('assistance')}, approved applicants in Raleigh, Durham and Chapel Hill pay <strong>${dollars(assistanceRate)} an hour</strong> for non-medical home care.</p>
            </div>
            <div class="community-savings">
                <strong>${dollars((familyRate - assistanceRate) * weeklyHours)}</strong>
                <p>saved on ${weeklyHours} hours of care compared with our standard ${dollars(familyRate)} hourly rate.</p>
            </div>
        </aside>
    </section>`;
}

const reviews = [
    {
        author: 'Chris Hooks', platform: 'Google Maps',
        url: 'https://www.google.com/maps/contrib/115437929493764515225/reviews?hl=fr-FR',
        quote: 'It made a challenging day a little easier for everyone.',
    },
    {
        author: 'Phil Collins', platform: 'Google Maps',
        url: 'https://www.google.com/maps/contrib/116146175588117369374/reviews?hl=fr-FR',
        quote: 'The PCA won her over & earned her trust right away.',
    },
    {
        author: 'Margaleine Tondo', platform: 'Trustpilot',
        url: 'https://www.trustpilot.com/reviews/6aba5d897c86dc62d63e1065',
        quote: 'LOLO is honest , LOLO Is Respectful and LOLO is here to stay.',
    },
];

function tractionSection(round, preview) {
    const volume = [
        { label: 'Q3 2026 · Full quarter', value: hours.q3, text: `${hours.q3} hours` },
        { label: 'Q4 2026 · Through mid-December', value: hours.q4ToDate, text: `${hours.q4ToDate} hours` },
    ];
    const metricLink = (index, label) => preview ? label :
        `<a href="#traction/${round.id}/${index}">${label} ${icon('arrow', 15)}</a>`;

    return `<section class="chapter progress-story" data-chapter="traction" tabindex="-1">
        <div class="spread progress-heading">
            ${chapterLabel('traction')}
            ${preview ? '' : `<a class="text-link" href="#traction/${round.id}">View traction ${icon('arrow', 16)}</a>`}
        </div>
        <div class="care-growth">
            <h2><strong>${careHoursGrowth}%</strong> growth in care hours with Q4 still underway.</h2>
            <div class="volume-chart">
                <h3>${metricLink(1, 'Care hours delivered')}</h3>
                ${comparison(volume)}
            </div>
        </div>
        <div class="progress-breakdown">
            <div>
                <h3>${metricLink(2, 'Cost Per Lead')}</h3>
                ${comparison(costBars)}
            </div>
            <div>
                <h3>${metricLink(3, 'New customers')}</h3>
                <strong>${weeklyCustomers} <span>per week</span></strong>
                <p>On average across all channels by mid-December.</p>
            </div>
            <div>
                <h3>${metricLink(0, 'Repeat or recurring care')}</h3>
                <strong>${repeatShare}%</strong>
                <p>of our customers have received multiple visits or arranged recurring care.</p>
            </div>
            <div>
                <h3>Caregiver accounts</h3>
                <strong>${caregiverAccounts}</strong>
                <p>caregivers have created an account on LoLo Care.</p>
            </div>
        </div>
        <small>Source · LoLo operating update, ${asOf}.</small>
        <div class="partner-update">
            <svg viewBox="0 0 40 48" width="36" height="44" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="6">
                <path d="M7 44 26 19Q35 5 20 5T14 19L33 44"/>
            </svg>
            <p>LoLo has secured a partnership with the <strong>Alzheimer’s Association</strong>.</p>
            <a class="text-link" href="https://www.alz.org/" target="_blank" rel="noopener noreferrer">ALZ.org ${icon('diagonal', 16)}</a>
        </div>
        <h3 class="reviews-heading">25 five-star reviews</h3>
        <div class="customer-reviews">
            ${reviews.map(({ author, platform, url, quote }) => `<figure>
                <span aria-label="5 out of 5 stars" role="img">★★★★★</span>
                <blockquote cite="${url}">“${esc(quote)}”</blockquote>
                <figcaption><a href="${url}" target="_blank" rel="noopener noreferrer">
                    <b>${author}</b><span>${platform} ${icon('diagonal', 13)}</span>
                </a></figcaption>
            </figure>`).join('')}
        </div>
    </section>`;
}

function nextPhase(round) {
    return `<section class="chapter next-phase" data-chapter="plan" tabindex="-1">
        <div>${chapterLabel('plan')}
            <h2>Our path to nationwide expansion.</h2>
            <p>In 2027, we’ll begin scaling LoLo. Our ${dollars(round.target)} raise will fund growth in North Carolina and our first out-of-state launch. We’ll use both markets to refine how we recruit caregivers and reach families before expanding nationwide.</p>
            <div class="milestone"><strong>${weeklyCustomerTarget}</strong><div><b>Weekly customers</b><small>Year-end target · December 2027</small></div></div>
            <small>We count a customer as weekly after they complete at least one visit a week for four consecutive weeks.</small>
        </div>
        <ol class="roadmap">
            <li><div class="kicker">Phase 1 · March 2027</div><h3>Scale in North Carolina.</h3>
            <p>We’ll build on our work in Wake County and Charlotte. Unfilled requests will guide where we recruit caregivers and which shifts we prioritize.</p></li>
            <li><div class="kicker">Phase 2 · July 2027</div><h3>Launch in a second state.</h3>
            <p>We’ll recruit caregivers ahead of launch, then compare how often we fill requests and what it costs to acquire a weekly customer in each state.</p></li>
            <li><div class="kicker">Throughout 2027</div><h3>Build brand awareness and referrals.</h3>
            <p>We’ll pair Meta Ads with local outreach so families know LoLo before they need care. We’ll also build referral relationships with hospital discharge teams, senior centers and community organizations.</p></li>
        </ol>
    </section>`;
}

function visionSection(round, person) {
    const reserved = person?.amount;
    const closed = round.status === 'closed' && !reserved;
    const label = reserved ? 'Manage my reservation' : closed ? 'Reservations closed' : 'Reserve in this round';
    const terms = reserved ? `${dollars(reserved)} reserved` : `${dollars(round.minimum)} minimum reservation`;
    return `<section class="chapter vision" data-chapter="vision" tabindex="-1">
        <div>
            ${chapterLabel('vision')}
            <h2>Our goal is to lead the U.S. home care industry.</h2>
        </div>
        <div class="vision-copy">
            <p>We want LoLo to be the first place families and professionals turn for every major decision about elder care.</p>
            <p>A family might come to LoLo for a ride to a doctor’s appointment. As needs change, they should be able to find a home safety specialist, arrange memory care or compare senior living options through LoLo.</p>
            <p>Through a national network of partners, we aim to offer trusted referrals and practical resources across health care, housing, transportation, elder law, financial planning and end-of-life care.</p>
        </div>
        <div class="vision-actions">
            <div><b>${closed ? 'This round has closed' : terms}</b>
                <small>Non-binding · No payment required</small></div>
            <div class="inline wrap">
                <button class="btn" data-action="reserve" ${!person || closed ? 'disabled' : ''}>${label} ${closed ? '' : icon('arrow')}</button>
                ${person ? `<a class="text-link" href="#questions/${round.id}">Ask the team ${icon('chat', 16)}</a>` : ''}
            </div>
        </div>
    </section>`;
}

export function overviewDetails(round, person) {
    const preview = !person;
    const route = `#${preview ? 'preview' : 'overview'}/${round.id}`;
    return `<article class="overview-story" data-route="${route}">
        ${chapterNav(route)}
        <section class="chapter executive" data-chapter="summary" tabindex="-1">
            <div>${chapterLabel('summary')}
                <h2>The first hour is how LoLo earns the next one.</h2>
                <p>A daughter looking for someone to take her father to the doctor often runs into a four-hour minimum. LoLo lets her book an independent caregiver for one hour. If her father later needs weekly care, she already knows whom to call.</p>
                <p>LoLo earns a fee on every completed hour. Automated scheduling and payments keep overhead low. Families pay ${dollars(familyRate)} an hour and caregivers typically earn ${caregiverRange}. At scale, we project <b>${dollars(netRevenuePerHour)} in net revenue per hour</b>.</p>
                <p>We launched in Wake County in June and expanded to Charlotte in November. By mid-December, our caregivers had delivered ${hours.q4ToDate} hours of care in Q4, <b>${careHoursGrowth}% more than in all of Q3</b>.</p>
                <p>With this ${dollars(round.target)} round, we plan to expand across North Carolina and launch in a second state in July. Our goal is <b>${weeklyCustomerTarget} weekly customers by the end of 2027</b> as we prepare to take LoLo nationwide.</p>
            </div>
            <aside><strong>${Math.round(repeatShare)}%<svg viewBox="0 0 160 14" aria-hidden="true"><path d="M3 11Q70 -1 156 7" fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round"/></svg></strong>
                <p>of our customers have received multiple visits or arranged recurring care with LoLo.</p>
                <small>LoLo · ${asOf}</small>
            </aside>
        </section>
        ${marketSection()}
        ${opportunitySection()}
        ${businessSection()}
        ${tractionSection(round, preview)}
        ${nextPhase(round)}
        ${visionSection(round, person)}
    </article>`;
}

// Chapter links stay within the selected round.
export function positionOverview() {
    const story = document.querySelector('.overview-story');
    if (!story) return;
    const target = Array.from(story.querySelectorAll('[data-chapter]'))
        .find(node => `${story.dataset.route}/${node.dataset.chapter}` === location.hash);
    if (target) {
        target.focus({ preventScroll: true });
        target.scrollIntoView();
    } else {
        window.scrollTo(0, 0);
    }
    syncNavigation();
}

function syncNavigation() {
    const story = document.querySelector('.overview-story');
    if (!story) return;
    const atBottom = window.scrollY + window.innerHeight >= document.documentElement.scrollHeight - 2;
    const visible = Array.from(story.querySelectorAll('[data-chapter]'))
        .filter(node => atBottom || node.getBoundingClientRect().top < 115);
    const current = visible.at(-1)?.dataset.chapter ?? 'summary';
    const picker = story.querySelector('[data-section-picker]');
    if (picker.value === current && story.dataset.current === current) return;
    story.dataset.current = current;
    if (picker.value !== current) picker.value = current;
    for (const link of story.querySelectorAll('.chapter-nav [data-jump]')) {
        if (link.dataset.jump === current) link.setAttribute('aria-current', 'location');
        else link.removeAttribute('aria-current');
    }
}

export function bindOverview() {
    const story = document.querySelector('.overview-story');
    if (!story) return;
    // Older review links point to this same Overview. Keep the requested chapter.
    if (story.dataset.route === '#overview/first') {
        const url = new URL(location.href);
        for (const key of ['review', 'market-review', 'business-model']) {
            if (url.searchParams.has(key)) url.searchParams.delete(key);
        }
        if (!url.hash) url.hash = story.dataset.route;
        if (url.href !== location.href) history.replaceState(history.state, '', url);
    }

    story.addEventListener('change', event => {
        if (event.target.matches('[data-section-picker]')) {
            const hash = `${story.dataset.route}/${event.target.value}`;
            if (hash === location.hash) positionOverview();
            else location.hash = hash;
        }
    });
    story.addEventListener('click', event => {
        const link = event.target.closest('a[data-jump]');
        if (link && link.hash === location.hash) {
            event.preventDefault();
            positionOverview();
        }
    });
    syncNavigation();
}

window.addEventListener('scroll', syncNavigation, { passive: true });
