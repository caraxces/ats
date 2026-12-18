<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ContractRequest;
use App\Models\Contract;
use App\Services\EmployeeAccess;
use App\Services\HrDocFiles;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Hợp đồng lao động — chuyển từ contractsSectionHTML/openContract của app cũ (index.html:964-1005).
 * Đọc: HR (có contracts.view) thấy toàn bộ; ai cũng thấy hợp đồng của chính mình (contracts_self_read).
 * Ghi: chỉ HR (contracts_rw = is_hr) và đúng quyền contracts.create|edit|delete (trigger perm_contracts).
 */
class ContractController extends Controller
{
    private const HR_ONLY = 'Chỉ HR/Quản trị được thêm, sửa, xoá hợp đồng.';

    /** Hết hạn gần nhất lên trước, "không xác định" cuối — như app cũ. */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['employee_id' => ['nullable', 'uuid']]);
        $rows = Contract::visibleTo($request->user())
            ->with('employee:id,full_name,employee_code,title,department')
            ->when($request->query('employee_id'), fn ($q, $id) => $q->where('employee_id', $id))
            ->orderByEnd()->get();

        return response()->json(['data' => $rows]);
    }

    public function show(Request $request, string $contract): JsonResponse
    {
        $c = Contract::visibleTo($request->user())->with('employee:id,full_name,employee_code,title,department')->findOrFail($contract);

        return response()->json(['data' => $c]);
    }

    public function store(ContractRequest $request): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        // Form "Thêm hợp đồng" của app cũ: Thử việc, Hiệu lực (cũng là mặc định của DB).
        $c = Contract::create($request->validated() + ['type' => 'thu_viec', 'status' => 'active']);
        Audit::log('contracts.create', $c, ['employee_id' => $c->employee_id, 'contract_no' => $c->contract_no]);

        return response()->json(['data' => $c->fresh()->load('employee:id,full_name,employee_code,title,department')], 201);
    }

    public function update(ContractRequest $request, Contract $contract): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $before = $contract->only(['status']);
        $contract->update($request->validated());
        if ($contract->wasChanged()) {
            $meta = ['employee_id' => $contract->employee_id, 'fields' => array_keys($contract->getChanges())];
            if ($contract->wasChanged('status')) {
                $meta['status'] = ['from' => $before['status'], 'to' => $contract->status];
            }
            Audit::log('contracts.update', $contract, $meta);
        }

        return response()->json(['data' => $contract->fresh()->load('employee:id,full_name,employee_code,title,department')]);
    }

    public function destroy(Request $request, Contract $contract): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        // Xoá mềm: bản ghi và file vẫn giữ trong lưu trữ (hợp đồng phải giữ lại hết).
        $contract->delete();
        Audit::log('contracts.delete', $contract, [
            'employee_id' => $contract->employee_id, 'contract_no' => $contract->contract_no,
            'type' => $contract->type, 'status' => $contract->status,
        ]);

        return response()->json(null, 204);
    }

    /** Đưa hợp đồng đã lưu trữ về lại danh sách. */
    public function restore(Request $request, string $contract): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $c = Contract::onlyTrashed()->visibleTo($request->user())->findOrFail($contract);
        $c->restore();
        Audit::log('contracts.restore', $c, ['employee_id' => $c->employee_id, 'contract_no' => $c->contract_no]);

        return response()->json(['data' => $c->fresh()->load('employee:id,full_name,employee_code,title,department')]);
    }

    /** Phát file hợp đồng — cùng phạm vi đọc với show; pdf/ảnh inline, docx attachment. */
    public function file(Request $request, string $contract, HrDocFiles $files): StreamedResponse|JsonResponse
    {
        $c = Contract::withTrashed()->visibleTo($request->user())->findOrFail($contract);
        $path = $files->diskPathContract($c);
        if (! $path || ! Storage::disk(HrDocFiles::DISK)->exists($path)) {
            return response()->json(['message' => 'Không tìm thấy file hợp đồng trong kho.'], 404);
        }
        $name = $c->file_name ?: basename($path);
        $inline = HrDocFiles::contractInline($name);
        $headers = [
            'Content-Type' => HrDocFiles::contractContentType($name),
            'Content-Disposition' => HrDocFiles::contentDisposition($name, $inline),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];

        return Storage::disk(HrDocFiles::DISK)->response($path, $name, $headers);
    }

    public function storeFile(Request $request, string $contract, HrDocFiles $files): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $c = Contract::visibleTo($request->user())->with('employee')->findOrFail($contract);
        $request->validate(
            ['file' => ['required', 'file', 'max:'.HrDocFiles::MAX_KB, 'extensions:'.implode(',', HrDocFiles::CONTRACT_EXTENSIONS)]],
            ['file.max' => 'File quá 15MB.', 'file.uploaded' => 'Tải file lên không thành công (file quá 15MB?).',
                'file.extensions' => 'Chỉ nhận file .pdf, .docx, .jpg, .jpeg hoặc .png.'],
            ['file' => 'file'],
        );
        $file = $request->file('file');
        $files->assertContractAcceptable($file);
        $oldPath = $c->file_path;
        $newPath = $files->storeContract($c->employee, $file);
        $displayName = mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255) ?: 'file';
        $c->update(['file_path' => $newPath, 'file_name' => $displayName, 'file_uploaded_at' => now()]);
        $files->deleteContractPath($c->employee_id, $oldPath);
        Audit::log('contracts.file_uploaded', $c, ['employee_id' => $c->employee_id, 'file_name' => $displayName]);

        return response()->json(['data' => $c->fresh()->load('employee:id,full_name,employee_code,title,department')]);
    }

    public function destroyFile(Request $request, string $contract, HrDocFiles $files): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $c = Contract::visibleTo($request->user())->findOrFail($contract);
        $oldPath = $c->file_path;
        $c->update(['file_path' => null, 'file_name' => null, 'file_uploaded_at' => null]);
        $files->deleteContractPath($c->employee_id, $oldPath);
        Audit::log('contracts.file_removed', $c, ['employee_id' => $c->employee_id]);

        return response()->json(['data' => $c->fresh()->load('employee:id,full_name,employee_code,title,department')]);
    }
}
