<?php
declare(strict_types=1);

use App\I18n\Lang;
use App\Portal\MailSettings;
use App\Portal\PortalUi;
use App\Support\Html;

use function App\I18n\h;

/**
 * @var string $host
 * @var string $csrf
 */
$rows = static function (array $rows): string {
    $out = '';
    foreach ($rows as [$label, $value, $copy]) {
        $out .= '<div class="set-row"><dt>' . Html::e($label) . '</dt><dd><code>' . Html::e($value) . '</code>'
            . ($copy ? '<button type="button" class="copy-btn" data-action="copy" data-copy="' . Html::e($value) . '">' . h('portal.settings.copy') . '</button>' : '') . '</dd></div>';
    }
    return '<dl class="set-list">' . $out . '</dl>';
};
?>
<!doctype html>
<html lang="<?= Html::e(Lang::current()) ?>">
<head><?php PortalUi::head(h('portal.settings.title')); ?></head>
<body>
<?php $langSwitchClass = 'lang-switch--portal'; include __DIR__ . '/../partials/lang_switch.php'; ?>
<main class="scene scene--wide">
    <section class="card active" aria-labelledby="setTitle">
        <h1 id="setTitle"><?= h('portal.settings.title') ?></h1>
        <p class="muted"><?= h('portal.settings.lead') ?></p>

        <h2><?= h('portal.settings.in') ?></h2>
        <?= $rows([
            [Lang::t('portal.settings.type'), 'IMAP', false],
            [Lang::t('portal.settings.server'), $host, true],
            [Lang::t('portal.settings.port'), (string) MailSettings::IMAP_PORT, false],
            [Lang::t('portal.settings.security'), 'SSL/TLS', false],
        ]) ?>
        <h2><?= h('portal.settings.out') ?></h2>
        <?= $rows([
            [Lang::t('portal.settings.server'), $host, true],
            [Lang::t('portal.settings.port'), Lang::t('portal.settings.smtp_ports', ['port' => MailSettings::SMTP_PORT, 'alt' => MailSettings::SMTP_ALT]), false],
            [Lang::t('portal.settings.security'), 'SSL/TLS', false],
        ]) ?>
        <h2><?= h('portal.settings.login') ?></h2>
        <p class="set-note"><?= h('portal.settings.login_text') ?></p>

        <h2><?= h('portal.settings.iphone') ?></h2>
        <form method="post" action="portal.php?page=profile" class="profile-form">
            <input type="hidden" name="_csrf" value="<?= Html::e($csrf) ?>">
            <label for="profEmail"><?= h('portal.email') ?></label>
            <div class="profile-row">
                <input type="email" id="profEmail" name="email" required autocapitalize="none" autocomplete="email" placeholder="<?= h('portal.login.email_ph') ?>">
                <button type="submit" class="btn-action"><?= h('portal.settings.download') ?></button>
            </div>
            <p class="set-note"><?= h('portal.settings.iphone_text') ?></p>
        </form>
        <div id="copyLive" class="sr-only" role="status" aria-live="polite"></div>
        <a class="link-btn back-link" href="portal.php?webmail=1"><?= h('portal.back_to_portal') ?></a>
    </section>
</main>
<?php $footerInPanel = false; include __DIR__ . '/../partials/footer.php'; ?>
<?= Lang::jsBridge('portal') ?>
<script src="<?= PortalUi::asset('portal.js') ?>" defer></script>
</body>
</html>
