import { t, $, body, esc, icon } from './core.js';
import { ENDPOINT, getJSON, postRead, postFields } from './session.js';
import { openModal, formMsg } from './modal.js';
import { askConfirm } from './confirm.js';

var askedSent = 0;

export function showQuotaModal(id, email, mb, sendLimit) {
    $('quota_user_id').value = id;
    $('quota_user_email').value = email;
    var value = mb, unit = 'MiB';
    if (mb >= 1024 && mb % 1024 === 0) { value = mb / 1024; unit = 'GiB'; }
    $('quota_value').value = value;
    $('quota_unit').value = unit;
    $('quota_send_limit').value = (sendLimit === undefined || sendLimit === '') ? '' : sendLimit;
    formMsg($('quotaModal'), '');
    loadSentToday(id);
    openModal('quotaModal', 'quota_value');
}

function loadSentToday(id) {
    var my = ++askedSent, box = $('quota_sent_today'), none = '<span class="usage-na">—</span>';
    box.innerHTML = '<i class="ri-loader-4-line spin" aria-hidden="true"></i> ' + t('common.loading');
    getJSON(ENDPOINT + '?ajax_sent_today=1&id=' + encodeURIComponent(id)).then(function (d) {
        if (my !== askedSent) return;
        if (!d.ok) { box.innerHTML = none; return; }
        var limitTxt = d.limit > 0 ? d.limit : '∞';
        var src = d.individual ? t('quota.limit_individual') : t('quota.limit_global');
        var cls = d.limit > 0 && d.sent >= d.limit ? 'crit' : (d.limit > 0 && d.sent >= d.limit * 0.8 ? 'warn' : 'ok');
        box.innerHTML = '<b class="sent-' + cls + '">' + (d.sent | 0) + '</b> / ' + esc(limitTxt) +
            ' ' + t('quota.recipients') + ' <span class="sent-src">(' + src + ')</span>';
    }).catch(function () { if (my === askedSent) box.innerHTML = none; });
}

var askedDelete = 0;

function loadForwards(id) {
    var my = ++askedDelete;
    showForwards([]);
    postRead({ ajax_delete_info: 1, id: id }).then(function (d) {
        var list = d.forwards || [];
        if (my === askedDelete) showForwards(list);
    }).catch(function () {});
}

function showForwards(list) {
    $('del_forwards_list').innerHTML = list.map(function (f) { return '<li>' + esc(f) + '</li>'; }).join('');
    $('del_forwards').hidden = !list.length;
    $('del_forwards_check').checked = true;
    $('del_forwards_check').disabled = !list.length;
}

export function showDeleteModal(id, email) {
    loadForwards(id);
    $('del_user_id_display').textContent = id;
    $('del_user_email_display').textContent = email;
    $('del_user_id_input').value = id;
    $('del_user_email_input').value = email;
    $('del_admin_pass').value = '';
    formMsg($('deleteUserModal'), '');
    openModal('deleteUserModal', 'del_admin_pass');
}

function rules() {
    var set = function (k) { return parseInt(body.dataset[k], 10) || 0; };
    return [
        ['len', set('pwdMin'), function (v, min) { return v.length >= min; }],
        ['up', set('pwdUpper'), function (v) { return /\p{Lu}/u.test(v); }],
        ['dig', set('pwdDigit'), function (v) { return /\d/.test(v); }],
        ['spec', set('pwdSpec'), function (v) { return /[^a-zA-Z0-9]/.test(v); }]
    ].filter(function (r) { return r[1]; });
}

function pwdMeter(prefix, val) {
    var list = rules();
    var met = list.filter(function (r) {
        var ok = r[2](val, r[1]), li = document.querySelector('#' + prefix + '_pwd_reqs li[data-req="' + r[0] + '"]');
        if (li) li.classList.toggle('valid', ok);
        return ok;
    }).length;
    var pct = met / (list.length || 1) * 100, bar = $(prefix + '_pwd_bar');
    bar.style.width = pct + '%';
    bar.style.backgroundColor = pct < 40 ? 'var(--status-error)' : pct < 80 ? 'var(--status-warning)' : 'var(--status-success)';
}

function pwdValid(val) { return rules().every(function (r) { return r[2](val, r[1]); }); }

function pwdMatch(v1, v2, el) {
    el.className = 'avail-status' + (!v2 ? '' : v1 === v2 ? ' free' : ' taken');
    el.textContent = !v2 ? '' : v1 === v2 ? t('pwd.match') : t('pwd.mismatch');
}

export function passwordTyped(prefix) {
    formMsg($(prefix + '_password').closest('.modal'), '');
    pwdMeter(prefix, $(prefix + '_password').value);
    pwdMatch($(prefix + '_password').value, $(prefix + '_password2').value, $(prefix + '_pass_match'));
}

export function resetPwdUi(prefix) {
    $(prefix + '_pwd_bar').style.width = '0%';
    $(prefix + '_pwd_bar').style.backgroundColor = '';
    document.querySelectorAll('#' + prefix + '_pwd_reqs li').forEach(function (li) { li.classList.remove('valid'); });
    pwdMatch('', '', $(prefix + '_pass_match'));
}

export function showResetPassModal(id, email) {
    $('rp_user_id').value = id;
    $('rp_user_email_hidden').value = email;
    $('rp_user_email').value = email;
    $('rp_password').value = '';
    $('rp_password2').value = '';
    $('rp_admin_pass').value = '';
    formMsg($('resetPassModal'), '');
    resetPwdUi('rp');
    openModal('resetPassModal', 'rp_password');
}

export function pairProblem(prefix) {
    var first = $(prefix + '_password').value;
    if (!pwdValid(first)) return [prefix + '_password', t('pwd.weak')];
    if (first !== $(prefix + '_password2').value) return [prefix + '_password2', t('pwd.not_identical')];
    return null;
}

var NAME = /^[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?$/i;
var askedName = 0;
var nameState = null;

function nameOk(local) { return NAME.test(local) && local.indexOf('..') === -1; }

export function nuSetAvail(cls, text) {
    var el = $('nu_availability');
    el.className = 'avail-status' + (cls ? ' ' + cls : '');
    el.textContent = text;
}

function nameButton(cls, iconName, text, data) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'btn btn-small ' + cls;
    Object.keys(data).forEach(function (k) { b.dataset[k] = data[k]; });
    b.innerHTML = icon(iconName) + ' ';
    b.appendChild(document.createTextNode(text));
    return b;
}

export function renderNameStatus(n) {
    nameState = n;
    var free = n.status === 'free', reason = $('nu_reason'), actions = $('nu_reason_actions'), allow = $('nu_allow_wrap');
    nuSetAvail(free ? 'free' : n.override ? 'warn' : 'taken', (free ? '✓ ' : n.override ? '⚠ ' : '✗ ') + n.msg);
    actions.innerHTML = '';
    reason.hidden = free || !n.detail;
    if (!reason.hidden) {
        $('nu_reason_text').textContent = n.detail;
        reason.className = 'name-reason name-reason--' + (n.override ? 'warn' : 'block');
        if (n.status === 'alias') {
            (n.aliases || []).forEach(function (a) {
                actions.appendChild(nameButton('btn-danger', 'ri-delete-bin-line', t('alias.delete.button', { source: a.source, dest: a.destination }),
                    { action: 'delete-alias', aliasId: a.id, aliasSource: a.source, aliasDest: a.destination }));
            });
        } else if (n.status === 'taken') {
            actions.appendChild(nameButton('btn-secondary', 'ri-search-line', t('users.new.show_user'), { action: 'show-user', email: n.email || '' }));
        }
    }
    if (!n.override || allow.hidden) $('nu_allow_reserved').checked = false;
    allow.hidden = !n.override;
    nuSyncAdmin();
}

function resetName() {
    nameState = null;
    nuSetAvail('', '');
    $('nu_reason').hidden = true;
    $('nu_reason_actions').innerHTML = '';
    $('nu_allow_wrap').hidden = true;
    $('nu_allow_reserved').checked = false;
    nuSyncAdmin();
}

export function nuSyncAdmin() {
    var on = !$('nu_allow_wrap').hidden && $('nu_allow_reserved').checked;
    var pass = $('nu_admin_pass');
    $('nu_admin_wrap').hidden = !on;
    pass.disabled = !on;
    pass.required = on;
    if (!on) pass.value = '';
}

export function nuCheckAvailability() {
    var local = $('nu_local').value.trim();
    var my = ++askedName;
    var bad = function (text) {
        resetName();
        nameState = { status: 'invalid' };
        nuSetAvail('taken', '✗ ' + text);
    };
    if (!local) { resetName(); return Promise.resolve(); }
    if (!nameOk(local)) { bad(t('users.new.invalid_chars')); return Promise.resolve(); }
    nuSetAvail('loading', t('checking'));
    return postRead({ ajax_check_user: 1, local: local, domain: $('nu_domain').value }).then(function (d) {
        if (my !== askedName) return;
        if (d.auth) resetName();
        else if (d.ok) renderNameStatus(d);
        else bad(d.msg || d.error || t('error'));
    }).catch(function () { if (my === askedName) { nameState = null; nuSetAvail('taken', t('users.new.offline')); } });
}

export function nuValidate() {
    var local = $('nu_local').value.trim(), n = nameState || {};
    if (!local) return ['nu_local', t('users.new.name_required')];
    if (!nameOk(local)) return ['nu_local', t('users.new.invalid_chars')];
    if (n.status === 'taken') return ['nu_local', t('users.new.exists')];
    if (n.status === 'alias') return ['nu_local', t('users.new.is_alias')];
    if (n.override && !$('nu_allow_reserved').checked) return ['nu_allow_reserved', t('users.new.override_hint', { msg: n.msg })];
    return pairProblem('nu');
}

export function openAddUser() {
    $('addUserModal').querySelector('form').reset();
    resetName();
    formMsg($('addUserModal'), '');
    resetPwdUi('nu');
    openModal('addUserModal', 'nu_local');
}

export function deleteAlias(btn) {
    var id = btn.dataset.aliasId, src = btn.dataset.aliasSource, dst = btn.dataset.aliasDest;
    askConfirm({
        title: t('alias.delete.title'), danger: true, okLabel: t('alias.delete.ok'), busyLabel: t('alias.delete.busy'),
        msg: t('alias.delete.msg', { source: src, dest: dst }),
        run: function () { return postFields({ delete_alias: 1, alias_id: id, alias_source: src }); },
        after: function () {
            nuCheckAvailability().then(function () {
                $($('nu_allow_wrap').hidden ? 'nu_local' : 'nu_allow_reserved').focus({ preventScroll: true });
            });
        }
    });
}
