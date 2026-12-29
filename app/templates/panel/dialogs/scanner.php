<?php
declare(strict_types=1);

use App\Panel\Ui;
use function App\I18n\h, App\I18n\html;
?>
<div id="scannerModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="scannerTitle" hidden>
    <div class="modal-content scanner-modal">
        <div class="modal-header"><h2 id="scannerTitle"><i class="ri-radar-line" aria-hidden="true"></i> <?= h('panel.scanner.title') ?></h2><?= Ui::close('scannerModal') ?></div>
        <div class="scanner-params">
            <div class="scanner-field"><label for="scan_from"><?= h('panel.scanner.from') ?></label><input type="date" id="scan_from"></div>
            <div class="scanner-field"><label for="scan_to"><?= h('panel.scanner.to') ?></label><input type="date" id="scan_to"></div>
            <div class="scanner-field"><label for="scan_min"><?= h('panel.scanner.min') ?></label><input type="number" id="scan_min" value="10" min="1"></div>
            <button type="button" class="btn" id="scan_run"><i class="ri-search-line" aria-hidden="true"></i> <?= h('panel.scanner.run') ?></button>
            <button type="button" class="btn btn-secondary" id="scan_stop" hidden><i class="ri-stop-circle-line" aria-hidden="true"></i> <?= h('panel.scanner.stop') ?></button>
        </div>
        <div class="help-text"><?= html('panel.scanner.help') ?></div>
        <div id="scan_status" class="scan-status" hidden>
            <div class="scan-status-row">
                <span class="scan-status-label" id="scan_step_label"></span>
                <span class="scan-status-label" id="scan_status_label" role="status"></span>
                <span class="scan-status-count" id="scan_status_count"></span>
            </div>
            <div class="scan-progress-bar"><div class="scan-progress-fill" id="scan_progress_fill"></div></div>
            <div class="scan-steps" id="scan_steps"></div>
        </div>
        <div class="form-msg" aria-live="polite"></div>
        <div id="scan_results" class="scanner-results"><p class="empty-state-text"><?= html('panel.scanner.empty') ?></p></div>
    </div>
</div>
