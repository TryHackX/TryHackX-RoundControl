<?php
declare(strict_types=1);

use App\Panel\Ui;
use function App\I18n\h;
?>
<div id="confirmModal" class="modal" role="alertdialog" aria-modal="true" aria-labelledby="confirm_title" aria-describedby="confirm_msg" hidden>
    <div class="modal-content confirm-modal">
        <div class="modal-header"><h2 id="confirm_title"><i class="ri-error-warning-line" aria-hidden="true"></i> <?= h('panel.modal.confirm.title') ?></h2><?= Ui::close('confirmModal') ?></div>
        <p id="confirm_msg" class="confirm-msg"></p>
        <div class="form-msg" id="confirm_form_msg" aria-live="assertive"></div>
        <div class="modal-footer modal-footer--center">
            <button type="button" class="btn btn-secondary" id="confirm_cancel" data-action="modal-close" data-modal="confirmModal"><?= h('panel.common.cancel') ?></button>
            <button type="button" class="btn" id="confirm_ok"><i class="ri-check-line" aria-hidden="true"></i> <?= h('panel.modal.confirm.ok') ?></button>
        </div>
    </div>
</div>
