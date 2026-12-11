<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Services\EmployeeAccess;
use App\Services\EmployeePhotos;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Ảnh đại diện nhân sự — tải lên / xem / xoá (HR ghi, ai xem danh bạ thì xem ảnh). */
class EmployeePhotoController extends Controller
{
    public function show(Employee $employee, EmployeePhotos $photos): StreamedResponse|JsonResponse
    {
        $path = $photos->diskPath($employee);
        if (! $path || ! Storage::disk(EmployeePhotos::DISK)->exists($path)) {
            return response()->json(['message' => 'Nhân sự này chưa có ảnh đại diện.'], 404);
        }
        $name = basename($path);

        return Storage::disk(EmployeePhotos::DISK)->response($path, $name, [
            'Content-Type' => EmployeePhotos::contentType($name),
            'Content-Disposition' => 'inline; filename="'.str_replace('"', '', $name).'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    public function store(Request $request, Employee $employee, EmployeePhotos $photos): JsonResponse
    {
        EmployeeAccess::requireHr($request->user());
        $request->validate(
            ['photo' => ['required', 'file', 'max:'.EmployeePhotos::MAX_KB, 'extensions:'.implode(',', EmployeePhotos::EXTENSIONS)]],
            [
                'photo.max' => 'Ảnh tối đa 5 MB.',
                'photo.extensions' => 'Chỉ nhận ảnh dạng .jpg, .jpeg, .png hoặc .webp.',
                'photo.uploaded' => 'Tải ảnh lên không thành công (ảnh quá 5 MB?).',
            ],
            ['photo' => 'ảnh đại diện'],
        );
        $photos->store($employee, $request->file('photo'));
        Audit::log('employees.photo_updated', $employee);

        return response()->json(['data' => $employee->fresh()], 201);
    }

    public function destroy(Request $request, Employee $employee, EmployeePhotos $photos): JsonResponse
    {
        EmployeeAccess::requireHr($request->user());
        $photos->delete($employee);
        Audit::log('employees.photo_removed', $employee);

        return response()->json(['data' => $employee->fresh()]);
    }
}
