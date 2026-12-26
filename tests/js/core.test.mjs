import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './dom.mjs';

page('', { strings: { 'usage.msgs.one': ':n wiadomość', 'usage.msgs.few': ':n wiadomości (2-4)', 'usage.msgs.many': ':n wiadomości', two: ':n of :name' } });
const { t, plural, esc, escAttr } = await import('../../assets/panel/core.js');
page('', { lang: 'en', strings: { 'usage.msgs.one': ':n message', 'usage.msgs.few': 'never', 'usage.msgs.many': ':n messages' } });
const english = await import('../../assets/panel/core.js?en');

test('parameters: the longest name first, a missing key shows itself', () => {
    assert.equal(t('two', { n: 1, name: 'x' }), '1 of x');
    assert.equal(t('no.such.key'), 'no.such.key');
    assert.equal(t('toString'), 'toString');
});

test('Polish plural forms', () => {
    const form = (n) => plural(n, 'usage.msgs').replace(/^\d+ /, '');
    assert.deepEqual([1].map(form), ['wiadomość']);
    for (const n of [2, 3, 4, 22, 34, 102]) assert.equal(form(n), 'wiadomości (2-4)', String(n));
    for (const n of [0, 5, 11, 12, 14, 21, 25, 112]) assert.equal(form(n), 'wiadomości', String(n));
});

test('English plural forms', () => {
    assert.deepEqual([0, 1, 2, 5, 21].map((n) => english.plural(n, 'usage.msgs')), ['0 messages', '1 message', '2 messages', '5 messages', '21 messages']);
});

test('text put into HTML is escaped', () => {
    assert.equal(esc('<img src=x>&'), '&lt;img src=x&gt;&amp;');
    assert.equal(esc(null), '');
    assert.equal(escAttr('a"b'), 'a&quot;b');
});
