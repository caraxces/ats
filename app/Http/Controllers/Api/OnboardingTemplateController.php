<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\OnboardingTemplateRequest;
use App\Models\OnboardingTemplate;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Mẫu checklist onboarding. App cũ chỉ có màn xem (showTemplates, index.html:954-962); bản mới thêm tạo/sửa/xoá
 * theo đúng quyền của DB cũ: đọc — mọi người (ob_templates_read USING true); ghi — HR (ob_templates_rw)
 * và quyền onboarding.create/edit/delete (trigger perm_onboarding_templates).
 * Sửa mẫu không đụng tới checklist đã áp cho nhân sự (đã sao chép lúc áp).
 */
class OnboardingTemplateController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => OnboardingTemplate::with('items')->orderBy('name')->get()]);
    }

    public function store(OnboardingTemplateRequest $request): JsonResponse
    {
        $this->hrOnly($request);
        $data = $request->validated();
        $tpl = DB::transaction(function () use ($data) {
            $tpl = OnboardingTemplate::create(['name' => $data['name'], 'department' => $data['department'] ?? null]);
            $this->syncItems($tpl, $data['items'] ?? []);

            return $tpl;
        });
        Audit::log('onboarding_templates.create', $tpl, ['name' => $tpl->name, 'items' => $tpl->items()->count()]);

        return response()->json(['data' => $tpl->fresh('items')], 201);
    }

    /** Có gửi "items" thì thay toàn bộ danh sách việc của mẫu theo đúng thứ tự gửi lên. */
    public function update(OnboardingTemplateRequest $request, OnboardingTemplate $template): JsonResponse
    {
        $this->hrOnly($request);
        $data = $request->validated();
        DB::transaction(function () use ($template, $data) {
            $template->update(collect($data)->only(['name', 'department'])->all());
            if (array_key_exists('items', $data)) {
                $template->items()->delete();
                $this->syncItems($template, $data['items']);
            }
        });
        Audit::log('onboarding_templates.update', $template, ['name' => $template->name]);

        return response()->json(['data' => $template->fresh('items')]);
    }

    public function destroy(Request $request, OnboardingTemplate $template): JsonResponse
    {
        $this->hrOnly($request);
        $template->delete(); // việc của mẫu xoá theo (FK cascade)
        Audit::log('onboarding_templates.delete', $template, ['name' => $template->name]);

        return response()->json(null, 204);
    }

    private function syncItems(OnboardingTemplate $tpl, array $items): void
    {
        foreach (array_values($items) as $i => $it) {
            $tpl->items()->create([
                'title' => $it['title'],
                'owner_role' => $it['owner_role'] ?? null,
                'day_offset' => $it['day_offset'] ?? 0,
                'sort_order' => $it['sort_order'] ?? $i + 1,
            ]);
        }
    }

    private function hrOnly(Request $request): void
    {
        abort_unless($request->user()->isHr(), 403, 'Chỉ HR/Quản trị được sửa mẫu checklist onboarding.');
    }
}
