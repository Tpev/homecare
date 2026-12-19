import test from 'node:test';
import assert from 'node:assert/strict';
import { medicalActions, medicalSample, normalizeMedical } from '../../resources/aging-well/modules/medical.js';
import { blank, findings, readState, taskRows } from '../../resources/aging-well/modules/model.js';

test('legacy reviews and omitted fields create no invented medical facts or tasks',()=>{
    assert.deepEqual(normalizeMedical(),{});
    assert.deepEqual(normalizeMedical({team:{},medicines:{records:[]}}),{});
    assert.deepEqual(medicalActions({}),[]);
    assert.deepEqual(medicalActions({medical:{team:{pcp:'yes'},medicines:{takes:'yes'}}}),[]);
    assert.deepEqual(medicalActions({medical:{medicines:{takes:'none',allergy:'none'}}}),[]);
    const sample=medicalSample();
    assert.deepEqual(normalizeMedical(sample),sample);
    assert.deepEqual(medicalActions({medical:sample}),[]);
});

test('changing a parent removes only the private details that no longer apply',()=>{
    const sample=medicalSample();
    const team={
        ...sample.team,pcp:'clinic',emergency:'none',appointment:'waiting',
        backup:'Do not retain',backupPhone:'Do not retain'
    };
    const medicines={
        ...sample.medicines,takes:'none',helper:'Do not retain',
        allergy:'unsure',allergen:'Do not retain',reaction:'Do not retain'
    };
    const after=normalizeMedical({team,medicines});
    assert.equal(after.team.provider,undefined);
    assert.equal(after.team.practice,team.practice);
    assert.equal(after.team.visit,undefined);
    assert.equal(after.team.purpose,team.purpose);
    assert.equal(after.team.contactPhone,undefined);
    assert.equal(after.medicines.pharmacy,medicines.pharmacy);
    assert.equal(after.medicines.records,undefined);
    assert.equal(after.medicines.current,undefined);
    assert.doesNotMatch(JSON.stringify(after),/Do not retain/);
    const none=normalizeMedical(sample,{team:{code:'none'}});
    assert.equal(none.team.provider,undefined);
    assert.equal(none.team.practice,undefined);
    assert.deepEqual(none.team.specialists,sample.team.specialists);
    assert.deepEqual(normalizeMedical(sample,{team:{code:'skip'},medicines:{code:'skip'}}),{});
});

test('medical tasks use only explicit choices, stable IDs and no copied medical values',()=>{
    const medical={
        team:{pcp:'none',appointment:'call',emergency:'ask',conditions:'PRIVATE condition'},
        medicines:{
            takes:'yes',current:'changes',allergy:'unsure',pharmacy:'PRIVATE pharmacy',
            records:[{name:'PRIVATE name',supply:'check'},{name:'PRIVATE other',supply:'short'}]
        }
    };
    const actions=medicalActions({medical});
    assert.equal(actions.length,6);
    assert.equal(new Set(actions.map(x=>x.id)).size,actions.length);
    assert.ok(actions.every(x=>x.private && x.id.startsWith('medical-') && ['team','medicines'].includes(x.domain)));
    assert.deepEqual(actions.filter(x=>x.status==='urgent').map(x=>x.id),['medical-refill']);
    assert.doesNotMatch(JSON.stringify(actions),/PRIVATE/);
    const answers={medicines:{code:'refill',more:{supply:'May run out first'}}};
    assert.ok(!medicalActions({medical,answers}).some(x=>x.id==='medical-refill'));
    assert.equal(medicalActions({medical:{medicines:{takes:'unsure'}}})[0].status,'unknown');
});

test('the record accepts bounded text, discards empty rows and rejects malformed imports',()=>{
    const raw=JSON.parse('{"team":{"pcp":"yes","provider":"  A\\u202eB  ","__proto__":{"bad":1}},"medicines":{"takes":"yes","records":[{},{"dose":"  "},{"name":"A","bad":"drop me"}]}}');
    assert.deepEqual(normalizeMedical(raw),{team:{pcp:'yes',provider:'AB'},medicines:{takes:'yes',records:[{name:'A'}]}});
    for (const team of [{pcp:'constructor'},{provider:3,pcp:'yes'},{pcp:'yes',phone:'x'.repeat(33)},
        {specialists:{}},{specialists:Array(9).fill({})}]) {
        assert.throws(()=>normalizeMedical({team}));
    }
    for (const records of [[null],[[]],[{dose:1}],[{supply:'__proto__'}],[{name:'x'.repeat(81)}],Array(31).fill({})]) {
        assert.throws(()=>normalizeMedical({medicines:{takes:'yes',records}}));
    }
});

test('a saved review retains a private refill task only while the need still applies',()=>{
    const saved=blank();
    saved.profile.role='self';
    saved.answers={team:{code:'ok',more:{}},medicines:{code:'ok',more:{}}};
    saved.medical=medicalSample();
    saved.medical.medicines.records[0].supply='short';
    saved.track['medical-refill']={owner:'Tess',note:'Private note'};
    const restored=readState(JSON.parse(JSON.stringify(saved)));
    assert.deepEqual(restored.medical,saved.medical);
    assert.equal(restored.track['medical-refill'].note,'Private note');
    const actions=taskRows(restored,findings(restored),{actions:[]});
    const refill=actions.find(a=>a.key==='medical-refill');
    assert.ok(refill.private);
    assert.equal(refill.status,'urgent');
    assert.doesNotMatch(JSON.stringify(refill),/Private note|multivitamin|Village Pharmacy/);

    saved.answers.medicines.code='skip';
    const skipped=readState(saved);
    assert.equal(skipped.medical.medicines,undefined);
    assert.equal(skipped.track['medical-refill'],undefined);
    assert.deepEqual(skipped.medical.team,saved.medical.team);
});
