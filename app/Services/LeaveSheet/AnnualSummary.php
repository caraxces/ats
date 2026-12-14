<?php

namespace App\Services\LeaveSheet;

use App\Models\AppSetting;
use App\Models\User;
use App\Services\Google\GoogleException;
use App\Services\LeaveRules;
use Illuminate\Http\Client\ConnectionException;

/**
 * Đọc bảng tổng hợp phép năm ("Annual Leave <năm>") từ Sheet theo cấu trúc cột động,
 * lưu cache vào AppSetting và lọc dòng theo phạm vi quyền xem của từng vai trò.
 */
final class AnnualSummary
{
    /** Các cột luôn xem là chữ (không căn phải như số). */
    private const TEXT_COLUMNS = [
        'employee code',
        'employee name',
        'dept',
        'department',
        'bộ phận',
        'phòng ban',
        'tittle',
        'title',
        'chức danh',
        'category',
        'joined date',
        'note',
        'ghi chú',
    ];

    /** Loại bảng tổng hợp → tab trên Sheet: phép năm (theo cấu hình balance_tab) | nghỉ không lương. */
    public const KINDS = ['annual' => 'Phép năm', 'unpaid' => 'Không lương'];

    public static function cacheKey(int $year, string $kind = 'annual'): string
    {
        return "leave_{$kind}_summary_{$year}";
    }

    public static function tabName(int $year, ?array $cfg = null, string $kind = 'annual'): string
    {
        return $kind === 'unpaid' ? "Unpaid Leave {$year}"
            : BalanceImport::tabName($year, ($cfg ?? Settings::get())['balance_tab'] ?? null);
    }

    /**
     * Đọc tab tổng hợp phép năm, giữ nguyên chuỗi hiển thị trên Sheet và gắn employee_id.
     *
     * @return array{
     *     year: int,
     *     tab: string,
     *     columns: list<string>,
     *     numeric: list<bool>,
     *     rows: list<array{employee_id: ?string, cells: list<string>}>,
     *     fetched_at: string,
     * }
     */
    public function read(int $year, SheetSource $src, ?string $tab = null): array
    {
        $tab ??= self::tabName($year);
        // FORMATTED_VALUE giữ nguyên chuỗi hiển thị trên Sheet ("1-Jan-2020", "12.5", "-0.5") thay vì serial/float.
        $raw = array_values($src instanceof GoogleSheetSource
            ? $src->api->getValues($src->spreadsheetId, Parser::a1($tab), 'FORMATTED_VALUE')
            : $src->values($tab));

        $headerIdx = null;
        foreach ($raw as $i => $r) {
            if (Parser::norm($r[0] ?? '') === 'employee code') {
                $headerIdx = $i;
                break;
            }
        }
        if ($headerIdx === null) {
            throw new \RuntimeException('Tab "'.$tab.'" không có dòng tiêu đề "Employee Code".');
        }

        $columns = [];
        $colIndices = [];
        $nameCol = null;
        foreach ($raw[$headerIdx] as $j => $cell) {
            $title = self::cellStr($cell);
            if ($title === '') {
                continue;
            }
            $columns[] = $title;
            $colIndices[] = $j;
            if ($nameCol === null && str_starts_with(Parser::norm($title), 'employee name')) {
                $nameCol = $j;
            }
        }

        $index = EmployeeIndex::load((array) (Settings::get()['aliases'] ?? []));
        $outRows = [];
        foreach (array_slice($raw, $headerIdx + 1) as $r) {
            $rawCode = self::cellStr($r[$colIndices[0]] ?? '');
            $code = Parser::code($rawCode);
            if ($code === null || Parser::norm($rawCode) === 'employee code') {
                continue;
            }
            $cells = [];
            foreach ($colIndices as $j) {
                $cells[] = self::cellStr($r[$j] ?? '');
            }
            $name = $nameCol !== null ? Parser::str($r[$nameCol] ?? null) : null;
            [$empId, $how] = $index->match($code, null, $name);
            $outRows[] = [
                'employee_id' => $empId,
                'match' => $how,
                'cells' => $cells,
            ];
        }

        return [
            'year' => $year,
            'tab' => $tab,
            'columns' => $columns,
            'numeric' => $this->detectNumericColumns($columns, $outRows),
            'rows' => $outRows,
            'fetched_at' => now()->toIso8601String(),
        ];
    }

    public static function cached(int $year, string $kind = 'annual'): ?array
    {
        $v = AppSetting::read(self::cacheKey($year, $kind));

        return is_array($v) && is_array($v['columns'] ?? null) && is_array($v['rows'] ?? null) ? $v : null;
    }

    public function refresh(int $year, ?SheetSource $src = null, ?string $userId = null, string $kind = 'annual'): array
    {
        $cfg = Settings::get();
        $src ??= GoogleSheetSource::fromSettings($cfg);
        try {
            $data = $this->read($year, $src, self::tabName($year, $cfg, $kind));
        } catch (ConnectionException $e) {
            throw new \RuntimeException('Không kết nối được Google Sheets: '.$e->getMessage(), 0, $e);
        }
        AppSetting::write(self::cacheKey($year, $kind), $data, $userId);

        return $data;
    }

    /** Bản đã lưu; chưa có thì đọc Sheet ngay khi $fetch (chỉ HR — người khác không kích hoạt gọi Google). */
    public function get(int $year, bool $fetch = true, string $kind = 'annual'): array
    {
        if (($cached = self::cached($year, $kind)) !== null) {
            return $cached;
        }
        $empty = [
            'year' => $year,
            'tab' => self::tabName($year, null, $kind),
            'columns' => [],
            'numeric' => [],
            'rows' => [],
            'fetched_at' => null,
        ];
        if (! $fetch) {
            return $empty;
        }

        try {
            return $this->refresh($year, kind: $kind);
        } catch (GoogleException|\RuntimeException $e) {
            return $empty + [
                'error' => $e->getMessage(),
                'needs_reconnect' => $e instanceof GoogleException && $e->needsReconnect,
            ];
        }
    }

    /**
     * Lọc dòng bảng tổng hợp theo phạm vi người xem: HR thấy hết, quản lý thấy mình + cấp dưới trực tiếp,
     * nhân viên chỉ dòng của mình. Ngoài HR chỉ tính dòng khớp chắc chắn (đúng mã hoặc HR gắn tay).
     */
    public static function scopeRows(array $rows, User $u): array
    {
        if ($u->isHr()) {
            return array_values($rows);
        }
        if (! $u->employee_id) {
            return [];
        }
        $allowed = $u->base() === 'manager'
            ? array_values(array_unique([$u->employee_id, ...LeaveRules::reportIds($u)]))
            : [$u->employee_id];

        return array_values(array_filter(
            $rows,
            fn (array $r) => ! empty($r['employee_id']) && in_array($r['employee_id'], $allowed, true)
                && in_array($r['match'] ?? null, ['code', 'alias'], true),
        ));
    }

    /**
     * @param  list<string>  $columns
     * @param  list<array{employee_id: ?string, cells: list<string>}>  $rows
     * @return list<bool>
     */
    private function detectNumericColumns(array $columns, array $rows): array
    {
        $numeric = [];
        foreach ($columns as $c => $title) {
            $norm = Parser::norm($title);
            if (in_array($norm, self::TEXT_COLUMNS, true)) {
                $numeric[] = false;

                continue;
            }
            $hasValue = false;
            $allNumeric = true;
            foreach ($rows as $row) {
                $v = $row['cells'][$c] ?? '';
                if ($v === '' || $v === '-' || $v === '—') {
                    continue;
                }
                $hasValue = true;
                if (! preg_match('/^-?\d+(?:[.,]\d+)?$/', $v)) {
                    $allNumeric = false;
                    break;
                }
            }
            $numeric[] = $hasValue
                ? $allNumeric
                : (bool) preg_match('/^(seniority|yty\.|balance|taken|total|ytd|\d{4}$)/i', $norm);
        }

        return $numeric;
    }

    private static function cellStr(mixed $v): string
    {
        if ($v === null || is_bool($v)) {
            return '';
        }

        return trim(str_replace("\u{00A0}", ' ', (string) $v));
    }
}
