<?php
declare(strict_types=1);

use App\Panel\BanActions;
use App\Panel\TempBans;
use App\Panel\Ui;
use App\Support\Html;
use function App\I18n\h, App\I18n\html;

/**
 * @var string[] $jails
 */
?>
<div id="manageBanModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="manageBanTitle" hidden>
    <div class="modal-content">
        <div class="modal-header"><h2 id="manageBanTitle"><i class="ri-shield-keyhole-line" aria-hidden="true"></i> <?= h('panel.modal.manage.title') ?></h2><?= Ui::close('manageBanModal') ?></div>
        <ul class="delete-details-list">
            <li><span><?= h('panel.modal.manage.ip') ?></span> <strong id="mb_ip"></strong></li>
            <li><span><?= h('panel.modal.manage.kind') ?></span> <strong id="mb_type"></strong></li>
            <li><span><?= h('panel.modal.manage.reason') ?></span> <strong id="mb_reason"></strong></li>
        </ul>
        <div id="mb_change_wrap" class="form-group">
            <label for="mb_target_jail"><?= h('panel.modal.manage.change') ?></label>
            <div class="manage-ban-row">
                <select id="mb_target_jail" data-jails="all">
                    <?php foreach ($jails as $j): ?>
                        <option value="<?= Html::e($j) ?>"<?= $j === BanActions::PERMANENT ? ' selected' : '' ?>><?= Html::e($j) ?><?= $j === BanActions::PERMANENT ? ' ' . h('panel.modal.manage.permanent') : ($j === TempBans::JAIL ? ' ' . h('panel.modal.manage.temporary') : '') ?></option>
                    <?php endforeach; ?>
                </select>
                <select id="mb_duration" aria-label="<?= h('panel.modal.manage.duration') ?>" hidden>
                    <?php foreach (BanActions::DURATIONS as $s): ?><option value="<?= $s ?>"<?= $s === 86400 ? ' selected' : '' ?>><?= Html::e(BanActions::durationText($s)) ?></option><?php endforeach; ?>
                </select>
                <button type="button" class="btn btn-warning" id="mb_move_btn"><i class="ri-arrow-left-right-line" aria-hidden="true"></i> <?= h('panel.modal.manage.move') ?></button>
            </div>
            <div class="help-text"><?= html('panel.modal.manage.help') ?></div>
        </div>
        <div class="modal-footer modal-footer--center">
            <button type="button" class="btn btn-secondary" data-action="modal-close" data-modal="manageBanModal"><?= h('panel.common.close') ?></button>
            <button type="button" class="btn btn-success" id="mb_unban_btn"><i class="ri-check-line" aria-hidden="true"></i> <?= h('panel.modal.manage.unban') ?></button>
        </div>
    </div>
</div>
