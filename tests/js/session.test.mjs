import test from 'node:test';
import assert from 'node:assert/strict';
import { later } from './dom.mjs';
import { panel, userRow } from './panel.mjs';

const { document, server, asked, flashes, press, submit, $ } = panel({
    users: userRow({ id: 1 }),
    strings: { 'net.unknown': 'nie wiadomo', 'net.offline_save': 'nic nie zapisano', 'session.expired': 'sesja wygasła', 'session.keep': 'zostaje', 'session.back': 'znowu działa', 'session.not_yet': 'jeszcze nie' },
});
let handle = () => ({ ok: true, msg: 'zapisano' });
server.answer = (call) => {
    if (call.query.ajax_f2b) return { ok: true, available: true, jails: ['recidive', 'panel-permaban', 'panel-tempban'], count: 3 };
    if (call.fields.ajax_quota_usage) return { usage: {} };
    if (call.fields.ajax_fetch_users) return { html: userRow({ id: 1 }), pagination: '', total: 1, page: 1 };
    if (call.query.ajax_stats) return { ok: true, users: 1 };
    return handle(call);
};
await import('../../assets/panel/main.js');
const { openModal } = await import('../../assets/panel/modal.js');
await later(5);

const saves = () => asked('save_account');
const form = document.querySelector('#accountModal form');
const open = (id) => !$(id).hidden;
const message = (id) => $(id).querySelector('.form-msg').textContent.trim();
const fill = () => { $('acc_name').value = 'jan'; $('acc_pass').value = 'tajne'; $('acc_admin').value = 'admin'; };

test.beforeEach(() => {
    server.calls.length = 0;
    for (const m of document.querySelectorAll('.modal')) if (!m.hidden) press('Escape');
    openModal('accountModal', 'acc_name');
    fill();
});

test('an old token: one new token, then the same request once more', async () => {
    handle = ({ query, fields }) => (query.ajax_csrf ? { ok: true, csrf: 'token-2' } : fields._csrf === 'token-2' ? { ok: true, msg: 'zapisano' } : { ok: false, csrf: true });
    submit(form);
    await later(10);
    assert.deepEqual(saves().map((c) => [c.fields._csrf, c.fields.name, c.fields.pass]), [['token-1', 'jan', 'tajne'], ['token-2', 'jan', 'tajne']]);
    assert.equal(asked('ajax_csrf').length, 1);
    assert.equal(form.querySelector('[name="_csrf"]').value, 'token-2');
    assert.equal(open('accountModal'), false);
    assert.deepEqual(flashes(), ['zapisano']);
});

test('a token refused twice is an ended session, not an endless repeat', async () => {
    handle = ({ query }) => (query.ajax_csrf ? { ok: false, auth: true } : { ok: false, csrf: true });
    submit(form);
    await later(10);
    assert.equal(saves().length, 1);
    assert.equal(open('session-banner'), true);
    handle = () => ({ ok: true, csrf: 'token-3' });
    document.querySelector('[data-action="session-retry"]').click();
    await later(10);
    assert.equal(open('session-banner'), false);
});

test('an ended session: the window and what was typed stay, passwords go', async () => {
    handle = ({ query }) => (query.ajax_csrf ? { ok: false, auth: true } : { ok: false, auth: true, error: 'sesja wygasła' });
    submit(form);
    await later(10);
    assert.equal(open('accountModal'), true);
    assert.deepEqual([$('acc_name').value, $('acc_pass').value, $('acc_admin').value], ['jan', '', '']);
    assert.equal(message('accountModal'), 'zostaje');
    assert.equal($('session-banner-text').textContent, 'sesja wygasła');
    document.querySelector('[data-action="session-retry"]').click();
    await later(10);
    assert.equal($('session-banner-text').textContent, 'jeszcze nie');
    handle = ({ query }) => (query.ajax_csrf ? { ok: true, csrf: 'token-4' } : { ok: true, msg: 'zapisano' });
    fill();
    submit(form);
    await later(10);
    assert.equal(saves().at(-1).fields._csrf, 'token-4');
    assert.equal(open('session-banner'), false);
    assert.equal(open('accountModal'), false);
});

test('the administrator\'s password: a wrong one keeps the window, the right one repeats the same request', async () => {
    handle = ({ fields }) => (!fields.admin_confirm_password || fields.admin_confirm_password === 'admin' ? { ok: false, reauth: true, error: '', data: { reauth_text: 'po co' } }
        : fields.admin_confirm_password === 'dobre' ? { ok: true, msg: 'zapisano' } : { ok: false, reauth: true, error: 'złe hasło' });
    submit(form);
    await later(10);
    assert.deepEqual([open('reauthModal'), $('reauth_why').textContent, message('reauthModal')], [true, 'po co', '']);
    $('reauth_pass').value = 'złe';
    submit($('reauthForm'));
    await later(10);
    assert.deepEqual([open('reauthModal'), message('reauthModal'), $('reauth_pass').value], [true, 'złe hasło', '']);
    $('reauth_pass').value = 'dobre';
    submit($('reauthForm'));
    await later(10);
    assert.deepEqual([open('reauthModal'), open('accountModal')], [false, false]);
    assert.deepEqual(saves().map((c) => [c.fields.name, c.fields.admin_confirm_password]), [['jan', 'admin'], ['jan', 'złe'], ['jan', 'dobre']]);
});

test('closing the password window stops the request and gives the button back', async () => {
    handle = () => ({ ok: false, reauth: true, error: '' });
    submit(form);
    await later(10);
    press('Escape');
    await later(10);
    assert.deepEqual([open('reauthModal'), open('accountModal'), saves().length], [false, true, 1]);
    assert.equal(form.querySelector('[type="submit"]').disabled, false);
    assert.equal(message('accountModal'), '');
});

test('a question from the server: the answer goes with the same request', async () => {
    handle = ({ fields }) => (fields.confirmed ? { ok: true, msg: 'zapisano' } : { ok: false, confirm: true, error: '', data: { confirm_title: 'Skrócić?', confirm_text: 'Zniknie 12 wpisów.', confirm_ok: 'Tak' } });
    submit(form);
    await later(10);
    assert.deepEqual([open('confirmModal'), $('confirm_msg').textContent, $('confirm_ok').textContent.trim()], [true, 'Zniknie 12 wpisów.', 'Tak']);
    $('confirm_ok').click();
    await later(10);
    assert.deepEqual([open('confirmModal'), open('accountModal')], [false, false]);
    assert.deepEqual(saves().map((c) => c.fields.confirmed), [undefined, '1']);
});

test('a lost connection: the result is unknown, so the lists load again; without a network nothing is sent', async () => {
    handle = () => { throw new TypeError('Failed to fetch'); };
    submit(form);
    await later(10);
    assert.equal(message('accountModal'), 'nie wiadomo');
    assert.equal(asked('ajax_fetch_users').length, 1);
    navigator.onLine = false;
    submit(form);
    await later(10);
    navigator.onLine = true;
    assert.equal(message('accountModal'), 'nic nie zapisano');
    assert.equal(saves().length, 1);
});

test('Escape does not close a window while its request runs', async () => {
    let done;
    handle = () => new Promise((resolve) => { done = () => resolve({ ok: false, error: 'nie' }); });
    submit(form);
    await later(5);
    press('Escape');
    assert.equal(open('accountModal'), true);
    done();
    await later(5);
    press('Escape');
    assert.equal(open('accountModal'), false);
});
