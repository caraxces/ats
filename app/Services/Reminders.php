<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Quét nhắc việc — chuyển nguyên hàm refresh_notifications() của Supabase (dump schema 2026-10-21):
 * cùng điều kiện, cùng nội dung, cùng quy tắc tự đóng. Mỗi (loại, bản ghi, hạn) chỉ thêm một lần.
 * Ngày "hôm nay" theo giờ Việt Nam (app timezone), không theo UTC.
 */
final class Reminders
{
    /** Trả số nhắc việc đang mở sau khi quét. */
    public function refresh(?CarbonImmutable $today = null): int
    {
        $today = ($today ?? CarbonImmutable::now(config('app.timezone')))->startOfDay();
        $d = fn ($date) => $date ? CarbonImmutable::parse($date)->format('d/m/Y') : '';
        $rows = [];

        // Hợp đồng sắp hết hạn trong 30 ngày.
        foreach (DB::table('contracts as c')->join('employees as e', 'e.id', '=', 'c.employee_id')
            ->where('c.status', 'active')->whereNotNull('c.end_date')
            ->whereBetween('c.end_date', [$today->toDateString(), $today->addDays(30)->toDateString()])
            ->get(['c.id', 'c.contract_no', 'c.end_date', 'e.full_name']) as $c) {
            $rows[] = $this->row('contract_expiring', 'Hợp đồng sắp hết hạn: '.$c->full_name,
                'Hợp đồng '.($c->contract_no ?: '(chưa có số)').' hết hạn ngày '.$d($c->end_date), $c->end_date, 'contracts', $c->id);
        }

        // Đến hạn đánh giá thử việc: từ ngày thứ 45 sau ngày vào làm, chưa có đánh giá. Hạn = +55, cần trước +60.
        foreach (DB::table('employees as e')->where('e.status', 'probation')->whereNotNull('e.start_date')
            ->where('e.start_date', '<=', $today->subDays(45)->toDateString())
            ->whereNotExists(fn ($q) => $q->from('probation_reviews as r')->whereColumn('r.employee_id', 'e.id'))
            ->get(['e.id', 'e.full_name', 'e.start_date']) as $e) {
            $start = CarbonImmutable::parse($e->start_date);
            $rows[] = $this->row('probation_due', 'Đến hạn đánh giá thử việc: '.$e->full_name,
                'Vào làm '.$d($start).', cần đánh giá trước '.$d($start->addDays(60)), $start->addDays(55)->toDateString(), 'employees', $e->id);
        }

        // Việc onboarding quá hạn.
        foreach (DB::table('onboarding_items as i')->join('employees as e', 'e.id', '=', 'i.employee_id')
            ->where('i.done', false)->whereNotNull('i.due_date')->where('i.due_date', '<', $today->toDateString())
            ->get(['i.id', 'i.title', 'i.owner_role', 'i.due_date', 'e.full_name']) as $i) {
            $rows[] = $this->row('onboarding_overdue', 'Onboarding quá hạn: '.$i->full_name,
                $i->title.' (phụ trách: '.($i->owner_role ?: 'chưa gán').')', $i->due_date, 'onboarding_items', $i->id);
        }

        // Offer sắp hết hạn phản hồi (±3 ngày).
        foreach (DB::table('offers')->where('status', 'sent')->whereNotNull('expires_on')
            ->whereBetween('expires_on', [$today->subDays(3)->toDateString(), $today->addDays(3)->toDateString()])
            ->get(['id', 'candidate_name', 'position_title', 'expires_on']) as $o) {
            $rows[] = $this->row('offer_expiring', 'Offer chờ phản hồi: '.$o->candidate_name,
                'Vị trí '.$o->position_title.', hạn phản hồi '.$d($o->expires_on), $o->expires_on, 'offers', $o->id);
        }

        // Đơn nghỉ phép chờ duyệt quá 2 ngày.
        foreach (DB::table('leave_requests as l')->join('employees as e', 'e.id', '=', 'l.employee_id')
            ->where('l.status', 'pending')->where('l.created_at', '<', now()->subDays(2))
            ->get(['l.id', 'l.start_date', 'l.end_date', 'e.full_name']) as $l) {
            $rows[] = $this->row('leave_pending', 'Đơn nghỉ phép chờ duyệt: '.$l->full_name,
                'Nghỉ từ '.$d($l->start_date).' đến '.$d($l->end_date), $l->start_date, 'leave_requests', $l->id);
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('notifications')->insertOrIgnore($chunk); // trùng (loại, bản ghi, hạn) → bỏ qua
        }

        $this->closeResolved($today);

        return DB::table('notifications')->where('status', 'open')->count();
    }

    private function row(string $kind, string $title, string $body, ?string $due, string $table, string $refId): array
    {
        return [
            'id' => (string) Str::uuid7(), 'kind' => $kind, 'title' => Str::limit($title, 255, ''), 'body' => $body,
            'due_date' => $due ? substr($due, 0, 10) : null, 'ref_table' => $table, 'ref_id' => $refId,
            'status' => 'open', 'created_at' => now(),
        ];
    }

    /** Tự đóng nhắc việc khi việc gốc đã được xử lý (như cuối hàm refresh_notifications). */
    private function closeResolved(CarbonImmutable $today): void
    {
        $open = fn (string $kind) => DB::table('notifications as n')->where('n.status', 'open')->where('n.kind', $kind);
        $close = ['status' => 'done', 'resolved_at' => now()];

        $open('onboarding_overdue')->whereExists(fn ($q) => $q->from('onboarding_items as i')
            ->whereColumn('i.id', 'n.ref_id')->where('i.done', true))->update($close);
        $open('probation_due')->whereExists(fn ($q) => $q->from('probation_reviews as r')
            ->whereColumn('r.employee_id', 'n.ref_id'))->update($close);
        $open('leave_pending')->whereExists(fn ($q) => $q->from('leave_requests as l')
            ->whereColumn('l.id', 'n.ref_id')->where('l.status', '!=', 'pending'))->update($close);
        $open('offer_expiring')->whereExists(fn ($q) => $q->from('offers as o')
            ->whereColumn('o.id', 'n.ref_id')->where('o.status', '!=', 'sent'))->update($close);
        $open('contract_expiring')->whereExists(fn ($q) => $q->from('contracts as c')->whereColumn('c.id', 'n.ref_id')
            ->where(fn ($w) => $w->where('c.status', '!=', 'active')->orWhere('c.end_date', '>', $today->addDays(30)->toDateString())))
            ->update($close);
    }
}
