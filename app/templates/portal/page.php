<?php
declare(strict_types=1);

use App\I18n\Lang;
use App\Portal\PortalUi;
use App\Security\Password;
use App\Support\Html;

use function App\I18n\h;

/**
 * @var bool $panelOnly
 * @var string $code
 * @var string $signIn
 * @var bool $expired
 * @var bool $enabled
 * @var bool $approval
 * @var string[] $domains
 * @var string $oneDomain
 * @var bool $rules
 * @var string $csrf
 * @var ?array $captcha
 * @var array{min:int,upper:bool,digit:bool,spec:bool,common:bool} $pwd
 */
$widget = PortalUi::captcha($captcha);
?>
<!doctype html>
<html lang="<?= Html::e(Lang::current()) ?>">
<head>
    <?php PortalUi::head($panelOnly ? h('portal.panel.title') : h('portal.title')); ?>
    <?php if ($captcha): ?>
        <script src="<?= Html::e($captcha['script']) ?>" async defer></script>
    <?php endif; ?>
</head>
<body
    data-csrf="<?= Html::e($csrf) ?>"
    data-sign-in="<?= Html::e($signIn) ?>"
    data-captcha="<?= $captcha ? Html::e($captcha['provider']) : '' ?>"
    data-captcha-key="<?= $captcha ? Html::e($captcha['siteKey']) : '' ?>"
    data-captcha-name="<?= $captcha ? Html::e($captcha['name']) : '' ?>"
    data-pwd-min="<?= $pwd['min'] ?>"
    data-pwd-upper="<?= (int) $pwd['upper'] ?>"
    data-pwd-digit="<?= (int) $pwd['digit'] ?>"
    data-pwd-spec="<?= (int) $pwd['spec'] ?>"
    data-pwd-list="<?= $enabled && $pwd['common'] ? PortalUi::asset('common-passwords.txt') : '' ?>">

<?php $langSwitchClass = 'lang-switch--portal'; include __DIR__ . '/../partials/lang_switch.php'; ?>

<main class="scene">
    <section class="card active" id="card-login" aria-labelledby="loginTitle">
        <h1 id="loginTitle"><?= $panelOnly ? h('portal.panel.title') : h('portal.login.title') ?></h1>
        <noscript><div class="msg-box msg-err is-open"><div class="msg-inner"><?= h('portal.noscript') ?></div></div></noscript>
        <div id="global-message" class="msg-box<?= $expired ? ' msg-err is-open' : '' ?>" role="status" aria-live="polite"><div class="msg-inner"><?= $expired ? h('portal.err.choice_expired') : '' ?></div></div>

        <div id="auth-flow">
            <div id="step-identity"<?= $code !== '' ? ' hidden' : '' ?>>
                <p class="muted"><?= $panelOnly ? h('portal.panel.lead') : h('portal.login.lead') ?></p>
                <form id="form-identity" method="post" novalidate>
                    <input type="hidden" name="ajax_action" value="check_identity">
                    <label for="inpEmail"><?= h('portal.email') ?></label>
                    <input type="text" id="inpEmail" name="email" required inputmode="email"
                           autocapitalize="none" autocorrect="off" spellcheck="false"
                           placeholder="<?= $oneDomain !== '' ? h('portal.login.email_ph_domain', ['domain' => $oneDomain]) : h('portal.login.email_ph') ?>" autocomplete="username" autofocus>
                    <?= $widget ?>
                    <button type="submit" class="btn-action"><?= h('portal.login.next') ?></button>
                </form>
            </div>
            <div id="step-dynamic"<?= $code === '' ? ' hidden' : '' ?>><?= $code ?></div>
            <div id="step-choice" hidden></div>
        </div>

        <?php if (!$panelOnly): ?>
        <?php if (!$enabled): ?><p class="muted"><?= h('portal.reg.disabled_now') ?></p><?php endif; ?>
        <div class="card-links" id="loginLinks">
            <?php if ($enabled): ?>
                <button type="button" class="link-btn" data-action="switch" data-view="register"><?= h('portal.login.to_register') ?></button>
            <?php endif; ?>
            <a class="link-btn link-btn--quiet" href="portal.php?page=settings"><?= h('portal.settings.link') ?></a>
        </div>
        <?php endif; ?>
    </section>

    <?php if ($enabled): ?>
    <section class="card" id="card-register" aria-labelledby="registerTitle" inert>
        <h1 id="registerTitle"><?= h('portal.reg.title') ?></h1>
        <p class="muted"><?= $approval ? h('portal.reg.lead_approval') : h('portal.reg.lead') ?></p>

        <div id="register-message" class="msg-box" role="status" aria-live="polite"><div class="msg-inner"></div></div>

            <form id="form-register" method="post" autocomplete="off" novalidate>
                <label for="fieldLocal"><?= h('portal.email') ?></label>
                <div class="email-group">
                    <input type="text" name="local" id="fieldLocal" required autocapitalize="none" autocorrect="off" maxlength="64"
                           spellcheck="false" placeholder="<?= h('portal.reg.local_ph') ?>" autocomplete="off" aria-describedby="availability-status">
                    <?php if (count($domains) === 1): ?>
                        <span class="email-domain">@<?= Html::e($domains[0]) ?></span>
                        <input type="hidden" name="domain" id="fieldDomain" value="<?= Html::e($domains[0]) ?>">
                    <?php else: ?>
                        <span aria-hidden="true">@</span>
                        <select name="domain" id="fieldDomain" required aria-label="<?= h('portal.reg.domain') ?>">
                            <?php foreach ($domains as $dm): ?>
                                <option value="<?= Html::e($dm) ?>"><?= Html::e($dm) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                </div>
                <div id="availability-status" aria-live="polite"></div>

                <label for="fieldPass"><?= h('portal.password') ?></label>
                <div class="pwd-field">
                    <input type="password" name="password" id="fieldPass" required maxlength="<?= Password::MAX_LENGTH ?>"
                           placeholder="<?= h('portal.reg.pass_ph') ?>" autocomplete="new-password" aria-describedby="pwdReqs">
                    <?= PortalUi::eye('fieldPass') ?>
                </div>
                <div class="pwd-meter" aria-hidden="true"><div class="pwd-meter-fill" id="pwdBar"></div></div>
                <ul class="pwd-reqs" id="pwdReqs">
                    <li id="reqLen"><?= h('portal.reg.req_len', ['n' => $pwd['min']]) ?></li>
                    <?php if ($pwd['upper']): ?><li id="reqUp"><?= h('portal.reg.req_upper') ?></li><?php endif; ?>
                    <?php if ($pwd['digit']): ?><li id="reqDig"><?= h('portal.reg.req_digit') ?></li><?php endif; ?>
                    <?php if ($pwd['spec']): ?><li id="reqSpec"><?= h('portal.reg.req_special') ?></li><?php endif; ?>
                    <?php if ($pwd['common']): ?><li id="reqCommon"><?= h('portal.reg.req_common') ?></li><?php endif; ?>
                </ul>

                <label for="fieldPass2"><?= h('portal.reg.pass2') ?></label>
                <div class="pwd-field">
                    <input type="password" name="password2" id="fieldPass2" required maxlength="<?= Password::MAX_LENGTH ?>"
                           placeholder="<?= h('portal.reg.pass2') ?>" autocomplete="new-password" aria-describedby="pass-match-status">
                    <?= PortalUi::eye('fieldPass2') ?>
                </div>
                <div id="pass-match-status" aria-live="polite"></div>

                <?php if ($rules): ?>
                    <div class="rules-row">
                        <input type="checkbox" name="rules" id="fieldRules" value="1">
                        <label for="fieldRules"><?= strtr(h('portal.reg.rules_accept'), [':link' => '<a href="portal.php?page=rules" target="_blank" rel="noopener">' . h('portal.rules.title') . '</a>']) ?></label>
                    </div>
                <?php endif; ?>

                <?= $widget ?>

                <button type="submit" class="btn-action"><?= $approval ? h('portal.reg.submit_approval') : h('portal.reg.submit') ?></button>
            </form>

        <button type="button" class="link-btn" data-action="switch" data-view="login"><?= h('portal.reg.to_login') ?></button>
    </section>
    <?php endif; ?>
</main>
<?php $footerInPanel = false; include __DIR__ . '/../partials/footer.php'; ?>

<?= Lang::jsBridge('portal') ?>
<?php if ($enabled && $pwd['common']): ?>
<script src="<?= PortalUi::asset('password-check.js') ?>" defer></script>
<?php endif; ?>
<script src="<?= PortalUi::asset('portal.js') ?>" defer></script>
</body>
</html>
