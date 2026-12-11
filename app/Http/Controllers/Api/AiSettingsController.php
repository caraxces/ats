<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AiSettings;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Phân quyền → Tích hợp: Anthropic API key + model cho AI đọc CV. Key chỉ ghi, không bao giờ đọc lại. */
class AiSettingsController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->present()]);
    }

    /** Lưu key (nếu gửi) + model. Key mới được kiểm tra với Anthropic trước khi lưu. */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'api_key' => ['nullable', 'string', 'max:300', 'regex:/^sk-ant-[A-Za-z0-9_\-]{20,}$/'],
            'model' => ['required', Rule::in(array_keys(AiSettings::MODELS))],
        ], ['api_key.regex' => 'Key Anthropic bắt đầu bằng "sk-ant-" — kiểm tra lại (dán đủ, không có dấu cách).'],
            ['api_key' => 'API key', 'model' => 'model']);
        $key = isset($data['api_key']) ? trim($data['api_key']) : null;
        if ($key !== null) {
            $this->verify($key);
        }
        AiSettings::save($key, $data['model'], $request->user()->id);
        Audit::log($key !== null ? 'settings.ai_key_saved' : 'settings.ai_model_saved', 'app_settings',
            ['model' => $data['model'], 'key_hint' => $key !== null ? mb_substr($key, -4) : null]);

        return response()->json(['data' => $this->present(), 'message' => $key !== null
            ? 'Đã lưu key — AI sẽ đọc CV từ lần tải CV tiếp theo.' : 'Đã lưu model.']);
    }

    public function destroy(Request $request): JsonResponse
    {
        AiSettings::clearKey($request->user()->id);
        Audit::log('settings.ai_key_removed', 'app_settings');

        return response()->json(['data' => $this->present(), 'message' => AiSettings::source() === 'env'
            ? 'Đã xoá key nhập trên giao diện — hệ thống quay về key trong cấu hình máy chủ.' : 'Đã xoá key — đọc CV quay về bộ quy tắc.']);
    }

    /** Gọi danh sách model (không tốn token) để biết key còn dùng được. */
    private function verify(string $key): void
    {
        try {
            $res = Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])->acceptJson()->timeout(15)
                ->get(rtrim((string) (config('services.anthropic.base_url') ?: 'https://api.anthropic.com'), '/').'/v1/models', ['limit' => 1]);
        } catch (\Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['api_key' => 'Không kết nối được Anthropic để kiểm tra key — thử lại sau.']);
        }
        if (in_array($res->status(), [401, 403], true)) {
            throw ValidationException::withMessages(['api_key' => 'Anthropic từ chối key này (sai hoặc đã bị thu hồi).']);
        }
        if (! $res->successful()) {
            throw ValidationException::withMessages(['api_key' => 'Anthropic báo lỗi '.$res->status().' khi kiểm tra key — thử lại sau.']);
        }
    }

    private function present(): array
    {
        $s = AiSettings::status();
        $s['updated_by_name'] = $s['updated_by'] ? User::whereKey($s['updated_by'])->value('name') : null;
        unset($s['updated_by']);

        return $s;
    }
}
