<?php
declare(strict_types=1);

use App\I18n\Lang;
use App\Portal\PortalUi;
use App\Support\Html;

use function App\I18n\h;

?>
<!doctype html>
<html lang="<?= Html::e(Lang::current()) ?>">
<head><?php PortalUi::head(h('portal.down.title')); ?></head>
<body>
<main class="scene">
    <section class="card active" aria-labelledby="downTitle">
        <h1 id="downTitle"><?= h('portal.down.title') ?></h1>
        <p class="muted"><?= h('portal.err.try_later') ?></p>
        <a class="btn-action btn-link" href="portal.php"><?= h('portal.down.retry') ?></a>
    </section>
</main>
</body>
</html>
