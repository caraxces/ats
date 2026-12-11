<?php

namespace App\Services\LeaveSheet;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Services\LeaveRules;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Nhập hạn mức phép năm từ tab "Annual Leave <năm>" → leave_balances (annual, năm đó).
 *
 * Ý nghĩa các cột của Sheet (đã đối chiếu công thức trên dữ liệu thật):
 *   TOTAL.<năm>       số ngày phép được hưởng trong năm
 *   TOTAL.AL<năm>     tổng số ngày phép năm đã nghỉ trong năm (= cộng các cột tháng)
 *   TAKEN.AL<năm>     phần trừ vào phép năm nay (= đã nghỉ − phép năm trước còn lại, chỉ dùng được trong quý 1)
 *   BALANCE.AL<năm>   còn lại (= TOTAL.<năm> − TAKEN.AL<năm>)
 * Hệ thống tính "còn lại = hạn mức − đã nghỉ", nên hạn mức nhập vào = TOTAL.<năm> + phép năm trước đã dùng
 * (TOTAL.AL − TAKEN.AL) — số còn lại trong hệ thống khớp BALANCE trên Sheet khi số đã nghỉ khớp.
 */
final class BalanceImport
{
    public function __construct(private readonly SheetSource $source) {}

    public static function tabName(int $year, ?string $pattern = null): string
    {
        return str_replace('{year}', (string) $year, $pattern ?: 'Annual Leave {year}');
    }

    /** @return array{tab: string, year: int, rows: list<array>, unmatched: int, matched: int, diff: int} */
    public function preview(int $year, string $tab): array
    {
        $rows = $this->source->values($tab);
        [$hi, $cols] = $this->header($rows, $year);
        if ($hi === null) {
            throw new \RuntimeException('Tab "'.$tab.'" không có hàng tiêu đề "Employee Code" + "TOTAL" trong 10 dòng đầu.');
        }
        $byCode = [];
        foreach (Employee::query()->get(['id', 'employee_code', 'full_name']) as $e) {
            if ($c = Parser::code($e->employee_code)) {
                $byCode[$c] = $e;
            }
        }
        $out = [];
        foreach (array_slice($rows, $hi + 1) as $r) {
            $code = Parser::code(Parser::cell($r, $cols['code']));
            $total = Parser::num(Parser::cell($r, $cols['total']));
            if (! $code || ! preg_match('/\d/', $code) || $total === null) {
                continue; // dòng trống, dòng tổng cộng…
            }
            $e = $byCode[$code] ?? null;
            $num = fn (?int $col) => $col !== null ? Parser::num(Parser::cell($r, $col)) : null;
            $usedAll = $num($cols['used_all']);      // tổng đã nghỉ trong năm
            $takenAl = $num($cols['taken']);         // phần trừ vào phép năm nay
            $bal = $num($cols['balance']);
            $carry = $usedAll !== null && $takenAl !== null ? round($usedAll - $takenAl, 1) : 0.0; // phép năm trước đã dùng
            $taken = $usedAll ?? $takenAl;
            $sys = $e ? LeaveRules::balance($e->id, $year) : null;
            $out[] = [
                'employee_code' => $code,
                'sheet_name' => Parser::str(Parser::cell($r, $cols['name'])),
                'employee_id' => $e?->id,
                'full_name' => $e?->full_name,
                'entitlement' => round($total, 1),
                'carry_used' => $carry,
                'total' => round($total + $carry, 1),
                'sheet_taken' => $taken,
                'sheet_balance' => $bal,
                'system_total' => $sys['total'] ?? null,
                'system_used' => $sys['used'] ?? null,
                'taken_diff' => $sys && $taken !== null ? round($taken - $sys['used'], 2) : null,
            ];
        }
        $matched = array_filter($out, fn ($r) => $r['employee_id']);

        return [
            'tab' => $tab, 'year' => $year, 'rows' => $out,
            'matched' => count($matched), 'unmatched' => count($out) - count($matched),
            'diff' => count(array_filter($matched, fn ($r) => $r['taken_diff'] !== null && abs($r['taken_diff']) > 0.01)),
        ];
    }

    /** Ghi TOTAL vào leave_balances cho các nhân sự khớp mã. */
    public function apply(int $year, string $tab): array
    {
        $p = $this->preview($year, $tab);
        $rows = array_values(array_map(fn ($r) => [
            'employee_id' => $r['employee_id'], 'year' => $year, 'type_key' => 'annual', 'days_total' => min(9999.9, $r['total']),
            'note' => 'Từ Sheet: được hưởng '.$r['entitlement'].($r['carry_used'] ? ' + phép năm trước đã dùng '.$r['carry_used'] : ''),
        ], array_filter($p['rows'], fn ($r) => $r['employee_id'])));
        // Hai dòng cùng mã: lấy dòng sau.
        $rows = array_values(array_column($rows, null, 'employee_id'));
        DB::transaction(fn () => $rows && LeaveBalance::upsert($rows, ['employee_id', 'year', 'type_key'], ['days_total', 'note']));
        Audit::log('leave_sheet.balances', 'leave_balances', ['year' => $year, 'tab' => $tab, 'rows' => count($rows)]);

        return $p + ['imported' => count($rows)];
    }

    /** @return array{0: ?int, 1: array{code: int, name: ?int, total: int, used_all: ?int, taken: ?int, balance: ?int}} */
    private function header(array $rows, int $year): array
    {
        foreach (array_slice($rows, 0, 10, true) as $i => $r) {
            $h = array_map(fn ($v) => Parser::norm($v), $r);
            $code = array_search('employee code', $h, true);
            if ($code === false) {
                continue;
            }
            $find = function (string $re) use ($h): ?int {
                foreach ($h as $j => $t) {
                    if ($t !== '' && preg_match($re, $t)) {
                        return $j;
                    }
                }

                return null;
            };
            // "TOTAL.2026" = được hưởng; "TOTAL.AL2026" = tổng đã nghỉ (khác nghĩa — không được lẫn).
            $total = $find('/^total\W*'.$year.'$/') ?? $find('/^total\W*(al)?\W*'.$year.'$/');
            if ($total === null) {
                continue;
            }
            $usedAll = $find('/^total\W*al\W*'.$year.'$/');

            return [$i, [
                'code' => $code,
                'name' => $find('/^employee name/'),
                'total' => $total,
                'used_all' => $usedAll !== $total ? $usedAll : null,
                'taken' => $find('/^taken\W*al\W*'.$year.'$/') ?? $find('/^taken\W*'.$year.'$/'),
                'balance' => $find('/^balance\W*al\W*'.$year.'$/') ?? $find('/^balance\W*'.$year.'$/'),
            ]];
        }

        return [null, []];
    }
}
