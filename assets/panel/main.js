import { t, $, session } from './core.js';
import { dismissFlash, busy } from './flash.js';
import { closeModal, topModal, formMsg, trapTab } from './modal.js';
import { sessionRetry } from './session.js';
import { submitPassword } from './reauth.js';
import { runConfirm } from './confirm.js';
import { state, load, loadStats, currentTab, enterTab, releaseWidths, renderSortHeaders, changeSort, announce } from './lists.js';
import { showTab, tabByKey, startTab } from './tabs.js';
import { syncAdvClear, advClearStart } from './search.js';
import { searchUsers, sortUsers } from './users.js';
import {
    readBans, sortBans, filterBans, showBanModal, showDirectBanModal, banReasonChanged, openManageBan, moveTargetChanged, manageUnban, manageMove
} from './bans.js';
import { startF2b, syncF2b } from './jails.js';
import { openScanner, runScan, stopScan, drawResults, pickTime, scanBan, scanUnban } from './scanner.js';
import {
    showQuotaModal, showDeleteModal, showResetPassModal, openAddUser, deleteAlias, nuSetAvail, nuSyncAdmin, nuCheckAvailability, passwordTyped
} from './accounts.js';
import { exportLog, sampleText, trustOwn } from './actions.js';
import { decidePending, startDeleted, openRestore, showConnections } from './mailboxes.js';
import { startCode, disableCode, newCodes, copyCodes, copySecret, checkNow } from './security.js';
import { captchaSwitch, submitAjax } from './forms.js';
import { startLangSwitch } from './languages.js';
import { toggleTheme } from './theme.js';

var AWAY_MS = 300000;

function refreshing(name) {
    return function (btn) {
        busy(btn, true, t('btn.refreshing'));
        load(name, { paging: true, announce: true }).then(function () { busy(btn, false); });
    };
}

var ACTIONS = {
    'search-ip':     function (el, e) { searchUsers(el.dataset.ip, e.shiftKey); },
    'ban-ip':        function (el) { showDirectBanModal(el.dataset.ip); },
    'quota':         function (el) { showQuotaModal(el.dataset.id, el.dataset.email, parseInt(el.dataset.quota, 10), el.dataset.sendLimit); },
    'ban':           function (el) { showBanModal(el.closest('tr').dataset.id, el.dataset.email); },
    'all-columns':   function (el) { el.setAttribute('aria-pressed', $('users').classList.toggle('all-columns') ? 'true' : 'false'); },
    'add-user':      openAddUser,
    'reset-pass':    function (el) { showResetPassModal(el.dataset.id, el.dataset.email); },
    'delete':        function (el) { showDeleteModal(el.dataset.id, el.dataset.email); },
    'delete-alias':  deleteAlias,
    'show-user':     function (el) { closeModal('addUserModal', true); searchUsers(el.dataset.email); },
    'show-connections': showConnections,
    'decide-pending': decidePending,
    'restore-user':  openRestore,
    'manage-ban':    openManageBan,
    'open-scanner':  openScanner,
    'refresh-bans':  refreshing('bans'),
    'export-log':    exportLog,
    'check-now':     checkNow,
    'sample-text':   sampleText,
    'trust-own':     trustOwn,
    'totp-start':    startCode,
    'totp-disable':  disableCode,
    'totp-backup':   newCodes,
    'copy-codes':    copyCodes,
    'copy-secret':   copySecret,
    'modal-close':   function (el) { closeModal(el.dataset.modal); },
    'session-retry': function (el) {
        busy(el, true, t('checking'));
        sessionRetry().then(function () { busy(el, false); });
    }
};

function sortByHeader(th, shift) {
    if (th.dataset.nav === 'bans') sortBans(parseInt(th.dataset.col, 10));
    else changeSort(th.dataset.nav, th.dataset.col, shift);
}

function goToPage(btn) {
    var nav = btn.dataset.nav;
    if (btn.disabled || btn.classList.contains('active') || !state[nav]) return;
    state[nav].page = parseInt(btn.dataset.page, 10);
    load(nav, { paging: true, focusPage: document.activeElement === btn, announce: true });
}

var CLICKS = [
    ['.flash-close', function (el) { dismissFlash(el.closest('.flash'), true); }],
    ['#confirm_ok', runConfirm],
    ['#mb_unban_btn', manageUnban],
    ['#mb_move_btn', manageMove],
    ['#scan_run', runScan],
    ['#scan_stop', stopScan],
    ['#themeToggle', toggleTheme],
    ['[data-scan-unban]', scanUnban],
    ['[data-scan-ban]', scanBan],
    ['.tab[data-tab]', function (el) { showTab(el.dataset.tab); }],
    ['[data-qsort]', function (el, e) { sortUsers('ico', el.dataset.qsort, e.shiftKey); }],
    ['th.sortable[data-col]', function (el, e) { sortByHeader(el, e.shiftKey); }],
    ['.pagination-btn[data-page]', goToPage],
    ['[data-adv-clear]', function (el) { advClearStart($(el.dataset.advClear)); }],
    ['[data-action]', function (el, e) { if (ACTIONS[el.dataset.action]) ACTIONS[el.dataset.action](el, e); }]
];

document.addEventListener('click', function (e) {
    for (var i = 0; i < CLICKS.length; i++) {
        var el = e.target.closest(CLICKS[i][0]);
        if (el) { CLICKS[i][1](el, e); return; }
    }
});

// Both the press and the release must be on the backdrop: dragging a text selection out of the dialog must not close it.
var downOnBackdrop = null;
document.addEventListener('mousedown', function (e) { downOnBackdrop = e.target.classList.contains('modal') ? e.target : null; });
document.addEventListener('click', function (e) {
    if (downOnBackdrop && e.target === downOnBackdrop) closeModal(downOnBackdrop.id);
    downOnBackdrop = null;
});

document.addEventListener('submit', function (e) {
    var form = e.target;
    if (form.id === 'reauthForm') { e.preventDefault(); submitPassword(); return; }
    if (!form.matches('form[data-ajax]')) return;
    e.preventDefault();
    submitAjax(form, e.submitter);
});

document.addEventListener('keydown', function (e) {
    var modal = topModal(), at = e.target.closest ? e.target : document.body;
    if (modal) {
        if (e.key === 'Escape') { e.preventDefault(); closeModal(modal.id); }
        else if (e.key === 'Tab') trapTab(e, [modal].concat(session.expired ? $('session-banner') : []));
        return;
    }
    var tab = at.closest('.tab[role="tab"]');
    if (tab && ['ArrowLeft', 'ArrowRight', 'Home', 'End'].indexOf(e.key) > -1) {
        e.preventDefault();
        tabByKey(tab, e.key);
        return;
    }
    var sort = at.closest('th.sortable .th-sort');
    if (sort && (e.key === 'Enter' || e.key === ' ')) {
        e.preventDefault();
        sortByHeader(sort.closest('th.sortable'), e.shiftKey);
    }
});

var CHANGES = {
    ban_reason_select: function () { if (banReasonChanged()) $('ban_custom_reason').focus(); },
    nu_domain: nuCheckAvailability,
    nu_allow_reserved: function () { formMsg($('addUserModal'), ''); nuSyncAdmin(); },
    mb_target_jail: moveTargetChanged
};

function f2bEdited(el) { if (el.name && el.name.indexOf('f2b_') === 0 && el.form && el.form.elements.namedItem('save_fail2ban')) syncF2b(el.form); }

document.addEventListener('change', function (e) {
    var el = e.target, nav = el.dataset.per;
    if (el.matches('[data-captcha-switch]')) captchaSwitch(el);
    if (el.matches('.scan-ban-sel')) pickTime(el);
    if (nav && state[nav]) {
        state[nav].per = parseInt(el.value, 10);
        state[nav].page = 1;
        releaseWidths();
        load(nav, { announce: true });
    }
    if (CHANGES[el.id]) CHANGES[el.id]();
    f2bEdited(el);
});

var timers = {};

function later(name, fn) {
    clearTimeout(timers[name]);
    timers[name] = setTimeout(fn, 400);
}

function searchLogs(names, text) {
    names.forEach(function (nav) {
        state[nav].search = text;
        state[nav].page = 1;
        load(nav, { announce: true });
    });
}

var INPUTS = {
    'user-search-input': function () { later('users', function () { state.users.page = 1; load('users', { announce: true }); }); },
    'log-search-input': function (el) { later('logs', function () { searchLogs(['reg', 'admin', 'audit'], el.value.trim()); }); },
    'history-search-input': function (el) { later('history', function () { searchLogs(['history'], el.value.trim()); }); },
    'ban-search-input': function () { var text = filterBans(); later('bans', function () { announce([text]); }); },
    ban_custom_reason: banReasonChanged,
    nu_local: function () { formMsg($('addUserModal'), ''); nuSetAvail('', ''); later('name', nuCheckAvailability); },
    scan_min: drawResults
};

document.addEventListener('input', function (e) {
    var el = e.target;
    if (el.id && document.querySelector('[data-adv-clear="' + el.id + '"]')) syncAdvClear(el);
    if (INPUTS[el.id]) INPUTS[el.id](el);
    var pair = /^(nu|rp|rs)_password2?$/.exec(el.id);
    if (pair) passwordTyped(pair[1]);
    else if (el.type === 'password' && el.closest('.modal')) formMsg(el.closest('.modal'), '');
    f2bEdited(el);
});

window.addEventListener('resize', function () {
    clearTimeout(timers.resize);
    timers.resize = setTimeout(releaseWidths, 250);
});

window.addEventListener('online', function () { enterTab(currentTab()); });

var awaySince = 0;
document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'hidden') { awaySince = Date.now(); return; }
    if (session.expired || !awaySince || Date.now() - awaySince < AWAY_MS) return;
    loadStats();
    enterTab(currentTab());
});

startLangSwitch();
readBans();
renderSortHeaders('users');
startTab();
startDeleted();
captchaSwitch(document.querySelector('[data-captcha-switch]'));
startF2b();
