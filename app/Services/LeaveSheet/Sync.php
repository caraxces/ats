<?php

namespace App\Services\LeaveSheet;

use App\Models\LeaveRequest;
use App\Models\LeaveSheetRow;
use App\Models\LeaveType;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Kéo đơn nghỉ từ Sheet về hệ thống.
 *
 * - Mỗi dòng có khoá nguồn ổn định = hash(tab | timestamp | email) → bảng tạm leave_sheet_rows; chạy lại không nhân đôi.
 * - Khớp nhân sự (EmployeeIndex); không khớp → "unmatched" để HR gắn tay hoặc bỏ qua.
 * - Đơn gửi TRƯỚC mốc chuyển đổi (cutover) = đã duyệt qua email → "approved"; SAU mốc → "pending" (quản lý duyệt trong hệ thống).
 *   Dòng đã có trạng thái ghi trên Sheet (cột "Trạng thái duyệt (HR)") thì theo đó.
 * - Người gửi sửa đơn trên Form: Google cập nhật dòng tại chỗ và đổi dấu thời gian → khoá mới ở đúng số dòng cũ, cùng email
 *   → coi là sửa (đổi khoá, cập nhật trường). Nội dung đổi mà khoá giữ nguyên (sửa tay trên Sheet) cũng cập nhật.
 *   Sửa KHÔNG đổi trạng thái đã quyết.
 * - Dòng biến mất khỏi Sheet → "removed", giữ nguyên đơn.
 * - Cuối lượt: thử ghi ngược lại các đơn ghi lỗi lần trước, gửi thư báo (nếu bật), lưu kết quả vào leave_sheet_state.
 */
final class Sync
{
    private array $stats = [];

    /** @var list<LeaveRequest> đơn mới chờ duyệt (để báo quản lý) */
    private array $newPending = [];

    private ?CarbonImmutable $cutover = null;

    /** @var array<string, true> */
    private array $types = [];

    public function __construct(private readonly SheetSource $source, private array $cfg, private readonly bool $dryRun = false) {}

    public static function fromSettings(bool $dryRun = false): self
    {
        $cfg = Settings::get();

        return new self(GoogleSheetSource::fromSettings($cfg), $cfg, $dryRun);
    }

    /** Chạy có khoá (không cho hai lượt đồng thời). */
    public function run(): array
    {
        if ($this->dryRun) {
            return $this->execute(); // chạy thử không ghi gì, kể cả khoá
        }
        $lock = Cache::lock('leave-sheet-sync', 600);
        if (! $lock->get()) {
            throw new \RuntimeException('Đang có một lượt đồng bộ khác chạy — thử lại sau ít phút.');
        }
        try {
            return $this->execute();
        } finally {
            $lock->release();
        }
    }

    private function execute(): array
    {
        $this->stats = [
            'dry_run' => $this->dryRun, 'rows' => 0, 'new' => 0, 'updated' => 0, 'unchanged' => 0, 'unmatched' => 0,
            'errors' => 0, 'removed' => 0, 'restored' => 0, 'ignored' => 0, 'warnings' => 0,
            'writeback_ok' => 0, 'writeback_failed' => 0, 'notified' => 0,
            'by_type' => [], 'by_match' => ['code' => 0, 'email' => 0, 'fuzzy' => 0, 'name' => 0, 'code_conflict' => 0, 'alias' => 0, 'none' => 0], 'by_status' => [],
            'tabs' => [], 'tab_errors' => [], 'notify_errors' => [], 'unmatched_keys' => [], 'error_samples' => [],
        ];
        $this->cutover = Settings::cutover($this->cfg);
        if (! $this->cutover) {
            $this->cutover = CarbonImmutable::now(Parser::TZ)->startOfMinute();
            if (! $this->dryRun && $this->source->writable()) {
                Settings::put(['cutover_at' => $this->cutover->format('Y-m-d H:i:s')] + $this->cfg);
            }
        }
        $this->stats['cutover_at'] = $this->cutover->format('Y-m-d H:i:s');
        $this->types = array_fill_keys(LeaveType::pluck('key')->all(), true);
        if ($this->dryRun) { // chạy thử trên DB chưa chạy migration: coi như đã có các loại mặc định
            $this->types += array_fill_keys(array_column(LeaveType::DEFAULTS, 'key'), true);
        }
        $emp = EmployeeIndex::load((array) ($this->cfg['aliases'] ?? []));

        foreach (Settings::tabs($this->cfg) as $tab) {
            try {
                $rows = $this->source->values($tab);
            } catch (\Throwable $e) {
                $this->stats['tab_errors'][$tab] = Str::limit($e->getMessage(), 300);

                continue;
            }
            $this->tab($tab, $rows, $emp);
        }

        if (! $this->dryRun) {
            $this->retryWriteBacks();
            $this->notifyManagers();
            $this->saveState();
        }
        unset($this->stats['unmatched_keys']);

        return $this->stats;
    }

    private function tab(string $tab, array $rows, EmployeeIndex $emp): void
    {
        $header = $rows[0] ?? [];
        if (! $header) {
            $this->stats['tab_errors'][$tab] = 'Tab trống hoặc không có hàng tiêu đề';

            return;
        }
        $cols = Parser::columns($header);
        $keys = Parser::keysFor($tab, $rows, $cols['timestamp'] ?? 0, $cols['email'] ?? 1);
        $parsed = [];
        foreach ($keys as $n => $key) {
            $p = Parser::parseRow($tab, $rows[$n - 1], $cols, $n);
            $p['key'] = $key;
            if (! $p['error'] && ! isset($this->types[$p['type_key']])) {
                $p['error'] = 'Loại nghỉ "'.$p['type_key'].'" chưa có trong danh mục';
            }
            $p['cells'] = array_map(fn ($v) => is_scalar($v) ? $v : null, $rows[$n - 1]);
            $parsed[] = $p;
        }
        $this->stats['rows'] += count($parsed);
        $this->stats['tabs'][$tab] = ['rows' => count($parsed), 'status_columns' => array_values(array_filter(
            array_map(fn ($f) => isset($cols['st_'.$f]) ? Parser::colLetter($cols['st_'.$f]) : null, array_keys(Parser::STATUS_HEADERS))))];

        if ($this->dryRun) {
            $this->plan($tab, $parsed, $emp);

            return;
        }

        $existing = LeaveSheetRow::where('tab', $tab)->get()->keyBy('source_key');
        $present = array_flip($keys);
        $orphans = [];
        foreach ($existing as $r) {
            if (! isset($present[$r->source_key]) && $r->match_status !== 'removed') {
                $orphans[$r->row_number.'|'.$r->emp_email] = $r;
            }
        }
        $claimed = [];
        foreach ($parsed as $p) {
            $stg = $existing[$p['key']] ?? null;
            $rekey = false;
            if (! $stg && isset($orphans[$p['row_number'].'|'.$p['email']])) {
                $stg = $orphans[$p['row_number'].'|'.$p['email']];
                unset($orphans[$p['row_number'].'|'.$p['email']]);
                $rekey = true;
            }
            if ($stg) {
                $claimed[$stg->id] = true;
            }
            DB::transaction(fn () => $this->apply($tab, $stg, $p, $emp, $rekey));
        }
        foreach ($existing as $r) {
            if (! isset($present[$r->source_key]) && ! isset($claimed[$r->id]) && $r->match_status !== 'removed') {
                $r->forceFill(['match_status' => 'removed'])->save();
                $this->stats['removed']++;
            }
        }
    }

    /** Ghi một dòng vào bảng tạm và tạo / cập nhật đơn. */
    private function apply(string $tab, ?LeaveSheetRow $stg, array $p, EmployeeIndex $emp, bool $rekey): void
    {
        $isNew = ! $stg;
        $stg ??= new LeaveSheetRow(['source_key' => $p['key'], 'tab' => $tab, 'match_status' => 'unmatched']);
        $changed = $isNew || $rekey || $stg->content_hash !== $p['hash'];
        if ($stg->match_status === 'removed') {
            $this->stats['restored']++;
        }
        $stg->fill([
            'source_key' => $p['key'], 'row_number' => $p['row_number'],
            'raw' => ['cells' => $p['cells'], 'parsed' => self::stored($p)],
            'content_hash' => $p['hash'], 'emp_code' => $p['code'], 'emp_email' => $p['email'],
            'emp_name' => $p['name'] ? Str::limit($p['name'], 250, '') : null, 'submitted_at' => $p['submitted_at'],
            'warnings' => ($p['warnings'] ?? []) ?: null, 'error' => $p['error'], 'last_seen_at' => now(),
        ]);
        $this->stats['warnings'] += count($p['warnings'] ?? []);

        if ($p['error']) {
            if (! $stg->leave_request_id) {
                $stg->match_status = 'error';
            }
            $stg->save();
            $this->stats['errors']++;

            return;
        }
        if ($stg->ignored_at) {
            $stg->match_status = 'ignored';
            $stg->save();
            $this->stats['ignored']++;

            return;
        }

        [$empId, $how] = $emp->match($p['code'], $p['email'], $p['name']);
        $this->stats['by_match'][$how ?? 'none']++;
        if ($how === 'fuzzy') {
            $stg->warnings = [...($stg->warnings ?? []), 'Mã nhân viên "'.$p['code'].'" gõ sai tiền tố — đã khớp theo số'];
        } elseif ($how === 'name') {
            $stg->warnings = [...($stg->warnings ?? []), 'Mã nhân viên "'.($p['code'] ?? '').'" không có trong hồ sơ — đã khớp theo họ tên'];
        } elseif ($how === 'code_conflict') {
            $stg->warnings = [...($stg->warnings ?? []), 'Mã "'.$p['code'].'" là của nhân sự khác nhưng họ tên trên Form là "'.$p['name'].'" — đã khớp theo họ tên (kiểm tra lại)'];
        }
        $lr = $stg->leave_request_id ? LeaveRequest::find($stg->leave_request_id) : null;
        $lr ??= LeaveRequest::where('source_ref', $p['key'])->first();

        if ($lr) {
            if ($changed) {
                if (! $isNew && $lr->status !== 'pending' && $lr->approver_name !== Parser::PRE_CUTOVER_APPROVER) {
                    $stg->warnings = [...($stg->warnings ?? []), 'Người gửi sửa đơn sau khi đã có kết quả ('
                        .(LeaveRequest::STATUSES[$lr->status] ?? $lr->status).') — trạng thái giữ nguyên, HR kiểm tra lại'];
                }
                self::fillRequest($lr, $p, $empId ?? $lr->employee_id);
                $lr->save();
                $this->stats['updated']++;
            } else {
                $this->stats['unchanged']++;
            }
            $stg->leave_request_id = $lr->id;
            $stg->match_status = 'imported';
        } elseif ($empId) {
            $lr = $this->create($p, $empId);
            $stg->leave_request_id = $lr->id;
            $stg->match_status = 'imported';
            $this->stats['new']++;
            if ($lr->status === 'pending') {
                $this->newPending[] = $lr;
            }
        } else {
            $stg->match_status = 'unmatched';
            $this->stats['unmatched']++;
        }
        $stg->save();
        if ($lr) {
            $this->count($p['type_key'], $lr->status);
        }
    }

    /** Chạy thử: chỉ phân tích + khớp, không ghi gì. */
    private function plan(string $tab, array $parsed, EmployeeIndex $emp): void
    {
        $known = Schema::hasTable('leave_sheet_rows')
            ? LeaveSheetRow::where('tab', $tab)->pluck('source_key')->flip()->all() : [];
        foreach ($parsed as $p) {
            $this->stats['warnings'] += count($p['warnings'] ?? []);
            if ($p['error']) {
                $this->stats['errors']++;
                $this->stats['error_samples'][$p['error']] = ($this->stats['error_samples'][$p['error']] ?? 0) + 1;

                continue;
            }
            [$empId, $how] = $emp->match($p['code'], $p['email'], $p['name']);
            $this->stats['by_match'][$how ?? 'none']++;
            if (! $empId) {
                $this->stats['unmatched']++;
                $k = ($p['code'] ?? '—').' / '.($p['email'] ?? '—');
                $this->stats['unmatched_list'][$k] = ($this->stats['unmatched_list'][$k] ?? 0) + 1;

                continue;
            }
            isset($known[$p['key']]) ? $this->stats['unchanged']++ : $this->stats['new']++;
            $this->count($p['type_key'], $this->initialStatus($p)[0]);
        }
    }

    private function count(string $type, string $status): void
    {
        $this->stats['by_type'][$type] = ($this->stats['by_type'][$type] ?? 0) + 1;
        $this->stats['by_status'][$status] = ($this->stats['by_status'][$status] ?? 0) + 1;
    }

    /** HR gắn nhân sự tay cho một dòng chưa khớp (không cần đọc lại Sheet). */
    public static function createFor(array $p, string $employeeId, array $cfg): LeaveRequest
    {
        return (new self(new CsvSheetSource('', ''), $cfg))->create($p, $employeeId);
    }

    /** Tạo đơn mới từ dòng đã phân tích (dùng cả khi HR gắn nhân sự tay). */
    public function create(array $p, string $employeeId): LeaveRequest
    {
        $this->cutover ??= Settings::cutover($this->cfg) ?? CarbonImmutable::now(Parser::TZ);
        $lr = new LeaveRequest(['source' => 'form', 'source_ref' => $p['key']]);
        self::fillRequest($lr, $p, $employeeId);
        [$status, $approver, $note] = $this->initialStatus($p);
        $lr->fill(['status' => $status, 'approver_name' => $approver, 'decision_note' => $note, 'decided_at' => null]);
        $lr->save();

        return $lr;
    }

    /** @return array{0: string, 1: ?string, 2: ?string} [trạng thái, người duyệt, ghi chú] */
    private function initialStatus(array $p): array
    {
        if (in_array($p['sheet_status'] ?? null, ['approved', 'rejected', 'cancelled'], true)) {
            return [$p['sheet_status'], $p['sheet_approver'] ? Str::limit($p['sheet_approver'], 250, '') : 'Theo Google Sheet', $p['sheet_note']];
        }
        $ts = $p['submitted_at'] ? CarbonImmutable::parse($p['submitted_at'], Parser::TZ) : null;
        if ($ts && $this->cutover && $ts->lt($this->cutover)) {
            return ['approved', Parser::PRE_CUTOVER_APPROVER, null];
        }

        return ['pending', null, null];
    }

    /** Các trường lấy từ Form (không đụng trạng thái / người duyệt). */
    public static function fillRequest(LeaveRequest $lr, array $p, string $employeeId): void
    {
        $s = fn ($v, int $n) => $v === null ? null : mb_substr((string) $v, 0, $n);
        $lr->fill([
            'employee_id' => $employeeId,
            'source' => 'form',
            'source_ref' => $p['key'],
            'type_key' => $p['type_key'],
            'start_date' => $p['start_date'],
            'end_date' => $p['end_date'],
            'days' => $p['days'],
            'reason' => $s($p['reason'] ?? null, 5000),
            'start_time' => $p['start_time'],
            'end_time' => $p['end_time'],
            'paid_days' => $p['paid_days'],
            'unpaid_days' => $p['unpaid_days'],
            'trip_days' => ($p['trip_days'] ?? 0) > 0 ? min(999.9, $p['trip_days']) : null,
            'ot_hours' => ($p['ot_hours'] ?? 0) > 0 ? min(999.99, $p['ot_hours']) : null,
            'ot_kind' => $s($p['ot_kind'], 100),
            'ot_pay' => $s($p['ot_pay'], 100),
            'women_benefit' => $s($p['women'], 100),
            'paid_kind' => $s($p['paid_kind'], 100),
            'unpaid_reason' => $s($p['unpaid_reason'], 255),
            'trip_reason' => $s($p['trip_reason'], 255),
            'other_reason' => $s($p['other_reason'], 255),
            'form_department' => $s($p['department'], 64),
            'submitter_email' => $s($p['email'], 255),
            'approver_emails' => $p['approvers'] ?: null,
            'submitted_at' => $p['submitted_at'],
        ]);
    }

    /** Bản đã phân tích lưu ở bảng tạm (bỏ ô thô, đã có ở 'cells'). */
    public static function stored(array $p): array
    {
        return array_diff_key($p, array_flip(['cells']));
    }

    private function retryWriteBacks(): void
    {
        if (! $this->cfg['writeback'] || ! $this->source->writable()) {
            return;
        }
        $api = $this->source instanceof GoogleSheetSource ? $this->source->api : null;
        LeaveSheetRow::where('writeback_pending', true)->whereNotNull('leave_request_id')->with('leaveRequest')->get()
            ->each(function (LeaveSheetRow $r) use ($api) {
                if (! $r->leaveRequest) {
                    return;
                }
                WriteBack::push($r->leaveRequest, $this->cfg, $api) ? $this->stats['writeback_ok']++ : $this->stats['writeback_failed']++;
            });
    }

    private function notifyManagers(): void
    {
        if (! $this->cfg['notify_managers'] || ! $this->source->writable()) {
            return;
        }
        foreach ($this->newPending as $lr) {
            $err = Notifier::managers($lr, $this->cfg);
            $err ? $this->stats['notify_errors'][] = $err : $this->stats['notified']++;
        }
        $this->stats['notify_errors'] = array_values(array_unique($this->stats['notify_errors']));
    }

    private function saveState(): void
    {
        if (! $this->source->writable()) {
            return; // nhập từ CSV không ghi đè trạng thái của đồng bộ Google
        }
        $s = $this->stats;
        unset($s['unmatched_keys'], $s['unmatched_list'], $s['error_samples']);
        Settings::putState($s + [
            'last_run_at' => now()->toIso8601String(),
            'ok' => ! $this->stats['tab_errors'],
            'message' => $this->stats['tab_errors'] ? implode(' · ', $this->stats['tab_errors']) : null,
        ]);
        Audit::log('leave_sheet.sync', 'leave_sheet', array_intersect_key($s, array_flip(['rows', 'new', 'updated', 'unmatched', 'errors', 'removed'])));
    }

    /** Lần đồng bộ không chạy được (chưa cấu hình, mất kết nối Google…) — lưu để giao diện hiện. */
    public static function recordFailure(string $message): void
    {
        Settings::putState(['last_run_at' => now()->toIso8601String(), 'ok' => false, 'message' => Str::limit($message, 500)]
            + array_intersect_key(Settings::state(), array_flip(['new', 'updated', 'unmatched', 'errors', 'removed', 'rows'])));
    }
}
