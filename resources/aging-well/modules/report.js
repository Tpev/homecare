import { $, el, button, icon, link, dialog, focusTop, dateText, onDay } from './ui.js';
import { chapters, age, answered, attention, byNeed, findings, fullFindings, house, levels, neededChecks, roles, snapshot, taskRows, tracked } from './model.js';
import { renderPlanReport, planStats } from './planner.js';
import { connections, livingOptions, contacts } from './guidance.js';
import { trackTasks } from './tracking.js';
import { medicalReport } from './medical.js';
import { recordsReport } from './records.js';
import { clearBook } from './book.js';

const muted = text => el('p','report-muted',text);
const tag = status => el('span','tag '+status,levels[status]);
const row = (title,body,ask) => el('article','line',el('h4','',title),el('p','',body),ask&&el('p','call','“'+ask+'”'));
const showEdit = (ctx,n,text='Edit answers') => !ctx.sample&&button(text,()=>ctx.edit(n),'text-btn screen');
const medical = ['change','health','team','discharge','medicines','skilled','senses','bathing','toilet','mobility','falls','food','night','memory','routines'];
const sourceLine = 'Based on the answers you gave. This planning guide cannot diagnose, determine benefits or establish whether a living arrangement is safe.';
const privacyLine = 'PDFs and printouts have no password. Preview this copy and agree on who may see it.';
function reportBar(host,mode,ctx,choose) {
    const modes=el('div','mode-switch');
    for (const [id,label] of [['full','Full report'],['family','Family copy'],['visit','Clinician copy']]) {
        const b=button(label,()=>choose(id),'');
        b.setAttribute('aria-pressed',String(mode===id)); modes.append(b);
    }
    const print=button('Print / Save PDF',async()=>{
        await document.fonts.ready;
        if (print.isConnected) window.print();
    });print.prepend(icon('print'));
    host.append(el('div','report-bar screen',modes,print));
    const details={
        full:'For your records. Includes medical contacts, medicines, insurance, will details, notes and costs when entered. Birth date is omitted.',
        family:'Shorter copy with selected daily needs and the support calendar. No names, free text, costs, private topics or individual answers. The schedule can still be sensitive.',
        visit:'Selected health concerns, including care costs or money difficulties mentioned in those answers. Names, private topics, budgets and notes are omitted.'
    };
    host.append(el('p','report-hint screen',details[mode]+' '+privacyLine));
    if(ctx.sample) host.append(el('div','sample-note screen',el('b','','Fictional example · Prices are illustrative.'),button('Start my own review',ctx.start,'btn')));
}
function overview(host,s,items,stats,actions,ctx) {
    const p=s.profile;
    const goal=p.goal?.trim();
    const counts=keys=>items.filter(i=>keys.includes(i.status)).length;
    const confirmed=items.filter(answered).length;
    const needs=counts(['urgent','danger','gap']);
    const verify=counts(['unknown']);
    const top=el('div','priority-list');
    const heading=el('h3','','First steps');
    function nextSteps() {
        top.replaceChildren();
        const open=actions.filter(a=>!s.track[a.key]?.done);
        heading.textContent=open.length?'Where to start':'Looking ahead';
        if (!open.length) top.append(el('p','',confirmed<42?'Return to the areas you left open, or add a personal task to the checklist.':'Choose a date to check what still works, what needs adjusting and how the main helper feels.'));
        open.slice(0,3).forEach((a,i)=>{
            const t=s.track[a.key];
            const details=[t?.owner,t?.due&&'Target '+dateText(t.due)].filter(Boolean);
            top.append(el('article','priority',el('span','',String(i+1)),el('div','',
                el('h4','',a.action),a.why&&el('p','',a.why),details.length?muted(details.join(' · ')):null)));
        });
    }
    const title=p.name?.trim()?p.name.trim()+'’s care plan':'Your care plan';
    const subtitle=[p.birth&&'Age '+age(p.birth),p.state,p.reason].filter(Boolean).join(' · ');
    host.append(el('div','report-hero',el('div','',el('p','eyebrow','The Aging Well Review'),el('h2','',title),
        el('p','',subtitle||'Your priorities, options and next steps')),
        el('div','hero-date',el('span','','Review started'),el('strong','',dateText(s.created)))));
    if (goal) host.append(el('p','report-quote','“'+goal+'”'));
    const intent=roles.find(r=>r[0]===p.role)?.[1];
    host.append(muted([intent,p.relationship,p.seen&&'Last at home · '+p.seen].filter(Boolean).join(' · ')));
    if (p.concern) host.append(el('p','perspective',el('strong','','A family or helper’s perspective'),p.concern));
    for (const i of actions.filter(attention)) host.append(el('div','advice warning',el('strong','',i.action),el('p','',i.why)));
    const block=(n,t)=>el('span','',el('b','',String(n)),t);
    host.append(el('div','report-counts', block(counts(['ok']),'Working well'),block(counts(['help']),'Support or planning'),
        block(needs,'Need attention'),block(verify,'To verify')),
        el('p','report-muted answer-count',confirmed+' of 42 areas answered. '+counts(['skip'])+' skipped. '+counts(['blank'])+' not yet reached.'));
    if (stats.visits) host.append(el('p','week-summary',stats.summary));
    host.append(heading,top);
    if (!ctx.sample) {
        const missed=items.findIndex(i=>!answered(i));
        host.append(el('div','next-actions screen',showEdit(ctx,1,'Edit personal details'), missed>=0&&showEdit(ctx,missed+3,'Review remaining areas')));
    }
    nextSteps();
    return nextSteps;
}

function dashboard(host,s,items,stats,ctx) {
    const p=s.profile;
    const uncertain=items.filter(i=>i.status==='unknown');
    const strong=items.filter(i=>i.status==='ok');
    const finding=items.filter(i=>tracked(i)&&i.status!=='unknown').sort(byNeed)[0];
    const narrative=el('div','report-grid highlights');
    if(strong.length) narrative.append(row('Keep what works',strong.slice(0,3).map(i=>i.title).join(' · ')+'. '+strong[0].strength));
    if(stats.visits) {
        const [low,high]=stats.billedHours||[];
        const estimate=high?' New paid coverage for the priced gaps would be '+Number(low.toFixed(2))+(low!==high?' to '+Number(high.toFixed(2)):'')+' billed hours per week. See the exclusions in Week & costs.':' Confirm how long each visit takes and who will be there.';
        narrative.append(row('Time to cover',stats.summary+estimate));
    } else if (finding) narrative.append(row('A conversation to start',finding.why,finding.ask));
    if (p.role==='other' || uncertain.length) {
        const first=uncertain[0]||items.find(i=>!answered(i));
        narrative.append(row('Check together',first?'Ask about '+first.title.toLowerCase()+' before assuming help is needed.':'Read the summary back. Ask what is missing and which changes would feel welcome.',first?.question));
    }
    if(narrative.children.length) host.append(narrative);
    host.append(el('h3','','Seven parts of daily life'),muted('The number shows areas answered in each section. The suggested focus reflects the highest-priority finding in that section.'));
    const bands=el('div','bands');
    chapters.forEach((title,i)=>{
        const list=items.slice(i*6,i*6+6);
        const focus=list.slice().sort(byNeed).find(tracked)||list.find(x=>!answered(x));
        const count=list.filter(answered).length;
        const mark=el('span','segments');
        mark.setAttribute('aria-hidden','true');
        for (const x of list) mark.append(el('i',x.status));
        const group=el('div','band',el('div','',el('strong','',title),el('small','',count+' / 6 answered')),
            mark,el('div','',tag(focus?.status||'ok'),el('small','',focus?.title||'All six reviewed')));
        if (!ctx.sample) {
            const b=showEdit(ctx,focus?items.indexOf(focus)+3:i*6+3,'Review');
            b.setAttribute('aria-label','Revisit '+title);
            group.append(b);
        }
        bands.append(group);
    });
    host.append(bands,el('p','report-muted','Each segment is one topic in the order shown under 42 areas. Green means working well or supported, amber calls for a plan or verification, and red signals a prompt or emergency concern. Empty segments remain open.'));
}
function appointment(host,items,standalone) {
    const selected=items.filter(i=>medical.includes(i.id)&&tracked(i)&&!i.private).sort(byNeed);
    host.append(el('p','',standalone?'Bring a current list of medicines, supplements and the dates things changed. Highlight what you most want to be able to do.':'Bring this list to a visit. Ask what to do if a concern changes before your next appointment.'));
    if (!selected.length) host.append(row('At the next routine visit','Bring up any changes since the last appointment, including energy, mobility, memory, sleep, hearing and vision.','Which preventive services and medicine reviews are due?'));
    for (const i of selected) {
        const line=row(i.title,i.label,i.ask);
        if (i.details.length) line.insertBefore(muted(i.details.map(d=>d.value).join(' · ')),line.lastChild);
        if (attention(i)) line.prepend(el('strong','error',i.action));
        host.append(line);
    }
    host.append(el('div','paper-lines',el('p','','What changed and when'),el('p','','What we agreed to try'),el('p','','Who will follow up and when')));
    host.append(muted('Discuss sensitive topics privately. For immediate danger or sudden confusion, call 911 in the U.S.'));
}
function familyCopy(host,s,items,ctx) {
    const share=items.filter(i=>!i.private&&tracked(i)&&!['danger','urgent'].includes(i.status)
        && ['goals','identity','dependents','network','bathing','toilet','mobility','food','night','connection','purpose','meals','upkeep','driving','layout','digital','help','backup','hiring','housing','living'].includes(i.id));
    host.append(el('p','','For a family conversation. This short copy leaves out private and urgent issues. Check the full review separately. Confirm changes with the person first.'));
    if (!share.length) host.append(row('A question to start with','Ask what part of the week is going well.','What would make next week easier?'));
    for (const i of share.sort(byNeed)) {
        const line=row(i.title,i.action,i.ask);
        line.prepend(el('span','family-tick',s.track[i.id+'-'+i.code]?.done?'Done':'To discuss'));
        host.append(line);
    }
    const tasks=s.plan.tasks||[];
    // Build the short copy with no quotes or user text. The planner masks private details too.
    if (tasks.length) {
        const wrapper=el('div');
        // Map the same helper to the same opaque ID, even in a backup role.
        const ids=new Map();
        function alias(name) {
            const key=name?.trim().toLowerCase();
            if (!key) return '';
            if (!ids.has(key)) ids.set(key,'Helper '+(ids.size+1));
            return ids.get(key);
        }
        const redacted=tasks.map(t=>({...t,name:'',helper:alias(t.helper),backup:alias(t.backup)}));
        renderPlanReport(wrapper,{plan:{tasks:redacted}},share);
        wrapper.querySelectorAll('.aw-private,.awp-entries,.awp-contingency,.awp-ideas').forEach(n=>n.remove());
        host.append(wrapper);
    }
    host.append(row('For the next family check-in','Agree on who does each task, the time and a substitute. Start with one change and ask how it went in seven days.','If the main helper is away for two days, what stops working first?'));
    host.append(el('div','paper-lines',el('p','','Agreed action'),el('p','','Who and when'),el('p','','Backup plan')));
}
function homeReport(host,s,items,ctx) {
    const p=s.profile;
    const data=el('dl','report-data');
    for (const [k,label] of house) if (p[k]) data.append(el('div','',el('dt','',label),el('dd','',p[k])));
    const checks=neededChecks(p);
    if(data.children.length) host.append(data);
    else host.append(muted('No home details recorded. At the next visit, check the route from the street to the bedroom, bathroom and kitchen.'));
    for (const [,title,action] of checks) host.append(row(title,action));
    if (!checks.length) host.append(row('Take a walk together','Check doorways and exits, railings, floors, lighting, cooking, smoke and carbon monoxide alarms and access to a phone. Mark anything you have not seen for later.'));
    host.append(row('If the routine changes','Check what happens after dark, in bad weather and when the usual helper is away. Agree on a backup before relying on a new arrangement.'));
    host.append(showEdit(ctx,2,'Update home details')||'');
}
function appendix(host,s,items,ctx) {
    host.append(muted('The answers behind your plan. Private topics appear only in this full copy. Skipped and unanswered areas remain open.'));
    chapters.forEach((title,i)=>{
        const section=el('div','domain-chapter',el('h3','',String(i+1).padStart(2,'0')+'   '+title));
        items.slice(i*6,i*6+6).forEach((item,j)=>{
            const index=i*6+j;
            const itemRow=el('article','line domain-result',
                el('div','line-top',el('h4','',item.title),tag(item.status)));
            if (answered(item)) {
                itemRow.append(el('p','',item.label));
                for (const d of item.details) itemRow.append(muted(d.label+'   '+d.value));
                if (item.status==='ok') itemRow.append(el('p','tip',item.strength));
                else itemRow.append(el('p','tip',el('strong','',item.action),' '+item.why),el('p','call','“'+item.ask+'”'));
            } else itemRow.append(muted('Still open. '+item.question));
            if (!ctx.sample) itemRow.append(showEdit(ctx,index+3,'Review '+item.title.toLowerCase()));
            section.append(itemRow);
        });
        host.append(section);
    });
}
function followUp(host,s,items,ctx) {
    host.append(row('7-day check · '+dateText(onDay(7,s.created+'T12:00:00')),'Did the agreed visits happen? Was the support welcome? Confirm one remaining task and check how the main helper is doing.'),
        row('30-day check · '+dateText(onDay(30,s.created+'T12:00:00')),'Check the actual bills and any benefit decisions. Revisit the activity you wanted to keep doing and adjust the plan.'),
        row('90-day check · '+dateText(onDay(90,s.created+'T12:00:00')),'Revisit the full week. Review sooner after a fall, hospital visit, move, missed support or change in health. Seek timely professional help for new concerns.'));
    const before=s.previous;
    if (before) {
        const changes=items.map((i,n)=>i.status!==before.statuses[n]?i.title+' · '+levels[before.statuses[n]]+' → '+levels[i.status]:null).filter(Boolean);
        host.append(el('h3','','Since '+dateText(before.date)),changes.length?
            el('ul','',...changes.map(t=>el('li','',t))):muted('No changes in the 42 status labels since this comparison point.'));
    }
    if (!ctx.sample) {
        const text=before?'Replace comparison point':'Record today for comparison';
        host.append(el('div','advice screen',el('p','','Keep a snapshot of the 42 current status labels. Update the answers at your next review and see which labels changed. Download a new protected file to keep these changes.'),
            button(text,()=>{
                function take() { s.previous=snapshot(s);ctx.mark();ctx.refresh();$('follow-up').scrollIntoView(); }
                if (!before) take();
                else dialog('Replace the comparison?',el('p','','The previous set of status labels will be replaced by today’s. Your answers and checklist stay in place.'),button('Replace',()=>{$('modal').close();take();}));
            },'text-btn')));
        host.append(el('div','next-actions screen',ctx.save&&button('Save my work',ctx.save),
            button('Review answers',()=>ctx.edit(3),'btn soft')));
    }
}
function resourcesPage(host,s,items,ctx) {
    if (s.profile.state==='Outside the U.S.') host.append(el('p','advice','These services and emergency numbers are for the U.S. Ask local aging services where you live for equivalent help.'));
    host.append(muted('Start with the listed contact for your area or need. Confirm availability, fees and eligibility. No application or referral has been sent.'));
    const list=contacts(s,items,ctx.resources);
    const needs=items.filter(tracked);
    const funding=needs.filter(i=>['bills','coverage','benefits'].includes(i.id));
    if (funding.length) {
        host.append(el('h3','','Questions about paying for care'));
        for (const i of funding) host.append(row(i.title,i.action,i.ask));
        host.append(muted('Keep your plan card, written notices, service descriptions and quotes handy. Ask when a decision is due, how to appeal and what help is available while you wait.'));
    }
    const grid=el('div','report-grid');
    for(const r of list) {
        const contact=el('article','contact',el('p','eyebrow',r.reason),link(r.title,r.url),el('p','',r.description));
        if (r.phone) {
            const phone=link(r.phone,'tel:'+r.phone.replace(/[^\d+]/g,''));
            phone.className='tel';contact.append(phone);
        } else contact.append(el('small','print-only contact-url',r.url.replace(/^https:\/\//,'')));
        grid.append(contact);
    }
    host.append(el('h3','','Where to start'),grid);
    const reason=id=>needs.some(i=>id.includes(i.id));
    const extra=[];
    if (reason(['hiring','bathing','help','mobility','toilet','living'])) extra.push(link('Home Care Assessment · Explore support hours','/tools/home-care-assessment'));
    if (extra.length) host.append(el('h3','','More free LoLo tools'),muted('Each opens separately. Your answers stay here.'),el('ul','',...extra.map(a=>el('li','',a))));
}
function living(host,s,items,stats) {
    const factors=connections(s,items,stats);
    if(factors.length) {
        host.append(el('h3','','How your answers fit together'));
        for(const a of factors) host.append(row(a.title,a.body));
    }
    const keep=s.answers.living?.more?.keep;
    if(keep?.length) host.append(el('p','report-quote','Protect these priorities · '+keep.join(', ')));
    host.append(el('h3','','Compare possible arrangements'),muted('Ask for written details. A preference or a gap starts a conversation and does not decide a move.'));
    for (const [id,title,body,ask] of livingOptions(s,items)) {
        const option=row(title,body,ask);
        if(s.answers.living?.code===id) option.prepend(el('span','tag ok','Your stated preference'));
        host.append(option);
    }
}
export function renderReport(host,s,ctx,mode='full') {
    clearBook();
    host.replaceChildren();
    host.dataset.edition=mode;
    host.dataset.example=String(ctx.sample);
    const items=findings(s);
    const nav=el('nav','report-nav screen');
    nav.setAttribute('aria-label','In this report');
    reportBar(host,mode,ctx,id=>renderReport(host,s,ctx,id));
    host.append(nav);
    let count=0;
    function page(id,label,title,kicker='') {
        const node=el('section','sheet');
        node.id=id;
        const jump=el('a','',label);
        jump.href='#'+id;
        jump.onclick=e=>{e.preventDefault();node.tabIndex=-1;node.focus({preventScroll:true});node.scrollIntoView();};
        nav.append(jump);
        const stamp=ctx.sample?'Fictional example · Illustrative costs':'Started '+dateText(s.created);
        node.append(el('div','report-top',el('span','','LoLo Care    /    '+String(++count).padStart(2,'0')+'    '+label),el('span','',stamp)));
        if(kicker) node.append(el('p','eyebrow',kicker));
        if(title) node.append(el('h2','',title));
        host.append(node);
        return node;
    }
    if (mode==='visit') appointment(page('visit','Clinician copy','Questions for my care team','Aging Well Review'),items,true);
    else if (mode==='family') familyCopy(page('family','Family copy','Our week together','Aging Well Review'),s,items,ctx);
    else {
        const stats=planStats(s,items);
        const actions=taskRows(s,items,stats);
        const full=fullFindings(s,items);
        const update=overview(page('summary','Overview'),s,full,stats,actions,ctx);
        dashboard(page('glance','At a glance','Your strengths and priorities'),s,full,stats,ctx);
        trackTasks(page('actions','Checklist','Your action checklist'),s,actions,ctx,update);
        const week=page('week','Week & costs','Help through the week');
        if(!ctx.sample) week.append(showEdit(ctx,45,'Edit calendar and costs'));
        renderPlanReport(week,s,items);
        const medicalBody=el('div','private-medical');
        medicalReport(medicalBody,s);
        if(medicalBody.childElementCount || !ctx.sample) {
            const sheet=page('care-team','Medical details','Care team and medicines');
            sheet.append(medicalBody.childElementCount?medicalBody:muted('Keep the name of the person’s usual clinician, a pharmacy number, allergies and a current medicine list here if you wish.'));
            if(!ctx.sample) sheet.append(el('div','next-actions screen',showEdit(ctx,10,'Edit care contacts'),showEdit(ctx,12,'Edit medicines')));
        }
        const adminBody=el('div','private-records');
        recordsReport(adminBody,s);
        if(adminBody.childElementCount || !ctx.sample) {
            const sheet=page('arrangements','Coverage & will','Insurance and important documents');
            sheet.append(adminBody.childElementCount?adminBody:muted('Record the answers you know and prepare questions for your plan, agent or lawyer. Leave out policy numbers and document scans.'));
            if(!ctx.sample) sheet.append(el('div','next-actions screen',showEdit(ctx,34,'Edit health coverage'),showEdit(ctx,35,'Edit long-term benefits'),showEdit(ctx,36,'Edit will and decision-makers')));
        }
        homeReport(page('home-plan','Home','A walk through the home'),s,items,ctx);
        living(page('choices','Options','Where and how to live'),s,items,stats);
        resourcesPage(page('local','Resources','Calls worth making'),s,full,ctx);
        appointment(page('visit','Appointment','Questions for my care team'),items,false);
        appendix(page('details','42 areas','Your review, area by area'),s,full,ctx);
        followUp(page('follow-up','Track changes','Come back to the plan'),s,full,ctx);
    }
    nav.hidden=count<2;
    if (count>1) {
        function returnToContents() {
            host.querySelector('.mode-switch button[aria-pressed=true]').focus({preventScroll:true});
            window.scrollTo(0,0);
        }
        host.append(button('Back to contents',returnToContents,'back-to-report screen'));
        for (const section of host.querySelectorAll('.sheet')) {
            section.append(button('Back to contents',returnToContents,'back-inline text-btn screen'));
        }
    }
    host.append(el('p','report-hint report-limits',sourceLine+' In the U.S., call 911 for immediate danger. Keep printed and saved copies private.'));
    if(ctx.sample) host.append(button('Start my own review',ctx.start,'btn screen'));
    focusTop(host.querySelector('h2'));
}
