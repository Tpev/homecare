import { $, el, button, icon, field, dialog, focusTop, link } from './ui.js';
import { about, age, answered, attention, birthMin, blank, chapters, example, findings, house, itemFor, activeFollow, privateActions, promptFor, prune, reportStep, roles, validDay } from './model.js';
import { domains } from './domains.js';
import { canSave, fileDialog } from './vault.js';
import { renderPlanner } from './planner.js';
import { renderReport } from './report.js';
import { clearBook } from './book.js';
import { normalizeMedical, renderMedical } from './medical.js';
import { normalizeRecords, renderRecords } from './records.js';

const resources=JSON.parse($('aw-resources').textContent);
const stepLabels=['Getting started','About the person','The home',...chapters,'Week & costs'];
const stepStarts=[0,1,2,...chapters.map((_,i)=>3+6*i),45];
const stage=$('stage');
let state=blank();
let sample=false;
let dirty=false;
let editing=false;
const mark=()=>{ if (!sample) dirty=true; };
const canPlan=()=>!!state.profile.role;
const current=()=>domains[state.step-3];
const wide=matchMedia('(min-width: 921px)');
wide.addEventListener('change',()=>{ if (!$('workspace').hidden) nav(); });

function cleanProfile() {
    for (const [k,,,visible] of [...about,...house]) {
        if (visible && !visible(state.profile)) delete state.profile[k];
    }
}
function valid() {
    if (state.step===1) {
        const input=$('birth');
        if (input.value && (!validDay(input.value,birthMin())||age(input.value)<18)) input.setCustomValidity('Please enter a valid birth date for an adult or leave this blank.');
        else input.setCustomValidity('');
        if (!input.reportValidity()) return false;
    }
    return true;
}
function go(next,edit=editing) {
    if (!valid() || (next>0&&!canPlan())) return;
    state.step=next;
    editing=edit&&next!==reportStep;
    render();
}
function home() {
    clearBook();
    state=blank();
    sample=dirty=editing=false;
    stage.replaceChildren();
    $('section-nav').replaceChildren();
    $('report').replaceChildren();
    $('workspace').hidden=$('report').hidden=$('clear').hidden=$('save-file').hidden=$('leave-example').hidden=true;
    $('welcome').hidden=$('intro-links').hidden=false;
    document.body.className='';
    focusTop($('title'));
}
function clearDialog() {
    dialog('Clear this review?',el('p','','All answers, calendar entries and checklist changes in this tab will be removed. Downloaded files are not affected.'),
        el('div','actions',button('Keep working',()=>$('modal').close()),button('Clear now',()=>{ $('modal').close(); home(); },'text-btn')));
}
function save() {
    if (valid()) fileDialog(state,()=>{dirty=false;});
}
function privacy() {
    dialog('A private space to plan',
        el('p','','Your answers stay in this tab. LoLo does not upload them, run analytics here or store a copy. Closing or reloading loses unsaved work.'),
        el('p','','Use a private device. Leave out addresses, account numbers and full names. Answer for someone else with permission and let them decide what to share.'),
        el('p','',canSave()?'Save a password-protected file to return. Your password cannot be recovered. PDFs and paper copies have no password.':'Saving an editable file needs a supported browser on a secure connection.'),
        el('p','','External resources open in a separate tab and have their own privacy policies. This review is not monitored.'),
        button('Got it',()=>$('modal').close()));
}
function render() {
    clearBook();
    const report=state.step===reportStep;
    $('welcome').hidden=$('intro-links').hidden=true;
    $('workspace').hidden=report;
    $('report').hidden=!report;
    $('clear').hidden=sample;
    $('save-file').hidden=sample||!canSave();
    $('leave-example').hidden=!sample;
    document.body.className=report?'reporting':'reviewing';
    stage.replaceChildren();
    $('report').replaceChildren();
    if (report) {
        renderReport($('report'),state,{
            sample,resources,save:canSave()?save:null,mark,refresh:render,
            edit:step=>go(step,true),start:()=>{home();render();}
        });
        return;
    }
    nav();
    if (state.step===0) welcomeStep();
    else if (state.step<=2) profileStep();
    else if (current()) domainStep(current());
    else planStep();
    focusTop(stage.querySelector('h2'));
}
function nav() {
    const rail=$('section-nav');
    const chosen=stepStarts.findLastIndex(i=>state.step>=i);
    const count=findings(state).filter(answered).length;
    const steps=el('nav','chapters');
    steps.setAttribute('aria-label','Review sections');
    stepStarts.forEach((start,i)=>{
        const isChapter=start>=3&&start<45;
        const group=isChapter?domains.slice(start-3,start+3):[];
        const complete=group.filter(d=>answered(itemFor(d,state.answers[d.id]))).length;
        const dest=group.findIndex(d=>!state.answers[d.id]);
        const b=button(stepLabels[i],()=>go(start+Math.max(0,dest)),'step-link');
        b.disabled=start!==0&&!canPlan();
        if (i===chosen) b.setAttribute('aria-current','step');
        b.prepend(el('span','step-dot',complete===6?icon('check'):String(i+1)));
        if (isChapter) b.append(el('small','',complete+'/6'));
        steps.append(b);
    });
    const details=el('details','nav-fold',el('summary','',stepLabels[chosen]+' · Sections'),steps);
    details.open=wide.matches;
    const progress=el('progress');
    progress.setAttribute('aria-label','Domains answered');
    progress.max=42;progress.value=count;
    rail.replaceChildren(el('div','rail-inner',el('p','eyebrow','Aging Well Review'),el('p','nav-progress',count+' of 42 areas answered'),progress,details));
    if (canPlan() && (count||state.step>=2)) {
        const preview=button(editing?'Return to report':'See report so far',()=>go(reportStep),'text-btn');
        preview.prepend(icon('book'));
        rail.firstChild.append(preview);
    }
}
function intro(kicker,title,text) {
    stage.append(el('p','eyebrow',kicker),el('h2','',title));
    if (text) stage.append(el('p','step-copy',text));
}
function move({label='Continue',disabled=false,skip}={}) {
    const next=button(label,()=>go(state.step+1));
    next.id='next';
    next.disabled=disabled;
    next.append(icon('arrow'));
    const controls=el('div','controls',
        button(state.step?'Back':'Review home',()=>state.step?go(state.step-1):canPlan()?clearDialog():home(),'text-btn'),
        skip&&button('Skip this question',skip,'text-btn'),next);
    if(editing) controls.prepend(button('Update report',()=>go(reportStep),'btn soft'));
    stage.append(controls);
    return next;
}
function welcomeStep() {
    intro('Let’s get started','Who is this review for?','We’ll adapt the questions and report. You can change your answer later.');
    const paths=el('div','paths');
    for (const [id,label,description,symbol] of roles) {
        const b=button(el('span','',el('strong','',label),el('small','',description)),()=>{
            state.profile.role=id;
            cleanProfile();
            mark();
            go(1);
        },'path');
        b.prepend(icon(symbol)); b.append(icon('arrow'));
        b.setAttribute('aria-pressed',String(state.profile.role===id));
        paths.append(b);
    }
    stage.append(paths,el('div','advice',el('strong','','Before you begin'),el('p','','Use this as a conversation guide. Ask permission to include someone else’s information. You can skip any topic or choose “Not sure.” If someone is in immediate danger, call 911 in the U.S.')),
        button('Back to review home',()=>canPlan()?clearDialog():home(),'text-btn'));
}
function profileStep() {
    const p=state.profile, first=state.step===1, self=p.role==='self';
    intro(first?'The starting point':'A walk through the home',
        first?(self?'What matters to you?':'Whose week are we planning?'):'Where does daily life happen?',
        first?(self?'Tell us a little about yourself.':'Record the older adult’s own wishes. Keep any different views separate.')+' Every field is optional. Please leave out full names and identifying numbers.':
        'Think about a usual day, including the trip to the bathroom after dark. Leave anything you haven’t seen blank.');
    const fields=first?about:house;
    const grid=el('div','profile-grid');
    const nodes=new Map();
    function sync() {
        cleanProfile();
        fields.forEach(([k,,,visible])=>{
            const node=nodes.get(k);
            node.hidden=!!visible&&!visible(p);
            if(node.hidden) node.lastChild.value='';
        });
    }
    for (const [k,label,options] of fields) {
        const node=field(self&&k==='state'?'Where do you live?':self&&k==='goal'?'What matters most to you?':label,p[k],(v,control)=>{
            if (k==='birth') control.setCustomValidity('');
            p[k]=v; mark(); sync();
            // A past sign-off cannot verify the arrangement after an address or access change.
            if(!first || ['state','county','seen'].includes(k)) {
                for (const key of Object.keys(state.track)) {
                    if (key.startsWith('house-')) { state.track[key].done=false; state.track[key].completed=''; }
                }
            }
        },{id:k,...options});
        nodes.set(k,node);
        grid.append(node);
    }
    sync();
    stage.append(grid);
    move({label:first?'About the home':'Begin the 42 areas'});
}
function domainStep(d) {
    const n=state.step-3;
    const person=state.profile.name?.trim();
    const context=state.profile.role==='other'?'For '+(person||'the person') : state.profile.role==='together'?'Together':'For you';
    const question=promptFor(d,state.profile);
    intro(chapters[Math.floor(n/6)]+' · '+(n+1)+' of 42',question);
    const jump=el('div','local-jump',el('span','',context));
    for (let i=0;i<6;i++) {
        const j=n-n%6+i, q=domains[j];
        const page=button(String(i+1),()=>go(j+3),answered(itemFor(q,state.answers[q.id]))?'filled':'');
        page.title=q.title;
        page.setAttribute('aria-label','Go to '+q.title);
        if(n===j) page.setAttribute('aria-current','step');
        jump.append(page);
    }
    stage.prepend(jump);
    if (d.private) stage.append(el('div','sensitive',icon('lock'),el('span','','Answer only if you have privacy. Left out of shorter copies.'),
        button('Clear and exit',()=>home(),'text-btn')));
    const choices=el('fieldset','choice-grid',el('legend','sr-only',question));
    const extra=el('div','extra');
    const record=el('div','private-entry');
    record.id='private-record';
    const fold=button('',()=>{
        record.hidden=!record.hidden;
        labelFold();
    },'text-btn fold-record');
    fold.setAttribute('aria-controls',record.id);
    fold.hidden=true;
    function labelFold() {
        fold.textContent=record.hidden?'Show optional details':'Collapse optional details';
        fold.setAttribute('aria-label',fold.textContent);
        fold.setAttribute('aria-expanded',String(!record.hidden));
    }
    const clinical=['team','medicines'].includes(d.id);
    const planning=['documents','benefits','coverage'].includes(d.id);
    const warning=el('div');
    warning.setAttribute('aria-live','polite');
    let a=state.answers[d.id];
    const privateSteps=()=>new Map(privateActions(state).filter(t=>t.domain===d.id).map(t=>[t.id,t]));
    let taskSnapshot=privateSteps();
    function privateChanged() {
        const active=privateSteps();
        for(const [id,old] of taskSnapshot) {
            const step=active.get(id);
            if (!step) delete state.track[id];
            else if (state.track[id] && (step.status!==old.status || step.action!==old.action || step.ask!==old.ask)) {
                state.track[id].done=false;
                state.track[id].completed='';
            }
        }
        taskSnapshot=active;
        mark();
    }
    function renderPrivate() {
        record.replaceChildren();
        if (!a||a.code==='skip') return;
        if (clinical) renderMedical(record,d.id,state,privateChanged);
        if (planning) renderRecords(record,d.id,state,privateChanged);
        fold.hidden=!record.childElementCount;
        labelFold();
    }
    for (const [code,label] of d.choices) {
        const input=el('input'); input.type='radio';input.name='answer';input.value=code;
        input.checked=a?.code===code; input.autocomplete='off';
        input.onchange=()=>{
            if (!input.checked) return;
            if (a) delete state.track[d.id+'-'+a.code];
            a=state.answers[d.id]={code,more:{}};
            delete state.track[d.id+'-'+code];
            mark(); nav();
            jump.querySelector('[aria-current]').classList.add('filled');
            next.disabled=false;
            renderPrivate();privateChanged();branches(); alert(true);
        };
        choices.append(el('label','pick',input,el('span','',label)));
    }
    stage.append(choices,warning,extra,fold,record);
    function skip() {
        if (a) delete state.track[d.id+'-'+a.code];
        if (clinical) delete state.medical[d.id];
        if (planning) delete state.records[d.id];
        for(const id of taskSnapshot.keys()) delete state.track[id];
        state.answers[d.id]={code:'skip',more:{}};
        mark(); go(state.step+1);
    }
    const next=move({label:n===41?'Plan the week':n%6===5?'Next section':'Continue',disabled:!a,skip:()=>{
        const saved=clinical?normalizeMedical(state.medical,state.answers)[d.id]:
            planning?normalizeRecords(state.records,state.answers)[d.id]:null;
        if (!saved) return skip();
        const modal=dialog('Remove these details?',
            el('p','','Skipping this question clears its private entries and related checklist notes. Choose Continue to keep what you entered.'),
            el('div','actions',button('Keep my answers',()=>modal.close()),
                button('Clear and skip',()=>{ modal.close();skip(); },'text-btn')));
    }});
    function alert(interrupt) {
        const i=itemFor(d,a);
        const previous=warning.querySelector('strong')?.textContent;
        warning.replaceChildren();
        if (!attention(i)) return;
        const urgent=()=>el('div','advice warning',el('strong','',i.action),el('p','',i.why),
            i.status==='danger' && link('Call 911 in the U.S.','tel:911'),
            d.id==='pressure' && el('p','',link('Find private help',resources.find(r=>r.id===(state.profile.state==='North Carolina'?'nc-aps':'abuse')).url)));
        warning.append(urgent());
        if (interrupt && i.status==='urgent' && previous!==i.action) {
            const rect=warning.getBoundingClientRect();
            if(rect.top<0||rect.bottom>window.innerHeight) warning.scrollIntoView({block:'center'});
        }
        if (interrupt && i.status==='danger') dialog('Please get help now',urgent(),el('p','','Stop the review and contact emergency services. This page cannot send help.'),
            button('Close and clear the review',()=>{$('modal').close();home();}));
    }
    function branches() {
        const visible=activeFollow(d,a);
        const oldFocus=document.activeElement?.id;
        const scrollY=window.scrollY;
        const content=document.createDocumentFragment();
        if (visible.length) content.append(el('p','branch-title','A little more detail ',el('span','','Optional')));
        for (const f of visible) {
            const multi=!!f.multi;
            const group=el('fieldset','follow',el('legend','',f.label,multi&&el('small','',' Choose any.')));
            f.options.forEach((v,j)=>{
                const input=el('input');input.type=multi?'checkbox':'radio';
                input.id='follow-'+f.id+'-'+j; input.name='follow-'+f.id;
                input.autocomplete='off';input.value=v;
                input.checked=[].concat(a.more[f.id]||[]).includes(v);
                input.onchange=()=>{
                    if(multi) {
                        a.more[f.id]=[...group.querySelectorAll('input:checked')].map(t=>t.value);
                    } else a.more[f.id]=v;
                    update();
                };
                group.append(el('label','chip',input,el('span','',v)));
            });
            function update() {
                prune(d,a);
                const track=state.track[d.id+'-'+a.code];
                if (track) { track.done=false; track.completed=''; }
                if (planning) { renderPrivate();privateChanged(); }
                mark(); branches(); alert(true);
            }
            if (a.more[f.id]?.length) group.append(button('Clear answer',()=>{
                delete a.more[f.id]; update();
                $('follow-'+f.id+'-0')?.focus({preventScroll:true});
            },'text-btn'));
            content.append(group);
        }
        extra.replaceChildren(content);
        if (oldFocus?.startsWith('follow-')) $(oldFocus)?.focus({preventScroll:true});
        window.scrollTo(0,scrollY);
    }
    renderPrivate();branches(); alert(false);
}
function planStep() {
    intro('Optional planning tools','Who can help, and when?','Build a week from the times that matter. Try real quotes if you have them. You can also come back from your report.');
    const root=el('div','planner-root');
    stage.append(root);
    renderPlanner(root,state,findings(state),()=>{
        for (const key of Object.keys(state.track)) {
            if (key.startsWith('plan-')) { state.track[key].done=false; state.track[key].completed=''; }
        }
        mark();
    });
    move({label:'Create my report'});
}

$('start').onclick=()=>render();
$('example').onclick=$('sample-bottom').onclick=()=>{
    sample=true;state=example(); render();
};
$('leave-example').onclick=home;
$('clear').onclick=clearDialog;
$('privacy').onclick=privacy;
$('large').onclick=()=>$('large').setAttribute('aria-pressed',String(document.documentElement.classList.toggle('large')));
$('save-file').onclick=save;
$('open-file').hidden=!canSave();
$('open-file').onclick=()=>fileDialog(null,data=>{state=data;render();});
window.addEventListener('beforeunload',event=>{
    if (dirty) { event.preventDefault(); event.returnValue=true; }
});
window.addEventListener('pagehide',()=>{
    if ($('modal').open) $('modal').close();
    if ($('welcome').hidden) home();
});
document.documentElement.classList.add('ready');
