<?php

namespace App\Services\LeaveSheet;

use App\Models\LeaveRequest;
use App\Models\LeaveSheetRow;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Đối chiếu đơn nghỉ (nhập từ Form) với sổ phép HR "Data AL<năm>" trên Sheet.
 *
 * Sổ này là bản HR chốt sau khi duyệt: mỗi dòng một đơn (mã NV, ngày bắt đầu, số ngày hưởng lương / không lương, lý do,
 * diễn giải) và HR sửa tay số ngày khi cần (vd tính vào phép dư năm trước → 0, đổi sang nghỉ ốm). Các cột tháng của tab
 * "Annual Leave <năm>" cộng từ sổ này. Ghi số của sổ vào hr_paid_days / hr_unpaid_days của đơn tương ứng để số đã nghỉ
 * trong hệ thống khớp Sheet; paid_days / unpaid_days gốc của Form giữ nguyên.
 *
 * Ghép dòng sổ ↔ đơn: cùng nhân sự + cùng ngày bắt đầu; nhiều đơn cùng ngày thì chọn đơn có diễn giải / loại / số ngày
 * giống nhất; mỗi đơn chỉ ghép một lần.
 */
final class LedgerImport
{
    public function __construct(private readonly SheetSource $source) {}

    public static function tabName(int $year): string
    {
        return 'Data AL'.$year;
    }

    /** @return array<string, mixed> thống kê + danh sách dòng không ghép được */
    public function run(int $year, bool $dryRun = false): array
    {
        $tab = self::tabName($year);
        $rows = $this->source->values($tab);
        $cols = $this->columns($rows[0] ?? []);
        if ($cols['code'] === null || $cols['start'] === null || $cols['paid'] === null) {
            throw new \RuntimeException('Tab "'.$tab.'" thiếu cột Mã số nhân viên / Ngày bắt đầu nghỉ / Số ngày nghỉ hưởng lương.');
        }
        $emp = EmployeeIndex::load((array) (Settings::get()['aliases'] ?? []));

        // Đơn từ Form của các nhân sự, theo (nhân sự, ngày bắt đầu).
        $pool = LeaveRequest::query()->where('source', 'form')
            ->get(['id', 'employee_id', 'start_date', 'status', 'type_key', 'days', 'paid_days', 'unpaid_days', 'paid_kind', 'reason', 'hr_paid_days', 'submitted_at'])
            ->groupBy(fn (LeaveRequest $l) => $l->employee_id.'|'.$l->start_date->format('Y-m-d'));
        // Mã đúng như đã gõ trên Form → đơn (sổ HR chép lại mã gõ nhầm, còn đơn đã được gán đúng người theo họ tên).
        $byFormCode = [];
        foreach (LeaveSheetRow::query()->whereNotNull('leave_request_id')->get(['emp_code', 'leave_request_id']) as $r) {
            if ($c = Parser::code($r->emp_code)) {
                $byFormCode[$c][] = $r->leave_request_id;
            }
        }
        $byId = $pool->flatten()->keyBy('id');
        $used = [];
        $s = ['tab' => $tab, 'rows' => 0, 'matched' => 0, 'changed' => 0, 'same' => 0, 'unmatched_employee' => 0,
            'unmatched_request' => 0, 'approved_from_ledger' => 0, 'samples' => [], 'dry_run' => $dryRun];
        $updates = [];

        foreach (array_slice($rows, 1) as $i => $r) {
            $code = Parser::code(Parser::cell($r, $cols['code']));
            $start = Parser::date(Parser::cell($r, $cols['start']), $flip);
            if (! $code || ! $start) {
                continue;
            }
            $s['rows']++;
            $paid = (float) (Parser::num(Parser::cell($r, $cols['paid'])) ?? 0);
            $unpaid = (float) (Parser::num(Parser::cell($r, $cols['unpaid'])) ?? 0);
            $kind = Parser::str(Parser::cell($r, $cols['kind']));
            $detail = Parser::str(Parser::cell($r, $cols['detail']));
            [$empId] = $emp->match($code, null, Parser::str(Parser::cell($r, $cols['name'])));
            if (! $empId) {
                $s['unmatched_employee']++;
                $this->sample($s, 'Không khớp nhân sự: '.$code);

                continue;
            }
            $cands = ($pool[$empId.'|'.$start] ?? collect())->reject(fn ($l) => isset($used[$l->id]));
            if ($cands->isEmpty()) { // sổ chép nguyên năm gõ nhầm của Form, còn đơn đã được sửa năm (Parser::fixYearTypo)
                $next = CarbonImmutable::parse($start)->addYear()->format('Y-m-d');
                $cands = ($pool[$empId.'|'.$next] ?? collect())->reject(fn ($l) => isset($used[$l->id]));
            }
            if ($cands->isEmpty()) {
                $cands = collect($byFormCode[$code] ?? [])->map(fn ($id) => $byId[$id] ?? null)->filter()
                    ->filter(fn ($l) => $l->start_date->format('Y-m-d') === $start && ! isset($used[$l->id]))->values();
            }
            if ($cands->isEmpty()) {
                $s['unmatched_request']++;
                $this->sample($s, 'Không có đơn trên Form: '.$code.' ngày '.CarbonImmutable::parse($start)->format('d/m/Y'));

                continue;
            }
            $best = $cands->sortByDesc(fn (LeaveRequest $l) => (self::same($l->reason, $detail) ? 4 : 0)
                + (self::same($l->paid_kind, $kind) ? 2 : 0)
                + ((float) ($l->paid_days ?? $l->days) === $paid ? 1 : 0))->first();
            $used[$best->id] = true;
            $s['matched']++;

            $formPaid = (float) ($best->paid_days ?? $best->days);
            $formUnpaid = (float) ($best->unpaid_days ?? 0);
            $diff = abs($formPaid - $paid) > 0.001 || abs($formUnpaid - $unpaid) > 0.001;
            $s[$diff ? 'changed' : 'same']++;
            $note = $diff
                ? 'HR chốt theo '.$tab.': hưởng lương '.self::n($formPaid).' → '.self::n($paid)
                    .(abs($formUnpaid - $unpaid) > 0.001 ? ', không lương '.self::n($formUnpaid).' → '.self::n($unpaid) : '')
                    .($detail && ! self::same($best->reason, $detail) ? ' ('.Str::limit($detail, 120).')' : '')
                : 'Khớp '.$tab;
            $updates[$best->id] = ['hr_paid_days' => $paid, 'hr_unpaid_days' => $unpaid, 'hr_adjust_note' => Str::limit($note, 500, '…')];
            // Có trong sổ = HR đã chốt (duyệt ngoài hệ thống), kể cả đơn app còn để "chờ duyệt".
            if ($best->status === 'pending') {
                $updates[$best->id] += ['status' => 'approved', 'approver_name' => 'Đã chốt trong sổ '.$tab, 'decided_at' => now()];
                $s['approved_from_ledger']++;
            }
        }

        if (! $dryRun && $updates) {
            DB::transaction(function () use ($updates) {
                foreach ($updates as $id => $u) {
                    LeaveRequest::whereKey($id)->update($u + ['hr_adjusted_at' => now()]);
                }
            });
            Audit::log('leave_sheet.ledger', 'leave_requests', array_diff_key($s, ['samples' => 1]));
        }

        // Sổ được HR cập nhật tới đơn gửi muộn nhất đã ghép được. Đơn gửi SAU mốc đó mà không có trong sổ = HR chưa xử lý
        // → trả về "chờ duyệt" (lúc nạp CSV chúng được coi là đã duyệt qua email); mốc chuyển đổi lùi về đúng mốc của sổ
        // để đồng bộ Google sau này xử lý giống vậy.
        $last = $pool->flatten()->filter(fn ($l) => isset($used[$l->id]) && $l->submitted_at)->max('submitted_at');
        $s['ledger_last'] = $last ? CarbonImmutable::parse($last)->format('Y-m-d H:i:s') : null;
        $toPending = $last ? LeaveRequest::query()->where('source', 'form')->where('status', 'approved')
            ->where('approver_name', Parser::PRE_CUTOVER_APPROVER)->where('submitted_at', '>', $last)
            ->whereNotIn('id', array_keys($used))->pluck('id')->all() : [];
        $s['back_to_pending'] = count($toPending);
        if (! $dryRun && $last) {
            DB::transaction(function () use ($toPending, $last) {
                foreach (array_chunk($toPending, 200) as $ids) {
                    LeaveRequest::whereIn('id', $ids)->update(['status' => 'pending', 'approver_name' => null, 'decided_at' => null]);
                }
                $cfg = Settings::get();
                $cut = CarbonImmutable::parse($last, Parser::TZ)->addSecond();
                if (! $cfg['cutover_at'] || CarbonImmutable::parse($cfg['cutover_at'], Parser::TZ)->gt($cut)) {
                    Settings::put(['cutover_at' => $cut->format('Y-m-d H:i:s')] + $cfg);
                }
            });
        }

        // Đơn đã duyệt có ngày nghỉ trong năm, gửi trước mốc của sổ mà không có trong sổ: HR không tính (bỏ qua / huỷ / tính
        // vào năm khác) → số ngày HR chốt = 0, để số đã nghỉ khớp tab "Annual Leave". Đơn ngoài sổ gửi sau mốc đã về chờ duyệt.
        $notIn = $last ? LeaveRequest::query()->where('source', 'form')->where('status', 'approved')
            ->whereYear('start_date', $year)->where('submitted_at', '<=', $last)
            ->whereNotIn('id', array_keys($used))->whereNotIn('id', $toPending)->pluck('id')->all() : [];
        $s['requests_not_in_ledger'] = count($notIn);
        if (! $dryRun && $notIn) {
            LeaveRequest::whereIn('id', $notIn)->update(['hr_paid_days' => 0, 'hr_unpaid_days' => 0, 'hr_adjusted_at' => now(),
                'hr_adjust_note' => 'Không có trong sổ '.$tab.' — HR không tính vào ngày nghỉ']);
        }

        return $s;
    }

    private function columns(array $head): array
    {
        $h = array_map(fn ($v) => Parser::norm($v), $head);
        $find = function (string $re) use ($h): ?int {
            foreach ($h as $j => $t) {
                if ($t !== '' && preg_match($re, $t)) {
                    return $j;
                }
            }

            return null;
        };

        return [
            'code' => $find('/^mã (số )?nhân viên/u'),
            'start' => $find('/^ngày bắt đầu/u'),
            'paid' => $find('/^số ngày nghỉ hưởng lương/u'),
            'kind' => $find('/^lý do nghỉ hưởng lương/u'),
            'unpaid' => $find('/^số ngày nghỉ không hưởng lương/u'),
            'detail' => $find('/^di[ễể]n giải/u'),
            'name' => $find('/^họ (và )?tên/u'),
        ];
    }

    private static function same(?string $a, ?string $b): bool
    {
        $n = fn (?string $s) => trim(preg_replace('/\s+/u', ' ', Str::lower((string) $s)));

        return $n($a) !== '' && $n($a) === $n($b);
    }

    private static function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.') ?: '0';
    }

    private function sample(array &$s, string $msg): void
    {
        if (count($s['samples']) < 40) {
            $s['samples'][] = $msg;
        }
    }
}
