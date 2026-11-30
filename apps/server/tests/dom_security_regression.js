'use strict';

// Dependency-free URL and consumer regressions. The DOM double models properties/events;
// real-browser rendering and JavaScript execution remain separate integration checks.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const staticRoot = path.join(__dirname, '../public/static');
const origin = 'https://factory.example';
const hostileText = '<img src=x onerror="globalThis.executed=true">';

class Element {
    constructor(tagName = 'div') {
        this.tagName = tagName.toUpperCase();
        this.attributes = new Map();
        this.queries = new Map();
        this.listeners = new Map();
        this.children = [];
        this.value = '';
        this.textContent = '';
        this.files = [];
        this.hidden = false;
        this._html = '';
        this.dataset = {};
        this.style = {};
        this.options = [];
        const classes = new Set();
        this.classList = {
            add: (...names) => names.forEach(name => classes.add(name)),
            remove: (...names) => names.forEach(name => classes.delete(name)),
            contains: name => classes.has(name),
            toggle: (name, active) => {
                active = active === undefined ? !classes.has(name) : active;
                active ? classes.add(name) : classes.delete(name);
                return active;
            },
        };
    }
    get innerHTML() { return this._html; }
    set innerHTML(value) { this._html = value; this.children = []; }
    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    getAttribute(name) { return this.attributes.has(name) ? this.attributes.get(name) : null; }
    hasAttribute(name) { return this.attributes.has(name); }
    removeAttribute(name) { this.attributes.delete(name); if (name === 'src') this.src = ''; }
    querySelector(selector) { return this.queries.get(selector) || null; }
    querySelectorAll(selector) { return this.queries.get(selector) || []; }
    addEventListener(name, callback) {
        this.listeners.set(name, [...(this.listeners.get(name) || []), callback]);
    }
    emit(name, event = {}) {
        (this.listeners.get(name) || []).forEach(callback => callback({target: this, preventDefault() {}, ...event}));
    }
    append(...children) { children.forEach(child => this.appendChild(child)); }
    replaceChildren(...children) { this.children = []; this.append(...children); }
    dispatchEvent(event) { this.emit(event.type, event); }
    appendChild(child) { this.children.push(child); child.parent = this; return child; }
    prepend(child) { this.children.unshift(child); child.parent = this; }
    remove() { this.parent.children.splice(this.parent.children.indexOf(this), 1); }
    get lastElementChild() { return this.children[this.children.length - 1]; }
    closest() { return this.closestElement || null; }
    focus() { this.focused = true; }
    scrollIntoView() {}
}

function environment() {
    const document = new Element('document');
    document.body = new Element('body');
    document.createElement = name => new Element(name);
    const revoked = [];
    let nextBlob = 1;
    class TestURL extends URL {
        static createObjectURL() { return 'blob:' + origin + '/local-preview-' + nextBlob++; }
        static revokeObjectURL(value) { revoked.push(value); }
    }
    class DataTransfer {
        constructor() { this.files = []; this.items = {add: file => this.files.push(file)}; }
    }
    const window = {
        location: new URL(origin + '/workspace/tools'), innerWidth: 1200,
        addEventListener() {}, localStorage: {getItem() { return null; }, setItem() {}},
        lucide: {createIcons() {}},
        sessionStorage: {getItem() { return null; }, removeItem() {}},
    };
    const context = vm.createContext({
        document, window, URL: TestURL, URLSearchParams, DataTransfer,
        HTMLElement: Element, HTMLFormElement: Element, HTMLInputElement: Element,
        HTMLTextAreaElement: Element, HTMLSelectElement: Element, HTMLButtonElement: Element, HTMLImageElement: Element,
        navigator: {clipboard: {writeText: () => Promise.resolve()}},
        fetch: () => Promise.reject(new Error('No network is permitted in this test.')),
        Event: class { constructor(type) { this.type = type; } },
        console,
    });
    return {document, window, context, revoked};
}

function source(name) { return fs.readFileSync(path.join(staticRoot, name), 'utf8'); }
function run(env, name) { vm.runInContext(source(name), env.context, {filename: name}); }
function exposeFunction(env, name, fn) {
    const match = source(name).match(new RegExp('(?:^|\\n)( *)function ' + fn + '\\([^]*?\\n\\1}'));
    assert.ok(match, name + ' exposes the expected local policy for testing');
    vm.runInContext(match[0], env.context);
    return env.context[fn];
}
function mapped(root, selector, tag) {
    const element = new Element(tag);
    root.queries.set(selector, element);
    return element;
}
function nodes(root, selectors) {
    return Object.fromEntries(selectors.map(selector => [selector, mapped(root, '[' + selector + ']')]));
}
function assertLiteral(element, text) {
    assert.equal(element.textContent, text);
    assert.equal(element.innerHTML, '', 'Untrusted text must not become markup');
}
const settle = () => new Promise(resolve => setImmediate(resolve));

async function main() {
    // Every independently loaded script must preserve local previews/data images while
    // rejecting active documents, executable schemes, foreign blobs and malformed URLs.
    for (const name of ['console.js', 'landing.js', 'experience.js']) {
        const env = environment();
        const safe = exposeFunction(env, name, 'safeImageUrl');
        for (const value of ['javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'java\nscript:alert(1)',
            'vbscript:msgbox(1)', 'data:text/html,' + hostileText, 'file:///tmp/image.png',
            'blob:https://attacker.example/preview', 'https://user:pass@factory.example/image.png', 'https://[invalid', '', null]) {
            assert.equal(safe(value), '', name + ': rejected image URL ' + value);
        }
        for (const value of ['/uploads/商品.png', 'https://cdn.example/image.png?signature=abc&part=2',
            'blob:' + origin + '/preview', 'data:image/png;base64,aGVsbG8=',
            'data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=',
            'data:image/svg+xml,%3Csvg%20xmlns="http://www.w3.org/2000/svg"/%3E']) {
            assert.equal(safe(value), new URL(value, env.window.location.href).href, name + ': supported image preserved');
        }
        assert.equal(new URL(safe('/image.png" onerror="alert(1)')).origin, origin);
    }
    // Asset details use image-only policy for the preview and stricter HTTP(S) links.
    {
        const env = environment();
        const panel = mapped(env.document, '[data-asset-detail-panel]');
        const view = nodes(panel, ['data-asset-detail-image', 'data-asset-detail-title', 'data-asset-detail-meta',
            'data-asset-detail-open', 'data-asset-detail-download', 'data-asset-detail-close']);
        const button = new Element('button');
        env.document.queries.set('[data-asset-detail]', [button]);
        run(env, 'experience.js'); env.document.emit('DOMContentLoaded');
        button.setAttribute('data-asset-detail-src', 'javascript:globalThis.executed=true');
        button.setAttribute('data-asset-detail-download-url', 'data:text/html,' + hostileText);
        button.setAttribute('data-asset-detail-title', hostileText);
        button.setAttribute('data-asset-detail-meta', hostileText);
        button.emit('click');
        assert.equal(view['data-asset-detail-image'].src, '');
        assert.equal(view['data-asset-detail-open'].href, '#');
        assert.equal(view['data-asset-detail-download'].href, '#');
        assertLiteral(view['data-asset-detail-title'], hostileText);
        assertLiteral(view['data-asset-detail-meta'], hostileText);
        assert.equal(panel.hidden, false);
        assert.equal(view['data-asset-detail-close'].focused, true);
        button.setAttribute('data-asset-detail-src', 'https://cdn.example/product.png?x=1&y=2');
        button.setAttribute('data-asset-detail-download-url', '/workspace/assets/7/download');
        button.emit('click');
        assert.equal(view['data-asset-detail-image'].src, 'https://cdn.example/product.png?x=1&y=2');
        assert.equal(view['data-asset-detail-open'].href, 'https://cdn.example/product.png?x=1&y=2');
        assert.equal(view['data-asset-detail-download'].href, origin + '/workspace/assets/7/download');
        view['data-asset-detail-close'].emit('click'); assert.equal(panel.hidden, true);
    }

    // Current console fallback and viewer consumers must enforce the same image policy.
    {
        const env = environment();
        const fallback = new Element('img');
        fallback.setAttribute('data-fallback', 'javascript:globalThis.executed=true');
        env.document.queries.set('img[data-fallback]', [fallback]);
        run(env, 'console.js'); env.context.setupImageFallbacks();
        fallback.emit('error');
        assert.equal(fallback.src, '');
        assert.equal(fallback.getAttribute('data-fallback-used'), '1');
    }
    {
        const env = environment();
        const viewer = mapped(env.document, '[data-asset-viewer]');
        const view = nodes(viewer, ['data-asset-viewer-image', 'data-asset-viewer-title', 'data-asset-viewer-close',
            'data-asset-viewer-stage', 'data-asset-viewer-content', 'data-asset-viewer-minus', 'data-asset-viewer-plus',
            'data-asset-viewer-zoom', 'data-asset-viewer-previous', 'data-asset-viewer-next', 'data-asset-viewer-counter', 'data-asset-viewer-download']);
        view['data-asset-viewer-content'].style = {};
        viewer.showModal = () => { viewer.open = true; };
        viewer.close = () => { viewer.open = false; };
        const button = new Element('button');
        button.setAttribute('data-asset-preview-src', 'javascript:globalThis.executed=true');
        button.setAttribute('data-asset-preview-title', hostileText);
        button.setAttribute('data-asset-preview-id', '7/../../admin');
        button.setAttribute('data-asset-preview-fallback', 'data:text/html,evil');
        env.document.queries.set('[data-asset-preview-src]', [button]);
        run(env, 'console.js'); env.context.setupAssetPreview(); button.emit('click');
        assert.equal(view['data-asset-viewer-image'].src, '');
        assertLiteral(view['data-asset-viewer-title'], hostileText);
        assert.equal(view['data-asset-viewer-download'].href, '/workspace/assets/' + encodeURIComponent('7/../../admin') + '/download');
        view['data-asset-viewer-image'].emit('error');
        assert.equal(view['data-asset-viewer-image'].src, '');
        button.setAttribute('data-asset-preview-src', 'blob:' + origin + '/local'); button.emit('click');
        assert.equal(view['data-asset-viewer-image'].src, 'blob:' + origin + '/local');
    }
    // Exercise each current file-picker consumer, including cleanup/removal, rather
    // than accepting arbitrary input strings as preview addresses.
    for (const name of ['free-create-runtime.js', 'product-suite-runtime.js', 'video-create.js']) {
        const env = environment();
        const createPreview = exposeFunction(env, name, 'createLocalPreviewUrl');
        const file = {name: hostileText + '.png', type: 'image/png', size: 128, lastModified: 1};
        assert.match(createPreview(file), /^blob:https:\/\/factory\.example\//);
        const original = env.context.URL.createObjectURL;
        for (const rejected of ['javascript:alert(1)', 'https://factory.example/image.png', 'blob:https://attacker.example/id']) {
            env.context.URL.createObjectURL = () => rejected;
            assert.equal(createPreview(file), '');
        }
        env.context.URL.createObjectURL = original;
        let input, preview;
        if (name === 'free-create-runtime.js') {
            const form = mapped(env.document, '[data-free-form]', 'form');
            input = mapped(form, '[data-free-references]', 'input');
            preview = mapped(form, '[data-free-reference-preview]');
        } else if (name === 'product-suite-runtime.js') {
            input = mapped(env.document, '[data-reference-input]', 'input');
            preview = mapped(env.document, '[data-reference-preview]');
        } else {
            const root = mapped(env.document, '[data-video-create]');
            mapped(root, '[data-video-form]', 'form');
            input = mapped(root, '[data-video-images]', 'input');
            preview = mapped(root, '[data-video-previews]');
        }
        run(env, name);
        input.files = [file]; input.emit('change');
        assert.equal(preview.children.length, 1, name + ': file picker creates preview');
        const card = preview.children[0];
        assert.match(card.children[0].src, /^blob:https:\/\/factory\.example\//);
        if (name === 'video-create.js') assertLiteral(card.children[1], file.name);
        const remove = card.children[card.children.length - 1];
        const displayed = card.children[0].src;
        remove.emit('click');
        assert.equal(preview.children.length, 0, name + ': remove updates visible preview');
        assert.equal(input.files.length, 0, name + ': remove updates submitted files');
        assert.ok(env.revoked.includes(displayed), name + ': remove revokes preview URL');
    }
    console.log('DOM URL and active asset-consumer security regressions passed.');
}
main().catch(error => { console.error(error); process.exitCode = 1; });
