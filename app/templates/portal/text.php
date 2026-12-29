<?php
declare(strict_types=1);

use App\I18n\Lang;
use App\Portal\PortalUi;
use App\Support\Html;

use function App\I18n\h;

/**
 * @var string $title
 * @var string $text
 */
?>
<!doctype html>
<html lang="<?= Html::e(Lang::current()) ?>">
<head><?php PortalUi::head(Html::e($title)); ?></head>
<body>
<?php $langSwitchClass = 'lang-switch--portal'; include __DIR__ . '/../partials/lang_switch.php'; ?>
<main class="scene scene--wide">
    <section class="card active" aria-labelledby="textTitle">
        <h1 id="textTitle"><?= Html::e($title) ?></h1>
        <div class="long-text"><?= nl2br(Html::e($text)) ?></div>
        <a class="link-btn back-link" href="portal.php?webmail=1"><?= h('portal.back_to_portal') ?></a>
    </section>
</main>
<?php $footerInPanel = false; include __DIR__ . '/../partials/footer.php'; ?>
</body>
</html>
