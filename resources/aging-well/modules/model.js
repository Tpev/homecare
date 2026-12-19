import { domains } from './domains.js';
import { medicalActions, medicalSample, normalizeMedical } from './medical.js';
import { recordActions, recordsSample, normalizeRecords } from './records.js';
import { normalizePlan } from './planner.js';
import { onDay } from './ui.js';

export const chapters = ['People & priorities','Health & care','Daily activities','Memory & connection','Life at home','Money & wishes','Support & housing'];
export const reportStep = 46;
export const roles = [
    ['self','For myself','I’ll describe my own routine and priorities.','self'],
    ['together','Together','We’ll sit down and compare what we see.','pair'],
    ['other','For someone else','I’m a relative, friend or helper gathering next steps.','heart']
];
export const levels = {
    danger:'Emergency', urgent:'Prompt attention', gap:'Needs a plan', help:'Support or planning',
    unknown:'Verify together', ok:'Working well', skip:'Skipped', blank:'Not reviewed'
};
const rank = Object.keys(levels);
export const byNeed = (a,b) => rank.indexOf(a.status)-rank.indexOf(b.status);
const usStates = 'Alabama|Alaska|Arizona|Arkansas|California|Colorado|Connecticut|Delaware|District of Columbia|Florida|Georgia|Hawaii|Idaho|Illinois|Indiana|Iowa|Kansas|Kentucky|Louisiana|Maine|Maryland|Massachusetts|Michigan|Minnesota|Mississippi|Missouri|Montana|Nebraska|Nevada|New Hampshire|New Jersey|New Mexico|New York|North Carolina|North Dakota|Ohio|Oklahoma|Oregon|Pennsylvania|Rhode Island|South Carolina|South Dakota|Tennessee|Texas|Utah|Vermont|Virginia|Washington|West Virginia|Wisconsin|Wyoming|U.S. territory|Outside the U.S.'.split('|');
export const birthMin = () => (new Date().getFullYear()-125)+'-01-01';
export function age(birth) {
    if (!birth) return null;
    const today = onDay();
    return Number(today.slice(0,4))-Number(birth.slice(0,4))-(today.slice(5)<birth.slice(5)?1:0);
}
export const about = [
    ['name','First name or nickname',{ maxlength:40, placeholder:'How to address the report' }],
    ['birth','Birth date',{type:'date',min:birthMin(),max:onDay(),hint:'We use age only in the report.'}],
    ['state','Where does the person live?',{ options:usStates,placeholder:'State or territory' }],
    ['county','North Carolina county',{placeholder:'For example, Durham',maxlength:45}, p=>p.state==='North Carolina'],
    ['relationship','Your relationship',{options:['Partner','Adult child','Relative','Friend','Neighbor','Care worker','Other']},p=>p.role!=='self'],
    ['seen','When were you last in the home?',{options:['I live there','Within a week','In the past month','Longer ago','Never visited']},p=>p.role==='other'],
    ['reason','What prompted this review?',{options:['Planning ahead','A fall or recent change','Hospital or rehab discharge','Memory concerns','Help at home','Caregiver strain','Comparing a move','Paying for care','Another reason']}],
    ['priority','Which area should your checklist prioritize?',{options:chapters,hint:'Breaks ties between needs with similar urgency.'}],
    ['goal','What matters most to the person?',{type:'textarea',maxlength:220,placeholder:'“I want to stay close to my friends and get to choir each week.”',hint:'Use their words if you can. It’s fine to leave this blank.'}],
    ['concern','Your perspective',{type:'textarea',maxlength:220,placeholder:'What would you like to discuss together?',hint:'Kept separate from their own wishes.'},p=>p.role!=='self'],
];
export const house = [
    ['homeType','Current home',{options:['Detached house','Townhouse or duplex','Apartment or condo','Manufactured home','Room in a shared home','Senior community','Care residence','Temporary housing','Other or unsure']}],
    ['tenure','Housing arrangement',{options:['Own','Rent','Live with family or friends','Community agreement','Unstable or at risk','Unsure']}],
    ['permission','Changes to the home',{options:['Permission confirmed','Permission needed','Unsure']},p=>['Rent','Community agreement','Live with family or friends'].includes(p.tenure)],
    ['livesWith','Who else lives here?',{options:['Lives alone','Partner','Family','Friends or roommates','Live-in support','Other residents']}],
    ['levels','Levels used each day',{options:['One level','Several with elevator','Several with stairs','Split level','Unsure']}],
    ['entry','Route into the home',{options:['Step-free','Ramp','One or two steps','Three or more steps','Elevator required','Unsure']}],
    ['rail','Entry handrail',{options:['Secure rail','Missing or loose','Unsure']},p=>p.entry?.includes('steps')],
    ['essentials','Bedroom and toilet',{options:['Same accessible floor','Stairs between them','Bathroom across a shared area','Unsure']}],
    ['bath','Bathing area',{options:['Step-free shower','Shower with lip','Tub with high side','Shared facilities','Unsure']}],
    ['access','Space for mobility aids',{options:['Enough room','Tight doorways or turns','Not yet checked','No aid used']}],
    ['power','Powered medical equipment',{options:['None','Backup confirmed','Backup needed','Unsure']}],
    ['pet','Pets or others needing care',{options:['None','Backup arranged','Need a backup','Unsure']}]
];
// Each flagged feature leads to a specific, editable task. The screen does not certify a home as safe.
export const homeChecks = [
    ['entry','Front door','Arrange a walk-through of the whole route from the curb to the door. Check lighting, thresholds and secure railings.',p=>p.entry?.includes('steps')||p.rail==='Missing or loose'],
    ['stairs','Night route','Check lighting, clear paths and a plan for getting to the toilet without rushing. Discuss stairs with an occupational therapist.',p=>p.essentials==='Stairs between them'||['Several with stairs','Split level'].includes(p.levels)],
    ['bath','Bathroom','Ask an occupational therapist to review getting in and out, support surfaces and what help is needed before making changes.',p=>['Tub with high side','Shower with lip'].includes(p.bath)],
    ['access','Moving around','Check the narrowest doorway, turns and exit with the usual mobility aid and a qualified assessor.',p=>['Tight doorways or turns','Not yet checked'].includes(p.access)],
    ['outage','Power outage','Contact the equipment provider now to confirm the backup supply, battery duration and who to call during an outage.',p=>p.power==='Backup needed'],
    ['lift','Building access','Ask building staff about a usable exit and a plan if the elevator stops.',p=>p.entry==='Elevator required'||p.levels==='Several with elevator'],
    ['permission','Permission for repairs','Confirm which changes need written approval and who will pay before booking work.',p=>p.permission&&p.permission!=='Permission confirmed'],
    ['solo','Daily contact','Choose a check-in time and agree on who will follow up if there is no answer.',p=>p.livesWith==='Lives alone'],
    ['care','Dependents','Agree on who can feed pets or help another household member during a hospital stay.',p=>p.pet==='Need a backup'],
    ['stability','Housing deadline','Contact local aging services or legal aid promptly about housing options and any deadlines.',p=>p.tenure==='Unstable or at risk'],
    ['remote','Next visit','With permission, walk through the home together. Ask what has changed since your last visit and which tasks feel harder.',p=>p.role==='other'&&['Longer ago','Never visited'].includes(p.seen)]
];
export const neededChecks = p => homeChecks.filter(row=>row[3](p));
export function blank() {
    return { version:1, step:0, profile:{}, answers:{}, medical:{}, records:{}, plan:{}, track:{}, custom:[], created:onDay(), previous:null };
}
export function activeFollow(d, a) {
    // Only earlier visible answers can open nested questions. Hidden branches never leak into a later plan.
    const fields = [];
    for (const f of d.follow) {
        if (!f.when.includes(a?.code)) continue;
        if (f.ifAnswer) {
            const [key,expected] = f.ifAnswer;
            if (!fields.some(x=>x.id===key) || ![].concat(a.more[key] || []).includes(expected)) continue;
        }
        fields.push(f);
    }
    return fields;
}
export function prune(d,a) {
    const visible = activeFollow(d,a);
    for (const k of Object.keys(a.more)) if (!visible.some(f=>f.id===k)) delete a.more[k];
}
export function itemFor(d,a) {
    const code = a?.code;
    const choice = d.choices.find(c=>c[0]===code);
    const status = choice?.[2] || (code==='skip' ? 'skip' : 'blank');
    const base = {id:d.id,title:d.title,question:d.question,code,label:choice?.[1]||levels[status],status,private:!!d.private,details:[]};
    if (!choice) return base;
    const fields = activeFollow(d,a);
    const details = fields.filter(f=>a.more[f.id]?.length).map(f=>({label:f.label,value:[].concat(a.more[f.id]).join(', ')}));
    // Keep the most serious applicable guidance. Authored order breaks ties.
    const rule = d.rules?.filter(r=>rank.indexOf(r.status)<=rank.indexOf(status)
        && fields.some(f=>f.id===r.field) && [].concat(a.more[r.field]||[]).includes(r.value)).sort(byNeed)[0];
    const chosen = {...d, ...d.overrides?.[code], ...rule};
    const result = rule?.status && rank.indexOf(rule.status)<rank.indexOf(status) ? rule.status : status;
    const verify = result==='unknown' ? {
        action:'Check together before making a decision about ' + d.title.toLowerCase() + '.',
        why:'This was marked unsure. Ask permission to discuss it or take a look together.',
        ask:d.question
    } : {};
    return {...base,status:result,details,action:chosen.action,why:chosen.why,ask:chosen.ask,strength:d.strength,...verify};
}
export const promptFor = (d,p) => p.role==='self'&&d.selfQuestion ? d.selfQuestion : d.question;
export const findings = state => domains.map(d=>itemFor({...d,question:promptFor(d,state.profile)},state.answers[d.id]));
export const answered = i => !['skip','blank'].includes(i.status);
export const attention = i => ['danger','urgent'].includes(i.status);
export const tracked = i => answered(i)&&i.status!=='ok';
export const trackId = item => item.id+'-'+item.code;
export const privateActions = s => [...medicalActions(s),...recordActions(s)];
// The dashboard must not say "working well" when a separate detail, such
// as a refill running out, needs attention. Keep the primary answer intact
// for editing. Only the private report and private comparison use this view.
export function fullFindings(s,items=findings(s)) {
    const steps=privateActions(s).sort(byNeed);
    return items.map(item=>{
        const focus=steps.find(step=>step.domain===item.id);
        if (!answered(item)||!focus||byNeed(item,focus)<=0) return item;
        const {status,action,ask,why}=focus;
        const details=[...item.details,{label:'From the private record ·',value:focus.title}];
        return {...item,status,action,ask,why,details,private:true};
    });
}
export function taskRows(s,items,stats) {
    const selected = chapters.indexOf(s.profile.priority);
    const actions = items.filter(tracked).map(i=>({...i,key:trackId(i),priority:selected===Math.floor(domains.findIndex(d=>d.id===i.id)/6)}));
    for (const a of privateActions(s)) {
        actions.push({...a,key:a.id,private:true,priority:selected===Math.floor(domains.findIndex(d=>d.id===a.domain)/6)});
    }
    for (const [id,title,action] of neededChecks(s.profile)) {
        actions.push({id,key:'house-'+id,status:['stability','outage'].includes(id)?'urgent':'gap',title,action,why:'From the home walk-through.',private:true});
    }
    for (const a of stats.actions) actions.push({...a,key:a.id,status:'gap'});
    for (const c of s.custom) actions.push({...c,key:c.id,status:'gap',private:true,title:'Personal task'});
    return actions.sort((a,b)=>byNeed(a,b)||Number(!!b.priority)-Number(!!a.priority));
}
export function snapshot(s) {
    return { date:onDay(), statuses:fullFindings(s).map(i=>i.status) };
}
const bad = () => { throw new Error('Invalid review file'); };
function text(v, max=80) {
    if (v===undefined) return '';
    if (typeof v!=='string' || v.length>max || /[\u0000-\u0008\u000b\u000c\u000e-\u001f]/.test(v)) bad();
    return v;
}
export function validDay(v,min='1000-01-01',max='9999-12-31') {
    return typeof v==='string' && /^\d{4}-\d\d-\d\d$/.test(v) && v>=min && v<=max
        && onDay(0,v+'T12:00:00')===v;
}
function date(v) {
    if (!v) return '';
    if (!validDay(v)) bad();
    return v;
}
// Rebuild only allowlisted keys and scalar values. Never merge an imported object into app state.
export function readState(raw) {
    if (raw?.version!==1||!Number.isInteger(raw.step)||raw.step<0||raw.step>reportStep) bad();
    const s = blank();
    s.step = raw.step;
    s.created = date(raw.created) || onDay();
    const p = s.profile;
    if (roles.some(r=>r[0]===raw.profile.role)) p.role=raw.profile.role;
    else if (s.step!==0) bad();
    for (const [k,,opt,show] of [...about,...house]) {
        if (show&&!show(p)) continue;
        const v = text(raw.profile[k],opt.maxlength);
        if (!v) continue;
        if (opt.options && !opt.options.includes(v)) bad();
        if (k==='birth' && (date(v)>onDay()||v<birthMin()||age(v)<18)) bad();
        p[k]=v;
    }
    for (const d of domains) {
        const a = raw.answers[d.id];
        if (!a) continue;
        if (a.code!=='skip'&&!d.choices.some(c=>c[0]===a.code)) bad();
        const result = s.answers[d.id]={code:a.code,more:{}};
        for (const f of d.follow) {
            const v = a.more?.[f.id];
            if (!v) continue;
            if (f.multi) {
                if (!Array.isArray(v)||v.length>f.options.length||v.some(x=>!f.options.includes(x))) bad();
                result.more[f.id] = [...new Set(v)];
            } else {
                if (!f.options.includes(v)) bad();
                result.more[f.id]=v;
            }
        }
        prune(d,result);
    }
    s.medical = normalizeMedical(raw.medical,s.answers);
    s.records = normalizeRecords(raw.records,s.answers);
    s.plan = normalizePlan(raw.plan);
    if (!Array.isArray(raw.custom)||raw.custom.length>40) bad();
    s.custom = raw.custom.map(c=>{
        if (!/^mine-[0-9a-f]{16}$/.test(text(c.id))||!text(c.action,180).trim()) bad();
        return {id:c.id,action:c.action};
    });
    const allowed = new Set([...domains.flatMap(d=>d.choices.map(([code])=>trackId({id:d.id,code}))),...privateActions(s).map(a=>a.id),
        ...homeChecks.map(c=>'house-'+c[0]), ...s.custom.map(c=>c.id), 'plan-open','plan-verify','plan-backup','plan-quote']);
    for (const [k,v] of Object.entries(raw.track)) {
        if (!allowed.has(k)) continue;
        const due=date(v.due);
        if (due && (due<'1900-01-01'||due>'2200-12-31')) bad();
        s.track[k]={owner:text(v.owner,50),due,note:text(v.note,250),done:v.done===true,completed:date(v.completed)};
    }
    if (raw.previous) {
        const {statuses,date:day} = raw.previous;
        if (!Array.isArray(statuses)||statuses.length!==domains.length||statuses.some(x=>!rank.includes(x))||!date(day)) bad();
        s.previous={statuses,date:day};
    }
    return s;
}
export function example() {
    const s=blank();
    s.step=reportStep;
    s.profile={role:'together',name:'June',birth:(new Date().getFullYear()-79)+'-01-01',relationship:'Adult child',state:'North Carolina',county:'Wake',goal:'I want to stay here with Pepper and keep singing on Thursdays.',reason:'Help at home',concern:'My new job starts on Monday. Who can help on weekday mornings?',priority:chapters[2],homeType:'Detached house',tenure:'Own',entry:'Step-free',bath:'Tub with high side',livesWith:'Lives alone',levels:'One level',pet:'Backup arranged'};
    const pick = (id,code,more={})=>{ s.answers[id]={code,more}; };
    for (const d of domains) pick(d.id,d.private?'skip':'ok');
    pick('change','future',{event:['Work hours','Helper availability'],date:'Within a week',first:'Morning'});
    pick('bathing','hands',{tasks:['Stepping into the tub'],timing:'Twice a week',cover:'Helper may be away'});
    pick('falls','near',{where:['Bathroom'],effect:'Less confident'});
    pick('layout','barrier',{areas:['Bathroom'],bath:['High tub edge']});
    pick('living','stay',{keep:['Pets','Friends nearby']});
    pick('caregiver','strain',{costs:['Work hours']});
    pick('help','change',{who:['Family'],gaps:['Morning']});
    pick('driving','ride',{trips:['Social activities'],return:'Return ride uncertain'});
    pick('benefits','explore',{check:['Local aging services']});
    pick('coverage','check',{plans:['Medicare','Employer or retiree plan'],topic:['Care at home']});
    pick('documents','review',{area:['Will or beneficiaries'],change:'Family circumstances'});
    s.medical=medicalSample();
    s.records=recordsSample();
    s.plan={ tasks:[
        {name:'Shower assistance',days:[1,4],period:'morning',kind:'hands',minutes:45,coverage:'open',helper:'',backup:'',hasBackup:false},
        {name:'Return ride from choir',days:[3],period:'evening',kind:'ride',minutes:20,coverage:'check',helper:'Pat',backup:'',hasBackup:false}
    ],base:2100,limit:2700,rate:30,highRate:30,minimum:2,highMinimum:3,residence:3950,extras:750};
    s.track['bathing-hands']={owner:'Tess',due:onDay(1),note:'Ask about one or two mornings. See whether Saturday works for June.'};
    return s;
}
