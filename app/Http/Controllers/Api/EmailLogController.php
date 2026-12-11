<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmailLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Lịch sử email (300 thư mới nhất như loadAll cũ). RLS cũ: đọc = is_hr() AND has_perm('mail','view').
 */
class EmailLogController extends Controller
{
    public const LIMIT = 300;

    public function index(Request $request): JsonResponse
    {
        if (! $request->user()->isHr()) {
            return response()->json(['data' => [], 'restricted' => true]);
        }
        $f = $request->validate([
            'offer_id' => ['nullable', 'uuid'], 'candidate_id' => ['nullable', 'uuid'], 'employee_id' => ['nullable', 'uuid'],
            'channel' => ['nullable', Rule::in(EmailLog::CHANNELS)], 'status' => ['nullable', Rule::in(array_keys(EmailLog::STATUSES))],
        ]);
        $rows = EmailLog::query()
            ->with('author:id,name')
            ->when($f['offer_id'] ?? null, fn ($q, $v) => $q->where('offer_id', $v))
            ->when($f['candidate_id'] ?? null, fn ($q, $v) => $q->where('candidate_id', $v))
            ->when($f['employee_id'] ?? null, fn ($q, $v) => $q->where('employee_id', $v))
            ->when($f['channel'] ?? null, fn ($q, $v) => $q->where('channel', $v))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->orderByDesc('created_at')->limit(self::LIMIT)
            ->get(['id', 'candidate_id', 'employee_id', 'offer_id', 'template_key', 'to_email', 'cc_email', 'subject',
                'channel', 'status', 'error', 'created_by', 'created_at']);

        return response()->json(['data' => $rows]);
    }

    public function show(Request $request, EmailLog $log): JsonResponse
    {
        abort_unless($request->user()->isHr(), 403, 'Chỉ HR / Quản trị xem được lịch sử email.');

        return response()->json(['data' => $log->load('author:id,name')]);
    }
}
