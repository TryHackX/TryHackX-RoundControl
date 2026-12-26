<?php
declare(strict_types=1);

namespace App\Panel;

use App\Support\Html;
use App\Support\View;

use function App\I18n\h;
use function App\I18n\html;

final class Ui
{
    public const TPL = APP_ROOT . '/templates/panel';

    public static function asset(string $file): string
    {
        return '../assets/' . $file . '?v=' . View::assetTag(PROJECT_ROOT . '/assets/' . $file);
    }

    public static function tab(string $id, string $active): string
    {
        return 'id="' . $id . '" class="tab-content' . ($id === $active ? ' active' : '') . '" role="tabpanel" aria-labelledby="tab-' . $id . '" tabindex="-1"';
    }

    public static function close(string $modal): string
    {
        return '<button type="button" class="modal-close" data-action="modal-close" data-modal="' . $modal . '" aria-label="' . h('panel.modal.close')
            . '"><i class="ri-close-line" aria-hidden="true"></i></button>';
    }

    public static function perPage(string $id, string $nav): string
    {
        return '<label for="' . $id . '">' . h('panel.per_page') . '</label><select id="' . $id . '" data-per="' . $nav . '">'
            . '<option value="10">10</option><option value="20" selected>20</option><option value="50">50</option><option value="100">100</option></select>';
    }

    public static function th(string $nav, string $col, string $label, string $sorted = '', string $extra = '', string $title = '', string $full = ''): string
    {
        $ind  = $sorted === '' ? '<i class="ri-arrow-up-down-line sort-placeholder"></i>'
            : '<i class="' . ($sorted === 'ASC' ? 'ri-arrow-up-line' : 'ri-arrow-down-line') . ' contrast-color"></i>';
        $aria = $sorted === '' ? '' : ' aria-sort="' . ($sorted === 'ASC' ? 'ascending' : 'descending') . '"';
        $text = $full !== '' ? '<abbr title="' . Html::e($full) . '">' . Html::e($label) . '</abbr>' : Html::e($label);
        return '<th class="sortable" scope="col" data-nav="' . $nav . '" data-col="' . $col . '" data-label="' . Html::e($full ?: $label) . '"' . $aria
            . '><span class="th-inner"><button type="button" class="th-sort"' . ($title !== '' ? ' title="' . Html::e($title) . '"' : '') . '><span class="th-label">' . $text
            . '</span><span class="sort-ind" aria-hidden="true">' . $ind . '</span></button>' . $extra . '</span></th>';
    }

    public static function plainTh(string $label): string
    {
        return '<th scope="col"><span class="th-inner">' . h($label) . '</span></th>';
    }

    /**
     * @param array{rows:string,pages:string} $part
     * @param string[] $heads
     */
    public static function log(string $list, int $total, array $part, array $heads): string
    {
        return '<div class="users-topbar"><div id="' . $list . '-total-text">' . html('panel.logs.total', ['n' => $total]) . '</div><div class="users-topbar-right">'
            . self::perPage($list . 'PerPage', $list)
            . '<button type="button" class="btn btn-small btn-secondary" data-action="export-log" data-nav="' . $list . '"><i class="ri-download-2-line" aria-hidden="true"></i> ' . h('panel.logs.export') . '</button></div></div>'
            . '<div class="table-responsive" data-list="' . $list . '"><table><thead><tr>' . implode('', $heads) . '</tr></thead><tbody id="' . $list . '-logs-tbody">' . $part['rows'] . '</tbody></table></div>'
            . '<div id="' . $list . '-logs-pagination" class="pagination-container">' . $part['pages'] . '</div>';
    }

    public static function messageSort(): string
    {
        return '<button type="button" class="qsort-ico" data-qsort="msgs" aria-pressed="false" aria-label="' . h('panel.users.qsort.label') . '"'
            . ' title="' . h('panel.users.qsort.title') . '"><i class="ri-mail-line" aria-hidden="true"></i><span class="qsort-n"></span></button>';
    }

    public static function sendHelp(int $limit): string
    {
        return strtr(html('panel.modal.send_limit.help'), [':limit' => '<b data-bind="daily_send_limit">' . $limit . '</b>']);
    }

    public static function hidden(string $csrf, string $tab, string $action): string
    {
        return '<input type="hidden" name="_csrf" value="' . Html::e($csrf) . '"><input type="hidden" name="_tab" value="' . $tab . '">'
            . '<input type="hidden" name="' . $action . '" value="1">';
    }

    public static function cardHead(string $icon, string $title, string $extra = ''): string
    {
        return '<div class="settings-card-header"><h3><i class="' . $icon . '" aria-hidden="true"></i> ' . h($title) . '</h3>' . $extra . '</div>';
    }

    /** @param array<string,int|string> $params */
    private static function help(string $id, string $key, array $params = []): string
    {
        return $key === '' ? '' : '<div class="help-text" id="' . $id . '_help">' . html($key, $params) . '</div>';
    }

    /** @param array<string,int|string> $params */
    public static function number(string $name, string $label, string|int $value, int $min, int $max, string $help = '', string $unit = '', array $params = []): string
    {
        $id    = 'f_' . $name;
        $input = '<input type="number" id="' . $id . '" name="' . $name . '" min="' . $min . '" max="' . $max . '" step="1" inputmode="numeric" value="' . Html::e((string) $value) . '"'
            . ($help === '' ? '' : ' aria-describedby="' . $id . '_help"') . '>';
        return '<div class="form-group"><label for="' . $id . '">' . h($label) . '</label>'
            . ($unit === '' ? $input : '<div class="unit-row">' . $input . '<span class="unit">' . h($unit) . '</span></div>')
            . self::help($id, $help, $params) . '</div>';
    }

    /** @param array<string,int|string> $params */
    public static function toggle(string $name, string $label, bool $on, string $help = '', array $params = []): string
    {
        $id = 'f_' . $name;
        return '<div class="form-group"><label class="switch"><input type="checkbox" id="' . $id . '" name="' . $name . '" value="1"' . ($on ? ' checked' : '')
            . ($help === '' ? '' : ' aria-describedby="' . $id . '_help"') . '><span class="switch-track" aria-hidden="true"></span><span class="switch-text">' . h($label) . '</span></label>'
            . self::help($id, $help, $params) . '</div>';
    }

    /** @param array<string,int|string> $params */
    public static function area(string $name, string $label, string $value, int $rows, string $help = '', array $params = [], string $placeholder = ''): string
    {
        $id = 'f_' . preg_replace('/[^a-z0-9]+/i', '_', $name);
        return '<div class="form-group"><label for="' . $id . '">' . h($label) . '</label><textarea id="' . $id . '" name="' . $name . '" rows="' . $rows . '" class="textarea-full"'
            . ($placeholder === '' ? ' spellcheck="false"' : ' placeholder="' . h($placeholder) . '"') . ($help === '' ? '' : ' aria-describedby="' . $id . '_help"') . '>'
            . Html::e($value) . '</textarea>' . self::help($id, $help, $params) . '</div>';
    }

    public static function save(string $label = 'panel.common.save', string $icon = 'ri-save-line'): string
    {
        return '<div class="form-actions"><button type="submit" class="btn"><i class="' . $icon . '" aria-hidden="true"></i> ' . h($label) . '</button></div>';
    }

    /** @param array<string,int|string> $params */
    public static function notice(string $kind, string $key, array $params = [], string $more = ''): string
    {
        $icon = ['err' => 'ri-error-warning-line', 'warn' => 'ri-alert-line', 'ok' => 'ri-checkbox-circle-line'][$kind] ?? 'ri-information-line';
        return '<div class="notice notice--' . $kind . '"><i class="' . $icon . '" aria-hidden="true"></i><div class="notice-text">' . html($key, $params) . '</div>' . $more . '</div>';
    }
}
