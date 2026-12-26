import { t, $, esc, addOption } from './core.js';
import { markRowFocus, restoreRowFocus } from './modal.js';
import { keepTabInLinks } from './tabs.js';

var REASONS = {
    empty: t('lang.dropped.empty'), unknown_key: t('lang.dropped.unknown_key'), not_string: t('lang.dropped.not_string'),
    unsafe_value: t('lang.dropped.unsafe_value'), missing_param: t('lang.dropped.missing_param')
};

function keyList(title, map) {
    var keys = Object.keys(map || {});
    if (!keys.length) return '';
    return '<details open><summary>' + esc(t(title, { n: keys.length })) + '</summary><ul>' + keys.map(function (k) {
        return '<li><code>' + esc(k) + '</code> ' + esc(REASONS[map[k]] || map[k]) + '</li>';
    }).join('') + '</ul></details>';
}

function keysBox() {
    var box = $('langKeys');
    if (box) return box;
    box = document.createElement('div');
    box.id = 'langKeys';
    box.className = 'lang-keys';
    $('lang-rows').closest('.settings-card-body').appendChild(box);
    return box;
}

function showKeys(data) {
    var box = keysBox();
    box.innerHTML = keyList('lang.dropped.title', data.dropped) + keyList('lang.warnings.title', data.warnings);
    box.hidden = !box.innerHTML;
}

export function afterLangOp(form, d) {
    var data = d.data || {};
    if (typeof data.languages_html !== 'string') return;
    var rows = $('lang-rows');
    var mark = markRowFocus(rows, 'data-code', form && rows.contains(form) ? form.querySelector('[type="submit"]') : null);
    rows.innerHTML = data.languages_html;
    restoreRowFocus(rows, mark, 'data-code', null);
    if (typeof data.lang_switch_html === 'string') {
        $('langSwitchSlot').innerHTML = data.lang_switch_html;
        keepTabInLinks();
    }
    var from = $('lang_dup_from'), sources = data.lang_sources;
    if (from && Array.isArray(sources)) {
        var keep = from.value;
        from.innerHTML = '';
        sources.forEach(function (o) { addOption(from, o[0], o[1], o[0] === keep); });
    }
    showKeys(data);
    if (d.ok && form && form.hasAttribute('data-reset-on-success')) form.reset();
}

export function startLangSwitch() {
    document.addEventListener('keydown', function (e) {
        var open = e.key === 'Escape' && document.querySelector('.lang-switch[open]');
        if (open) { open.open = false; open.querySelector('summary').focus(); }
    });
    document.addEventListener('click', function (e) {
        document.querySelectorAll('.lang-switch[open]').forEach(function (d) { if (!d.contains(e.target)) d.open = false; });
    });
}
