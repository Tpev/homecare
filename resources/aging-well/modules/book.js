import { el } from './ui.js';

// Print from the selected view only. In particular there is no reference to the
// underlying answers here, so a short copy cannot pull in a private record.
const clone=node=>{
    if(!node) return null;
    const copy=node.cloneNode(true);
    copy.querySelectorAll('button,.screen,details,[hidden]').forEach(n=>n.remove());
    [copy,...copy.querySelectorAll('[id]')].forEach(n=>n.removeAttribute('id'));
    return copy;
};
const many=(node,selector)=>[...node.querySelectorAll(selector)].map(clone);
const num=n=>String(n).padStart(2,'0');
const hint=t=>el('p','bk-hint',t);
const writing=(...lines)=>el('div','paper-lines',...lines.map(t=>el('p','',t)));
const note=(title,body)=>el('div','bk-note',el('b','',title),el('p','',body));
function pairRows(nodes,cls) {
    const rows=[];
    for (let i=0;i<nodes.length;i+=2) rows.push(el('div',cls,nodes[i],nodes[i+1]));
    return rows;
}
function paperChecklist(sheet) {
    const tasks=[...sheet.querySelectorAll('.task-row')];
    const count=tasks.filter(r=>r.classList.contains('done')).length;
    const out=[el('div','bk-intro',el('b','',count+' of '+tasks.length+' completed'),
        el('span','','Agree on who will help, then write down a date.'))];
    for(const row of tasks) {
        const done=row.classList.contains('done');
        const owner=row.dataset.owner;
        const words=el('div','bk-task-copy',el('strong','',row.querySelector('.task-title span').textContent));
        const memo=row.querySelector('.task-note')?.textContent;
        if(memo) words.append(el('p','',memo));
        const meta=el('div','bk-task-meta',el('b','',row.dataset.when),
            owner?el('span','',owner):el('span','bk-write','Who'),
            !done&&!row.dataset.due&&el('span','bk-write','Date'));
        out.push(el('div','bk-task '+(done?'done':row.dataset.priority),
            el('span','bk-box',done?'x':''),words,meta));
    }
    if (!tasks.length) out.push(hint('Add any steps you would like to take in the spaces below.'),writing('First step','Who will help','Date to check in'));
    return out;
}
function splitPanels(node) {
    const result=[];
    for(const child of node.children) {
        if(child.matches('button,.screen,.report-top,h2,.eyebrow,[hidden]')) continue;
        if(child.matches('.report-data,.report-grid,.bands')) {
            const nodes=many(child,':scope > *');
            if(child.matches('.bands')) result.push(...nodes);
            else result.push(...pairRows(nodes,child.className));
        } else if (child.matches('ul')) {
            result.push(...many(child,':scope > li').map(n=>el('div','bk-list',...Array.from(n.childNodes))));
        } else result.push(clone(child));
    }
    return result;
}
function medicalBlocks(sheet) {
    const result=[];
    const medical=sheet.querySelector('.awm-report');
    if(!medical) return [];
    for (const elem of medical.children) {
        if (elem.matches('.awm-contacts')) result.push(...pairRows(many(elem,'.awm-contact'),'awm-contacts'));
        else result.push(clone(elem));
    }
    return result;
}
function recordBlocks(sheet) {
    const result=[];
    for (const rec of sheet.querySelectorAll('.awr-record')) {
        result.push(clone(rec));
    }
    return result;
}
function weeks(week) {
    const out=[];
    const overview=clone(week.querySelector('.awp-overview'));
    if(overview) out.push(overview);
    out.push(...many(week,'.awp-entries>li').map(li=>el('ol','awp-entries',li)));
    out.push(...many(week,':scope > .awp-ideas,:scope > .awp-contingency'));
    return out;
}
function sections(source) {
    const parts=[];
    for (const sheet of source.querySelectorAll('.sheet')) {
        const id=sheet.id;
        const title=sheet.querySelector('h2')?.textContent;
        const label=sheet.querySelector('.report-top span')?.textContent.replace(/^.*?\/\s*\d+\s+/,'');
        function add(blocks,heading=title,key=id,tab=label) {
            blocks=blocks.filter(Boolean);
            if(blocks.length) parts.push({key,heading,tab,blocks});
        }
        if(id==='summary') {
            const hero=clone(sheet.querySelector('.report-hero'));
            const cover=[hero,clone(sheet.querySelector('.report-quote')),
                ...many(sheet,':scope > .report-muted:not(.answer-count), .perspective, .warning, .report-counts, .answer-count, .week-summary'),
                clone(sheet.querySelector('h3')),...many(sheet,'.priority-list>*')];
            add(cover,null);
        } else if (id==='actions') add(paperChecklist(sheet));
        else if (id==='care-team') add(medicalBlocks(sheet));
        else if (id==='arrangements') add(recordBlocks(sheet));
        else if (id==='week') {
            const plan=sheet.querySelector('.awp-report');
            add([...weeks(plan),...many(sheet,':scope > .awp-ideas')],'Your weekly care schedule');
            const costs=sheet.querySelector('.awp-comparison');
            if(costs) add(many(costs,':scope > *'),'Comparing monthly costs','costs','Costs');
        } else if (id==='choices') {
            const blocks=splitPanels(sheet);
            const compare=blocks.findIndex(n=>n.matches('h3')&&n.textContent==='Compare possible arrangements');
            if(compare>0) {
                add([...blocks.slice(0,compare),writing('What would make this work at home?','What would change your mind?')]);
                add(blocks.slice(compare+1),'Compare possible arrangements','alternatives','Options');
            } else add(blocks);
        } else if (id==='local') {
            const grid=sheet.querySelector('.report-grid');
            const entries=many(grid,'.contact');
            const before=[],after=[];
            let passed=false;
            for (const child of sheet.children) {
                if (child===grid) {passed=true;continue;}
                if (child.matches('.report-top,h2,button,.screen')||child.textContent==='Where to start') continue;
                (passed?after:before).push(clone(child));
            }
            add([...before,...pairRows(entries,'bk-directory'),after.length&&el('div','bk-related',...after)]);
        } else if(id==='details') {
            for(const [j,chapter] of sheet.querySelectorAll('.domain-chapter').entries()) {
                const topic=chapter.querySelector('h3').textContent.replace(/^\d+\s+/,'');
                const nodes=many(chapter,'.domain-result');
                nodes.forEach((node,i)=>{
                    node.prepend(el('span','bk-topic',num(6*j+i+1)));
                });
                add(nodes,topic,'details-'+j,'Review  /  '+num(j+1));
            }
        } else if(id==='follow-up') add([...splitPanels(sheet),writing('What has changed','What we will try','Date to meet again'),note('Use this as a conversation guide',source.querySelector('.report-limits').textContent)]);
        else add(splitPanels(sheet));
    }
    return parts;
}
function makePage(part,sequence,edition,sample,continued) {
    const cls=part.key.startsWith('details-')?'answers':part.key;
    const main=el('div','bk-main');
    const badge=edition==='full'?'Private record':edition==='family'?'Family copy':'Clinician copy';
    const meta=el('div','bk-meta',el('b','','LoLo'),el('span','','The Aging Well Review'),el('em','',sample?'Sample  /  '+badge:badge));
    const folio=el('span','folio');
    const footer=el('div','bk-footer',el('span','',sample?'Fictional example. Costs are illustrative.':'Personal information. Share only with permission.'),folio);
    const page=el('section','leaf leaf-'+cls,meta,main,footer);
    page.id='plan-page-'+sequence;
    const title=part.heading||(continued?'Your plan at a glance':'');
    if(title) main.append(el('div','bk-title',el('div','bk-eyebrow',part.tab+(continued?'    /    Continued':'')),el('h2','',title)));
    const stack=el('div','bk-stack');
    if (['week','costs'].includes(cls)) stack.classList.add('awp');
    main.append(stack);
    return {page,main,stack,footer,folio,sequence,cls};
}
function contents(parts) {
    const directory=el('div','bk-contents');
    const start=parts.filter(p=>p.key!=='summary'&&(!p.key.startsWith('details-')||p.key==='details-0'));
    for (const part of start) {
        const entry=el('a','bk-entry',el('span','',part.key==='details-0'?'All 42 areas, grouped by topic':part.heading),el('b','','00'));
        part.entry=entry;
        directory.append(entry);
    }
    return {key:'contents',tab:'Inside this plan',heading:'Find what you need',blocks:[
        directory,
        note('At the kitchen table','Circle one step to try first. Ask the person what would make it easier, then agree on a name, a date and a backup.'),
        note('Before sharing','The full copy can contain medical details, task notes, insurance and will information. Use the separate family or clinician copy and review every page first.'),
        hint('For an emergency in the U.S., call 911. This tool cannot contact help or determine that a home or care plan is safe.')]};
}

export function clearBook() {
    document.getElementById('aw-book')?.remove();
    document.documentElement.classList.remove('printing');
}
function prepareBook() {
    clearBook();
    const source=document.getElementById('report');
    if(!source || source.hidden || !source.querySelector('.sheet')) return;
    const edition=source.dataset.edition;
    const sample=source.dataset.example==='true';
    const book=el('div');
    book.id='aw-book';
    try {
        const parts=sections(source);
        if (!parts.length) return;
        if(edition==='full') parts.splice(1,0,contents(parts));
        document.documentElement.classList.add('printing');
        document.body.append(book);
        const pages=[];
        for (const part of parts) {
            function start(continued=false) {
                const leaf=makePage(part,pages.length+1,edition,sample,continued);
                pages.push(leaf);
                book.append(leaf.page);
                return leaf;
            }
            let leaf=start();
            if(part.entry) {
                part.entry.href='#'+leaf.page.id;
                part.entry.lastChild.textContent=num(leaf.sequence);
            }
            const fits=()=>leaf.main.getBoundingClientRect().bottom+14<=leaf.footer.getBoundingClientRect().top;
            for (const block of part.blocks) {
                leaf.stack.append(block);
                if(fits()) continue;
                if(leaf.stack.childElementCount>1) {
                    block.remove();
                    const prev=leaf.stack.lastElementChild;
                    const carry=prev.matches('h3,.awm-med-head')&&prev.previousElementSibling;
                    leaf=start(true);
                    if (carry) leaf.stack.append(prev);
                    leaf.stack.append(block);
                }
                // Long free-text entries may need more than a page. Never crop them.
                if (!fits()) leaf.page.classList.add('leaf-long');
            }
            const prompts={
                actions:['Other priorities','Backup plan'],
                arrangements:['Spoke with','Next step or deadline'],
                alternatives:['Which option feels right?','What still needs to be confirmed?'],
                'care-team':['What to ask at the next visit','What changed after the visit'],
                local:['Who answered and when','Next call or appointment'],
                family:['Who can take the first step?','When will we check in?']
            }[part.key];
            if (prompts) {
                const space=writing(...prompts);
                leaf.stack.append(space);
                if (!fits()) space.remove();
            }
        }
        const index=pages.find(p=>p.cls==='contents');
        for(const leaf of pages) {
            leaf.folio.textContent=num(leaf.sequence)+'   /   '+num(pages.length);
            if (index && leaf!==index) {
                const back=el('a','bk-back','Contents');
                back.href='#'+index.page.id;
                leaf.footer.insertBefore(back,leaf.folio);
            }
        }
    } catch (error) {
        clearBook(); // Keep the readable native print layout as a fallback.
        console.error('Unable to paginate the review.',error);
    }
}
window.addEventListener('beforeprint',prepareBook);
window.addEventListener('afterprint',clearBook);
