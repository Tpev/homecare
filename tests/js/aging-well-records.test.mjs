import test from 'node:test';
import assert from 'node:assert/strict';
import { normalizeRecords, recordActions, recordsSample } from '../../resources/aging-well/modules/records.js';

const tasks = records => recordActions({records});
const ids = records => tasks(records).map(a=>a.id);

test('legacy drafts, unexpected properties and malformed data cannot create tasks or arbitrary fields',()=>{
    for (const raw of [undefined, null, [], 'test', 5]) assert.deepEqual(normalizeRecords(raw),{});
    const raw=JSON.parse('{"__proto__":{"bad":true},"coverage":{"insurer":"Office","access":"invented","planID":"123"},"documents":{"will":false,"healthAgent":["Not sure"]}}');
    assert.deepEqual(normalizeRecords(raw),{coverage:{insurer:'Office'}});
    assert.equal({}.bad,undefined);
    assert.deepEqual(tasks({}),[]);
    assert.deepEqual(normalizeRecords({coverage:{insurer:'X'.repeat(1000),memberPhone:'\u0000\u202e555-0199'}}),{coverage:{insurer:'X'.repeat(65),memberPhone:'555-0199'}});
});

test('hidden and skipped answers are pruned on restore and do not produce a private action',()=>{
    const r=recordsSample();
    assert.deepEqual(normalizeRecords(r,{coverage:{code:'skip'},benefits:{code:'skip'},documents:{code:'skip'}}),{});
    assert.deepEqual(normalizeRecords({coverage:{network:'Need to check',insurer:'Hidden',memberPhone:'Hidden'}},{coverage:{code:'none'}}),{});
    const hidden={
        coverage:{prescriptions:'No prescriptions now',refill:'Already out',drugPlan:'Secret'},
        benefits:{policy:'No policy',claim:'Denied or ending',waiting:'Calendar days',days:'60',interim:'Essential help missing now'},
        documents:{will:'No will yet',original:'With a lawyer',executor:'No longer available',executorName:'Secret',healthName:'Secret',backup:'Need to ask'}
    };
    assert.deepEqual(normalizeRecords(hidden),{
        coverage:{prescriptions:'No prescriptions now'},benefits:{policy:'No policy'},documents:{will:'No will yet'}
    });
    assert.deepEqual(ids(hidden),['record-will']);
});

test('a prescription gap is urgent only if reported, and a denied claim has a separate next step',()=>{
    for (const issue of ['Cost is a barrier','Approval or exception needed','Pharmacy or refill issue','No drug coverage']) {
        const coverage={prescriptions:issue,refill:'Already out'};
        assert.equal(tasks({coverage})[0].status,'urgent');
        assert.equal(tasks({coverage:{...coverage,refill:'Yes'}})[0].status,'gap');
    }
    const benefits={policy:'Long-term care policy',claim:'Denied or ending',waiting:'Days of eligible care',days:'90',interim:'Essential help missing now'};
    const actions=tasks({benefits});
    assert.deepEqual(actions.filter(a=>a.status==='urgent').map(a=>a.id),['record-claim-decision','record-interim']);
    assert.match(actions.find(a=>a.id==='record-wait').ask,/visits qualify/);
    benefits.waiting='Calendar days';
    assert.match(tasks({benefits}).find(a=>a.id==='record-wait').ask,/what starts/i);
    benefits.waiting='No wait confirmed';
    assert.deepEqual(ids({benefits}),['record-claim-decision']);
});

test('waiting periods do not turn incomplete answers into invented terms or repeat the interim care question',()=>{
    const benefits={policy:'Long-term care policy',waiting:'Calendar days',days:'90',interim:'Essential help missing now'};
    const answers={benefits:{code:'pending',more:{access:'Yes'}}};
    assert.deepEqual(normalizeRecords({benefits},answers),{benefits:{policy:benefits.policy,waiting:benefits.waiting,days:'90'}});
    assert.deepEqual(recordActions({records:{benefits},answers}).map(a=>a.id),['record-wait']);
    for (const days of ['-1','1.5','90 days','12345','1\u00002',0]) {
        assert.equal(normalizeRecords({benefits:{...benefits,days}}).benefits.days,undefined);
    }
});

test('pending insurance applications and claims ask for distinct updates, without assuming coverage',()=>{
    const records={
        coverage:{applying:'Check a pending decision'},
        benefits:{policy:'Life policy with care benefits',setting:'Not sure',claim:'Waiting for a decision',provider:'Need to check'}
    };
    const answers={coverage:{code:'none'}};
    assert.deepEqual(recordActions({answers,records}).map(a=>[a.id,a.status]),[
        ['record-application','help'],['record-claim-update','help'],['record-setting','unknown'],['record-provider','unknown']
    ]);
    assert.ok(!ids(records).includes('record-application'));
});

test('estate, health care and financial decisions are separate and do not leak names into checklist text',()=>{
    const documents={will:'Yes, it reflects current wishes',original:'Not sure',executor:'Need to ask',executorName:'Private executor',
        livingWill:'No living will',healthAgent:'Named in a document',healthName:'Private medical contact',
        financialAgent:'Chosen but not documented',financeName:'Private money contact',backup:'No backup identified'};
    assert.deepEqual(ids({documents}),['record-locate-will','record-executor','record-living-will','record-finance','record-backup']);
    const actions=tasks({documents});
    assert.ok(actions.every(t=>t.private && t.domain==='documents' && t.action && t.ask && t.why));
    assert.doesNotMatch(JSON.stringify(actions),/Private (executor|money|medical)/);
    assert.equal(new Set(actions.map(a=>a.id)).size,actions.length);
});

test('June’s example survives a round trip and every task has a stable, private ID',()=>{
    const sample=recordsSample();
    const restored=normalizeRecords(JSON.parse(JSON.stringify(sample)));
    assert.deepEqual(restored,sample);
    assert.deepEqual(tasks(restored),tasks(sample));
    assert.ok(tasks(sample).every(t=>t.id.startsWith('record-') && t.private));
});
