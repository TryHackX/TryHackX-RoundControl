<?php
declare(strict_types=1);

namespace App\Panel;

use App\Admin\AuditLog;
use App\I18n\Lang;
use App\Support\Http;
use App\Support\Ip;
use App\Support\View;
use PDO;

use function App\I18n\t;

final class LogActions
{
    private const CSV_ROWS = 100000;

    public function __construct(
        private PDO $pdo,
        private LogRepository $logs,
        private AuditLog $audit,
    ) {}

    public function ajaxLog(string $list): void
    {
        $q     = ListQuery::read();
        $total = $this->logs->count($list, $q['search']);
        $page  = Pagination::clamp($q['page'], $total, $q['per']);
        $rows  = $this->logs->rows($list, $q['search'], LogRepository::sort($list, $q['sort']), $q['per'], ($page - 1) * $q['per']);
        Http::json([
            'html'       => View::render(Ui::TPL . '/partials/' . $list . '_rows.php', ['rows' => $rows]),
            'pagination' => Pagination::render($page, $q['per'], $total, $list, t('pager.showing')),
            'page'       => $page,
            'total'      => $total,
        ]);
    }

    public function ajaxStats(): void
    {
        Http::json(['ok' => true] + Stats::collect($this->pdo));
    }

    public function export(): never
    {
        $list = (string) ($_POST['log_export'] ?? '');
        if (!LogRepository::known($list)) {
            http_response_code(404);
            exit;
        }
        $q = ListQuery::read();
        $this->audit->log('LOG_EXPORT', Lang::site('audit.log_export', ['list' => Lang::site('panel.logs.' . $list . '.title')]));
        session_write_close();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="roundcontrol-' . $list . '-' . date('Ymd-His') . '.csv"');
        header('Cache-Control: no-store');
        $out  = fopen('php://output', 'wb');
        fwrite($out, "\xEF\xBB\xBF");
        $head = false;
        $n    = 0;
        foreach ($this->logs->rows($list, $q['search'], LogRepository::sort($list, $q['sort'])) as $row) {
            $row['ip'] = (string) Ip::toStr((string) $row['ip']);
            if (!$head) {
                fputcsv($out, array_keys($row), ';', '"', '');
                $head = true;
            }
            fputcsv($out, array_map([self::class, 'cell'], $row), ';', '"', '');
            if (++$n >= self::CSV_ROWS) {
                break;
            }
        }
        exit;
    }

    // A cell that starts with one of these characters would run as a formula in a spreadsheet.
    private static function cell(mixed $value): string
    {
        $text = str_replace(["\r", "\n"], ' ', (string) $value);
        return $text !== '' && str_contains("=+-@\t", $text[0]) ? "'" . $text : $text;
    }
}
