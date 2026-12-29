<?php
declare(strict_types=1);

use App\Panel\Ui;

use function App\I18n\h;
?>
<div id="backupCodesDialog" class="modal" role="dialog" aria-modal="true" aria-labelledby="backupCodesTitle" hidden>
    <div class="modal-content">
        <div class="modal-header"><h2 id="backupCodesTitle"><i class="ri-key-line" aria-hidden="true"></i> <?= h('panel.totp.backup_title') ?></h2><?= Ui::close('backupCodesDialog') ?></div>
        <p class="card-lead"><?= h('panel.totp.backup_lead') ?></p>
        <div class="code-grid" id="backupCodes"></div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-action="copy-codes"><i class="ri-file-copy-line" aria-hidden="true"></i> <?= h('panel.totp.copy') ?></button>
            <button type="button" class="btn" data-action="modal-close" data-modal="backupCodesDialog"><i class="ri-check-line" aria-hidden="true"></i> <?= h('panel.totp.saved') ?></button>
        </div>
    </div>
</div>
