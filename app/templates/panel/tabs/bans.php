<?php
declare(strict_types=1);

use App\Panel\TempBans;
use App\Panel\Ui;
use App\Support\Html;

use function App\I18n\h, App\I18n\html, App\I18n\t;

/**
 * @var string $csrf
 * @var string $tab
 * @var bool $f2bAvail
 * @var bool $bansLoaded
 * @var string[] $jails
 * @var string $bansRowsHtml
 * @var array<string,array<string,mixed>> $lists
 */
$choice = array_values(array_diff($jails, [TempBans::JAIL]));
?>
<section <?= Ui::tab('bans', $tab) ?> data-loaded="<?= (int) $bansLoaded ?>">
    <div class="tab-head">
        <h2><i class="ri-prohibited-line" aria-hidden="true"></i> <?= h('panel.bans.title') ?></h2>
        <button type="button" class="btn btn-warning" data-action="open-scanner"><i class="ri-radar-line" aria-hidden="true"></i> <?= h('panel.bans.scanner') ?></button>
    </div>
    <div id="f2b-off"<?= $f2bAvail ? ' hidden' : '' ?>><?= Ui::notice('err', 'panel.bans.unavailable') ?></div>

    <div class="settings-card settings-card--wide manual-ban-card" id="manual-ban"<?= $choice === [] && $bansLoaded ? ' hidden' : '' ?>>
        <?= Ui::cardHead('ri-hammer-line', 'panel.bans.manual.title') ?>
        <div class="settings-card-body">
            <form method="POST" class="manual-ban-form" data-ajax data-confirm="ban">
                <?= Ui::hidden($csrf, 'bans', 'f2b_ban') ?>
                <div class="manual-ban-field grow">
                    <label for="f2b_ip"><?= h('panel.bans.manual.ip') ?></label>
                    <input type="text" id="f2b_ip" name="f2b_ip" required placeholder="<?= h('panel.bans.manual.ip_placeholder') ?>"
                           pattern="[0-9a-fA-F.:]+" autocomplete="off" spellcheck="false">
                </div>
                <div class="manual-ban-field">
                    <label for="f2b_jail"><?= h('panel.bans.manual.jail') ?></label>
                    <select id="f2b_jail" name="f2b_jail" data-jails>
                        <?php foreach ($choice as $j): ?>
                            <option value="<?= Html::e($j) ?>"<?= $j === 'recidive' ? ' selected' : '' ?>><?= Html::e($j) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn btn-danger"><i class="ri-forbid-line" aria-hidden="true"></i> <?= h('panel.bans.manual.submit') ?></button>
            </form>
            <div class="help-text"><?= html('panel.bans.manual.help') ?></div>
        </div>
    </div>

    <div class="search-bar">
        <div class="adv-search">
            <input type="search" id="ban-search-input" autocomplete="off" aria-label="<?= h('panel.bans.search.label') ?>"
                   placeholder="<?= h('panel.bans.search.placeholder') ?>">
            <button type="button" class="adv-clear" data-adv-clear="ban-search-input" aria-label="<?= h('panel.search.clear') ?>" hidden><i class="ri-close-line" aria-hidden="true"></i></button>
        </div>
        <button type="button" class="btn btn-secondary" data-action="refresh-bans"><i class="ri-refresh-line" aria-hidden="true"></i> <?= h('panel.bans.refresh') ?></button>
    </div>
    <p id="bans-filter-note" hidden></p>
    <div class="table-responsive" data-list="bans">
        <table>
            <thead><tr>
                <?= Ui::th('bans', '0', t('panel.bans.th.jail')) ?>
                <?= Ui::th('bans', '1', t('panel.bans.th.ip')) ?>
                <?= Ui::th('bans', '2', t('panel.bans.th.reason')) ?>
                <?= Ui::th('bans', '3', t('panel.bans.th.expires')) ?>
                <th scope="col"><span class="th-inner"><?= h('panel.bans.th.action') ?></span></th>
            </tr></thead>
            <tbody id="bans-tbody"><?php if ($bansLoaded): ?><?= $bansRowsHtml ?><?php else: ?><tr class="empty-row"><td colspan="5" class="empty-state-text"><?= h('panel.common.loading') ?></td></tr><?php endif; ?></tbody>
        </table>
    </div>

    <h2><i class="ri-history-line" aria-hidden="true"></i> <?= h('panel.logs.history.title') ?></h2>
    <p class="card-lead"><?= h('panel.logs.history.lead') ?></p>
    <div class="search-bar">
        <div class="adv-search">
            <input type="search" id="history-search-input" autocomplete="off" aria-label="<?= h('panel.logs.history.search') ?>" placeholder="<?= h('panel.logs.history.search_ph') ?>">
            <button type="button" class="adv-clear" data-adv-clear="history-search-input" aria-label="<?= h('panel.search.clear') ?>" hidden><i class="ri-close-line" aria-hidden="true"></i></button>
        </div>
    </div>
    <?= Ui::log('history', (int) $lists['history']['total'], $lists['history'], [
        Ui::th('history', 'created', t('panel.logs.th.banned')),
        Ui::th('history', 'ip', t('panel.logs.th.ip')),
        Ui::th('history', 'jail', t('panel.logs.th.jail')),
        Ui::plainTh('panel.logs.th.reason'),
        Ui::th('history', 'ended', t('panel.logs.th.ended')),
    ]) ?>
</section>
