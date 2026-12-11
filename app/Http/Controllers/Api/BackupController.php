<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Backup;
use App\Services\Backups;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sao lưu (panel Sao lưu trong Phân quyền, index.html:2184-2224).
 * RLS cũ: bảng backups chỉ is_hr(); trigger has_perm('backups', create|edit|delete). Ở đây: HR + quyền nhóm "backups".
 */
class BackupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->hrOnly($request);
        $rows = Backup::query()->with('taker:id,name')
            ->select(['slot', 'taken_at', 'row_counts', 'taken_by', DB::raw('LENGTH(data) as size_bytes')])
            ->orderByDesc('taken_at')->get()
            ->map(fn (Backup $b) => [
                'slot' => $b->slot,
                'taken_at' => $b->taken_at,
                'row_counts' => $b->row_counts,
                'total_rows' => array_sum(array_map('intval', $b->row_counts ?? [])),
                'size_kb' => round(((int) $b->getAttribute('size_bytes')) / 1024, 1),
                'taken_by' => $b->taker?->name,
            ]);

        return response()->json(['data' => $rows]);
    }

    /** "Sao lưu ngay". */
    public function store(Request $request, Backups $backups): JsonResponse
    {
        $this->hrOnly($request);
        $r = $backups->make($request->user());
        Audit::log('backups.create', 'backup', ['slot' => $r['slot'], 'size_kb' => $r['size_kb']]);

        return response()->json(['data' => $r], 201);
    }

    /** Tải một bản về máy (.json): cả dòng sao lưu như app cũ — slot, taken_at, row_counts, data. */
    public function download(Request $request, int $slot): StreamedResponse
    {
        $this->hrOnly($request);
        $b = Backup::find($slot);
        abort_unless($b, 404, 'Không có bản sao lưu ở ô này.');
        Audit::log('backups.download', 'backup', ['slot' => $b->slot, 'taken_at' => $b->taken_at?->toIso8601String()]);
        $name = 'hdrc-backup-'.$b->taken_at->copy()->setTimezone('Asia/Ho_Chi_Minh')->format('Y-m-d').'.json';
        $head = json_encode([
            'slot' => $b->slot, 'taken_at' => $b->taken_at->toIso8601String(), 'row_counts' => $b->row_counts,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $data = $b->getRawOriginal('data');

        // Ghép chuỗi JSON có sẵn thay vì decode/encode lại cả bản sao lưu (tiết kiệm bộ nhớ).
        return response()->streamDownload(function () use ($head, $data) {
            echo substr($head, 0, -1).',"data":'.$data.'}';
        }, $name, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    private function hrOnly(Request $request): void
    {
        abort_unless($request->user()->isHr(), 403, 'Chỉ HR / Quản trị làm việc với bản sao lưu.');
    }
}
