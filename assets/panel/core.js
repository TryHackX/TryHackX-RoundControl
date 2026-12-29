var I18N = (function () {
    try { return JSON.parse(document.getElementById('i18n-data').textContent) || {}; } catch (e) { return {}; }
})();

export var LANG = I18N.lang || document.documentElement.lang || 'pl';

export function t(key, params) {
    var dict = I18N.strings || {};
    var s = Object.prototype.hasOwnProperty.call(dict, key) ? String(dict[key]) : key;
    if (params) {
        Object.keys(params).sort(function (a, b) { return b.length - a.length; }).forEach(function (k) {
            s = s.split(':' + k).join(String(params[k]));
        });
    }
    return s;
}

export function plural(n, base, params) {
    var form;
    try { form = new Intl.PluralRules(LANG).select(n); } catch (e) { form = n === 1 ? 'one' : 'many'; }
    if (form !== 'one' && form !== 'few') form = 'many';
    return t(base + '.' + form, Object.assign({ n: n }, params || {}));
}

export var $ = function (id) { return document.getElementById(id); };
export var body = document.body;
export var REDUCED = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
export var session = { expired: false };

export function esc(s) { var d = document.createElement('div'); d.textContent = (s == null ? '' : String(s)); return d.innerHTML; }

export function escAttr(s) { return esc(s).replace(/"/g, '&quot;'); }

export function icon(name) { return '<i class="' + name + '" aria-hidden="true"></i>'; }

export function addOption(sel, value, text, selected) {
    var o = document.createElement('option');
    o.value = value;
    o.textContent = text;
    if (selected) o.selected = true;
    sel.appendChild(o);
}
