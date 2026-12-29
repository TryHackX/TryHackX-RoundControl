import { t, $, body, REDUCED, esc, escAttr, icon } from './core.js';

var shown = new WeakMap();
var DOCK = {};

export function flashHost(form) {
    var dock = $('flash-dock');
    if (!form) return dock;
    var box = form.closest('.settings-card') || form;
    var host = box.querySelector(':scope > .flash-host');
    if (!host) {
        host = document.createElement('div');
        host.className = 'flash-host';
        host.setAttribute('aria-live', 'polite');
        box.classList.add('has-flash-host');
        box.insertBefore(host, box.firstChild);
    }
    var r = box.getBoundingClientRect();
    return r.top >= 0 && r.top < window.innerHeight - 80 ? host : dock;
}

function readingTime(text) { return Math.min(30000, 6000 + Math.max(0, text.length - 60) * 60); }

export function flash(kind, text, host, keep) {
    if (!text) return null;
    host = host || $('flash-dock');
    var el = document.createElement('div');
    el.className = 'alert flash ' + (kind === 'ok' ? 'alert-success' : 'alert-error');
    el.setAttribute('role', kind === 'ok' ? 'status' : 'alert');
    el.innerHTML = icon(kind === 'ok' ? 'ri-checkbox-circle-line' : 'ri-error-warning-line') +
        '<div class="flash-text"></div><button type="button" class="flash-close" aria-label="' + escAttr(t('flash.close')) + '">' + icon('ri-close-line') + '</button>';
    el.querySelector('.flash-text').textContent = text;
    Array.prototype.slice.call(host.children).forEach(function (c) { if (c.className === el.className) dismissFlash(c, true); });
    host.appendChild(el);
    if (kind === 'ok' && !keep) armFlash(el, readingTime(text));
    return el;
}

function armFlash(el, ms) {
    var timer = null;
    var start = function () { clearTimeout(timer); timer = setTimeout(function () { dismissFlash(el); }, ms); };
    var stop = function () { clearTimeout(timer); };
    el.addEventListener('mouseenter', stop);
    el.addEventListener('mouseleave', start);
    el.addEventListener('focusin', stop);
    el.addEventListener('focusout', start);
    start();
}

export function dismissFlash(el, now) {
    if (!el || !el.parentNode || el.classList.contains('is-leaving')) return;
    el.classList.add('is-leaving');
    setTimeout(function () { if (el.parentNode) el.parentNode.removeChild(el); }, now || REDUCED ? 0 : 220);
}

export function clearReport(form) {
    (shown.get(form || DOCK) || []).forEach(function (el) { dismissFlash(el, true); });
    shown.delete(form || DOCK);
}

export function report(d, form) {
    var host = flashHost(form);
    clearReport(form);
    shown.set(form || DOCK, [flash('ok', d.msg, host, d.keep), d.auth ? null : flash('err', d.error, host)]);
}

export function toast(kind, text) { return flash(kind, text, $('flash-dock')); }

export function busy(btn, on, label) {
    if (!btn) return;
    if (on) {
        if (btn.dataset.busy === '1') return;
        endSaved(btn);
        btn.dataset.busy = document.activeElement === btn ? 'focus' : '1';
        btn.dataset.html = btn.innerHTML;
        btn.style.minWidth = btn.offsetWidth + 'px';
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
        btn.innerHTML = '<i class="ri-loader-4-line spin" aria-hidden="true"></i> ' + esc(label || btn.textContent.trim());
    } else {
        if (!btn.dataset.busy) return;
        btn.innerHTML = btn.dataset.html;
        btn.disabled = false;
        btn.removeAttribute('aria-busy');
        if (btn.dataset.busy === 'focus' && document.activeElement === body) btn.focus({ preventScroll: true });
        delete btn.dataset.busy;
        delete btn.dataset.html;
        setTimeout(function () { if (!btn.dataset.busy) btn.style.minWidth = ''; }, 1700);
    }
}

export function flashSaved(btn) {
    if (!btn || REDUCED) return;
    endSaved(btn);
    btn.dataset.label0 = btn.innerHTML;
    btn.classList.add('is-saved');
    btn.innerHTML = icon('ri-check-line') + ' ' + t('btn.saved');
    btn.dataset.savedTimer = String(setTimeout(function () { endSaved(btn); }, 1500));
}

function endSaved(btn) {
    if (btn.dataset.label0 === undefined) return;
    clearTimeout(+btn.dataset.savedTimer);
    btn.classList.remove('is-saved');
    btn.innerHTML = btn.dataset.label0;
    delete btn.dataset.label0;
    delete btn.dataset.savedTimer;
}
