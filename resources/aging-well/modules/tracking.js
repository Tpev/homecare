import { el, button, field, onDay, dateText } from './ui.js';
import { levels, attention, validDay } from './model.js';

export function trackTasks(root,s,actions,ctx,onUpdate) {
    const {mark,sample}=ctx;
    const total=el('strong');
    const meter=el('progress');
    const outstanding=el('span','report-muted');
    const rows=el('div','task-list');
    const bar=el('div','task-meter',total,meter,outstanding);
    bar.setAttribute('role','status');
    meter.setAttribute('aria-label','Checklist progress');
    const toggle=button('Show open tasks',()=>{
        rows.classList.toggle('open-only');
        toggle.textContent=rows.classList.contains('open-only')?'Show all tasks':'Show open tasks';
    },'text-btn screen');
    root.append(el('p','report-muted','Timings are suggestions. Confirm an owner before assigning a task. A completed step records work done and does not change the original finding.'),bar,toggle,rows);
    const custom=field('Add your own next step','',()=>{}, {maxlength:180,id:'new-task',placeholder:'For example, ask Pat about a return ride'});
    const error=el('p','error');
    error.setAttribute('role','alert');
    const add=button('Add task',()=>{
        const action=custom.lastChild.value.trim();
        if (!action) { error.textContent='Enter a task first.';custom.lastChild.focus(); return; }
        if (s.custom.length>=40) {error.textContent='You can keep up to 40 personal tasks.';return;}
        const id='mine-'+[...crypto.getRandomValues(new Uint8Array(8))].map(x=>x.toString(16).padStart(2,'0')).join('');
        s.custom.push({id,action});
        actions.push({id,key:id,title:'Personal task',action,status:'gap',private:true});
        mark(); error.textContent='';custom.lastChild.value='';
        rows.classList.remove('open-only');
        toggle.textContent='Show open tasks';
        rebuild(); rows.querySelector('#'+id+'-tick').focus();
    },'btn soft');
    if (!sample) root.append(el('div','screen new-task',custom,add,error));
    function update() {
        const done=actions.filter(a=>s.track[a.key]?.done).length;
        const late=actions.filter(a=>{
            const t=s.track[a.key];
            return !t?.done && t?.due && t.due<onDay();
        }).length;
        total.textContent=done+' of '+actions.length+' done';
        meter.max=Math.max(1,actions.length);meter.value=done;
        outstanding.textContent=late?late+' past due':'';
        toggle.hidden=!done;
        if(!done) { rows.classList.remove('open-only');toggle.textContent='Show open tasks'; }
        onUpdate();
    }
    function rebuild() {
        rows.replaceChildren();
        if (!actions.length) rows.append(el('p','advice','No actions were generated from the areas reviewed. Add a goal or return to an unanswered area.'));
        for (const a of actions) {
            const t=s.track[a.key]||{};
            const box=el('input'); box.type='checkbox';box.autocomplete='off';box.id=a.key+'-tick';box.checked=!!t.done;
            const label=el('label','task-title',box,el('span','',a.action));
            const meta=el('p','report-muted');
            const printed=el('p','print-only');
            const notes=el('p','print-only');
            const row=el('article','task-row',label,meta,printed,notes);
            row.dataset.priority=a.status;
            const time=attention(a)?levels[a.status]:a.status==='gap'?'This week':a.status==='unknown'?'Check together':'This month';
            const dateError=el('small','error');
            dateError.setAttribute('role','alert');
            const due=field('Target date',t.due,(v,input)=>{
                const invalid=!input.validity.valid || (v!==''&&!validDay(v,'1900-01-01','2200-12-31'));
                dateError.textContent=invalid?'Choose a valid date between 1900 and 2200. The invalid date will be left out.':'';
                input.setAttribute('aria-invalid',String(invalid));
                t.due=invalid?'':v;
                save();
            },{type:'date',min:'1900-01-01',max:'2200-12-31'});
            const details=el('details','screen',el('summary','','Assign, set a date or add a note'),
                el('div','assign',
                    field('Who agreed to help?',t.owner,v=>{t.owner=v;save();},{maxlength:50}),
                    el('div','',due,dateError),
                    field('Update or backup plan',t.note,v=>{t.note=v;save();},{type:'textarea',maxlength:250})));
            function sync() {
                row.classList.toggle('done',!!t.done);
                const timing=t.done?'Done '+dateText(t.completed):t.due?(t.due<onDay()?'Overdue · ':'Due ')+dateText(t.due):time;
                meta.textContent=[a.title,t.owner,timing].filter(Boolean).join('   ·   ');
                row.dataset.when=timing;
                row.dataset.owner=t.owner||'';
                row.dataset.due=t.due||'';
                row.dataset.topic=a.title;
                printed.textContent=t.done?'Completed':(!t.owner?'Owner __________________   ':'')+(!t.due?'Date __________':'');
                notes.textContent=t.note||'';
                notes.className=(t.note?'task-note':'print-only');
            }
            function save() { s.track[a.key]=t;mark();sync();update(); }
            box.onchange=()=>{
                t.done=box.checked;
                t.completed=box.checked?onDay():'';
                save();
                if (rows.classList.contains('open-only')) toggle.focus({preventScroll:true});
            };
            if (a.id.startsWith('mine-')) details.append(button('Remove task',()=>{
                s.custom=s.custom.filter(c=>c.id!==a.id);
                actions.splice(actions.indexOf(a),1);
                delete s.track[a.key];mark();rebuild();custom.lastChild.focus();
            },'text-btn'));
            if (sample) box.disabled=true;
            else row.append(details);
            sync();rows.append(row);
        }
        update();
    }
    rebuild();
}
