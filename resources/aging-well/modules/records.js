import { el, field, link } from './ui.js';

// These short labels and choice strings also describe data in the encrypted file.
// Keep their meanings stable. Do not infer legal authority or benefits from them.
const yesWill = ['Yes, it reflects current wishes', 'Yes, but it may need updating'];
const agents = ['Named in a document', 'Chosen but not documented', 'No one chosen', 'Not sure'];
const policyTypes = ['Long-term care policy', 'Life policy with care benefits', 'Both'];
const rxIssues = ['Cost is a barrier', 'Approval or exception needed', 'Pharmacy or refill issue', 'No drug coverage'];
const holdsWill = r => yesWill.includes(r.will);
const hasPolicy = r => policyTypes.includes(r.policy);
const named = v => agents.slice(0, 2).includes(v);
const insured = (_, a) => a?.code !== 'none';
const phone = { type:'tel', maxlength:28, placeholder:'Office number only' };
const nickname = { maxlength:35, placeholder:'First name or role' };
const office = { maxlength:65, placeholder:'Name only' };
const planTypes = a => [].concat(a?.coverage?.more?.plans || []);
const reviewTriggers = a => [].concat(a?.documents?.more?.change || []);

// Parents precede their dependents so the same pass can prune hidden data on
// import and during editing. Only the full private copy uses these details.
const sections = {
    coverage: {
        title:'Health insurance',
        intro:'Keep the plan’s contact details handy for a call. Leave out member, group and policy numbers.',
        groups:[
            {
                title:'Calling the plan',
                fields:[
                    ['insurer','Health plan or insurer','What’s the name on the health plan card?', office, insured],
                    ['memberPhone','Member services','What number is listed for member services?', phone, insured],
                    ['network','Doctors and hospitals','Can you see your usual doctors and use your preferred hospital?', [
                        'Confirmed with the plan', 'A provider is out of network', 'Need to check', 'No network restriction known'
                    ], insured],
                    ['access','Permission to help','If someone calls for you, does the plan have the permission it needs?', [
                        'Confirmed', 'Need to ask the plan', 'No helper needed'
                    ], insured],
                    ['renewal','Next coverage change','Is a change coming up?', [
                        'Renewal or enrollment', 'Retirement or move', 'Coverage ending soon', 'No change expected', 'Not sure'
                    ], insured],
                    ['applying','Getting coverage','What is the next step for getting coverage?', [
                        'Find an adviser', 'Start an application', 'Check a pending decision', 'Not sure'
                    ], (_, a) => a?.code === 'none'],
                ],
            },
            {
                title:'Prescriptions',
                fields:[
                    ['prescriptions','Prescription access','Can you get the medicines you need at a price you can manage?', [
                        'Yes', ...rxIssues, 'No prescriptions now', 'Not sure'
                    ]],
                    ['refill','Supply until resolved','Will your supply last until the issue is resolved?', [
                        'Yes', 'May run out first', 'Already out', 'Not sure'
                    ], r => rxIssues.includes(r.prescriptions)],
                    ['drugPlan','Drug plan','Which plan handles prescriptions?',office,
                        r => r.prescriptions && !['No prescriptions now','No drug coverage'].includes(r.prescriptions)],
                ],
            },
        ],
    },
    benefits: {
        title:'Insurance for long-term care',
        intro:'A policy may cover care at home, in a residence or both. Use the actual policy or ask the insurer to check its terms.',
        groups:[
            {
                title:'Policy and claims',
                fields:[
                    ['policy','Policy type','Do you already have insurance that could pay for long-term care?', [
                        ...policyTypes, 'No policy', 'Not sure'
                    ]],
                    ['company','Insurance company','Which company handles the care benefit?',office,hasPolicy],
                    ['claimsPhone','Claims office','What is the claims office phone number?',phone,hasPolicy],
                    ['claim','Claim status','Where are you in the claim process?',[
                        'Planning ahead', 'Need to start', 'Waiting for a decision', 'Claim approved', 'Denied or ending', 'Not sure'
                    ],hasPolicy],
                    ['setting','Where care is covered','Where does the policy say care can be provided?',[
                        'Home', 'Residential setting', 'Both', 'Not sure'
                    ],hasPolicy],
                    ['provider','Eligible providers','Has the insurer confirmed who can provide care?', [
                        'Yes, in writing', 'Need to check', 'Preferred provider excluded'
                    ],hasPolicy],
                ],
            },
            {
                title:'Before counting on payment',
                fields:[
                    ['trigger','Benefit requirements','Has the insurer explained what makes a claim eligible?', [
                        'Yes, in writing', 'Assessment needed', 'Need to ask'
                    ],hasPolicy],
                    ['waiting','Waiting period','How does the policy count the waiting period?', [
                        'Calendar days', 'Days of eligible care', 'No wait confirmed', 'Not sure'
                    ],hasPolicy],
                    ['days','Waiting days','How many days does the policy specify?', {
                        type:'text', maxlength:5, placeholder:'Whole days, e.g. 90', digits:true
                    }, r => ['Calendar days','Days of eligible care'].includes(r.waiting)],
                    ['interim','Care while waiting','Is there a plan for care until payments begin?', [
                        'Help confirmed', 'Still arranging', 'Essential help missing now', 'Not sure'
                    ], (r,a) => hasPolicy(r) && r.waiting && r.waiting!=='No wait confirmed' && !a?.more?.access],
                    ['limits','Payment limits','Are the payment limits, duration and receipt requirements clear?', [
                        'Confirmed in writing', 'Check daily or monthly caps', 'Check duration', 'Check required receipts', 'Not sure'
                    ],hasPolicy],
                ],
            },
        ],
    },
    documents: {
        title:'Wills and decision makers',
        intro:'A last will describes what happens to property after death. A living will records wishes for medical care. Local rules vary. These notes cannot create or change legal authority.',
        groups:[
            {
                title:'Last will and testament',
                fields:[
                    ['will','Last will','Do you have a current will?', [...yesWill, 'No will yet','Not sure']],
                    ['original','Original will','Where is the original kept?', [
                        'With a lawyer','In personal records','With a trusted person','Other secure place','Not sure'
                    ],holdsWill],
                    ['executor','Executor','Is the person named to handle the estate willing and available?', [
                        'Named and willing','Need to ask','No longer available','Not sure'
                    ],holdsWill],
                    ['executorName','Executor contact','Who is named as executor?',nickname,
                        r => ['Named and willing','Need to ask'].includes(r.executor)],
                    ['beneficiaries','Beneficiaries','When did you last check the people named on policies or accounts?', [
                        'Since the last life change','Before a recent change','Never checked','Not applicable','Not sure'
                    ]],
                    ['review','Next legal review','What would help you review these arrangements?', [
                        'Appointment scheduled','Find a lawyer','Ask about low-cost help','Talk privately first','No help requested'
                    ]],
                ],
            },
            {
                title:'Medical decisions and money',
                fields:[
                    ['livingWill','Living will','Have you recorded your medical wishes in a living will?', [
                        'Current','Needs review','No living will','Not sure'
                    ]],
                    ['healthAgent','Health care representative','Have you named someone to make health decisions if you cannot?',agents],
                    ['healthName','Health care contact','Who is your choice for medical decisions?',nickname,r=>named(r.healthAgent)],
                    ['financialAgent','Financial power of attorney','Have you named someone in a financial power of attorney?',agents],
                    ['financeName','Financial contact','Who is your choice for financial matters?',nickname,r=>named(r.financialAgent)],
                    ['backup','Backup decision makers','Have you discussed who could step in if your first choice cannot?', [
                        'Backup confirmed','Need to ask','No backup identified','Not sure'
                    ],r=>named(r.healthAgent)||named(r.financialAgent)],
                ],
            },
        ],
    },
};

const proxy = {
    network:'Can they see their usual doctors and use their preferred hospital?',
    access:'If someone calls on their behalf, does the plan have the permission it needs?',
    prescriptions:'Can they get their medicines at a price they can manage?',
    refill:'Will their supply last until the issue is resolved?',
    policy:'Do they already have insurance that could pay for long-term care?',
    claim:'Where are they in the claim process?',
    will:'Do they have a current will?',
    beneficiaries:'When did they last check the people named on policies or accounts?',
    review:'What would help them review these arrangements?',
    livingWill:'Have they recorded their medical wishes in a living will?',
    healthAgent:'Have they named someone to make health decisions if they cannot?',
    healthName:'Who is their choice for medical decisions?',
    financialAgent:'Have they named someone in a financial power of attorney?',
    financeName:'Who is their choice for financial matters?',
    backup:'Have they discussed who could step in if their first choice cannot?',
};

const entries = obj => obj !== null && typeof obj === 'object' && !Array.isArray(obj);
const active = (when,r,answer) => !when || !!when(r,answer);
function clean(value, spec) {
    if (typeof value !== 'string') return '';
    if (Array.isArray(spec)) return spec.includes(value) ? value : '';
    if (spec.digits) return /^\d{1,4}$/.test(value) ? value : '';
    const line=value.replace(/[\u0000-\u001f\u007f-\u009f\u202a-\u202e\u2066-\u2069]/g,'');
    return line.slice(0,spec.maxlength);
}
function valuesFor(id,raw,answer) {
    const r={};
    if (!entries(raw) || answer?.code==='skip') return r;
    for (const {fields} of sections[id].groups) {
        for (const [k,,,spec,when] of fields) {
            if (!active(when,r,answer) || !Object.hasOwn(raw,k)) continue;
            const value=clean(raw[k],spec);
            if (value.trim()) r[k]=value;
        }
    }
    return r;
}

export function normalizeRecords(raw,answers={}) {
    const result={};
    if (!entries(raw)) return result;
    for (const id of Object.keys(sections)) {
        const r=valuesFor(id,raw[id],answers?.[id]);
        if (Object.keys(r).length) result[id]=r;
    }
    return result;
}
// Intake and report share the same private prompts. Never insert names, contact
// details or financial terms in task labels, which may be reused elsewhere.
export function recordActions(state) {
    const {coverage:c={},benefits:b={},documents:d={}}=normalizeRecords(state.records,state.answers);
    const list=[];
    function add(domain,id,status,title,action,why,ask) {
        list.push({id:'record-'+id,domain,status,title,action,why,ask,private:true});
    }
    if (['May run out first','Already out'].includes(c.refill)) {
        add('coverage','refill','urgent','Medicine supply',
            'Call the pharmacist and prescriber now about the supply gap. If a plan decision is pending, ask about urgent review.',
            'An insurance decision may come after the next dose is due.',
            'Will there be enough medicine until this is resolved? What should we do today?');
    } else if (rxIssues.includes(c.prescriptions)) {
        const advice={
            'Cost is a barrier':['Ask the pharmacist about costs and the benefits counselor about prescription assistance.','Are there covered alternatives to discuss with the prescriber or programs that could reduce costs?'],
            'Approval or exception needed':['Ask the plan and prescriber who will send the approval or exception request.','What does the plan need, and when should we check for a decision?'],
            'Pharmacy or refill issue':['Check the refill date and which pharmacies the plan accepts.','Can the regular pharmacy fill this prescription, and when can it be collected?'],
            'No drug coverage':['Ask a benefits counselor about prescription coverage and assistance.','What can help with prescription costs while we explore coverage?'],
        }[c.prescriptions];
        add('coverage','drug-access','gap','Prescription access',advice[0],
            'The next refill may depend on the plan or the pharmacy.',advice[1]);
    } else if (c.prescriptions==='Not sure') {
        add('coverage','verify-drugs','unknown','Prescription access',
            'Ask the pharmacy to check the next refill and likely out-of-pocket cost.',
            'Coverage and refills have not been confirmed.','Which prescriptions need a coverage check before the next refill?');
    }
    if (['A provider is out of network','Need to check'].includes(c.network)) {
        add('coverage','network',c.network==='Need to check'?'unknown':'gap','Usual providers',
            'Confirm which doctors and hospitals the plan covers before booking.',
            'A provider may accept some plans but not others.',
            'Is this location covered for the service we need? If not, who is covered nearby?');
    }
    if (c.access==='Need to ask the plan') add('coverage','consent','help','Calling for someone else',
        'Ask the insurer what permission a helper needs for the next call.',
        'The person can choose who participates and what to share.',
        'Can we call together? What would be needed for a future call without me?');
    if (c.applying==='Check a pending decision') add('coverage','application','help','Insurance application',
        'Contact the office handling the application and confirm what is still needed.',
        'A missing document could delay a decision.',
        'When should we expect an answer, and who can help with care while we wait?');
    if (c.renewal && c.renewal!=='No change expected') add('coverage','renewal',
        c.renewal==='Coverage ending soon'?'urgent':c.renewal==='Not sure'?'unknown':'help','Coverage dates',
        c.renewal==='Coverage ending soon'?'Contact the plan or a benefits counselor today to confirm when coverage ends and how to avoid a gap.':'Check the next enrollment or renewal date with the plan.',
        'A change in coverage can affect prescriptions and access to usual providers.',
        'What changes, when does it take effect and what do we need to do before then?');
    if (b.policy==='Not sure') add('benefits','locate-policy','unknown','Possible insurance benefits',
        'With permission, check insurance records for a long-term care benefit or a life policy with care benefits.',
        'The family may need the insurer to confirm whether a policy is active.',
        'Does the policy include a care benefit and who can request the terms?');
    if (b.claim==='Denied or ending') add('benefits','claim-decision','urgent','Claim decision',
        'Review the written decision now and ask the insurer about deadlines and next steps.',
        'A review deadline or a gap in payments could affect care.',
        'What are the reasons, the deadline for review and any options while we wait?');
    if (b.claim==='Waiting for a decision') add('benefits','claim-update','help','Claim follow-up',
        'Ask the claims office when to expect a decision and which records are still needed.',
        'A pending claim may still need a care assessment or supporting records.',
        'Who is handling the claim, what is outstanding and when should we follow up?');
    if (b.interim && b.interim!=='Help confirmed') {
        const urgent=b.interim==='Essential help missing now';
        add('benefits','interim',urgent?'urgent':'gap','Help while waiting',
            urgent?'Contact the care team and local aging services today about missing help. If there is immediate danger in the U.S., call 911.':'Arrange a backup for the time before payments begin.',
            'The first day care is needed may come before a policy starts paying.',
            'Which visits are still uncovered while we wait, and who can start in time?');
    }
    if (b.waiting && b.waiting!=='No wait confirmed') {
        const term=b.waiting==='Days of eligible care'?'Which visits qualify, do separate visits on one day count once, and what proof do we need?':
            b.waiting==='Calendar days'?'What starts the count, which date ends it and where can we see that in writing?':
            'Are these calendar days or days with eligible care, and when does counting start?';
        add('benefits','wait','help','Waiting period','Ask the insurer to confirm how waiting days count and when payment could start.',
            'A number of days alone cannot establish the first day of payment.',term);
    }
    if (b.setting==='Not sure') add('benefits','setting','unknown','Care setting',
        'Ask the insurer about services in the place where care is planned.',
        'Eligibility for home visits and for a care residence may differ.',
        'Which settings qualify, and are there different limits at home and in a residence?');
    if (b.provider && b.provider!=='Yes, in writing') add('benefits','provider',b.provider==='Need to check'?'unknown':'gap','Eligible providers',
        'Check the proposed provider with the claims office before relying on payment.',
        'A policy may restrict which providers or services count.',
        'What qualifications are required? Can we get a written answer for this exact provider?');
    if ((b.limits && b.limits!=='Confirmed in writing') || (b.trigger && b.trigger!=='Yes, in writing') || b.claim==='Need to start') {
        add('benefits','terms','help','Claim paperwork',
            'Request a written list of claim requirements, payment caps and receipts to keep.',
            'Care needs, provider qualifications and documentation can all affect a claim.',
            'Who assesses eligibility, what must be submitted and how long can payments last?');
    }
    if (d.will==='Not sure'||d.original==='Not sure') add('documents','locate-will','unknown','Locating the will',
        'Ask privately whether a will exists and who knows how to find the original.',
        'Someone may remember an earlier copy. The person can decide who should know where the current one is kept.',
        'Who should we contact to confirm where the current original is held?');
    if (d.will==='No will yet'||d.will===yesWill[1] || ['Find a lawyer','Ask about low-cost help'].includes(d.review)) {
        const noWill=d.will==='No will yet';
        add('documents','will','help','Last will and testament',
            d.review==='Appointment scheduled'?'Prepare questions about the will for the scheduled appointment.':
            d.review==='Talk privately first'?'Offer a private conversation about the person’s wishes before arranging a legal review.':
            d.review==='Ask about low-cost help'?'Ask local legal aid about an affordable estate planning consultation.':
            noWill?'Ask whether the person would like help talking with an estate lawyer about a will.':
            'Ask a local estate lawyer to review what the person wants to leave in place.',
            'A will concerns affairs after death. Requirements and options vary by state.',
            noWill?'What choices would I have with or without a will in my state?':'Which changes in my life or wishes should we account for?');
    }
    if (d.executor && d.executor!=='Named and willing') {
        const unavailable=d.executor==='No longer available';
        add('documents','executor',unavailable?'gap':'help','Executor',
            unavailable?'Ask an estate lawyer how to review the executor named in the will.':'With permission, check whether the named executor is willing and available.',
            'An executor handles estate responsibilities after death. Availability can change.',
            'Who could serve if the first choice is unavailable, and how should that be recorded?');
    }
    if (['Before a recent change','Never checked','Not sure'].includes(d.beneficiaries)) add('documents','beneficiaries','help','Beneficiary designations',
        'Ask the institution how to review beneficiary choices privately.',
        'A change in the family may make it worth checking current designations.',
        'Can we check the current designations and ask an adviser how they fit with the will?');
    if (['Needs review','No living will','Not sure'].includes(d.livingWill)) add('documents','living-will','help','Living will',
        'Ask the care team about recording or reviewing medical wishes.',
        'Medical choices deserve a separate conversation from who receives property.',
        'What would I want my care team to know if I could not speak for myself?');
    for (const [k,short,title,people] of [['healthAgent','health','Health care representative','health decisions'],['financialAgent','finance','Financial authority','financial matters']]) {
        if (d[k] && d[k]!==agents[0]) add('documents',short,d[k]==='Not sure'?'unknown':'help',title,
            'Ask a local adviser how to document the person’s choice for '+people+'.',
            'A trusted helper may need specific authority before acting.',
            'Who could help with '+people+', when could they act and what permission would they need?');
    }
    if (d.backup && d.backup!=='Backup confirmed') add('documents','backup','help','Backup representatives',
        'Discuss a backup for each role and ask a local adviser how to record those choices.',
        'One person may be willing to help with health decisions but unavailable for another role.',
        'What would happen if the first choice could not serve?');
    return list;
}

export function renderRecords(root,id,state,changed) {
    if (!Object.hasOwn(sections,id)) return;
    const answer=state.answers?.[id];
    const section=sections[id];
    root.replaceChildren();
    if (answer?.code==='skip') return;
    state.records=normalizeRecords(state.records,state.answers);
    const draft=state.records[id]||{};
    const self=state.profile?.role==='self';
    const panel=el('section','awr-panel');
    const heading=el('h3','awr-heading',section.title);
    heading.id='awr-heading-'+id;
    panel.setAttribute('aria-labelledby',heading.id);
    panel.append(el('p','awr-caption','Optional · Full private report only'),heading,
        el('p','awr-intro',section.intro));
    if (id==='documents') panel.append(el('p','awr-intro','Use first names or roles only. Leave out addresses, account details and exact storage locations.'));
    if (id==='benefits') panel.append(el('p','awr-intro','Keep policy numbers, claim numbers and dollar amounts off this page.'));
    const fields=new Map();
    const groups=[];
    const alert=el('div','awr-warning');
    alert.setAttribute('aria-live','polite');
    let message='';
    function refresh() {
        for (const [k,{node,input,when,hint,current}] of fields) {
            const show=active(when,draft,answer);
            node.hidden=!show;
            if (!show) {
                delete draft[k];
                if (hint) hint.textContent='';
                input.value='';
            }
            if (current) current.textContent=input.selectedOptions[0]?.text || '';
        }
        for (const group of groups) group.hidden=!group.querySelector('.aw-field:not([hidden])');
        if (Object.keys(draft).length) state.records[id]=draft;
        else delete state.records[id];
        const urgent=recordActions(state).filter(a=>a.domain===id&&a.status==='urgent');
        const text=urgent.map(a=>a.action).join(' ');
        if (text!==message) {
            message=text;
            alert.textContent=text;
            if (text && panel.isConnected) alert.scrollIntoView({block:'nearest'});
        }
    }
    for (const part of section.groups) {
        const grid=el('div','awr-grid');
        const group=el('fieldset','awr-group',el('legend','',part.title),grid);
        for (const [k,,prompt,spec,when] of part.fields) {
            const options=Array.isArray(spec)?{options:spec}:spec;
            const hint=spec.digits && el('span','awr-error');
            if (hint) hint.setAttribute('aria-live','polite');
            const node=field(self?prompt:proxy[k]||prompt,draft[k],(v,input)=>{
                const value=clean(v,spec);
                if (hint) hint.textContent=v && !value ? 'Enter whole days using up to four digits.' : '';
                if (value!==v) input.value=value;
                if (value.trim()) draft[k]=value;
                else delete draft[k];
                refresh();
                changed(id);
            },{id:'awr-'+k,...options,hint});
            const input=node.lastChild;
            if (spec.digits) input.inputMode='numeric';
            // Native selects truncate long answers on small screens. Allow the
            // selected text to wrap, keeping the native picker and label.
            const current=options.options && el('span','awr-current');
            if (current) {
                current.setAttribute('aria-hidden','true');
                node.append(el('span','awr-picker',input,current));
            }
            fields.set(k,{node,input,when,hint,current});
            grid.append(node);
        }
        groups.push(group);
        panel.append(group);
    }
    panel.append(alert);
    refresh();
    root.append(panel);
}

function resources(id,state) {
    const nc=state.profile?.state==='North Carolina';
    if (state.profile?.state==='Outside the U.S.') return [];
    if (id==='benefits' && state.records?.benefits?.policy==='No policy') return ['Eldercare Locator · 800-677-1116','https://eldercare.acl.gov/home'];
    if (id==='benefits') return ['Guide to long-term care insurance (PDF)','https://content.naic.org/sites/default/files/publication-ltc-lp-shoppers-guide-long-term.pdf'];
    if (id==='documents') return nc ?
        ['Legal Aid of North Carolina','https://legalaidnc.org/resource/advance-directives/'] :
        ['Choosing a health care proxy','https://www.nia.nih.gov/health/advance-care-planning/choosing-health-care-proxy'];
    if (state.answers?.coverage?.code==='none') return ['HealthCare.gov · Help applying for coverage','https://www.healthcare.gov/apply-and-enroll/get-help-applying/'];
    return nc ? ['NC Medicare counseling · 855-408-1212','https://www.ncdoi.gov/consumers/medicare-and-seniors-health-insurance-information-program-shiip'] :
        ['Independent Medicare counseling','https://www.shiphelp.org/what-we-do/'];
}

export function recordsReport(host,state) {
    const records=normalizeRecords(state.records,state.answers);
    const actions=recordActions(state);
    for (const [id,r] of Object.entries(records)) {
        const section=sections[id];
        const all=el('section','awr-record');
        const heading=el('h3','awr-heading',section.title);
        const block=el('div','awr-record-top',heading,el('span','awr-caption','Private'));
        all.append(block);
        const context=id==='coverage'?planTypes(state.answers):id==='documents'?reviewTriggers(state.answers):[];
        if (context.length) all.append(el('p','awr-context',el('strong','',id==='coverage'?'Coverage selected · ':'Changes to review · '),context.join(' · ')));
        const dl=el('dl','awr-ledger');
        for (const group of section.groups) {
            for (const [k,short] of group.fields) {
                if (r[k]) dl.append(el('div','',el('dt','',short),el('dd','',r[k])));
            }
        }
        all.append(dl);
        const tasks=actions.filter(a=>a.domain===id);
        const focus=tasks.find(a=>a.status==='urgent')||tasks.find(a=>a.status==='gap')||tasks[0];
        const ask=focus?.ask || {
            coverage:state.answers?.coverage?.code==='none'?'Which coverage options can we apply for now, and where can we get care while we wait?':
                'What does the plan cover and who can confirm our share of the cost in writing?',
            benefits:r.policy==='No policy'?'What local services could help with the cost of care, and are there waiting lists?':
                'Which services could be covered, and what must we arrange before using them?',
            documents:'Who should know how to find the current documents, and what would prompt a review?',
        }[id];
        const [title,url]=resources(id,state);
        all.append(el('div','awr-call',
            el('strong','',focus?.status==='urgent'?focus.action:'A question to take to the conversation'),
            el('p','','“'+ask+'”'),url&&link(title,url)));
        host.append(all);
    }
}

export function recordsSample() {
    return {
        coverage:{
            insurer:'Example retiree plan',memberPhone:'919-555-0142',network:'Confirmed with the plan',
            access:'Need to ask the plan',prescriptions:'Yes',drugPlan:'Example drug plan'
        },
        benefits:{policy:'Not sure'},
        documents:{
            will:yesWill[1],original:'With a lawyer',executor:'Need to ask',executorName:'Tess',
            review:'Appointment scheduled',livingWill:'Current',healthAgent:agents[0],healthName:'Tess',
            financialAgent:agents[0],financeName:'Brother',backup:'Backup confirmed'
        }
    };
}
