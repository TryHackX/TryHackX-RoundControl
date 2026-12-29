import { t, $, esc, escAttr, icon } from './core.js';
import { ENDPOINT, getJSON, postFields } from './session.js';
import { toast, busy } from './flash.js';
import { openModal, formMsg, markRowFocus, restoreRowFocus } from './modal.js';
import { askConfirm } from './confirm.js';
import { bannedAs, onBans, readBans, askUnban } from './bans.js';

var SPIN = '<i class="ri-loader-4-line spin" aria-hidden="true"></i>';
var MAX_ROWS = 100;
var SOURCES = [
    { key: 'ssh', label: t('scan.source.ssh') }, { key: 'dovecot', label: t('scan.source.dovecot') },
    { key: 'postfix', label: t('scan.source.postfix') }, { key: 'portal', label: t('scan.source.portal') },
    { key: 'db', label: t('scan.source.db') }
];
var SERVICES = {
    ssh: t('scan.svc.ssh'), dovecot: t('scan.svc.dovecot'), postfix: t('scan.svc.postfix'),
    portal: t('scan.svc.portal'), registration: t('scan.svc.registration')
};
var USUAL_TIME = '86400';

var scan = null;
var waiting = {};
var picked = {};

function localDate(d) {
    var two = function (n) { return (n < 10 ? '0' : '') + n; };
    return d.getFullYear() + '-' + two(d.getMonth() + 1) + '-' + two(d.getDate());
}

export function openScanner() {
    var from = $('scan_from'), to = $('scan_to');
    if (!from.value) { var d = new Date(); d.setDate(d.getDate() - 60); from.value = localDate(d); }
    if (!to.value) to.value = localDate(new Date());
    readBans();
    drawResults();
    openModal('scannerModal', 'scan_run');
}

export function runScan() {
    if (scan && scan.running) return;
    var from = $('scan_from'), to = $('scan_to');
    if (from.value && to.value && from.value > to.value) { var x = from.value; from.value = to.value; to.value = x; }
    scan = { running: true, stopped: false, done: 0, found: {}, failed: {}, from: from.value, to: to.value, logFrom: '', ctl: null };
    busy($('scan_run'), true, t('scan.busy'));
    $('scan_stop').hidden = false;
    $('scan_status').hidden = false;
    $('scan_status_label').innerHTML = '';
    formMsg($('scannerModal'), '');
    drawResults();
    step(scan, 0);
}

export function stopScan() {
    if (!scan || !scan.running) return;
    scan.stopped = true;
    finish(scan, Object.keys(scan.failed).length + scan.done);
    if (scan.ctl) scan.ctl.abort();
}

function drawSteps(run, active) {
    $('scan_steps').innerHTML = SOURCES.map(function (s, i) {
        var kind = run.failed[s.key] ? ['fail', icon('ri-close-line')] : i < active ? ['done', icon('ri-check-line')]
            : i === active && run.running ? ['active', SPIN] : ['pending', icon('ri-time-line')];
        return '<span class="scan-step ' + kind[0] + '">' + kind[1] + ' ' + esc(s.label) + '</span>';
    }).join('');
    $('scan_progress_fill').style.width = Math.round(Math.min(active, SOURCES.length) / SOURCES.length * 100) + '%';
}

function step(run, i) {
    if (i >= SOURCES.length) { finish(run, SOURCES.length); return; }
    var src = SOURCES[i];
    var over = function () { return run !== scan || !run.running; };
    $('scan_step_label').innerHTML = SPIN + ' ' + t('scan.scanning', { source: esc(src.label), current: i + 1, total: SOURCES.length });
    drawSteps(run, i);
    run.ctl = new AbortController();
    var url = ENDPOINT + '?ajax_scan=1&source=' + src.key + '&from=' + encodeURIComponent(run.from) + '&to=' + encodeURIComponent(run.to);
    getJSON(url, 130000, run.ctl).then(function (d) {
        if (over()) return;
        if (d.auth) { stopScan(); return; }
        if (d.from && d.to) { run.from = d.from; run.to = d.to; }
        if (d.log_from) run.logFrom = d.log_from;
        if (d.error) run.failed[src.key] = d.error;
        (d.pairs || []).forEach(function (p) {
            var a = run.found[p.ip] = run.found[p.ip] || { total: 0, services: {}, own: false };
            a.total += p.c;
            a.services[p.svc] = (a.services[p.svc] || 0) + p.c;
            a.own = a.own || !!p.own;
        });
    }, function () {
        if (!over()) run.failed[src.key] = t('scan.no_answer');
    }).then(function () {
        if (over()) return;
        if (!run.failed[src.key]) run.done++;
        drawResults();
        step(run, i + 1);
    });
}

function failedList(run) { return SOURCES.filter(function (s) { return run.failed[s.key]; }); }

function finish(run, checked) {
    var failed = failedList(run), names = failed.map(function (s) { return s.label; }).join(', ');
    var all = run.logFrom > run.to ? t('scan.done_nothing', { from: run.logFrom })
        : run.logFrom > run.from ? t('scan.done_part', { from: run.logFrom, to: run.to }) : t('scan.done_all', { from: run.from, to: run.to });
    var text = run.stopped ? t('scan.stopped', { n: run.done, m: SOURCES.length })
        : failed.length ? t('scan.done_errors', { names: names }) : all;
    run.running = false;
    busy($('scan_run'), false);
    $('scan_stop').hidden = true;
    $('scan_step_label').innerHTML = '';
    $('scan_status_label').innerHTML = icon(run.stopped || failed.length ? 'ri-error-warning-line' : 'ri-checkbox-circle-line') + ' ' + esc(text);
    drawSteps(run, checked);
    if (failed.length) formMsg($('scannerModal'), failed.map(function (s) { return s.label + ': ' + run.failed[s.key]; }).join(' '));
    drawResults();
    if ($('scannerModal').hidden && !run.stopped) toast(failed.length ? 'err' : 'ok', t('scan.finished', { n: rowsOf(run).length }) + (failed.length ? ' ' + text : ''));
}

function threshold() { return Math.max(1, parseInt($('scan_min').value, 10) || 1); }

function rowsOf(run) {
    var min = threshold();
    return Object.keys(run.found).map(function (ip) { return Object.assign({ ip: ip }, run.found[ip]); })
        .filter(function (r) { return r.total >= min; })
        .sort(function (a, b) { return b.total - a.total; });
}

function times() {
    return Array.from($('mb_duration').options, function (o) { return [o.value, esc(o.textContent)]; }).concat([['perma', t('scan.dur.perma')]]);
}

function actionCell(r) {
    var labels = bannedAs(r.ip);
    if (waiting[r.ip]) return '<span class="scan-already">' + SPIN + ' ' + t('btn.running') + '</span>';
    if (labels) {
        return '<div class="scan-ban-controls"><span class="scan-already" title="' + escAttr(t('scan.already_title')) + '">' + icon('ri-shield-check-line') +
            ' ' + t('scan.already', { label: esc(labels) }) + '</span><button type="button" class="btn-action btn-manage" data-scan-unban="' + escAttr(r.ip) + '">' +
            icon('ri-lock-unlock-line') + ' ' + t('scan.unban') + '</button></div>';
    }
    if (r.own) return '<span class="scan-own">' + icon('ri-user-star-line') + ' ' + t('scan.own') + '</span>';
    var pick = picked[r.ip] || USUAL_TIME;
    return '<div class="scan-ban-controls"><select class="scan-ban-sel" data-ip="' + escAttr(r.ip) + '" aria-label="' + escAttr(t('scan.ban_kind', { ip: r.ip })) + '">' +
        times().map(function (o) { return '<option value="' + o[0] + '"' + (o[0] === pick ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') +
        '</select><button type="button" class="btn-action btn-danger-action" data-scan-ban="' + escAttr(r.ip) + '">' + icon('ri-forbid-line') + ' ' + t('scan.ban') + '</button></div>';
}

function resultsTable(rows) {
    var head = [t('scan.col.ip'), t('scan.col.failed'), t('scan.col.services'), t('scan.col.block')];
    return '<div class="table-responsive"><table><thead><tr>' + head.map(function (h) { return '<th scope="col">' + h + '</th>'; }).join('') + '</tr></thead><tbody>' +
        rows.slice(0, MAX_ROWS).map(function (r) {
            var svc = Object.keys(r.services).map(function (s) { return (SERVICES[s] || s) + ': ' + r.services[s]; }).join(', ');
            return '<tr data-ip="' + escAttr(r.ip) + '"><td class="scan-ip"><strong>' + esc(r.ip) + '</strong></td><td>' + r.total + '</td>' +
                '<td class="scan-svc">' + esc(svc) + '</td><td>' + actionCell(r) + '</td></tr>';
        }).join('') + '</tbody></table></div>' +
        (rows.length > MAX_ROWS ? '<div class="help-text">' + t('scan.shown', { shown: MAX_ROWS, n: rows.length }) + '</div>' : '');
}

function emptyText(run) {
    if (run.running) return t('scan.no_results_yet');
    return run.stopped || failedList(run).length || run.logFrom > run.from ? t('scan.none_partial') : t('scan.none');
}

export function drawResults() {
    if (!scan) return;
    var box = $('scan_results'), rows = rowsOf(scan), mark = markRowFocus(box, 'data-ip');
    $('scan_status_count').textContent = t('scan.count', { n: rows.length });
    box.innerHTML = rows.length ? resultsTable(rows) : '<p class="empty-state-text">' + emptyText(scan) + '</p>';
    restoreRowFocus(box, mark, 'data-ip', $('scan_run'));
}

export function pickTime(sel) { picked[sel.dataset.ip] = sel.value; }

function listed(ip) {
    return function (d) {
        if ((d.refresh || []).indexOf('bans') === -1) return;
        waiting[ip] = true;
        drawResults();
    };
}

export function scanBan(btn) {
    var ip = btn.dataset.scanBan, sel = btn.parentNode.querySelector('.scan-ban-sel'), mode = sel.value;
    askConfirm({
        title: t('ban.title'), danger: true, okLabel: t('ban.ok'), busyLabel: t('ban.busy'), after: listed(ip),
        msg: mode === 'perma' ? t('scan.ban_msg_perma', { ip: ip }) : t('scan.ban_msg', { ip: ip, label: sel.options[sel.selectedIndex].text }),
        run: function () { return postFields({ scan_ban: 1, ip: ip, mode: mode }); }
    });
}

export function scanUnban(btn) {
    var ip = btn.dataset.scanUnban;
    askUnban(ip, t('unban.msg_label', { ip: ip, label: bannedAs(ip) }), listed(ip));
}

onBans(function () { waiting = {}; drawResults(); });
