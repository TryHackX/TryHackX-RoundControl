<?php
declare(strict_types=1);

use App\Panel\Ui;
use App\Support\View;
use App\Users\Registration;

use function App\I18n\h, App\I18n\html, App\I18n\t;

/**
 * @var string $tab
 * @var array<string,array<string,mixed>> $lists
 * @var array<int,array<string,mixed>> $pending
 */
?>
<section <?= Ui::tab('users', $tab) ?>>
    <div class="tab-head">
        <h2><i class="ri-user-line" aria-hidden="true"></i> <?= h('panel.users.title') ?></h2>
        <button type="button" class="btn" data-action="add-user"><i class="ri-user-add-line" aria-hidden="true"></i> <?= h('panel.users.add') ?></button>
    </div>

    <div class="settings-card settings-card--wide pending-card" id="pending-card" data-list="pending"<?= $pending === [] && Registration::mode() !== 'approval' ? ' hidden' : '' ?>>
        <?= Ui::cardHead('ri-user-follow-line', 'panel.pending.title', '<span class="tab-badge" id="pending-count"' . ($pending === [] ? ' hidden' : '') . '>' . count($pending) . '</span>') ?>
        <div class="settings-card-body">
            <p class="card-lead"><?= h('panel.pending.lead', ['days' => Registration::PENDING_DAYS]) ?></p>
            <div id="pending-rows"><?= View::render(Ui::TPL . '/partials/pending_rows.php', ['rows' => $pending]) ?></div>
        </div>
    </div>

    <div class="search-bar">
        <div class="adv-search">
            <input type="search" id="user-search-input" autocomplete="off" aria-label="<?= h('panel.users.search.label') ?>" aria-describedby="user-search-hint"
                   placeholder="<?= h('panel.users.search.placeholder') ?>">
            <button type="button" class="adv-clear" data-adv-clear="user-search-input" aria-label="<?= h('panel.search.clear') ?>" hidden><i class="ri-close-line" aria-hidden="true"></i></button>
        </div>
    </div>
    <div class="help-text search-hint" id="user-search-hint"><?= html('panel.users.search.hint') ?></div>
    <div class="users-topbar">
        <div>
            <span id="total-results-text"><?= html('panel.users.total', ['n' => (int) $lists['users']['total']]) ?></span>
            <span id="users-page-filter" class="page-filter-note" aria-live="polite" hidden></span>
            <span class="sort-hint" title="<?= h('panel.users.sort_hint_title') ?>"><i class="ri-information-line" aria-hidden="true"></i> <?= h('panel.users.sort_hint') ?></span>
        </div>
        <div class="users-topbar-right">
            <button type="button" class="btn btn-small btn-secondary users-more" data-action="all-columns" aria-pressed="false"><i class="ri-list-check-2" aria-hidden="true"></i> <?= h('panel.users.all_columns') ?></button>
            <?= Ui::perPage('perPage', 'users') ?>
        </div>
    </div>
    <div class="table-responsive" data-list="users">
        <table>
            <thead><tr>
                <?= Ui::th('users', 'id', t('panel.users.th.id'), 'DESC') ?>
                <?= Ui::th('users', 'email', t('panel.users.th.email')) ?>
                <?= Ui::th('users', 'created', t('panel.users.th.created')) ?>
                <?= Ui::th('users', 'last_login', t('panel.users.th.last_login'), '', '', '', t('panel.users.th.last_login_full')) ?>
                <?= Ui::th('users', 'reg_ip', t('panel.users.th.reg_ip'), '', '', '', t('panel.users.th.reg_ip_full')) ?>
                <th scope="col"><span class="th-inner"><abbr title="<?= h('panel.users.th.last_ip_full') ?>"><?= h('panel.users.th.last_ip') ?></abbr></span></th>
                <?= Ui::th('users', 'quota', t('panel.users.th.quota')) ?>
                <?= Ui::th('users', 'usage', t('panel.users.th.usage'), '', Ui::messageSort(), t('panel.users.th.usage_title')) ?>
                <th scope="col" class="col-actions"><span class="th-inner"><?= h('panel.users.th.actions') ?></span></th>
            </tr></thead>
            <tbody id="users-tbody"><?= $lists['users']['rows'] ?></tbody>
        </table>
    </div>
    <div id="users-pagination" class="pagination-container"><?= $lists['users']['pages'] ?></div>

    <details class="settings-card settings-card--wide fold-card" id="deleted-card" data-list="deleted">
        <summary class="settings-card-header"><h3><i class="ri-delete-bin-line" aria-hidden="true"></i> <?= h('panel.deleted.title') ?></h3></summary>
        <div class="settings-card-body">
            <p class="card-lead"><?= h('panel.deleted.lead') ?></p>
            <div id="deleted-rows"><p class="empty-state-text"><?= h('panel.common.loading') ?></p></div>
        </div>
    </details>
</section>
