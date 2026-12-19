import { button, dialog, el, field } from './ui.js';
import { readState } from './model.js';

// A discrete format from Know Me. The signed header is magic, version, salt and nonce.
// No KDF parameters, code or destinations are ever accepted from a file.
const signature = new Uint8Array([0x4c,0x4f,0x4c,0x4f,0x41,0x57,1]);
const headerSize = signature.length + 16 + 12;
const maxBytes = 512 * 1024;
const encoder = new TextEncoder();
export const canSave = () => window.isSecureContext && !!window.crypto?.subtle && !!File.prototype.arrayBuffer && !!URL.createObjectURL;

async function crypt(mode, header, password, data) {
    const bytes = encoder.encode(password);
    try {
        const material = await crypto.subtle.importKey('raw',bytes,'PBKDF2',false,['deriveKey']);
        const key = await crypto.subtle.deriveKey({
            name:'PBKDF2',salt:header.subarray(signature.length,-12),iterations:600000,hash:'SHA-256'
        },material,{name:'AES-GCM',length:256},false,[mode]);
        return await crypto.subtle[mode]({name:'AES-GCM',iv:header.subarray(-12),additionalData:header,tagLength:128},key,data);
    } finally { bytes.fill(0); }
}

async function protect(password,state) {
    const header = crypto.getRandomValues(new Uint8Array(headerSize));
    header.set(signature);
    const plain = encoder.encode(JSON.stringify(readState(state)));
    try {
        if (plain.length + headerSize + 16 > maxBytes) throw new Error();
        return new Blob([header,await crypt('encrypt',header,password,plain)],{type:'application/octet-stream'});
    } finally { plain.fill(0); }
}

async function unlock(password,file) {
    if (file.size<=headerSize+16||file.size>maxBytes) throw new Error();
    const data = new Uint8Array(await file.arrayBuffer());
    if (!signature.every((v,i)=>data[i]===v)) throw new Error();
    const plain = new Uint8Array(await crypt('decrypt',data.subarray(0,headerSize),password,data.subarray(headerSize)));
    try { return readState(JSON.parse(new TextDecoder('utf-8',{fatal:true}).decode(plain))); }
    finally { plain.fill(0); }
}

export function fileDialog(state, onSuccess) {
    const saving = !!state;
    const password = field(saving?'Choose a password':'File password','',()=>{}, {type:'password',id:'secret',maxlength:256});
    const again = field('Repeat password','',()=>{}, {type:'password',id:'repeat',maxlength:256});
    const choose = el('input');
    choose.type='file';
    choose.id='protected-file';
    const error = el('p','error');
    error.setAttribute('role','alert');
    const submit = button(saving?'Download protected file':'Open my review',run);
    const info = saving
        ? 'This file includes all answers, private details, birth date if given, and your tracker. Use at least 15 characters. Keep your password separate. LoLo cannot recover it.'
        : 'Choose the .agingwell file you downloaded. It opens here on this device. Nothing is uploaded.';
    const modal = dialog(saving?'Save and return later':'Open a saved review', el('p','',info),
        !saving && el('label','aw-field','Review file · up to 512 KB',choose),
        password, saving && again, error, submit);
    let url;
    const current = () => modal.open && submit.isConnected;
    const cleanup = modal.onclose;
    modal.onclose = () => {
        if (url) URL.revokeObjectURL(url);
        password.lastChild.value=again.lastChild.value=choose.value='';
        cleanup();
    };
    for (const control of [password,again]) control.onkeydown = e=>{
        if(e.key==='Enter'&&!e.isComposing) submit.click();
    };
    async function run() {
        const pass = password.lastChild.value.normalize('NFC');
        if (!saving && !choose.files[0]) { error.textContent='Choose your .agingwell file.'; return; }
        if (!pass || (saving && [...pass.trim()].length<15)) { error.textContent='Enter a password of at least 15 characters.'; return; }
        if (saving && pass!==again.lastChild.value.normalize('NFC')) { error.textContent='The passwords don’t match.'; return; }
        const label = submit.textContent;
        submit.disabled=true;
        submit.textContent=saving?'Protecting your review…':'Opening…';
        error.textContent='';
        try {
            if (saving) {
                const blob = await protect(pass,state);
                if (!current()) return;
                const download = el('a','text-btn','Download again');
                url = download.href=URL.createObjectURL(blob);
                download.download='LoLo-Review.agingwell';
                password.lastChild.value=again.lastChild.value='';
                dialog('Check your downloads',el('p','','Look for LoLo-Review.agingwell. Return here and choose “Open a saved review” to continue. Download a new file each time you make changes. Earlier copies stay as they were.'), el('div','actions',button('Done',()=>modal.close()),download));
                // dialog() refreshes contents. This URL is valid only for this download screen.
                const clear=modal.onclose;
                modal.onclose=()=>{ URL.revokeObjectURL(url); clear(); };
                download.click();
                onSuccess();
            } else {
                const data = await unlock(pass,choose.files[0]);
                if (!current()) return;
                modal.close();
                onSuccess(data);
            }
        } catch {
            if (!current()) return;
            error.textContent = saving ? 'We could not protect this review. Keep this tab open and check the entries.' :
                'Could not open this review. Check the password and choose an intact LoLo review file.';
            password.lastChild.value='';
            submit.disabled=false;
            submit.textContent=label;
        }
    }
}
