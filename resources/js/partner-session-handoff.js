// Native sign-in/return rotates the session while the outgoing page may still
// have a navigation poll in flight. Keep that stale poll from interrupting the
// browser's full navigation; all other Livewire failures retain normal handling.
export function installPartnerSessionHandoff(browserWindow, browserDocument, now = () => Date.now()) {
    let submittedUntil = 0;
    let navigatingUntil = 0;
    let registered = false;
    const reset = () => { submittedUntil = 0; navigatingUntil = 0; };

    browserDocument.addEventListener('submit', event => {
        const form = event.target;
        if (!(form instanceof browserWindow.HTMLFormElement)
            || !form.matches('[data-partner-session-handoff]')
            || event.defaultPrevented) return;

        const method = event.submitter?.getAttribute('formmethod') || form.method;
        const target = event.submitter?.getAttribute('formtarget') ?? form.target;
        const action = event.submitter?.getAttribute('formaction') || form.action;
        if (method.toLowerCase() !== 'post' || (target && target !== '_self')
            || new URL(action, browserWindow.location.href).origin !== browserWindow.location.origin) return;

        submittedUntil = now() + 1000;
        browserWindow.queueMicrotask(() => { if (event.defaultPrevented) reset(); });
    }, true);

    browserWindow.addEventListener('beforeunload', () => {
        if (submittedUntil > now()) navigatingUntil = now() + 30000;
        submittedUntil = 0;
    });
    browserWindow.addEventListener('pageshow', reset);
    browserWindow.addEventListener('pointerdown', reset, true);
    browserWindow.addEventListener('keydown', reset, true);
    browserDocument.addEventListener('livewire:navigated', reset);

    const register = () => {
        if (registered || !browserWindow.Livewire?.hook) return;
        registered = true;
        browserWindow.Livewire.hook('request', ({ payload, fail }) => {
            if (!navigationRefreshOnly(payload)) return;
            fail(({ status, preventDefault }) => {
                if (status === 419 && navigatingUntil > now()) preventDefault();
            });
        });
    };
    register();
    browserDocument.addEventListener('livewire:init', register, { once: true });
}

function navigationRefreshOnly(payload) {
    try {
        const { components } = typeof payload === 'string' ? JSON.parse(payload) : payload;
        return Array.isArray(components) && components.length > 0 && components.every(component => {
            const snapshot = JSON.parse(component.snapshot);
            return snapshot.memo?.name === 'layout.navigation'
                && Array.isArray(component.calls) && component.calls.length === 0
                && component.updates && Object.keys(component.updates).length === 0;
        });
    } catch {
        return false;
    }
}

if (typeof window !== 'undefined') installPartnerSessionHandoff(window, document);
