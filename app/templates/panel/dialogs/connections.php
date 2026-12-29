<?php
declare(strict_types=1);

use App\Panel\Ui;

use function App\I18n\h;

/** @var string $csrf */
?>
<div id="connectionsDialog" class="modal" role="dialog" aria-modal="true" aria-labelledby="connectionsTitle" hidden>
    <div class="modal-content">
        <div class="modal-header"><h2 id="connectionsTitle"><i class="ri-links-line" aria-hidden="true"></i> <?= h('panel.connections.title') ?></h2><?= Ui::close('connectionsDialog') ?></div>
        <p class="card-lead"><b id="cn_who"></b> · <?= h('panel.connections.lead') ?></p>
        <div id="cn_rows" aria-live="polite"><p class="empty-state-text"><?= h('panel.common.loading') ?></p></div>
        <form method="POST" data-ajax data-busy-label="<?= h('panel.connections.busy') ?>">
            <?= Ui::hidden($csrf, 'users', 'disconnect_user') ?>
            <input type="hidden" name="user_id" id="cn_id">
            <input type="hidden" name="user_email" id="cn_email">
            <div class="form-msg" aria-live="assertive"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-action="modal-close" data-modal="connectionsDialog"><?= h('panel.common.close') ?></button>
                <button type="submit" class="btn btn-danger"><i class="ri-link-unlink" aria-hidden="true"></i> <?= h('panel.connections.cut') ?></button>
            </div>
        </form>
    </div>
</div>
