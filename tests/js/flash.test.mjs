import test from 'node:test';
import assert from 'node:assert/strict';
import { panel } from './panel.mjs';

const { document, timers, flashes, $ } = panel({ html: '<div class="settings-card"><form id="one"></form></div>' });
const { report, toast } = await import('../../assets/panel/flash.js');
const times = (fn) => { timers.length = 0; fn(); return timers.filter((ms) => ms > 1000); };

test('a success leaves after the time needed to read it, an error waits for the person', () => {
    assert.deepEqual(times(() => toast('ok', 'zapisano')), [6000]);
    assert.deepEqual(times(() => toast('ok', 'x'.repeat(160))), [12000]);
    assert.deepEqual(times(() => toast('ok', 'x'.repeat(2000))), [30000]);
    assert.deepEqual(times(() => toast('err', 'nie zapisano')), []);
    assert.deepEqual(times(() => report({ msg: 'zapisano, ale…', keep: true })), []);
});

test('a new answer replaces the old one of the same form', () => {
    const texts = () => document.querySelectorAll('.flash-host .flash:not(.is-leaving) .flash-text').map((e) => e.textContent);
    report({ msg: '', error: 'zła liczba' }, $('one'));
    assert.deepEqual(texts(), ['zła liczba']);
    report({ msg: 'zapisano', error: '' }, $('one'));
    assert.deepEqual(texts(), ['zapisano']);
    assert.equal(flashes().includes('zła liczba'), false);
});
