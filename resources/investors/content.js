import { isSafe } from './model';
import { icon, esc, dollars, submit, dialogTitle, roundFacts, safeLabel } from './ui';

// Founder-reported operating snapshot. Keep the two partial periods and the
// lead cost range distinct from completed quarters and single observations.
const asOf = 'Mid-December 2026';
const repeatShare = 84.62;
const weeklyCustomers = 2;
const caregiverAccounts = 646;
const hours = { q3: 359, q4ToDate: 471 };
const cpl = { june: 60, august: 30, sinceOctober: [14, 17] };
const [low, high] = cpl.sinceOctober;
const leadCost = `${dollars(low)}–${dollars(high)}`;
const rollout = 'LoLo launched in Wake County in June 2026 and expanded to Charlotte in November 2026.';
const repeatClaim = `${Math.round(repeatShare)}% of our customers have received multiple visits or arranged recurring care with LoLo.`;
const hoursClaim = `Care volume reached ${hours.q4ToDate} hours by mid-December, compared with ${hours.q3} hours in all of Q3.`;
const acquisitionClaim = `On Meta Ads, our cost per lead fell from ${dollars(cpl.june)} in June to ${dollars(cpl.august)} in August. Since October, it has been around ${leadCost}.`;
const weeklyClaim = `By mid-December, LoLo was averaging ${weeklyCustomers} new customers a week.`;

const careBars = [
    { label: 'Q3 2026', value: hours.q3, text: `${hours.q3} h` },
    { label: 'Q4 2026 to date', value: hours.q4ToDate, text: `${hours.q4ToDate} h` },
];
const costBars = [
    { label: 'June', value: cpl.june, text: dollars(cpl.june) },
    { label: 'August', value: cpl.august, text: dollars(cpl.august) },
    { label: 'Since October', value: high, lower: low, text: `≈${leadCost}` },
];

function comparison(rows, miniature = false) {
    const max = Math.max(...rows.map(row => row.value));
    return `<div class="comparison${miniature ? ' mini' : ''}" ${miniature ? 'aria-hidden="true"' : ''}>
        ${rows.map(({ label, value, lower, text }) => `<div>
            ${miniature ? '' : `<div class="spread"><span>${label}</span><b>${text}</b></div>`}
            <div class="track"><div style="width:${100 * value / max}%">
                ${lower == null ? '' : `<i style="width:${100 * (value - lower) / value}%"></i>`}
            </div></div></div>`).join('')}</div>`;
}

function shareRing(miniature = false) {
    return `<div class="share-ring${miniature ? ' mini' : ''}" style="--share:${repeatShare}%" ${miniature ? 'aria-hidden="true"' : ''}>
        ${miniature ? '' : `<b>${repeatShare}%</b>`}</div>`;
}

const metrics = [
    {
        name: 'Repeat or recurring care', value: `${Math.round(repeatShare)}%`, caption: 'of LoLo customers',
        title: repeatClaim, detail: 'This includes customers who arranged ongoing care even if their next visit has yet to take place.',
        visual: shareRing,
    },
    {
        name: 'Care volume', value: `${hours.q4ToDate} h`, caption: `Q4 to date · ${hours.q3} h in Q3`,
        title: `${hours.q4ToDate - hours.q3} more hours than in all of Q3.`,
        detail: hoursClaim + ' The fourth quarter is still in progress.',
        visual: mini => comparison(careBars, mini),
    },
    {
        name: 'Cost Per Lead', value: leadCost, caption: 'Est. range since October',
        title: `From ${dollars(cpl.june)} to around ${leadCost} per lead.`,
        detail: 'We reach families through Meta Ads. A lead is an inquiry, so the cost per lead includes people who have yet to book care.',
        visual: mini => comparison(costBars, mini),
    },
    {
        name: 'New customers', value: `${weeklyCustomers} per week`, caption: 'Mid-December average',
        title: weeklyClaim, detail: rollout,
        visual: mini => mini ? icon('users', 33) : `<img class="market-photo" alt="A caregiver walking outside with an older woman" src="/images/marketing/homepage/families.jpg">`,
    },
];

export { asOf, repeatShare, hours, acquisitionClaim, weeklyClaim, rollout, weeklyCustomers, caregiverAccounts, costBars, comparison };

export function metricCards(round, selected = -1, readOnly = false) {
    return `<div class="metrics">${metrics.map((metric, i) => {
        const body = `<span>${metric.name}</span>
            <div class="spread"><b>${metric.value}</b>${metric.visual(true)}</div>
            <small>${metric.caption}</small>`;
        if (readOnly) return `<div class="metric panel">${body}</div>`;
        return `<a class="metric panel" ${i === selected ? 'aria-current="true"' : ''} href="#traction/${round.id}/${i}">${body}</a>`;
    }).join('')}</div>`;
}
export function traction(round, index) {
    const selected = metrics[index] ? index : 0;
    const metric = metrics[selected];
    return `<div class="page-head"><h1>Traction</h1>
        <p>LoLo’s operating figures as of mid-December 2026. Select a metric for details.</p></div>
        ${metricCards(round, selected)}
        <section class="panel detail-chart" aria-live="polite">
            <div><div class="kicker">${metric.name}</div>
            <h2>${metric.title}</h2><p>${metric.detail}</p></div>
            ${metric.visual(false)}
        </section>
        <section class="rollout">
            <h2>North Carolina expansion</h2>
            <div>${icon('pin', 21)}<div><small>June 2026</small><b>Launched in Wake County</b></div></div>
            <div>${icon('pin', 21)}<div><small>November 2026</small><b>Expanded to Charlotte</b></div></div>
        </section>`;
}

export function documents(round) {
    const docs = [['memo', 'Round summary', round.name + ' · 1 page'], ['metrics', 'Operating metrics', asOf]];
    return `<div class="page-head"><h1>Documents</h1><p>${esc(round.name)} · All amounts are in US dollars.</p></div>
        <section class="panel rows">${docs.map(([action, name, description]) =>
            `<button class="row wide" data-action="${action}"><span class="tile">${icon('file', 24)}</span>
            <span class="grow"><b>${name}</b><small>${esc(description)}</small></span>${icon('diagonal')}</button>`).join('')}</section>`;
}

export function documentBody(action, round) {
    if (action === 'memo') {
        const terms = [['Status', round.status], ['Target', dollars(round.target)]];
        if (isSafe(round)) terms.push(['Instrument', safeLabel]);
        terms.push(...roundFacts(round).map(([, label, value]) => [label, value]));
        return `${dialogTitle(round.name, 'LoLo Care · Round summary')}
            <p>For professional investors exploring LoLo’s home care marketplace.</p>
            <dl class="facts">
            ${terms
                .map(([k, v]) => `<div><dt>${k}</dt><dd>${v}</dd></div>`).join('')}</dl>
            <p>Reservations are non-binding indications of interest. No funds are collected or shares allocated.</p>`;
    }
    const rows = [
        ['Repeat or recurring care', `${repeatShare}% of customers`],
        ...careBars.map(row => [`Care volume · ${row.label}`, row.text]),
        ...costBars.map(row => [`Meta Ads lead cost · ${row.label}`, row.text]),
        ['New customers · Mid-December average', `${weeklyCustomers} per week`],
    ];
    return `${dialogTitle('Operating metrics', `LoLo Care · ${asOf}`)}
        <p>${repeatClaim}</p>
        <dl class="facts operating">${rows.map(([label, amount]) => `<div><dt>${label}</dt><dd>${amount}</dd></div>`).join('')}</dl>
        <p>${rollout}</p>`;
}
export function questions(round, person, contactLink) {
    const faq = [
        ['What is the minimum reservation?', `The minimum for this round is ${dollars(round.minimum)}. You can enter any whole dollar amount at or above that minimum.`],
        ['Does a reservation guarantee an allocation?', 'No. It records non-binding interest only. No money changes hands, no shares are issued and no allocation is guaranteed.'],
        ['What happens after I reserve?', 'The LoLo team can see your reservation and your note. We’ll review your interest and can follow up by email. You can also request a call here. A meeting is only scheduled once we agree on a time.'],
        ['Can I change my reservation?', 'You can edit your amount while the round is open. To withdraw at any time, choose Manage reservation on the overview page.'],
        ['Where can I find replies?', 'Under “Your questions,” each reply appears below the original question.'],
    ];
    return `<div class="page-head"><h1>Questions & answers</h1><p>Browse common questions or add a question about this round.</p></div>
        <div class="two-col"><section class="panel padded"><h2>Your questions</h2>
        ${person.questions.length ? person.questions.slice().reverse().map(q => `<article class="thread"><b>${esc(q.text)}</b>
            <p>${q.answer ? esc(q.answer) : 'No reply yet.'}</p></article>`).join('') : '<p>No questions yet.</p>'}
        ${round.status === 'open' ? `<form data-form="ask"><label>Ask the team<textarea required name="text" maxlength="2000" rows="4" placeholder="What would you like to know?"></textarea></label>
            ${submit('Send question')}</form>` : '<p>Questions are closed for this round.</p>'}</section>
        <section class="padded"><h2>Common questions</h2>
            ${faq.map(([q, a]) => `<details><summary>${q} ${icon('down')}</summary><p>${a}</p></details>`).join('')}
            ${contactLink}</section></div>`;
}
