import assert from 'node:assert/strict';
import test from 'node:test';
import { change, seed as initialState, restore, total } from '../../resources/investors/model.js';

const terms = { name: 'Seed', target: 500000, valuation: 7500000, minimum: 25000 };
const request = { type: 'request', name: ' Alma   Davis ', email: ' Alma.Davis@Example.COM ' };
const alex = { roundId: 'first', personId: 'alex' };
const reserve = { ...alex, type: 'reserve', amount: 10000, note: ' Please follow up. ' };
const close = { type: 'status', roundId: 'first', status: 'closed' };

test('the initial round contains no fictional commitments or contacts', () => {
    const [round] = initialState().rounds;
    assert.deepEqual([round.status, round.target, round.valuation, round.minimum], ['open', 350000, 8000000, 10000]);
    assert.equal(round.instrument, 'post-money-safe');
    assert.equal(round.discount, 20);
    assert.deepEqual(round.people, []);
    assert.equal(total(round), 0);
});

function seed() {
    const state = initialState();
    for (const [id, amount] of [['alex', 0], ['riley', 140000]]) {
        state.rounds[0].people.push({ id, name: id, email: id + '@example.com', status: 'approved', amount, note: '', questions: [] });
    }
    return state;
}

test('upgrading a saved browser preview keeps custom terms, round state and activity', () => {
    let saved = change(change(seed(), reserve), { ...alex, type: 'ask', text: 'Can we meet?' });
    saved = change(change(saved, close), { type: 'create', ...terms });
    for (const round of saved.rounds) {
        delete round.instrument;
        delete round.discount;
    }
    saved.rounds[1].valuation = 6000000;
    const restored = restore(saved);
    const [draft, first] = restored.rounds;
    assert.equal(draft.instrument, 'valuation');
    assert.equal(draft.valuation, terms.valuation);
    assert.equal(first.status, 'closed');
    assert.deepEqual(first.people, saved.rounds[1].people);
    assert.equal(first.valuation, 8000000);
    assert.equal(first.discount, 20);
    saved.rounds[1].valuation = 9200000;
    assert.equal(restore(saved).rounds[1].valuation, 9200000);
    const edited = change(restored, { ...first, type: 'edit', roundId: 'first', valuation: 6000000, discount: 0 });
    assert.deepEqual(restore(edited), edited);
    assert.equal(edited.rounds[1].discount, 0);
});

test('SAFE discounts accept decimal percentages and stay specific to each round', () => {
    const action = { type: 'create', ...terms, instrument: 'post-money-safe' };
    for (const discount of ['', -1, 100, '20%', '0.001', '5e1', undefined]) {
        assert.throws(() => change(seed(), { ...action, discount }), /discount/);
    }
    const state = change(seed(), { ...action, discount: '12.5' });
    assert.deepEqual(state.rounds.map(r => r.discount), [12.5, 20]);
    const updated = change(state, { ...terms, type: 'edit', roundId: state.rounds[0].id, instrument: 'valuation' });
    assert.equal(updated.rounds[0].discount, null);
});

test('a draft stays private until opened and requests are scoped to a round', () => {
    const original = seed();
    let state = change(original, { type: 'create', ...terms, target: '500000' });
    const [round] = state.rounds;
    assert.equal(round.status, 'draft');
    assert.equal(round.target, 500000);
    assert.deepEqual(round.people, []);
    const roundId = round.id;
    assert.throws(() => change(state, { ...request, roundId }), /not open/);
    assert.throws(() => change(state, { ...close, roundId }), /draft/);
    state = change(state, { type: 'status', roundId, status: 'open' });
    assert.throws(() => change(state, { ...reserve, roundId }), /investor/);
    state = change(state, { ...request, roundId, email: 'alex@example.com' });
    assert.equal(state.rounds[0].people[0].status, 'pending');
    assert.equal(total(state.rounds[0]), 0);
    assert.deepEqual(state.rounds[1], original.rounds[0]);
    assert.deepEqual(original, seed());
});

test('requesting again preserves the original investor, decision and reservation', () => {
    const submit = { ...request, roundId: 'first' };
    let state = change(seed(), submit);
    const person = state.rounds[0].people[0];
    assert.equal(person.name, 'Alma Davis');
    assert.equal(person.email, 'alma.davis@example.com');
    assert.equal(person.status, 'pending');
    const reservation = { ...reserve, personId: person.id };
    const decision = { type: 'access', roundId: 'first', personId: person.id };
    assert.throws(() => change(state, reservation), /Approved/);
    assert.throws(() => change(state, { ...reservation, type: 'ask', text: 'Question?' }), /Approved/);
    assert.throws(() => change(state, { ...decision, status: 'unknown' }), /approve or decline/);
    state = change(state, { ...decision, status: 'approved' });
    state = change(state, reservation);
    const repeated = change(state, { ...submit, name: 'Someone else', email: 'alma.davis@example.com' });
    assert.notEqual(repeated, state);
    assert.deepEqual(repeated, state);
    state = change(state, { ...decision, status: 'declined' });
    assert.equal(total(state.rounds[0]), 140000);
    assert.equal(state.rounds[0].people[0].note, '');
    assert.throws(() => change(state, reservation), /Approved/);
    assert.deepEqual(change(state, submit), state);
});

test('reservations replace the previous amount and can exceed the round target', () => {
    const original = seed();
    const state = change(original, { ...reserve, amount: '10000' });
    const increased = change(state, { ...reserve, amount: 300000 });
    assert.equal(total(original.rounds[0]), 140000);
    assert.equal(total(state.rounds[0]), 150000);
    assert.equal(state.rounds[0].people.find(person => person.id === 'alex').note, 'Please follow up.');
    assert.equal(total(increased.rounds[0]), 440000);
    assert.throws(() => change(state, { ...reserve, amount: 9999 }), /\$10,000/);
    assert.throws(() => change(state, { ...reserve, amount: Number.MAX_SAFE_INTEGER }), /too large/);
    assert.throws(() => change(state, { ...reserve, note: 'x'.repeat(1001) }), /1000/);
});

test('editing round terms keeps reservations valid and preserves investor history', () => {
    const state = change(seed(), reserve);
    const edit = { type: 'edit', roundId: 'first', ...terms };
    assert.throws(() => change(state, edit), /existing reservation/);
    const updated = change(state, { ...edit, minimum: 5000 });
    assert.equal(updated.rounds[0].name, 'Seed');
    assert.equal(updated.rounds[0].minimum, 5000);
    assert.equal(updated.rounds[0].status, 'open');
    assert.deepEqual(updated.rounds[0].people, state.rounds[0].people);
});

test('closing stops new activity but keeps withdrawals possible, reopening restores access', () => {
    const closed = change(change(seed(), reserve), close);
    assert.equal(total(closed.rounds[0]), 150000);
    for (const action of [reserve, request, { ...alex, type: 'ask', text: 'Question?' }]) {
        assert.throws(() => change(closed, { ...action, roundId: 'first' }), /not open/);
    }
    assert.throws(() => change(closed, { ...close, status: 'draft' }), /draft/);
    const withdrawn = change(closed, { ...alex, type: 'withdraw' });
    assert.equal(total(withdrawn.rounds[0]), 140000);
    assert.equal(withdrawn.rounds[0].people.find(person => person.id === 'alex').note, '');
    const reopened = change(withdrawn, { ...close, status: 'open' });
    assert.equal(total(change(reopened, reserve).rounds[0]), 150000);
});

test('questions stay with the investor and a founder may reply after closing', () => {
    const ask = { ...alex, type: 'ask', text: ' What are the milestones? ' };
    const asked = change(seed(), ask);
    const questions = state => state.rounds[0].people.find(person => person.id === 'alex').questions;
    const [question] = questions(asked);
    assert.equal(question.text, 'What are the milestones?');
    const answer = { ...alex, type: 'answer', questionId: question.id, answer: ' See the overview. ' };
    assert.throws(() => change(asked, { ...answer, personId: 'riley' }), /question/);
    assert.throws(() => change(asked, { ...answer, answer: ' ' }), /answer/);
    assert.throws(() => change(asked, { ...ask, text: 'x'.repeat(2001) }), /2000/);
    const answered = change(change(asked, close), answer);
    assert.equal(questions(answered)[0].answer, 'See the overview.');
    assert.equal(question.answer, '');
});

test('invalid input cannot change the original state', () => {
    const state = seed();
    const create = { type: 'create', ...terms };
    for (const amount of [0, -1, 15000.25, NaN, Infinity, '10k', '2e5', '', true, Number.MAX_SAFE_INTEGER + 1]) {
        assert.throws(() => change(state, { ...reserve, amount }), /whole dollars/);
        for (const key of ['target', 'valuation', 'minimum']) {
            assert.throws(() => change(state, { ...create, [key]: amount }), /whole dollars/);
        }
    }
    assert.throws(() => change(state, { ...create, minimum: 500001 }), /target/);
    assert.throws(() => change(state, { ...create, name: ' ' }), /name/);
    assert.throws(() => change(state, { ...request, roundId: 'first', name: 'x'.repeat(121) }), /120/);
    assert.throws(() => change(state, { ...request, roundId: 'first', email: 'a@@example.com' }), /email/);
    assert.throws(() => change(state, { ...request, roundId: 'unlisted' }), /round/);
    assert.deepEqual(state, seed());
});
