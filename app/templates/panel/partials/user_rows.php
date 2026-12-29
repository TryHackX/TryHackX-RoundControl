<?php
declare(strict_types=1);

use App\Panel\Quota;
use App\Support\Html;

use function App\I18n\h;
use function App\I18n\t;

/** @var array<int,array<string,mixed>> $users */
if ($users === []): ?>
<tr class="empty-row"><td colspan="9" class="empty-state-text"><?= h('rows.no_users') ?></td></tr>
<?php endif;
foreach ($users as $u):
    $id = (int) $u['id'];
    $mb = (int) $u['quota_mb'];
    $em = Html::e($u['email']);
    $who = ['email' => (string) $u['email']];
    $ips = [];
    foreach (['first' => 'first_login_ip', 'prev' => 'prev_login_ip', 'last' => 'last_login_ip'] as $kind => $column) {
        if (!empty($u[$column])) {
            $ips[(string) $u[$column]][] = $kind;
        }
    }
    $when   = static fn(?string $at): string => $at === null ? '<span class="text-placeholder">—</span>' : '<span>' . implode('</span> <span>', explode(' ', Html::e($at), 2)) . '</span>';
    $button = static fn(string $action, string $class, string $icon, string $key): string => '<button type="button" class="btn btn-small ' . $class . '" data-action="' . $action . '" data-id="' . $id . '" data-email="' . $em
        . '" aria-label="' . h('rows.' . $key . '_aria', $who) . '" title="' . h('rows.' . $key . '_aria', $who) . '"><i class="' . $icon . '" aria-hidden="true"></i> <span class="btn-label">' . h('rows.' . $key) . '</span></button>'; ?>
<tr data-id="<?= $id ?>">
    <td data-label="<?= h('panel.users.th.id') ?>"><?= $id ?></td>
    <td class="email-cell"><strong><?= $em ?></strong></td>
    <td class="when-cell" data-label="<?= h('panel.users.th.created') ?>"><?= $when($u['created_at']) ?></td>
    <td class="when-cell" data-label="<?= h('panel.users.th.last_login') ?>"><?= $when($u['last_login']) ?></td>
    <td class="ips-cell" data-label="<?= h('panel.users.th.reg_ip') ?>"><?php if (!empty($u['reg_ip'])): ?><button type="button" class="badge-ip badge-ip-reg" title="<?= h('rows.reg_ip_title') ?>" data-action="search-ip" data-ip="<?= Html::e($u['reg_ip']) ?>"><?= Html::ip($u['reg_ip']) ?></button><?php else: ?><span class="text-placeholder">—</span><?php endif; ?></td>
    <td class="ips-cell" data-label="<?= h('panel.users.th.last_ip') ?>"><?php if ($ips !== []): ?><div class="ip-stack"><?php foreach ($ips as $ip => $kinds): ?><button type="button" class="badge-ip badge-ip-<?= implode('-', $kinds) ?>" title="<?= h('rows.ip_click_search', ['what' => implode(', ', array_map(static fn(string $k): string => t('rows.ip_' . $k), $kinds))]) ?>" data-action="search-ip" data-ip="<?= Html::e((string) $ip) ?>"><?= Html::ip((string) $ip) ?></button><?php endforeach; ?></div><?php else: ?><span class="text-placeholder">—</span><?php endif; ?></td>
    <td data-label="<?= h('panel.users.th.quota') ?>">
        <div class="quota-dis">
            <span class="quota-display"><?= Html::e(Quota::display($mb)) ?></span>
            <button type="button" class="btn btn-xs" data-action="quota" data-id="<?= $id ?>" data-email="<?= $em ?>" data-quota="<?= $mb ?>" data-send-limit="<?= $u['daily_send_limit'] === null ? '' : (int) $u['daily_send_limit'] ?>" aria-label="<?= h('rows.quota_aria', $who) ?>" title="<?= h('rows.quota_title') ?>"><i class="ri-edit-line" aria-hidden="true"></i></button>
        </div>
    </td>
    <td class="usage-cell" data-label="<?= h('panel.users.th.usage') ?>"><span class="usage-wait">…</span></td>
    <td class="col-actions">
        <div class="actions-col">
            <?= $button('reset-pass', 'btn-secondary', 'ri-key-2-line', 'pass') ?>
            <?= $button('show-connections', 'btn-secondary', 'ri-links-line', 'connections') ?>
            <?= $button('ban', 'btn-warning', 'ri-forbid-line', 'ban') ?>
            <?= $button('delete', 'btn-danger', 'ri-delete-bin-line', 'delete') ?>
        </div>
    </td>
</tr>
<?php endforeach; ?>
