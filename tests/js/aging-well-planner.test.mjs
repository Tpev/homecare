import test from 'node:test';
import assert from 'node:assert/strict';
import { normalizePlan, planStats } from '../../resources/aging-well/modules/planner.js';
import { age, blank, example, findings, neededChecks, readState, taskRows } from '../../resources/aging-well/modules/model.js';
import { onDay } from '../../resources/aging-well/modules/ui.js';

const visit = { name:'Shower', period:'morning', kind:'hands', days:[1, 4], minutes:45, coverage:'open' };
const ride = { name:'Choir', period:'evening', kind:'ride', days:[3], minutes:20, coverage:'check' };
const weekend = { ...visit, coverage:'family', days:[5], helper:'Tess' };
const quote = { base:2100, limit:2700, rate:30, highRate:30, minimum:2, highMinimum:3, residence:3950, extras:750 };
const calculate = (tasks, extra = {}) => planStats({ plan:{ ...quote, tasks, ...extra } });

test('sample review maps two open mornings and an uncertain ride, priced separately', () => {
    const s = readState(JSON.parse(JSON.stringify(example())));
    const items = findings(s);
    const stats = planStats(s, items);
    assert.equal(stats.open, 2);
    assert.equal(stats.check, 1);
    assert.equal(stats.weeklyMinutes, 110);
    assert.equal(stats.fill.excluded, 1);
    assert.deepEqual(stats.billedHours, [4, 6]);
    assert.deepEqual(stats.monthly, [520, 780]);
    assert.deepEqual(stats.fill.total, [2620, 2880]);
    assert.deepEqual(stats.actions.map(t => t.id), ['plan-open', 'plan-quote']);
    assert.equal(stats.summary.includes('Pat'), false);
    assert.equal(stats.summary.includes('$'), false);
    const tasks = taskRows(s, items, stats);
    assert.equal(tasks.filter(t => t.key.startsWith('plan-')).length, 2);
});

test('one unpaid visit changes the price only after agreement', () => {
    const other = { ...visit, days:[1] };
    const pending = calculate([{ ...weekend, coverage:'check' }, other]);
    assert.deepEqual(pending.fill.total, [2620, 2880]);
    const agreed = calculate([weekend, other]);
    assert.deepEqual(agreed.fill.total, [2360, 2490]);
    assert.deepEqual(agreed.replace.total, [2620, 2880]);
    assert.equal(agreed.fragile, 1);
    assert.equal(agreed.reserve.total, 1);
    // The existing paid service is already included in the monthly household base.
    assert.deepEqual(calculate([{ ...weekend, coverage:'paid' }]).replace.total, [2100, 2100]);
});

test('48-hour stress test combines the same helper across Sunday and Monday', () => {
    const overlap = calculate([
        { ...weekend, days:[6], backup:' TESS ', hasBackup:true },
        { ...weekend, days:[0], helper:'tess' },
        { ...weekend, days:[5], helper:'Chris' },
        ride,
    ]);
    assert.equal(overlap.reserve.day, 6);
    assert.equal(overlap.reserve.next, 0);
    assert.equal(overlap.reserve.total, 2);
    assert.equal(overlap.fragile, 3);
    assert.equal(calculate([{ ...weekend, backup:'Sam', hasBackup:true }]).reserve, null);
    assert.equal(calculate([{ ...weekend, backup:'Sam', hasBackup:false }]).reserve.total, 1);
    assert.equal(calculate([{ ...weekend, backup:'', hasBackup:true }]).reserve.total, 1);
});

test('missing visit details do not produce a misleading $0 total', () => {
    const unknown = calculate([{ ...visit, minutes:null }]);
    assert.equal(unknown.weeklyMinutes, 0);
    assert.equal(unknown.missing, 2);
    assert.equal(unknown.billedHours, null);
    assert.equal(unknown.monthly, null);
    assert.equal(unknown.fill.total, null);
    for (const task of [{ ...visit, days:[] }, { ...visit, period:'' }]) {
        const unscheduled = calculate([task]);
        assert.equal(unscheduled.visits, 0);
        assert.equal(unscheduled.unplaced, 1);
        assert.equal(unscheduled.monthly, null);
    }
    assert.equal(calculate([visit], { highRate:25 }).monthly, null);
    assert.equal(calculate([visit], { highMinimum:1 }).monthly, null);
    assert.equal(calculate([visit], { minimum:undefined }).monthly, null);
    assert.equal(calculate([visit], { rate:null }).monthly, null);
    assert.equal(calculate([visit], { base:null }).fill.total, null);
});

test('each additional visit uses the longer of actual time or the quoted minimum', () => {
    const noMinimum = calculate([visit], { minimum:0, highMinimum:null });
    assert.deepEqual(noMinimum.monthly, [195, 195]);
    const short = calculate([visit], { rate:10, highRate:10, minimum:0.25, highMinimum:1 });
    assert.deepEqual(short.monthly, [65, 86.67]);
    const mixed = calculate([visit, { ...visit, minutes:180, days:[3] }]);
    assert.deepEqual(mixed.billedHours, [7, 9]);
    assert.deepEqual(mixed.monthly, [910, 1170]);
    // One-time changes, moving costs and spending limits are separate from recurring charges.
    assert.deepEqual(calculate([visit], { repairs:800, move:2300, limit:100 }).fill.total, [2620, 2880]);
});

test('unpredictable support, skilled tasks and rides require separate quotes', () => {
    const variable = calculate([{ ...visit, kind:'response', period:'night' }, { ...visit, kind:'skilled' }, ride]);
    assert.equal(variable.visits, 5);
    assert.equal(variable.variable, 2);
    assert.equal(variable.weeklyMinutes, 110);
    assert.equal(variable.fill.excluded, 3);
    assert.deepEqual(variable.monthly, [0, 0]);
    assert.equal(variable.open, 4);
    assert.equal(variable.check, 1);
});

test('planner import bounds text, arrays, numbers and enums and discards unknown keys', () => {
    const untrusted = {
        tasks:[null, [], {
            kind:'__proto__', coverage:'constructor', minutes:-4, period:'night',
            days:[2, -1, 2, 7, '1', 9, 4], name:'x'.repeat(100), helper:'e'.repeat(100),
        }],
        rate:Infinity, highRate:'22.5', highMinimum:[], minimum:null, extras:'', base:'0', repairs:-99, constructor:'anything',
    };
    const p = normalizePlan(untrusted);
    assert.deepEqual(p.tasks[0].days, [2, 4]);
    assert.equal(p.tasks[0].name.length, 60);
    assert.equal(p.tasks[0].helper.length, 35);
    assert.equal(p.tasks[0].coverage, 'open');
    assert.equal(p.tasks[0].kind, 'hands');
    assert.equal(p.tasks[0].minutes, null);
    assert.equal(p.rate, null);
    assert.equal(p.highRate, 22.5);
    assert.equal(p.highMinimum, null);
    assert.equal(p.extras, null);
    assert.equal(p.base, 0);
    assert(!Object.hasOwn(p, 'constructor'));
    assert.deepEqual(p, normalizePlan(p));
    assert.equal(normalizePlan({ tasks:Array(50).fill(visit) }).tasks.length, 30);
});

test('planning prompts respect answered domains and privacy', () => {
    assert.equal(planStats({}).visits, 0);
    assert.deepEqual(planStats({}).actions, []);
    assert.equal(planStats({}, [{ id:'bathing', status:'gap' }]).actions[0].id, 'plan-verify');
    assert.deepEqual(planStats({}, [{ id:'bathing', status:'gap', private:true }]).actions, []);
    assert.deepEqual(planStats({}, [{ id:'bathing', status:'skip' }]).actions, []);
    assert.deepEqual(planStats({}, [{ id:'network', status:'gap', details:[{ value:'Discuss privately first' }] }]).actions, []);
});

test('profile role, location and house answers determine which details survive a reopened file', () => {
    const state = blank();
    state.step = 2;
    state.profile = {
        role:'other', seen:'Never visited', relationship:'Adult child', concern:'Ask about the stairs',
        state:'North Carolina', county:'Wake', entry:'One or two steps', rail:'Missing or loose',
        tenure:'Rent', permission:'Permission needed', livesWith:'Lives alone', pet:'Need a backup',
    };
    const other = readState(state);
    assert.equal(other.profile.county, 'Wake');
    assert.equal(other.profile.concern, 'Ask about the stairs');
    assert.deepEqual(neededChecks(other.profile).map(row => row[0]), ['entry', 'permission', 'solo', 'care', 'remote']);
    Object.assign(state.profile, { role:'self', state:'Virginia', entry:'Step-free', tenure:'Own' });
    const self = readState(state);
    for (const key of ['seen', 'relationship', 'concern', 'county', 'rail', 'permission']) {
        assert.equal(Object.hasOwn(self.profile, key), false, key);
    }
    assert.deepEqual(neededChecks(self.profile).map(row => row[0]), ['solo', 'care']);
});

test('birth date is optional and must be a real adult date', () => {
    const state = blank();
    state.profile.role = 'together';
    assert.equal(age(readState(state).profile.birth), null);
    state.profile.birth = '1955-01-01';
    assert.equal(age(readState(state).profile.birth), new Date().getFullYear() - 1955);
    for (const birth of ['1955-02-29', '1800-01-01', onDay(), onDay(1)]) {
        state.profile.birth = birth;
        assert.throws(() => readState(state));
    }
});
