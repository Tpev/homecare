import assert from 'node:assert/strict';
import { test } from 'node:test';
import { installPartnerSessionHandoff } from '../../resources/js/partner-session-handoff.js';

function harness() {
    let time = 100;
    let requestHook;
    const microtasks = [];
    const eventTarget = () => {
        const listeners = new Map();
        return {
            addEventListener(name, callback) {
                if (!listeners.has(name)) listeners.set(name, []);
                listeners.get(name).push(callback);
            },
            dispatch(name, event = {}) { for (const callback of listeners.get(name) || []) callback(event); },
        };
    };
    const browserDocument = eventTarget();
    class Form {
        method = 'post';
        target = '';
        action = 'https://example.test/admin/partners/1/impersonate';
        marked = true;
        matches() { return this.marked; }
    }
    const browserWindow = {
        ...eventTarget(), HTMLFormElement: Form,
        location: { href: 'https://example.test/admin/partners', origin: 'https://example.test' },
        queueMicrotask: callback => microtasks.push(callback),
        Livewire: { hook(name, callback) { assert.equal(name, 'request'); requestHook = callback; } },
    };
    installPartnerSessionHandoff(browserWindow, browserDocument, () => time);
    const payload = (name = 'layout.navigation', calls = [], updates = {}) => JSON.stringify({ components: [
        { snapshot: JSON.stringify({ memo: { name } }), calls, updates },
    ] });
    const request = (body = payload()) => {
        let failure;
        requestHook({ payload: body, fail: callback => { failure = callback; } });
        return (status = 419) => {
            let prevented = false;
            failure?.({ status, preventDefault: () => { prevented = true; } });
            return prevented;
        };
    };
    const submit = (form = new Form(), prevented = false) => {
        const event = { target: form, defaultPrevented: prevented };
        browserDocument.dispatch('submit', event);
        return event;
    };
    const navigating = () => { submit(); browserWindow.dispatch('beforeunload'); };
    return { browserWindow, browserDocument, Form, payload, request, submit, navigating,
        flush: () => microtasks.splice(0).forEach(callback => callback()), advance: duration => { time += duration; } };
}

test('ordinary navigation polls preserve real session-expiry handling', () => {
    const h = harness();
    assert.equal(h.request()(), false);
    h.submit();
    assert.equal(h.request()(), false, 'a submit without native navigation is insufficient');
});

test('a stale poll started before the native session handoff cannot interrupt it', () => {
    const h = harness();
    const pending = h.request();
    h.navigating();
    assert.equal(pending(), true);
    assert.equal(h.request()(), true);
    assert.equal(h.request()(500), false);
    assert.equal(h.request()(403), false);
});

test('mutations, other components and mixed batches keep normal failure handling', () => {
    const h = harness();
    h.navigating();
    assert.equal(h.request(h.payload('admin.partners-index'))(), false);
    assert.equal(h.request(h.payload('layout.navigation', [{ method: 'logout', params: [] }]))(), false);
    assert.equal(h.request(h.payload('layout.navigation', [], { open: true }))(), false);
    const mixed = JSON.parse(h.payload());
    mixed.components.push(...JSON.parse(h.payload('partner.leads')).components);
    assert.equal(h.request(JSON.stringify(mixed))(), false);
    assert.equal(h.request('not json')(), false);
});

test('cancelled submits and unrelated/new-tab/external forms do not activate the guard', () => {
    for (const change of [form => { form.marked = false; }, form => { form.target = '_blank'; },
        form => { form.action = 'https://external.test/'; }, form => { form.method = 'get'; }]) {
        const h = harness();
        const form = new h.Form();
        change(form);
        h.submit(form);
        h.browserWindow.dispatch('beforeunload');
        assert.equal(h.request()(), false);
    }
    const h = harness();
    const event = h.submit();
    event.defaultPrevented = true;
    h.flush();
    h.browserWindow.dispatch('beforeunload');
    assert.equal(h.request()(), false);
});

test('guard expires and resets when the old page is restored or used again', () => {
    for (const event of ['pageshow', 'pointerdown', 'keydown']) {
        const h = harness();
        h.navigating();
        h.browserWindow.dispatch(event);
        assert.equal(h.request()(), false);
    }
    const h = harness();
    h.navigating();
    h.advance(30001);
    assert.equal(h.request()(), false);
    h.browserWindow.dispatch('beforeunload');
    assert.equal(h.request()(), false, 'an unrelated later unload cannot reactivate it');
});
