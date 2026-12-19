import test from 'node:test';
import assert from 'node:assert/strict';
import { blank, findings, taskRows, validDay } from '../../resources/aging-well/modules/model.js';
import { contacts, connections, livingOptions } from '../../resources/aging-well/modules/guidance.js';
import { planStats } from '../../resources/aging-well/modules/planner.js';

function entries(s, ...ids) {
    for (const id of ids) s.answers[id]={code:'unknown',more:{}};
    return s;
}
test('an uncertain observation stays a question, including when a relative is far away',()=>{
    const s=entries(blank(),'night','memory','skilled','bathing','living');
    s.profile.role='other';
    s.profile.seen='Never visited';
    const items=findings(s);
    const options=livingOptions(s,items);
    assert.ok(!options.some(o=>o[0]==='memory'||o[0]==='nursing'));
    assert.ok(!options.find(o=>o[0]==='assisted')[3].includes('2 a.m.'));
    const actions=taskRows(s,items,planStats(s,items));
    assert.equal(actions.filter(a=>a.status==='unknown').length,5);
    assert.ok(actions.find(a=>a.key==='house-remote'));
});
test('a changing helper, overnight help, home features and discharge combine into specific plans',()=>{
    const s=blank();
    Object.assign(s.profile,{role:'together',livesWith:'Lives alone',bath:'Tub with high side'});
    for (const [id,code] of Object.entries({discharge:'soon',night:'alone',bathing:'hands',help:'change',living:'assisted'}))
        s.answers[id]={code,more:{}};
    const items=findings(s), stats=planStats(s,items);
    const patterns=connections(s,items,stats);
    for (const keyword of ['first night','overnight','route','backup']) assert.ok(patterns.some(p=>p.title.includes(keyword)),keyword);
    const options=livingOptions(s,items);
    assert.equal(options[0][0],'assisted');
    assert.match(options[0][3],/2 a.m./);
    assert.equal(taskRows(s,items,stats)[0].status,'urgent');
});
test('resource geography and eligibility prompts respond to state, county, age and selected options',()=>{
    const directory=['locator','nc-options','nc-pace','pace','va','policy','nc-wake','nc-orange','nc-aps','abuse'].map(id=>({
        id,nc:id.startsWith('nc-'),county:({'nc-wake':'Wake','nc-orange':'Orange'})[id]||'',
        domains:id==='locator'?['network']:id.endsWith('aps')||id==='abuse'?['pressure']:['benefits']
    }));
    const s=blank();
    const get=()=>contacts(s,findings(s),directory).map(r=>r.id);
    s.profile={role:'self',state:'North Carolina',county:' Wake County ',birth:'1958-01-01'};
    s.answers.benefits={code:'explore',more:{check:['PACE','Military service in the family']}};
    assert.deepEqual(get(),['nc-wake','nc-options','nc-pace','pace','va','locator']);
    s.profile.birth=(new Date().getFullYear()-30)+'-01-01';
    s.profile.state='Virginia';
    assert.deepEqual(get(),['va','locator']);
    s.answers.pressure={code:'neglect',more:{}};
    assert.ok(get().includes('abuse'));
    assert.ok(!get().includes('nc-aps'));
});
test('date ranges hold even if a browser treats date fields as text',()=>{
    assert.ok(!validDay('2026-02-29'));
    assert.ok(!validDay('2030-01-01','1900-01-01','2029-12-31'));
    assert.ok(!validDay('10000-01-01'));
    assert.ok(validDay('2024-02-29'));
});
