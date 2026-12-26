<?php
declare(strict_types=1);

use App\Panel\Fail2banActions;
use App\Panel\Ui;
use App\Support\Html;
use App\System\JailConfig;

use function App\I18n\h;

/**
 * @var string $csrf
 * @var string $tab
 * @var array<string,array<string,string>>|null $f2bConfig
 */
$state  = JailConfig::state($f2bConfig);
$kinds  = JailConfig::fields();
$values = Fail2banActions::formValues();
$field  = static function (string $name, string $label, string $kind) use ($state, $values, $kinds): string {
    $on   = $state[$name]['source'] === 'file';
    $dis  = $on ? '' : ' disabled';
    $id   = 'f_' . $name;
    $val  = Html::e((string) $values[$name]);
    $hint = ' aria-describedby="' . $id . '_help"';
    $max  = $kind === 'float' ? 10 : 100;
    $html = '<div class="form-group"><label for="' . $id . '">' . h($label) . '</label>';
    if ($kind === 'time' || $kind === 'bantime') {
        $unit = $values[$name . '_unit'];
        $html .= '<div class="unit-row"><input type="number" id="' . $id . '" name="' . $name . '" min="1" step="1" inputmode="numeric" value="' . $val . '"' . $dis . $hint . ($unit === 'forever' ? ' hidden' : '') . '>'
            . '<select name="' . $name . '_unit" aria-label="' . h('panel.f2b.unit') . '"' . $dis . ' data-f2b-unit>';
        foreach (array_merge(array_keys(JailConfig::UNITS), $kind === 'bantime' ? ['forever'] : []) as $u) {
            $html .= '<option value="' . $u . '"' . ($u === $unit ? ' selected' : '') . '>' . h('panel.f2b.unit_' . $u) . '</option>';
        }
        $html .= '</select></div>';
    } else {
        $html .= '<input type="number" id="' . $id . '" name="' . $name . '" min="1" max="' . $max . '" step="' . ($kind === 'float' ? '0.1' : '1') . '" inputmode="decimal" value="' . $val . '"' . $dis . $hint . '>';
    }
    $html .= '<div class="help-text" id="' . $id . '_help">' . ($kind === 'time' || $kind === 'bantime'
        ? h('panel.f2b.range_time', ['name' => $kinds[$name][1]]) : h('panel.f2b.range', ['name' => $kinds[$name][1], 'max' => $max])) . '</div>';
    if (!$on) {
        $html .= '<div class="help-text">' . h($state[$name]['source'] === 'default' ? 'panel.f2b.from_default' : 'panel.f2b.not_in_file') . '</div>';
    }
    return $html . '</div>';
};
$cards = [
    'portal'   => 'ri-login-box-line',
    'dovecot'  => 'ri-inbox-line',
    'postfix'  => 'ri-send-plane-line',
    'recidive' => 'ri-repeat-line',
];
?>
<section <?= Ui::tab('fail2ban', $tab) ?>>
    <h2><i class="ri-fire-line" aria-hidden="true"></i> <?= h('panel.f2b.title') ?></h2>
    <p class="card-lead"><?= h('panel.f2b.lead') ?></p>
    <?php if ($f2bConfig === null): ?>
        <?= Ui::notice('err', 'panel.f2b.unavailable') ?>
    <?php else: ?>
    <form method="POST" data-ajax data-f2b-form data-busy-label="<?= h('panel.f2b.busy') ?>">
        <?= Ui::hidden($csrf, 'fail2ban', 'save_fail2ban') ?>
        <div class="settings-card settings-card--wide">
            <?= Ui::cardHead('ri-settings-line', 'panel.f2b.default.title') ?>
            <div class="settings-card-body">
                <p class="card-lead"><?= h('panel.f2b.default.lead') ?></p>
                <div class="f2b-row">
                    <?= $field('f2b_default_maxretry', 'panel.f2b.maxretry', 'retry') ?>
                    <?= $field('f2b_default_findtime', 'panel.f2b.findtime', 'time') ?>
                    <?= $field('f2b_default_bantime', 'panel.f2b.bantime', 'bantime') ?>
                </div>
                <?= Ui::toggle('f2b_default_bantime_increment', 'panel.f2b.default.increment', $state['f2b_default_bantime_increment']['value'] === '1', 'panel.f2b.default.increment_help') ?>
                <div class="f2b-row">
                    <?= $field('f2b_default_bantime_factor', 'panel.f2b.default.factor', 'float') ?>
                    <?= $field('f2b_default_bantime_maxtime', 'panel.f2b.default.maxtime', 'time') ?>
                </div>
                <?= Ui::area('f2b_default_ignoreip', 'panel.f2b.default.ignoreip', $state['f2b_default_ignoreip']['value'], 2, 'panel.f2b.default.ignoreip_help') ?>
            </div>
        </div>
        <div class="settings-grid f2b-grid">
            <?php foreach ($cards as $p => $icon):
                $has = isset($f2bConfig[JailConfig::JAILS[$p]]); ?>
            <div class="settings-card f2b-card" data-f2b-jail="<?= $p ?>">
                <?= Ui::cardHead($icon, 'panel.f2b.jail.' . $p) ?>
                <div class="settings-card-body">
                    <p class="card-lead"><?= h('panel.f2b.jail.' . $p . '_lead') ?></p>
                    <?php if (!$has): ?>
                        <?= Ui::notice('info', 'panel.f2b.no_section', ['jail' => JailConfig::JAILS[$p]]) ?>
                    <?php else: ?>
                        <?= Ui::toggle("f2b_{$p}_enabled", 'panel.f2b.jail.enable', $state["f2b_{$p}_enabled"]['value'] === '1') ?>
                        <?= $field("f2b_{$p}_maxretry", 'panel.f2b.maxretry', 'retry') ?>
                        <?= $field("f2b_{$p}_findtime", 'panel.f2b.findtime', 'time') ?>
                        <?= $field("f2b_{$p}_bantime", 'panel.f2b.bantime', 'bantime') ?>
                        <p class="summary-line" data-f2b-summary="<?= $p ?>" aria-live="polite"></p>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?= Ui::save('panel.f2b.save', 'ri-refresh-line') ?>
    </form>
    <?php endif; ?>
</section>
