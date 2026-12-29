import { t, $ } from './core.js';
import { postFields } from './session.js';
import { flashHost, flash, clearReport, report, toast, busy, flashSaved } from './flash.js';
import { closeModal, saving, formMsg } from './modal.js';
import { askConfirm } from './confirm.js';
import { refreshAfter } from './lists.js';
import { renderNameStatus, nuValidate, pairProblem } from './accounts.js';
import { approvalMode } from './mailboxes.js';
import { codeChanged, passwordRulesSaved } from './security.js';
import { afterLangOp } from './languages.js';
import { fillJails, syncF2b } from './jails.js';

function field(form, name) { return form.elements.namedItem(name); }

function setField(form, name, v) {
    if (Array.isArray(v)) {
        form.querySelectorAll('input[name="' + name + '"]').forEach(function (el) { el.checked = v.map(String).indexOf(el.value) > -1; });
        return;
    }
    var el = field(form, name);
    if (!el || el.type === 'hidden') return;
    if (el.type === 'checkbox') el.checked = !!v;
    else el.value = v;
}

function applyValues(form, values) {
    Object.keys(values || {}).forEach(function (name) {
        var v = values[name];
        document.querySelectorAll('[data-bind="' + name + '"]').forEach(function (el) { el.textContent = v; });
        document.querySelectorAll('[data-placeholder-bind="' + name + '"]').forEach(function (el) { el.placeholder = t('settings.placeholder_global', { value: v }); });
        setField(form, name, v);
    });
}

function refuse(form, id, text) {
    var modal = form.closest('.modal');
    if (modal) formMsg(modal, text);
    else flash('err', text, flashHost(form));
    $(id).focus();
}

function preValidate(form) {
    var err = null;
    if (field(form, 'create_user')) err = nuValidate();
    else if (field(form, 'reset_user_password')) err = pairProblem('rp');
    else if (field(form, 'restore_user')) err = pairProblem('rs');
    else if (field(form, 'change_password') && field(form, 'new_password').value !== field(form, 'confirm_password').value) err = ['cp_confirm', t('pwd.new_not_identical')];
    else if (field(form, 'apply_quota_to_all') && field(form, 'apply_quota_to_all').checked && !field(form, 'mailbox_quota_value').value.trim()) {
        err = [field(form, 'mailbox_quota_value').id, t('quota.all.empty')];
    }
    if (err) refuse(form, err[0], err[1]);
    return !err;
}

function questionFor(form) {
    var kind = form.dataset.confirm;
    if (kind === 'ban') {
        var ip = field(form, 'f2b_ip').value.trim();
        return { title: t('ban.title'), danger: true, okLabel: t('ban.ok'), busyLabel: t('ban.busy'), msg: t('ban.msg', { ip: ip, jail: field(form, 'f2b_jail').value }) };
    }
    if (kind) {
        return {
            title: form.dataset.confirmTitle || '', danger: true, okLabel: form.dataset.confirmOk, busyLabel: form.dataset.confirmBusy, msg: form.dataset.confirmMsg || ''
        };
    }
    var all = form.dataset.confirmCheck && field(form, form.dataset.confirmCheck);
    if (!all || !all.checked) return null;
    var value = field(form, 'mailbox_quota_value').value.trim(), none = parseFloat(value.replace(',', '.')) === 0;
    return {
        title: none ? t('quota.all.none_title') : t('quota.all.title'), danger: none, okLabel: t('quota.all.ok'), busyLabel: t('btn.saving'),
        msg: none ? t('quota.all.none_msg') : t('quota.all.msg', { value: value, unit: field(form, 'mailbox_quota_unit').value })
    };
}

export function captchaSwitch(sel) {
    if (!sel) return;
    document.querySelectorAll('.captcha-keys[data-captcha-for]').forEach(function (box) {
        var off = box.dataset.captchaFor !== sel.value;
        box.toggleAttribute('data-inactive', off);
        // A hidden number field that fails its own limits would stop the whole form without a word.
        box.querySelectorAll('input[type="number"]').forEach(function (el) { el.disabled = off; });
    });
}

function settingsSaved(form, d) {
    var set = (d.data && d.data.captcha_secret_set) || {};
    Object.keys(set).forEach(function (pid) {
        var sec = field(form, pid + '_secret_key');
        if (sec && set[pid]) sec.placeholder = sec.dataset.placeholderSet || sec.placeholder;
    });
    captchaSwitch(form.querySelector('[data-captcha-switch]'));
    var v = d.values || {};
    if (v.registration_mode) approvalMode(v.registration_mode === 'approval');
    if (v.mailbox_quota_value !== undefined) {
        $('nu_quota_value').defaultValue = v.mailbox_quota_value;
        Array.prototype.forEach.call($('nu_quota_unit').options, function (o) { o.defaultSelected = o.value === v.mailbox_quota_unit; });
    }
}

function retentionSaved(data) {
    if (typeof data.retention_note === 'string') {
        document.querySelectorAll('.log-retention-note span').forEach(function (el) { el.textContent = data.retention_note; });
    }
    if ($('retentionLast') && typeof data.retention_last === 'string') $('retentionLast').textContent = data.retention_last;
}

function answered(form, d) {
    applyValues(form, d.values);
    if (field(form, 'update_settings')) settingsSaved(form, d);
    if (field(form, 'save_fail2ban')) syncF2b(form);
    if (field(form, 'update_password_rules') && d.ok) passwordRulesSaved(form);
    if (form.dataset.confirm === 'ban' && d.ok) field(form, 'f2b_ip').value = '';
    if (d.data && Array.isArray(d.data.jails)) fillJails(d.data.jails);
    retentionSaved(d.data || {});
    afterLangOp(form, d);
}

function inDialog(form, modal, d) {
    if (d.ok || d.done) {
        closeModal(modal.id, true);
        report(d);
        if (field(form, 'create_user')) form.reset();
        codeChanged(d.data || {});
        return;
    }
    formMsg(modal, d.error || t('op.failed'));
    if (d.data && d.data.name) renderNameStatus(Object.assign({ email: '' }, d.data.name));
    var admin = field(form, 'admin_confirm_password');
    if (admin && !admin.disabled && admin.offsetParent !== null) admin.focus();
}

export function submitAjax(form, submitter) {
    if (!preValidate(form)) return;
    var btn = submitter || form.querySelector('[type="submit"]');
    var modal = form.closest('.modal');
    var send = function () {
        var fd = new FormData(form);
        fd.delete('username');
        return postFields(fd);
    };
    var question = questionFor(form);
    if (question) {
        askConfirm(Object.assign(question, { form: form, run: send, after: function (d) { answered(form, d); } }));
        return;
    }
    busy(btn, true, form.dataset.busyLabel || t('btn.saving'));
    saving(modal, true);
    if (modal) formMsg(modal, '');
    else clearReport(form);
    send().then(function (d) {
        busy(btn, false);
        saving(modal, false);
        var admin = field(form, 'admin_confirm_password');
        if (admin) admin.value = '';
        if (d.cancelled) return;
        if (d.auth) { if (!modal) toast('err', t('session.expired')); return; }
        answered(form, d);
        if (modal) {
            inDialog(form, modal, d);
        } else {
            if (d.ok) flashSaved(btn);
            report(d, form);
        }
        refreshAfter(d, { flash: d.data && d.data.id });
    });
}
