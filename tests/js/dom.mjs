const VOID = new Set(['input', 'br', 'hr', 'img', 'meta', 'link']);
const ENTITIES = { amp: '&', lt: '<', gt: '>', quot: '"', '#39': "'", '#039': "'", nbsp: '\u00a0' };
const decode = (s) => s.replace(/&(#?\w+);/g, (m, n) => ENTITIES[n] ?? m);
const encode = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const camel = (s) => s.replace(/-([a-z])/g, (m, c) => c.toUpperCase());
const kebab = (s) => s.replace(/[A-Z]/g, (c) => '-' + c.toLowerCase());

function parseSelector(text) {
    const list = [];
    let steps = [], part = null, comb = ' ', i = 0;
    const flush = () => { if (part) { steps.push({ comb, part }); part = null; comb = ' '; } };
    const add = (fn) => { (part ??= []).push(fn); };
    while (i < text.length) {
        const rest = text.slice(i);
        let m;
        if ((m = rest.match(/^\s*,\s*/))) { flush(); list.push(steps); steps = []; }
        else if ((m = rest.match(/^\s*>\s*/))) { flush(); comb = '>'; }
        else if ((m = rest.match(/^\s+/))) { flush(); }
        else if ((m = rest.match(/^:scope/))) { add((el, scope) => el === scope); }
        else if ((m = rest.match(/^:not\(/))) {
            let depth = 1, j = m[0].length;
            while (depth) { if (rest[j] === '(') depth++; else if (rest[j] === ')') depth--; j++; }
            const inner = parseSelector(rest.slice(m[0].length, j - 1));
            add((el, scope) => !matches(el, inner, scope));
            m = [rest.slice(0, j)];
        }
        else if ((m = rest.match(/^:(checked|disabled)/))) { const k = m[1]; add((el) => !!el[k]); }
        else if ((m = rest.match(/^\[([\w-]+)(?:([~^$*]?=)(?:"([^"]*)"|'([^']*)'|([\w-]+)))?\]/))) {
            const [, name, op, a, b, c] = m;
            const want = a ?? b ?? c;
            add((el) => {
                const v = el.getAttribute(name);
                if (v === null || !op) return v !== null;
                return op === '=' ? v === want : op === '^=' ? v.startsWith(want) : op === '$=' ? v.endsWith(want) : v.includes(want);
            });
        }
        else if ((m = rest.match(/^#([\w-]+)/))) { const id = m[1]; add((el) => el.id === id); }
        else if ((m = rest.match(/^\.([\w-]+)/))) { const cls = m[1]; add((el) => el.classList.contains(cls)); }
        else if ((m = rest.match(/^\*/))) { add(() => true); }
        else if ((m = rest.match(/^[a-zA-Z][\w-]*/))) { const tag = m[0].toUpperCase(); add((el) => el.tagName === tag); }
        else throw new Error('selector: ' + text);
        i += m[0].length;
    }
    flush();
    list.push(steps);
    return list;
}

function matches(el, list, scope) {
    const at = (node, steps, k) => {
        if (!steps[k].part.every((fn) => fn(node, scope))) return false;
        if (k === 0) return true;
        if (steps[k].comb === '>') return node.parentNode instanceof Element && at(node.parentNode, steps, k - 1);
        for (let p = node.parentNode; p instanceof Element; p = p.parentNode) if (at(p, steps, k - 1)) return true;
        return false;
    };
    return list.some((steps) => at(el, steps, steps.length - 1));
}

class Node {
    parentNode = null;
    childNodes = [];
    get isConnected() { return !!this.document && (this === this.document || this.document.contains(this)); }
}

class Text extends Node {
    constructor(data) { super(); this.data = data; }
    get textContent() { return this.data; }
    get outerHTML() { return encode(this.data); }
}

class Element extends Node {
    #attrs = new Map();
    #on = {};
    style = {};
    #value;
    #checked;
    constructor(tag, document) {
        super();
        this.tagName = tag.toUpperCase();
        this.document = document;
        const el = this;
        this.dataset = new Proxy({}, {
            get: (o, k) => (typeof k === 'string' ? el.getAttribute('data-' + kebab(k)) ?? undefined : undefined),
            set: (o, k, v) => { el.setAttribute('data-' + kebab(k), v); return true; },
            has: (o, k) => el.hasAttribute('data-' + kebab(k)),
            deleteProperty: (o, k) => { el.removeAttribute('data-' + kebab(k)); return true; },
            ownKeys: () => [...el.#attrs.keys()].filter((k) => k.startsWith('data-')).map((k) => camel(k.slice(5))),
            getOwnPropertyDescriptor: () => ({ enumerable: true, configurable: true }),
        });
        this.classList = {
            get list() { return el.className.split(/\s+/).filter(Boolean); },
            contains(c) { return this.list.includes(c); },
            add(...cs) { el.className = [...new Set([...this.list, ...cs])].join(' '); },
            remove(...cs) { el.className = this.list.filter((c) => !cs.includes(c)).join(' '); },
            toggle(c, on = !this.contains(c)) { if (on) this.add(c); else this.remove(c); return on; },
        };
    }
    getAttribute(k) { return this.#attrs.has(k) ? this.#attrs.get(k) : null; }
    setAttribute(k, v) { this.#attrs.set(k, String(v)); }
    hasAttribute(k) { return this.#attrs.has(k); }
    removeAttribute(k) { this.#attrs.delete(k); }
    toggleAttribute(k, on = !this.hasAttribute(k)) { if (on) this.setAttribute(k, ''); else this.removeAttribute(k); return on; }
    get children() { return this.childNodes.filter((n) => n instanceof Element); }
    get firstChild() { return this.childNodes[0] ?? null; }
    get options() { return this.querySelectorAll('option'); }
    get selectedIndex() { const o = this.options; const i = o.findIndex((x) => x.selected); return i > -1 ? i : o.length ? 0 : -1; }
    set selectedIndex(i) { this.options.forEach((o, k) => { o.selected = k === i; }); }
    get text() { return this.textContent.trim(); }
    get value() {
        if (this.tagName === 'SELECT') return this.options[this.selectedIndex]?.value ?? '';
        if (this.tagName === 'OPTION') return this.getAttribute('value') ?? this.text;
        if (this.tagName === 'TEXTAREA') return this.#value ?? this.textContent;
        return this.#value ?? this.getAttribute('value') ?? '';
    }
    set value(v) {
        if (this.tagName === 'SELECT') { const i = this.options.findIndex((o) => o.value === String(v)); this.options.forEach((o, k) => { o.selected = k === i; }); }
        else if (this.tagName === 'OPTION') this.setAttribute('value', v);
        else this.#value = String(v);
    }
    get defaultValue() { return this.getAttribute('value') ?? ''; }
    set defaultValue(v) { this.setAttribute('value', v); }
    get checked() { return this.#checked ?? this.hasAttribute('checked'); }
    set checked(v) { this.#checked = !!v; }
    get textContent() { return this.childNodes.map((n) => n.textContent).join(''); }
    set textContent(v) { this.empty(); if (v !== '') this.appendChild(new Text(String(v))); }
    get innerText() { return this.textContent; }
    get innerHTML() { return this.childNodes.map((n) => n.outerHTML).join(''); }
    set innerHTML(html) {
        this.empty();
        const open = [this];
        for (const m of String(html).matchAll(/<!--[\s\S]*?-->|<(\/?)([a-zA-Z][\w-]*)((?:\s+[\w:-]+(?:="[^"]*"|='[^']*')?)*)\s*\/?>|([^<]+)/g)) {
            const top = open[open.length - 1];
            if (m[4] !== undefined) top.appendChild(new Text(decode(m[4])));
            else if (!m[2]) continue;
            else if (m[1]) { while (open.length > 1 && open.pop().tagName !== m[2].toUpperCase()); }
            else {
                const el = this.document.createElement(m[2]);
                for (const a of m[3].matchAll(/([\w:-]+)(?:="([^"]*)"|='([^']*)')?/g)) el.setAttribute(a[1], decode(a[2] ?? a[3] ?? ''));
                top.appendChild(el);
                if (!VOID.has(m[2].toLowerCase())) open.push(el);
            }
        }
    }
    get outerHTML() {
        const tag = this.tagName.toLowerCase();
        const attrs = [...this.#attrs].map(([k, v]) => ` ${k}="${encode(v).replace(/"/g, '&quot;')}"`).join('');
        return `<${tag}${attrs}>` + (VOID.has(tag) ? '' : this.innerHTML + `</${tag}>`);
    }
    empty() { this.childNodes.forEach((n) => { n.parentNode = null; }); this.childNodes = []; }
    appendChild(n) { return this.insertBefore(n, null); }
    append(...ns) { ns.forEach((n) => this.appendChild(n instanceof Node ? n : new Text(String(n)))); }
    insertBefore(n, ref) {
        if (n.parentNode) n.parentNode.removeChild(n);
        const i = ref ? this.childNodes.indexOf(ref) : this.childNodes.length;
        this.childNodes.splice(i, 0, n);
        n.parentNode = this;
        return n;
    }
    removeChild(n) { this.childNodes.splice(this.childNodes.indexOf(n), 1); n.parentNode = null; return n; }
    remove() { if (this.parentNode) this.parentNode.removeChild(this); }
    contains(n) { for (let p = n; p; p = p.parentNode) if (p === this) return true; return false; }
    matches(sel) { return matches(this, parseSelector(sel), this); }
    closest(sel) { const list = parseSelector(sel); for (let p = this; p instanceof Element; p = p.parentNode) if (matches(p, list, this)) return p; return null; }
    querySelectorAll(sel) {
        const list = parseSelector(sel), out = [];
        const walk = (n) => { for (const c of n.children) { if (matches(c, list, this)) out.push(c); walk(c); } };
        walk(this);
        return out;
    }
    querySelector(sel) { return this.querySelectorAll(sel)[0] ?? null; }
    get elements() {
        const list = this.querySelectorAll('input, select, textarea, button').filter((e) => e.name || e.id);
        list.namedItem = (n) => list.find((e) => e.name === n || e.id === n) ?? null;
        return list;
    }
    reset() {
        for (const e of this.elements) {
            if (e.type === 'hidden') continue;
            e.#value = undefined;
            e.#checked = undefined;
            if (e.tagName === 'SELECT') e.options.forEach((o) => { o.selected = o.hasAttribute('selected'); });
        }
    }
    get offsetParent() { for (let p = this; p instanceof Element; p = p.parentNode) if (p.hidden || p.classList.contains('row-filtered') || p.style.display === 'none') return null; return this.isConnected ? this.parentNode : null; }
    get offsetWidth() { return 100; }
    get offsetHeight() { return 40; }
    getBoundingClientRect() { return { top: 10, left: 0, right: 100, bottom: 50, width: 100, height: 40 }; }
    focus() { if (!this.disabled) this.document.activeElement = this; }
    blur() { this.document.activeElement = this.document.body; }
    select() {}
    scrollIntoView() {}
    addEventListener(type, fn) { (this.#on[type] ??= []).push(fn); }
    removeEventListener(type, fn) { this.#on[type] = (this.#on[type] ?? []).filter((x) => x !== fn); }
    dispatchEvent(e) {
        e.target ??= this;
        for (let p = this; p; p = e.bubbles ? p.parentNode : null) {
            for (const fn of [...(p.listeners(e.type) ?? [])]) fn.call(p, e);
        }
        return !e.defaultPrevented;
    }
    listeners(type) { return this.#on[type]; }
    click() { return this.dispatchEvent(new FakeEvent('click', { bubbles: true })); }
}

for (const k of ['id', 'type', 'name', 'title', 'placeholder', 'pattern', 'href', 'min', 'max', 'autocomplete']) {
    Object.defineProperty(Element.prototype, k, { get() { return this.getAttribute(k) ?? ''; }, set(v) { this.setAttribute(k, v); } });
}
Object.defineProperty(Element.prototype, 'className', { get() { return this.getAttribute('class') ?? ''; }, set(v) { this.setAttribute('class', v); } });
for (const k of ['hidden', 'disabled', 'required', 'readOnly', 'selected', 'open', 'inert', 'defaultSelected']) {
    const attr = k === 'defaultSelected' ? 'selected' : k.toLowerCase();
    Object.defineProperty(Element.prototype, k, { get() { return this.hasAttribute(attr); }, set(v) { this.toggleAttribute(attr, !!v); } });
}
Object.defineProperty(Element.prototype, 'tabIndex', { get() { return Number(this.getAttribute('tabindex') ?? -1); }, set(v) { this.setAttribute('tabindex', v); } });

export class FakeEvent {
    constructor(type, init = {}) { Object.assign(this, { bubbles: false, defaultPrevented: false }, init, { type }); }
    preventDefault() { this.defaultPrevented = true; }
    stopPropagation() { this.bubbles = false; }
}

export class FakeFormData {
    #list = [];
    constructor(form) {
        if (!form) return;
        for (const e of form.elements) {
            if (!e.name || e.disabled || e.tagName === 'BUTTON' || (e.type === 'checkbox' && !e.checked)) continue;
            this.#list.push([e.name, e.type === 'checkbox' ? e.getAttribute('value') ?? 'on' : e.value]);
        }
    }
    append(k, v) { this.#list.push([k, String(v)]); }
    set(k, v) { this.delete(k); this.append(k, v); }
    get(k) { return this.#list.find((x) => x[0] === k)?.[1] ?? null; }
    has(k) { return this.#list.some((x) => x[0] === k); }
    delete(k) { this.#list = this.#list.filter((x) => x[0] !== k); }
    forEach(fn) { this.#list.forEach(([k, v]) => fn(v, k)); }
    [Symbol.iterator]() { return this.#list[Symbol.iterator](); }
}

class Document extends Element {
    constructor(html) {
        super('#document', null);
        this.document = this;
        this.cookie = '';
        this.visibilityState = 'visible';
        this.documentElement = this.appendChild(this.createElement('html'));
        this.body = this.documentElement.appendChild(this.createElement('body'));
        this.body.innerHTML = html;
        this.activeElement = this.body;
    }
    createElement(tag) { return new Element(tag, this); }
    createTextNode(s) { return new Text(s); }
    getElementById(id) { return this.querySelectorAll('#' + id)[0] ?? null; }
}

const realTimeout = globalThis.setTimeout;
export const later = (ms = 0) => new Promise((r) => realTimeout(r, ms));

/** @param {{lang?: string, strings?: Record<string, string>, body?: Record<string, string>, reduced?: boolean}} opts */
export function page(html, opts = {}) {
    const document = new Document(html);
    document.documentElement.setAttribute('lang', opts.lang ?? 'pl');
    const data = document.createElement('script');
    data.id = 'i18n-data';
    data.textContent = JSON.stringify({ lang: opts.lang ?? 'pl', strings: opts.strings ?? {} });
    document.body.appendChild(data);
    Object.assign(document.body.dataset, { csrf: 'token-1' }, opts.body ?? {});
    const window = {
        document, innerHeight: 900, matchMedia: () => ({ matches: opts.reduced ?? true }), listeners: {},
        addEventListener(type, fn) { (this.listeners[type] ??= []).push(fn); },
    };
    const calls = [], timers = [];
    const server = {
        calls,
        answer: () => ({ ok: true }),
        last: () => calls[calls.length - 1],
    };
    const define = (k, v) => Object.defineProperty(globalThis, k, { value: v, configurable: true, writable: true });
    define('document', document);
    define('window', window);
    define('history', { replaceState(a, b, url) { this.url = url; } });
    define('location', { pathname: '/panel/index.php', hash: '', search: '', protocol: 'https:' });
    define('navigator', { onLine: true });
    define('Event', FakeEvent);
    define('FormData', FakeFormData);
    define('setTimeout', (fn, ms) => { timers.push(ms); return realTimeout(fn, ms).unref(); });
    define('fetch', async (url, init = {}) => {
        const fields = {};
        if (init.body) for (const [k, v] of init.body) fields[k] = v;
        const query = Object.fromEntries(new URLSearchParams(String(url).split('?')[1] ?? ''));
        const call = { url: String(url), method: init.method ?? 'GET', fields, query, signal: init.signal, headers: init.headers ?? {} };
        calls.push(call);
        const stop = init.signal && new Promise((resolve, reject) => init.signal.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError'))));
        const answer = Promise.resolve(server.answer(call, calls.length));
        const d = await (stop ? Promise.race([answer, stop]) : answer);
        const status = d.status ?? (d.auth || d.csrf ? 403 : 200);
        return { status, headers: { get: () => null }, json: async () => (d.text !== undefined ? JSON.parse(d.text) : structuredClone(d)) };
    });
    return { document, window, server, timers, $: (id) => document.getElementById(id) };
}
