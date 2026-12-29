import test from 'node:test';
import assert from 'node:assert/strict';
import { later } from './dom.mjs';
import { panel, banRow, ids } from './panel.mjs';

const { document, server, asked, flashes, press, $ } = panel({
    tab: 'bans', bans: banRow({ ip: '203.0.113.10' }),
    strings: { 'scan.source.ssh': 'SSH', 'scan.source.dovecot': 'IMAP', 'scan.done_errors': 'bez odpowiedzi: :names', 'scan.done_all': 'wszystko :from - :to', 'scan.done_part': 'od :from do :to, starszych brak', 'scan.done_nothing': 'zaczyna się :from', 'scan.none': 'czysto', 'scan.stopped': 'przerwany :n/:m', 'scan.none_partial': 'nie sprawdzono wszystkiego', 'scan.finished': 'koniec: :n' },
});
const SOURCES = ['ssh', 'dovecot', 'postfix', 'portal', 'db'];
let scan = () => ({ ok: true, pairs: [] });
server.answer = (call) => (call.query.ajax_scan ? scan(call.query) : call.query.ajax_f2b ? { ok: true, available: true, jails: [], count: 1 } : { ok: true });
await import('../../assets/panel/main.js');
const { openScanner } = await import('../../assets/panel/scanner.js');
await later(5);
const status = () => $('scan_status_label').textContent.trim();
const run = async (from, to) => { $('scan_from').value = from; $('scan_to').value = to; server.calls.length = 0; $('scan_run').click(); };

openScanner();

test('the window opens with the last sixty days', () => {
    const days = Math.round((Date.parse($('scan_to').value) - Date.parse($('scan_from').value)) / 86400000);
    assert.equal(days, 60);
});

test('five sources one after another, dates the wrong way round are swapped', async () => {
    scan = ({ source }) => ({ ok: true, from: '2026-12-01', to: '2026-12-20', pairs: source === 'ssh' ? [{ ip: '203.0.113.9', svc: 'ssh', c: 5 }, { ip: '192.0.2.1', svc: 'ssh', c: 2, own: true }] : source === 'dovecot' ? [{ ip: '203.0.113.9', svc: 'dovecot', c: 4 }, { ip: '203.0.113.10', svc: 'dovecot', c: 7 }] : [] });
    await run('2026-12-20', '2026-12-01');
    await later(20);
    assert.deepEqual(asked('ajax_scan').map((c) => [c.query.source, c.query.from, c.query.to]), SOURCES.map((s) => [s, '2026-12-01', '2026-12-20']));
    assert.equal(status(), 'wszystko 2026-12-01 - 2026-12-20');
    assert.deepEqual([$('scan_run').disabled, $('scan_stop').hidden], [false, true]);
});

test('results: the most attempts first, a banned address can be unbanned, the administrator\'s own has no ban button', () => {
    assert.deepEqual(ids(document, 'scan_results tbody'), ['203.0.113.9', '203.0.113.10', '192.0.2.1']);
    const buttons = (ip) => document.querySelectorAll(`#scan_results tr[data-ip="${ip}"] button`).map((b) => Object.keys(b.dataset)[0]);
    assert.deepEqual([buttons('203.0.113.9'), buttons('203.0.113.10'), buttons('192.0.2.1')], [['scanBan'], ['scanUnban'], []]);
    const times = document.querySelector('.scan-ban-sel');
    assert.deepEqual([times.value, times.options.at(-1).value], ['86400', 'perma']);
});

test('a source that fails is named and an empty result is not called clean', async () => {
    scan = ({ source }) => { if (source === 'ssh') return { ok: false, error: 'brak dostępu' }; if (source === 'dovecot') throw new TypeError('x'); return { ok: true, pairs: [] }; };
    await run('2026-12-01', '2026-12-20');
    await later(20);
    assert.equal(status(), 'bez odpowiedzi: SSH, IMAP');
    assert.equal($('scan_results').textContent, 'nie sprawdzono wszystkiego');
    assert.match($('scannerModal').querySelector('.form-msg').textContent, /SSH: brak dostępu/);
});

test('a journal that begins later than the first day is said so, and an empty result is not called clean', async () => {
    const begins = (day) => ({ source }) => ({ ok: true, from: '2026-01-01', to: '2026-12-20', log_from: source === 'db' ? undefined : day, pairs: [] });
    scan = begins('2026-12-18');
    await run('2026-01-01', '2026-12-20');
    await later(20);
    assert.deepEqual([status(), $('scan_results').textContent], ['od 2026-12-18 do 2026-12-20, starszych brak', 'nie sprawdzono wszystkiego']);
    scan = begins('2026-12-28');
    await run('2026-01-01', '2026-12-20');
    await later(20);
    assert.equal(status(), 'zaczyna się 2026-12-28');
    scan = begins(null);
    await run('2026-01-01', '2026-12-20');
    await later(20);
    assert.deepEqual([status(), $('scan_results').textContent], ['wszystko 2026-01-01 - 2026-12-20', 'czysto']);
});

test('Stop ends the scan at once and the next one starts clean', async () => {
    scan = async () => { await later(30); return { ok: true, pairs: [{ ip: '203.0.113.9', svc: 'ssh', c: 5 }] }; };
    await run('2026-12-01', '2026-12-20');
    await later(5);
    $('scan_stop').click();
    assert.equal(status(), 'przerwany 0/5');
    await later(60);
    assert.equal(asked('ajax_scan').length, 1);
    $('scan_min').dispatchEvent(new Event('input', { bubbles: true }));
    assert.deepEqual(ids(document, 'scan_results tbody'), []);
});

test('a closed window does not stop the scan: the end is said on the page', async () => {
    scan = async () => { await later(2); return { ok: true, pairs: [{ ip: '203.0.113.9', svc: 'ssh', c: 5 }] }; };
    await run('2026-12-01', '2026-12-20');
    await later(3);
    press('Escape');
    assert.equal($('scannerModal').hidden, true);
    for (let i = 0; i < 200 && flashes().length === 0; i++) await later(10);
    assert.deepEqual(flashes(), ['koniec: 1']);
});
