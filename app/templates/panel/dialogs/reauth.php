<?php
declare(strict_types=1);

use App\Panel\Ui;
use App\Support\Html;

use function App\I18n\h;

/**
 * @var string $admin
 * @var int $reauthLimit
 */
?>
<div id="reauthModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="reauthTitle" aria-describedby="reauth_why" hidden>
    <div class="modal-content">
        <div class="modal-header"><h2 id="reauthTitle"><i class="ri-lock-password-line" aria-hidden="true"></i> <?= h('reauth.title') ?></h2><?= Ui::close('reauthModal') ?></div>
        <p id="reauth_why" class="card-lead"></p>
        <form id="reauthForm" autocomplete="off">
            <input type="text" name="username" value="<?= Html::e($admin) ?>" autocomplete="username" hidden readonly tabindex="-1">
            <div class="password-confirm-group"><label for="reauth_pass"><?= h('panel.modal.admin_password') ?></label><input type="password" id="reauth_pass" required autocomplete="current-password" aria-describedby="reauth_help">
                <div class="help-text" id="reauth_help"><?= h('panel.modal.admin_password_help', ['limit' => $reauthLimit]) ?></div></div>
            <div class="form-msg" aria-live="assertive"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-action="modal-close" data-modal="reauthModal"><?= h('panel.common.cancel') ?></button>
                <button type="submit" class="btn"><i class="ri-check-line" aria-hidden="true"></i> <?= h('reauth.submit') ?></button>
            </div>
        </form>
    </div>
</div>
