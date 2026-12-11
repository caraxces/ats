<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GoogleAccount;
use App\Models\LeaveRequest;
use App\Models\LeaveSheetRow;
use App\Models\User;
use App\Services\Google\GoogleApi;
use App\Services\Google\GoogleException;
use App\Services\LeaveSheet\BalanceImport;
use App\Services\LeaveSheet\GoogleSheetSource;
use App\Services\LeaveSheet\Notifier;
use App\Services\LeaveSheet\Parser;
use App\Services\LeaveSheet\Settings;
use App\Services\LeaveSheet\Sync;
use App\Services\LeaveSheet\WriteBack;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Đồng bộ Nghỉ phép từ Google Form / Sheet — chỉ HR. Xem: cần quyền leave.view; cấu hình, đồng bộ, gắn nhân sự,
 * nhập hạn mức: cần leave.edit (middleware ở routes/api/leave-sheet.php).
 */
class LeaveSheetController extends Controller
{
    /** Cấu hình + kết quả lần đồng bộ cuối + số dòng theo trạng thái. */
    public function show(Request $request): JsonResponse
    {
        $this->hrOnly($request);

        return response()->json($this->payload($request->user()));
    }

    public function update(Request $request): JsonResponse
    {
        $this->hrOnly($request);
        $u = $request->user();
        $data = $request->validate([
            'url' => ['nullable', 'string', 'max:500'],
            'tab_current' => ['required', 'string', 'max:100'],
            'tab_history' => ['nullable', 'string', 'max:100', 'different:tab_current'],
            'cutover_at' => ['nullable', 'date'],
            'writeback' => ['boolean'],
            'notify_managers' => ['boolean'],
            'notify_employee' => ['boolean'],
            'enabled' => ['boolean'],
            'use_me' => ['boolean'],
            'balance_tab' => ['nullable', 'string', 'max:100'],
        ], [
            'tab_history.different' => 'Tab lịch sử phải khác tab đang nhận đơn.',
        ], [
            'url' => 'URL Google Sheet', 'tab_current' => 'tab đang nhận đơn', 'tab_history' => 'tab lịch sử',
            'cutover_at' => 'mốc chuyển đổi', 'balance_tab' => 'tab hạn mức',
        ]);
        $cfg = Settings::get();
        $id = Settings::spreadsheetId($data['url'] ?? null);
        if (($data['url'] ?? null) && ! $id) {
            return response()->json(['message' => 'URL Google Sheet không hợp lệ', 'errors' => ['url' => ['Dán đường dẫn dạng https://docs.google.com/spreadsheets/d/…/edit']]], 422);
        }
        $cutover = isset($data['cutover_at'])
            ? CarbonImmutable::parse($data['cutover_at'], Parser::TZ)->setTimezone(Parser::TZ)->format('Y-m-d H:i:s')
            : ($cfg['cutover_at'] ?? now(Parser::TZ)->format('Y-m-d H:i:00'));
        $cfg = array_replace($cfg, [
            'spreadsheet_id' => $id ?? $cfg['spreadsheet_id'],
            'url' => $data['url'] ?? $cfg['url'],
            'tab_current' => trim($data['tab_current']),
            'tab_history' => isset($data['tab_history']) ? trim($data['tab_history']) : null,
            'cutover_at' => $cutover,
            'balance_tab' => $data['balance_tab'] ?? $cfg['balance_tab'],
        ]);
        foreach (['writeback', 'notify_managers', 'notify_employee', 'enabled'] as $k) {
            if (array_key_exists($k, $data)) {
                $cfg[$k] = (bool) $data[$k];
            }
        }
        if ($data['use_me'] ?? false) {
            $cfg['sync_user_id'] = $u->id;
        }
        Settings::put($cfg, $u->id);
        Audit::log('leave_sheet.config', 'leave_sheet', array_diff_key($cfg, ['aliases' => 1]));

        return response()->json($this->payload($u) + ['message' => 'Đã lưu cấu hình đồng bộ']);
    }

    /** Kiểm tra kết nối: đọc danh sách tab, tiêu đề, số dòng và cột trạng thái sẽ dùng (không ghi gì). */
    public function test(Request $request): JsonResponse
    {
        $this->hrOnly($request);
        $cfg = Settings::get();
        try {
            $src = GoogleSheetSource::fromSettings($cfg);
            $tabs = $src->api->sheetTabs($src->spreadsheetId);
            $out = [];
            foreach (Settings::tabs($cfg) as $tab) {
                $t = collect($tabs)->firstWhere('title', $tab);
                if (! $t) {
                    $out[] = ['tab' => $tab, 'ok' => false, 'message' => 'Không thấy tab này trong bảng tính'];

                    continue;
                }
                $rows = $src->values($tab);
                $header = $rows[0] ?? [];
                $cols = Parser::columns($header);
                $found = [];
                foreach (array_keys(Parser::STATUS_HEADERS) as $f) {
                    if (isset($cols['st_'.$f])) {
                        $found[$f] = $cols['st_'.$f];
                    }
                }
                $plan = WriteBack::planColumns($header, $rows, (int) $t['cols'], $found);
                $out[] = [
                    'tab' => $tab, 'ok' => true,
                    'rows' => count(array_filter(array_slice($rows, 1), fn ($r) => ! Parser::blankRow($r))),
                    'headers' => array_slice(array_map(fn ($h) => Str::limit((string) $h, 60), $header), 0, 40),
                    'approver_column' => Parser::colLetter($cols['approver'] ?? 23),
                    'status_columns' => collect($plan['cols'])->map(fn ($i, $f) => [
                        'title' => Parser::STATUS_HEADERS[$f], 'column' => Parser::colLetter($i), 'exists' => isset($found[$f]),
                    ])->values(),
                    'missing' => array_map(fn ($f) => Parser::STATUS_HEADERS[$f], $plan['missing']),
                ];
            }

            return response()->json(['ok' => true, 'tabs' => array_column($tabs, 'title'), 'checked' => $out]);
        } catch (GoogleException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage(), 'needs_reconnect' => $e->needsReconnect], 422);
        }
    }

    /** Đồng bộ ngay. */
    public function sync(Request $request): JsonResponse
    {
        $this->hrOnly($request);
        try {
            $stats = Sync::fromSettings()->run();
        } catch (GoogleException|\RuntimeException $e) {
            Sync::recordFailure($e->getMessage());

            return response()->json(['message' => $e->getMessage(), 'needs_reconnect' => $e instanceof GoogleException && $e->needsReconnect] + $this->payload($request->user()), 422);
        }
        $msg = $stats['tab_errors']
            ? 'Đồng bộ chưa xong: '.implode(' · ', $stats['tab_errors'])
            : "Đã đồng bộ: {$stats['new']} đơn mới, {$stats['updated']} cập nhật, {$stats['unmatched']} chưa khớp nhân sự, {$stats['errors']} lỗi";

        return response()->json(['message' => $msg, 'stats' => $stats] + $this->payload($request->user()));
    }

    /** Dòng Sheet theo trạng thái (mặc định: cần HR xử lý = unmatched + error). */
    public function rows(Request $request): JsonResponse
    {
        $this->hrOnly($request);
        $v = $request->validate(['status' => ['nullable', Rule::in(['attention', 'all', 'writeback', ...array_keys(LeaveSheetRow::STATUSES)])]]);
        $st = $v['status'] ?? 'attention';
        $q = LeaveSheetRow::query()->orderByDesc('submitted_at')->limit(500);
        match ($st) {
            'attention' => $q->whereIn('match_status', ['unmatched', 'error']),
            'writeback' => $q->where('writeback_pending', true),
            'all' => null,
            default => $q->where('match_status', $st),
        };

        return response()->json(['data' => $q->get()->map(fn (LeaveSheetRow $r) => $this->presentRow($r))->values()]);
    }

    /** HR gắn nhân sự cho dòng chưa khớp → tạo đơn. remember = áp dụng cho mọi dòng cùng mã / email (cả lần sau). */
    public function assign(Request $request, LeaveSheetRow $row): JsonResponse
    {
        $this->hrOnly($request);
        $data = $request->validate([
            'employee_id' => ['required', 'uuid', Rule::exists('employees', 'id')],
            'remember' => ['boolean'],
        ], [], ['employee_id' => 'nhân sự']);
        if (! in_array($row->match_status, ['unmatched', 'ignored'], true) || $row->leave_request_id) {
            return response()->json(['message' => 'Dòng này đã được nhập hoặc đang lỗi dữ liệu — không gắn được.'], 409);
        }
        $cfg = Settings::get();
        $targets = collect([$row]);
        if ($data['remember'] ?? false) {
            if ($row->emp_code) {
                $cfg['aliases']['code:'.$row->emp_code] = $data['employee_id'];
            }
            if ($row->emp_email) {
                $cfg['aliases']['email:'.$row->emp_email] = $data['employee_id'];
            }
            Settings::put($cfg, $request->user()->id);
            $targets = LeaveSheetRow::where('match_status', 'unmatched')->whereNull('leave_request_id')
                ->where(fn ($w) => $w->where('id', $row->id)
                    ->when($row->emp_code, fn ($x) => $x->orWhere('emp_code', $row->emp_code))
                    ->when($row->emp_email, fn ($x) => $x->orWhere('emp_email', $row->emp_email)))
                ->get();
        }
        $made = 0;
        $pending = [];
        DB::transaction(function () use ($targets, $cfg, $data, $request, &$made, &$pending) {
            foreach ($targets as $t) {
                $p = $t->raw['parsed'] ?? null;
                if (! $p || ($p['error'] ?? null)) {
                    continue;
                }
                $lr = LeaveRequest::where('source_ref', $t->source_key)->first()
                    ?? Sync::createFor($p + ['key' => $t->source_key], $data['employee_id'], $cfg);
                if ($lr->status === 'pending') {
                    $pending[] = $lr;
                }
                $t->forceFill(['leave_request_id' => $lr->id, 'match_status' => 'imported', 'ignored_at' => null, 'ignored_by' => null])->save();
                Audit::log('leave_sheet.assign', $lr, ['row' => $t->row_number, 'tab' => $t->tab, 'employee_id' => $data['employee_id']], $request->user()->id);
                $made++;
            }
        });

        if ($cfg['notify_managers']) {
            foreach ($pending as $lr) {
                Notifier::managers($lr, $cfg);
            }
        }

        return response()->json(['message' => "Đã gắn nhân sự, nhập {$made} đơn", 'imported' => $made]);
    }

    public function ignore(Request $request, LeaveSheetRow $row): JsonResponse
    {
        $this->hrOnly($request);
        if ($row->leave_request_id) {
            return response()->json(['message' => 'Dòng đã nhập thành đơn — xoá đơn nếu không cần.'], 409);
        }
        $row->forceFill(['match_status' => 'ignored', 'ignored_at' => now(), 'ignored_by' => $request->user()->id])->save();
        Audit::log('leave_sheet.ignore', 'leave_sheet_rows', ['row' => $row->row_number, 'tab' => $row->tab]);

        return response()->json(['message' => 'Đã bỏ qua dòng này', 'data' => $this->presentRow($row)]);
    }

    /** Bỏ "bỏ qua": lần đồng bộ sau xét lại dòng này. */
    public function restore(Request $request, LeaveSheetRow $row): JsonResponse
    {
        $this->hrOnly($request);
        if ($row->match_status === 'ignored') {
            $row->forceFill(['match_status' => 'unmatched', 'ignored_at' => null, 'ignored_by' => null, 'content_hash' => null,
                'error' => $row->error === 'Đơn đã bị xoá trong hệ thống' ? null : $row->error])->save();
        }

        return response()->json(['message' => 'Đã khôi phục — lần đồng bộ sau sẽ xét lại dòng này', 'data' => $this->presentRow($row)]);
    }

    /** Ghi lại kết quả lên Sheet ngay (sau lỗi). */
    public function writeback(Request $request, LeaveSheetRow $row): JsonResponse
    {
        $this->hrOnly($request);
        $lr = $row->leaveRequest;
        if (! $lr) {
            return response()->json(['message' => 'Dòng chưa có đơn trong hệ thống'], 409);
        }
        $ok = WriteBack::push($lr);
        $row->refresh();

        return response()->json(['message' => $ok ? 'Đã ghi lên Sheet' : 'Chưa ghi được: '.($row->writeback_error ?: 'đang tắt ghi ngược'),
            'ok' => $ok, 'data' => $this->presentRow($row)], $ok ? 200 : 422);
    }

    /** Nhập hạn mức từ tab "Annual Leave <năm>": apply=false chỉ xem đối chiếu, apply=true ghi leave_balances. */
    public function balances(Request $request): JsonResponse
    {
        $this->hrOnly($request);
        $v = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'tab' => ['nullable', 'string', 'max:100'],
            'apply' => ['boolean'],
        ], [], ['year' => 'năm', 'tab' => 'tab hạn mức']);
        $cfg = Settings::get();
        $tab = $v['tab'] ?? BalanceImport::tabName((int) $v['year'], $cfg['balance_tab']);
        try {
            $imp = new BalanceImport(GoogleSheetSource::fromSettings($cfg));
            $res = ($v['apply'] ?? false) ? $imp->apply((int) $v['year'], $tab) : $imp->preview((int) $v['year'], $tab);
        } catch (GoogleException|\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($res + ['message' => ($v['apply'] ?? false)
            ? "Đã nhập hạn mức phép năm {$v['year']} cho {$res['imported']} nhân sự"
            : "Đọc được {$res['matched']} nhân sự khớp mã, {$res['unmatched']} không khớp, {$res['diff']} chênh lệch số đã nghỉ"]);
    }

    private function payload(User $me): array
    {
        $cfg = Settings::get();
        $syncUser = Settings::syncUser($cfg);
        $acc = $syncUser ? GoogleAccount::find($syncUser->id) : null;
        $counts = LeaveSheetRow::query()->selectRaw('match_status, count(*) as n')->groupBy('match_status')->pluck('n', 'match_status');

        return [
            'config' => array_diff_key($cfg, ['aliases' => 1]) + ['aliases_count' => count((array) $cfg['aliases'])],
            'state' => Settings::state(),
            'counts' => collect(array_keys(LeaveSheetRow::STATUSES))->mapWithKeys(fn ($k) => [$k => (int) ($counts[$k] ?? 0)])->all()
                + ['writeback_pending' => LeaveSheetRow::where('writeback_pending', true)->count()],
            'statuses' => LeaveSheetRow::STATUSES,
            'sync_user' => $syncUser ? [
                'id' => $syncUser->id, 'name' => $syncUser->name, 'email' => $syncUser->email,
                'google_email' => $acc?->google_email, 'sheets' => (bool) $acc?->can('sheets'), 'gmail' => (bool) $acc?->can('gmail'),
                'is_me' => $syncUser->id === $me->id,
            ] : null,
            'me_google' => ['sheets' => GoogleApi::connected($me, 'sheets'), 'gmail' => GoogleApi::connected($me, 'gmail')],
            'status_headers' => array_values(Parser::STATUS_HEADERS),
            'can_edit' => $me->hasPerm('leave', 'edit'),
        ];
    }

    private function presentRow(LeaveSheetRow $r): array
    {
        $p = $r->raw['parsed'] ?? [];

        return [
            'id' => $r->id, 'tab' => $r->tab, 'row_number' => $r->row_number, 'status' => $r->match_status,
            'status_label' => LeaveSheetRow::STATUSES[$r->match_status] ?? $r->match_status,
            'emp_code' => $r->emp_code, 'emp_email' => $r->emp_email, 'emp_name' => $r->emp_name,
            'department' => $p['department'] ?? null,
            'submitted_at' => $r->submitted_at?->toIso8601String(),
            'start_date' => $p['start_date'] ?? null, 'end_date' => $p['end_date'] ?? null,
            'type_key' => $p['type_key'] ?? null, 'days' => $p['days'] ?? null,
            'paid_kind' => $p['paid_kind'] ?? null,
            'error' => $r->error, 'warnings' => $r->warnings ?? [],
            'leave_request_id' => $r->leave_request_id,
            'writeback_pending' => $r->writeback_pending, 'writeback_error' => $r->writeback_error,
            'written_back_at' => $r->written_back_at?->toIso8601String(),
        ];
    }

    private function hrOnly(Request $request): void
    {
        abort_unless($request->user()->isHr(), 403, 'Chỉ HR quản lý đồng bộ nghỉ phép từ Google Form.');
    }
}
