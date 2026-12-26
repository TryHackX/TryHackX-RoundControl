import test from 'node:test';
import assert from 'node:assert/strict';
import { later } from './dom.mjs';
import { panel, banRow, ids } from './panel.mjs';

const rows = banRow({ ip: '203.0.113.9' }) + banRow({ ip: '203.0.113.10', jail: 'sshd', title: '2026-12-24 10:00' }) + banRow({ ip: '198.51.100.7', jail: '', type: 'local', reason: 'spam' });
const { document, server, flashes, $ } = panel({
    tab: 'bans', bans: rows, strings: { 'bans.filter': ':n z :m', 'bans.filter_none': 'nic nie pasuje', 'bans.unknown': 'nie wiadomo', 'ban.local_label': 'panel' },
});
const { load, enterTab } = await import('../../assets/panel/lists.js');
const { filterBans, bannedAs, readBans } = await import('../../assets/panel/bans.js');
const visible = () => document.querySelectorAll('#bans-tbody tr[data-ip]').filter((tr) => !tr.classList.contains('row-filtered')).map((tr) => tr.dataset.ip);
const find = (text) => { $('ban-search-input').value = text; return filterBans(); };
const stat = () => document.querySelector('[data-stat="banned_ips"]').textContent;

enterTab('bans');
readBans();

test('the filter: every phrase must be in the row or in its dates', () => {
    assert.equal(find('203.0; sshd'), '1 z 3');
    assert.deepEqual(visible(), ['203.0.113.10']);
    find('2026-12-24');
    assert.deepEqual(visible(), ['203.0.113.10']);
    find('nie ma');
    assert.equal(document.querySelector('.bans-filter-empty').textContent, 'nic nie pasuje');
    assert.equal(find(''), '');
    assert.deepEqual([visible().length, document.querySelector('.bans-filter-empty'), $('bans-filter-note').hidden], [3, null, true]);
});

test('Fail2Ban does not answer: its rows stay, the portal rows are fresh, the count does not change', async () => {
    const before = stat();
    server.answer = () => ({ html: banRow({ ip: '192.0.2.5', jail: '', type: 'local' }), warning: 'Fail2Ban milczy', available: false, jails: [], count: 1 });
    await load('bans');
    assert.deepEqual(ids(document, 'bans-tbody'), ['192.0.2.5', '203.0.113.9', '203.0.113.10']);
    assert.deepEqual([flashes(), stat(), $('f2b-off').hidden, $('manual-ban').hidden], [['Fail2Ban milczy'], before, false, true]);
});

test('no rows and no answer is "unknown", not "no bans"', async () => {
    $('bans-tbody').innerHTML = '';
    server.answer = () => ({ html: '<tr class="empty-row"><td>brak blokad</td></tr>', warning: 'Fail2Ban milczy' });
    await load('bans');
    assert.equal($('bans-tbody').textContent, 'nie wiadomo');
});

test('a full answer: the rows, the count, the jails and who is banned where', async () => {
    server.answer = () => ({ html: rows + banRow({ ip: '203.0.113.9', jail: 'recidive' }), count: 3, available: true, jails: ['dovecot', 'recidive', 'panel-tempban', 'panel-permaban'] });
    await load('bans');
    assert.deepEqual([stat(), $('f2b-off').hidden, $('manual-ban').hidden], ['3', true, false]);
    assert.deepEqual([bannedAs('203.0.113.9'), bannedAs('198.51.100.7'), bannedAs('192.0.2.5')], ['dovecot, recidive', 'panel', '']);
    assert.deepEqual($('f2b_jail').options.map((o) => o.value), ['dovecot', 'recidive', 'panel-permaban']);
    assert.deepEqual([$('f2b_jail').value, $('mb_target_jail').value], ['recidive', 'panel-permaban']);
});

test('a late answer does not bring back a lifted ban', async () => {
    let n = 0;
    server.answer = async () => { const my = ++n; await later(my === 1 ? 30 : 2); return { html: my === 1 ? rows : banRow({ ip: '203.0.113.10' }), count: my, jails: [] }; };
    await Promise.all([load('bans'), load('bans')]);
    assert.deepEqual(ids(document, 'bans-tbody'), ['203.0.113.10']);
});
