import { t, $, body, session, icon } from './core.js';
import { toast } from './flash.js';

var stack = [];

export function focusables(root) {
    return Array.prototype.filter.call(root.querySelectorAll(
        'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]):not([hidden]), select:not([disabled]), ' +
        'textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])'
    ), function (el) { return el.offsetParent !== null || el === document.activeElement; });
}

export function openModal(id, focusId, onClose) {
    var m = $(id);
    if (!m || !m.hidden) return false;
    if (session.expired) { toast('err', t('session.expired')); return false; }
    stack.push({ id: id, opener: document.activeElement, onClose: onClose });
    m.hidden = false;
    body.classList.add('modal-open');
    var target = (focusId && $(focusId)) || focusables(m).filter(function (el) {
        return !el.classList.contains('modal-close') && !el.readOnly;
    })[0] || m.querySelector('.modal-close');
    if (target) target.focus({ preventScroll: true });
    return true;
}

export function closeModal(id, force) {
    var m = $(id);
    if (!m || m.hidden || (!force && m.dataset.saving)) return;
    m.hidden = true;
    var i = stack.findIndex(function (e) { return e.id === id; });
    var entry = i > -1 ? stack.splice(i, 1)[0] : null;
    if (!stack.length) body.classList.remove('modal-open');
    if (entry && entry.opener && document.contains(entry.opener) && !entry.opener.disabled && typeof entry.opener.focus === 'function') {
        entry.opener.focus({ preventScroll: true });
    } else if (topModal()) {
        var under = focusables(topModal()).filter(function (el) { return !el.classList.contains('modal-close'); })[0];
        if (under) under.focus({ preventScroll: true });
    }
    if (entry && entry.onClose) entry.onClose();
}

export function topModal() { return stack.length ? $(stack[stack.length - 1].id) : null; }

export function saving(modal, on) {
    if (!modal) return;
    if (on) modal.dataset.saving = '1';
    else delete modal.dataset.saving;
}

export function formMsg(scope, text, kind) {
    var box = scope && (scope.classList.contains('form-msg') ? scope : scope.querySelector('.form-msg'));
    if (!box) return;
    if (!text) { box.classList.remove('is-open'); box.innerHTML = ''; return; }
    box.innerHTML = '<div class="scan-note ' + (kind === 'ok' ? 'scan-note-ok' : 'scan-note-err') + '">' +
        icon(kind === 'ok' ? 'ri-checkbox-circle-line' : 'ri-error-warning-line') + ' <span></span></div>';
    box.querySelector('span').textContent = text;
    box.classList.add('is-open');
}

export function trapTab(e, areas) {
    var inside = areas.map(focusables).filter(function (f) { return f.length; });
    if (!inside.length) return;
    var at = inside.findIndex(function (f) { return f.indexOf(document.activeElement) > -1; });
    if (at === -1) { e.preventDefault(); inside[0][0].focus(); return; }
    var here = inside[at];
    if (document.activeElement !== here[e.shiftKey ? 0 : here.length - 1]) return;
    var next = inside[(at + (e.shiftKey ? inside.length - 1 : 1)) % inside.length];
    e.preventDefault();
    next[e.shiftKey ? next.length - 1 : 0].focus();
}

export function markRowFocus(box, key, hint) {
    var ae = document.activeElement;
    if ((!ae || ae === body) && hint) ae = hint;
    var tr = box && ae && box.contains(ae) ? ae.closest('tr') : null;
    if (!tr) return null;
    return { key: tr.getAttribute(key), idx: Array.prototype.indexOf.call(box.querySelectorAll('tr'), tr), ctl: focusables(tr).indexOf(ae) };
}

export function restoreRowFocus(box, mark, key, fallback) {
    if (!mark) return;
    var rows = Array.prototype.filter.call(box.querySelectorAll('tr'), function (tr) { return tr.offsetParent !== null; });
    var at = Math.min(mark.idx, rows.length);
    var order = rows.filter(function (tr) { return mark.key !== null && tr.getAttribute(key) === mark.key; })
        .concat(rows.slice(at), rows.slice(0, at).reverse());
    for (var i = 0; i < order.length; i++) {
        var c = focusables(order[i]);
        if (c.length) { c[Math.min(Math.max(mark.ctl, 0), c.length - 1)].focus({ preventScroll: true }); return; }
    }
    if (fallback) fallback.focus({ preventScroll: true });
}
