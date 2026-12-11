<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\HrPostRequest;
use App\Models\HrPost;
use App\Services\EmployeeAccess;
use App\Services\HrDocFiles;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Chính sách & thông báo nội bộ — đọc: mọi user có quyền xem; ghi: chỉ HR/Quản trị. */
class HrPostController extends Controller
{
    private const HR_ONLY = 'Chỉ HR/Quản trị được thêm, sửa, xoá chính sách và thông báo.';

    public function index(Request $request): JsonResponse
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(HrPost::KINDS)]])['kind'];

        $rows = HrPost::query()
            ->ofKind($kind)
            ->visibleTo($request->user())
            ->orderedForList($kind)
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function show(Request $request, string $hrPost): JsonResponse
    {
        $post = HrPost::query()->visibleTo($request->user())->findOrFail($hrPost);

        return response()->json(['data' => $post]);
    }

    public function store(HrPostRequest $request): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $post = HrPost::create($request->validated() + ['created_by' => $request->user()->id]);
        Audit::log('posts.create', $post, ['kind' => $post->kind, 'title' => $post->title]);

        return response()->json(['data' => $post->fresh()], 201);
    }

    public function update(HrPostRequest $request, HrPost $hrPost): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $hrPost->update($request->validated());
        if ($hrPost->wasChanged()) {
            Audit::log('posts.update', $hrPost, ['kind' => $hrPost->kind, 'fields' => array_keys($hrPost->getChanges())]);
        }

        return response()->json(['data' => $hrPost->fresh()]);
    }

    public function destroy(Request $request, HrPost $hrPost, HrDocFiles $files): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $id = $hrPost->id;
        $oldPath = $hrPost->file_path;
        $meta = ['kind' => $hrPost->kind, 'title' => $hrPost->title];
        $hrPost->delete();
        $files->deletePostPath($id, $oldPath);
        Audit::log('posts.delete', $hrPost, $meta);

        return response()->json(null, 204);
    }

    public function file(Request $request, string $hrPost, HrDocFiles $files): StreamedResponse|JsonResponse
    {
        $post = HrPost::query()->visibleTo($request->user())->findOrFail($hrPost);
        $path = $files->diskPathPost($post);
        if (! $path || ! $post->has_file || ! Storage::disk(HrDocFiles::DISK)->exists($path)) {
            return response()->json(['message' => 'Không tìm thấy file đính kèm.'], 404);
        }
        $name = $post->file_name ?: basename($path);
        $inline = HrDocFiles::contractInline($name);
        $headers = [
            'Content-Type' => HrDocFiles::contractContentType($name),
            'Content-Disposition' => HrDocFiles::contentDisposition($name, $inline),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];

        return Storage::disk(HrDocFiles::DISK)->response($path, $name, $headers);
    }

    public function storeFile(Request $request, string $hrPost, HrDocFiles $files): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $post = HrPost::query()->findOrFail($hrPost);
        $request->validate(
            ['file' => ['required', 'file', 'max:'.HrDocFiles::MAX_KB, 'extensions:'.implode(',', HrDocFiles::CONTRACT_EXTENSIONS)]],
            ['file.max' => 'File quá 15MB.', 'file.uploaded' => 'Tải file lên không thành công (file quá 15MB?).',
                'file.extensions' => 'Chỉ nhận file .pdf, .docx, .jpg, .jpeg hoặc .png.'],
            ['file' => 'file'],
        );
        $file = $request->file('file');
        $files->assertContractAcceptable($file);
        $oldPath = $post->file_path;
        $newPath = $files->storePost($post->id, $file);
        $displayName = mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255) ?: 'file';
        $post->update(['file_path' => $newPath, 'file_name' => $displayName]);
        $files->deletePostPath($post->id, $oldPath);
        Audit::log('posts.file_uploaded', $post, ['file_name' => $displayName]);

        return response()->json(['data' => $post->fresh()]);
    }

    public function destroyFile(Request $request, string $hrPost, HrDocFiles $files): JsonResponse
    {
        EmployeeAccess::requireHr($request->user(), self::HR_ONLY);
        $post = HrPost::query()->findOrFail($hrPost);
        $oldPath = $post->file_path;
        $post->update(['file_path' => null, 'file_name' => null]);
        $files->deletePostPath($post->id, $oldPath);
        Audit::log('posts.file_deleted', $post);

        return response()->json(['data' => $post->fresh()]);
    }
}