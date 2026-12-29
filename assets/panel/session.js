import { t, $, body, session } from './core.js';
import { toast } from './flash.js';
import { formMsg } from './modal.js';

export var ENDPOINT = 'index.php';

var READ_MS = 30000;
var WRITE_MS = 120000;
var asks = {};

/** @param {function(object, function(object): Promise<object>): Promise<object>} fn */
export function answerWith(flag, fn) { asks[flag] = fn; }

function ask(url, opts, ms, ctl) {
    ctl = ctl || new AbortController();
    var timer = setTimeout(function () { ctl.abort(); }, ms || READ_MS);
    var headers = { 'X-Requested-With': 'fetch', 'Accept': 'application/json' };
    return fetch(url, Object.assign({ credentials: 'same-origin', headers: headers, signal: ctl.signal }, opts)).then(readAnswer)
        .finally(function () { clearTimeout(timer); });
}

function readAnswer(r) {
    var file = /filename="([^"]+)"/.exec(r.headers.get('Content-Disposition') || '');
    if (file) return r.blob().then(function (b) { return { ok: true, file: file[1], blob: b }; });
    return r.json().then(function (d) { return d || {}; }, function (e) {
        if (!(e instanceof SyntaxError)) throw e;
        return { ok: false, bad: true, error: t('net.bad_response', { status: r.status }) };
    });
}

function toForm(fields) {
    if (fields instanceof FormData) return fields;
    var fd = new FormData();
    Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
    return fd;
}

function post(fd, ms, ctl) {
    fd.set('_csrf', body.dataset.csrf || '');
    fd.set('_ajax', '1');
    return ask(ENDPOINT, { method: 'POST', body: fd }, ms, ctl);
}

function renewed() { return renewSession().catch(function (e) { e.unsent = true; throw e; }); }

function send(fd, ms, ctl) {
    var again = function (on) { return on ? post(fd, ms, ctl) : { ok: false, auth: true }; };
    if (session.expired) return renewed().then(again);
    return post(fd, ms, ctl).then(function (d) { return d.csrf ? renewed().then(again) : d; });
}

function seen(d) {
    if (d.auth) sessionExpired(d.error);
    return d;
}

function unknown(error) { return { ok: false, unknown: true, error: error, refresh: ['users', 'bans', 'stats', 'audit'] }; }

function follow(d, fd, ms) {
    var flag = Object.keys(asks).filter(function (k) { return d[k]; })[0];
    if (!flag) return d;
    return asks[flag](d, function (extra) {
        Object.keys(extra).forEach(function (k) { fd.set(k, extra[k]); });
        return send(fd, ms);
    }).then(function (next) { return follow(next, fd, ms); });
}

export function getJSON(url, ms, ctl) { return ask(url, null, ms, ctl).then(seen); }

export function postRead(fields, ms, ctl) { return send(toForm(fields), ms, ctl).then(seen); }

export function postFields(fields, ms) {
    var fd = toForm(fields);
    if (navigator.onLine === false) return Promise.resolve({ ok: false, error: t('net.offline_save') });
    return send(fd, ms || WRITE_MS).then(function (d) { return follow(d, fd, ms || WRITE_MS); }).then(function (d) {
        return d.bad ? unknown(d.error + ' ' + t('net.unknown')) : seen(d);
    }).catch(function (e) { return e.unsent ? { ok: false, error: t('net.offline_save') } : unknown(t('net.unknown')); });
}

function openDialogs() { return Array.prototype.slice.call(document.querySelectorAll('.modal:not([hidden])')); }

function forgetPasswords() {
    document.querySelectorAll('input[type="password"]').forEach(function (el) {
        if (!el.value) return;
        el.value = '';
        el.dispatchEvent(new Event('input', { bubbles: true }));
    });
}

export function sessionExpired(msg) {
    if (!session.expired) {
        session.expired = true;
        $('session-banner-text').textContent = msg || t('session.expired');
        $('session-banner').hidden = false;
    }
    forgetPasswords();
    openDialogs().forEach(function (m) { formMsg(m, t('session.keep')); });
}

export function renewSession() {
    return ask(ENDPOINT + '?ajax_csrf=1').then(function (d) {
        if (!d.csrf || typeof d.csrf !== 'string') return false;
        body.dataset.csrf = d.csrf;
        document.querySelectorAll('input[name="_csrf"]').forEach(function (el) { el.value = d.csrf; });
        if (session.expired) {
            session.expired = false;
            $('session-banner').hidden = true;
            var open = openDialogs();
            open.forEach(function (m) { formMsg(m, t('session.back'), 'ok'); });
            if (!open.length) toast('ok', t('session.back'));
        }
        return true;
    });
}

export function sessionRetry() {
    return renewSession().then(function (on) {
        if (!on) $('session-banner-text').textContent = t('session.not_yet');
        return on;
    }, function () { $('session-banner-text').textContent = t('net.offline'); return false; });
}
