<?php
declare(strict_types=1);

use App\I18n\Lang;
use App\Panel\Ui;
use App\Support\Html;

use function App\I18n\h;

/**
 * @var string $csrf
 * @var array<string,mixed> $settings
 */
?>
<div class="settings-card settings-card--wide" id="texts-card">
    <?= Ui::cardHead('ri-article-line', 'panel.texts.title') ?>
    <div class="settings-card-body">
        <p class="card-lead"><?= h('panel.texts.lead') ?></p>
        <form method="POST" data-ajax>
            <?= Ui::hidden($csrf, 'settings', 'update_texts') ?>
            <?php foreach ($settings['texts'] as $lang => $text): ?>
                <details class="text-lang"<?= $lang === Lang::defaultLanguage() ? ' open' : '' ?>>
                    <summary><?= Html::e(Lang::name($lang)) ?><?php if ($text['forgot'] !== '' || $text['rules'] !== ''): ?> <span class="badge badge-success"><?= h('panel.texts.filled') ?></span><?php endif; ?></summary>
                    <div class="text-pair">
                        <?= Ui::area('texts[forgot_text.' . $lang . ']', 'panel.texts.forgot', $text['forgot'], 5, 'panel.texts.forgot_help', [], 'panel.texts.forgot_ph') ?>
                        <div>
                            <?= Ui::area('texts[rules_text.' . $lang . ']', 'panel.texts.rules', $text['rules'], 5, 'panel.texts.rules_help', [], 'panel.texts.rules_ph') ?>
                            <?php if ($text['rules'] === ''): ?>
                                <button type="button" class="btn btn-small btn-secondary" data-action="sample-text" data-for="f_texts_rules_text_<?= Html::e(str_replace('-', '_', $lang)) ?>_" data-text="<?= Html::e($text['sample']) ?>"><i class="ri-article-line" aria-hidden="true"></i> <?= h('panel.texts.sample') ?></button>
                            <?php endif; ?>
                        </div>
                    </div>
                </details>
            <?php endforeach; ?>
            <?= Ui::save() ?>
        </form>
    </div>
</div>
