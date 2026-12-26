<?php
declare(strict_types=1);

namespace App\Panel;

use App\Admin\AuditLog;
use App\I18n\Lang;
use App\Support\Http;
use App\Support\View;
use App\System\Health;

use function App\I18n\t;

final class HealthActions
{
    public function __construct(private AuditLog $audit, private ActionResult $r) {}

    public function ajaxHealth(): void
    {
        $report = Health::report();
        Http::json([
            'ok'    => true,
            'state' => $report['state'],
            'html'  => View::render(Ui::TPL . '/partials/health.php', ['report' => $report]),
        ]);
    }

    public function checkNow(): void
    {
        if (!Health::run()) {
            $this->r->error = t('msg.health.not_run');
            return;
        }
        $this->audit->log('HEALTH_CHECK', Lang::site('audit.health_check'));
        $this->r->success = t('msg.health.done');
        $this->r->refresh('health', 'audit');
    }
}
