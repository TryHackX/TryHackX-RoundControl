import { t, $, session } from './core.js';
import { ENDPOINT, getJSON, postRead } from './session.js';
import { toast } from './flash.js';

export var OLD_MS = 60000;
export var state = {};

var parts = {};
var tables = {};
var seq = {};
var holds = {};
var current = '';

/** @param {{tab?: string, load: function(object): Promise, enter?: function(): void, at?: number}} part */
export function register(name, part) { parts[name] = Object.assign({ at: Date.now() }, part); }

export function loaded(name, ok) { parts[name].at = ok ? Date.now() : 0; }

export function currentTab() { return current; }

export function load(name, opts) {
    loaded(name, true);
    return parts[name].load(opts || {});
}

export function enterTab(id) {
    current = id;
    if (session.expired) return;
    Object.keys(parts).forEach(function (name) {
        var p = parts[name];
        if (p.tab !== id) return;
        if (Date.now() - p.at > OLD_MS) load(name, { paging: true });
        else if (p.enter) p.enter();
    });
}

export function refreshAfter(d, extra) {
    var names = (d.refresh || []).slice();
    if ((d.ok || d.done || d.msg) && names.indexOf('audit') === -1) names.push('audit');
    names.forEach(function (name) {
        var p = parts[name];
        if (!p) return;
        if (p.changed) p.changed();
        if (!p.tab || p.tab === current) load(name, { paging: true, quiet: !!d.unknown, flash: extra && extra.flash });
        else loaded(name, false);
    });
    if (d.unknown) setTimeout(function () { enterTab(current); }, 5000);
}

export function navSel(nav) { return 'th.sortable[data-nav="' + nav + '"]'; }

export function holdLayout(nav, keepHeight) {
    var wrap = document.querySelector('.table-responsive[data-list="' + nav + '"]');
    if (!wrap) return function () {};
    var h = wrap.offsetHeight;
    var ths = wrap.querySelectorAll('thead th');
    var widths = Array.prototype.map.call(ths, function (th) { return th.offsetWidth; });
    if (h) wrap.style.minHeight = h + 'px';
    clearTimeout(holds[nav]);
    holds[nav] = setTimeout(function () { wrap.classList.add('is-loading'); wrap.setAttribute('aria-busy', 'true'); }, 160);
    return function (late) {
        if (late) return;
        clearTimeout(holds[nav]);
        wrap.classList.remove('is-loading');
        wrap.removeAttribute('aria-busy');
        Array.prototype.forEach.call(ths, function (th, i) {
            var w = Math.max(widths[i] || 0, parseFloat(th.style.minWidth) || 0);
            if (w && th.offsetWidth < w) th.style.minWidth = w + 'px';
        });
        if (!keepHeight) wrap.style.minHeight = '';
    };
}

export function releaseWidths() {
    document.querySelectorAll('.table-responsive thead th').forEach(function (th) { th.style.minWidth = ''; });
}

/** @param {{tab: string, param: string, tbody?: string, pag?: string, total?: string, label: string, fields?: function(): object, rendered?: function(object): void, headers?: function(): void}} def */
export function tableList(nav, def) {
    tables[nav] = Object.assign({ tbody: nav + '-tbody', pag: nav + '-pagination', total: nav + '-total-text' }, def);
    state[nav] = Object.assign({ page: 1, per: 20, sort: [], search: '' }, state[nav]);
    register(nav, { tab: def.tab, enter: def.enter, changed: def.changed, load: function (o) { return loadTable(nav, o); } });
}

function sortFields(nav) {
    return { sort: state[nav].sort.map(function (s) { return s.field + ':' + s.dir; }).join(','), search: state[nav].search };
}

function loadTable(nav, opts) {
    var my = seq[nav] = (seq[nav] || 0) + 1;
    var def = tables[nav], st = state[nav], fields = listFields(nav);
    fields[def.param] = 1;
    var release = holdLayout(nav, !!opts.paging);
    var failed = function (text) {
        loaded(nav, false);
        if (!opts.quiet) toast('err', text);
    };
    return postRead(fields).then(function (d) {
        if (my !== seq[nav]) return;
        if (d.auth) { loaded(nav, false); return; }
        if (typeof d.html !== 'string') { failed(d.error || t('list.load_failed')); return; }
        putRows($(def.tbody), d.html);
        $(def.pag).innerHTML = d.pagination;
        var tot = $(def.total);
        if (tot) tot.innerHTML = def.label + ' <b>' + (d.total | 0) + '</b>';
        if (d.page) st.page = d.page;
        renderSortHeaders(nav);
        if (def.rendered) def.rendered(opts);
        if (opts.announce) announce([$(def.total), $(def.pag).querySelector('.pagination-info')]);
        if (opts.focusPage) {
            var act = $(def.pag).querySelector('.pagination-btn.active');
            if (act) act.focus({ preventScroll: true });
        }
    }).catch(function () {
        if (my === seq[nav]) failed(t('list.load_offline'));
    }).then(function () { release(my !== seq[nav]); });
}

function putRows(tb, html) {
    var ae = document.activeElement, keep = null;
    if (tb.contains(ae)) {
        var tr = ae.closest('tr');
        keep = { idx: Array.prototype.indexOf.call(tb.children, tr), id: tr && tr.dataset.id, action: ae.dataset.action };
    }
    tb.innerHTML = html;
    if (!keep) return;
    var row = (keep.id && tb.querySelector('tr[data-id="' + keep.id + '"]')) || tb.children[Math.min(keep.idx, tb.children.length - 1)];
    var target = row && ((keep.action && row.querySelector('[data-action="' + keep.action + '"]')) || row.querySelector('button'));
    if (target) target.focus({ preventScroll: true });
}

export function announce(bits) {
    var box = $('list-status');
    if (!box) return;
    var text = bits.map(function (b) { return String(b && b.textContent !== undefined ? b.textContent : b || '').replace(/\s+/g, ' ').trim(); })
        .filter(Boolean).join('. ');
    box.textContent = '';
    setTimeout(function () { box.textContent = text; }, 60);
}

export function noteRow(tb, cls, text) {
    var row = tb.querySelector('tr.' + cls);
    if (!text) { if (row) row.remove(); return; }
    if (!row) {
        row = document.createElement('tr');
        row.className = 'empty-row ' + cls;
        row.innerHTML = '<td class="empty-state-text" colspan="' + tb.parentNode.querySelectorAll('thead th').length + '"></td>';
        tb.insertBefore(row, tb.firstChild);
    }
    row.firstChild.textContent = text;
}

export function flashRow(tbodyId, sel) {
    var tr = $(tbodyId) && $(tbodyId).querySelector(sel);
    if (!tr) return;
    tr.classList.remove('row-flash');
    void tr.offsetWidth;
    tr.classList.add('row-flash');
}

export function setStat(name, v) {
    document.querySelectorAll('[data-stat="' + name + '"]').forEach(function (el) {
        if (v === undefined || v === null || String(v) === el.textContent) return;
        el.textContent = v;
        if (el.classList.contains('tab-badge')) el.hidden = !v;
        el.classList.remove('is-changed');
        void el.offsetWidth;
        el.classList.add('is-changed');
    });
}

export function loadStats() {
    return getJSON(ENDPOINT + '?ajax_stats=1').then(function (d) {
        if (d.ok) Object.keys(d).forEach(function (k) { if (k !== 'ok') setStat(k, d[k]); });
    }).catch(function () {});
}

export function indHtml(dir, n) {
    return '<i class="' + (dir === 'ASC' ? 'ri-arrow-up-line' : 'ri-arrow-down-line') + ' contrast-color"></i>' +
        (n ? '<span class="sort-n">' + n + '</span>' : '');
}

var PLACEHOLDER = '<i class="ri-arrow-up-down-line sort-placeholder"></i>';

export function setInd(th, html, ariaDir) {
    var ind = th.querySelector('.sort-ind');
    if (ind) ind.innerHTML = html || PLACEHOLDER;
    if (ariaDir) th.setAttribute('aria-sort', ariaDir === 'ASC' ? 'ascending' : 'descending');
    else th.removeAttribute('aria-sort');
}

export function renderSortHeaders(nav) {
    document.querySelectorAll(navSel(nav)).forEach(function (th) { setInd(th, null, null); });
    if (tables[nav].headers) { tables[nav].headers(); return; }
    var many = state[nav].sort.length > 1;
    state[nav].sort.forEach(function (s, i) {
        var th = document.querySelector(navSel(nav) + '[data-col="' + s.field + '"]');
        if (th) setInd(th, indHtml(s.dir, many ? i + 1 : 0), i === 0 ? s.dir : null);
    });
}

function turned(dir) { return dir === 'ASC' ? 'DESC' : 'ASC'; }

export function changeSort(nav, field, multi) {
    if (tables[nav].sort) { tables[nav].sort(field, multi); return; }
    var st = state[nav];
    var idx = st.sort.findIndex(function (s) { return s.field === field; });
    if (multi) {
        if (idx !== -1) st.sort[idx].dir = turned(st.sort[idx].dir);
        else st.sort.push({ field: field, dir: 'ASC' });
    } else {
        st.sort = [{ field: field, dir: idx === 0 ? turned(st.sort[0].dir) : 'ASC' }];
    }
    renderSortHeaders(nav);
    load(nav, { paging: true, announce: true });
}

export function listFields(nav) {
    var fields = { page: state[nav].page, per: state[nav].per };
    var more = tables[nav].fields ? tables[nav].fields() : sortFields(nav);
    Object.keys(more).forEach(function (k) { if (more[k]) fields[k] = more[k]; });
    return fields;
}

register('stats', { load: loadStats });
tableList('reg', { tab: 'logs', param: 'ajax_fetch_reg_logs', tbody: 'reg-logs-tbody', pag: 'reg-logs-pagination', label: t('list.total.entries') });
tableList('admin', { tab: 'logs', param: 'ajax_fetch_admin_logs', tbody: 'admin-logs-tbody', pag: 'admin-logs-pagination', label: t('list.total.entries') });
tableList('history', { tab: 'bans', param: 'ajax_fetch_history_logs', tbody: 'history-logs-tbody', pag: 'history-logs-pagination', label: t('list.total.entries') });
tableList('audit', { tab: 'logs', param: 'ajax_fetch_audit_logs', tbody: 'audit-logs-tbody', pag: 'audit-logs-pagination', label: t('list.total.entries') });
