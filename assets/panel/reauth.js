import { t, $ } from './core.js';
import { busy } from './flash.js';
import { openModal, closeModal, saving, formMsg } from './modal.js';
import { answerWith } from './session.js';

var current = null;

function end(job, done, value) {
    if (current !== job) return;
    current = null;
    $('reauth_pass').value = '';
    closeModal('reauthModal', true);
    done(value);
}

function askPassword(d, again) {
    return new Promise(function (resolve, reject) {
        var job = { again: again, resolve: resolve, reject: reject };
        var cancel = function () { if (current === job) { current = null; $('reauth_pass').value = ''; resolve({ ok: false, cancelled: true }); } };
        current = job;
        $('reauth_why').textContent = (d.data && d.data.reauth_text) || t('reauth.why');
        $('reauth_pass').value = '';
        formMsg($('reauthModal'), d.error || '');
        if (!openModal('reauthModal', 'reauth_pass', cancel)) cancel();
    });
}

export function submitPassword() {
    var job = current, modal = $('reauthModal'), pass = $('reauth_pass'), btn = modal.querySelector('[type="submit"]');
    if (!job || modal.dataset.saving) return;
    if (!pass.value) { formMsg(modal, t('reauth.empty')); pass.focus(); return; }
    var free = function () { busy(btn, false); saving(modal, false); };
    busy(btn, true, t('checking'));
    saving(modal, true);
    formMsg(modal, '');
    job.again({ admin_confirm_password: pass.value }).then(function (d) {
        free();
        if (!d.reauth) { end(job, job.resolve, d); return; }
        pass.value = '';
        formMsg(modal, d.error || t('reauth.wrong'));
        pass.focus();
    }).catch(function (e) { free(); end(job, job.reject, e); });
}

answerWith('reauth', askPassword);
