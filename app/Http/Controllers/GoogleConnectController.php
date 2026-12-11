<?php

namespace App\Http\Controllers;

use App\Models\GoogleAccount;
use App\Services\Google\GoogleException;
use App\Services\Google\GoogleOAuth;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Kết nối Google của người dùng đang đăng nhập.
 *   GET /google/connect?features=calendar,gmail&return=/account → chuyển sang trang đồng ý của Google
 *   GET /google/callback                                         → Google trả về, lưu token, quay lại trang cũ
 *   GET /api/google  ·  DELETE /api/google                       → trạng thái / ngắt kết nối
 */
class GoogleConnectController extends Controller
{
    public function connect(Request $request): RedirectResponse
    {
        $return = $this->safeReturn($request->query('return'));
        if (! GoogleOAuth::configured()) {
            return redirect($return.$this->sep($return).'google=not_configured');
        }
        $features = array_values(array_intersect(
            explode(',', (string) $request->query('features', 'calendar,freebusy,gmail')),
            array_keys(GoogleOAuth::FEATURES),
        )) ?: ['calendar', 'freebusy', 'gmail'];
        // Giữ quyền đã cấp trước đó khi xin thêm (include_granted_scopes cũng làm vậy phía Google).
        if ($acc = GoogleAccount::find($request->user()->id)) {
            foreach (GoogleOAuth::FEATURES as $f => $_) {
                if ($acc->can($f) && ! in_array($f, $features, true)) {
                    $features[] = $f;
                }
            }
        }
        $state = Str::random(40);
        $request->session()->put('google_oauth', ['state' => $state, 'return' => $return, 'at' => time()]);

        return redirect()->away(GoogleOAuth::authUrl($request->user(), $features, $state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $saved = $request->session()->pull('google_oauth');
        $return = $this->safeReturn($saved['return'] ?? null);
        $back = fn (string $status, string $reason = '') => redirect(
            $return.$this->sep($return).'google='.$status.($reason !== '' ? '&reason='.rawurlencode($reason) : ''));

        if (! $saved || ! hash_equals((string) $saved['state'], (string) $request->query('state')) || time() - $saved['at'] > 900) {
            return $back('error', 'Phiên kết nối không hợp lệ hoặc đã quá 15 phút, thử lại.');
        }
        if ($request->query('error')) {
            return $back('error', $request->query('error') === 'access_denied' ? 'Bạn đã không cho phép.' : (string) $request->query('error'));
        }
        try {
            $acc = GoogleOAuth::exchange($request->user(), (string) $request->query('code'));
        } catch (GoogleException $e) {
            return $back('error', $e->getMessage());
        }
        Audit::log('google.connected', $request->user(), ['google_email' => $acc->google_email, 'scopes' => $acc->grantedScopes()]);

        return $back('connected');
    }

    public function status(Request $request): JsonResponse
    {
        return response()->json(['data' => self::present(GoogleAccount::find($request->user()->id))]);
    }

    public function disconnect(Request $request): JsonResponse
    {
        if ($acc = GoogleAccount::find($request->user()->id)) {
            GoogleOAuth::disconnect($acc);
            Audit::log('google.disconnected', $request->user(), ['google_email' => $acc->google_email]);
        }

        return response()->json(['data' => self::present(null), 'message' => 'Đã ngắt kết nối Google']);
    }

    public static function present(?GoogleAccount $acc): array
    {
        $features = [];
        foreach (GoogleOAuth::LABELS as $f => $label) {
            $features[] = ['key' => $f, 'label' => $label, 'granted' => (bool) $acc?->can($f)];
        }

        return [
            'configured' => GoogleOAuth::configured(),
            'connected' => (bool) $acc,
            'google_email' => $acc?->google_email,
            'connected_at' => $acc?->connected_at?->toIso8601String(),
            'last_used_at' => $acc?->last_used_at?->toIso8601String(),
            'error' => $acc?->last_error,
            'features' => $features,
        ];
    }

    /** Chỉ cho quay lại đường dẫn nội bộ (chặn open redirect). */
    private function safeReturn(mixed $path): string
    {
        $p = is_string($path) ? $path : '';

        return preg_match('#^/(?![/\\\\])[\w\-/]*$#', $p) ? $p : '/account';
    }

    private function sep(string $url): string
    {
        return str_contains($url, '?') ? '&' : '?';
    }
}
