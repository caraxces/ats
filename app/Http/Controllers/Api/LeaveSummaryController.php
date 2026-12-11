<?php

namespace App\Http\Controllers\Api;

use App\Excel\Column;
use App\Excel\Importer;
use App\Excel\Sheets\LeaveSummarySheet;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\EmployeeAccess;
use App\Services\Google\GoogleException;
use App\Services\LeaveSheet\AnnualSummary;
use App\Services\LeaveSheet\Parser;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Bảng tổng hợp phép năm đọc từ tab "Annual Leave <năm>" trên Google Sheet.
 * Người có quyền leave.view chỉ xem được dòng thuộc phạm vi mình (theo AnnualSummary::scopeRows);
 * chỉ HR có quyền leave.edit được tải lại dữ liệu từ Google Sheet.
 */
class LeaveSummaryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $year = $this->year($request);
        $u = $request->user();
        $data = (new AnnualSummary)->get($year, fetch: $u->isHr());

        return response()->json($this->payload($year, $data, $u));
    }

    public function refresh(Request $request): JsonResponse
    {
        $u = $request->user();
        EmployeeAccess::requireHr($u, 'Chỉ HR được tải lại tổng hợp phép năm từ Google Sheet.');
        $year = $this->year($request);

        try {
            $data = (new AnnualSummary)->refresh($year, userId: $u->id);
        } catch (GoogleException|\RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'needs_reconnect' => $e instanceof GoogleException && $e->needsReconnect,
            ], 422);
        }

        $rowCount = count($data['rows'] ?? []);
        Audit::log('leave_summary.refresh', 'leave_summary', [
            'year' => $year,
            'tab' => $data['tab'] ?? AnnualSummary::tabName($year),
            'rows' => $rowCount,
        ], $u->id);

        return response()->json($this->payload($year, $data, $u) + [
            'message' => "Đã tải lại bảng phép năm {$year} ({$rowCount} dòng).",
        ]);
    }

    public function export(Request $request): JsonResponse
    {
        $year = $this->year($request);
        $u = $request->user();
        $sheet = new LeaveSummarySheet($year, $u);
        $importer = new Importer($sheet);
        $rows = $sheet->exportRows()->map(fn ($r) => $importer->exportRow($r))->values();
        Audit::log('leave_summary.export', 'leave_summary', ['year' => $year, 'rows' => $rows->count()], $u->id);

        return response()->json([
            'filename' => "{$sheet->stem()}-".now()->format('Y-m-d').'.xlsx',
            'sheet' => mb_substr($sheet->label(), 0, 28),
            'headers' => array_map(fn (Column $c) => $c->exportHeader(), $sheet->columns()),
            'rows' => $rows,
        ]);
    }

    private function year(Request $request): int
    {
        $v = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ], [], ['year' => 'năm']);

        return (int) ($v['year'] ?? now(Parser::TZ)->year);
    }

    /** @param array<string, mixed> $data */
    private function payload(int $year, array $data, User $u): array
    {
        return [
            'year' => $year,
            'tab' => $data['tab'] ?? AnnualSummary::tabName($year),
            'columns' => $data['columns'] ?? [],
            'numeric' => $data['numeric'] ?? [],
            'rows' => AnnualSummary::scopeRows($data['rows'] ?? [], $u),
            'fetched_at' => $data['fetched_at'] ?? null,
            'error' => $data['error'] ?? null,
            'needs_reconnect' => (bool) ($data['needs_reconnect'] ?? false),
            'can_refresh' => $u->isHr() && $u->hasPerm('leave', 'edit'),
        ];
    }
}
