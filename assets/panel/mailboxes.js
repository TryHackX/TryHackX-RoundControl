import { t, $, esc } from './core.js';
import { ENDPOINT, getJSON, postRead, postFields } from './session.js';
import { toast } from './flash.js';
import { openModal, formMsg } from './modal.js';
import { askConfirm } from './confirm.js';
import { register, loaded, load, setStat, OLD_MS } from './lists.js';
import { act } from './actions.js';
import { resetPwdUi } from './accounts.js';

function filled(name, boxId, param) {
    return function (opts) {
        return getJSON(ENDPOINT + '?' + param + '=1', 60000).then(function (d) {
            if (typeof d.html !== 'string') { loaded(name, false); if (!d.auth && !opts.quiet) toast('err', d.error || t('list.load_failed')); return; }
            $(boxId).innerHTML = d.html;
            return d;
        }).catch(function () {
            loaded(name, false);
            if (!opts.quiet) toast('err', t('list.load_offline'));
        });
    };
}

var loadPendingRows = filled('pending', 'pending-rows', 'ajax_fetch_pending');
var approving = !$('pending-card').hidden;

function showPending(n) {
    $('pending-count').textContent = n;
    $('pending-count').hidden = !n;
    $('pending-card').hidden = !n && !approving;
    setStat('pending', n);
}

export function approvalMode(on) {
    approving = on;
    showPending($('pending-rows').querySelectorAll('.item-row').length);
}

export function decidePending(btn) {
    var email = btn.dataset.email, choice = btn.dataset.decision;
    var fields = { decide_pending: choice, pending_id: btn.dataset.id };
    if (choice === 'accept') { act(btn, fields); return; }
    askConfirm({
        title: t('pending.reject_title'), msg: t('pending.reject_msg', { email: email }), okLabel: t('pending.reject_ok'), danger: true,
        run: function () { return postFields(fields); }
    });
}

var loadDeletedRows = filled('deleted', 'deleted-rows', 'ajax_fetch_deleted');

export function startDeleted() {
    $('deleted-card').addEventListener('toggle', function () { if ($('deleted-card').open) load('deleted'); });
}

export function openRestore(btn) {
    $('rs_email').value = btn.dataset.email;
    $('rs_stamp').value = btn.dataset.stamp;
    ['rs_password', 'rs_password2', 'rs_admin_pass'].forEach(function (id) { $(id).value = ''; });
    formMsg($('restoreDialog'), '');
    resetPwdUi('rs');
    openModal('restoreDialog', 'rs_password');
}

var asked = 0;

export function showConnections(btn) {
    var my = ++asked, box = $('cn_rows');
    $('cn_who').textContent = $('cn_email').value = btn.dataset.email;
    $('cn_id').value = btn.dataset.id;
    box.innerHTML = '<p class="empty-state-text">' + esc(t('common.loading')) + '</p>';
    formMsg($('connectionsDialog'), '');
    openModal('connectionsDialog');
    postRead({ ajax_connections: 1, id: btn.dataset.id }).then(function (d) {
        if (my === asked && typeof d.html === 'string') box.innerHTML = d.html;
    }).catch(function () {
        if (my === asked) box.innerHTML = '<p class="empty-state-text">' + esc(t('net.offline')) + '</p>';
    });
}

register('pending', {
    tab: 'users',
    load: function (o) { return loadPendingRows(o).then(function (d) { if (d) showPending(d.count); }); },
    changed: function () { getJSON(ENDPOINT + '?ajax_stats=1').then(function (d) { if (d.ok) setStat('pending', d.pending); }).catch(function () {}); }
});
register('deleted', {
    tab: 'users', at: Date.now() - OLD_MS * 2,
    load: function (o) {
        if ($('deleted-card').open) return loadDeletedRows(o);
        loaded('deleted', false);
        return Promise.resolve();
    }
});
