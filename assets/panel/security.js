import { t, $, body } from './core.js';
import { ENDPOINT, getJSON, postFields } from './session.js';
import { toast } from './flash.js';
import { openModal, formMsg } from './modal.js';
import { askConfirm } from './confirm.js';
import { register, loaded } from './lists.js';
import { act, copyText } from './actions.js';

export function startCode(btn) {
    act(btn, { totp_start: 1 }, function (d) {
        if (!d.ok) return;
        $('totpQr').innerHTML = d.data.qr;
        $('totpOpen').href = d.data.uri;
        showSecret(d.data.secret.split(' '));
        $('totpCode').value = '';
        formMsg($('totpDialog'), '');
        openModal('totpDialog', 'totpCode');
    });
}

function showSecret(groups) {
    $('totpSecret').replaceChildren.apply($('totpSecret'), groups.map(function (g) {
        var el = document.createElement('span');
        el.textContent = g;
        return el;
    }));
}

export function copySecret(btn) { copyText(btn, $('totpSecret').textContent); }

function showCodes(codes) {
    var box = $('backupCodes');
    box.innerHTML = '';
    codes.forEach(function (c) {
        var el = document.createElement('code');
        el.textContent = c;
        box.appendChild(el);
    });
    if ($('totpLeft')) $('totpLeft').textContent = codes.length;
    openModal('backupCodesDialog');
}

export function codeChanged(data) {
    if (typeof data.totp === 'boolean') {
        $('totp-card').dataset.on = data.totp ? '1' : '0';
        $('totp-card').querySelector('.totp-on').hidden = !data.totp;
        $('totp-card').querySelector('.totp-off').hidden = data.totp;
        $('totpQr').innerHTML = '';
        $('totpSecret').textContent = '';
        $('totpOpen').removeAttribute('href');
    }
    if (Array.isArray(data.backup)) showCodes(data.backup);
}

export function disableCode() {
    askConfirm({
        title: t('totp.disable_title'), msg: t('totp.disable_msg'), okLabel: t('totp.disable_ok'), danger: true,
        run: function () { return postFields({ totp_disable: 1 }); },
        after: function (d) { codeChanged(d.data || {}); }
    });
}

export function newCodes(btn) { act(btn, { totp_backup: 1 }, function (d) { codeChanged(d.data || {}); }); }

export function copyCodes(btn) {
    copyText(btn, Array.prototype.map.call($('backupCodes').children, function (el) { return el.textContent; }).join('\n'));
}

export function passwordRulesSaved(form) {
    [['Upper', 'upper', 'up'], ['Digit', 'digit', 'dig'], ['Spec', 'special', 'spec'], ['', 'block_common', 'common']].forEach(function (r) {
        var on = form.elements.namedItem(r[1] === 'block_common' ? 'pwd_block_common' : 'pwd_require_' + r[1]).checked;
        if (r[0]) body.dataset['pwd' + r[0]] = on ? '1' : '0';
        document.querySelectorAll('.pwd-reqs li[data-req="' + r[2] + '"]').forEach(function (li) { li.hidden = !on; });
    });
    var min = form.elements.namedItem('pwd_min_length').value;
    body.dataset.pwdMin = min;
    ['nu_password', 'rp_password', 'rs_password'].forEach(function (id) { $(id).setAttribute('minlength', min); });
}

export function checkNow(btn) { act(btn, { check_now: 1 }); }

register('health', {
    tab: 'settings',
    load: function () {
        return getJSON(ENDPOINT + '?ajax_health=1').then(function (d) {
            if (typeof d.html !== 'string') { loaded('health', false); return; }
            $('health-body').innerHTML = d.html;
            $('health-card').dataset.state = d.state;
        }).catch(function () { loaded('health', false); toast('err', t('list.load_offline')); });
    }
});
