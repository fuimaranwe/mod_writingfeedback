import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';
const source = readFileSync(new URL('../amd/src/editor.js', import.meta.url), 'utf8')
    .replace(/^import .*;$/gm, '').replace(/export const /g, 'var ');
const context = vm.createContext({});
vm.runInContext(source, context);
test('Unicode word boundaries match PHP, with literal HTML retained', () => {
    for (const [text, count] of [['', 0], [' \n\t', 0], ['one\u00a0two—three\nfour', 4],
        ['<b>literal</b> text', 2], ['well-written don’t', 2], ['日本語 中文', 2]]) {
        assert.equal(context.words(text), count);
    }
});
test('A persisted deadline expires at the boundary and does not depend on page start', () => {
    assert.equal(context.expired(null, 100), false);
    assert.equal(context.expired({deadline: 0}, 100), false);
    assert.equal(context.expired({deadline: 100}, 99), false);
    assert.equal(context.expired({deadline: 100}, 100), true);
    assert.equal(context.expired({deadline: 100}, 101), true);
});

// Exercise the real editor against an isolated DOM and a deterministic fake AJAX service.
const {createRequire} = await import('node:module');
const require = createRequire(new URL('../../../../package.json', import.meta.url));
const {JSDOM} = require('jsdom');
const flush = async() => { for (let i = 0; i < 8; i++) { await new Promise(resolve => setImmediate(resolve)); } };
async function editorHarness(initial = null) {
    const regions = ['remaining', 'timer', 'error', 'expiry', 'wordcount', 'wordrange', 'savestatus',
        'recovery', 'savedessay', 'result', 'history', 'pagination'];
    const dom = new JSDOM(`<div data-region="writingfeedback"><textarea data-region="essay"></textarea>` +
        regions.map(name => `<div data-region="${name}"></div>`).join('') +
        ['start', 'save', 'submit', 'restart', 'reload'].map(name => `<button data-action="${name}"></button>`).join('') + '</div>',
        {url: 'https://moodle.example/'});
    const intervals = [];
    const timeouts = new Map();
    const calls = [];
    let nextTimer = 0;
    let clock = 1000000;
    let draft = initial;
    let failure = null;
    const window = dom.window;
    window.confirm = () => true;
    const env = vm.createContext({document: window.document, window,
        Date: {now: () => clock}, setInterval: cb => intervals.push(cb),
        setTimeout: cb => { timeouts.set(++nextTimer, cb); return nextTimer; }, clearTimeout: id => timeouts.delete(id),
        getStrings: async keys => keys.map(({key}) => key),
        Templates: {render: async(name, a) => `<article data-attemptid="${a.id}">${a.essay || ''}</article>`},
        Ajax: {call: requests => [Promise.resolve().then(() => {
            const p = requests[0].args;
            calls.push(p);
            if (failure && p.action === failure.action) {
                throw {message: failure.code, errorcode: failure.code};
            }
            if (p.action === 'start') {
                draft ||= {id: 1, revision: 1, essay: '', minwords: 0, maxwords: 1000, deadline: 0, servertime: 1000};
            } else if (p.action === 'save') {
                draft = {...draft, revision: draft.revision + 1, essay: p.essay, servertime: Math.floor(clock / 1000)};
            } else if (p.action === 'submit') {
                return JSON.stringify({attempt: {id: 9, essay: draft.essay, status: 'saved'}, count: 1});
            } else if (p.action === 'feedback') {
                return JSON.stringify({attempt: {id: 9, essay: draft.essay, status: 'complete', statuslabel: 'complete'}, count: 1});
            }
            return JSON.stringify({draft, count: 0});
        })]},
    });
    vm.runInContext(source, env);
    await env.init({cmid: 1, minwords: 0, maxwords: 1000, maxattempts: 0, count: 0});
    const el = name => window.document.querySelector(`[data-region="${name}"]`);
    return {el, calls, window, click: async name => {
        window.document.querySelector(`[data-action="${name}"]`).click(); await flush();
    }, type: text => { el('essay').value = text; el('essay').dispatchEvent(new window.Event('input')); },
    debounce: async() => { for (const cb of timeouts.values()) { cb(); } timeouts.clear(); await flush(); },
    tick: async seconds => { clock += seconds * 1000; for (const cb of intervals) { cb(); } await flush(); },
    fail: (action, code) => { failure = {action, code}; }};
}
test('Typing autosaves with draft identity and the latest revision; submit saves before feedback', async() => {
    const h = await editorHarness();
    await h.click('start');
    h.type('A saved essay.');
    await h.debounce();
    h.type('An improved essay.');
    await h.click('submit');
    assert.deepEqual(h.calls.map(c => c.action), ['load', 'start', 'save', 'save', 'submit', 'feedback']);
    assert.equal(h.calls[3].revision, 2);
    assert.equal(h.calls[4].revision, 3);
    assert.equal(h.el('essay').value, '');
    assert.equal(h.el('result').textContent, 'complete');
});
test('Expired timed writing keeps unsaved text visible and submits only the saved snapshot', async() => {
    const h = await editorHarness({id: 2, revision: 3, essay: 'Saved essay.', minwords: 0, maxwords: 1000,
        deadline: 1001, servertime: 1000});
    h.type('Unsaved last sentence.');
    await h.tick(2);
    assert.equal(h.el('essay').readOnly, true);
    assert.equal(h.el('essay').value, 'Unsaved last sentence.');
    assert.equal(h.el('savedessay').textContent, 'Saved essay.');
    assert.equal(h.el('recovery').hidden, false);
    await h.click('submit');
    assert.equal(h.calls.some(c => c.action === 'save'), false);
    assert.equal(h.calls.find(c => c.action === 'submit').revision, 3);
});
test('A stale tab preserves local text and stops autosaving until reloaded', async() => {
    const h = await editorHarness();
    await h.click('start');
    h.fail('save', 'draftconflict');
    h.type('Keep this local writing.');
    await h.debounce();
    await h.tick(5);
    assert.equal(h.el('essay').value, 'Keep this local writing.');
    assert.equal(h.el('error').textContent, 'draftconflict');
    assert.equal(h.el('essay').readOnly, true);
    assert.equal(h.calls.filter(c => c.action === 'save').length, 1);
});
test('A network save failure retains local text and warns before navigation', async() => {
    const h = await editorHarness();
    await h.click('start');
    h.fail('save', 'networkerror');
    h.type('Do not lose this essay.');
    await h.debounce();
    assert.equal(h.el('essay').value, 'Do not lose this essay.');
    assert.equal(h.el('error').hidden, false);
    const event = new h.window.Event('beforeunload', {cancelable: true});
    h.window.dispatchEvent(event);
    assert.equal(event.defaultPrevented, true);
});
