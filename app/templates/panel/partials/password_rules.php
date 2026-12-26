<?php
declare(strict_types=1);

use function App\I18n\h;

/**
 * @var string $id
 * @var array<string,mixed> $pwd
 */
?>
<ul class="pwd-reqs" id="<?= $id ?>">
    <li data-req="len"><?= strtr(h('panel.pwd.min_chars'), [':n' => '<span data-bind="pwd_min_length">' . (int) $pwd['min'] . '</span>']) ?></li>
    <?php foreach (['upper' => 'up', 'digit' => 'dig', 'spec' => 'spec', 'common' => 'common'] as $rule => $req): ?>
        <li data-req="<?= $req ?>"<?= $pwd[$rule] ? '' : ' hidden' ?>><?= h('panel.pwd.' . $rule) ?></li>
    <?php endforeach; ?>
</ul>
