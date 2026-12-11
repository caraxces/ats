<?php

namespace App\Services\LeaveSheet;

use App\Models\AppSetting;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Cấu hình đồng bộ (AppSetting "leave_sheet", chỉ HR sửa) và kết quả lần chạy gần nhất ("leave_sheet_state").
 */
final class Settings
{
    public const KEY = 'leave_sheet';

    public const STATE = 'leave_sheet_state';

    public const DEFAULTS = [
        'spreadsheet_id' => null,
        'url' => null,
        'tab_current' => 'Form Responses',
        'tab_history' => null,
        'sync_user_id' => null,
        'cutover_at' => null,          // 'Y-m-d H:i:s' giờ Việt Nam
        'writeback' => true,
        'notify_managers' => false,
        'notify_employee' => false,
        'enabled' => false,
        'balance_tab' => 'Annual Leave {year}',
        'aliases' => [],               // "code:VNM-HD-004" | "email:a@x.com" → employee_id (HR gắn tay)
    ];

    public static function get(): array
    {
        $v = AppSetting::read(self::KEY, []);

        return array_replace(self::DEFAULTS, is_array($v) ? $v : []);
    }

    public static function put(array $cfg, ?string $userId = null): void
    {
        AppSetting::write(self::KEY, array_replace(self::DEFAULTS, $cfg), $userId);
    }

    public static function state(): array
    {
        $v = AppSetting::read(self::STATE, []);

        return is_array($v) ? $v : [];
    }

    public static function putState(array $state): void
    {
        AppSetting::write(self::STATE, $state);
    }

    public static function syncUser(?array $cfg = null): ?User
    {
        $id = ($cfg ?? self::get())['sync_user_id'] ?? null;

        return $id ? User::find($id) : null;
    }

    public static function cutover(?array $cfg = null): ?CarbonImmutable
    {
        $c = ($cfg ?? self::get())['cutover_at'] ?? null;

        return $c ? CarbonImmutable::parse($c, Parser::TZ) : null;
    }

    /** Lấy id bảng tính từ URL ".../spreadsheets/d/<id>/edit…" hoặc chính id. */
    public static function spreadsheetId(?string $urlOrId): ?string
    {
        $s = trim((string) $urlOrId);
        if ($s === '') {
            return null;
        }
        if (preg_match('#/spreadsheets/d/([A-Za-z0-9_-]{20,})#', $s, $m)) {
            return $m[1];
        }

        return preg_match('/^[A-Za-z0-9_-]{20,}$/', $s) ? $s : null;
    }

    /** @return list<string> */
    public static function tabs(?array $cfg = null): array
    {
        $cfg ??= self::get();

        return array_values(array_unique(array_filter([$cfg['tab_current'] ?? null, $cfg['tab_history'] ?? null])));
    }
}
