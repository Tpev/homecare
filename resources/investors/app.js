import { restore, change, isSafe } from './model';
import { icon, esc, dollars, dialogTitle, submit, callLink, watermark } from './ui';
import { header, overview, access, reserveForm } from './room';
import { traction, documents, questions, documentBody } from './content';
import { bindOverview, positionOverview } from './overview';

const app = document.querySelector('#app');
const dialog = document.querySelector('dialog');
const notice = document.querySelector('#notice');
const standalone = app.dataset.mode === 'standalone' && ['127.0.0.1', 'localhost'].includes(location.hostname);
const management = app.dataset.mode === 'management';
const contact = callLink(app.dataset.contact || 'hello@carelolo.com');
const admin = standalone || management ? await import('./founder') : null;
const key = 'lolo.investors.v2';
let state = standalone ? readStandalone() : JSON.parse(app.dataset.state);
delete app.dataset.state;
let round, person, page, detail, timer;
let saving = false;

// Only the loopback server uses browser storage. Never import these records into Laravel.
function readStandalone() {
    const saved = localStorage.getItem(key);
    if (saved) return restore(JSON.parse(saved));
    const previous = restore(JSON.parse(localStorage.getItem('lolo.investor-preview.v1')));
    const first = previous.rounds.find(r => r.id === 'first');
    const examples = ['alex', 'riley', 'jordan', 'priya', 'mara', 'nolan', 'sam', 'iris'];
    first.people = first.people.filter(p => !examples.includes(p.id) || p.email !== p.id + '@example.com');
    return previous;
}

function render() {
    dialog.close();
    const [section, id, subpage] = location.hash.slice(1).split('/');
    round = state.rounds.find(r => r.id === id) || state.rounds.find(r => r.id === 'first') || state.rounds[0];
    detail = subpage;
    page = ['traction', 'documents', 'questions'].includes(section) ? section : 'overview';
    if (standalone && section === 'access') page = 'access';
    if (management || (standalone && ['founder', 'preview'].includes(section))) {
        page = section === 'preview' ? 'preview' : 'founder';
    }
    const asFounder = page === 'founder' || page === 'preview';
    if (standalone) {
        const id = sessionStorage.getItem(key + '.' + round.id);
        person = round.people.find(p => p.id === (id ?? 'reader'));
        if (!id && !person && !asFounder && page !== 'access' && round.id === 'first') {
            person = { id: 'reader', name: 'Investor', email: '', status: 'approved', amount: 0, note: '', questions: [] };
        }
    } else {
        person = management ? null : round.people[0];
    }
    if (!asFounder && (person?.status !== 'approved' || round.status === 'draft')) page = 'access';
    const views = {
        overview: () => overview(round, person, contact),
        access: () => round.status === 'draft' ? '<h1>This round is unavailable.</h1>' : access(round, person, detail),
        preview: () => overview(round, null),
        founder: () => admin.founder(state, round, detail, app.dataset.accessPath),
        traction: () => traction(round, Number(detail)),
        documents: () => documents(round),
        questions: () => questions(round, person, contact),
    };
    document.title = asFounder ? 'Fundraising · LoLo' : 'Investor room · LoLo';
    app.innerHTML = header(asFounder ? 'founder' : page, round, person) + `<main class="container">${views[page]()}</main>
        <footer class="container spread wrap"><div class="inline">LoLo Care, Inc.</div>
            <span>Reservations are non-binding. No funds are collected or shares issued.</span>
        </footer>${asFounder || page === 'access' ? '' : watermark(person)}`;
    bindOverview();
}

function navigate(hash) {
    if (location.hash === hash) render();
    else location.hash = hash;
}

function notify(text) {
    clearTimeout(timer);
    notice.textContent = text;
    timer = setTimeout(() => { notice.textContent = ''; }, 4000);
}

async function save(action) {
    if (saving) throw new Error('Please wait for your previous request to finish.');
    const data = { roundId: round.id, ...action };
    if (standalone) {
        const current = readStandalone();
        const people = current.rounds.find(r => r.id === round.id).people;
        if (person?.id === 'reader' && !people.some(p => p.id === person.id)) people.push(person);
        state = change(current, { personId: person?.id, ...data });
        localStorage.setItem(key, JSON.stringify(state));
    } else {
        saving = true;
        try {
            const response = await fetch(app.dataset.endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': app.dataset.csrf },
                body: JSON.stringify(data),
            });
            if ([401, 403, 419].includes(response.status)) {
                location.reload();
                throw new Error('Please sign in again.');
            }
            if (!response.ok) {
                const error = response.status === 422 ? await response.json() : null;
                throw new Error(error?.message || 'Unable to save changes. Refresh the page and try again.');
            }
            state = await response.json();
        } finally {
            saving = false;
        }
    }
    round = state.rounds.find(r => r.id === round.id);
}

function modal(html, variant = '') {
    document.querySelector('.video-cover iframe')?.remove();
    dialog.className = variant;
    dialog.innerHTML = html + (variant === 'document' ? watermark(person) : '');
    if (!dialog.open) dialog.showModal();
    dialog.querySelector('#modal-heading').focus();
    dialog.scrollTop = 0;
}

function confirmAction(type, title, copy, button, id = '') {
    modal(`${dialogTitle(title)}<p>${copy}</p>
        <form data-form="${type}" data-person="${id}">${submit(button, 'check')}</form>`);
}

function showError(error, container) {
    const message = container?.querySelector('.error');
    if (message) message.textContent = error.message;
    else notify(error.message);
}

async function clickAction(button) {
    const { action, person: id, value } = button.dataset;
    const target = round.people.find(p => p.id === id);
    switch (action) {
        case 'profile':
            return modal(`${dialogTitle(person.name, 'Investor profile')}<p>${esc(person.email)}</p>
                <p>${esc(round.name)} · ${person.amount ? dollars(person.amount) + ' reserved' : 'No reservation yet'}</p>
                ${round.status === 'open' || person.amount ? `<button class="btn primary full" data-action="reserve">${person.amount ? 'Manage reservation' : 'Make a reservation'}</button>` : ''}
                ${standalone ? '' : '<button type="submit" class="text-link" form="leave-room">Sign out</button>'}`);
        case 'dismiss':
            return dialog.close();
        case 'play-video': {
            const cover = button.closest('.video-cover');
            cover.prepend(cover.querySelector('template').content.cloneNode(true));
            return cover.querySelector('iframe').focus();
        }
        case 'close-video': {
            const cover = button.closest('.video-cover');
            cover.querySelector('iframe').remove();
            return cover.querySelector('.play-video').focus();
        }
        case 'memo':
        case 'metrics':
            return modal(documentBody(action, round), 'document');
        case 'reserve':
            return modal(reserveForm(round, person));
        case 'preset': {
            const input = dialog.querySelector('[name="amount"]');
            input.value = dollars(value).slice(1);
            input.dispatchEvent(new Event('input', { bubbles: true }));
            return;
        }
        case 'withdraw':
            return confirmAction('withdraw', 'Withdraw your reservation?', `This removes your non-binding reservation of ${dollars(person.amount)} from ${esc(round.name)}.`, 'Confirm withdrawal');
        case 'create':
            return modal(admin.roundEditor());
        case 'edit':
            return modal(admin.roundEditor(round));
        case 'status':
            return modal(admin.statusConfirm(round));
        case 'approve':
        case 'decline':
            await save({ type: 'access', status: action === 'approve' ? 'approved' : 'declined', personId: id });
            render();
            return notify(target.name + (action === 'approve' ? ' approved.' : ' declined.'));
        case 'revoke':
            return confirmAction('revoke', 'Revoke access?', `${esc(target.name)} will lose access to this round. Any reservation and reservation note will be removed.`, 'Revoke access', id);
    }
}

document.addEventListener('click', async event => {
    const button = event.target.closest('[data-action]');
    if (event.target === dialog) {
        const rect = dialog.getBoundingClientRect();
        if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) dialog.close();
    }
    if (!button) return;
    try {
        await clickAction(button);
    } catch (error) {
        showError(error, button.closest('form'));
    }
});

document.addEventListener('input', event => {
    const input = event.target;
    const form = input.closest('form');
    if (!form) return;
    form.querySelector('.error').textContent = '';
    if (!input.closest('.currency')) return;
    const raw = input.value.replaceAll(',', '').trim();
    // Reject invalid decimals or signs explicitly instead of changing their meaning.
    if (/^\d+$/.test(raw) && Number.isSafeInteger(Number(raw))) {
        const rightDigits = input.value.slice(input.selectionStart).replaceAll(',', '').length;
        input.value = Number(raw).toLocaleString('en-US');
        const caret = input.value.length - rightDigits - Math.floor(rightDigits / 3);
        input.setSelectionRange(Math.max(0, caret), Math.max(0, caret));
    }
    form.querySelectorAll('.preset').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.value === raw)));
});

document.addEventListener('submit', async event => {
    if (event.target.id === 'leave-room') return;
    event.preventDefault();
    const form = event.target;
    const { form: type, person: personId, question: questionId } = form.dataset;
    const values = Object.fromEntries(new FormData(form));
    for (const field of ['amount', 'target', 'valuation', 'minimum']) {
        if (values[field]) values[field] = values[field].replaceAll(',', '');
    }
    try {
        switch (type) {
            case 'request':
            case 'login': {
                if (!standalone) return;
                if (type === 'request') await save({ type, ...values });
                const viewer = round.people.find(p => p.email === values.email.trim().toLowerCase());
                if (!viewer) throw new Error('No request found for this round. Check your email address.');
                sessionStorage.setItem(key + '.' + round.id, viewer.id);
                return navigate(viewer.status === 'approved' ? '#overview/' + round.id : `#access/${round.id}/status`);
            }
            case 'create':
                await save({ type, ...values });
                notify('Draft created. Open the round to accept requests.');
                return navigate('#founder/' + state.rounds[0].id);
            case 'revoke':
                await save({ type: 'access', personId, status: 'declined' });
                break;
            case 'answer':
                await save({ type, personId, questionId, ...values });
                break;
            case 'reserve':
                await save({ type, ...values });
                render();
                return modal(`${dialogTitle('Reservation saved', round.name)}
                    <p>Your non-binding reservation for <b>${dollars(values.amount)}</b> has been saved. No payment has been taken.</p>
                    <div class="reservation-next">
                        <b>What happens next?</b>
                        <p>The founding team will review your interest and can follow up by email. You can change the amount while the round is open or withdraw at any time.</p>
                        ${contact}
                        <small>Opens an email draft to arrange a time.</small>
                    </div>
                    <button class="btn primary full" data-action="dismiss">Done ${icon('check')}</button>`);
            default:
                await save({ type, ...values });
        }
        render();
        notify({
            status: 'Round ' + round.status + '.', edit: 'Round updated.', withdraw: 'Reservation withdrawn.',
            ask: 'Question saved.', answer: 'Reply saved.', revoke: 'Access revoked.',
        }[type]);
    } catch (error) {
        showError(error, form);
    }
});

document.addEventListener('change', event => {
    if (event.target.id === 'round-select') navigate('#founder/' + event.target.value);
    if (event.target.name === 'instrument') {
        const form = event.target.form;
        const safe = isSafe({ instrument: event.target.value });
        form.querySelector('[data-valuation-label]').textContent = safe ? 'Valuation cap' : 'Valuation';
        form.querySelector('[data-discount]').hidden = !safe;
        form.elements.discount.disabled = !safe;
    }
});
window.addEventListener('hashchange', () => {
    const story = document.querySelector('.overview-story');
    if (story && (location.hash === story.dataset.route || location.hash.startsWith(story.dataset.route + '/'))) {
        dialog.close();
        positionOverview();
        return;
    }
    const keepScroll = location.hash.startsWith(`#${page}/${round.id}/`) && ['traction', 'founder'].includes(page);
    render();
    if (page === 'overview' || page === 'preview') positionOverview();
    else if (!keepScroll) window.scrollTo(0, 0);
});
window.addEventListener('storage', event => {
    if (standalone && event.key === key) {
        state = readStandalone();
        render();
    }
});
window.addEventListener('pageshow', event => {
    if (!standalone && event.persisted) location.reload();
});
render();
positionOverview();
