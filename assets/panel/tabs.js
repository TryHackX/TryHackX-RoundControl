import { REDUCED } from './core.js';
import { currentTab, enterTab } from './lists.js';

function tabs() { return Array.prototype.slice.call(document.querySelectorAll('.tab[data-tab]')); }

export function showTab(id, focus) {
    var list = tabs();
    if (!list.some(function (el) { return el.dataset.tab === id; })) return;
    list.forEach(function (el) {
        var on = el.dataset.tab === id;
        el.classList.toggle('active', on);
        el.setAttribute('aria-selected', on ? 'true' : 'false');
        el.tabIndex = on ? 0 : -1;
        if (on && focus) el.focus();
        if (on && el.parentNode.scrollWidth > el.parentNode.clientWidth) {
            el.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: REDUCED ? 'auto' : 'smooth' });
        }
    });
    document.querySelectorAll('.tab-content').forEach(function (c) { c.classList.toggle('active', c.id === id); });
    try { history.replaceState(null, '', '?tab=' + id); } catch (e) {}
    enterTab(id);
    keepTabInLinks();
}

export function tabByKey(from, key) {
    var ids = tabs().map(function (el) { return el.dataset.tab; });
    var i = ids.indexOf(from.dataset.tab);
    var n = key === 'Home' ? 0 : key === 'End' ? ids.length - 1 : (i + (key === 'ArrowRight' ? 1 : ids.length - 1)) % ids.length;
    showTab(ids[n], true);
}

export function keepTabInLinks() {
    document.querySelectorAll('.lang-switch-list a').forEach(function (a) {
        var q = new URLSearchParams((a.getAttribute('href') || '').split('?')[1] || '');
        q.set('tab', currentTab());
        a.setAttribute('href', '?' + q);
    });
}

export function startTab() {
    var on = tabs().filter(function (el) { return el.classList.contains('active'); })[0], strip = on.parentNode;
    strip.scrollLeft += on.getBoundingClientRect().left - strip.getBoundingClientRect().left - 40;
    enterTab(on.dataset.tab);
    keepTabInLinks();
}
