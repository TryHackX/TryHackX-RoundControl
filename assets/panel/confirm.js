import { t, $, esc, icon } from './core.js';
import { report, busy } from './flash.js';
import { openModal, closeModal, topModal, saving, formMsg } from './modal.js';
import { answerWith } from './session.js';
import { refreshAfter } from './lists.js';

var action = null;

export function askConfirm(o) {
    $('confirm_title').innerHTML = icon(o.danger ? 'ri-alarm-warning-line' : 'ri-error-warning-line') + ' ' + esc(o.title);
    $('confirm_msg').textContent = o.msg;
    var ok = $('confirm_ok');
    ok.className = 'btn' + (o.danger ? ' btn-danger' : '');
    ok.innerHTML = icon('ri-check-line') + ' ' + esc(o.okLabel || t('confirm.ok'));
    formMsg($('confirmModal'), '');
    action = o;
    if (!openModal('confirmModal', o.danger ? 'confirm_cancel' : 'confirm_ok', o.no) && o.no) o.no();
}

export function runConfirm() {
    var o = action, modal = $('confirmModal'), ok = $('confirm_ok');
    if (!o || modal.dataset.saving) return;
    if (o.yes) { o.yes(); closeModal('confirmModal', true); return; }
    busy(ok, true, o.busyLabel || t('btn.running'));
    saving(modal, true);
    formMsg(modal, '');
    Promise.resolve(o.run()).then(function (d) {
        busy(ok, false);
        saving(modal, false);
        if (!d || d.auth || d.cancelled) return;
        if (d.ok || d.done || d.msg) {
            action = null;
            closeModal('confirmModal', true);
            var under = topModal();
            if (under) formMsg(under, d.error || d.msg, d.error ? 'err' : 'ok');
            else report(d, o.form);
            if (o.after) o.after(d);
        } else {
            formMsg(modal, d.error || t('op.failed'));
        }
        refreshAfter(d);
    });
}

function askFirst(d, again) {
    return new Promise(function (resolve, reject) {
        var asked = d.data || {}, sent = false;
        askConfirm({
            title: asked.confirm_title || t('confirm.title'), msg: asked.confirm_text || '', okLabel: asked.confirm_ok, danger: true,
            yes: function () { sent = true; again({ confirmed: '1' }).then(resolve, reject); },
            no: function () { if (!sent) resolve({ ok: false, cancelled: true }); }
        });
    });
}

answerWith('confirm', askFirst);
