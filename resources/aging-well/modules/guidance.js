import { age, neededChecks, tracked, byNeed } from './model.js';

// Patterns are transparent planning prompts. No test score, diagnoses, billable time or eligibility from answers.
export function connections(s,items,stats) {
    const p=s.profile, list=[];
    const flagged=(...ids)=>items.some(i=>ids.includes(i.id)&&['help','gap','urgent'].includes(i.status));
    const add=(title,body)=>list.push({title,body});
    if (flagged('discharge') && (flagged('medicines','skilled','mobility','help')||p.livesWith==='Lives alone'))
        add('Rehearse the first night home','Before discharge, ask the team to walk through entry, transfers, the updated medicine list, equipment, food and who will be present. Confirm the first actual visit and a number to call if it falls through.');
    if (flagged('bathing','mobility','falls','toilet') && (neededChecks(p).some(c=>['stairs','bath','access','entry'].includes(c[0]))||flagged('layout')))
        add('Walk the full route', 'Ask a clinician or occupational therapist to look at the route from bed to bathroom, steps and how the person gets in and out. Find out what help is needed while changes are pending.');
    if (flagged('night','toilet')&&(p.livesWith==='Lives alone'||flagged('caregiver','backup','mobility','network')))
        add('Who can respond overnight?', 'A daytime visit cannot cover an unpredictable call at night. Identify a person who has agreed, has access and can provide the help needed. Ask what happens if two people call at once.');
    if (flagged('food')&&flagged('meals','senses','mobility','bills'))
        add('Follow a meal from the door to the table','Check that a meal can be brought inside, opened, heated and eaten. Ask the care team about chewing, swallowing or weight changes separately from arranging food.');
    if (flagged('memory','routines')&&flagged('medicines','driving','bills','digital','meals'))
        add('Bring examples from familiar routines','Record what changed and when, including ordinary tasks that now need prompts. Ask for the person’s perspective and bring examples to a clinician. Sudden confusion needs emergency help.');
    if (flagged('driving')&&flagged('connection','purpose','team','senses'))
        add('Try a complete round trip','Choose one meaningful outing. Confirm the trip from the door to a seat, help at the destination and a return ride at the right hour. Ask about fares, wait lists and accessibility.');
    if (flagged('caregiver','backup','help')&&(flagged('bathing','mobility','skilled','night')||stats.fragile||stats.open))
        add('Agree on a backup before the next change','Write down the one task that cannot wait. Check whether a second person has the skills and availability. Keep it open until someone agrees and the person receiving help is comfortable.');
    if (flagged('coverage','benefits','bills') && flagged('help','hiring','bathing','skilled','discharge'))
        add('Ask about each service separately','Break the quote into personal help, skilled care, transport and equipment. Ask the plan about each one. Medicare generally excludes ongoing personal care alone. Keep a backup for anything awaiting approval.');
    if (flagged('identity','choice','goals')||p.role==='other')
        add('Keep the person in the decision','Ask what they want to protect before proposing help. If your views differ, write both down. Choose one small change to try and set a date to ask how it went.');
    if (p.livesWith==='Lives alone'&&flagged('emergency','digital','network'))
        add('Try the check-in together','Agree on how someone would reach help without a phone in hand, who would notice a missed check-in and whether they could get inside with permission.');
    return list;
}

export function livingOptions(s,items) {
    const code=items.find(i=>i.id==='living')?.code;
    const observed=i=>tracked(i)&&i.status!=='unknown';
    const night=items.some(i=>['night','toilet'].includes(i.id)&&observed(i));
    const help=items.filter(i=>['bathing','toilet','mobility','meals','night','medicines','upkeep','driving'].includes(i.id)&&observed(i)).map(i=>i.title.toLowerCase());
    const include=id=>items.some(i=>id.includes(i.id)&&observed(i));
    const options=[
        ['stay','Stay in the current home',
            neededChecks(s.profile).length?'Work through the home checklist and verify access before changing the schedule.':'Check that a difficult day, a missed visit and an outage all have a workable response.',
            'Which change would let the person keep their usual routine? What would still be hard?'],
        ['support','Add support at home',
            help.length?'Confirm who can help with '+help.join(', ')+'. Check the actual days and times.':'Compare rides, meal delivery, a day program, scheduled visits and respite as needed. Check minimum shifts and cancellations.',
            'Who comes if the regular helper is away? What skills do they have and what is billed?'],
        ['independent','An accessible home or independent living',
            'Check steps, bathroom layout, meals, transport and distance from friends. Confirm which personal services would need separate arrangements.',
            'Which services are actually included, and what happens if I need more help?'],
        ['family','Live with family or friends',
            'Test privacy, stairs, space for equipment, work schedules and effects on the whole household. Agree on finances and time off.',
            'Could we try a short stay first? What happens if a helper becomes ill?'],
        ['assisted','Assisted living',
            'Check the exact hands-on tasks staff provide, charges for extra care, medication assistance, night staffing and conditions for moving again.',
            night?'If I need help at 2 a.m., who responds, how quickly and at what cost?':'Can we see a written plan and a sample bill for a typical month, including extras?'],
        ['memory','Specialized memory support',
            'Compare familiar routines at home and in residences. Ask about freedom of movement, distress, training, safe exits and meaningful activities.',
            'How would staff learn what helps this person feel at ease?'],
        ['nursing','Nursing care or short-term rehabilitation',
            'Ask the clinical team what skills and monitoring are needed, for how long, and whether rehabilitation has a return-home goal.',
            'Which services are skilled, when will needs be reviewed and what could insurance cover?']
    ];
    const wanted=new Set([code==='ok'?'stay':code,'stay','support','assisted']);
    if (include(['housing','layout','living'])) wanted.add('independent');
    if (include(['memory','routines'])) wanted.add('memory');
    if (include(['discharge','skilled'])) wanted.add('nursing');
    if (code==='compare'||include(['caregiver','network'])) wanted.add('family');
    return options.filter(o=>wanted.has(o[0])).sort((a,b)=>Number(b[0]===code)-Number(a[0]===code));
}

export function contacts(s,items,resources) {
    const p=s.profile, nc=p.state==='North Carolina';
    const county=(p.county||'').trim().toLowerCase().replace(/\s+county$/,'');
    const needs=items.filter(tracked).sort(byNeed);
    const options=s.answers.benefits?.more?.check||[];
    const coverage=s.answers.coverage?.more?.plans||[];
    const choices=[...options,...coverage];
    const keep=(r)=>{
        if (r.nc&&!nc) return false;
        if (r.county) return r.county.toLowerCase()===county;
        if (['locator','nc-options'].includes(r.id)) return true;
        if (['abuse','nc-aps'].includes(r.id)) return needs.some(i=>i.id==='pressure');
        if (/pace$/.test(r.id)&&((age(p.birth)??99)<55||!choices.includes('PACE'))) return false;
        if (r.id==='va') return choices.some(a=>/veteran|military/i.test(a));
        if (r.id==='policy') return s.answers.benefits?.code==='policy'||choices.some(a=>/insurance|life policy/i.test(a));
        if (r.id==='nc-repairs'&&neededChecks(p).some(c=>['stairs','bath','entry','access'].includes(c[0]))) return true;
        if (r.id==='emergency-plan'&&p.power==='Backup needed') return true;
        if (r.id==='wellness') return true;
        return r.domains.some(id=>needs.some(i=>i.id===id));
    };
    return resources.filter(keep).map(r=>{
        const match=needs.find(i=>r.domains.includes(i.id));
        return {...r,reason:r.county?'Local contact':match?.title||'General planning',weight:r.county?-10:r.nc?-5:match?needs.indexOf(match):100};
    }).sort((a,b)=>a.weight-b.weight);
}
