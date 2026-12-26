import { t, plural, $, addOption } from './core.js';
import { ENDPOINT, getJSON } from './session.js';
import { setStat } from './lists.js';

var TEMP = 'panel-tempban';
var PERMA = 'panel-permaban';
var LABELS = {};
LABELS[TEMP] = ' ' + t('jail.temporary');
LABELS[PERMA] = ' ' + t('jail.permanent');

function fill(sel, jails, first) {
    var pick = jails.indexOf(sel.value) > -1 ? sel.value : first;
    sel.innerHTML = '';
    jails.forEach(function (j) { addOption(sel, j, j + (LABELS[j] || ''), j === pick); });
}

export function fillJails(jails) {
    var manual = jails.filter(function (j) { return j !== TEMP; });
    fill($('f2b_jail'), manual, 'recidive');
    fill($('mb_target_jail'), jails, PERMA);
    $('manual-ban').hidden = !manual.length;
}

export function f2bState(on, jails) {
    $('f2b-off').hidden = on;
    if (on && jails) fillJails(jails);
    if (!on) $('manual-ban').hidden = true;
}

export function loadF2b() {
    return getJSON(ENDPOINT + '?ajax_f2b=1', 45000).then(function (d) {
        if (!d.ok) return;
        f2bState(!!d.available, d.jails);
        if (typeof d.count === 'number') setStat('banned_ips', d.count);
    }).catch(function () {});
}

function field(form, jail, name) { return form.elements.namedItem('f2b_' + jail + '_' + name); }

function number(el) { return el && /^\d+$/.test(el.value.trim()) ? parseInt(el.value, 10) : 0; }

function span(form, jail, name) {
    var unit = field(form, jail, name + '_unit'), n = number(field(form, jail, name));
    if (!unit) return '';
    if (unit.value === 'forever') return t('f2b.ban.forever');
    var base = name === 'findtime' ? 'f2b.within.' : 'f2b.ban.';
    return n > 0 ? plural(n, base + unit.value) : '';
}

function sentence(form, jail) {
    var on = field(form, jail, 'enabled');
    if (on && !on.checked) return t('f2b.off');
    var own = function (find) { return find(jail) || find('default'); };
    var tries = own(function (j) { return number(field(form, j, 'maxretry')); });
    var within = own(function (j) { return span(form, j, 'findtime'); });
    var ban = own(function (j) { return span(form, j, 'bantime'); });
    return tries && within && ban ? t('f2b.summary', { after: plural(tries, 'f2b.after'), within: within, ban: ban }) : '';
}

export function syncF2b(form) {
    form.querySelectorAll('[data-f2b-unit]').forEach(function (unit) {
        var n = form.elements.namedItem(unit.name.slice(0, -5));
        n.hidden = unit.value === 'forever';
        n.required = !n.hidden && !n.disabled;
    });
    form.querySelectorAll('[data-f2b-summary]').forEach(function (el) {
        var text = sentence(form, el.dataset.f2bSummary);
        el.textContent = text;
        el.hidden = !text;
    });
}

export function startF2b() {
    var form = document.querySelector('[data-f2b-form]');
    if (form) syncF2b(form);
    return loadF2b();
}
