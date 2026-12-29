import test from 'node:test';
import assert from 'node:assert/strict';
import { later } from './dom.mjs';
import { panel, userRow, banRow, ids } from './panel.mjs';

const usage = { 1: { used_kb: 500, limit_kb: 1000, pct: 50, msgs: 7 }, 2: { used_kb: 900, limit_kb: 1000, pct: 90, msgs: 2 }, 3: { used_kb: 500, limit_kb: 1000, pct: 50, msgs: 30 } };
const rows = [1, 2, 3, 4].map((id) => userRow({ id, quota: id === 4 ? 512 : 1024 })).join('');
const { document, server, asked } = panel({ users: rows, bans: banRow({ ip: '203.0.113.9', until: 300 }) + banRow({ ip: '203.0.113.10', until: 100, jail: 'sshd' }) + banRow({ ip: '198.51.100.7', until: 9e15, jail: 'recidive' }) });
server.answer = ({ fields }) => (fields.ajax_quota_usage ? { usage } : { html: rows, pagination: '', total: 4, page: 1 });

const { state, changeSort, enterTab } = await import('../../assets/panel/lists.js');
const { sortUsers } = await import('../../assets/panel/users.js');
const { sortBans } = await import('../../assets/panel/bans.js');
const mark = (col) => document.querySelector(`th[data-nav="users"][data-col="${col}"]`);

enterTab('users');
await later();

test('usage is asked for by account number', () => {
    assert.equal(asked('ajax_quota_usage')[0].fields.ids, '1,2,3,4');
});

test('usage sorts the rows of the page, largest first, unknown values last', async () => {
    changeSort('users', 'usage', false);
    assert.deepEqual(state.users.crit, [{ kind: 'ico', key: 'size', dir: 'DESC' }]);
    await later();
    assert.deepEqual(ids(document), ['2', '1', '3', '4']);
    changeSort('users', 'usage', false);
    assert.deepEqual(ids(document), ['1', '3', '2', '4']);
    assert.equal(mark('usage').getAttribute('aria-sort'), 'ascending');
});

test('Shift adds a second condition and turns it round on the next click', () => {
    sortUsers('ico', 'msgs', true);
    assert.deepEqual(ids(document), ['3', '1', '2', '4']);
    sortUsers('ico', 'msgs', true);
    assert.deepEqual(state.users.crit.map((c) => c.key + ':' + c.dir), ['size:ASC', 'msgs:ASC']);
    assert.deepEqual(ids(document), ['1', '3', '2', '4']);
    assert.equal(mark('usage').querySelector('.sort-n').textContent, '1');
});

test('a server column asks for a new page with every server condition in the order of the clicks', async () => {
    const n = asked('ajax_fetch_users').length;
    changeSort('users', 'email', false);
    changeSort('users', 'quota', true);
    changeSort('users', 'quota', true);
    assert.equal(asked('ajax_fetch_users').length, n + 3);
    assert.equal(asked('ajax_fetch_users').at(-1).fields.sort, 'email:ASC,quota:DESC');
    assert.equal(mark('email').getAttribute('aria-sort'), 'ascending');
    assert.equal(mark('quota').getAttribute('aria-sort'), null);
    await later();
});

test('logs: a click sorts by one column, the second click turns it round', async () => {
    changeSort('reg', 'ip', false);
    changeSort('reg', 'ip', false);
    assert.equal(server.last().fields.sort, 'ip:DESC');
    changeSort('reg', 'email', true);
    assert.equal(server.last().fields.sort, 'ip:DESC,email:ASC');
    changeSort('reg', 'status', false);
    assert.equal(server.last().fields.sort, 'status:ASC');
    await later();
});

test('bans: addresses in natural order, the end of a ban as a number', () => {
    sortBans(1);
    assert.deepEqual(ids(document, 'bans-tbody'), ['198.51.100.7', '203.0.113.9', '203.0.113.10']);
    sortBans(3);
    assert.deepEqual(ids(document, 'bans-tbody'), ['203.0.113.10', '203.0.113.9', '198.51.100.7']);
    sortBans(3);
    assert.deepEqual(ids(document, 'bans-tbody'), ['198.51.100.7', '203.0.113.9', '203.0.113.10']);
});
