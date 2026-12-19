// User content always becomes a text node or the value of a form control.
export const $ = id => document.getElementById(id);
export function el(tag, cls, ...children) {
    const node = document.createElement(tag);
    if (cls) node.className = cls;
    node.append(...children.filter(c => c !== undefined && c !== null && c !== false));
    return node;
}
export function icon(name) {
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('aria-hidden', 'true');
    const use = document.createElementNS(ns, 'use');
    use.setAttribute('href', '#' + name);
    svg.append(use);
    return svg;
}
export function button(text, fn, cls = 'btn') {
    const b = el('button', cls, text);
    b.type = 'button';
    b.onclick = fn;
    return b;
}
export function link(text, url) {
    const a = el('a', '', text);
    a.href = url;
    a.target = '_blank';
    a.rel = 'noopener noreferrer';
    return a;
}
export function field(caption, value, update, { id, options, type = 'text', maxlength = 80, placeholder = '', hint, min, max } = {}) {
    const control = el(options ? 'select' : type === 'textarea' ? 'textarea' : 'input');
    if (options) {
        control.add(new Option(placeholder || 'Choose if known', ''));
        options.forEach(s => control.add(new Option(s,s)));
    } else {
        if (type !== 'textarea') control.type = type;
        if (type==='date' && control.type==='text') placeholder='YYYY-MM-DD';
        control.maxLength = maxlength;
        control.placeholder = placeholder;
        control.spellcheck = false;
        if (min) control.min = min;
        if (max) control.max = max;
    }
    control.autocomplete = 'off';
    if (id) control.id = id;
    control.value = value || '';
    control.oninput = () => update(control.value, control);
    return el('label','aw-field',el('span','',caption),hint && el('small','',hint),control);
}
export function focusTop(node) {
    node.tabIndex = -1;
    node.focus({preventScroll:true});
    window.scrollTo({top:0,behavior:'instant'});
}
export function dialog(title, ...nodes) {
    const modal = $('modal');
    const titleEl = el('h2','',title);
    titleEl.id = 'modal-heading';
    titleEl.tabIndex = -1;
    const close = button(icon('close'), () => modal.close(), 'dismiss');
    close.setAttribute('aria-label','Close dialog');
    $('modal-content').replaceChildren(close,titleEl,...nodes.filter(n=>n instanceof Node));
    modal.onclose = () => {
        if (!modal.open) $('modal-content').replaceChildren();
    };
    if (!modal.open) modal.showModal();
    titleEl.focus();
    return modal;
}
export function dateText(day) {
    return day ? new Date(day + 'T12:00:00').toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'}) : '';
}
export function onDay(offset = 0, date = new Date()) {
    const d = new Date(date);
    d.setDate(d.getDate()+offset);
    return [d.getFullYear(),String(d.getMonth()+1).padStart(2,'0'),String(d.getDate()).padStart(2,'0')].join('-');
}
