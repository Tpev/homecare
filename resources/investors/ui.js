import { isSafe } from './model';

const paths = {
    arrow: 'M4 12h16m-7-7 7 7-7 7',
    back: 'M20 12H4m7-7-7 7 7 7',
    diagonal: 'M5 19 19 5M6 5h13v13',
    down: 'm6 9 6 6 6-6',
    close: 'M6 6l12 12M6 18 18 6',
    plus: 'M4 12h16M12 4v16',
    check: 'm4 12 5 5L20 6',
    pin: 'M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0M15 10a3 3 0 1 1-6 0 3 3 0 0 1 6 0',
    shield: 'M12 2c2 2 5 3 8 3v6c0 5-4 9-8 11-4-2-8-6-8-11V5c3 0 6-1 8-3Zm-3.5 9.5 2.5 2.5 5-5',
    lock: 'M7 10V7a5 5 0 0 1 10 0v3M5 10h14a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1v-9a1 1 0 0 1 1-1M12 14v3',
    chart: 'M4 20v-6m5 6V9m5 11V5m5 15V2',
    percent: 'M5 19 19 5M9 6.5a2.5 2.5 0 1 1-5 0 2.5 2.5 0 1 1 5 0M20 17.5a2.5 2.5 0 1 1-5 0 2.5 2.5 0 1 1 5 0',
    money: 'M2 5h20v14H2zM5 12h.2M19 12h-.2M15 12a3 3 0 1 1-6 0 3 3 0 1 1 6 0',
    users: 'M15 20v-1a5 5 0 0 0-5-5H7a5 5 0 0 0-5 5v1M12.5 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0M16 3.3a4 4 0 0 1 0 7.4M17.5 14a5 5 0 0 1 4.5 5v1',
    eye: 'M2 12s3-7 10-7 10 7 10 7-3 7-10 7S2 12 2 12M15 12a3 3 0 1 1-6 0 3 3 0 1 1 6 0',
    chat: 'M21 11a9 9 0 0 1-9 9 10 10 0 0 1-4-1l-5 2 1.5-5A9 9 0 1 1 21 11M8 10h8m-8 4h5',
    file: 'M14 2H5v20h14V7l-5-5v6h5M9 13h6m-6 4h6',
    edit: 'M4 16 17 3a1.5 1.5 0 0 1 2 0l2 2a1.5 1.5 0 0 1 0 2L8 20l-5 1 1-5ZM15 5l4 4',
    trend: 'm2 17 7-7 4 4 9-9M15 5h7v7',
    clock: 'M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0M12 6v6l4 2',
    calendar: 'M5 5h14a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2M7 3v4m10-4v4M3 10h18m-13 5 2.5 2.5L16 13',
    copy: 'M8 8h13v13H8zM15 5V3H3v12h2',
};

export function icon(name, size = 18) {
    return `<svg aria-hidden="true" width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor"
        stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="${paths[name]}"/></svg>`;
}

const entities = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
export const esc = text => String(text).replace(/[&<>"']/g, c => entities[c]);
export const dollars = n => '$' + Number(n).toLocaleString('en-US');
export const initials = name => esc(name.split(/\s+/).slice(0, 2).map(part => part[0]).join('').toUpperCase());
export const badge = status => `<span class="badge ${status}">${status}</span>`;
export const safeLabel = 'Post-money SAFE Note';

export function callLink(email) {
    const subject = 'LoLo Care investor call';
    const body = 'Hello LoLo team,\r\n\r\nI’d like to discuss the round with the founding team. Could you share a few times that work for a call?\r\n\r\nThank you!';
    const href = `mailto:${email}?subject=${encodeURIComponent(subject)}&body=${encodeURIComponent(body)}`;
    return `<a class="call-link" href="${esc(href)}" title="Request a time by email">
        ${icon('calendar', 17)}<span>Schedule a call with the founding team</span></a>`;
}

export function watermark(person) {
    if (!person?.email || person.status !== 'approved') return '';
    const stamp = `<span><bdi>${esc(person.name)}</bdi><bdi>${esc(person.email)}</bdi></span>`;
    return `<div class="room-watermark" aria-hidden="true" inert>${stamp.repeat(24)}</div>`;
}

export function roundFacts(round) {
    return [
        ['chart', isSafe(round) ? 'Valuation cap' : 'Valuation', dollars(round.valuation)],
        ...(isSafe(round) ? [['percent', 'Discount', `${round.discount}%`]] : []),
        ['money', 'Minimum reservation', dollars(round.minimum)],
    ];
}

export function progress(amount, target) {
    const pct = Math.round(amount / target * 100);
    return `<div class="meter"><div style="width:${Math.min(pct, 100)}%"></div></div>
        <div class="spread small"><span>Target <b>${dollars(target)}</b></span><strong>${pct}% reserved</strong></div>`;
}

export function field(label, name, value = '', attrs = '') {
    return `<label>${label}<input name="${name}" value="${esc(value)}" required ${attrs}></label>`;
}

export function currencyInput(name, value) {
    return `<div class="currency"><span>$</span><input name="${name}" inputmode="numeric" autocomplete="off"
        value="${Number(value).toLocaleString('en-US')}" required maxlength="20"></div>`;
}

export function dialogTitle(title, kicker = '') {
    return `<button type="button" class="icon-button dismiss" aria-label="Close dialog" data-action="dismiss">${icon('close', 22)}</button>
        ${kicker ? `<div class="kicker">${esc(kicker)}</div>` : ''}
        <h2 id="modal-heading" tabindex="-1">${esc(title)}</h2>`;
}

export const submit = (text, symbol = 'arrow') => `<p class="error" role="alert"></p>
    <button class="btn primary full" type="submit">${text} ${icon(symbol)}</button>`;
