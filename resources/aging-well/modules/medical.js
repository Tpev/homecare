import { button, dialog, el, field, icon } from './ui.js';

// These are optional private records. The family and appointment copies must
// never receive the content of this module, including typed contact details.
const pcp = { yes:'Yes, a regular PCP', clinic:'A clinic or group', none:'No regular PCP', unsure:'Not sure' };
const appointment = { booked:'Booked', call:'Need to book', waiting:'Awaiting a call', none:'No visit planned', unsure:'Need to check' };
const emergency = { yes:'Yes, confirmed', ask:'Still need to ask', none:'No one yet', unsure:'Not sure' };
const takes = { yes:'Yes', none:'No', unsure:'Not sure' };
const current = { ready:'Labels checked', partial:'Incomplete', changes:'Changes to check' };
const allergy = { yes:'Yes', none:'None known', unsure:'Need to check' };
const supply = { enough:'Enough', short:'May run out', check:'Need to check', other:'No refill planned' };
const maxSpecialists = 8;
const maxMedicines = 30;
const primaryFields = {provider:64,practice:80,phone:32,afterHours:64};
const emergencyFields = {contact:50,relation:40,contactPhone:32,backup:50,backupPhone:32};
const specialistFields = {specialty:54,name:64,office:80,phone:32,visit:70};
const medicineFields = {name:80,dose:80,schedule:110,prescriber:64,purpose:80,supply};
const hasText = row => Object.values(row).some(value => typeof value === 'string' && value.trim());

function invalid() { throw new Error('Invalid medical record'); }
function clean(value) {
    return value.replace(/[\u0000-\u001f\u007f-\u009f\u202a-\u202e\u2066-\u2069]/g, '');
}
function object(v) {
    if (!v || typeof v !== 'object' || Array.isArray(v)) invalid();
    return v;
}
function pick(raw, limits) {
    object(raw);
    const result = {};
    for (const [k, rule] of Object.entries(limits)) {
        const value = raw[k];
        if (value === undefined || value === '') continue;
        if (typeof value !== 'string') invalid();
        if (typeof rule === 'number') {
            if (value.length > rule) invalid();
            const text = clean(value).trim();
            if (text) result[k] = text;
        } else {
            if (!Object.hasOwn(rule, value)) invalid();
            result[k] = value;
        }
    }
    return result;
}
function rows(raw, max, schema) {
    if (raw === undefined) return [];
    if (!Array.isArray(raw) || raw.length > max) invalid();
    return raw.map(r => pick(r,schema)).filter(hasText);
}

export function normalizeMedical(raw = {}, answers = {}) {
    object(raw);
    const result = {};
    if (raw.team !== undefined && answers.team?.code !== 'skip') {
        const t = raw.team;
        const team = pick(t,{pcp,appointment,emergency,conditions:180});
        if (answers.team?.code === 'none') delete team.pcp;
        if (team.pcp === 'yes' || team.pcp === 'clinic') {
            Object.assign(team,pick(t,primaryFields));
            if (team.pcp === 'clinic') delete team.provider;
        }
        if (team.appointment === 'booked') Object.assign(team,pick(t,{visit:70}));
        if (['booked','call','waiting'].includes(team.appointment)) Object.assign(team,pick(t,{purpose:100}));
        if (team.emergency === 'yes') Object.assign(team,pick(t,emergencyFields));
        const other = rows(t.specialists,maxSpecialists,specialistFields);
        if (other.length) team.specialists = other;
        if (Object.keys(team).length) result.team = team;
    }
    if (raw.medicines !== undefined && answers.medicines?.code !== 'skip') {
        const m = raw.medicines;
        const medicines = pick(m,{takes,allergy,pharmacy:80,phone:32});
        if (medicines.allergy === 'yes') Object.assign(medicines,pick(m,{allergen:100,reaction:140}));
        if (medicines.takes === 'yes') {
            Object.assign(medicines,pick(m,{current,helper:64}));
            const list = rows(m.records,maxMedicines,medicineFields);
            if (list.length) medicines.records = list;
        }
        if (Object.keys(medicines).length) result.medicines = medicines;
    }
    return result;
}

const lowSupply = 'Contact the pharmacy today about medicine that may run out before the next refill.';

// Use explicit answers, never a blank field, to generate a task. No private
// strings appear in the task text. Existing urgent domain instructions stand.
export function medicalActions(state) {
    const {team:t = {}, medicines:m = {}} = normalizeMedical(state.medical,state.answers);
    const actions = [];
    function add(domain, key, title, status, action, why, ask) {
        actions.push({id:'medical-'+key,domain,title,status,action,why,ask,private:true});
    }
    if (t.pcp==='none') add('team','primary','Primary care','gap',
        'Ask a health plan or community clinic about a regular primary care provider.',
        'One office can help coordinate referrals, test results and care between visits.',
        'Who is accepting new patients, and when could we meet?');
    if (t.pcp==='unsure') add('team','find','Primary care','unknown',
        'Check the most recent visit summary together for a primary care contact.',
        'A familiar office may already be coordinating follow-up.',
        'Which office do you call first with a health question?');
    if (['call','waiting','unsure'].includes(t.appointment)) add('team','visit','Next appointment',
        t.appointment==='unsure'?'unknown':'gap',
        t.appointment==='call'?'Call the office to arrange the next visit.':'Check with the office about the next visit and who will call back.',
        'A request can still be waiting for a confirmed time.',
        'When should we expect a reply, and who should we call if we do not hear back?');
    if (['ask','none','unsure'].includes(t.emergency)) add('team','contact','Emergency contact',
        t.emergency==='unsure'?'unknown':'gap',
        'Ask whom the person trusts and confirm that person is willing to be called.',
        'The person listed on an old form may no longer be reachable.',
        'Would you be comfortable being my emergency contact? Who could be a backup?');
    if (m.takes==='unsure') add('medicines','verify','Medication list','unknown',
        'With permission, compare the bottles, supplements and the pharmacy list.',
        'Occasional and nonprescription products are easy to miss.',
        'Which medicines do you use every day or only sometimes?');
    if (m.current==='changes'||m.current==='partial') add('medicines','review','Medication list',
        m.current==='changes'?'gap':'help',
        'Ask a pharmacist or prescriber to help check the current list.',
        'An earlier list may still contain products that changed or stopped.',
        'What has changed since the last list, and which details need updating?');
    const status = (m.records||[]).map(r=>r.supply);
    if (status.includes('short') && state.answers?.medicines?.more?.supply!=='May run out first') {
        add('medicines','refill','Refill timing','urgent',lowSupply,
            'An authorization, delivery or pharmacy transfer can take time.',
            'What options do we have before the supply runs out?');
    } else if (!status.includes('short') && status.includes('check')) {
        add('medicines','supply','Refill timing','unknown',
            'Check the remaining supply and the next refill date together.',
            'An appointment may be needed before the next refill.',
            'When can we pick up the next supply, and do we need to call the prescriber?');
    }
    if (m.allergy==='unsure') add('medicines','allergy','Allergy record','unknown',
        'Check the allergy and reaction history with the care team.',
        'An uncertain history needs confirmation before marking it complete.',
        'What is on file, and who can help us check it?');
    return actions;
}

export function medicalSample() {
    return {
        team:{
            pcp:'yes',provider:'Dr. H. Reed',practice:'Brookside Family Practice',phone:'919-555-0142',
            afterHours:'Call the office for the on-call service',appointment:'booked',
            visit:'Thursday at 10 a.m.',purpose:'Discuss the near slip and bathing support',
            emergency:'yes',contact:'Tess',relation:'Daughter',contactPhone:'919-555-0104',
            specialists:[{specialty:'Eye care',name:'Dr. A. Quinn',office:'Oak Lane Eye Clinic',phone:'919-555-0160'}]
        },
        medicines:{
            takes:'yes',current:'ready',allergy:'none',pharmacy:'Village Pharmacy',phone:'919-555-0132',
            records:[{name:'Daily multivitamin',dose:'One tablet, per label',schedule:'With breakfast',purpose:'Supplement',supply:'enough'}]
        }
    };
}

// Branch changes rebuild just this panel. Typed details stay in the tab's
// private state. A skipped topic or changed parent removes its old fields.
export function renderMedical(root, id, state, changed) {
    root.replaceChildren();
    if (!['team','medicines'].includes(id)) return;
    state.medical = normalizeMedical(state.medical,state.answers);
    if (state.answers?.[id]?.code === 'skip') return;
    const data = state.medical[id] ??= {};
    const team = id==='team';
    const self = state.profile?.role==='self';
    const you = (first,other) => self ? first : other;
    const panel = el('div','awm-panel',el('div','awm-kicker',icon('lock'),'Private · Optional'),
        el('h3','',team?'Who can you call?':'A list to check with the pharmacist'),
        el('p','awm-hint','Only the full report and protected review file include these details. Leave out patient, policy and prescription numbers.'));
    root.append(panel);
    function input(obj, key, title, size, {suffix=key,type='text',hint}={}) {
        return field(title,obj[key],(value,control)=>{
            const text = clean(value);
            if (value !== text) control.value=text;
            obj[key] = text;
            changed();
        },{type,id:'awm-'+suffix,maxlength:size,hint});
    }
    const grid = (...nodes) => el('div','awm-grid',...nodes);
    function select(obj,key,title,options,{hint,suffix=key,branch=false,notice}={}) {
        const node = field(title,'',()=>{}, {options:[],hint,id:'awm-'+suffix,placeholder:'Leave blank'});
        const control = node.lastChild;
        for (const [k,v] of Object.entries(options)) control.add(new Option(v,k));
        control.value = obj[key] || '';
        // Use change for native selects so moving between options does not
        // discard a record while a mobile picker is still open.
        control.onchange = () => {
            const value=control.value;
            if (value === obj[key]) return;
            function apply() {
                obj[key]=value;
                if (branch) {
                    const y=window.scrollY;
                    renderMedical(root,id,state,changed);
                    document.getElementById(control.id)?.focus({preventScroll:true});
                    window.scrollTo(0,y);
                }
                if (notice) notice(value);
                changed();
            }
            if (key==='takes' && obj.takes==='yes' && obj.records?.some(hasText)) {
                control.value=obj[key];
                const modal=dialog('Remove the medicine list?',
                    el('p','','Changing this answer removes the medicines entered here. Your allergy and pharmacy details will stay.'),
                    el('div','actions',
                        button('Keep the list',()=>modal.close()),
                        button('Remove list',()=>{ modal.close(); apply(); },'text-btn')));
            } else apply();
        };
        return node;
    }
    function repeat(key,name,limit,content) {
        const list=data[key]??=[];
        const wrap=el('div','awm-repeat');
        const entries=el('div','awm-records');
        const note=el('p','awm-hint','You can include up to '+limit+' entries here.');
        const add=button('+ Add '+(key==='records'?'a medicine':'another provider'),()=>{
            if (list.length>=limit) return;
            list.push({});
            sync();
            entries.lastChild.querySelector('input').focus();
            changed();
        },'awm-add');
        add.id='awm-add-'+name;
        const undo=el('div','awm-undo');
        function sync() {
            const fragment=document.createDocumentFragment();
            for (const [i,row] of list.entries()) {
                const title=(key==='records'?'Medicine':'Other provider')+' '+(i+1);
                const remove=button('Remove',()=>{
                    list.splice(i,1);
                    sync();
                    const restore=button('Undo',()=>{
                        list.splice(i,0,row);
                        undo.replaceChildren();
                        sync();
                        entries.children[i].querySelector('input').focus();
                        changed();
                    },'text-btn');
                    undo.replaceChildren(title+' removed.',restore);
                    restore.focus({preventScroll:true});
                    changed();
                },'text-btn');
                remove.setAttribute('aria-label','Remove '+title.toLowerCase());
                fragment.append(el('section','awm-record',
                    el('div','awm-heading',el('h4','',title),remove),...content(row,name+'-'+i+'-')));
            }
            entries.replaceChildren(fragment);
            note.hidden=list.length<limit;
            add.disabled=!note.hidden;
            if (add.disabled) undo.replaceChildren();
        }
        sync();
        wrap.append(entries,undo,add,note);
        return wrap;
    }
    if (team) {
        if (state.answers?.team?.code==='none') {
            panel.append(el('p','awm-note','You can still list another clinic, a specialist or a person to call in an emergency.'));
        } else {
            panel.append(select(data,'pcp',you('Do you have a primary care provider (PCP)?','Do they have a primary care provider (PCP)?'),pcp,
                {branch:true,hint:'This is the person or clinic usually called first with a health question.'}));
            if (['yes','clinic'].includes(data.pcp)) {
                panel.append(grid(
                    data.pcp==='yes' && input(data,'provider',you('Who is your PCP?','Who is their PCP?'),primaryFields.provider),
                    input(data,'practice','Practice or clinic',primaryFields.practice),
                    input(data,'phone','Main office phone',primaryFields.phone,{type:'tel',suffix:'primary-phone'}),
                    input(data,'afterHours','How to reach the team after hours',primaryFields.afterHours)));
            }
        }
        panel.append(select(data,'appointment','Is there a next visit or follow-up to arrange?',appointment,{branch:true}));
        if (['booked','call','waiting'].includes(data.appointment)) {
            panel.append(grid(
                data.appointment==='booked' && input(data,'visit','Next visit date and time',70),
                input(data,'purpose','What should the visit cover?',100)));
        }
        panel.append(input(data,'conditions','What health conditions or recent procedures should the team know about?',180),
            el('h4','','Specialists and other offices'),
            el('p','awm-hint','Add the people involved in ongoing care, such as a heart specialist, physical therapist or dentist.'),
            repeat('specialists','provider',maxSpecialists,(row,key)=>[
                grid(...[['specialty','Specialty or role'],['name','Provider'],['office','Practice'],['phone','Office phone'],['visit','Next visit or follow-up']]
                    .map(([k,label])=>input(row,k,label,specialistFields[k],{suffix:key+k,type:k==='phone'?'tel':'text'})))
            ]),el('h4','','Someone to call in an emergency'),
            select(data,'emergency',you('Has someone agreed to be your emergency contact?','Has someone agreed to be their emergency contact?'),emergency,{branch:true}));
        if (data.emergency==='yes') panel.append(grid(
            input(data,'contact','Contact name or nickname',emergencyFields.contact),
            input(data,'relation','Relationship',emergencyFields.relation),
            input(data,'contactPhone','Emergency contact phone',emergencyFields.contactPhone,{type:'tel'}),
            input(data,'backup','Backup contact',emergencyFields.backup),
            input(data,'backupPhone','Backup phone',emergencyFields.backupPhone,{type:'tel'})));
    } else {
        panel.append(select(data,'takes',you('Do you take any medicines or supplements?','Do they take any medicines or supplements?'),takes,
            {branch:true,hint:'Include prescriptions, over-the-counter products, vitamins and anything used only occasionally.'}));
        if (data.takes==='yes') {
            if (!data.records?.length) data.records=[{}];
            panel.append(el('p','awm-note','Use the current label. If a detail is unclear, leave it blank and ask a pharmacist or prescriber.'),
                repeat('records','medicine',maxMedicines,(row,key)=>{
                    const warning=el('p','awm-low');
                    warning.setAttribute('role','status');
                    function availability(value) { warning.textContent=value==='short'?lowSupply:''; }
                    availability(row.supply);
                    return [grid(
                        ...[['name','Medicine or supplement'],['dose','Strength and dose on the label'],['schedule','When and how it is taken'],['purpose','What it is for'],['prescriber','Prescriber, if any']]
                            .map(([k,label])=>input(row,k,label,medicineFields[k],{suffix:key+k})),
                        select(row,'supply','Enough until the next refill?',supply,{suffix:key+'supply',notice:availability})),warning];
                }),
                select(data,'current','Does this list match the current labels?',current),
                input(data,'helper',you('Who helps you with medicines or refills?','Who helps them with medicines or refills?'),64));
        }
        if (data.takes==='none' && ['organized','refill','unclear','extra'].includes(state.answers?.medicines?.code)) {
            panel.append(el('p','awm-note','The earlier answer mentions a medicine concern. Check both answers. Any urgent guidance above still applies.'));
        }
        panel.append(el('h4','','Allergies and reactions'),select(data,'allergy',
            you('Have you had an allergy or reaction to a medicine or another substance?','Have they had an allergy or reaction to a medicine or another substance?'),
            allergy,{branch:true}));
        if (data.allergy==='yes') panel.append(grid(input(data,'allergen','Medicine or substance',100),input(data,'reaction','What happened?',140)));
        panel.append(el('h4','','Usual pharmacy'),grid(input(data,'pharmacy','Pharmacy name or branch',80),
            input(data,'phone','Pharmacy phone',32,{suffix:'pharmacy-phone',type:'tel'})));
    }
}

// For the private report only. Treat contact information as text. Never
// convert typed phone numbers into links or use them as link destinations.
export function medicalReport(host,state) {
    const data=normalizeMedical(state.medical,state.answers);
    const noPrimaryCare=state.answers?.team?.code==='none';
    if (!data.team && !data.medicines && !noPrimaryCare) return false;
    const {team:t={},medicines:m={}}=data;
    const body=el('div','awm-report aw-private');
    host.append(body);
    const line=(...values)=>values.filter(Boolean).join(' · ');
    const cards=el('div','awm-contacts');
    function card(title,who,phone,detail) {
        if (!who && !phone && !detail) return;
        cards.append(el('article','awm-contact',el('h4','',title),
            who && el('p','awm-who',who),
            phone && el('p','awm-phone',phone),
            detail && el('p','awm-detail',detail)));
    }
    if (t.emergency) {
        card('Emergency contact',line(t.contact,t.relation)||emergency[t.emergency],t.contactPhone);
        card('Backup contact',t.backup,t.backupPhone);
    }
    if (noPrimaryCare) card('Primary care',pcp.none);
    else if (t.pcp) card('Primary care',t.provider||t.practice||pcp[t.pcp],t.phone,
        line(t.provider&&t.practice,t.afterHours&&'After hours · '+t.afterHours));
    card('Pharmacy',m.pharmacy,m.phone);
    for (const r of t.specialists||[]) {
        card(r.specialty||'Other provider',r.name||r.office||'Name to confirm',r.phone,line(r.name&&r.office,r.visit&&'Follow-up · '+r.visit));
    }
    if (cards.children.length) body.append(cards);
    function banner(title,value,style='') {
        if (value) body.append(el('article','awm-band '+style,el('h4','',title),el('p','',value)));
    }
    if (t.appointment) banner('Next visit',line(t.visit||appointment[t.appointment],t.purpose));
    banner('Health history',t.conditions);
    if (m.allergy) banner('Allergies & reactions',line(m.allergen||(m.allergy==='yes'?'Reaction reported':allergy[m.allergy]),m.reaction),m.allergy==='yes'?'awm-alert':'');
    if (m.takes) {
        const heading=el('div','awm-med-head',el('h3','','Medication record'),
            el('p','',m.takes==='yes'?'Check this personal list against current labels with a pharmacist or prescriber. It is not a prescription.':
                m.takes==='none'?'No current medicines or supplements reported.':'Medicine use needs confirmation.'));
        body.append(heading);
        if (m.takes==='yes') {
            banner('List review',line(current[m.current],m.helper&&'Helps with refills · '+m.helper));
            if (!m.records?.length) body.append(el('p','awm-detail','Medicines or supplements were reported. No individual entries were added.'));
            for (const [idx,r] of (m.records||[]).entries()) {
                const details=el('dl','awm-med-info');
                for (const [label,value] of [
                    ['Strength and dose',r.dose],['When and how',r.schedule],['Purpose',r.purpose],
                    ['Prescriber',r.prescriber],['Supply',supply[r.supply]]
                ]) {
                    if (value) details.append(el('div',label==='Supply' && r.supply==='short'?'awm-supply':'',
                        el('dt','',label),el('dd','',value)));
                }
                body.append(el('article','awm-medicine',
                    el('h4','',el('span','',String(idx+1).padStart(2,'0')),r.name||'Name to confirm'),details));
            }
        }
    }
    return true;
}
