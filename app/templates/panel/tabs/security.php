<?php
declare(strict_types=1);

use App\Panel\Ui;
use App\Support\Html;

use function App\I18n\h, App\I18n\html;

/**
 * @var string $csrf
 * @var string $tab
 * @var string $admin
 * @var array<string,mixed> $settings
 * @var bool $pfAvail
 * @var array{all:?array<string,int>,users:?array<string,int>} $postfix
 * @var array<string,mixed> $pwd
 * @var array{on:bool,left:int,ready:bool} $totp
 * @var int $reauthLimit
 */
$stored = ['message_rate_limit' => 'pf_message_rate_limit', 'connection_rate_limit' => 'pf_connection_rate_limit', 'connection_count_limit' => 'pf_connection_count_limit'];
$all    = $postfix['all'] ?? array_map(static fn(string $k): int => (int) $settings[$k], $stored);
$users  = ($postfix['users'] ?? []) + $all;
$own    = $settings['own_ip'];
?>
<section <?= Ui::tab('security', $tab) ?>>
    <h2><i class="ri-lock-password-line" aria-hidden="true"></i> <?= h('panel.security.title') ?></h2>
    <div class="settings-grid">
        <div class="settings-card" id="totp-card" data-on="<?= (int) $totp['on'] ?>">
            <?= Ui::cardHead('ri-login-circle-line', 'panel.entry.title') ?>
            <div class="settings-card-body">
                <h4 class="card-sub"><?= h('panel.totp.title') ?></h4>
                <p class="card-lead"><?= h('panel.totp.lead') ?></p>
                <?php if (!$totp['ready']): ?>
                    <?= Ui::notice('warn', 'panel.totp.no_key') ?>
                <?php else: ?>
                    <div class="totp-on"<?= $totp['on'] ? '' : ' hidden' ?>>
                        <p class="summary-line"><span class="dot dot--ok" aria-hidden="true"></span> <?= h('panel.totp.is_on') ?></p>
                        <p class="help-text"><?= strtr(h('panel.totp.left'), [':n' => '<b id="totpLeft">' . (int) $totp['left'] . '</b>']) ?></p>
                        <div class="btn-row">
                            <button type="button" class="btn btn-small btn-secondary" data-action="totp-backup"><i class="ri-refresh-line" aria-hidden="true"></i> <?= h('panel.totp.new_backup') ?></button>
                            <button type="button" class="btn btn-small btn-danger" data-action="totp-disable"><i class="ri-close-circle-line" aria-hidden="true"></i> <?= h('panel.totp.disable') ?></button>
                        </div>
                    </div>
                    <div class="totp-off"<?= $totp['on'] ? ' hidden' : '' ?>>
                        <p class="summary-line"><span class="dot dot--warn" aria-hidden="true"></span> <?= h('panel.totp.is_off') ?></p>
                        <button type="button" class="btn" data-action="totp-start"><i class="ri-qr-code-line" aria-hidden="true"></i> <?= h('panel.totp.enable') ?></button>
                    </div>
                <?php endif; ?>
                <?php if ($settings['two_addresses']): ?>
                    <form method="POST" data-ajax class="card-part">
                        <?= Ui::hidden($csrf, 'security', 'update_panel_entry') ?>
                        <?= Ui::toggle('panel_login_hidden', 'panel.entry.hidden', (bool) $settings['panel_login_hidden'], 'panel.entry.hidden_help') ?>
                        <?= Ui::save() ?>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="settings-card">
            <?= Ui::cardHead('ri-key-2-line', 'panel.security.password.title') ?>
            <div class="settings-card-body">
                <form method="POST" data-ajax>
                    <?= Ui::hidden($csrf, 'security', 'change_password') ?>
                    <input type="text" name="username" value="<?= Html::e($admin) ?>" autocomplete="username" hidden readonly tabindex="-1">
                    <div class="form-group"><label for="cp_current"><?= h('panel.security.password.current') ?></label><input type="password" id="cp_current" name="current_password" required autocomplete="current-password"></div>
                    <div class="form-group"><label for="cp_new"><?= h('panel.security.password.new') ?></label><input type="password" id="cp_new" name="new_password" required minlength="<?= (int) $pwd['admin'] ?>" maxlength="<?= (int) $pwd['max'] ?>" autocomplete="new-password" aria-describedby="cp_help"><div class="help-text" id="cp_help"><?= h('panel.security.password.help', ['min' => (int) $pwd['admin'], 'limit' => $reauthLimit]) ?></div></div>
                    <div class="form-group"><label for="cp_confirm"><?= h('panel.security.password.confirm') ?></label><input type="password" id="cp_confirm" name="confirm_password" required maxlength="<?= (int) $pwd['max'] ?>" autocomplete="new-password"></div>
                    <?= Ui::save('panel.security.password.submit', 'ri-refresh-line') ?>
                </form>
            </div>
        </div>

        <div class="settings-card">
            <?= Ui::cardHead('ri-shield-flash-line', 'panel.security.panel.title') ?>
            <div class="settings-card-body">
                <p class="card-lead"><?= h('panel.security.panel.lead') ?></p>
                <form method="POST" data-ajax>
                    <?= Ui::hidden($csrf, 'security', 'update_security') ?>
                    <?= Ui::number('admin_lock_threshold', 'panel.security.panel.max_login', $settings['admin_lock_threshold'], 1, 100) ?>
                    <?= Ui::number('admin_lock_minutes', 'panel.security.panel.ban_min', $settings['admin_lock_minutes'], 1, 43200, 'panel.security.panel.help', 'panel.common.minutes') ?>
                    <?= Ui::save() ?>
                </form>
            </div>
        </div>

        <div class="settings-card">
            <?= Ui::cardHead('ri-lock-line', 'panel.rules.title') ?>
            <div class="settings-card-body">
                <p class="card-lead"><?= h('panel.rules.lead') ?></p>
                <form method="POST" data-ajax>
                    <?= Ui::hidden($csrf, 'security', 'update_password_rules') ?>
                    <?= Ui::number('pwd_min_length', 'panel.rules.min_length', $pwd['min'], 8, 64, 'panel.rules.min_length_help') ?>
                    <?= Ui::toggle('pwd_require_upper', 'panel.rules.upper', (bool) $pwd['upper']) ?>
                    <?= Ui::toggle('pwd_require_digit', 'panel.rules.digit', (bool) $pwd['digit']) ?>
                    <?= Ui::toggle('pwd_require_special', 'panel.rules.special', (bool) $pwd['spec']) ?>
                    <?= Ui::toggle('pwd_block_common', 'panel.rules.common', (bool) $pwd['common'], 'panel.rules.common_help') ?>
                    <?= Ui::save() ?>
                </form>
            </div>
        </div>

        <div class="settings-card">
            <?= Ui::cardHead('ri-notification-3-line', 'panel.notify.title') ?>
            <div class="settings-card-body">
                <p class="card-lead"><?= h('panel.notify.lead') ?></p>
                <form method="POST" data-ajax>
                    <?= Ui::hidden($csrf, 'security', 'update_notifications') ?>
                    <?= Ui::toggle('notify_panel_login', 'panel.notify.panel_login', (bool) $settings['notify_panel_login'], 'panel.notify.panel_login_help') ?>
                    <?= Ui::toggle('notify_new_accounts', 'panel.notify.new_accounts', (bool) $settings['notify_new_accounts']) ?>
                    <div class="form-group">
                        <label for="f_notify_email"><?= h('panel.notify.email') ?></label>
                        <input type="email" id="f_notify_email" name="notify_email" maxlength="190" value="<?= Html::e($settings['notify_email']) ?>" placeholder="<?= h('panel.notify.email_ph') ?>" autocomplete="off" aria-describedby="f_notify_email_help">
                        <div class="help-text" id="f_notify_email_help"><?= h('panel.notify.email_help') ?></div>
                    </div>
                    <?= Ui::save() ?>
                </form>
            </div>
        </div>

        <div class="settings-card">
            <?= Ui::cardHead('ri-map-pin-user-line', 'panel.trusted.title') ?>
            <div class="settings-card-body">
                <p class="card-lead"><?= h('panel.trusted.lead') ?></p>
                <form method="POST" data-ajax>
                    <?= Ui::hidden($csrf, 'security', 'update_trusted') ?>
                    <?= Ui::area('trusted_ips', 'panel.trusted.label', $settings['trusted_ips'], 4, 'panel.trusted.help') ?>
                    <p class="help-text"><?= strtr(h('panel.trusted.yours'), [':ip' => '<button type="button" class="btn-link" data-action="trust-own" data-ip="' . Html::e($own) . '">' . Html::e($own) . '</button>']) ?></p>
                    <?php if (!$settings['own_ignored']): ?><p class="help-text"><?= h('panel.trusted.f2b') ?></p><?php endif; ?>
                    <?php if ($settings['trusted_env'] !== []): ?><p class="help-text"><?= html('panel.trusted.env', ['list' => implode(', ', $settings['trusted_env'])]) ?></p><?php endif; ?>
                    <?= Ui::save() ?>
                </form>
            </div>
        </div>
    </div>

    <form method="POST" data-ajax data-busy-label="<?= h('panel.security.antispam.busy') ?>">
        <?= Ui::hidden($csrf, 'security', 'update_antispam') ?>
        <div class="settings-card settings-card--wide">
            <?= Ui::cardHead('ri-spam-2-line', 'panel.security.antispam.title') ?>
            <div class="settings-card-body">
                <p class="card-lead"><?= html('panel.security.antispam.lead') ?></p>
                <?php if (!$pfAvail): ?><?= Ui::notice('err', 'panel.security.antispam.no_sudo') ?><?php endif; ?>
                <div class="limit-cols">
                    <fieldset>
                        <legend><?= h('panel.security.antispam.roundcube') ?></legend>
                        <?= Ui::number('rc_max_recipients', 'panel.security.antispam.rc_max', $settings['rc_max_recipients'], 0, 100000, 'panel.security.antispam.rc_max_help') ?>
                        <?= Ui::number('rc_sendmail_delay', 'panel.security.antispam.rc_delay', $settings['rc_sendmail_delay'], 0, 86400, '', 'panel.common.seconds') ?>
                        <?= Ui::number('rc_login_rate_limit', 'panel.security.antispam.rc_login', $settings['rc_login_rate_limit'], 0, 1000, 'panel.security.antispam.rc_login_help') ?>
                    </fieldset>
                    <?php foreach (['pf_' => ['all', $all], 'pf_sub_' => ['users', $users]] as $prefix => [$scope, $now]): ?>
                    <fieldset<?= $pfAvail ? '' : ' disabled' ?>>
                        <legend><?= h('panel.security.antispam.postfix_' . $scope) ?></legend>
                        <?= Ui::number($prefix . 'message_rate_limit', 'panel.security.antispam.pf_msg', $now['message_rate_limit'], 0, 999999) ?>
                        <?= Ui::number($prefix . 'connection_rate_limit', 'panel.security.antispam.pf_conn', $now['connection_rate_limit'], 0, 999999) ?>
                        <?= Ui::number($prefix . 'connection_count_limit', 'panel.security.antispam.pf_cnt', $now['connection_count_limit'], 0, 999999, 'panel.security.antispam.postfix_' . $scope . '_help') ?>
                    </fieldset>
                    <?php endforeach; ?>
                </div>
                <?= Ui::save('panel.security.antispam.save', 'ri-shield-check-line') ?>
            </div>
        </div>
    </form>
</section>
