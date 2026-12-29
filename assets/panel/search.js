import { REDUCED } from './core.js';

var clearing = { timer: null, input: null };

export function syncAdvClear(input) {
    var btn = document.querySelector('[data-adv-clear="' + input.id + '"]');
    if (btn) btn.hidden = !input.value;
}

function advClearStop() {
    clearTimeout(clearing.timer);
    if (clearing.input) clearing.input.classList.remove('adv-clearing');
    clearing = { timer: null, input: null };
}

function typed(input) { input.dispatchEvent(new Event('input', { bubbles: true })); }

function advClearTick(input, delay) {
    if (!input.value) { advClearStop(); input.focus({ preventScroll: true }); return; }
    input.value = input.value.slice(0, -1);
    typed(input);
    clearing.timer = setTimeout(function () { advClearTick(input, Math.max(12, Math.floor(delay * 0.70))); }, delay);
}

export function advClearStart(input) {
    if (!input) return;
    advClearStop();
    if (REDUCED) { input.value = ''; typed(input); input.focus(); return; }
    clearing.input = input;
    input.classList.add('adv-clearing');
    advClearTick(input, 90);
}
