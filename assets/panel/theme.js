import { $, body } from './core.js';

function saveTheme(light) {
    var path = location.pathname.replace(/[^/]*$/, '') || '/';
    document.cookie = 'mp_theme=' + (light ? 'light' : 'dark') + '; path=' + path + '; max-age=31536000; SameSite=Lax' +
        (location.protocol === 'https:' ? '; Secure' : '');
}

export function toggleTheme() {
    var light = body.classList.contains('dark-mode');
    body.classList.toggle('dark-mode', !light);
    $('themeIcon').className = light ? 'ri-sun-line' : 'ri-moon-line';
    $('themeToggle').setAttribute('aria-pressed', light ? 'true' : 'false');
    saveTheme(light);
}
