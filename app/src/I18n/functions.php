<?php
declare(strict_types=1);

namespace App\I18n;

function t(string $key, array $params = []): string
{
    return Lang::t($key, $params);
}

function h(string $key, array $params = []): string
{
    return Lang::h($key, $params);
}

function html(string $key, array $params = []): string
{
    return Lang::html($key, $params);
}
