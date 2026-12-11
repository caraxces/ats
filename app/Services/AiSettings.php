<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;

/**
 * Cấu hình AI đọc CV (Anthropic) nhập trên giao diện (Phân quyền → Tích hợp). Key mã hoá bằng APP_KEY trong
 * app_settings (khoá "ai"), không bao giờ trả ra API — chỉ 4 ký tự cuối để nhận diện; không nằm trong bản sao lưu.
 * Key nhập trên giao diện được ưu tiên hơn ANTHROPIC_API_KEY trong .env.
 */
final class AiSettings
{
    public const KEY = 'ai';

    public const DEFAULT_MODEL = 'claude-opus-5-5';

    /** Model cho phép chọn: chính xác nhất → nhanh / rẻ nhất. */
    public const MODELS = [
        'claude-opus-5-5' => 'Claude Opus 5.5 — chính xác nhất (mặc định)',
        'claude-sonnet-5-5' => 'Claude Sonnet 5.5 — cân bằng',
        'claude-haiku-5-5' => 'Claude Haiku 5.5 — nhanh, rẻ nhất',
    ];

    private static function stored(): array
    {
        try {
            $v = AppSetting::read(self::KEY, []);
        } catch (QueryException) {
            return []; // chưa có bảng (đang deploy / test không dùng DB): chỉ dùng .env
        }

        return is_array($v) ? $v : [];
    }

    /** Key đang dùng: giao diện → .env → null. */
    public static function key(): ?string
    {
        $enc = self::stored()['key_enc'] ?? null;
        if ($enc) {
            try {
                return Crypt::decryptString($enc);
            } catch (\Throwable $e) {
                report($e); // APP_KEY đổi → key cũ không giải mã được: coi như chưa có, dùng .env
            }
        }

        return config('services.anthropic.key') ?: null;
    }

    public static function source(): ?string
    {
        if (! empty(self::stored()['key_enc'])) {
            return 'ui';
        }

        return config('services.anthropic.key') ? 'env' : null;
    }

    public static function model(): string
    {
        $m = self::stored()['model'] ?? null;

        return is_string($m) && isset(self::MODELS[$m]) ? $m : (config('services.anthropic.cv_model') ?: self::DEFAULT_MODEL);
    }

    public static function save(?string $key, string $model, ?string $userId): void
    {
        $cur = self::stored();
        $next = ['model' => $model, 'updated_at' => now()->toIso8601String(), 'updated_by' => $userId];
        if ($key !== null) {
            $next += ['key_enc' => Crypt::encryptString($key), 'hint' => mb_substr($key, -4)];
        } elseif (! empty($cur['key_enc'])) {
            $next += ['key_enc' => $cur['key_enc'], 'hint' => $cur['hint'] ?? null];
        }
        AppSetting::write(self::KEY, $next, $userId);
    }

    public static function clearKey(?string $userId): void
    {
        $cur = self::stored();
        AppSetting::write(self::KEY, ['model' => $cur['model'] ?? null, 'updated_at' => now()->toIso8601String(), 'updated_by' => $userId], $userId);
    }

    /** Trạng thái cho giao diện — không bao giờ có key. */
    public static function status(): array
    {
        $s = self::stored();
        $source = self::source();

        return [
            'configured' => $source !== null,
            'source' => $source,
            'key_hint' => $source === 'ui' ? ($s['hint'] ?? null) : ($source === 'env' ? mb_substr((string) config('services.anthropic.key'), -4) : null),
            'model' => self::model(),
            'models' => collect(self::MODELS)->map(fn ($label, $id) => ['id' => $id, 'label' => $label])->values(),
            'updated_at' => $s['updated_at'] ?? null,
            'updated_by' => $s['updated_by'] ?? null,
        ];
    }
}
