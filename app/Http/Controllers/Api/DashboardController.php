<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LeaveRequest;
use App\Models\Reminder;
use App\Models\User;
use App\Services\LeaveRules;
use App\Services\Reminders;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Tổng quan — chuyển từ viewDash của app cũ (index.html:1787-1841). Số liệu tính ở server, theo phạm vi
 * người xem: mỗi ô chỉ có khi được xem module tương ứng (app cũ: chỉ đếm những dòng RLS cho đọc).
 */
class DashboardController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $u = $request->user();
        $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $tiles = [];
        $panels = [];

        if ($u->hasPerm('employees', 'view')) {
            $working = DB::table('employees')->where('status', '!=', 'left');
            $tiles['employees_working'] = (clone $working)->count();
            $tiles['employees_probation'] = (clone $working)->where('status', 'probation')->count();
            $panels['by_department'] = (clone $working)->selectRaw('department as k, count(*) as v')->groupBy('department')
                ->get()->map(fn ($r) => [$r->k ?: 'Chưa gán', (int) $r->v])->sortByDesc(1)->values();
        }

        if ($u->hasPerm('jobs', 'view')) {
            $tiles['jobs_open'] = DB::table('jobs')->where('is_open', true)->count();
        }

        if ($u->hasPerm('candidates', 'view')) {
            $active = DB::table('candidates')->where('status', 'active');
            $tiles['candidates_active'] = (clone $active)->count();
            $counts = (clone $active)->selectRaw('stage, count(*) as v')->groupBy('stage')->pluck('v', 'stage');
            $panels['by_stage'] = DB::table('stages')->orderBy('sort_order')->get(['key', 'label'])
                ->map(fn ($s) => [$s->label, (int) ($counts[$s->key] ?? 0)]);
            $panels['by_source'] = (clone $active)->selectRaw('source as k, count(*) as v')->groupBy('source')->get()
                ->map(fn ($r) => [$r->k ?: 'Chưa rõ', (int) $r->v])->sortByDesc(1)->take(8)->values();
            // Thời gian tuyển trung bình: từ lúc tạo hồ sơ tới lúc vào vòng "hired", bỏ số âm.
            $days = DB::table('candidates')->where('stage', 'hired')->get(['created_at', 'stage_changed_at'])
                ->map(fn ($c) => (int) round((strtotime($c->stage_changed_at) - strtotime($c->created_at)) / 86400))
                ->filter(fn ($n) => $n >= 0);
            $tiles['time_to_hire_days'] = $days->isEmpty() ? null : (int) round($days->avg());
        }

        if ($u->hasPerm('offers', 'view')) {
            $by = DB::table('offers')->selectRaw('status, count(*) as v')->groupBy('status')->pluck('v', 'status');
            $tiles['offers_sent'] = (int) ($by['sent'] ?? 0);
            $panels['offers'] = [['Đồng ý', (int) ($by['accepted'] ?? 0)], ['Từ chối', (int) ($by['declined'] ?? 0)],
                ['Chờ phản hồi', (int) ($by['sent'] ?? 0)]];
        }

        // Hợp đồng: chỉ HR (RLS app cũ dùng is_hr) và có quyền xem hợp đồng.
        if ($u->isHr() && $u->hasPerm('contracts', 'view')) {
            $tiles['contracts_expiring'] = DB::table('contracts')->where('status', 'active')
                ->whereBetween('end_date', [$today->toDateString(), $today->addDays(30)->toDateString()])->count();
        }

        if ($u->hasPerm('leave', 'view')) {
            $tiles['leave_pending'] = LeaveRules::scope(LeaveRequest::query(), $u)->where('status', 'pending')->count();
        }

        $canSeeReminders = $this->canSeeReminders($u);

        return response()->json([
            'tiles' => $tiles,
            'panels' => $panels,
            'reminders' => $canSeeReminders ? Reminder::where('status', 'open')
                ->orderByRaw('due_date is null')->orderBy('due_date')->limit(20)->get()
                ->map(fn (Reminder $r) => [
                    'id' => $r->id, 'kind' => $r->kind, 'kind_label' => Reminder::KINDS[$r->kind] ?? $r->kind,
                    'title' => $r->title, 'body' => $r->body, 'due_date' => $r->due_date?->format('Y-m-d'),
                ]) : null,
            'reminders_open' => $canSeeReminders ? Reminder::where('status', 'open')->count() : null,
            'can' => ['see_reminders' => $canSeeReminders, 'refresh' => $canSeeReminders, 'resolve' => $u->isHr() && $canSeeReminders],
            'today' => $today->toDateString(),
        ]);
    }

    /** "Quét nhắc việc ngay". */
    public function refresh(Request $request, Reminders $reminders): JsonResponse
    {
        abort_unless($this->canSeeReminders($request->user()), 403, 'Vai trò của bạn không xem được nhắc việc.');
        $open = $reminders->refresh();
        Audit::log('reminders.refresh', 'reminders', ['open' => $open]);

        return response()->json(['open' => $open, 'message' => "Đã quét lại: {$open} việc cần xử lý."]);
    }

    /** "Đã xử lý" — chỉ HR (app cũ: chính sách notif_write dùng is_hr). */
    public function resolve(Request $request, Reminder $reminder): JsonResponse
    {
        $u = $request->user();
        abort_unless($u->isHr() && $this->canSeeReminders($u), 403, 'Chỉ HR đánh dấu nhắc việc đã xử lý.');
        $reminder->update(['status' => 'done', 'resolved_by' => $u->id, 'resolved_at' => now()]);
        Audit::log('reminders.resolve', $reminder, ['kind' => $reminder->kind, 'title' => $reminder->title]);

        return response()->json(null, 204);
    }

    /** Nhắc việc: vai trò gốc admin/hr/manager và có quyền xem Báo cáo (chính sách notif_read của app cũ). */
    private function canSeeReminders(User $u): bool
    {
        return in_array($u->base(), ['admin', 'hr', 'manager'], true) && $u->hasPerm('reports', 'view');
    }
}
