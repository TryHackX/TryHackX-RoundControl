<?php
declare(strict_types=1);

use App\Panel\Ui;

use function App\I18n\h, App\I18n\html;

/** @var string $csrf */
?>
<div id="totpDialog" class="modal" role="dialog" aria-modal="true" aria-labelledby="totpTitle" hidden>
    <div class="modal-content">
        <div class="modal-header"><h2 id="totpTitle"><i class="ri-smartphone-line" aria-hidden="true"></i> <?= h('panel.totp.title') ?></h2><?= Ui::close('totpDialog') ?></div>
        <form method="POST" data-ajax autocomplete="off">
            <?= Ui::hidden($csrf, 'security', 'totp_enable') ?>
            <ol class="steps">
                <li><?= html('panel.totp.step1') ?></li>
                <li><?= html('panel.totp.step2') ?>
                    <div class="totp-scan">
                        <div class="qr-box" id="totpQr" role="img" aria-label="<?= h('panel.totp.qr') ?>"></div>
                        <div class="totp-hand">
                            <a class="btn btn-small totp-open" id="totpOpen"><i class="ri-smartphone-line" aria-hidden="true"></i> <?= h('panel.totp.open_app') ?></a>
                            <p><?= h('panel.totp.by_hand') ?></p>
                            <code class="secret-grid" id="totpSecret"></code>
                            <button type="button" class="btn btn-small btn-secondary" data-action="copy-secret"><i class="ri-file-copy-line" aria-hidden="true"></i> <?= h('panel.totp.copy_key') ?></button>
                        </div>
                    </div>
                </li>
                <li><label for="totpCode"><?= h('panel.totp.step3') ?></label>
                    <input type="text" id="totpCode" name="code" class="code-input" inputmode="numeric" autocomplete="one-time-code" maxlength="8" pattern="[0-9 ]{6,8}" placeholder="000 000" required></li>
            </ol>
            <div class="form-msg" aria-live="assertive"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-action="modal-close" data-modal="totpDialog"><?= h('panel.common.cancel') ?></button>
                <button type="submit" class="btn"><i class="ri-check-line" aria-hidden="true"></i> <?= h('panel.totp.confirm') ?></button>
            </div>
        </form>
    </div>
</div>
