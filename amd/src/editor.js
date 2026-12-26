// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Versioned essay editor with a server-authoritative deadline.
 * @module mod_writingfeedback/editor
 */
import Ajax from 'core/ajax';
import Templates from 'core/templates';
import {getStrings} from 'core/str';

/**
 * Count literal text, identically to the PHP service.
 * @param {string} text Essay text.
 * @returns {number} Word count.
 */
export const words = text => text.split(/[\p{Z}\p{Cc}\u2013\u2014]+/u).filter(Boolean).length;

/**
 * Determine whether the persisted deadline has passed.
 * @param {Object|null} draft Saved draft.
 * @param {number} now Server-adjusted Unix time.
 * @returns {boolean} Whether editing has expired.
 */
export const expired = (draft, now) => Boolean(draft && draft.deadline && now >= draft.deadline);

/**
 * Initialize one activity editor.
 * @param {Object} config Activity settings.
 */
export const init = async config => {
    const root = document.querySelector('[data-region="writingfeedback"]');
    const el = name => root.querySelector(`[data-region="${name}"]`);
    const button = name => root.querySelector(`[data-action="${name}"]`);
    const keys = ['draftsaved', 'saving', 'unsaved', 'networkerror', 'replaceconfirm', 'restartconfirm',
        'reloadconfirm', 'generating', 'processingnotice', 'limitreached', 'unlimited', 'remaining', 'essaytoolong'];
    const values = await getStrings(keys.map(key => ({key, component: 'mod_writingfeedback'})));
    const strings = Object.fromEntries(keys.map((key, i) => [key, values[i]]));
    let draft = null;
    let savedText = '';
    let offset = 0;
    let busy = false;
    let conflict = false;
    let saving = null;
    let debounce = null;
    let token = null;
    let pendingSubmit = false;
    let count = config.count;
    const now = () => Math.floor(Date.now() / 1000) + offset;
    const dirty = () => el('essay').value !== savedText;
    const limited = () => config.maxattempts > 0 && count >= config.maxattempts;
    const error = err => {
        el('error').hidden = false;
        el('error').textContent = err.message || strings.networkerror;
        el('savestatus').textContent = dirty() ? strings.unsaved : draft ? strings.draftsaved : '';
        if (err.errorcode === 'draftconflict') {
            conflict = true;
        }
    };
    const request = async(action, extra = {}) => {
        const result = await Ajax.call([{methodname: 'mod_writingfeedback_attempt', args: {
            cmid: config.cmid, action, draftid: draft?.id || 0, revision: draft?.revision || 0, ...extra,
        }}])[0];
        const data = JSON.parse(result);
        count = data.count;
        return data;
    };
    const refresh = () => {
        const ended = expired(draft, now());
        el('essay').readOnly = !draft || ended || busy || conflict || pendingSubmit;
        el('wordcount').textContent = words(el('essay').value);
        el('wordrange').textContent = `${draft?.minwords ?? config.minwords}–${draft?.maxwords ?? config.maxwords}`;
        el('expiry').hidden = !ended;
        el('recovery').hidden = !ended || !dirty();
        el('savedessay').textContent = savedText;
        el('remaining').textContent = limited() ? strings.limitreached : config.maxattempts
            ? strings.remaining.replace('{$a}', Math.max(0, config.maxattempts - count)) : strings.unlimited;
        if (draft?.deadline) {
            const seconds = Math.max(0, draft.deadline - now());
            el('timer').textContent = `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
        } else {
            el('timer').textContent = '';
        }
        button('start').hidden = Boolean(draft);
        button('start').disabled = busy || limited();
        button('save').disabled = !draft || ended || busy || conflict || pendingSubmit;
        button('submit').disabled = !draft || busy || conflict || limited();
        button('restart').disabled = !draft || busy || limited() || pendingSubmit;
        button('reload').disabled = busy;
        root.querySelectorAll('[data-action="revise"]').forEach(b => {
            b.disabled = busy || limited() || pendingSubmit;
        });
        root.querySelectorAll('[data-action="retry"]').forEach(b => {
            b.disabled = busy;
        });
    };
    const acceptDraft = (value, replaceText = true) => {
        draft = value;
        if (value) {
            offset = value.servertime - Math.floor(Date.now() / 1000);
        }
        savedText = value?.essay || '';
        if (replaceText) {
            el('essay').value = savedText;
        }
        el('savestatus').textContent = dirty() ? strings.unsaved : draft ? strings.draftsaved : '';
        refresh();
    };
    const save = async() => {
        if (saving) {
            await saving;
        }
        if (!draft || !dirty() || conflict || pendingSubmit || expired(draft, now())) {
            return;
        }
        const text = el('essay').value;
        if ([...text].length > 50000) {
            throw new Error(strings.essaytoolong);
        }
        el('savestatus').textContent = strings.saving;
        saving = request('save', {essay: text});
        try {
            const data = await saving;
            acceptDraft(data.draft, false);
        } finally {
            saving = null;
        }
    };
    const renderAttempt = async attempt => {
        const html = await Templates.render('mod_writingfeedback/attempt', {...attempt, canrevise: true});
        el('emptyhistory')?.remove();
        const existing = root.querySelector(`[data-attemptid="${attempt.id}"]`);
        if (existing) {
            existing.outerHTML = html;
        } else {
            el('history').insertAdjacentHTML('afterbegin', html);
        }
    };
    const feedback = async id => {
        el('result').textContent = strings.processingnotice;
        const data = await request('feedback', {attemptid: id});
        await renderAttempt(data.attempt);
        el('result').textContent = data.attempt.statuslabel;
    };
    root.addEventListener('click', async event => {
        const target = event.target.closest('button[data-action]');
        if (!target || target.disabled || busy) {
            return;
        }
        const action = target.dataset.action;
        if ((action === 'restart' && !window.confirm(strings.restartconfirm)) ||
                (action === 'revise' && draft && !window.confirm(strings.replaceconfirm)) ||
                (action === 'reload' && dirty() && !window.confirm(strings.reloadconfirm))) {
            return;
        }
        busy = true;
        el('error').hidden = true;
        refresh();
        try {
            if (saving) {
                await saving;
            }
            if (['start', 'restart', 'revise', 'reload'].includes(action)) {
                const data = await request(action === 'reload' ? 'load' : action,
                    {attemptid: Number(target.dataset.id || 0)});
                conflict = false;
                pendingSubmit = false;
                token = null;
                acceptDraft(data.draft);
            } else if (action === 'save') {
                await save();
            } else if (action === 'submit') {
                if (!pendingSubmit) {
                    await save();
                }
                token = token || window.crypto.randomUUID();
                pendingSubmit = true;
                const data = await request('submit', {token});
                pendingSubmit = false;
                token = null;
                acceptDraft(null);
                await renderAttempt(data.attempt);
                await feedback(data.attempt.id);
            } else if (action === 'retry') {
                await feedback(Number(target.dataset.id));
            }
        } catch (err) {
            // Known validation failures did not accept a submission; transport failures may have done so.
            if (err.errorcode && !['invalidresponse', 'networkerror'].includes(err.errorcode)) {
                pendingSubmit = false;
            }
            error(err);
        } finally {
            busy = false;
            refresh();
        }
    });
    el('essay').addEventListener('input', () => {
        el('savestatus').textContent = dirty() ? strings.unsaved : strings.draftsaved;
        clearTimeout(debounce);
        debounce = setTimeout(() => {
            if (!busy) {
                save().catch(error);
            }
        }, 800);
        refresh();
    });
    setInterval(() => {
        refresh();
        if (!busy) {
            save().catch(error);
        }
    }, 5000);
    setInterval(refresh, 500);
    window.addEventListener('beforeunload', event => {
        if (dirty() || saving || pendingSubmit) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
    try {
        busy = true;
        refresh();
        const data = await request('load');
        acceptDraft(data.draft);
    } catch (err) {
        error(err);
    } finally {
        busy = false;
        refresh();
    }
};
