<?php
declare(strict_types=1);

namespace App\Panel;

use App\Admin\AuditLog;
use App\I18n\Lang;
use App\System\Fail2ban;
use App\System\JailConfig;

use function App\I18n\t;

final class Fail2banActions
{
    public function __construct(
        private AuditLog $audit,
        private Reauth $reauth,
        private ActionResult $r,
    ) {}

    public function saveFail2ban(): void
    {
        $plan = JailConfig::plan($_POST);
        if ($plan === null) {
            $this->r->error = t('panel.f2b.unavailable');
            return;
        }
        if ($plan['errors'] !== []) {
            $this->r->error = t('msg.f2b.nothing_saved') . ' ' . implode(' ', $plan['errors']);
            return;
        }
        $notes = $plan['notes'] === [] ? '' : ' ' . implode(' ', $plan['notes']);
        if ($plan['changes'] === []) {
            $this->r->success = t('msg.f2b.unchanged') . $notes;
            $this->r->values  = self::formValues();
            return;
        }
        if (!$this->reauth->required('fail2ban', Lang::site('audit.reauth_what_fail2ban'))) {
            return;
        }
        $failed = JailConfig::install($plan['text']);
        if ($failed !== null) {
            $this->r->error = $failed;
            return;
        }
        $this->audit->log('FAIL2BAN_UPDATE', implode('; ', $plan['changes']));
        $this->r->success = t('msg.f2b.saved') . $notes;
        $this->r->keep    = $notes !== '';
        $this->r->values  = self::formValues();
        $this->r->data['jails'] = Fail2ban::jails() ?? [];
        $this->r->refresh('bans', 'stats', 'audit');
    }

    /** @return array<string,string|bool> */
    public static function formValues(): array
    {
        $kinds = JailConfig::fields();
        $out   = [];
        foreach (JailConfig::state(JailConfig::load()) as $name => $field) {
            $kind = $kinds[$name][2];
            if ($kind === 'check') {
                $out[$name] = $field['value'] === '1';
                continue;
            }
            if ($kind !== 'time' && $kind !== 'bantime') {
                $out[$name] = $field['value'];
                continue;
            }
            $sec = JailConfig::seconds($field['value']);
            [$n, $unit] = $sec === null ? ['', 'm'] : ($sec < 0 ? ['', 'forever'] : JailConfig::split($sec));
            $out[$name] = (string) $n;
            $out[$name . '_unit'] = $unit;
        }
        return $out;
    }
}
