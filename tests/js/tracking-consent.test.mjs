import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import vm from 'node:vm';
import { applyConsent, consentSignals } from '../../resources/js/storefront/tracking-consent.js';

const ID = 'GTM-TEST';

/** A page as the server sends it before any choice: the inline script of tracking/gtm.blade.php, run in a sandbox. */
function page(storage = {}) {
    const blade = readFileSync(new URL('../../resources/views/frontend/components/tracking/gtm.blade.php', import.meta.url), 'utf8');
    const denied = JSON.stringify(consentSignals({ analytics: false, marketing: false }));
    const inline = blade.match(/<script>\n([\s\S]*?)@if\(\$loads\)/)[1].replace('@json($denied)', denied).replace(/\{\{--[\s\S]*?--\}\}/g, '');
    const scripts = [];
    const win = { localStorage: { getItem: (k) => storage[k] ?? null, setItem: (k, v) => { storage[k] = v; } } };
    win.window = win;
    vm.runInNewContext(inline, win);
    const doc = { createElement: () => ({}), head: { appendChild: (s) => scripts.push(s.src) } };
    return { win, doc, scripts, storage, queue: () => Array.from(win.dataLayer, (e) => (e[0] ? `${e[0]}:${e[1]}` : e.event ?? 'clear')) };
}

test('each combination sends its own signals', () => {
    const g = 'granted', d = 'denied';
    const row = (a, m) => Object.values(consentSignals({ analytics: a, marketing: m }));
    assert.deepEqual(row(false, false), [d, d, d, d]);
    assert.deepEqual(row(true, false), [g, d, d, d]);
    assert.deepEqual(row(false, true), [d, g, g, g]);
    assert.deepEqual(row(true, true), [g, g, g, g]);
});

test('nothing is loaded before the choice nor after a refusal', () => {
    const p = page();
    p.win.mercaturaTracking.track({ event: 'view_item' });
    applyConsent({ analytics: false, marketing: false }, ID, p.win, p.doc);
    assert.deepEqual(p.scripts, []);
    assert.deepEqual(p.queue(), ['consent:default', 'clear', 'view_item']);
});

for (const choice of [{ analytics: true, marketing: false }, { analytics: false, marketing: true }]) {
    test(`one purpose is enough to load the container once: ${JSON.stringify(choice)}`, () => {
        const p = page();
        p.win.mercaturaTracking.track({ event: 'view_item' });
        applyConsent(choice, ID, p.win, p.doc);
        assert.deepEqual(p.scripts, ['https://www.googletagmanager.com/gtm.js?id=GTM-TEST']);
        assert.deepEqual(p.queue(), ['consent:default', 'consent:update', 'gtm.js', 'clear', 'view_item'], 'the choice comes before the events already queued');
        assert.deepEqual({ ...p.win.dataLayer[1][2] }, consentSignals(choice));
        assert.equal(Object.prototype.toString.call(p.win.dataLayer[1]), '[object Arguments]');
        applyConsent({ analytics: true, marketing: true }, ID, p.win, p.doc);
        assert.equal(p.scripts.length, 1);
    });
}

test('revoking sends everything to denied', () => {
    const p = page();
    applyConsent({ analytics: true, marketing: true }, ID, p.win, p.doc);
    applyConsent({ analytics: false, marketing: false }, ID, p.win, p.doc);
    const last = p.win.dataLayer.at(-1);
    assert.deepEqual([last[0], last[1]], ['consent', 'update']);
    assert.ok(Object.values(last[2]).every((v) => v === 'denied'));
});

test('without a container id nothing is loaded', () => {
    const p = page();
    applyConsent({ analytics: true, marketing: true }, null, p.win, p.doc);
    assert.deepEqual(p.scripts, []);
});

test('a purchase waits for a late consent and is handed over once', () => {
    const storage = {};
    const purchase = { event: 'purchase' };
    const first = page(storage);
    first.win.mercaturaTracking.track(purchase, 'purchase:7');
    assert.deepEqual(storage, {}, 'nothing is stored before the consent');

    const second = page(storage); // the next page, still without a choice
    assert.equal(second.win.mercaturaTracking.track(purchase, 'purchase:7'), true);
    applyConsent({ analytics: true, marketing: false }, ID, second.win, second.doc);
    assert.equal(second.queue().filter((e) => e === 'purchase').length, 1);

    const third = page(storage);
    assert.equal(third.win.mercaturaTracking.track(purchase, 'purchase:7'), false, 'already handed over');
});
