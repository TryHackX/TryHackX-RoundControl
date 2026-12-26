import test from 'node:test';
import assert from 'node:assert/strict';
import { later } from './dom.mjs';
import { panel, userRow, banRow, ids } from './panel.mjs';

const { document, server, asked, flashes, $ } = panel({
    users: userRow({ id: 1 }), bans: banRow({ ip: '203.0.113.1' }), strings: { 'list.load_failed': 'nie wczytano', 'list.load_offline': 'brak sieci' },
});
const { state, load, enterTab, refreshAfter } = await import('../../assets/panel/lists.js');
await import('../../assets/panel/users.js');
await import('../../assets/panel/bans.js');
const answer = (id, extra = {}) => ({ html: userRow({ id }), pagination: `<div class="pagination-info">strona ${id}</div>`, total: 40 + id, page: id, ...extra });
const usual = ({ fields, query }) => (fields.ajax_quota_usage ? { usage: {} } : query.ajax_fetch_bans ? { html: banRow({ ip: '203.0.113.2' }), count: 1, jails: [] } : query.ajax_f2b ? { ok: true, available: true, jails: [], count: 5 } : answer(1));
const now = Date.now;

enterTab('users');

test('a late answer never replaces a newer one and leaves the table as the newer one left it', async () => {
    const wait = [220, 5];
    let n = 0;
    server.answer = async (call) => {
        if (call.fields.ajax_quota_usage) return { usage: {} };
        const my = ++n;
        await later(wait[my - 1]);
        return answer(my);
    };
    const first = load('users');
    const second = load('users');
    await second;
    assert.deepEqual(ids(document), ['2']);
    await first;
    assert.deepEqual(ids(document), ['2']);
    assert.equal(state.users.page, 2);
    assert.equal($('total-results-text').querySelector('b').textContent, '42');
    assert.equal(document.querySelector('.table-responsive[data-list="users"]').classList.contains('is-loading'), false);
});

test('an error keeps the rows and is said out loud', async () => {
    server.answer = () => ({ error: 'baza nie odpowiada' });
    await load('users');
    assert.deepEqual(ids(document), ['2']);
    assert.deepEqual(flashes(), ['baza nie odpowiada']);
    server.answer = () => { throw new TypeError('Failed to fetch'); };
    await load('reg');
    await later(5);
    assert.deepEqual(flashes(), ['brak sieci']);
});

test('the search sends only the text conditions, in the body of the request', async () => {
    server.answer = usual;
    $('user-search-input').value = 'jan; >50%; 192.168.';
    await load('users');
    const call = asked('ajax_fetch_users').at(-1);
    assert.equal(call.method, 'POST');
    assert.equal(call.fields.search, 'jan;192.168.');
    assert.equal(call.url, 'index.php');
    assert.equal(state.users.filters.length, 1);
    $('user-search-input').value = '';
});

test('entering a tab loads its lists again only after a minute', async () => {
    enterTab('users');
    const n = asked('ajax_fetch_users').length;
    enterTab('users');
    assert.equal(asked('ajax_fetch_users').length, n);
    Date.now = () => now() + 61000;
    enterTab('users');
    enterTab('users');
    assert.equal(asked('ajax_fetch_users').length, n + 1);
    Date.now = now;
    await later();
});

test('after an action only the lists on screen load at once, the others on entering their tab', async () => {
    enterTab('bans');
    const users = asked('ajax_fetch_users').length, bans = asked('ajax_fetch_bans').length;
    refreshAfter({ ok: true, refresh: ['users', 'bans'] });
    assert.deepEqual([asked('ajax_fetch_users').length, asked('ajax_fetch_bans').length], [users, bans + 1]);
    enterTab('users');
    assert.equal(asked('ajax_fetch_users').length, users + 1);
    await later();
});
