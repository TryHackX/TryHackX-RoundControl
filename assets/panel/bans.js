import { LANG, t, $, addOption } from './core.js';
import { ENDPOINT, getJSON, postRead, postFields } from './session.js';
import { toast } from './flash.js';
import { openModal, closeModal, formMsg, markRowFocus, restoreRowFocus } from './modal.js';
import { askConfirm } from './confirm.js';
import { register, loaded, load, currentTab, holdLayout, navSel, setInd, indHtml, setStat, announce, noteRow } from './lists.js';
import { loadF2b, f2bState } from './jails.js';

var order = null;
var seq = 0;
var index = {};
var watchers = [];

export function bannedAs(ip) { return index[ip] || ''; }

export function onBans(fn) { watchers.push(fn); }

function banRows() { return Array.prototype.slice.call($('bans-tbody').querySelectorAll('tr:not(.empty-row)')); }

function banOf(tr) { return tr.querySelector('[data-action="manage-ban"]').dataset; }

export function readBans() {
    index = {};
    banRows().forEach(function (tr) {
        var b = banOf(tr), label = b.type === 'local' ? t('ban.local_label') : b.jail || 'fail2ban';
        index[b.ip] = index[b.ip] ? index[b.ip] + ', ' + label : label;
    });
}

function cellKey(tr, col) {
    var td = tr.children[col];
    if (!td) return '';
    if (td.dataset.sort !== undefined) { var n = parseFloat(td.dataset.sort); return isNaN(n) ? td.dataset.sort : n; }
    return td.textContent.trim().toLowerCase();
}

export function sortBans(col) {
    if (col !== undefined) order = { col: col, dir: order && order.col === col && order.dir === 'ASC' ? 'DESC' : 'ASC' };
    if (!order) return;
    document.querySelectorAll(navSel('bans')).forEach(function (th) {
        var on = parseInt(th.dataset.col, 10) === order.col;
        setInd(th, on ? indHtml(order.dir, 0) : null, on ? order.dir : null);
    });
    var mult = order.dir === 'ASC' ? 1 : -1;
    banRows().sort(function (a, b) {
        var ka = cellKey(a, order.col), kb = cellKey(b, order.col);
        if (typeof ka === 'number' && typeof kb === 'number') return (ka - kb) * mult;
        return String(ka).localeCompare(String(kb), LANG, { numeric: true }) * mult;
    }).forEach(function (r) { r.parentNode.appendChild(r); });
}

export function filterBans() {
    var phrases = $('ban-search-input').value.toLowerCase().split(';').map(function (s) { return s.trim(); }).filter(Boolean);
    var rows = banRows(), shown = 0;
    rows.forEach(function (tr) {
        var titles = Array.prototype.map.call(tr.querySelectorAll('td[title]'), function (td) { return td.title; }).join(' ');
        var hay = (tr.textContent + ' ' + titles).toLowerCase().replace(/\s+/g, ' ');
        var on = phrases.every(function (p) { return hay.indexOf(p) > -1; });
        tr.classList.toggle('row-filtered', !on);
        if (on) shown++;
    });
    var text = phrases.length && rows.length ? t('bans.filter', { n: shown, m: rows.length }) : '';
    $('bans-filter-note').textContent = text;
    $('bans-filter-note').hidden = !text;
    noteRow($('bans-tbody'), 'bans-filter-empty', text && !shown ? t('bans.filter_none') : '');
    return text;
}

function putBans(d) {
    var tb = $('bans-tbody'), mark = markRowFocus(tb, 'data-ip');
    var kept = d.warning ? banRows().filter(function (tr) { return banOf(tr).type !== 'local'; }) : [];
    tb.innerHTML = d.html;
    if (d.warning) {
        if (kept.length) tb.querySelectorAll('tr.empty-row').forEach(function (tr) { tr.remove(); });
        kept.forEach(function (tr) { tb.appendChild(tr); });
        if (!banRows().length) { tb.innerHTML = ''; noteRow(tb, 'bans-unknown', t('bans.unknown')); }
    } else if (typeof d.count === 'number') {
        setStat('banned_ips', d.count);
    }
    f2bState(!d.warning, d.jails);
    readBans();
    sortBans();
    filterBans();
    restoreRowFocus(tb, mark, 'data-ip', $('bans'));
}

function refreshBans(opts) {
    var my = ++seq;
    var release = holdLayout('bans', false);
    var failed = function (text) {
        loaded('bans', false);
        if (!opts.quiet) toast('err', text);
    };
    return getJSON(ENDPOINT + '?ajax_fetch_bans=1', 60000).then(function (d) {
        if (my !== seq) return;
        if (d.auth) { loaded('bans', false); return; }
        if (typeof d.html !== 'string') { failed(d.error || t('bans.load_failed')); return; }
        putBans(d);
        if (d.warning) failed(d.warning);
        if (opts.announce) announce([filterBans() || t('bans.total', { n: banRows().length })]);
    }).catch(function () {
        if (my === seq) failed(t('bans.load_offline'));
    }).then(function () {
        release(my !== seq);
        if (my === seq) watchers.forEach(function (fn) { fn(); });
    });
}

function resetBanForm() {
    $('banModal').querySelector('form').reset();
    $('custom_reason_group').hidden = true;
    $('ban_reason_input').value = $('ban_reason_select').options[0].value;
    formMsg($('banModal'), '');
}

var asked = 0;

function onlyOption(sel, text) { sel.innerHTML = ''; addOption(sel, '', text); }

export function showBanModal(id, email) {
    var my = ++asked, sel = $('ban_ip_select');
    var labels = { reg_ip: t('ban.ip.reg'), first_login_ip: t('ban.ip.first_login'), prev_login_ip: t('ban.ip.prev_login'), last_login_ip: t('ban.ip.last_login') };
    resetBanForm();
    $('ban_user_email').value = email;
    onlyOption(sel, t('ban.ip.loading'));
    postRead({ ajax_user_ips: 1, id: id }).then(function (d) {
        if (my !== asked) return;
        if (d.error || d.auth) { onlyOption(sel, t('ban.ip.error')); return; }
        var flags = d.flags || {}, added = {};
        onlyOption(sel, t('ban.ip.choose'));
        Object.keys(labels).forEach(function (k) {
            var ip = flags[k];
            if (ip && !added[ip]) { addOption(sel, ip, ip + ' (' + labels[k] + ')'); added[ip] = 1; }
        });
        if (sel.options.length === 1) onlyOption(sel, t('ban.ip.none'));
    }).catch(function () { if (my === asked) onlyOption(sel, t('ban.ip.error')); });
    openModal('banModal', 'ban_ip_select');
}

export function showDirectBanModal(ip) {
    asked++;
    resetBanForm();
    $('ban_user_email').value = t('ban.direct_email');
    $('ban_ip_select').innerHTML = '';
    addOption($('ban_ip_select'), ip, ip, true);
    openModal('banModal', 'ban_duration');
}

export function banReasonChanged() {
    var pick = $('ban_reason_select').value, own = pick === 'custom';
    $('custom_reason_group').hidden = !own;
    $('ban_reason_input').value = own ? $('ban_custom_reason').value : pick;
    return own;
}

var current = {};

export function moveTargetChanged() { $('mb_duration').hidden = $('mb_target_jail').value !== 'panel-tempban'; }

export function openManageBan(btn) {
    var b = btn.dataset, local = b.type === 'local';
    current = { ip: b.ip, jail: b.jail || '' };
    $('mb_ip').textContent = b.ip;
    $('mb_type').textContent = local ? t('ban.type.local') : t('ban.type.f2b', { jail: current.jail });
    $('mb_reason').textContent = btn.closest('tr').children[2].textContent.trim() || '—';
    $('mb_change_wrap').hidden = local || !$('mb_target_jail').options.length;
    moveTargetChanged();
    openModal('manageBanModal', $('mb_change_wrap').hidden ? 'mb_unban_btn' : 'mb_target_jail');
}

export function askUnban(ip, msg, after) {
    askConfirm({
        title: t('unban.title'), msg: msg, okLabel: t('unban.ok'), busyLabel: t('unban.busy'), after: after,
        run: function () { return postFields({ unban_ip: 1, ip: ip }); }
    });
}

export function manageUnban() {
    closeModal('manageBanModal');
    askUnban(current.ip, t('unban.msg', { ip: current.ip }));
}

export function manageMove() {
    var b = current, to = $('mb_target_jail').value, sel = $('mb_duration'), temp = !sel.hidden, duration = temp ? sel.value : '';
    closeModal('manageBanModal');
    askConfirm({
        title: t('move.title'), okLabel: t('move.ok'), busyLabel: t('move.busy'),
        msg: temp ? t('move.msg_temp', { ip: b.ip, from: b.jail, to: to, duration: sel.options[sel.selectedIndex].text })
            : t('move.msg', { ip: b.ip, from: b.jail, to: to }),
        run: function () { return postFields({ move_ban: 1, ip: b.ip, from_jail: b.jail, to_jail: to, duration: duration }); }
    });
}

register('bans', {
    tab: 'bans', load: refreshBans, at: $('bans').dataset.loaded === '0' ? 0 : Date.now(),
    changed: function () {
        if (currentTab() === 'bans') { load('history', { paging: true, quiet: true }); return; }
        loaded('history', false);
        loadF2b();
    }
});
