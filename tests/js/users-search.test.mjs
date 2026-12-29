import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './dom.mjs';

page('');
const { parseUsersSearch, cmpOp, matchFilters, toggleAddress } = await import('../../assets/panel/users-search.js');

const GIB = 1048576, MIB = 1024;

test('text groups go to the server, number conditions stay in the browser', () => {
    assert.deepEqual(parseUsersSearch('jan; 192.168.; >50%'), { server: 'jan;192.168.', filters: [{ target: 'pct', op: '>', val: 50 }] });
    assert.deepEqual(parseUsersSearch(' ; ;'), { server: '', filters: [] });
    assert.deepEqual(parseUsersSearch('203.0.113.7 198.51.100.4'), { server: '203.0.113.7 198.51.100.4', filters: [] });
});

test('sizes, units and keywords in both languages; without a sign usage means "at least"', () => {
    for (const [text, target, op, val] of [
        ['quota >= 1 GiB', 'quota', '>=', GIB], ['Quota 512 mb', 'quota', '=', 512 * MIB], ['quota < 2', 'quota', '<', 2 * MIB],
        ['użycie > 20 KiB', 'usage', '>', 20], ['uzycie>1,5 GiB', 'usage', '>', 1.5 * GIB], ['usage <= 3 gb', 'usage', '<=', 3 * GIB],
        ['> 512 B', 'usage', '>', 0.5], ['użycie > 50%', 'pct', '>', 50], ['> 70', 'pct', '>', 70],
        ['50%', 'pct', '>=', 50], ['1 GiB', 'usage', '>=', GIB], ['użycie 200 MiB', 'usage', '>=', 200 * MIB], ['=50%', 'pct', '=', 50],
    ]) assert.deepEqual(parseUsersSearch(text), { server: '', filters: [{ target, op, val }] }, text);
});

test('a bare number, a date and an address are not conditions', () => {
    for (const text of ['2026', '2026-07', '192.168', '10.0.0.1', 'quota', '>', '50 procent']) assert.deepEqual(parseUsersSearch(text), { server: text, filters: [] }, text);
});

test('comparisons', () => {
    const got = (op) => [1, 2, 3].map((n) => cmpOp(n, op, 2));
    assert.deepEqual(got('>'), [false, false, true]);
    assert.deepEqual(got('<'), [true, false, false]);
    assert.deepEqual(got('>='), [false, true, true]);
    assert.deepEqual(got('<='), [true, true, false]);
    assert.deepEqual(got('='), [false, true, false]);
});

test('an account without usage data stays visible, one without a limit has no percent', () => {
    const match = (text, usage) => matchFilters(parseUsersSearch(text).filters, 1024, usage);
    const half = { used_kb: 512 * MIB, limit_kb: GIB, pct: 50 }, free = { used_kb: 512 * MIB, limit_kb: 0, pct: 0 };
    assert.deepEqual(match('>=50%', half), { match: true, unknown: false });
    assert.deepEqual(match('>50%', half), { match: false, unknown: false });
    assert.deepEqual(match('>50%', null), { match: true, unknown: true });
    assert.deepEqual(match('quota 2 GiB; >50%', null), { match: false, unknown: false });
    assert.deepEqual(match('<90%', free), { match: false, unknown: false });
    assert.deepEqual(match('> 100 MiB', free), { match: true, unknown: false });
});

test('Shift and a click on an address: the conditions stay, the address comes and goes', () => {
    for (const [text, want] of [
        ['', '203.0.113.7'], ['198.51.100.4', '198.51.100.4 203.0.113.7'], ['198.51.100.4 203.0.113.7', '198.51.100.4'], ['203.0.113.7', ''],
        ['jan; >50%', 'jan; >50%; 203.0.113.7'], ['jan; 203.0.113.7', 'jan'], ['jan; 203.0.113.7 2001:db8::1; >50%', 'jan; 2001:db8::1; >50%'], ['jan;', 'jan; 203.0.113.7'],
    ]) assert.equal(toggleAddress(text, '203.0.113.7'), want, text);
});
