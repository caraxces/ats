<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\EmployeePrivateRequest;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\EmployeePrivate;
use App\Services\DocReader;
use App\Services\EmployeeAccess;
use App\Services\HrDocFiles;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "Hồ sơ & giấy tờ" (chỉ HR/Quản trị) — chuyển từ openEmployeeDocs của app cũ (index.html:2010-2094).
 * RLS emp_private_hr / emp_docs_hr = is_hr() cho mọi thao tác, kể cả đọc; trigger tg_enforce_perm('employees')
 * kiểm create/edit/delete theo ma trận.
 */
class EmployeeRecordController extends Controller
{
    private const HR_ONLY = 'Hồ sơ cá nhân và giấy tờ nhân sự chỉ HR/Quản trị xem được.';

    /** Hồ sơ riêng + danh sách giấy tờ (nhóm theo loại). Mỗi lần xem đều ghi nhật ký. */
    public function show(Request $request, Employee $employee): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $priv = $employee->privateRecord;
        Audit::log('employees.private_view', $employee, ['full_name' => $employee->full_name]);

        return response()->json([
            'data' => $priv,
            'documents' => $this->documents($employee),
        ]);
    }

    /**
     * Lưu hồ sơ riêng (upsert theo employee_id). App cũ chặn ở giao diện bằng employees.edit; lần lưu đầu là
     * INSERT nên trigger DB còn đòi employees.create — giữ cả hai.
     */
    public function updatePrivate(EmployeePrivateRequest $request, Employee $employee): JsonResponse
    {
        $u = $request->user();
        EmployeeAccess::requireHr($u, self::HR_ONLY);
        $priv = $employee->privateRecord;
        if (! $priv && ! $u->hasPerm('employees', 'create')) {
            return response()->json(['message' => 'Vai trò của bạn không có quyền tạo mới ở nhóm "Hồ sơ nhân sự".', 'code' => 'forbidden'], 403);
        }
        $data = $request->validated();
        $data['dependents'] ??= 0; // cột NOT NULL DEFAULT 0
        $priv ??= new EmployeePrivate(['employee_id' => $employee->id]);
        $priv->fill($data);
        $changed = array_values(array_diff(array_keys($priv->getDirty()), ['employee_id']));
        $created = ! $priv->exists;
        $priv->save();
        // Chỉ ghi tên trường đã đổi, không ghi giá trị (dữ liệu nhạy cảm).
        Audit::log('employees.private_update', $employee, ['fields' => $changed, 'created' => $created]);

        return response()->json(['data' => $priv->fresh()]);
    }

    public function storeDocument(Request $request, Employee $employee, HrDocFiles $files): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.HrDocFiles::MAX_KB],
            'doc_type' => ['required', Rule::in(array_keys(EmployeeDocument::TYPES))],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'year' => [Rule::requiredIf(fn () => $request->input('doc_type') === 'kham_suc_khoe'), 'nullable', 'integer', 'min:1900', 'max:2100'],
        ], ['file.max' => 'File quá 15MB.', 'file.uploaded' => 'Tải file lên không thành công (file quá 15MB?).',
            'year.required' => 'Khám sức khỏe định kỳ cần nhập năm.'],
            ['file' => 'file', 'doc_type' => 'loại giấy tờ', 'expires_on' => 'hạn hiệu lực', 'year' => 'năm']);
        $file = $request->file('file');
        $path = $files->store($employee, $file);
        $doc = EmployeeDocument::create([
            'employee_id' => $employee->id, 'doc_type' => $data['doc_type'], 'file_path' => $path,
            'file_name' => mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255) ?: 'file',
            'expires_on' => $data['expires_on'] ?? null, 'year' => isset($data['year']) ? (int) $data['year'] : null,
            'uploaded_at' => now(), 'uploaded_by' => $request->user()->id,
        ]);
        Audit::log('employees.document_upload', $employee,
            ['document_id' => $doc->id, 'doc_type' => $doc->doc_type, 'year' => $doc->year, 'file' => $doc->file_name]);

        return response()->json(['data' => $doc, 'documents' => $this->documents($employee)], 201);
    }

    /** AI đọc một file: đoán loại giấy tờ và gợi ý thông tin hồ sơ. Không lưu gì, HR duyệt rồi mới tải lên. */
    public function readDocument(Request $request, Employee $employee, DocReader $reader): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $request->validate(['file' => ['required', 'file', 'max:'.HrDocFiles::MAX_KB]],
            ['file.max' => 'File quá 15MB.', 'file.uploaded' => 'Tải file lên không thành công (file quá 15MB?).'], ['file' => 'file']);
        $s = $reader->read($request->file('file'));
        Audit::log('employees.document_ai_read', $employee, ['doc_type' => $s['doc_type'], 'fields' => array_keys($s['fields'])]);

        return response()->json(['data' => $s]);
    }

    /** Chỉ phát file qua API có kiểm quyền, luôn dạng tải về (attachment); xem trong trang bằng blob. */
    public function file(Request $request, EmployeeDocument $document, HrDocFiles $files): StreamedResponse|JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $path = $files->diskPath($document);
        if (! $path || ! Storage::disk(HrDocFiles::DISK)->exists($path)) {
            return response()->json(['message' => 'Không tìm thấy file giấy tờ trong kho.'], 404);
        }
        Audit::log('employees.document_view', $document->employee ?? 'employee',
            ['document_id' => $document->id, 'doc_type' => $document->doc_type, 'file' => $document->file_name]);
        $name = str_replace(['/', '\\', '%'], '_', $document->file_name ?: basename($path));

        return Storage::disk(HrDocFiles::DISK)->download($path, $name, [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Xoá bản ghi rồi xoá luôn file trong kho (app cũ: "nếu không file rác nằm lại mãi"). */
    public function destroyDocument(Request $request, EmployeeDocument $document, HrDocFiles $files): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $employee = $document->employee;
        $document->delete();
        $fileGone = $files->delete($document);
        Audit::log('employees.document_delete', $employee ?? 'employee',
            ['document_id' => $document->id, 'doc_type' => $document->doc_type, 'file' => $document->file_name]);

        return response()->json([
            'message' => $fileGone ? 'Đã xoá' : 'Đã xoá bản ghi nhưng file còn trong kho.',
            'documents' => $employee ? $this->documents($employee) : [],
        ]);
    }

    /** Nhóm theo loại (thứ tự TYPES); trong nhóm: năm mới trước (trống cuối), rồi mới tải lên trước. */
    private function documents(Employee $e)
    {
        $order = array_flip(array_keys(EmployeeDocument::TYPES));

        return EmployeeDocument::where('employee_id', $e->id)->get()->sortBy([
            fn ($a, $b) => ($order[$a->doc_type] ?? PHP_INT_MAX) <=> ($order[$b->doc_type] ?? PHP_INT_MAX),
            fn ($a, $b) => ($b->year ?? -1) <=> ($a->year ?? -1),
            fn ($a, $b) => $b->uploaded_at <=> $a->uploaded_at,
            fn ($a, $b) => strcmp((string) $b->id, (string) $a->id),
        ])->values();
    }
}
