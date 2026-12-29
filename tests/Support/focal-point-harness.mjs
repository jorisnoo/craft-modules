import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const input = JSON.parse(fs.readFileSync(0, 'utf8'));
const craftFocalPointSource = fs.readFileSync(input.focalPointJsPath, 'utf8');

function createDeferred() {
    let resolve;
    let reject;
    const promise = new Promise((res, rej) => {
        resolve = res;
        reject = rej;
    });
    return { promise, resolve, reject };
}

async function flushMicrotasks() {
    for (let i = 0; i < 12; i++) {
        await Promise.resolve();
    }
}

function createEnvironment(options = {}) {
    const {
        focal = '0.5;0.5',
        uid = 'asset-uid-123',
        preexistingSubmitHandler = null,
        slideout = null,
        sendActionRequestImpl = null,
    } = options;

    let now = 0;
    let nextTimerId = 1;
    const timers = new Map();

    const setTimeoutFake = (fn, delay = 0) => {
        const id = nextTimerId++;
        timers.set(id, { fn, time: now + Number(delay || 0) });
        return id;
    };

    const clearTimeoutFake = (id) => {
        timers.delete(id);
    };

    const advance = async (ms) => {
        const target = now + ms;
        while (true) {
            let nextEntry = null;
            for (const [id, entry] of timers.entries()) {
                if (entry.time <= target && (!nextEntry || entry.time < nextEntry.entry.time)) {
                    nextEntry = { id, entry };
                }
            }
            if (!nextEntry) {
                break;
            }
            timers.delete(nextEntry.id);
            now = nextEntry.entry.time;
            nextEntry.entry.fn();
            await flushMicrotasks();
        }
        now = target;
        await flushMicrotasks();
    };

    const eventsMap = new WeakMap();
    const dataMap = new WeakMap();

    const getEvents = (el) => {
        if (!eventsMap.has(el)) {
            eventsMap.set(el, {});
        }
        return eventsMap.get(el);
    };

    const getData = (el) => {
        if (!dataMap.has(el)) {
            dataMap.set(el, {});
        }
        return dataMap.get(el);
    };

    const makeElement = (tag, init = {}) => ({
        tagName: tag.toUpperCase(),
        id: init.id || '',
        attrs: { ...(init.attrs || {}) },
        props: { ...(init.props || {}) },
        css: { ...(init.css || {}) },
        text: init.text || '',
        children: [],
        parent: null,
        isConnected: true,
        complete: init.complete ?? true,
        naturalWidth: init.naturalWidth ?? 800,
        width: init.width ?? 400,
        height: init.height ?? 300,
        classes: new Set(init.classes || []),
    });

    const append = (parent, child) => {
        child.parent = parent;
        parent.children.push(child);
        return child;
    };

    const formEl = makeElement('form', { id: 'main-form' });
    const panelEl = makeElement('div', { id: input.ids.panelId, props: { hidden: true } });
    const containerEl = makeElement('div', {
        id: input.ids.containerId,
        width: 400,
        height: 300,
        classes: ['button-fade', 'asset-image-preview'],
    });
    const buttonsEl = makeElement('div', { classes: ['buttons'] });
    const toggleEl = makeElement('div', { id: input.ids.toggleId, classes: ['btn'] });
    const imgEl = makeElement('img', {
        attrs: { 'data-src': '/preview.jpg', 'data-uid': uid, 'data-focal': focal },
    });
    const revealEl = makeElement('button', { id: input.ids.revealId, text: 'Set focal point' });
    const submitBtnEl = makeElement('button', { attrs: { type: 'submit' } });
    submitBtnEl.form = formEl;

    append(formEl, revealEl);
    append(formEl, panelEl);
    append(panelEl, containerEl);
    append(containerEl, buttonsEl);
    append(buttonsEl, toggleEl);
    append(containerEl, imgEl);
    append(formEl, submitBtnEl);

    getData(imgEl).focal = focal;
    getData(imgEl).uid = uid;
    if (slideout) {
        getData(formEl).cpScreen = slideout;
    }

    const byId = new Map([
        [formEl.id, formEl],
        [panelEl.id, panelEl],
        [containerEl.id, containerEl],
        [toggleEl.id, toggleEl],
        [revealEl.id, revealEl],
    ]);

    const windowListeners = new Map();
    const windowObj = {
        setTimeout: setTimeoutFake,
        clearTimeout: clearTimeoutFake,
        addEventListener(type, fn) {
            if (!windowListeners.has(type)) windowListeners.set(type, new Set());
            windowListeners.get(type).add(fn);
        },
        removeEventListener(type, fn) {
            windowListeners.get(type)?.delete(fn);
        },
        dispatchEvent(ev) {
            for (const fn of [...(windowListeners.get(ev.type) || [])]) {
                fn(ev);
            }
        },
    };

    const headEl = {
        appendChild() {},
        removeChild() {},
    };

    const documentObj = {
        head: headEl,
        createElement: () => ({
            type: '',
            setAttribute() {},
            appendChild() {},
            childNodes: [],
            parentNode: headEl,
        }),
        createTextNode: (text) => ({ text }),
        querySelector: () => null,
        contains(node) {
            let cur = node;
            while (cur) {
                if (cur === formEl) return formEl.isConnected;
                cur = cur.parent;
            }
            return false;
        },
    };

    const makeJQueryEvent = (typeOrEv, props = {}) => {
        const isString = typeof typeOrEv === 'string';
        const base = isString ? { type: typeOrEv } : { ...typeOrEv };
        let defaultPrevented = false;
        let propagationStopped = false;
        let immediatePropagationStopped = false;
        const ev = Object.assign(
            {
                type: base.type,
                timeStamp: now,
                isDefaultPrevented: () => defaultPrevented,
                preventDefault() {
                    defaultPrevented = true;
                },
                isPropagationStopped: () => propagationStopped,
                stopPropagation() {
                    propagationStopped = true;
                },
                isImmediatePropagationStopped: () => immediatePropagationStopped,
                stopImmediatePropagation() {
                    immediatePropagationStopped = true;
                    propagationStopped = true;
                },
            },
            base,
            props
        );
        return ev;
    };

    const formSubmissions = [];

    const triggerOnEl = (el, eventArg, extraData) => {
        const ev =
            typeof eventArg === 'string'
                ? makeJQueryEvent(eventArg, extraData)
                : typeof eventArg.preventDefault === 'function'
                  ? eventArg
                  : makeJQueryEvent(eventArg, extraData);

        const bucket = getEvents(el)[ev.type] || [];
        for (const entry of [...bucket]) {
            if (ev.isImmediatePropagationStopped()) {
                break;
            }
            entry.handler.call(el, ev);
        }

        if (el === formEl && ev.type === 'submit' && !ev.isDefaultPrevented()) {
            formSubmissions.push({
                via: ev.originalEvent ? 'native' : 'jquery',
                submitter: ev.originalEvent?.submitter || null,
                saveShortcut: ev.saveShortcut,
                customTrigger: ev.customTrigger,
                time: now,
            });
        }

        return ev;
    };

    formEl.requestSubmit = (submitter = null) => {
        const ev = makeJQueryEvent('submit', {
            originalEvent: { type: 'submit', submitter },
        });
        triggerOnEl(formEl, ev);
    };

    const wrap = (elements) => {
        const list = (Array.isArray(elements) ? elements : elements ? [elements] : []).filter(Boolean);
        const jq = {
            length: list.length,
            on(events, handler) {
                for (const raw of events.split(/\s+/).filter(Boolean)) {
                    const [type, ...ns] = raw.split('.');
                    const namespace = ns.join('.');
                    for (const el of list) {
                        const map = getEvents(el);
                        map[type] = map[type] || [];
                        map[type].push({ type, namespace, handler });
                    }
                }
                return jq;
            },
            one(events, handler) {
                const once = function (ev) {
                    jq.off(events, once);
                    return handler.call(this, ev);
                };
                return jq.on(events, once);
            },
            off(events, handler) {
                for (const raw of events.split(/\s+/).filter(Boolean)) {
                    const [type, ...ns] = raw.split('.');
                    const namespace = ns.join('.');
                    for (const el of list) {
                        const map = getEvents(el);
                        if (!map[type]) continue;
                        map[type] = map[type].filter((entry) => {
                            if (namespace && entry.namespace !== namespace) return true;
                            if (handler && entry.handler !== handler) return true;
                            return false;
                        });
                    }
                }
                return jq;
            },
            trigger(ev, extra) {
                for (const el of list) {
                    triggerOnEl(el, ev, extra);
                }
                return jq;
            },
            prop(name, value) {
                if (arguments.length === 1) return list[0]?.props[name];
                for (const el of list) el.props[name] = value;
                return jq;
            },
            attr(name, value) {
                if (arguments.length === 1) return list[0]?.attrs[name];
                for (const el of list) el.attrs[name] = value;
                return jq;
            },
            data(name, value) {
                if (arguments.length === 1) return list[0] ? getData(list[0])[name] : undefined;
                for (const el of list) getData(el)[name] = value;
                return jq;
            },
            text(value) {
                if (arguments.length === 0) return list[0]?.text || '';
                for (const el of list) el.text = String(value);
                return jq;
            },
            find(selector) {
                const found = [];
                const walk = (node) => {
                    for (const child of node.children || []) {
                        if (selector === 'img' && child.tagName === 'IMG') {
                            found.push(child);
                        } else if (selector.startsWith('.') && child.classes?.has(selector.slice(1))) {
                            found.push(child);
                        }
                        walk(child);
                    }
                };
                for (const el of list) walk(el);
                return wrap(found);
            },
            closest(selector) {
                const targetTag = selector.toUpperCase();
                let cur = list[0];
                while (cur) {
                    if (cur.tagName === targetTag) return wrap(cur);
                    cur = cur.parent;
                }
                return wrap([]);
            },
            parents(selector) {
                const cls = selector.startsWith('.') ? selector.slice(1) : null;
                const found = [];
                let cur = list[0]?.parent;
                while (cur) {
                    if (!cls || cur.classes?.has(cls)) found.push(cur);
                    cur = cur.parent;
                }
                return wrap(found);
            },
            appendTo(target) {
                const parent = target?.[0];
                if (parent) {
                    for (const el of list) append(parent, el);
                }
                return jq;
            },
            hide() {
                for (const el of list) el.css.display = 'none';
                return jq;
            },
            show() {
                for (const el of list) el.css.display = 'block';
                return jq;
            },
            css(prop, val) {
                if (typeof prop === 'object') {
                    for (const el of list) Object.assign(el.css, prop);
                    return jq;
                }
                if (arguments.length === 1) return list[0]?.css[prop];
                for (const el of list) el.css[prop] = val;
                return jq;
            },
            position() {
                const el = list[0];
                return {
                    left: Number(el?.css.left ?? 0),
                    top: Number(el?.css.top ?? 0),
                };
            },
            outerWidth() {
                return list[0]?.width ?? 20;
            },
            outerHeight() {
                return list[0]?.height ?? 20;
            },
            width() {
                return list[0]?.width ?? 400;
            },
            height() {
                return list[0]?.height ?? 300;
            },
        };
        list.forEach((el, i) => {
            jq[i] = el;
        });
        return jq;
    };

    const $ = (selector) => {
        if (selector === windowObj) return wrap(windowObj);
        if (typeof selector === 'string') {
            if (selector.startsWith('#')) {
                const found = byId.get(selector.slice(1));
                return wrap(found ? [found] : []);
            }
            if (selector.startsWith('<')) {
                const idMatch = selector.match(/id="([^"]+)"/);
                const el = makeElement('div', {
                    id: idMatch ? idMatch[1] : '',
                    width: 20,
                    height: 20,
                    classes: ['preview-focal-point'],
                });
                if (el.id) byId.set(el.id, el);
                return wrap(el);
            }
            return wrap([]);
        }
        if (selector && typeof selector.length === 'number') return selector;
        return wrap(selector);
    };
    $.Event = makeJQueryEvent;
    $._data = (el, key) => (key === 'events' ? getEvents(el) : undefined);

    if (preexistingSubmitHandler) {
        $(formEl).on('submit', preexistingSubmitHandler);
    }

    const focalRequests = [];
    const errors = [];
    const announcements = [];
    let previewRefreshes = 0;

    const Craft = {
        t: (_cat, msg) => msg,
        cp: {
            announce: (msg) => announcements.push(msg),
            displayError: (msg) => errors.push(msg),
        },
        Preview: {
            refresh: () => {
                previewRefreshes++;
            },
        },
        sendActionRequest(method, action, opts) {
            const record = { method, action, data: opts.data, time: now, settled: false };
            focalRequests.push(record);
            if (sendActionRequestImpl) {
                return Promise.resolve(sendActionRequestImpl(record)).finally(() => {
                    record.settled = true;
                });
            }
            record.settled = true;
            return Promise.resolve({ data: { success: true } });
        },
    };

    const consoleErrors = [];
    const context = vm.createContext({
        window: windowObj,
        document: documentObj,
        navigator: { userAgent: 'node-test' },
        setTimeout: setTimeoutFake,
        clearTimeout: clearTimeoutFake,
        $,
        jQuery: $,
        Craft,
        console: {
            error: (...args) => consoleErrors.push(args),
            log: () => {},
            warn: () => {},
        },
    });

    vm.runInContext(craftFocalPointSource, context);
    vm.runInContext(input.widgetJs, context);

    const openPicker = () => {
        $(revealEl).trigger('click');
    };

    const clickDone = () => {
        $(revealEl).trigger('click');
    };

    const dragMarker = (dx, dy) => {
        const $marker = $(containerEl).find('.preview-focal-point');
        assert.equal($marker.length, 1, 'Expected focal point marker to be rendered');
        $marker.trigger(makeJQueryEvent('mousedown', { pageX: 100, pageY: 100 }));
        $(windowObj).trigger(makeJQueryEvent('mousemove', { pageX: 100 + dx, pageY: 100 + dy }));
        $(windowObj).trigger(makeJQueryEvent('mouseup'));
    };

    const clickToggle = () => {
        $(toggleEl).trigger('click');
    };

    return {
        $,
        Craft,
        windowObj,
        formEl,
        containerEl,
        revealEl,
        toggleEl,
        submitBtnEl,
        focalRequests,
        formSubmissions,
        errors,
        announcements,
        consoleErrors,
        get previewRefreshes() {
            return previewRefreshes;
        },
        openPicker,
        clickDone,
        dragMarker,
        clickToggle,
        advance,
        flushMicrotasks,
    };
}

// 1. Drag marker and save within 1.5s WITHOUT clicking Done
{
    const deferred = createDeferred();
    const env = createEnvironment({
        sendActionRequestImpl: () => deferred.promise,
    });

    env.openPicker();
    env.dragMarker(60, 40);
    await env.advance(700);
    assert.equal(env.focalRequests.length, 0, 'Debounce should not have fired yet at 700ms');

    env.formEl.requestSubmit(env.submitBtnEl);
    assert.equal(env.focalRequests.length, 1, 'Submitting form must flush pending focal point immediately');
    assert.equal(env.formSubmissions.length, 0, 'Form must wait for focal point save before submitting');

    deferred.resolve({ data: { success: true } });
    await env.flushMicrotasks();
    assert.equal(env.formSubmissions.length, 1, 'Form should submit once focal point save finishes');
    assert.equal(env.formSubmissions[0].submitter, env.submitBtnEl, 'Submitter button should be preserved');

    await env.advance(2000);
    assert.equal(env.focalRequests.length, 1, 'Original debounce timer must not fire a duplicate save');
}

// 2. Drag marker, click Done -> flushes immediately; click Save while in flight -> waits for same request
{
    const deferred = createDeferred();
    const env = createEnvironment({
        sendActionRequestImpl: () => deferred.promise,
    });

    env.openPicker();
    env.dragMarker(-40, 30);
    await env.advance(300);
    env.clickDone();
    assert.equal(env.focalRequests.length, 1, 'Clicking Done must flush pending focal point immediately');

    await env.advance(200);
    env.formEl.requestSubmit(env.submitBtnEl);
    assert.equal(env.focalRequests.length, 1, 'Submitting while in flight must reuse the same request');
    assert.equal(env.formSubmissions.length, 0, 'Form must wait for in-flight Done save to finish');

    // Double-click Save while waiting
    env.formEl.requestSubmit(env.submitBtnEl);
    assert.equal(env.focalRequests.length, 1);

    deferred.resolve({ data: { success: true } });
    await env.flushMicrotasks();
    assert.equal(env.formSubmissions.length, 1, 'Form should submit exactly once after in-flight save completes');

    await env.advance(2000);
    assert.equal(env.focalRequests.length, 1, 'No duplicate focal point requests should fire later');
}

// 3. Wait past debounce (2.5s) then save -> submits immediately with no second focal request
{
    const env = createEnvironment();
    env.openPicker();
    env.dragMarker(50, 20);
    await env.advance(2500);
    assert.equal(env.focalRequests.length, 1, 'Debounce should have saved after 1.5s');

    env.formEl.requestSubmit(env.submitBtnEl);
    assert.equal(env.focalRequests.length, 1, 'Save after completed debounce must not resend focal point');
    assert.equal(env.formSubmissions.length, 1, 'Form should submit immediately when nothing is pending');
}

// 4. Open picker without dragging, click Done and Save -> zero focal requests
{
    const env = createEnvironment();
    env.openPicker();
    env.clickDone();
    env.formEl.requestSubmit(env.submitBtnEl);
    assert.equal(env.focalRequests.length, 0, 'Untouched picker must not send focal point request');
    assert.equal(env.formSubmissions.length, 1);
}

// 5. Toggle Disable focal point when centered (0.5;0.5) and immediately click Save
{
    const deferred = createDeferred();
    const env = createEnvironment({
        focal: '0.5;0.5',
        sendActionRequestImpl: () => deferred.promise,
    });
    env.openPicker();
    env.clickToggle();
    env.formEl.requestSubmit(env.submitBtnEl);
    assert.equal(env.focalRequests.length, 1, 'Toggling centered focal point must flush before submit');
    assert.equal(env.focalRequests[0].data.focalEnabled, false);
    assert.equal(env.formSubmissions.length, 0);

    deferred.resolve({ data: { success: true } });
    await env.flushMicrotasks();
    assert.equal(env.formSubmissions.length, 1);
}

// 6. Focal save fails -> form does NOT submit, error displayed, retry on next Save succeeds
{
    let attempt = 0;
    const secondDeferred = createDeferred();
    const env = createEnvironment({
        sendActionRequestImpl: () => {
            attempt++;
            if (attempt === 1) {
                return Promise.reject(new Error('Network down'));
            }
            return secondDeferred.promise;
        },
    });
    env.openPicker();
    env.dragMarker(25, 25);
    env.formEl.requestSubmit(env.submitBtnEl);
    await env.flushMicrotasks();
    assert.equal(env.focalRequests.length, 1);
    assert.equal(env.formSubmissions.length, 0, 'Form must not submit when focal point save fails');
    assert.equal(env.errors.length, 1, 'Failure must surface a CP error');

    // Retry Save
    env.formEl.requestSubmit(env.submitBtnEl);
    assert.equal(env.focalRequests.length, 2, 'Retry must resend pending focal point');
    secondDeferred.resolve({ data: { success: true } });
    await env.flushMicrotasks();
    assert.equal(env.formSubmissions.length, 1, 'Form should submit after retry succeeds');
}

// 7. Pre-existing ElementEditor handler calling stopImmediatePropagation + Craft.submitForm custom event props
{
    const deferred = createDeferred();
    const editorSubmits = [];
    const customTrigger = { id: 'save-and-continue' };
    const env = createEnvironment({
        preexistingSubmitHandler(ev) {
            ev.preventDefault();
            ev.stopPropagation();
            ev.stopImmediatePropagation();
            editorSubmits.push({
                saveShortcut: ev.saveShortcut,
                customTrigger: ev.customTrigger,
                focalSettled: env.focalRequests[0]?.settled ?? false,
            });
        },
        sendActionRequestImpl: () => deferred.promise,
    });

    env.openPicker();
    env.dragMarker(35, -20);
    env.$(env.formEl).trigger(env.$.Event('submit', { saveShortcut: true, customTrigger }));

    assert.equal(editorSubmits.length, 0, 'Pre-existing ElementEditor submit must wait for focal flush');
    assert.equal(env.focalRequests.length, 1);

    deferred.resolve({ data: { success: true } });
    await env.flushMicrotasks();

    assert.equal(editorSubmits.length, 1, 'ElementEditor submit must run after focal flush');
    assert.equal(editorSubmits[0].saveShortcut, true);
    assert.equal(editorSubmits[0].customTrigger, customTrigger);
    assert.equal(editorSubmits[0].focalSettled, true);
}

// 8. ElementEditorSlideout onBeforeSubmit (Cmd+S path) awaits flush and hides spinner on failure
{
    const deferred = createDeferred();
    let spinnerHidden = false;
    let prevHookCalled = false;
    const slideout = {
        settings: {
            onBeforeSubmit: async () => {
                prevHookCalled = true;
            },
        },
        hideSubmitSpinner() {
            spinnerHidden = true;
        },
    };
    const env = createEnvironment({
        slideout,
        sendActionRequestImpl: () => deferred.promise,
    });

    env.openPicker();
    env.dragMarker(20, 20);
    const beforeSubmitPromise = slideout.settings.onBeforeSubmit();
    assert.equal(env.focalRequests.length, 1);
    assert.equal(prevHookCalled, false, 'Previous onBeforeSubmit must wait for focal flush');

    deferred.resolve({ data: { success: true } });
    await beforeSubmitPromise;
    assert.equal(prevHookCalled, true);
    assert.equal(spinnerHidden, false);

    // Failure hides spinner
    const failSlideout = {
        settings: { onBeforeSubmit: async () => {} },
        hideSubmitSpinner() {
            spinnerHidden = true;
        },
    };
    const failEnv = createEnvironment({
        slideout: failSlideout,
        sendActionRequestImpl: () => Promise.reject(new Error('boom')),
    });
    failEnv.openPicker();
    failEnv.dragMarker(15, 15);
    await assert.rejects(() => failSlideout.settings.onBeforeSubmit(), /boom/);
    assert.equal(spinnerHidden, true, 'Slideout submit spinner must hide on flush error');
}

// 9. beforeunload warns only while pending/saving and flushes
{
    const deferred = createDeferred();
    const env = createEnvironment({
        sendActionRequestImpl: () => deferred.promise,
    });
    env.openPicker();

    let prevented = false;
    env.windowObj.dispatchEvent({
        type: 'beforeunload',
        returnValue: undefined,
        preventDefault() {
            prevented = true;
        },
    });
    assert.equal(prevented, false, 'Untouched picker must not block unload');

    env.dragMarker(10, 10);
    const unloadEv = {
        type: 'beforeunload',
        returnValue: undefined,
        preventDefault() {
            prevented = true;
        },
    };
    env.windowObj.dispatchEvent(unloadEv);
    assert.equal(prevented, true, 'Pending focal point must warn on unload');
    assert.equal(unloadEv.returnValue, '');
    assert.equal(env.focalRequests.length, 1, 'beforeunload should also kick off pending save');

    deferred.resolve({ data: { success: true } });
    await env.flushMicrotasks();

    let preventedAfter = false;
    env.windowObj.dispatchEvent({
        type: 'beforeunload',
        returnValue: undefined,
        preventDefault() {
            preventedAfter = true;
        },
    });
    assert.equal(preventedAfter, false, 'Completed focal save must not block unload');
}

// 10. Form detached during in-flight flush does not resubmit; disabled submitter falls back cleanly
{
    const deferred = createDeferred();
    const env = createEnvironment({
        sendActionRequestImpl: () => deferred.promise,
    });
    env.openPicker();
    env.dragMarker(30, 15);
    env.formEl.requestSubmit(env.submitBtnEl);
    assert.equal(env.focalRequests.length, 1);

    // Form detached before focal save settles
    env.formEl.isConnected = false;
    deferred.resolve({ data: { success: true } });
    await env.flushMicrotasks();
    assert.equal(env.formSubmissions.length, 0, 'Detached form must not resubmit after focal save settles');
}

// 11. Closing a Craft slideout (isOpen = false while form stays connected and Garnish listener is disabled)
// must neither trigger a native form POST on Save nor proceed with elementEditor save on Cmd+S
{
    const deferred = createDeferred();
    let slideoutDisabled = false;
    const slideoutSubmits = [];
    const slideout = {
        isOpen: true,
        settings: { onBeforeSubmit: async () => {} },
        hideSubmitSpinner() {},
    };
    const env = createEnvironment({
        slideout,
        preexistingSubmitHandler(ev) {
            // Mirrors Garnish.Base.addListener skipping CpScreenSlideout.handleSubmit after slideout.disable()
            if (slideoutDisabled) {
                return;
            }
            ev.preventDefault();
            slideoutSubmits.push(ev);
        },
        sendActionRequestImpl: () => deferred.promise,
    });

    env.openPicker();
    env.dragMarker(30, 15);
    env.formEl.requestSubmit(env.submitBtnEl);
    assert.equal(env.focalRequests.length, 1);

    // Craft.Slideout.prototype.close() keeps $container in document.body, sets isOpen = false, and disables listeners
    slideout.isOpen = false;
    slideoutDisabled = true;

    deferred.resolve({ data: { success: true } });
    await env.flushMicrotasks();
    assert.equal(slideoutSubmits.length, 0, 'Closed slideout handler must not run');
    assert.equal(env.formSubmissions.length, 0, 'Closed slideout must not fall through to native browser form POST');
}

{
    const deferred = createDeferred();
    let spinnerHidden = false;
    let prevHookCalled = false;
    let editorSaveCalled = false;
    const slideout = {
        isOpen: true,
        settings: {
            onBeforeSubmit: async () => {
                prevHookCalled = true;
            },
        },
        hideSubmitSpinner() {
            spinnerHidden = true;
        },
    };
    const env = createEnvironment({
        slideout,
        sendActionRequestImpl: () => deferred.promise,
    });

    env.openPicker();
    env.dragMarker(25, 10);

    // Mirrors ElementEditorSlideout.prototype.handleSubmit on Cmd+S / Ctrl+S
    const cmdSPromise = (async () => {
        await slideout.settings.onBeforeSubmit();
        editorSaveCalled = true;
    })();
    assert.equal(env.focalRequests.length, 1);

    // Editor closes/cancels slideout while focal flush is in flight
    slideout.isOpen = false;
    deferred.resolve({ data: { success: true } });
    await env.flushMicrotasks();
    void cmdSPromise;

    assert.equal(spinnerHidden, true, 'Closing slideout during Cmd+S flush must hide submit spinner');
    assert.equal(prevHookCalled, false, 'Closing slideout during Cmd+S flush must not run remaining beforeSubmit hooks');
    assert.equal(editorSaveCalled, false, 'Closing slideout during Cmd+S flush must not save cancelled slideout changes');
}

{
    // Closed slideout with a failed focal save must not block subsequent page navigation via beforeunload
    const slideout = {
        isOpen: true,
        settings: { onBeforeSubmit: async () => {} },
    };
    const env = createEnvironment({
        slideout,
        sendActionRequestImpl: () => Promise.reject(new Error('Network down')),
    });
    env.openPicker();
    env.dragMarker(20, 20);
    env.clickDone();
    await env.flushMicrotasks();
    assert.equal(env.errors.length, 1);

    slideout.isOpen = false;
    let prevented = false;
    env.windowObj.dispatchEvent({
        type: 'beforeunload',
        returnValue: undefined,
        preventDefault() {
            prevented = true;
        },
    });
    assert.equal(prevented, false, 'Closed slideout must not block page unload');
}

{
    // Open slideout that reloaded content (detaching previous container) still delegates onBeforeSubmit cleanly
    let baseHookCalls = 0;
    const slideout = {
        isOpen: true,
        settings: {
            onBeforeSubmit: async () => {
                baseHookCalls++;
            },
        },
        hideSubmitSpinner() {},
    };
    const env = createEnvironment({
        slideout,
    });
    env.openPicker();
    // Simulate slideout.reload() / switchSite() detaching old container while slideout stays open
    env.containerEl.parent = null;

    await slideout.settings.onBeforeSubmit();
    assert.equal(baseHookCalls, 1, 'Detached widget on still-open slideout must delegate to previous onBeforeSubmit');
}

{
    const deferred = createDeferred();
    const env = createEnvironment({
        sendActionRequestImpl: () => deferred.promise,
    });
    env.openPicker();
    env.dragMarker(30, 15);
    env.formEl.requestSubmit(env.submitBtnEl);
    env.submitBtnEl.disabled = true;

    deferred.resolve({ data: { success: true } });
    await env.flushMicrotasks();
    assert.equal(env.formSubmissions.length, 1, 'Form should still submit when original submitter becomes disabled');
    assert.equal(env.formSubmissions[0].submitter, null, 'Disabled submitter should fall back to requestSubmit()');
}

console.log('ALL_FOCAL_POINT_SCENARIOS_PASSED');
