<?php
declare(strict_types=1);

use App\I18n\Lang;
use App\Panel\Ui;
use App\Support\Html;
use App\Support\View;

use function App\I18n\h, App\I18n\html, App\I18n\t;

/**
 * @var string $success
 * @var string $error
 * @var string $csrf
 * @var string $admin
 * @var string $theme
 * @var string $tab
 * @var string $webmailUrl
 * @var array<string,int> $stats
 * @var array<string,mixed> $pwd
 * @var array<int,array<string,mixed>> $pending
 * @var array{provider:string,at:int}|null $captchaError
 */
$page  = get_defined_vars();
$badge = '<span class="tab-badge" data-stat="pending"' . ($pending === [] ? ' hidden' : '') . '>' . count($pending) . '</span>';
$tabs  = [
    'settings' => ['ri-settings-3-line', t('panel.tabs.settings')],
    'users'    => ['ri-user-line', t('panel.tabs.users')],
    'bans'     => ['ri-prohibited-line', t('panel.tabs.bans')],
    'logs'     => ['ri-file-list-line', t('panel.tabs.logs')],
    'fail2ban' => ['ri-fire-line', t('panel.tabs.fail2ban')],
    'security' => ['ri-lock-password-line', t('panel.tabs.security')],
];
$part = static fn(string $file): string => View::render(Ui::TPL . '/' . $file, $page);
?>
<!DOCTYPE html>
<html lang="<?= Html::e(Lang::current()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="color-scheme" content="dark light">
<title><?= h('panel.title') ?></title>
<link href="<?= Ui::asset('vendor/remixicon/remixicon.css') ?>" rel="stylesheet">
<link rel="stylesheet" href="<?= Ui::asset('design-system.css') ?>">
<link rel="stylesheet" href="<?= Ui::asset('panel.css') ?>">
</head>
<body class="<?= $theme === 'light' ? '' : 'dark-mode' ?>" data-csrf="<?= Html::e($csrf) ?>"
      data-pwd-min="<?= (int) $pwd['min'] ?>"
      data-pwd-upper="<?= (int) $pwd['upper'] ?>"
      data-pwd-digit="<?= (int) $pwd['digit'] ?>"
      data-pwd-spec="<?= (int) $pwd['spec'] ?>">

<a class="skip-link" href="#main"><?= h('panel.skip_link') ?></a>

<header class="header">
    <div class="header-content">
        <h1><i class="ri-shield-keyhole-line" aria-hidden="true"></i> <?= h('panel.title') ?></h1>
        <div class="header-actions">
            <a class="header-link" href="<?= Html::e($webmailUrl) ?>" target="_blank" rel="noopener"><i class="ri-mail-open-line" aria-hidden="true"></i> <?= h('panel.header.webmail') ?></a>
            <span class="admin-info"><?= html('panel.header.logged_in', ['name' => $admin]) ?></span>
            <form method="post" action="logout.php" class="logout-form">
                <input type="hidden" name="_csrf" value="<?= Html::e($csrf) ?>">
                <button type="submit" class="logout-link"><?= h('panel.header.logout') ?></button>
            </form>
            <div class="header-tools">
                <span id="langSwitchSlot" class="lang-switch-slot"><?php include __DIR__ . '/../partials/lang_switch.php'; ?></span>
                <button type="button" class="theme-toggle-btn" id="themeToggle" aria-label="<?= h('panel.header.theme_label') ?>" aria-pressed="<?= $theme === 'light' ? 'true' : 'false' ?>" title="<?= h('panel.header.theme_title') ?>"><i class="<?= $theme === 'light' ? 'ri-sun-line' : 'ri-moon-line' ?>" id="themeIcon" aria-hidden="true"></i></button>
            </div>
        </div>
    </div>
</header>

<div id="session-banner" class="session-banner" role="alert" hidden>
    <i class="ri-time-line" aria-hidden="true"></i> <span id="session-banner-text"><?= h('panel.session.expired') ?></span>
    <a href="../portal.php" target="_blank" rel="noopener" class="btn btn-small"><?= h('panel.session.relogin') ?></a>
    <button type="button" class="btn btn-small btn-secondary" data-action="session-retry"><?= h('panel.session.retry') ?></button>
</div>

<main class="container" id="main">
    <noscript><div class="alert alert-error"><?= h('panel.noscript') ?></div></noscript>
    <?php if ($success !== ''): ?><div class="alert alert-success" role="status"><?= Html::e($success) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="alert alert-error" role="alert"><?= Html::e($error) ?></div><?php endif; ?>

    <?php if ($captchaError !== null): ?><?= Ui::notice('err', 'panel.captcha.error', ['when' => date('Y-m-d H:i', $captchaError['at'])]) ?><?php endif; ?>

    <div class="stats">
        <div class="stat-card"><h2><?= h('panel.stats.users') ?></h2><div class="value" data-stat="users"><?= $stats['users'] ?></div></div>
        <div class="stat-card"><h2><?= h('panel.stats.today') ?></h2><div class="value" data-stat="today"><?= $stats['today'] ?></div></div>
        <div class="stat-card"><h2><?= h('panel.stats.banned_ips') ?></h2><div class="value" data-stat="banned_ips">…</div></div>
        <div class="stat-card"><h2><?= h('panel.stats.failed') ?></h2><div class="value value-pair"><span><b data-stat="failed_panel"><?= $stats['failed_panel'] ?></b> <small><?= h('panel.stats.failed_panel') ?></small></span><span><b data-stat="failed_mailbox"><?= $stats['failed_mailbox'] ?></b> <small><?= h('panel.stats.failed_mailbox') ?></small></span></div></div>
    </div>

    <div class="tabs" role="tablist" aria-label="<?= h('panel.tabs.label') ?>">
        <?php foreach ($tabs as $id => [$icon, $label]): ?>
            <button type="button" class="tab<?= $id === $tab ? ' active' : '' ?>" role="tab" id="tab-<?= $id ?>" data-tab="<?= $id ?>"
                    aria-controls="<?= $id ?>" aria-selected="<?= $id === $tab ? 'true' : 'false' ?>" tabindex="<?= $id === $tab ? '0' : '-1' ?>"><i class="<?= $icon ?>" aria-hidden="true"></i> <?= Html::e($label) ?><?= $id === 'users' ? $badge : '' ?></button>
        <?php endforeach; ?>
    </div>
    <div id="flash-dock" class="flash-dock" aria-live="polite"></div>
    <div id="list-status" class="sr-only" role="status"></div>

    <?php foreach (array_keys($tabs) as $id): ?>
    <?= $part('tabs/' . $id . '.php') ?>
    <?php endforeach; ?>
</main>
<?php $footerInPanel = true; include __DIR__ . '/../partials/footer.php'; ?>

<?php foreach (['quota', 'reset_password', 'ban', 'delete_user', 'add_user', 'manage_ban', 'scanner', 'totp', 'backup_codes', 'restore', 'connections', 'confirm', 'reauth'] as $dialog): ?>
<?= $part('dialogs/' . $dialog . '.php') ?>
<?php endforeach; ?>

<?= Lang::jsBridge('panel') ?>
<script type="module" src="../assets/panel/v-<?= View::dirTag(PROJECT_ROOT . '/assets/panel') ?>/main.js"></script>
</body>
</html>
