import { t, $ } from './core.js';
import { postFields } from './session.js';
import { report, toast, busy } from './flash.js';
import { listFields, refreshAfter } from './lists.js';

function answered(d) {
    if (d.cancelled) return false;
    if (d.auth) { toast('err', t('session.expired')); return false; }
    return true;
}

export function act(btn, fields, after) {
    busy(btn, true, btn.dataset.busyLabel || t('btn.running'));
    return postFields(fields).then(function (d) {
        busy(btn, false);
        if (!answered(d)) return;
        report(d);
        refreshAfter(d);
        if (after) after(d);
    });
}

function save(blob, name) {
    var a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = name;
    a.click();
    setTimeout(function () { URL.revokeObjectURL(a.href); }, 60000);
}

export function exportLog(btn) {
    var fields = Object.assign(listFields(btn.dataset.nav), { log_export: btn.dataset.nav });
    busy(btn, true, t('btn.exporting'));
    postFields(fields).then(function (d) {
        busy(btn, false);
        if (!answered(d)) return;
        if (!d.blob) { toast('err', d.error || t('op.failed')); return; }
        save(d.blob, d.file);
        refreshAfter({ ok: true });
    });
}

export function copyText(btn, text) {
    navigator.clipboard.writeText(text).then(function () { return true; }, function () { return false; }).then(function (ok) {
        var label = btn.innerHTML;
        btn.textContent = ok ? t('btn.copied') : t('btn.copy_failed');
        setTimeout(function () { btn.innerHTML = label; }, 2000);
    });
}

export function sampleText(btn) {
    var box = $(btn.dataset.for);
    if (box.value.trim() === '') {
        box.value = btn.dataset.text;
        box.rows = 16;
    }
    btn.hidden = true;
    box.focus();
}

export function trustOwn(btn) {
    var box = $('f_trusted_ips'), ip = btn.dataset.ip;
    var list = box.value.split(/[\s,;]+/).filter(Boolean);
    if (list.indexOf(ip) === -1) box.value = list.concat(ip).join('\n');
    box.focus();
}
