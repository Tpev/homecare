export const preSeed = {
    instrument: 'post-money-safe',
    target: 350000,
    valuation: 8000000,
    discount: 20,
    minimum: 10000,
};

export const isSafe = round => round.instrument === 'post-money-safe';

function investor(id, name, email, status = 'pending', amount = 0) {
    return { id, name, email, status, amount, note: '', questions: [] };
}

export function seed() {
    return {
        rounds: [{
            id: 'first',
            name: 'Pre-seed round',
            ...preSeed,
            status: 'open',
            people: [],
        }],
    };
}

// Older browser sessions predate the instrument selector. Update the original
// defaults only, retaining the founder's other rounds, edits and activity.
export function restore(saved) {
    if (!saved) return seed();
    return {
        ...saved,
        rounds: saved.rounds.map(round => {
            if (round.instrument) return round;
            if (round.id !== 'first') return { ...round, instrument: 'valuation', discount: null };
            return {
                ...round,
                instrument: preSeed.instrument,
                valuation: round.valuation === 6000000 ? preSeed.valuation : round.valuation,
                discount: preSeed.discount,
            };
        }),
    };
}

export function total(round) {
    const sum = round.people.reduce((sum, person) =>
        person.status === 'approved' ? sum + person.amount : sum, 0);
    if (!Number.isSafeInteger(sum)) throw new Error('The combined reservations are too large to display accurately.');
    return sum;
}

function text(value, label, limit, required = true) {
    const result = typeof value === 'string' ? value.trim() : '';
    if (!result && required) throw new Error(`Please enter ${label}.`);
    if (result.length > limit) throw new Error(`Please keep ${label} to ${limit} characters or fewer.`);
    return result;
}

function name(value, label) {
    return text(value, label, 120).replace(/\s+/gu, ' ');
}

function emailAddress(value) {
    const email = text(value, 'your email address', 254).toLowerCase();
    if (!/^[^\s@]+@[^\s@.]+(?:\.[^\s@.]+)+$/u.test(email)) {
        throw new Error('Please enter a valid email address.');
    }
    return email;
}

function dollars(value, label) {
    const amount = typeof value === 'string' && /^\d+$/.test(value.trim()) ? Number(value) : value;
    if (!Number.isSafeInteger(amount) || amount <= 0) {
        throw new Error(`Please enter ${label} in positive whole dollars.`);
    }
    return amount;
}

function discount(value) {
    if (!/^\d{1,2}(\.\d{1,2})?$/.test(String(value))) {
        throw new Error('Enter a discount from 0 to 99.99% with up to two decimal places.');
    }
    return Number(value);
}

function terms(action, previous) {
    const instrument = action.instrument ?? previous?.instrument ?? 'valuation';
    const safe = isSafe({ instrument });
    if (!safe && instrument !== 'valuation') throw new Error('Choose a round structure.');
    const result = {
        name: name(action.name, 'a round name'),
        target: dollars(action.target, 'the target'),
        instrument,
        valuation: dollars(action.valuation, safe ? 'the valuation cap' : 'the valuation'),
        discount: safe ? discount(action.discount ?? previous?.discount) : null,
        minimum: dollars(action.minimum, 'the minimum reservation'),
    };
    if (result.minimum > result.target) throw new Error('The minimum reservation cannot exceed the target.');
    return result;
}

function find(items, id, label) {
    const item = items.find(item => item.id === id);
    if (!item) throw new Error(`This ${label} could not be found.`);
    return item;
}

function requireOpen(round) {
    if (round.status !== 'open') throw new Error('This round is not open.');
}

function applyToRound(round, action) {
    switch (action.type) {
        case 'edit': {
            const updated = terms(action, round);
            if (round.people.some(person => person.amount > 0 && person.amount < updated.minimum)) {
                throw new Error('The new minimum exceeds an existing reservation.');
            }
            Object.assign(round, updated);
            return;
        }
        case 'status':
            if (action.status !== 'open' && !(action.status === 'closed' && round.status !== 'draft')) {
                throw new Error('Open a draft before closing it. A published round cannot return to draft.');
            }
            round.status = action.status;
            return;
        case 'request': {
            requireOpen(round);
            const fullName = name(action.name, 'your name');
            const email = emailAddress(action.email);
            if (!round.people.some(person => person.email === email)) {
                const id = crypto.randomUUID();
                round.people.unshift(investor(id, fullName, email));
            }
            return;
        }
    }

    const person = find(round.people, action.personId, 'investor');
    if (action.type === 'access') {
        if (!['approved', 'declined'].includes(action.status)) throw new Error('Please approve or decline this request.');
        person.status = action.status;
        if (person.status === 'declined') {
            person.amount = 0;
            person.note = '';
        }
        return;
    }

    if (person.status !== 'approved') throw new Error('Approved access is required for this round.');
    switch (action.type) {
        case 'reserve': {
            requireOpen(round);
            const amount = dollars(action.amount, 'your reservation');
            if (amount < round.minimum) {
                throw new Error(`The minimum reservation is $${round.minimum.toLocaleString('en-US')}.`);
            }
            person.amount = amount;
            person.note = text(action.note, 'your note', 1000, false);
            total(round);
            return;
        }
        case 'withdraw':
            person.amount = 0;
            person.note = '';
            return;
        case 'ask':
            requireOpen(round);
            person.questions.push({
                id: `${person.id}-question-${person.questions.length + 1}`,
                text: text(action.text, 'your question', 2000),
                answer: '',
            });
            return;
        case 'answer': {
            const question = find(person.questions, action.questionId, 'question');
            question.answer = text(action.answer, 'your answer', 2000);
            return;
        }
        default:
            throw new Error('Unknown fundraising action.');
    }
}

export function change(state, action) {
    const next = structuredClone(state);
    if (action.type === 'create') {
        next.rounds.unshift({
            id: `round-${next.rounds.length + 1}`,
            ...terms(action),
            status: 'draft',
            people: [],
        });
    } else {
        applyToRound(find(next.rounds, action.roundId, 'round'), action);
    }
    return next;
}
