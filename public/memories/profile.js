export function profile(root, state, api) {
    root.replaceChildren(document.querySelector('#profile-content').content.cloneNode(true));
    const find = id => root.querySelector('#' + id);
    const notice = root.querySelector('.notice');
    function handle(control, run) {
        const submit = control.tagName === 'FORM';
        control.addEventListener(submit ? 'submit' : 'click', async event => {
            event.preventDefault();
            const btn = submit ? control.querySelector('[type=submit]') : control;
            if (btn.disabled) return;
            btn.disabled = true;
            notice.textContent = '';
            try {
                await run();
            } catch (error) {
                notice.textContent = error.message;
                notice.scrollIntoView({block: 'nearest'});
            } finally {
                btn.disabled = false;
            }
        });
    }

    if (!state.registered) {
        const request = find('request-code');
        const verify = find('verify-code');
        const input = request.elements.email;
        const code = verify.elements.code;
        let email;
        handle(request, async () => {
            email = input.value.trim();
            const result = await api('/account/code', {email});
            verify.querySelector('.sent').textContent = result.preview_code
                ? 'Local preview · Enter ' + result.preview_code + ' below. No email was sent.'
                : 'We sent a code to ' + email + '. It expires in 10 minutes.';
            request.hidden = true;
            verify.hidden = false;
            code.focus();
        });
        find('change-email').onclick = () => {
            request.hidden = false;
            verify.hidden = true;
            code.value = '';
            notice.textContent = '';
            input.focus();
        };
        handle(verify, async () => {
            await api('/account/verify', {email, code: code.value.trim()});
            location.reload();
        });
        return;
    }

    root.querySelectorAll('[data-stat]').forEach(label => {
        label.textContent = state.stats[label.dataset.stat].toLocaleString();
    });
    const form = find('update-profile');
    handle(form, async () => {
        const data = new FormData(form);
        await api('/account', {name: data.get('name').trim(), avatar: data.get('avatar'), listed: data.has('listed')}, 'PATCH');
        history.replaceState(null, '', location.pathname + (data.has('listed') ? '#leaderboard' : '#home'));
        location.reload();
    });
    const leave = async deleting => {
        await api(deleting ? '/account' : '/account/logout', {}, deleting ? 'DELETE' : 'POST');
        history.replaceState(null, '', location.pathname);
        location.reload();
    };
    handle(find('sign-out'), () => leave(false));
    handle(find('delete-account'), () => leave(true));
}
