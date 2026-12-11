<?php

namespace App\Services\Google;

use App\Models\GoogleAccount;
use App\Models\User;
use Illuminate\Support\Facades\Http;

/**
 * OAuth 2.0 với Google cho từng người dùng (ứng dụng loại Internal trong Google Workspace helidirect.com).
 * Chỉ xin đúng quyền cho tính năng người dùng bật (FEATURES); xin thêm sau bằng include_granted_scopes.
 */
final class GoogleOAuth
{
    public const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    /** Tính năng → scope Google cần có. */
    public const FEATURES = [
        'calendar' => 'https://www.googleapis.com/auth/calendar.events',
        'freebusy' => 'https://www.googleapis.com/auth/calendar.freebusy',
        'gmail' => 'https://www.googleapis.com/auth/gmail.send',
        'sheets' => 'https://www.googleapis.com/auth/spreadsheets',
    ];

    public const LABELS = [
        'calendar' => 'Tạo lịch hẹn trên Google Calendar',
        'freebusy' => 'Xem giờ bận / rảnh của người được mời',
        'gmail' => 'Gửi thư từ Gmail của bạn',
        'sheets' => 'Đọc và ghi Google Sheet (đồng bộ nghỉ phép)',
    ];

    public static function configured(): bool
    {
        return (bool) (config('services.google.client_id') && config('services.google.client_secret'));
    }

    /** @param  list<string>  $features */
    public static function authUrl(User $user, array $features, string $state): string
    {
        $scopes = ['openid', 'email', ...array_map(fn ($f) => self::FEATURES[$f], $features)];
        $q = [
            'client_id' => config('services.google.client_id'),
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'scope' => implode(' ', $scopes),
            'access_type' => 'offline',
            'prompt' => 'consent', // luôn nhận refresh_token mới
            'include_granted_scopes' => 'true',
            'state' => $state,
            'login_hint' => $user->email,
        ];
        if ($hd = self::allowedDomains()[0] ?? null) {
            $q['hd'] = $hd;
        }

        return self::AUTH_URL.'?'.http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    public static function redirectUri(): string
    {
        return config('services.google.redirect') ?: url('/google/callback');
    }

    /** @return list<string> */
    public static function allowedDomains(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', strtolower((string) config('services.google.allowed_domains'))))));
    }

    /**
     * Đổi code lấy token và lưu. id_token nhận trực tiếp từ endpoint token của Google qua TLS nên đọc payload
     * không cần kiểm chữ ký (theo hướng dẫn của Google), nhưng vẫn kiểm aud, email_verified và tên miền.
     */
    public static function exchange(User $user, string $code): GoogleAccount
    {
        $res = Http::asForm()->timeout(20)->post(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'redirect_uri' => self::redirectUri(),
            'grant_type' => 'authorization_code',
        ]);
        if (! $res->ok()) {
            throw new GoogleException('Google từ chối mã đăng nhập: '.($res->json('error_description') ?? $res->json('error') ?? $res->status()));
        }
        $t = $res->json();
        $claims = self::claims((string) ($t['id_token'] ?? ''));
        if (($claims['aud'] ?? null) !== config('services.google.client_id') || empty($claims['email_verified'])) {
            throw new GoogleException('Không xác minh được tài khoản Google.');
        }
        $email = strtolower((string) $claims['email']);
        $domains = self::allowedDomains();
        if ($domains && ! in_array(substr(strrchr($email, '@') ?: '', 1), $domains, true)) {
            throw new GoogleException('Chỉ kết nối được tài khoản Google của công ty ('.implode(', ', $domains).').');
        }

        $acc = GoogleAccount::find($user->id);
        $refresh = $t['refresh_token'] ?? $acc?->refresh_token;
        if (! $refresh) {
            throw new GoogleException('Google không trả refresh token. Vào myaccount.google.com/permissions gỡ quyền ứng dụng rồi kết nối lại.');
        }

        return GoogleAccount::updateOrCreate(['user_id' => $user->id], [
            'google_email' => $email,
            'access_token' => $t['access_token'],
            'refresh_token' => $refresh,
            'expires_at' => now()->addSeconds((int) ($t['expires_in'] ?? 3600)),
            'scopes' => (string) ($t['scope'] ?? ''),
            'connected_at' => now(),
            'last_error' => null,
        ]);
    }

    /** Access token còn hạn (tự làm mới khi còn dưới 60 giây). */
    public static function accessToken(GoogleAccount $acc): string
    {
        if ($acc->expires_at && $acc->expires_at->gt(now()->addSeconds(60))) {
            return $acc->access_token;
        }
        $res = Http::asForm()->timeout(20)->post(self::TOKEN_URL, [
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'refresh_token' => $acc->refresh_token,
            'grant_type' => 'refresh_token',
        ]);
        if (! $res->ok()) {
            $err = (string) ($res->json('error') ?? $res->status());
            $acc->forceFill(['last_error' => $err === 'invalid_grant'
                ? 'Quyền truy cập Google đã bị thu hồi hoặc hết hạn — cần kết nối lại.' : "Làm mới token lỗi: {$err}"])->save();
            throw new GoogleException($acc->last_error, needsReconnect: $err === 'invalid_grant');
        }
        $acc->forceFill([
            'access_token' => $res->json('access_token'),
            'expires_at' => now()->addSeconds((int) $res->json('expires_in', 3600)),
            'scopes' => $res->json('scope') ?: $acc->scopes,
            'last_error' => null,
        ])->save();

        return $acc->access_token;
    }

    /** Thu hồi quyền phía Google (cố gắng) rồi xoá token. */
    public static function disconnect(GoogleAccount $acc): void
    {
        try {
            Http::asForm()->timeout(10)->post(self::REVOKE_URL, ['token' => $acc->refresh_token]);
        } catch (\Throwable $e) {
            report($e);
        }
        $acc->delete();
    }

    private static function claims(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) < 2) {
            return [];
        }
        $json = base64_decode(strtr($parts[1], '-_', '+/'), true);

        return is_string($json) ? (json_decode($json, true) ?: []) : [];
    }
}
