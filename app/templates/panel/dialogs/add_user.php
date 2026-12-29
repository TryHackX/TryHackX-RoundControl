<?php
declare(strict_types=1);

use App\Panel\Ui;
use App\Support\Html;
use App\Support\View;
use function App\I18n\h, App\I18n\html;

/**
 * @var string $csrf
 * @var array $settings
 * @var string[] $domains
 * @var array $pwd
 * @var int $reauthLimit
 */
?>
<div id="addUserModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="addUserTitle" hidden>
    <div class="modal-content">
        <div class="modal-header"><h2 id="addUserTitle"><i class="ri-user-add-line" aria-hidden="true"></i> <?= h('panel.modal.add.title') ?></h2><?= Ui::close('addUserModal') ?></div>
        <form method="POST" data-ajax autocomplete="off">
            <?= Ui::hidden($csrf, 'users', 'create_user') ?>
            <div class="form-group">
                <label for="nu_local"><?= h('panel.modal.add.email') ?></label>
                <div class="email-compose">
                    <input type="text" name="nu_local" id="nu_local" required placeholder="<?= h('panel.modal.add.local_placeholder') ?>" autocomplete="off" maxlength="64" spellcheck="false" autocapitalize="none"
                           pattern="[A-Za-z0-9]([A-Za-z0-9._\-]*[A-Za-z0-9])?" aria-describedby="nu_availability nu_reason_text">
                    <span aria-hidden="true">@</span>
                    <select name="nu_domain" id="nu_domain" aria-label="<?= h('panel.modal.add.domain') ?>">
                        <?php foreach ($domains as $dm): ?>
                            <option value="<?= Html::e($dm) ?>"><?= Html::e($dm) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div id="nu_availability" class="avail-status" aria-live="polite"></div>
                <div id="nu_reason" class="name-reason" hidden>
                    <p id="nu_reason_text" class="name-reason-text"></p>
                    <div id="nu_reason_actions" class="name-reason-actions"></div>
                </div>
                <div class="checkbox-warning-wrapper" id="nu_allow_wrap" hidden>
                    <input type="checkbox" name="nu_allow_reserved" id="nu_allow_reserved" value="1">
                    <label for="nu_allow_reserved"><?= h('panel.modal.add.allow_reserved') ?></label>
                </div>
                <div class="password-confirm-group" id="nu_admin_wrap" hidden><label for="nu_admin_pass"><?= h('panel.modal.admin_password') ?></label><input type="password" id="nu_admin_pass" name="admin_confirm_password" disabled autocomplete="current-password" aria-describedby="nu_admin_help">
                    <div class="help-text" id="nu_admin_help"><?= h('panel.modal.admin_password_help', ['limit' => $reauthLimit]) ?></div></div>
                <details class="name-rules">
                    <summary><?= h('panel.modal.add.rules.title') ?></summary>
                    <ul>
                        <?php foreach (['reserved', 'recent', 'alias', 'exists'] as $rule): ?><li><?= html('panel.modal.add.rules.' . $rule) ?></li><?php endforeach; ?>
                    </ul>
                </details>
            </div>
            <div class="form-group">
                <label for="nu_password"><?= h('panel.modal.add.password') ?></label>
                <input type="password" name="nu_password" id="nu_password" required minlength="<?= (int) $pwd['min'] ?>" maxlength="<?= (int) $pwd['max'] ?>" autocomplete="new-password" aria-describedby="nu_pwd_reqs">
                <div class="pwd-meter" aria-hidden="true"><div class="pwd-meter-fill" id="nu_pwd_bar"></div></div>
                <?= View::render(Ui::TPL . '/partials/password_rules.php', ['id' => 'nu_pwd_reqs', 'pwd' => $pwd]) ?>
            </div>
            <div class="form-group">
                <label for="nu_password2"><?= h('panel.modal.add.repeat') ?></label>
                <input type="password" name="nu_password2" id="nu_password2" required maxlength="<?= (int) $pwd['max'] ?>" autocomplete="new-password">
                <div id="nu_pass_match" class="avail-status" aria-live="polite"></div>
                <div class="help-text"><?= h('panel.modal.add.password_help') ?></div>
            </div>
            <div class="form-group">
                <label for="nu_quota_value"><?= h('panel.modal.add.quota') ?></label>
                <div class="unit-row">
                    <input type="number" name="nu_quota_value" id="nu_quota_value" step="0.01" min="0" inputmode="decimal" value="<?= Html::e((string) $settings['mailbox_quota_value']) ?>">
                    <select name="nu_quota_unit" id="nu_quota_unit" aria-label="<?= h('panel.modal.unit') ?>">
                        <?php foreach (['KiB', 'MiB', 'GiB'] as $nuUnit): ?>
                            <option value="<?= $nuUnit ?>" <?= $settings['mailbox_quota_unit'] === $nuUnit ? 'selected' : '' ?>><?= $nuUnit ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="form-group">
                <label for="nu_send_limit"><?= h('panel.modal.add.send_limit') ?></label>
                <input type="number" name="nu_send_limit" id="nu_send_limit" min="0" step="1" placeholder="<?= h('panel.modal.send_limit.placeholder', ['n' => (int) $settings['daily_send_limit']]) ?>" data-placeholder-bind="daily_send_limit">
                <div class="help-text"><?= Ui::sendHelp((int) $settings['daily_send_limit']) ?></div>
            </div>
            <div id="nu_form_msg" class="form-msg" aria-live="assertive"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-action="modal-close" data-modal="addUserModal"><?= h('panel.common.cancel') ?></button>
                <button type="submit" class="btn"><i class="ri-user-add-line" aria-hidden="true"></i> <?= h('panel.modal.add.submit') ?></button>
            </div>
        </form>
    </div>
</div>
