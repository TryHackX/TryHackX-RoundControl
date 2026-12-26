<?php
declare(strict_types=1);

namespace App\Panel;

use function App\I18n\t;

final class ActionResult
{
    public string $success = '';
    public string $error   = '';
    /** @var string[] */
    public array $refresh = [];
    /** @var array<string,string|bool> */
    public array $values = [];
    /** @var array<string,mixed> */
    public array $data = [];
    public bool $done   = false;
    public bool $keep   = false;
    public bool $csrf   = false;
    public bool $ended  = false;
    public bool $reauth = false;
    public bool $confirm = false;

    public function refresh(string ...$lists): void
    {
        $this->refresh = array_values(array_unique(array_merge($this->refresh, $lists)));
    }

    public function confirmed(string $title, string $text, string $button = ''): bool
    {
        if (!empty($_POST['confirmed'])) {
            return true;
        }
        $this->confirm = true;
        $this->error   = isset($_POST['_ajax']) ? '' : t('reauth.needs_js');
        $this->data    = array_filter(['confirm_title' => $title, 'confirm_text' => $text, 'confirm_ok' => $button]) + $this->data;
        return false;
    }

    /** @return array<string,mixed> */
    public function json(): array
    {
        $out = ['ok' => $this->error === '' && !$this->reauth && !$this->confirm, 'msg' => $this->success, 'error' => $this->error];
        foreach (['refresh', 'values', 'data'] as $list) {
            if ($this->$list !== []) {
                $out[$list] = $this->$list;
            }
        }
        foreach (['done', 'keep', 'csrf', 'reauth', 'confirm'] as $flag) {
            if ($this->$flag) {
                $out[$flag] = true;
            }
        }
        if ($this->ended) {
            $out['auth'] = true;
        }
        return $out;
    }
}
