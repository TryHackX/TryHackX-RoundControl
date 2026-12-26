<?php
declare(strict_types=1);

use App\I18n\Lang;
use App\Panel\Ui;
use App\Support\Html;
use function App\I18n\h, App\I18n\html;

/**
 * @var string $csrf
 */
?>
<div id="banModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="banModalTitle" hidden>
    <div class="modal-content">
        <div class="modal-header"><h2 id="banModalTitle"><i class="ri-forbid-line" aria-hidden="true"></i> <?= h('panel.modal.ban.title') ?></h2><?= Ui::close('banModal') ?></div>
        <form method="POST" data-ajax>
            <?= Ui::hidden($csrf, 'users', 'ban_user_ip') ?>
            <div class="form-group"><label for="ban_user_email"><?= h('panel.modal.user') ?></label><input type="text" id="ban_user_email" readonly class="input-readonly"></div>
            <div class="form-group">
                <label for="ban_ip_select"><?= h('panel.modal.ban.select_ip') ?></label>
                <select name="ban_ip" id="ban_ip_select" required><option value=""><?= h('panel.modal.ban.select_ip_option') ?></option></select>
                <div class="help-text"><?= h('panel.modal.ban.select_ip_help') ?></div>
            </div>
            <div class="form-group">
                <label for="ban_reason_select"><?= h('panel.modal.ban.reason') ?></label>
                <select id="ban_reason_select">
                    <?php foreach (['spam', 'intrusion', 'abuse', 'rules', 'phishing'] as $why): ?>
                        <option value="<?= Html::e(Lang::site('panel.modal.ban.reason_' . $why)) ?>"><?= h('panel.modal.ban.reason_' . $why) ?></option>
                    <?php endforeach; ?>
                    <option value="custom"><?= h('panel.modal.ban.reason_custom') ?></option>
                </select>
                <input type="hidden" name="ban_reason" id="ban_reason_input" value="<?= Html::e(Lang::site('panel.modal.ban.reason_spam')) ?>">
            </div>
            <div class="form-group" id="custom_reason_group" hidden><label for="ban_custom_reason"><?= h('panel.modal.ban.custom_reason') ?></label><input type="text" id="ban_custom_reason" placeholder="<?= h('panel.modal.ban.custom_placeholder') ?>"></div>
            <div class="form-group"><label for="ban_note"><?= h('panel.modal.ban.note') ?></label><textarea id="ban_note" name="ban_note" rows="2" placeholder="<?= h('panel.modal.ban.note_placeholder') ?>"></textarea></div>
            <div class="form-group"><label for="ban_duration"><?= h('panel.modal.ban.duration') ?></label><input type="number" id="ban_duration" name="ban_duration" value="60" min="1" max="129600"><div class="help-text"><?= html('panel.modal.ban.duration_help') ?></div></div>
            <div class="form-msg" aria-live="assertive"></div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-action="modal-close" data-modal="banModal"><?= h('panel.common.cancel') ?></button><button type="submit" class="btn btn-danger"><i class="ri-forbid-line" aria-hidden="true"></i> <?= h('panel.modal.ban.submit') ?></button></div>
        </form>
    </div>
</div>
