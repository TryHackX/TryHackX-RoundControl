import { LANG, t, $ } from './core.js';
import { state, tableList, load, navSel, setInd, indHtml, renderSortHeaders, noteRow, flashRow } from './lists.js';
import { parseUsersSearch, matchFilters, toggleAddress } from './users-search.js';
import { usageOf, usageRunning, forgetUsage, renderUsage, loadUsage } from './usage.js';
import { showTab } from './tabs.js';
import { syncAdvClear } from './search.js';

state.users = { crit: [{ kind: 'srv', key: 'id', dir: 'DESC' }], filters: [] };

function serverSort() {
    return state.users.crit.filter(function (c) { return c.kind === 'srv'; })
        .map(function (c) { return c.key + ':' + c.dir; }).join(',');
}

function searchFields() {
    var parsed = parseUsersSearch($('user-search-input').value.trim());
    state.users.filters = parsed.filters;
    return { sort: serverSort(), search: parsed.server };
}

function usersShown(opts) {
    renderUsage();
    arrangeRows();
    loadUsage(arrangeRows);
    if (opts.flash) flashRow('users-tbody', '[data-id="' + opts.flash + '"]');
}

function arrangeRows() {
    sortRows();
    filterRows();
}

function userRows() { return Array.prototype.slice.call(document.querySelectorAll('#users-tbody tr:not(.empty-row)')); }

function quotaOf(tr) {
    var b = tr.querySelector('[data-action="quota"]');
    return b ? parseInt(b.dataset.quota, 10) : null;
}

function filterRows() {
    var filters = state.users.filters, rows = userRows(), shown = 0, unknown = 0;
    rows.forEach(function (tr) {
        var r = matchFilters(filters, quotaOf(tr), usageOf(tr.dataset.id));
        tr.classList.toggle('row-filtered', !r.match);
        if (r.match) shown++;
        if (r.unknown) unknown++;
    });
    pageFilterNote(filters.length ? shown : -1, rows.length, unknown);
}

function pageFilterNote(shown, all, unknown) {
    var note = $('users-page-filter');
    var text = shown < 0 || !all ? '' : t('users.page_filter', { n: shown, m: all });
    if (text && unknown) text += ' ' + (usageRunning() ? t('users.usage_loading') : t('users.usage_unknown', { n: unknown }));
    note.hidden = !text;
    note.textContent = text;
    noteRow($('users-tbody'), 'page-filter-empty', text && !shown ? t('users.page_filter_none') : '');
}

function critTh(c) {
    if (c.kind === 'ico' && c.key === 'msgs') return null;
    return document.querySelector(navSel('users') + '[data-col="' + (c.kind === 'ico' ? 'usage' : c.key) + '"]');
}

function sortMarks() {
    var crit = state.users.crit, multi = crit.length > 1;
    crit.forEach(function (c, i) {
        var th = critTh(c);
        if (th) setInd(th, indHtml(c.dir, multi ? i + 1 : 0), i === 0 ? c.dir : null);
    });
    document.querySelectorAll('.qsort-ico[data-qsort]').forEach(function (ico) {
        var idx = crit.findIndex(function (c) { return c.kind === 'ico' && c.key === ico.dataset.qsort; });
        var s = idx > -1 ? crit[idx] : null;
        ico.classList.toggle('on', !!s);
        ico.setAttribute('aria-pressed', s ? 'true' : 'false');
        var n = ico.querySelector('.qsort-n');
        if (n) n.innerHTML = s ? indHtml(s.dir, multi ? idx + 1 : 0) : '';
    });
}

export function sortUsers(kind, key, multi) {
    var before = serverSort();
    var crit = state.users.crit;
    var first = kind === 'ico' ? 'DESC' : 'ASC';
    var i = crit.findIndex(function (c) { return c.kind === kind && c.key === key; });
    var flip = function (c) { c.dir = c.dir === 'ASC' ? 'DESC' : 'ASC'; };
    if (multi) {
        if (i !== -1) flip(crit[i]); else crit.push({ kind: kind, key: key, dir: first });
    } else if (i === 0 && crit.length === 1) {
        flip(crit[0]);
    } else {
        state.users.crit = [{ kind: kind, key: key, dir: first }];
    }
    renderSortHeaders('users');
    if (serverSort() !== before) load('users', { paging: true, announce: true });
    else sortRows();
}

function critVal(tr, c) {
    if (c.kind === 'ico') {
        var q = usageOf(tr.dataset.id);
        return q ? (c.key === 'msgs' ? q.msgs || 0 : q.used_kb) : null;
    }
    if (c.key === 'quota') return quotaOf(tr);
    var at = { id: 0, email: 1, created: 2, last_login: 3, reg_ip: 4 }[c.key];
    var v = tr.children[at] ? tr.children[at].textContent.trim() : '';
    if (v === '—' || v === '') return null;
    return c.key === 'id' ? parseInt(v, 10) : c.key === 'email' ? v.toLowerCase() : v;
}

function sortRows() {
    var crit = state.users.crit;
    if (!crit.some(function (c) { return c.kind === 'ico'; })) return;
    var rows = userRows();
    rows.sort(function (a, b) {
        for (var i = 0; i < crit.length; i++) {
            var av = critVal(a, crit[i]), bv = critVal(b, crit[i]);
            if (av === null && bv === null) continue;
            if (av === null) return 1;
            if (bv === null) return -1;
            var cmp = (typeof av === 'number' && typeof bv === 'number') ? av - bv
                : String(av).localeCompare(String(bv), LANG, { numeric: true });
            if (cmp !== 0) return cmp * (crit[i].dir === 'ASC' ? 1 : -1);
        }
        return 0;
    });
    rows.forEach(function (r) { r.parentNode.appendChild(r); });
}

export function searchUsers(text, add) {
    var input = $('user-search-input');
    input.value = add ? toggleAddress(input.value, text) : text;
    syncAdvClear(input);
    state.users.page = 1;
    load('users', { announce: true });
    showTab('users');
}

tableList('users', {
    tab: 'users', param: 'ajax_fetch_users', total: 'total-results-text', label: t('list.total.users'),
    fields: searchFields, rendered: usersShown, headers: sortMarks,
    sort: function (field, multi) { if (field === 'usage') sortUsers('ico', 'size', multi); else sortUsers('srv', field, multi); },
    enter: function () { loadUsage(arrangeRows); }, changed: forgetUsage
});
