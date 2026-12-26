import test from 'node:test';
import assert from 'node:assert/strict';
import { later } from './dom.mjs';
import { panel } from './panel.mjs';

const { document, server, $ } = panel({
    tab: 'settings',
    html: '<textarea id="empty"></textarea><button type="button" id="b1" data-action="sample-text" data-for="empty" data-text="Zasady\nWzór">wstaw</button>'
        + '<textarea id="full">Moje zasady</textarea><button type="button" id="b2" data-action="sample-text" data-for="full" data-text="Wzór">wstaw</button>',
});
server.answer = () => ({ ok: true });
await import('../../assets/panel/main.js');
await later(5);

test('the sample fills an empty field and never what somebody wrote', () => {
    $('b1').click();
    $('b2').click();
    assert.deepEqual([$('empty').value, $('full').value], ['Zasady\nWzór', 'Moje zasady']);
    assert.deepEqual([$('b1').hidden, $('b2').hidden], [true, true]);
    assert.equal(document.activeElement, $('full'));
});
