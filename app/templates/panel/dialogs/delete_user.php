<?php
declare(strict_types=1);

use App\Panel\Ui;
use App\Support\Html;
use function App\I18n\h, App\I18n\html;

/**
 * @var string $csrf
 * @var string $admin
 * @var array $settings
 * @var bool $delAvail
 * @var int $reauthLimit
 */
?>
<div id="deleteUserModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="deleteUserTitle" aria-describedby="deleteUserWhat" hidden>
    <div class="modal-content">
        <div class="modal-header"><h2 id="deleteUserTitle" class="danger-title"><i class="ri-alarm-warning-line" aria-hidden="true"></i> <?= h('panel.modal.delete.title') ?></h2><?= Ui::close('deleteUserModal') ?></div>
        <div class="delete-warning-box" id="deleteUserWhat">
            <?= strtr(html('panel.modal.delete.warning'), [':days' => '<b data-bind="deleted_name_hold_days">' . (int) $settings['deleted_name_hold_days'] . '</b>']) ?>
        </div>
        <ul class="delete-details-list">
            <li><span><?= h('panel.modal.delete.id') ?></span> <strong id="del_user_id_display"></strong></li>
            <li><span><?= h('panel.modal.delete.email') ?></span> <strong id="del_user_email_display"></strong></li>
            <li><span><?= h('panel.modal.delete.files') ?></span> <?php if ($delAvail): ?><span class="badge badge-warning"><?= h('panel.modal.delete.quarantined') ?></span><?php else: ?><span class="badge badge-danger"><?= h('panel.modal.delete.stays') ?></span><?php endif; ?></li>
        </ul>
        <?php if ($delAvail): ?><p class="help-text"><?= h('panel.modal.delete.quarantine_help') ?></p><?php endif; ?>
        <form method="POST" data-ajax data-busy-label="<?= h('panel.modal.delete.busy') ?>">
            <?= Ui::hidden($csrf, 'users', 'delete_user_confirm') ?>
            <input type="hidden" name="delete_user_id" id="del_user_id_input">
            <input type="hidden" name="delete_user_email" id="del_user_email_input">
            <input type="text" name="username" value="<?= Html::e($admin) ?>" autocomplete="username" hidden readonly tabindex="-1">
            <div class="delete-forwards" id="del_forwards" hidden>
                <p class="help-text"><?= h('panel.modal.delete.forwards') ?></p>
                <ul class="help-text" id="del_forwards_list"></ul>
                <label class="set-item" for="del_forwards_check"><input type="checkbox" id="del_forwards_check" name="delete_forwards" value="1" checked> <span><?= h('panel.modal.delete.forwards_too') ?></span></label>
            </div>
            <div class="password-confirm-group"><label for="del_admin_pass"><?= h('panel.modal.admin_password') ?></label><input type="password" id="del_admin_pass" name="admin_confirm_password" required autocomplete="current-password" aria-describedby="del_pass_help">
                <div class="help-text" id="del_pass_help"><?= h('panel.modal.admin_password_help', ['limit' => $reauthLimit]) ?></div></div>
            <div class="form-msg" aria-live="assertive"></div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-action="modal-close" data-modal="deleteUserModal"><?= h('panel.common.cancel') ?></button><button type="submit" class="btn btn-danger"><i class="ri-delete-bin-2-line" aria-hidden="true"></i> <?= h('panel.modal.delete.submit') ?></button></div>
        </form>
    </div>
</div>
