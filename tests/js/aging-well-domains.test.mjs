// Run from the repository root with node --test tests/js/aging-well-domains.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { domains } from '../../resources/aging-well/modules/domains.js';
import {
    activeFollow, age, attention, blank, chapters, example, findings, fullFindings, itemFor, neededChecks,
    prune, readState, reportStep, roles, snapshot, taskRows, tracked,
} from '../../resources/aging-well/modules/model.js';

// Order also determines the chapter, the edit link and the meaning of historical snapshots.
const groups = [
    'goals choice identity dependents network change',
    'health team discharge medicines skilled senses',
    'bathing toilet mobility falls food night',
    'memory routines mood substances connection purpose',
    'meals upkeep driving layout digital emergency',
    'bills coverage benefits documents pressure wishes',
    'help caregiver backup hiring housing living',
];
const priorities = ['danger', 'urgent', 'gap', 'help', 'unknown', 'ok'];
const byId = id => domains.find(d => d.id === id);
const answer = (id, code, more = {}) => itemFor(byId(id), { code, more });
const asValue = (field, value) => field.multi ? [value] : value;
const unique = values => assert.equal(new Set(values).size, values.length, values.join(', '));

function checkAdvice(item) {
    for (const key of ['action', 'why', 'ask']) {
        assert.equal(typeof item[key], 'string', key);
        assert.ok(item[key].trim().length > 0, key);
    }
}

function prerequisites(domain, field) {
    if (!field.ifAnswer) return {};
    const [id, value] = field.ifAnswer;
    const parent = domain.follow.slice(0, domain.follow.indexOf(field)).find(f => f.id === id);
    assert.ok(parent, domain.id + ' depends on an earlier question ' + id);
    assert.ok(parent.options.includes(value), value);
    assert.ok(field.when.every(code => parent.when.includes(code)), field.id);
    return { ...prerequisites(domain, parent), [id]: asValue(parent, value) };
}

test('There are seven ordered groups of six distinct assessment domains', () => {
    assert.equal(chapters.length, groups.length);
    assert.deepEqual(domains.map(d => d.id), groups.join(' ').split(' '));
    for (const key of ['title', 'question', 'selfQuestion', 'action', 'strength', 'why', 'ask']) {
        unique(domains.map(d => d[key]));
        assert.ok(domains.every(d => d[key]?.trim()));
    }
    for (const id of ['pressure', 'substances', 'mood', 'bills', 'coverage', 'benefits', 'documents', 'wishes', 'caregiver']) {
        assert.ok(byId(id).private, id);
    }
});

test('All answers, including unsure and skip, have distinct meanings and valid report output', () => {
    for (const d of domains) {
        const codes = d.choices.map(([code]) => code);
        unique(codes);
        unique(d.choices.map(c => c[1]));
        // Even without optional details, each substantive choice should provide its own
        // action and conversation prompt, not just change a status label.
        const plans = codes.map(code => answer(d.id, code)).filter(tracked);
        unique(plans.map(item => item.action));
        unique(plans.map(item => item.ask));
        assert.ok(!codes.includes('skip') && codes.includes('ok') && codes.includes('unknown'), d.id);
        for (const code of Object.keys(d.overrides ?? {})) {
            assert.ok(codes.includes(code), d.id + '.' + code);
            checkAdvice(d.overrides[code]);
        }
        assert.equal(itemFor(d).status, 'blank');
        assert.equal(answer(d.id, 'skip').status, 'skip');
        assert.equal(tracked(answer(d.id, 'skip')), false);
        assert.equal(answer(d.id, 'unknown').ask, d.question);
        assert.equal(tracked(answer(d.id, 'unknown')), true);
        assert.equal(tracked(answer(d.id, 'ok')), false);
        for (const [code, label, status] of d.choices) {
            assert.ok(priorities.includes(status), status);
            const item = answer(d.id, code);
            assert.equal(item.status, status);
            assert.equal(item.label, label);
            assert.equal(item.private, !!d.private);
            checkAdvice(item);
            assert.equal(attention(item), ['danger', 'urgent'].includes(status));
            if (status === 'danger') {
                assert.match(item.action, /911/);
                assert.deepEqual(activeFollow(d, { code, more: {} }), []);
            }
        }
    }
});

test('Unsure answers keep the original question in the reader’s voice throughout the report', () => {
    const state = blank();
    for (const d of domains) {
        assert.match(d.selfQuestion, /\byou.*\?$/i);
        assert.match(d.question, /\?$/);
        assert.notEqual(d.selfQuestion, d.question);
        state.answers[d.id] = { code: 'unknown', more: {} };
    }
    for (const [role] of roles) {
        state.profile.role = role;
        const questions = domains.map(d => role === 'self' ? d.selfQuestion : d.question);
        const items = findings(state);
        assert.deepEqual(items.map(i => i.question), questions);
        assert.deepEqual(items.map(i => i.ask), questions);
    }
});

test('Every follow-up and every option is reachable and disappears outside its branch', () => {
    for (const d of domains) {
        assert.ok(d.follow.length >= 2, d.id);
        unique(d.follow.map(f => f.id));
        for (const f of d.follow) {
            unique(f.options);
            unique(f.when);
            assert.ok(f.when.length && f.options.length >= 2 && f.label.trim(), d.id + '.' + f.id);
            for (const code of f.when) {
                const base = answer(d.id, code);
                assert.notEqual(base.status, 'blank', code);
                const a = { code, more: prerequisites(d, f) };
                assert.ok(activeFollow(d, a).includes(f), d.id + '.' + f.id);
                for (const value of f.options) {
                    assert.ok(typeof value === 'string' && value.trim());
                    a.more[f.id] = asValue(f, value);
                    const item = itemFor(d, a);
                    assert.ok(item.details.some(detail => detail.label === f.label && detail.value === value));
                    assert.ok(priorities.indexOf(item.status) <= priorities.indexOf(base.status));
                    if (item.action !== base.action) {
                        assert.ok(d.rules?.some(r => r.status === item.status && r.action === item.action), d.id + '.' + code);
                    }
                }
                if (f.ifAnswer) {
                    delete a.more[f.ifAnswer[0]];
                    assert.ok(!activeFollow(d, a).includes(f));
                    prune(d, a);
                    assert.ok(!Object.hasOwn(a.more, f.id));
                }
                a.code = 'unknown';
                prune(d, a);
                assert.deepEqual(a.more, {});
            }
        }
    }
});

test('Every recommendation rule can change the report through a visible answer', () => {
    for (const d of domains) {
        for (const r of d.rules ?? []) {
            const f = d.follow.find(f => f.id === r.field);
            assert.ok(f?.options.includes(r.value), d.id + '.' + r.field);
            checkAdvice(r);
            assert.ok(priorities.includes(r.status));
            const more = { ...prerequisites(d, f), [r.field]: asValue(f, r.value) };
            assert.ok(f.when.some(code => {
                const item = answer(d.id, code, more);
                return item.action === r.action && item.action !== answer(d.id, code).action
                    && item.why === r.why && item.ask === r.ask;
            }), d.id + '.' + r.field + ' ' + r.value);
        }
    }
});

test('Lower-priority details never replace advice for a more pressing problem', () => {
    for (const [id, code, more] of [
        ['coverage', 'none', { topic: ['Care at home'], home: 'Personal care only' }],
        ['benefits', 'pending', { check: ['Long-term care insurance', 'Medicaid home services'] }],
        ['documents', 'disagree', { area: ['Routine bill help', 'Health care representative'] }],
    ]) {
        const base = answer(id, code);
        const detail = answer(id, code, more);
        assert.equal(detail.details.length, Object.keys(more).length, id);
        for (const key of ['status', 'action', 'why', 'ask']) assert.equal(detail[key], base[key], id);
    }
});

test('When several rules match, the highest priority decides both the status and the advice', () => {
    for (const [id, code, more, field, value] of [
        ['dependents', 'ready', { duties: ['Health tasks'], access: 'Access needs arranging' }, 'access', 'Access needs arranging'],
        ['toilet', 'covered', { step: ['Getting supplies'], when: 'Overnight' }, 'step', 'Getting supplies'],
        ['help', 'change', { gaps: ['Unpredictable times'], type: ['Skilled care'] }, 'gaps', 'Unpredictable times'],
    ]) {
        const domain = byId(id);
        const rule = domain.rules.find(r => r.field === field && r.value === value);
        for (const rules of [domain.rules, [...domain.rules].reverse()]) {
            const detail = itemFor({ ...domain, rules }, { code, more });
            assert.equal(detail.details.length, Object.keys(more).length, id);
            for (const key of ['status', 'action', 'why', 'ask']) assert.equal(detail[key], rule[key], id);
        }
    }
});

test('Emergency, time-sensitive, private and uncertain findings remain distinguishable', () => {
    for (const [id, code] of [
        ['change', 'sudden'], ['health', 'emergency'], ['senses', 'sudden'], ['falls', 'now'],
        ['food', 'choking'], ['memory', 'sudden'], ['routines', 'missing'], ['mood', 'danger'],
        ['substances', 'danger'], ['emergency', 'danger'], ['pressure', 'danger'],
    ]) assert.equal(answer(id, code).status, 'danger', id);
    assert.match(answer('medicines', 'extra').action, /1-800-222-1222/);
    assert.match(answer('pressure', 'neglect').action, /protective services/i);
    assert.equal(answer('discharge', 'planning', { start: 'Ordered but no time yet' }).status, 'urgent');
    assert.equal(answer('night', 'covered', { response: 'No one confirmed' }).status, 'urgent');
    assert.equal(answer('bathing', 'hands', { cover: 'No one available' }).status, 'urgent');
    assert.equal(answer('falls', 'fall', { effect: 'Injury not assessed', where: ['Bathroom'] }).status, 'urgent');
    assert.equal(answer('coverage', 'deadline', { topic: ['Care at home'] }).action, answer('coverage', 'deadline').action);
    const suppressed = answer('layout', 'ok', { bath: ['High tub edge'] });
    assert.equal(suppressed.status, 'ok');
    assert.deepEqual(suppressed.details, []);
    assert.equal(answer('layout', 'ok', { alarm: 'Missing or not working' }).status, 'urgent');
});

test('June’s example survives reopening with the same recommendations, privacy flags and checklist', () => {
    const source = example();
    const s = readState(JSON.parse(JSON.stringify(source)));
    assert.deepEqual(s.answers, source.answers);
    assert.equal(s.step, reportStep);
    assert.equal(s.profile.name, 'June');
    assert.equal(age(s.profile.birth), 79);
    const items = findings(s);
    assert.equal(items.length, 42);
    assert.deepEqual(items, findings(source));
    assert.deepEqual(snapshot(s).statuses, items.map(i => i.status));
    assert.equal(items.find(i => i.id === 'bathing').status, 'gap');
    assert.match(items.find(i => i.id === 'driving').action, /return ride/i);
    assert.match(items.find(i => i.id === 'layout').action, /tub/i);
    assert.ok(items.find(i => i.id === 'caregiver').private);
    const checks = neededChecks(s.profile).map(row => row[0]);
    assert.ok(checks.includes('bath') && checks.includes('solo'));
    const tasks = taskRows(s, items, { actions: [] });
    assert.ok(tasks.some(row => row.id === 'bathing' && s.track[row.key]?.owner === 'Tess'));
    assert.ok(tasks.some(row => row.id === 'caregiver' && row.private));
});

test('Imported answers cannot introduce extra text, invalid dates or hidden branch data', () => {
    const raw = blank();
    raw.profile = { role: 'self', state: 'Ohio', county: 'Wake', relationship: 'Relative' };
    raw.answers.layout = { code: 'barrier', more: { areas: ['Kitchen'], bath: ['High tub edge'], forged: 'arbitrary text' } };
    const restored = readState(raw);
    assert.deepEqual(restored.answers.layout.more, { areas: ['Kitchen'] });
    assert.equal(restored.profile.county, undefined);
    assert.equal(restored.profile.relationship, undefined);
    for (const birth of ['2030-02-31', '1944-13-01', '1944-04-31', '0000-01-01']) {
        assert.throws(() => readState({ ...raw, profile: { ...raw.profile, birth } }));
    }
    for (const bad of [
        { code: 'bogus', more: {} },
        { code: 'barrier', more: { areas: 'Kitchen' } },
        { code: 'barrier', more: { areas: ['<img>'] } },
        { code: 'ok', more: { alarm: ['Yes'] } },
    ]) assert.throws(() => readState({ ...raw, answers: { layout: bad } }));
});

test('Private details can raise a priority on the dashboard without changing the shareable answer',()=>{
    const state=example();
    state.answers.medicines={code:'ok',more:{}};
    state.medical.medicines.records[0].supply='short';
    const items=findings(state);
    const summary=fullFindings(state,items);
    const index=items.findIndex(i=>i.id==='medicines');
    assert.equal(items[index].status,'ok');
    assert.equal(summary[index].status,'urgent');
    assert.equal(snapshot(state).statuses[index],'urgent');
    assert.equal(summary[index].private,true);
    assert.match(summary[index].action,/pharmacy/);
    assert.equal(taskRows(state,items,{actions:[]}).filter(t=>t.id==='medical-refill').length,1);
    state.medical.medicines.records[0].supply='enough';
    assert.equal(snapshot(state).statuses[index],'ok');
});
