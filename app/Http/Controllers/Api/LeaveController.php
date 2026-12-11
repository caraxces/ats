<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LeaveFormRequest;
use App\Models\LeaveRequest;
use App\Models\LeaveSheetRow;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\LeaveRules;
use App\Services\LeaveSheet\WriteBack;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Nghỉ phép — chuyển từ viewLeave / leaveForm / decideLeave của app cũ (index.html:1852-1958).
 * RLS + trigger tg_leave_guard của Supabase trở thành các kiểm tra ở đây (xem App\Services\LeaveRules).
 */
class LeaveController extends Controller
{
    /** Danh sách đơn trong phạm vi + hàng chờ duyệt + hạn mức phép năm của chính mình. */
    public function index(Request $request): JsonResponse
    {
        $u = $request->user();
        $year = (int) now(config('app.timezone'))->year;
        $reports = LeaveRules::reportIds($u);
        $types = LeaveType::ordered()->get();
        $labels = $types->pluck('label', 'key');

        $rows = LeaveRules::scope(LeaveRequest::query(), $u)->with(self::WITH)
            ->orderByDesc('start_date')->orderByDesc('created_at')->get()
            ->map(fn (LeaveRequest $l) => $this->present($l, $u, $reports, $labels));

        $summary = null;
        if ($u->employee_id) {
            $summary = LeaveRules::balance($u->employee_id, $year) + [
                'my_pending' => $rows->where('employee_id', $u->employee_id)->where('status', 'pending')->count(),
            ];
        }

        return response()->json([
            'data' => $rows->values(),
            // "Chờ bạn duyệt": HR → mọi đơn chờ; người khác → đơn chờ của cấp dưới trực tiếp + đơn Form ghi email mình.
            'queue' => $u->hasPerm('leave', 'approve') ? $rows->where('can_decide', true)->values() : [],
            'summary' => $summary,
            'types' => $types,
            'statuses' => LeaveRequest::STATUSES,
            'sources' => LeaveRequest::SOURCES,
            'my_employee_id' => $u->employee_id,
            'year' => $year,
            'can' => [
                'create' => $u->hasPerm('leave', 'create'),
                'approve' => $u->hasPerm('leave', 'approve'),
                'pick_employee' => $u->isHr(),
                'set_status' => $u->isHr() && $u->hasPerm('leave', 'edit'),
                'delete' => $u->isHr() && $u->hasPerm('leave', 'delete'),
                'balances' => $u->isHr(),
                'balances_edit' => $u->isHr() && $u->hasPerm('leave', 'edit'),
                'types' => $u->isHr() && ($u->hasPerm('leave', 'create') || $u->hasPerm('leave', 'edit')),
                'sheet' => $u->isHr(),
                'sheet_edit' => $u->isHr() && $u->hasPerm('leave', 'edit'),
            ],
        ]);
    }

    public function store(LeaveFormRequest $request): JsonResponse
    {
        $u = $request->user();
        $l = new LeaveRequest(['created_by' => $u->id]);
        $this->fill($l, $request->validated(), $u, $request->has('status'));
        $l->save();

        return response()->json(['data' => $this->presentOne($l, $u), 'message' => 'Đã gửi đơn nghỉ, chờ duyệt'], 201);
    }

    public function update(LeaveFormRequest $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $u = $request->user();
        $l = $leaveRequest;
        abort_unless(LeaveRules::canSee($u, $l), 404);
        if (! LeaveRules::canEdit($u, $l)) {
            abort(403, $l->employee_id === $u->employee_id
                ? 'Đơn đã được xử lý — liên hệ HR nếu cần sửa'
                : 'Bạn chỉ sửa được đơn nghỉ của chính mình.');
        }
        $before = $l->status;
        $this->fill($l, $request->validated(), $u, $request->has('status'));
        $l->save();
        if ($l->status !== $before) {
            WriteBack::afterDecision($l); // đơn từ Form: ghi trạng thái mới lên Sheet (lỗi không làm hỏng việc lưu)
        }

        return response()->json(['data' => $this->presentOne($l, $u), 'message' => 'Đã cập nhật đơn']);
    }

    /** Duyệt / từ chối (decideLeave). Chỉ đổi được đơn còn chờ duyệt — ai bấm sau sẽ nhận thông báo. */
    public function decide(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $u = $request->user();
        $l = $leaveRequest;
        $data = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected'])],
            'note' => ['nullable', 'string', 'max:2000'],
        ], [], ['status' => 'trạng thái', 'note' => 'lý do từ chối']);
        abort_unless(LeaveRules::canSee($u, $l), 404);
        if (! LeaveRules::canDecide($u, $l)) {
            abort(403, $l->employee_id === $u->employee_id
                ? 'Không thể tự duyệt đơn nghỉ của chính mình'
                : 'Bạn chỉ duyệt được đơn nghỉ của cấp dưới trực tiếp hoặc đơn ghi email bạn là người duyệt.');
        }

        $note = $data['status'] === 'rejected' ? (trim((string) ($data['note'] ?? '')) ?: null) : null;
        $changed = LeaveRequest::whereKey($l->id)->where('status', 'pending')->update([
            'status' => $data['status'], 'decided_at' => now(), 'approver_name' => $u->email, 'decision_note' => $note,
        ]);
        if ($changed === 0) {
            return response()->json(['message' => 'Đơn này đã được người khác xử lý', 'code' => 'already_decided'], 409);
        }
        $l->refresh();
        Audit::log($data['status'] === 'approved' ? 'leave.approve' : 'leave.reject', $l,
            ['employee_id' => $l->employee_id, 'start_date' => $l->start_date?->format('Y-m-d'), 'days' => $l->days, 'note' => $note]);
        WriteBack::afterDecision($l); // đơn từ Form: ghi kết quả lên Sheet + báo nhân viên (nếu bật)

        return response()->json([
            'data' => $this->presentOne($l, $u),
            'message' => $data['status'] === 'approved' ? 'Đã duyệt đơn' : 'Đã từ chối đơn',
        ]);
    }

    /** Xoá đơn — chỉ HR (chính sách leave_hr của app cũ) và có quyền xoá ở nhóm Nghỉ phép. */
    public function destroy(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        abort_unless($request->user()->isHr(), 403, 'Chỉ HR xoá được đơn nghỉ.');
        // Đơn từ Form: đánh dấu dòng Sheet "bỏ qua" để lần đồng bộ sau không nhập lại.
        LeaveSheetRow::where('leave_request_id', $leaveRequest->id)->update([
            'match_status' => 'ignored', 'ignored_at' => now(), 'ignored_by' => $request->user()->id,
            'error' => 'Đơn đã bị xoá trong hệ thống', 'writeback_pending' => false,
        ]);
        $leaveRequest->delete();
        Audit::log('leave.delete', $leaveRequest, [
            'employee_id' => $leaveRequest->employee_id, 'type_key' => $leaveRequest->type_key,
            'start_date' => $leaveRequest->start_date?->format('Y-m-d'), 'status' => $leaveRequest->status,
        ]);

        return response()->json(null, 204);
    }

    /**
     * Ghi các trường của form theo quy tắc app cũ + tg_leave_guard:
     * - không phải HR: đơn luôn của chính mình và luôn "chờ duyệt" (sửa đơn là phải duyệt lại);
     * - bỏ trống số ngày → tự tính bằng workDays(); số ngày phải > 0;
     * - đổi trạng thái sang duyệt/từ chối cần quyền "Duyệt / xác nhận", ghi người duyệt + thời điểm.
     */
    private function fill(LeaveRequest $l, array $data, User $u, bool $statusSent): void
    {
        $hr = $u->isHr();
        // Làm thêm giờ / quyền lợi phụ nữ không tính bằng ngày nghỉ: được để 0 ngày.
        $zeroOk = in_array($data['type_key'], LeaveType::ZERO_DAY_TYPES, true);
        $days = isset($data['days']) && ((float) $data['days'] != 0.0 || $zeroOk)
            ? (float) $data['days']
            : LeaveRules::workDays($data['start_date'], $data['end_date']);
        if ($days <= 0 && ! $zeroOk) {
            throw ValidationException::withMessages(['days' => 'Số ngày nghỉ phải lớn hơn 0']);
        }

        $old = $l->exists ? $l->status : null;
        $status = $hr ? (($statusSent ? ($data['status'] ?? null) : null) ?? ($old ?? 'pending')) : 'pending';

        $l->fill([
            'employee_id' => $hr ? $data['employee_id'] : $u->employee_id,
            'type_key' => $data['type_key'],
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'days' => $days,
            'reason' => $data['reason'] ?? null,
            'status' => $status,
        ]);

        if (! $hr && ! $l->exists) {
            $l->fill(['approver_name' => null, 'decided_at' => null, 'decision_note' => null]);
        }

        if ($status !== $old && in_array($status, ['approved', 'rejected'], true)) {
            if (! $u->hasPerm('leave', 'approve')) {
                abort(403, 'Vai trò của bạn không có quyền duyệt đơn nghỉ phép');
            }
            $l->fill(['decided_at' => now(), 'approver_name' => $u->email]);
        }
    }

    private const WITH = ['employee:id,full_name,department', 'sheetRow:id,leave_request_id,tab,row_number,writeback_pending,writeback_error'];

    private function presentOne(LeaveRequest $l, User $u): array
    {
        $l->load(self::WITH);

        return $this->present($l, $u, LeaveRules::reportIds($u), LeaveType::pluck('label', 'key'));
    }

    private function present(LeaveRequest $l, User $u, array $reports, Collection $labels): array
    {
        return [
            'id' => $l->id,
            'employee_id' => $l->employee_id,
            'employee_name' => $l->employee?->full_name,
            'type_key' => $l->type_key,
            'type_label' => $labels[$l->type_key] ?? $l->type_key,
            'start_date' => $l->start_date?->format('Y-m-d'),
            'end_date' => $l->end_date?->format('Y-m-d'),
            'days' => (float) $l->days,
            'reason' => $l->reason,
            'status' => $l->status,
            'status_label' => LeaveRequest::STATUSES[$l->status] ?? $l->status,
            'approver_name' => $l->approver_name,
            'decided_at' => $l->decided_at?->toIso8601String(),
            'decision_note' => $l->decision_note,
            'created_at' => $l->created_at?->toIso8601String(),
            'can_edit' => $u->hasPerm('leave', 'edit') && LeaveRules::canEdit($u, $l),
            'can_decide' => $l->status === 'pending' && LeaveRules::canDecide($u, $l, $reports),
            // Đơn từ Google Form
            'source' => $l->source ?? 'app',
            'department' => $l->employee?->department ?? $l->form_department,
            'start_time' => $l->start_time,
            'end_time' => $l->end_time,
            'paid_days' => $l->paid_days,
            'unpaid_days' => $l->unpaid_days,
            'hr_paid_days' => $l->hr_paid_days,
            'hr_unpaid_days' => $l->hr_unpaid_days,
            'hr_adjust_note' => $l->hr_adjust_note,
            'trip_days' => $l->trip_days,
            'ot_hours' => $l->ot_hours,
            'ot_kind' => $l->ot_kind,
            'ot_pay' => $l->ot_pay,
            'women_benefit' => $l->women_benefit,
            'paid_kind' => $l->paid_kind,
            'unpaid_reason' => $l->unpaid_reason,
            'trip_reason' => $l->trip_reason,
            'other_reason' => $l->other_reason,
            'submitter_email' => $l->submitter_email,
            'approver_emails' => $l->approver_emails ?? [],
            'submitted_at' => $l->submitted_at?->toIso8601String(),
            'listed_approver' => LeaveRules::isListedApprover($u, $l),
            'sheet' => $u->isHr() && $l->sheetRow ? [
                'tab' => $l->sheetRow->tab, 'row' => $l->sheetRow->row_number,
                'writeback_pending' => $l->sheetRow->writeback_pending, 'writeback_error' => $l->sheetRow->writeback_error,
            ] : null,
        ];
    }
}
