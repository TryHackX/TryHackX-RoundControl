<?php
declare(strict_types=1);

use App\Panel\Ui;
use App\Support\Html;
use App\Support\View;

use function App\I18n\h;

/**
 * @var string $csrf
 * @var string $admin
 * @var array<string,mixed> $pwd
 * @var int $reauthLimit
 */
?>
<div id="restoreDialog" class="modal" role="dialog" aria-modal="true" aria-labelledby="restoreTitle" hidden>
    <div class="modal-content">
        <div class="modal-header"><h2 id="restoreTitle"><i class="ri-arrow-go-back-line" aria-hidden="true"></i> <?= h('panel.restore.title') ?></h2><?= Ui::close('restoreDialog') ?></div>
        <p class="card-lead"><?= h('panel.restore.lead') ?></p>
        <form method="POST" data-ajax autocomplete="off">
            <?= Ui::hidden($csrf, 'users', 'restore_user') ?>
            <input type="hidden" name="restore_stamp" id="rs_stamp">
            <input type="text" name="username" value="<?= Html::e($admin) ?>" autocomplete="username" hidden readonly tabindex="-1">
            <div class="form-group"><label for="rs_email"><?= h('panel.modal.user') ?></label><input type="text" id="rs_email" name="restore_email" readonly class="input-readonly"></div>
            <div class="form-group">
                <label for="rs_password"><?= h('panel.modal.reset.new_password') ?></label>
                <input type="password" name="restore_password" id="rs_password" required minlength="<?= (int) $pwd['min'] ?>" maxlength="<?= (int) $pwd['max'] ?>" autocomplete="new-password" aria-describedby="rs_pwd_reqs">
                <div class="pwd-meter" aria-hidden="true"><div class="pwd-meter-fill" id="rs_pwd_bar"></div></div>
                <?= View::render(Ui::TPL . '/partials/password_rules.php', ['id' => 'rs_pwd_reqs', 'pwd' => $pwd]) ?>
            </div>
            <div class="form-group">
                <label for="rs_password2"><?= h('panel.modal.reset.repeat') ?></label>
                <input type="password" name="restore_password2" id="rs_password2" required maxlength="<?= (int) $pwd['max'] ?>" autocomplete="new-password">
                <div id="rs_pass_match" class="avail-status" aria-live="polite"></div>
            </div>
            <div class="password-confirm-group"><label for="rs_admin_pass"><?= h('panel.modal.admin_password') ?></label><input type="password" id="rs_admin_pass" name="admin_confirm_password" required autocomplete="current-password" aria-describedby="rs_admin_help">
                <div class="help-text" id="rs_admin_help"><?= h('panel.modal.admin_password_help', ['limit' => $reauthLimit]) ?></div></div>
            <div class="form-msg" aria-live="assertive"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-action="modal-close" data-modal="restoreDialog"><?= h('panel.common.cancel') ?></button>
                <button type="submit" class="btn"><i class="ri-arrow-go-back-line" aria-hidden="true"></i> <?= h('panel.restore.submit') ?></button>
            </div>
        </form>
    </div>
</div>
