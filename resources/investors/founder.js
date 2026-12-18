import { total, isSafe, preSeed } from './model';
import { icon, esc, dollars, initials, badge, progress, field, currencyInput, dialogTitle, submit, safeLabel } from './ui';

export function founder(state, round, tab, accessPath = '#access/') {
    const reservations = round.people.filter(p => p.amount > 0);
    const pending = round.people.filter(p => p.status === 'pending');
    const inquiries = round.people.filter(p => p.status === 'approved' && p.questions.length);
    const unanswered = inquiries.flatMap(p => p.questions).filter(q => !q.answer).length;
    const groups = [
        ['requests', 'Access requests', pending, pending.length],
        ['reservations', 'Reservations', reservations, reservations.length],
        ['questions', 'Questions', inquiries, unanswered],
        ['all', 'All contacts', round.people, round.people.length],
    ];
    const [active, label, people] = groups.find(([id]) => id === tab) || groups[0];
    const isOpen = round.status === 'open';
    return `<div class="page-head spread wrap">
        <h1>Fundraising</h1>
        <div class="inline wrap">
            <select id="round-select" aria-label="Select round">${state.rounds.map(r =>
                `<option value="${r.id}" ${round === r ? 'selected' : ''}>${esc(r.name)} · ${r.status}</option>`).join('')}</select>
            <button class="btn primary" data-action="create">${icon('plus')} New round</button>
        </div></div>
        <section class="panel padded founder-card">
            <div class="spread wrap">
                <div><div class="inline wrap"><h2>${esc(round.name)}</h2>${badge(round.status)}</div>
                    ${isSafe(round) ? `<div class="instrument">${safeLabel}</div>` : ''}</div>
                <div class="inline wrap">
                    <button class="btn secondary" data-action="edit">${icon('edit', 16)} Edit round</button>
                    <button class="btn ${isOpen ? 'secondary' : 'primary'}" data-action="status">${isOpen ? 'Close' : round.status === 'draft' ? 'Open' : 'Reopen'} round</button>
                </div>
            </div>
            <div class="stats">
                <div><span class="muted">Non-binding reservations</span>
                    <h2>${dollars(total(round))}</h2>${progress(total(round), round.target)}</div>
                <div><span class="muted">${isSafe(round) ? 'Valuation cap' : 'Valuation'}</span><h2>${dollars(round.valuation)}</h2>
                    ${isSafe(round) ? `<small class="instrument">${round.discount}% discount</small>` : ''}</div>
                <div><span class="muted">Minimum</span><h2>${dollars(round.minimum)}</h2></div>
            </div>
            <div class="spread wrap small"><div class="inline wrap">
                <span>${isOpen ? 'Accepting access requests and reservations.' : round.status === 'draft' ? 'Only visible to founders until opened.' : 'Closed to new requests and reservations.'}</span></div>
                <div class="inline wrap">
                    <a class="text-link" href="#preview/${round.id}">${icon('eye', 16)} Review round</a>
                    ${round.status !== 'draft' ? `<a class="text-link" href="${esc(accessPath)}${round.id}">View access page ${icon('diagonal', 15)}</a>` : ''}
                </div>
            </div>
        </section>
        <section class="section"><div class="tab-row" aria-label="Investor management">
            ${groups.map(([id, name, , count]) => `<a class="${id === active ? 'current' : ''}" href="#founder/${round.id}/${id}">${name} <span>${count}</span></a>`).join('')}
        </div>
        <div class="panel rows">
        ${people.length ? people.map(person => contact(person, active)).join('') :
            `<p class="empty">No ${label.toLowerCase()} for this round yet.</p>`}
        </div></section>`;
}

function contact(p, tab) {
    const isQuestion = tab === 'questions';
    return `<div class="contact">
        <div class="row wrap"><span class="avatar">${initials(p.name)}</span>
            <div class="grow"><b>${esc(p.name)}</b><small>${esc(p.email)}</small></div>
            ${p.amount ? `<b>${dollars(p.amount)}</b>` : ''}
            ${tab === 'all' ? badge(p.status) : ''}
            ${p.status === 'pending' ? `<div class="inline">
                <button class="btn secondary" data-action="decline" data-person="${p.id}">Decline</button>
                <button class="btn primary" data-action="approve" data-person="${p.id}">Approve</button></div>`
                : p.status === 'declined' ? `<button class="btn secondary" data-action="approve" data-person="${p.id}">Approve</button>`
                : tab === 'all' ? `<button class="btn secondary" data-action="revoke" data-person="${p.id}">Revoke</button>` : ''}
        </div>
        ${p.note && !isQuestion ? `<p class="contact-note">${esc(p.note)}</p>` : ''}
        ${isQuestion ? p.questions.map(q => `<div class="thread"><b>${esc(q.text)}</b>
            ${q.answer ? `<p>${esc(q.answer)}</p>` : `<form data-form="answer" data-person="${p.id}" data-question="${q.id}">
                <label>Private reply<textarea name="answer" maxlength="2000" rows="2" required></textarea></label>
                ${submit('Reply')}</form>`}</div>`).join('') : ''}
    </div>`;
}

export function roundEditor(round) {
    const values = round ?? preSeed;
    const safe = isSafe(values);
    return `${dialogTitle(round ? 'Edit round' : 'New round', 'Fundraising')}
        <form class="round-form" data-form="${round ? 'edit' : 'create'}">
            ${field('Round name', 'name', round?.name ?? '', 'maxlength="120" placeholder="Seed round"')}
            <label>Round structure
                <select name="instrument">
                    <option value="post-money-safe" ${safe ? 'selected' : ''}>${safeLabel}</option>
                    <option value="valuation" ${safe ? '' : 'selected'}>Valuation only</option>
                </select>
            </label>
            <div class="term-fields">
                <label>Target ${currencyInput('target', values.target)}</label>
                <label>Minimum reservation ${currencyInput('minimum', values.minimum)}</label>
                <label><span data-valuation-label>${safe ? 'Valuation cap' : 'Valuation'}</span>${currencyInput('valuation', values.valuation)}</label>
                <label data-discount ${safe ? '' : 'hidden'}>Discount (%)
                    <input type="number" inputmode="decimal" name="discount" min="0" max="99.99" step="0.01"
                        value="${values.discount ?? preSeed.discount}" required ${safe ? '' : 'disabled'}>
                </label>
            </div>
            <p class="small">${round ? 'Changes will appear in this round immediately. Existing reservation amounts will stay the same.' : 'New rounds start as drafts. Open the round when you’re ready to accept requests.'}</p>
            ${submit(round ? 'Save changes' : 'Create draft', 'check')}
        </form>`;
}

export function statusConfirm(round) {
    const closing = round.status === 'open';
    const action = closing ? 'Close' : round.status === 'draft' ? 'Open' : 'Reopen';
    return `${dialogTitle(action + ' this round?', round.name)}
        <p>${closing ? 'New access requests, questions and reservations will stop. Approved investors will keep read access and can withdraw their reservations.' :
            'This round will accept access requests and non-binding reservations without collecting payment.'}</p>
        <form data-form="status"><input type="hidden" name="status" value="${closing ? 'closed' : 'open'}">
        ${submit(action + ' round', 'check')}</form>`;
}
