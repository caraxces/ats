<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\EmailTemplateRequest;
use App\Models\EmailTemplate;
use App\Services\MailTemplates;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Mẫu thư (templateList của app cũ, index.html:1757-1773).
 * RLS cũ: mọi người đăng nhập đọc được; ghi = is_hr() + trigger has_perm('mail', create|edit|delete).
 */
class EmailTemplateController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => EmailTemplate::orderBy('name')->get(['id', 'key', 'name', 'subject', 'body', 'updated_at'])
                ->map(fn ($t) => $t->toArray() + ['system' => $t->isSystem()]),
            'vars' => MailTemplates::VARS,
        ]);
    }

    public function store(EmailTemplateRequest $request): JsonResponse
    {
        $this->hrOnly($request);
        $t = EmailTemplate::create($request->validated());
        Audit::log('email_templates.create', $t, ['key' => $t->key]);

        return response()->json(['data' => $t->fresh()->toArray() + ['system' => $t->isSystem()]], 201);
    }

    public function update(EmailTemplateRequest $request, EmailTemplate $template): JsonResponse
    {
        $this->hrOnly($request);
        $template->update($request->validated());
        Audit::log('email_templates.update', $template, ['key' => $template->key]);

        return response()->json(['data' => $template->fresh()->toArray() + ['system' => $template->isSystem()]]);
    }

    public function destroy(Request $request, EmailTemplate $template): JsonResponse
    {
        $this->hrOnly($request);
        abort_if($template->isSystem(), 422, 'Mẫu "'.$template->name.'" là mẫu hệ thống (chương trình dùng trực tiếp) — chỉ sửa được, không xoá được.');
        $template->delete();
        Audit::log('email_templates.delete', $template, ['key' => $template->key, 'name' => $template->name]);

        return response()->json(null, 204);
    }

    private function hrOnly(Request $request): void
    {
        abort_unless($request->user()->isHr(), 403, 'Chỉ HR / Quản trị sửa được mẫu thư.');
    }
}
