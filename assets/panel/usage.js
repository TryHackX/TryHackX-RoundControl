import { t, plural, $, esc, escAttr } from './core.js';
import { postRead } from './session.js';
import { OLD_MS, currentTab } from './lists.js';

var known = {};
var running = null;

function fmtKb(kb) {
    if (kb <= 0) return t('size.b', { n: 0 });
    if (kb < 1024) return t('size.kib', { n: kb });
    if (kb < 1048576) { var m = kb / 1024; return t('size.mib', { n: m >= 100 ? Math.round(m) : Math.round(m * 10) / 10 }); }
    var g = kb / 1048576;
    return t('size.gib', { n: g >= 100 ? Math.round(g) : Math.round(g * 100) / 100 });
}

/** @return {object|null|undefined} undefined: not known yet, null: the server has no data */
export function usageOf(id) { return known[id] ? known[id].data : undefined; }

export function usageRunning() { return !!running; }

export function forgetUsage() { Object.keys(known).forEach(function (id) { known[id].at = 0; }); }

function usageHtml(q) {
    if (!q) return '<span class="usage-na" title="' + escAttr(t('usage.no_data')) + '">—</span>';
    var used = fmtKb(q.used_kb), msgs = plural(q.msgs || 0, 'usage.msgs');
    if (!(q.limit_kb > 0)) {
        return '<div class="usage-wrap" title="' + escAttr(used + ' · ' + msgs) + '"><span class="usage-txt">' + esc(used + ' · ' + t('usage.no_limit')) + '</span></div>';
    }
    var cls = q.pct >= 90 ? 'crit' : q.pct >= 70 ? 'warn' : 'ok';
    return '<div class="usage-wrap" title="' + escAttr(used + ' / ' + fmtKb(q.limit_kb) + ' · ' + msgs) + '">' +
        '<div class="usage-bar"><div class="usage-fill ' + cls + '" style="width:' + q.pct + '%"></div></div>' +
        '<span class="usage-txt">' + esc(used) + ' · ' + q.pct + '%</span></div>';
}

export function renderUsage() {
    $('users-tbody').querySelectorAll('tr[data-id]').forEach(function (tr) {
        var cell = tr.querySelector('.usage-cell'), q = usageOf(tr.dataset.id);
        if (!cell || q === undefined) return;
        var html = usageHtml(q);
        if (cell.dataset.shown !== html) { cell.innerHTML = html; cell.dataset.shown = html; }
    });
}

export function loadUsage(done) {
    var now = Date.now();
    var ids = Array.prototype.map.call($('users-tbody').querySelectorAll('tr[data-id]'), function (tr) { return tr.dataset.id; })
        .filter(function (id) { return !known[id] || now - known[id].at > OLD_MS; });
    if (running) running.abort();
    running = null;
    if (!ids.length || currentTab() !== 'users') return;
    var my = running = new AbortController();
    var keep = function (find, at) { ids.forEach(function (id) { known[id] = { data: find(id), at: at }; }); };
    postRead({ ajax_quota_usage: 1, ids: ids.join(',') }, 120000, my).then(function (d) {
        if (my === running && d.usage) keep(function (id) { return d.usage[id] || null; }, Date.now());
        else if (my === running) throw new Error('no usage');
    }).catch(function () {
        if (my === running) keep(function (id) { return usageOf(id) || null; }, 0);
    }).then(function () {
        if (my !== running) return;
        running = null;
        renderUsage();
        done();
    });
}
