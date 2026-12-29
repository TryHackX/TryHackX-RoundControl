<?php
declare(strict_types=1);

use App\Panel\Ui;
use function App\I18n\h;

/**
 * @var string $csrf
 * @var array $settings
 */
?>
<div id="quotaModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="quotaModalTitle" hidden>
    <div class="modal-content">
        <div class="modal-header"><h2 id="quotaModalTitle"><i class="ri-hard-drive-2-line" aria-hidden="true"></i> <?= h('panel.modal.quota.title') ?></h2><?= Ui::close('quotaModal') ?></div>
        <form method="POST" data-ajax>
            <?= Ui::hidden($csrf, 'users', 'update_user_quota') ?>
            <input type="hidden" name="user_id" id="quota_user_id">
            <div class="form-group"><label for="quota_user_email"><?= h('panel.modal.user') ?></label><input type="text" id="quota_user_email" readonly class="input-readonly"></div>
            <div class="form-group">
                <label for="quota_value"><?= h('panel.modal.quota.new_limit') ?></label>
                <div class="unit-row">
                    <input type="number" name="user_quota_value" id="quota_value" step="0.01" min="0" required>
                    <select name="user_quota_unit" id="quota_unit" aria-label="<?= h('panel.modal.unit') ?>"><option value="KiB">KiB</option><option value="MiB" selected>MiB</option><option value="GiB">GiB</option></select>
                </div>
            </div>
            <div class="form-group">
                <label for="quota_send_limit"><?= h('panel.modal.quota.send_limit') ?></label>
                <input type="number" name="user_send_limit" id="quota_send_limit" min="0" step="1" placeholder="<?= h('panel.modal.send_limit.placeholder', ['n' => (int) $settings['daily_send_limit']]) ?>" data-placeholder-bind="daily_send_limit">
                <div class="help-text"><?= Ui::sendHelp((int) $settings['daily_send_limit']) ?></div>
            </div>
            <div class="form-group">
                <span class="label-like"><?= h('panel.modal.quota.sent_today') ?></span>
                <div id="quota_sent_today" class="sent-today-box">…</div>
            </div>
            <div class="form-msg" aria-live="assertive"></div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-action="modal-close" data-modal="quotaModal"><?= h('panel.common.cancel') ?></button><button type="submit" class="btn"><i class="ri-save-line" aria-hidden="true"></i> <?= h('panel.common.save') ?></button></div>
        </form>
    </div>
</div>
