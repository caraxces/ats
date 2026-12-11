<?php

namespace App\Services;

use App\Models\Backup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sao lưu toàn bộ dữ liệu nghiệp vụ — chuyển từ hàm make_backup() của Supabase:
 * chụp JSON từng bảng, ghi vào ô = ngày trong tháng (1..31, ghi đè bản cũ cùng ngày → giữ 31 bản), kèm số dòng.
 * Khác bản cũ: ngày tính theo giờ Việt Nam (bản cũ theo UTC); `profiles` → `users` (bỏ mật khẩu, mã 2FA, token);
 * thêm `roles`, `role_perms` để phục hồi được phân quyền; không có `allowed_domains` (hệ thống mới không dùng).
 */
final class Backups
{
    /** Bảng được chụp, đúng thứ tự của make_backup(). */
    public const TABLES = [
        'stages', 'jobs', 'candidates', 'candidate_events', 'employees', 'employee_private', 'employee_documents',
        'contracts', 'probation_reviews', 'onboarding_templates', 'onboarding_template_items', 'onboarding_items', 'newhire_forms',
        'leave_types', 'leave_requests', 'leave_balances', 'offers', 'email_templates', 'email_log',
        'users', 'roles', 'role_perms', 'notifications', 'appointments', 'leave_sheet_rows', 'app_settings',
    ];

    /** Dòng không bao giờ đưa vào bản sao lưu (bí mật). */
    public const EXCLUDED_ROWS = [
        'app_settings' => ['key' => ['ai']], // Anthropic API key (đã mã hoá, vẫn không xuất ra)
    ];

    /** Cột không bao giờ đưa vào bản sao lưu. */
    public const EXCLUDED_COLUMNS = [
        'users' => ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'],
    ];

    /**
     * Chụp một bản ngay. Trả về như RPC cũ: slot, taken_at, row_counts, size_kb.
     *
     * @return array{slot: int, taken_at: string, row_counts: array<string, int>, size_kb: float}
     */
    public function make(?User $by = null): array
    {
        $snap = [];
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $cols = array_values(array_diff(Schema::getColumnListing($table), self::EXCLUDED_COLUMNS[$table] ?? []));
            $q = DB::table($table)->select($cols);
            foreach (self::EXCLUDED_ROWS[$table] ?? [] as $col => $values) {
                $q->whereNotIn($col, $values);
            }
            $snap[$table] = $q->get()->all();
        }
        $counts = array_map('count', $snap);
        $json = json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $now = now('Asia/Ho_Chi_Minh');
        $slot = $now->day;
        Backup::updateOrCreate(['slot' => $slot], [
            'taken_at' => $now->copy()->setTimezone(config('app.timezone')),
            'row_counts' => $counts,
            'data' => $json,
            'taken_by' => $by?->id,
        ]);

        return [
            'slot' => $slot,
            'taken_at' => $now->toIso8601String(),
            'row_counts' => $counts,
            'size_kb' => round(strlen($json) / 1024, 1),
        ];
    }
}
