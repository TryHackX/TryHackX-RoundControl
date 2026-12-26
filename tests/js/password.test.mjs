import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { later, page } from './dom.mjs';

const root = new URL('../../', import.meta.url);
const common = readFileSync(new URL('assets/common-passwords.txt', root), 'utf8');
const samples = JSON.parse(readFileSync(new URL('tests/probki/passwords.json', root), 'utf8'));

const { document, server, $ } = page(
    '<form id="form-register"><input type="text" name="local" id="fieldLocal"><input type="hidden" name="domain" id="fieldDomain" value="example.test"><div id="availability-status"></div>'
    + '<input type="password" name="password" id="fieldPass"><div id="pwdBar"></div><ul class="pwd-reqs"><li id="reqLen"></li><li id="reqUp"></li><li id="reqDig"></li><li id="reqSpec"></li><li id="reqCommon"></li></ul>'
    + '<input type="password" name="password2" id="fieldPass2"><div id="pass-match-status"></div></form>',
    { body: { pwdMin: '10', pwdUpper: '1', pwdDigit: '1', pwdSpec: '1', pwdList: 'assets/common-passwords.txt?v=1' } },
);
const jsonFetch = globalThis.fetch;
globalThis.fetch = async (url, init) => Object.assign(await jsonFetch(url, init), { ok: true, text: async () => common });
server.answer = () => ({ ok: true });
await import('../../assets/password-check.js');
await import('../../assets/portal.js');

const type = (id, value) => { $(id).value = value; $(id).dispatchEvent(new Event('input', { bubbles: true })); };
const ticked = () => document.querySelectorAll('.pwd-reqs li').filter((li) => li.classList.contains('valid')).map((li) => li.id);
const lists = () => server.calls.filter((c) => c.url.startsWith('assets/common-passwords.txt'));

test('the browser and the server judge the same passwords alike', () => {
    const list = window.PasswordCheck.list(common);
    const wrong = samples.filter((s) => window.PasswordCheck.safe(s.password, s.local, s.domain, list) !== (s.problem === null));
    assert.deepEqual(wrong, []);
});

test('the last rule gets its tick while the person types, and the password itself is never sent', async () => {
    assert.equal(lists().length, 0);
    $('fieldPass').dispatchEvent(new Event('focus'));
    $('fieldPass').dispatchEvent(new Event('focus'));
    await later(20);
    type('fieldPass', 'Password123!');
    assert.equal(lists().length, 1);
    assert.deepEqual(ticked(), ['reqLen', 'reqUp', 'reqDig', 'reqSpec']);
    assert.equal($('pwdBar').style.width, '80%');
    type('fieldPass', 'nF@o#Oylwck%xkPJXVnhGMbQ2ZPRjbT92');
    assert.deepEqual(ticked(), ['reqLen', 'reqUp', 'reqDig', 'reqSpec', 'reqCommon']);
    assert.equal($('pwdBar').style.width, '100%');
    type('fieldPass', '');
    assert.deepEqual(ticked(), []);
    assert.ok(server.calls.every((c) => !JSON.stringify([c.url, c.fields]).includes('Password123')));
});

test('a name typed later takes the tick away', () => {
    type('fieldPass', 'Slabeusz-2026!');
    assert.ok(ticked().includes('reqCommon'));
    type('fieldLocal', 'slabeusz');
    assert.ok(!ticked().includes('reqCommon'));
    type('fieldLocal', 'marta');
    assert.ok(ticked().includes('reqCommon'));
});
