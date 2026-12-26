import test from 'node:test';
import assert from 'node:assert/strict';
import { panel } from './panel.mjs';

const units = (forever) => ['m', 'h', 'd', 'w', ...(forever ? ['forever'] : [])].map((u) => `<option value="${u}">${u}</option>`).join('');
const jail = (name) => `<input type="checkbox" name="f2b_${name}_enabled" checked><input name="f2b_${name}_maxretry"><input name="f2b_${name}_findtime"><select name="f2b_${name}_findtime_unit" data-f2b-unit>${units()}</select>`
    + `<input name="f2b_${name}_bantime"><select name="f2b_${name}_bantime_unit" data-f2b-unit>${units(true)}</select><p data-f2b-summary="${name}"></p>`;
const { document } = panel({
    html: `<form data-f2b-form>${jail('default')}${jail('dovecot')}</form>`,
    strings: {
        'f2b.summary': ':after :within :ban', 'f2b.off': 'wyłączona', 'f2b.after.one': 'po :n błędzie', 'f2b.after.few': 'po :n błędach', 'f2b.after.many': 'po :n błędach',
        'f2b.within.m.one': 'w minutę', 'f2b.within.m.few': 'w :n minuty', 'f2b.within.m.many': 'w :n minut', 'f2b.ban.h.one': 'na godzinę', 'f2b.ban.h.few': 'na :n godziny', 'f2b.ban.h.many': 'na :n godzin', 'f2b.ban.forever': 'na stałe',
    },
});
const { syncF2b } = await import('../../assets/panel/jails.js');
const form = document.querySelector('[data-f2b-form]');
const say = (values) => {
    for (const [name, v] of Object.entries(values)) { const el = form.elements.namedItem('f2b_' + name); if (typeof v === 'boolean') el.checked = v; else el.value = v; }
    syncF2b(form);
    return document.querySelector('[data-f2b-summary="dovecot"]').textContent;
};

test('one sentence from the fields of a jail', () => {
    assert.equal(say({ dovecot_maxretry: '3', dovecot_findtime: '10', dovecot_findtime_unit: 'm', dovecot_bantime: '2', dovecot_bantime_unit: 'h' }), 'po 3 błędach w 10 minut na 2 godziny');
    assert.equal(say({ dovecot_maxretry: '1', dovecot_findtime: '1', dovecot_bantime: '1' }), 'po 1 błędzie w minutę na godzinę');
});

test('a permanent ban hides the number', () => {
    assert.equal(say({ dovecot_bantime_unit: 'forever' }), 'po 1 błędzie w minutę na stałe');
    assert.equal(form.elements.namedItem('f2b_dovecot_bantime').hidden, true);
});

test('an empty field takes the general value, a value nobody knows gives no sentence', () => {
    assert.equal(say({ dovecot_maxretry: '', default_maxretry: '5' }), 'po 5 błędach w minutę na stałe');
    assert.equal(say({ default_maxretry: '' }), '');
    assert.equal(document.querySelector('[data-f2b-summary="dovecot"]').hidden, true);
});

test('a jail that is off says so', () => { assert.equal(say({ dovecot_enabled: false }), 'wyłączona'); });
