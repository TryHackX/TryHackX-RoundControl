(function () {
    'use strict';

    const I18N = (function () {
        try { return JSON.parse(document.getElementById('i18n-data').textContent) || {}; } catch (e) { return {}; }
    })();

    function t(key, params) {
        const dict = I18N.strings || {};
        let s = Object.prototype.hasOwnProperty.call(dict, key) ? String(dict[key]) : key;
        if (params) {
            Object.keys(params).sort((a, b) => b.length - a.length).forEach((k) => {
                s = s.split(':' + k).join(String(params[k]));
            });
        }
        return s;
    }

    const $ = (id) => document.getElementById(id);
    const cfg = document.body.dataset;
    const CAPTCHA = cfg.captcha || '';
    const CAPTCHA_WIDGET = CAPTCHA !== '' && CAPTCHA !== 'recaptcha_v3';
    const PWD = {
        len: parseInt(cfg.pwdMin, 10) || 0,
        upper: parseInt(cfg.pwdUpper, 10) || 0,
        digit: parseInt(cfg.pwdDigit, 10) || 0,
        spec: parseInt(cfg.pwdSpec, 10) || 0,
        list: cfg.pwdList || ''
    };
    const REDUCED = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const STEP_MS = REDUCED ? 0 : 420;
    const STEPS = ['step-choice', 'step-dynamic', 'step-identity'];

    const flow = { email: '', choiceKey: '' };
    let csrf = cfg.csrf || '';
    let commonPasswords = null;
    let captchaBlocked = false;

    function tfetch(url, opts) {
        const ctl = new AbortController();
        const timer = setTimeout(() => ctl.abort(), 30000);
        return fetch(url, Object.assign({ signal: ctl.signal }, opts)).finally(() => clearTimeout(timer));
    }

    function readJson(r) {
        return r.json().catch(() => ({ ok: false, msg: t('net.bad_response', { status: r.status }) }));
    }

    function send(fd) {
        fd.set('_csrf', csrf);
        return tfetch('portal.php', {
            method: 'POST', body: fd, credentials: 'same-origin',
            headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' }
        }).then(readJson);
    }

    function post(data) {
        const fd = data instanceof FormData ? data : new FormData();
        if (!(data instanceof FormData)) {
            Object.keys(data).forEach((k) => fd.append(k, data[k]));
        }
        return send(fd).then((res) => {
            if (!res.csrf) return res;
            csrf = res.csrf;
            return send(fd);
        });
    }

    function resetCaptcha(form) {
        const box = CAPTCHA_WIDGET && form ? form.querySelector('.captcha-box') : null;
        if (!box) return;
        try {
            if (CAPTCHA === 'recaptcha') {
                const i = Array.prototype.indexOf.call(document.querySelectorAll('.g-recaptcha'), box.querySelector('.g-recaptcha'));
                if (window.grecaptcha && i > -1) window.grecaptcha.reset(i);
            } else if (CAPTCHA === 'turnstile') {
                const el = box.querySelector('.cf-turnstile');
                if (window.turnstile && el) window.turnstile.reset(el);
            } else if (CAPTCHA === 'hcaptcha') {
                const frame = box.querySelector('iframe[data-hcaptcha-widget-id]');
                if (window.hcaptcha && frame) window.hcaptcha.reset(frame.getAttribute('data-hcaptcha-widget-id'));
            }
        } catch (e) {
            return;
        }
    }

    function captchaLoaded() {
        return Boolean({ recaptcha: window.grecaptcha, recaptcha_v3: window.grecaptcha, turnstile: window.turnstile, hcaptcha: window.hcaptcha }[CAPTCHA]);
    }

    function watchCaptcha() {
        if (CAPTCHA === '') return;
        const check = () => setTimeout(() => {
            if (captchaLoaded()) return;
            captchaBlocked = true;
            document.querySelectorAll('.captcha-blocked').forEach((el) => {
                el.textContent = t('captcha.blocked', { provider: cfg.captchaName });
                el.hidden = false;
            });
            document.querySelectorAll('.captcha-container').forEach((el) => { el.hidden = true; });
        }, 5000);
        if (document.readyState === 'complete') check();
        else window.addEventListener('load', check);
    }

    function captchaError(kind) {
        return Object.assign(new Error('captcha'), { captcha: kind });
    }

    function captchaToken(action, form) {
        if (CAPTCHA === '') return Promise.resolve('');
        if (captchaBlocked && !captchaLoaded()) return Promise.reject(captchaError('blocked'));
        if (CAPTCHA_WIDGET) {
            const field = form && form.querySelector('[name="g-recaptcha-response"], [name="cf-turnstile-response"], [name="h-captcha-response"]');
            return !form || (field && field.value) ? Promise.resolve('') : Promise.reject(captchaError(captchaLoaded() ? 'tick' : 'blocked'));
        }
        return new Promise((res, rej) => {
            if (!window.grecaptcha || typeof window.grecaptcha.ready !== 'function') { rej(captchaError('blocked')); return; }
            const timer = setTimeout(() => rej(captchaError('failed')), 15000);
            window.grecaptcha.ready(() => {
                try {
                    window.grecaptcha.execute(cfg.captchaKey, { action: action }).then(
                        (tok) => { clearTimeout(timer); if (tok) res(tok); else rej(captchaError('failed')); },
                        () => { clearTimeout(timer); rej(captchaError('failed')); }
                    );
                } catch (e) { clearTimeout(timer); rej(captchaError('failed')); }
            });
        });
    }

    function postChecked(data, action, form) {
        return captchaToken(action, form).then((token) => {
            const fd = data instanceof FormData ? data : new FormData();
            if (!(data instanceof FormData)) Object.keys(data).forEach((k) => fd.append(k, data[k]));
            if (token) fd.set('captcha_token', token);
            return post(fd);
        });
    }

    function failText(err) {
        return err && err.captcha ? t('captcha.' + err.captcha, { provider: cfg.captchaName }) : t('net.offline');
    }

    function showMessage(msg, type, boxId) {
        const el = $(boxId || 'global-message');
        if (!el) return;
        el.querySelector('.msg-inner').textContent = msg;
        el.classList.remove('msg-err', 'msg-ok');
        el.classList.add(type === 'success' ? 'msg-ok' : 'msg-err', 'is-open');
    }

    function clearMessage(boxId) {
        const el = $(boxId || 'global-message');
        if (el) el.classList.remove('is-open');
    }

    function busy(btn, on, label) {
        if (!btn) return;
        if (on) {
            if (btn.dataset.busy === '1') return;
            btn.dataset.busy = '1';
            btn.dataset.label = btn.innerHTML;
            btn.style.minWidth = btn.offsetWidth + 'px';
            btn.disabled = true;
            btn.setAttribute('aria-busy', 'true');
            btn.innerHTML = '<span class="spinner" aria-hidden="true"></span> ';
            btn.append(label || t('checking'));
        } else if (btn.dataset.busy === '1') {
            btn.innerHTML = btn.dataset.label;
            btn.disabled = false;
            btn.removeAttribute('aria-busy');
            btn.style.minWidth = '';
            delete btn.dataset.busy;
        }
    }

    function hint(id, text) {
        const el = $(id);
        if (!el) return;
        el.textContent = text || '';
        el.classList.toggle('is-on', !!text);
    }

    function visibleStep() {
        return STEPS.filter((id) => $(id) && !$(id).hidden)[0] || 'step-identity';
    }

    function animateStep(currentId, nextId) {
        return new Promise((resolve) => {
            const current = $(currentId);
            const next = $(nextId);
            if (current === next) { resolve(); return; }
            const card = current.closest('.card');
            const links = $('loginLinks');
            const from = card.offsetHeight;
            if (!REDUCED) {
                card.style.height = from + 'px';
                card.classList.add('card-h-anim');
            }
            current.classList.add('step-leaving');
            current.setAttribute('aria-hidden', 'true');
            if (links) links.hidden = nextId !== 'step-identity';
            next.classList.add('step-enter');
            next.hidden = false;
            next.removeAttribute('aria-hidden');
            if (!REDUCED) {
                card.style.height = 'auto';
                const to = card.offsetHeight;
                card.style.height = from + 'px';
                void card.offsetWidth;
                card.style.height = to + 'px';
            }
            void next.offsetWidth;
            next.classList.remove('step-enter');
            setTimeout(() => {
                current.classList.remove('step-leaving');
                current.hidden = true;
                current.removeAttribute('aria-hidden');
                card.classList.remove('card-h-anim');
                card.style.height = '';
                resolve();
            }, STEP_MS);
        });
    }

    function focusLater(id) {
        const el = id && $(id);
        if (el && !el.disabled) el.focus({ preventScroll: true });
    }

    function remember(step) {
        if (!history.state || history.state.step !== step) history.pushState({ step: step }, '');
    }

    function checkIdentity(form) {
        clearMessage();
        const email = ($('inpEmail').value || '').trim();
        if (!email) { showMessage(t('login.email_required'), 'error'); $('inpEmail').focus(); return; }
        const btn = form.querySelector('button[type="submit"]');
        busy(btn, true);
        postChecked(new FormData(form), 'login', form).then((data) => {
            if (!data.ok) {
                showMessage(data.msg, 'error');
                resetCaptcha(form);
                return;
            }
            flow.email = data.email || email.toLowerCase();
            $('step-dynamic').innerHTML = data.html;
            remember('password');
            animateStep('step-identity', 'step-dynamic').then(() => focusLater(data.focus_id));
        }).catch((err) => showMessage(failText(err), 'error')).finally(() => busy(btn, false));
    }

    function atLeast(ms, promise) {
        return Promise.all([promise, new Promise((r) => setTimeout(r, REDUCED ? 0 : ms))]).then((all) => all[0]);
    }

    function withTimezone(fd) {
        try { fd.set('_timezone', Intl.DateTimeFormat().resolvedOptions().timeZone || ''); } catch (e) { fd.delete('_timezone'); }
        return fd;
    }

    function openLabel(url) {
        return t(/(^|\/)panel\/|\/portal\.php\?enter=/.test(url) ? 'open.panel' : 'open.mail');
    }

    function handOff(btn, url) {
        const label = openLabel(url);
        if (btn) {
            btn.classList.add('is-success');
            btn.innerHTML = '<span class="spinner" aria-hidden="true"></span> ';
            btn.append(label);
            const form = btn.closest('form');
            if (form) {
                form.classList.add('is-leaving');
                form.querySelectorAll('input, button').forEach((el) => { el.disabled = true; });
            }
        }
        hint('choiceLive', label);
        window.location.href = url;
    }

    function showStep(data, step) {
        const next = step === 'choose' ? 'step-choice' : 'step-dynamic';
        const from = visibleStep();
        if (from === next) {
            $(next).innerHTML = data.html;
            focusLater(data.focus_id);
            return;
        }
        $(next).innerHTML = data.html;
        $(next).querySelectorAll('.service-card[disabled]').forEach((el) => { el.dataset.disabled = '1'; });
        animateStep(from, next).then(() => focusLater(data.focus_id));
    }

    function handleLogin(form) {
        clearMessage();
        hint('loginHint', '');
        const btn = form.querySelector('button[type="submit"]');
        const pass = form.querySelector('[name="password"]');
        if (!pass.value) { hint('loginHint', t('login.password_required')); pass.focus(); return; }
        busy(btn, true);
        atLeast(450, post(withTimezone(new FormData(form)))).then((data) => {
            if (data.ok && data.redirect) { handOff(btn, data.redirect); return; }
            busy(btn, false);
            if (data.ok && data.step) {
                flow.choiceKey = data.choice_key || '';
                showStep(data, data.step);
            } else if (data.reset) {
                retryOrBack(data.msg, pass);
            } else {
                hint('loginHint', data.msg);
            }
        }).catch(() => {
            busy(btn, false);
            hint('loginHint', t('net.offline'));
        });
    }

    function handleCode(form) {
        hint('codeHint', '');
        const btn = form.querySelector('button[type="submit"]');
        const field = form.querySelector('[name="code"]');
        if (!field.value.trim()) { hint('codeHint', t('login.code_required')); field.focus(); return; }
        busy(btn, true);
        atLeast(450, post(new FormData(form))).then((data) => {
            if (data.ok && data.redirect) { handOff(btn, data.redirect); return; }
            busy(btn, false);
            if (data.reset) {
                goBack(true, true).then(() => showMessage(data.msg, 'error'));
            } else {
                hint('codeHint', data.msg);
                field.value = '';
                field.focus({ preventScroll: true });
            }
        }).catch(() => {
            busy(btn, false);
            hint('codeHint', t('net.offline'));
        });
    }

    function retryOrBack(msg, pass) {
        const back = (text) => goBack(true).then(() => showMessage(text, 'error'));
        if (CAPTCHA_WIDGET || !flow.email) { back(msg); return; }
        postChecked({ ajax_action: 'check_identity', email: flow.email }, 'login', null).then((data) => {
            if (!data.ok) { back(data.msg || msg); return; }
            pass.value = '';
            pass.focus({ preventScroll: true });
            hint('loginHint', msg);
            const field = pass.closest('.pwd-field');
            if (field && !REDUCED) { field.classList.remove('shake'); void field.offsetWidth; field.classList.add('shake'); }
        }).catch(() => back(msg));
    }

    function chooseTarget(tile) {
        const target = tile.dataset.target;
        const grid = tile.closest('.service-choices');
        const tiles = document.querySelectorAll('#step-choice .service-card');
        const undo = (msg) => {
            grid.classList.remove('is-choosing');
            tiles.forEach((el) => { el.disabled = el.dataset.disabled === '1'; });
            tile.classList.remove('is-busy');
            tile.removeAttribute('aria-busy');
            hint('choiceLive', '');
            hint('choiceHint', msg);
            tile.focus({ preventScroll: true });
        };
        hint('choiceHint', '');
        grid.classList.add('is-choosing');
        tiles.forEach((el) => { el.disabled = true; });
        tile.classList.add('is-busy');
        tile.setAttribute('aria-busy', 'true');
        hint('choiceLive', t(target === 'admin' ? 'open.panel' : 'open.mail'));
        const fd = new FormData();
        fd.set('ajax_action', 'choose_target');
        fd.set('target', target);
        fd.set('key', target === 'webmail' ? flow.choiceKey : '');
        atLeast(450, post(withTimezone(fd))).then((data) => {
            flow.choiceKey = '';
            if (data.ok && data.redirect) { window.location.href = data.redirect; return; }
            if (data.ok && data.step) { showStep(data, data.step); return; }
            if (data.reset) goBack(true, true).then(() => showMessage(data.msg, 'error'));
            else undo(data.msg || t('error'));
        }).catch(() => undo(t('net.offline')));
    }

    function leaveFor(url, serverForgot) {
        const go = () => { window.location.href = url + (serverForgot ? '?expired=1' : ''); return new Promise(() => {}); };
        return serverForgot ? go() : post({ ajax_action: 'cancel_login' }).then(go, go);
    }

    function goBack(keepMessage, serverForgot) {
        if (cfg.signIn) return leaveFor(cfg.signIn, serverForgot);
        if (!keepMessage) clearMessage();
        resetCaptcha($('form-identity'));
        flow.choiceKey = '';
        if (!serverForgot) post({ ajax_action: 'cancel_login' }).catch(() => {});
        if (history.state && history.state.step === 'password') history.replaceState({ step: 'identity' }, '');
        return animateStep(visibleStep(), 'step-identity').then(() => {
            ['step-dynamic', 'step-choice'].forEach((id) => { $(id).innerHTML = ''; $(id).hidden = true; });
            const inp = $('inpEmail');
            inp.focus({ preventScroll: true });
            inp.select();
        });
    }

    function pressBack() {
        if (history.state && history.state.step === 'password') history.back();
        else goBack(false);
    }

    function policyScore(val) {
        return [
            [PWD.len, Array.from(val).length >= PWD.len, 'reqLen'],
            [PWD.upper, /\p{Lu}/u.test(val), 'reqUp'],
            [PWD.digit, /\d/.test(val), 'reqDig'],
            [PWD.spec, /[^a-zA-Z0-9]/.test(val), 'reqSpec']
        ].filter((r) => r[0]);
    }

    function notCommon(val) {
        return commonPasswords !== null && window.PasswordCheck.safe(val, $('fieldLocal').value.trim(), $('fieldDomain').value, commonPasswords);
    }

    function resetRegistration(form) {
        form.reset();
        const bar = $('pwdBar');
        if (bar) { bar.style.width = '0%'; bar.style.backgroundColor = ''; }
        document.querySelectorAll('.pwd-reqs li').forEach((li) => li.classList.remove('valid'));
        ['pass-match-status', 'availability-status'].forEach((id) => { const el = $(id); el.className = ''; el.textContent = ''; });
        clearMessage('register-message');
        resetCaptcha(form);
    }

    function registrationProblem(form) {
        const local = form.querySelector('[name="local"]');
        const pass = form.querySelector('[name="password"]');
        const pass2 = form.querySelector('[name="password2"]');
        const rules = form.querySelector('[name="rules"]');
        if (!local.value.trim()) return [local, t('register.name_required')];
        if (!validLocal(local.value.trim())) return [local, t('register.invalid_chars')];
        if (policyScore(pass.value).some((r) => !r[1])) return [pass, t('register.policy')];
        if (pass.value !== pass2.value) return [pass2, t('pwd.mismatch')];
        if (rules && !rules.checked) return [rules, t('register.rules_required')];
        return null;
    }

    function handleRegister(form) {
        clearMessage('register-message');
        clearMessage();
        const problem = registrationProblem(form);
        if (problem) {
            showMessage(problem[1], 'error', 'register-message');
            problem[0].focus();
            return;
        }
        const btn = form.querySelector('button[type="submit"]');
        busy(btn, true, t('register.creating'));
        const fd = new FormData(form);
        fd.append('ajax_action', 'register');
        const made = (form.querySelector('[name="local"]').value.trim() + '@' + form.querySelector('[name="domain"]').value).toLowerCase();
        postChecked(fd, 'register', form).then((data) => {
            if (!data.ok) {
                showMessage(data.msg, 'error', 'register-message');
                resetCaptcha(form);
                return;
            }
            resetRegistration(form);
            if (!data.waiting) $('inpEmail').value = made;
            leaveRegister();
            setTimeout(() => showMessage(data.waiting ? data.msg : t('register.done', { msg: data.msg }), 'success'), REDUCED ? 0 : 60);
        }).catch((err) => {
            showMessage(failText(err), 'error', 'register-message');
            if (!err || !err.captcha) resetCaptcha(form);
        }).finally(() => busy(btn, false));
    }

    function switchView(view) {
        const login = $('card-login');
        const reg = $('card-register');
        if (!reg) return;
        const entering = view === 'register' ? reg : login;
        const leaving = view === 'register' ? login : reg;
        if (entering.classList.contains('active')) return;
        leaving.classList.remove('active');
        leaving.classList.add('leaving');
        leaving.inert = true;
        entering.classList.remove('leaving');
        entering.classList.add('active');
        entering.inert = false;
        setTimeout(() => leaving.classList.remove('leaving'), REDUCED ? 0 : 500);
        const first = view === 'register' ? $('fieldLocal') : (visibleStep() === 'step-identity' ? $('inpEmail') : null);
        if (first) setTimeout(() => first.focus({ preventScroll: true }), REDUCED ? 0 : 350);
    }

    function leaveRegister() {
        if (history.state && history.state.step === 'register') history.back();
        else switchView('login');
    }

    function validLocal(local) {
        return /^[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?$/i.test(local) && local.indexOf('..') === -1;
    }

    function initAvailability(field, domain) {
        const box = $('availability-status');
        let timer;
        let seq = 0;
        const say = (text, cls) => { box.textContent = text; box.className = cls ? cls + ' show' : ''; };
        const check = () => {
            const my = ++seq;
            const local = field.value.trim();
            if (!local) { say('', ''); return; }
            if (!validLocal(local)) { say(t('register.invalid_chars'), 'status-bad'); return; }
            say(t('checking'), 'status-load');
            post({ ajax_action: 'check_availability', local: local, domain: domain.value }).then((data) => {
                if (my !== seq) return;
                say(data.msg || t('error'), data.ok && data.status === 'free' ? 'status-ok' : 'status-bad');
            }).catch(() => { if (my === seq) say(t('net.offline_short'), 'status-bad'); });
        };
        field.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(check, 500); });
        domain.addEventListener('change', check);
    }

    function initPasswords(pass, pass2) {
        const bar = $('pwdBar');
        const match = $('pass-match-status');
        let timer;
        const showRules = () => {
            const rules = policyScore(pass.value);
            if (commonPasswords !== null) rules.push([1, notCommon(pass.value), 'reqCommon']);
            const good = rules.filter((r) => r[1]).length;
            rules.forEach((r) => { const el = $(r[2]); if (el) el.classList.toggle('valid', r[1]); });
            const pct = rules.length ? (good / rules.length) * 100 : 100;
            bar.style.width = pct + '%';
            bar.style.backgroundColor = 'var(' + (pct < 40 ? '--status-error' : pct < 80 ? '--status-warning' : '--status-success') + ')';
        };
        pass.addEventListener('input', showRules);
        if (PWD.list && window.PasswordCheck) {
            let asked = false;
            const loadList = () => {
                if (asked) return;
                asked = true;
                tfetch(PWD.list).then((r) => (r.ok ? r.text() : Promise.reject(new Error('list')))).then((text) => {
                    commonPasswords = window.PasswordCheck.list(text);
                    if (pass.value !== '') showRules();
                }).catch(() => { asked = false; });
            };
            ['focus', 'input'].forEach((type) => pass.addEventListener(type, loadList));
            [$('fieldLocal'), $('fieldDomain')].forEach((el) => el.addEventListener(el.tagName === 'SELECT' ? 'change' : 'input', () => { if (pass.value !== '') showRules(); }));
        }
        const checkMatch = () => {
            const same = pass.value === pass2.value;
            match.textContent = pass2.value ? t(same ? 'pwd.match' : 'pwd.mismatch') : '';
            match.className = pass2.value ? (same ? 'status-ok show' : 'status-bad show') : '';
        };
        [pass, pass2].forEach((el) => el.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(checkMatch, 300); }));
    }

    function togglePassword(btn) {
        const inp = $(btn.dataset.for);
        if (!inp) return;
        const show = inp.type === 'password';
        inp.type = show ? 'text' : 'password';
        btn.setAttribute('aria-pressed', show ? 'true' : 'false');
        btn.classList.toggle('is-on', show);
        inp.focus({ preventScroll: true });
    }

    function copyValue(btn) {
        const done = () => {
            const old = btn.textContent;
            btn.textContent = t('copied');
            hint('copyLive', t('copied'));
            setTimeout(() => { btn.textContent = old; hint('copyLive', ''); }, 1600);
        };
        if (navigator.clipboard) navigator.clipboard.writeText(btn.dataset.copy).then(done, () => {});
    }

    function capsLock(e) {
        if (!e.getModifierState || e.target.id !== 'inpPassword') return;
        const on = e.getModifierState('CapsLock');
        const el = $('loginHint');
        if (!el) return;
        if (on && !el.textContent) { hint('loginHint', t('login.caps_lock')); el.dataset.caps = '1'; }
        else if (!on && el.dataset.caps === '1') { hint('loginHint', ''); delete el.dataset.caps; }
    }

    document.addEventListener('submit', (e) => {
        const f = e.target;
        const run = f.id === 'form-identity' ? checkIdentity
            : f.id === 'form-register' ? handleRegister
                : f.matches('[data-form="login"]') ? handleLogin
                    : f.matches('[data-form="code"]') ? handleCode : null;
        if (run) { e.preventDefault(); run(f); }
    });

    document.addEventListener('click', (e) => {
        document.querySelectorAll('.lang-switch[open]').forEach((d) => { if (!d.contains(e.target)) d.open = false; });
        const el = e.target.closest('[data-action]');
        if (!el || el.disabled) return;
        const act = {
            'back': pressBack,
            'switch': () => { if (el.dataset.view === 'register') { remember('register'); switchView('register'); } else leaveRegister(); },
            'toggle-pwd': () => togglePassword(el),
            'choose': () => chooseTarget(el),
            'copy': () => copyValue(el)
        }[el.dataset.action];
        if (act) { e.preventDefault(); act(); }
    });

    document.addEventListener('keydown', (e) => {
        const tile = e.target.closest && e.target.closest('.service-card');
        if (tile && ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].indexOf(e.key) !== -1) {
            const all = Array.from(document.querySelectorAll('#step-choice .service-card')).filter((el) => !el.disabled);
            const step = e.key === 'ArrowLeft' || e.key === 'ArrowUp' ? all.length - 1 : 1;
            e.preventDefault();
            all[(all.indexOf(tile) + step) % all.length].focus();
            return;
        }
        if (e.key === 'Escape') {
            const open = document.querySelector('.lang-switch[open]');
            if (open) { open.open = false; open.querySelector('summary').focus(); }
            else if ($('auth-flow') && visibleStep() !== 'step-identity') pressBack();
        }
        capsLock(e);
    });
    document.addEventListener('keyup', capsLock);

    window.addEventListener('popstate', (e) => {
        const step = e.state && e.state.step;
        if (!$('auth-flow')) return;
        if (step === 'register') { switchView('register'); return; }
        switchView('login');
        if (step !== 'password' && visibleStep() !== 'step-identity') goBack(false);
        else if (step === 'password' && visibleStep() === 'step-identity') history.replaceState({ step: 'identity' }, '');
    });

    if (CAPTCHA_WIDGET) {
        const fit = () => document.querySelectorAll('.captcha-box').forEach((box) => {
            const w = parseInt(box.dataset.w, 10) || 302;
            const avail = box.parentElement ? box.parentElement.clientWidth : w;
            box.style.setProperty('--rc-scale', (avail > 0 ? Math.min(1, avail / w) : 1).toFixed(3));
        });
        fit();
        window.addEventListener('resize', fit);
    }
    watchCaptcha();
    if (visibleStep() === 'step-dynamic') focusLater('inpCode');
    if ($('fieldLocal')) initAvailability($('fieldLocal'), $('fieldDomain'));
    if ($('fieldPass')) initPasswords($('fieldPass'), $('fieldPass2'));
})();
