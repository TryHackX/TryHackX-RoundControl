<?php
declare(strict_types=1);

use App\Panel\Ui;
use App\Support\View;
use function App\I18n\h;

/**
 * @var string $csrf
 * @var array $pwd
 * @var int $reauthLimit
 */
?>
<div id="resetPassModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="resetPassTitle" hidden>
    <div class="modal-content">
        <div class="modal-header"><h2 id="resetPassTitle"><i class="ri-key-2-line" aria-hidden="true"></i> <?= h('panel.modal.reset.title') ?></h2><?= Ui::close('resetPassModal') ?></div>
        <form method="POST" data-ajax>
            <?= Ui::hidden($csrf, 'users', 'reset_user_password') ?>
            <input type="hidden" name="user_id" id="rp_user_id">
            <input type="hidden" name="user_email" id="rp_user_email_hidden">
            <div class="form-group"><label for="rp_user_email"><?= h('panel.modal.user') ?></label><input type="text" id="rp_user_email" readonly class="input-readonly" autocomplete="off"></div>
            <div class="form-group">
                <label for="rp_password"><?= h('panel.modal.reset.new_password') ?></label>
                <input type="password" name="new_password" id="rp_password" required minlength="<?= (int) $pwd['min'] ?>" maxlength="<?= (int) $pwd['max'] ?>" autocomplete="new-password" aria-describedby="rp_pwd_reqs">
                <div class="pwd-meter" aria-hidden="true"><div class="pwd-meter-fill" id="rp_pwd_bar"></div></div>
                <?= View::render(Ui::TPL . '/partials/password_rules.php', ['id' => 'rp_pwd_reqs', 'pwd' => $pwd]) ?>
            </div>
            <div class="form-group">
                <label for="rp_password2"><?= h('panel.modal.reset.repeat') ?></label>
                <input type="password" name="new_password2" id="rp_password2" required maxlength="<?= (int) $pwd['max'] ?>" autocomplete="new-password">
                <div id="rp_pass_match" class="avail-status" aria-live="polite"></div>
                <div class="help-text"><?= h('panel.modal.reset.help') ?></div>
            </div>
            <div class="password-confirm-group"><label for="rp_admin_pass"><?= h('panel.modal.admin_password') ?></label><input type="password" id="rp_admin_pass" name="admin_confirm_password" required autocomplete="current-password" aria-describedby="rp_admin_help">
                <div class="help-text" id="rp_admin_help"><?= h('panel.modal.admin_password_help', ['limit' => $reauthLimit]) ?></div></div>
            <div id="rp_form_msg" class="form-msg" aria-live="assertive"></div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-action="modal-close" data-modal="resetPassModal"><?= h('panel.common.cancel') ?></button><button type="submit" class="btn"><i class="ri-save-line" aria-hidden="true"></i> <?= h('panel.modal.reset.submit') ?></button></div>
        </form>
    </div>
</div>
