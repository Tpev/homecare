import { isSafe, total } from './model';
import { icon, esc, initials, dollars, badge, progress, field, dialogTitle, submit, currencyInput, roundFacts, safeLabel } from './ui';
import { overviewDetails } from './overview';

export function header(page, round, person) {
    const room = !['founder', 'access'].includes(page);
    const tabs = { overview: 'Overview', questions: 'Q&A' };
    return `<header><div class="container header-content">
        <a class="brand" href="#${room ? 'overview' : page}/${round.id}"><img src="/images/marketing/lolo/lolo-wordmark-evergreen.svg" alt="LoLo">
            <span>${page === 'founder' ? 'Fundraising' : 'Investor room'}</span></a>
        ${room ? `<nav>${Object.entries(tabs).map(([id, name]) =>
            `<a href="#${id}/${round.id}" ${page === id ? 'aria-current="page"' : ''}>${name}</a>`).join('')}</nav>` : ''}
        ${room && person?.email ? `<button class="avatar" data-action="profile" aria-label="Investor profile">${initials(person.name)}</button>` : ''}
    </div></header>`;
}

export function overview(round, person, contactLink = '') {
    const amount = round.reservedTotal ?? total(round);
    const open = round.status === 'open';
    const count = round.reservationCount ?? round.people.filter(p => p.amount > 0).length;
    const rows = roundFacts(round);
    if (!isSafe(round) && count) rows.push(['users', 'Reservations', count]);
    return `<div class="hero-grid">
        <section class="cover video-cover">
            <div class="photo-caption">${icon('pin', 16)} North Carolina</div>
            <div class="cover-copy">
                <h1>A better way to<br>care at home.</h1>
                <div class="cover-actions">
                    <button class="btn play-video" data-action="play-video">
                        <svg width="16" height="16" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M3 2.5a1 1 0 0 1 1.5-.86l9 5.5a1 1 0 0 1 0 1.72l-9 5.5A1 1 0 0 1 3 13.5Z"/></svg>
                        Watch video <span>· 4:54</span>
                    </button>
                    <button class="btn close-video" data-action="close-video">${icon('close', 16)} Close video</button>
                </div>
            </div>
            <template>
                <iframe title="How LoLo Care works for families" src="https://www.youtube-nocookie.com/embed/_nve3ZnFsGM?autoplay=1&amp;rel=0&amp;playsinline=1"
                    allow="autoplay; encrypted-media; picture-in-picture" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen></iframe>
            </template>
        </section>
        <section class="round panel">
            <div class="spread"><h2>${esc(round.name)}</h2>${badge(round.status)}</div>
            ${isSafe(round) ? `<div class="instrument">${safeLabel}${count ? ` · ${count} reservation${count === 1 ? '' : 's'}` : ''}</div>` : ''}
            <div class="reserved"><b>${dollars(amount || round.target)}</b><span>${amount ? 'reserved' : 'round target'}</span></div>
            ${amount ? progress(amount, round.target) : ''}
            <dl class="facts">${rows.map(([symbol, label, value]) => `<div><dt>${icon(symbol)}${label}</dt><dd>${value}</dd></div>`).join('')}</dl>
            ${person?.amount ? `<button class="btn primary full" data-action="reserve">Manage reservation · ${dollars(person.amount)} ${icon('arrow')}</button>`
                : open || !person && round.status === 'draft' ? `<button class="btn primary full" data-action="reserve" ${person ? '' : 'disabled'}>Make a reservation ${icon('arrow')}</button>`
                : '<button class="btn full" disabled>Reservations closed</button>'}
            <small class="fine">${icon('shield', 15)} Non-binding · No payment required</small>
            ${contactLink}
        </section>
    </div>${overviewDetails(round, person)}`;
}

export function access(round, person, mode) {
    const open = round.status === 'open';
    let body;
    if (mode === 'status' && person) {
        const accepted = person.status === 'approved';
        const pending = person.status === 'pending';
        body = `<h1>${accepted ? 'Welcome to LoLo.' : pending ? 'Request received.' : 'Access declined.'}</h1>
            <p>${esc(person.name)}, ${accepted ? 'your access is approved for this round.' : pending ? 'our team is reviewing your request.' : 'the team has declined access for this round.'}</p>
            ${accepted ? `<a class="btn primary full" href="#overview/${round.id}">Enter investor room ${icon('arrow')}</a>` : ''}
            <a class="text-link" href="#access/${round.id}">Use a different email</a>`;
    } else {
        const returning = mode === 'login' || !open;
        body = `<h1>${!open ? 'Round closed' : returning ? 'Welcome back.' : 'Request access'}</h1>
            <p>${!open ? 'New reservations are closed. Approved investors can still view the round.' :
            returning ? 'Enter the email you used to request access.' : 'Explore LoLo’s progress and our current round. Our team reviews each request individually.'}</p>
            <form data-form="${returning ? 'login' : 'request'}">
                ${returning ? '' : field('Full name', 'name', '', 'autocomplete="name" maxlength="120"')}
                ${field('Email address', 'email', '', 'type="email" autocomplete="email" maxlength="254"')}
                ${submit(returning ? 'Check access' : 'Request access')}
            </form>
            ${open ? `<a class="text-link" href="#access/${round.id}${returning ? '' : '/login'}">${returning ? 'Request new access' : 'Already requested? Check access'}</a>` : ''}`;
    }
    return `<section class="access panel"><div class="cover"><div class="cover-copy"><h2>A better way to<br>care at home.</h2></div></div>
        <div class="access-body"><div class="kicker">${icon('lock', 14)} LoLo Care · Professional investors</div>
        ${body}</div></section>`;
}

export function reserveForm(round, person) {
    const current = person.amount;
    const open = round.status === 'open';
    const amount = current || round.minimum;
    const choices = [...new Set([round.minimum, 25000, 50000, 100000])].filter(n => n >= round.minimum && n <= round.target);
    return `${dialogTitle(current ? 'Manage reservation' : 'Make a reservation', round.name)}
        ${isSafe(round) ? `<div class="reservation-terms"><b>${safeLabel}</b>
            <span>${dollars(round.valuation)} valuation cap · ${round.discount}% discount</span></div>` : ''}
        ${open ? `<form data-form="reserve">
            <label>Reservation amount ${currencyInput('amount', amount)}</label>
            <div class="presets">${choices.map(n =>
                `<button type="button" class="preset" data-action="preset" data-value="${n}" aria-pressed="${n === amount}">${dollars(n)}</button>`).join('')}</div>
            <small>Minimum ${dollars(round.minimum)} · USD</small>
            <label>Note to the founders <span class="muted">(optional)</span>
                <textarea rows="3" name="note" maxlength="1000" placeholder="Anything you’d like us to know?">${esc(person.note)}</textarea></label>
            <p class="small">This records non-binding interest only. No payment is requested or accepted, and no allocation is guaranteed. You can withdraw at any time.</p>
            ${submit(current ? 'Save reservation' : 'Submit reservation')}
        </form>` : `<p>The round has closed. Your ${dollars(current)} reservation can still be withdrawn.</p>`}
        ${current ? '<button class="danger-link" data-action="withdraw">Withdraw reservation</button>' : ''}`;
}
