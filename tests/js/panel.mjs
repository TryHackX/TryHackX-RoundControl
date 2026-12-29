import { page } from './dom.mjs';

const th = (nav, col) => `<th class="sortable" data-nav="${nav}" data-col="${col}"><button type="button" class="th-sort">${col}<span class="sort-ind"></span></button></th>`;
const list = (nav, tbody, cols, rows) => `<div class="table-responsive" data-list="${nav}"><table><thead><tr>${cols.map((c) => th(nav, c)).join('')}</tr></thead><tbody id="${tbody}">${rows}</tbody></table></div>`;
const pages = (id) => `<div id="${id}"><div class="pagination-info"></div></div>`;
const modal = (id, inner) => `<div id="${id}" class="modal" hidden><button type="button" class="modal-close" data-action="modal-close" data-modal="${id}">x</button>${inner}</div>`;
const token = '<input type="hidden" name="_csrf" value="token-1">';

export const TABS = ['settings', 'users', 'bans', 'logs', 'fail2ban', 'security'];

/** One account row as the server prints it. */
export function userRow({ id, email = `u${id}@example.test`, created = '2026-01-01 10:00:00', login = '—', regIp = '—', quota = 1024 }) {
    return `<tr data-id="${id}"><td>${id}</td><td class="email-cell"><strong>${email}</strong></td><td>${created}</td><td>${login}</td><td>${regIp}</td><td class="ips-cell">-</td>`
        + `<td><button type="button" data-action="quota" data-id="${id}" data-email="${email}" data-quota="${quota}">e</button></td>`
        + `<td class="usage-cell"><span class="usage-wait">…</span></td><td class="col-actions"><button type="button" data-action="ban" data-email="${email}">b</button></td></tr>`;
}

/** One ban row as the server prints it. */
export function banRow({ ip, jail = 'dovecot', type = 'fail2ban', reason = 'powód', until = '', title = '' }) {
    return `<tr data-ip="${ip}"><td>${jail}</td><td><strong>${ip}</strong></td><td>${reason}</td><td data-sort="${until}"${title ? ` title="${title}"` : ''}>${until}</td>`
        + `<td><button type="button" data-action="manage-ban" data-ip="${ip}" data-type="${type}" data-jail="${jail}">m</button></td></tr>`;
}

/** The parts of the panel page the script works on; html: more of it. */
export function panel({ users = '', bans = '', tab = 'users', html = '', bansLoaded = true, ...opts } = {}) {
    const p = page(
        TABS.map((id) => `<button type="button" class="tab${id === tab ? ' active' : ''}" role="tab" data-tab="${id}">${id}</button>`).join('')
        + '<div id="session-banner" hidden><span id="session-banner-text"></span><button type="button" data-action="session-retry">again</button></div>'
        + '<div id="flash-dock"></div><div id="list-status"></div>'
        + ['users', 'today', 'banned_ips', 'pending'].map((name) => `<b data-stat="${name}">0</b>`).join('')
        + `<section id="users" class="tab-content"><input type="search" id="user-search-input"><button type="button" data-adv-clear="user-search-input" hidden></button>`
        + `<span id="total-results-text"></span><span id="users-page-filter" hidden></span>`
        + list('users', 'users-tbody', ['id', 'email', 'created', 'last_login', 'reg_ip', 'quota', 'usage'], users) + pages('users-pagination')
        + '<div id="pending-card" hidden><span id="pending-count" hidden></span><div id="pending-rows"></div></div><details id="deleted-card"><div id="deleted-rows"></div></details></section>'
        + `<section id="bans" class="tab-content" data-loaded="${bansLoaded ? 1 : 0}"><div id="f2b-off" hidden></div><input type="search" id="ban-search-input"><span id="bans-filter-note" hidden></span>`
        + list('bans', 'bans-tbody', ['0', '1', '2', '3'], bans) + `<div id="manual-ban"><select id="f2b_jail"></select></div>`
        + '<span id="history-total-text"></span>' + list('history', 'history-logs-tbody', ['created', 'ip'], '') + pages('history-logs-pagination') + '</section>'
        + '<section id="logs" class="tab-content"><input type="search" id="log-search-input">'
        + ['reg', 'admin', 'audit'].map((nav) => `<span id="${nav}-total-text"></span>` + list(nav, `${nav}-logs-tbody`, ['created', 'ip', 'email', 'status'], '') + pages(`${nav}-logs-pagination`)).join('')
        + '</section>' + html
        + modal('scannerModal', '<input id="scan_from"><input id="scan_to"><input id="scan_min" type="number" value="1"><button type="button" id="scan_run">run</button><button type="button" id="scan_stop" hidden>stop</button>'
            + '<div id="scan_status" hidden><span id="scan_step_label"></span><span id="scan_status_label"></span><span id="scan_status_count"></span><div id="scan_progress_fill"></div></div>'
            + '<div id="scan_steps"></div><div class="form-msg"></div><div id="scan_results"></div>')
        + modal('manageBanModal', '<b id="mb_ip"></b><b id="mb_type"></b><b id="mb_reason"></b><button type="button" id="mb_unban_btn">u</button><div id="mb_change_wrap"><select id="mb_target_jail"></select>'
            + '<select id="mb_duration" hidden><option value="3600">1 h</option><option value="86400" selected>24 h</option></select><button type="button" id="mb_move_btn">m</button></div>')
        + modal('accountModal', `<form data-ajax>${token}<input type="hidden" name="save_account" value="1"><input type="text" name="name" id="acc_name"><input type="password" name="pass" id="acc_pass">`
            + '<input type="password" name="admin_confirm_password" id="acc_admin"><div class="form-msg"></div><button type="submit">s</button></form>')
        + modal('confirmModal', '<h2 id="confirm_title"></h2><p id="confirm_msg"></p><div class="form-msg"></div><button type="button" id="confirm_cancel" data-action="modal-close" data-modal="confirmModal">c</button><button type="button" id="confirm_ok">o</button>')
        + modal('reauthModal', '<form id="reauthForm"><p id="reauth_why"></p><input type="password" id="reauth_pass"><div class="form-msg"></div><button type="submit">s</button></form>'),
        opts,
    );
    p.asked = (name) => p.server.calls.filter((c) => c.fields[name] !== undefined || c.query[name] !== undefined);
    p.flashes = () => p.document.querySelectorAll('#flash-dock .flash:not(.is-leaving) .flash-text').map((e) => e.textContent);
    p.press = (key, on = p.document.activeElement) => on.dispatchEvent(new Event('keydown', { bubbles: true, key }));
    p.submit = (form) => form.dispatchEvent(new Event('submit', { bubbles: true, submitter: form.querySelector('[type="submit"]') }));
    return p;
}

export const ids = (document, tbody = 'users-tbody') => document.querySelectorAll(`#${tbody} tr`).map((tr) => tr.dataset.id ?? tr.dataset.ip);
