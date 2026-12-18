<?php

/*
| Hồ sơ nhân sự, hợp đồng, hồ sơ riêng & giấy tờ (tab "Hồ sơ nhân sự" và "Sơ đồ tổ chức").
| Nạp từ routes/api.php (đã có web + auth + active, tiền tố /api).
| Ngoài quyền module × hành động (middleware), controller còn đòi vai trò gốc admin|hr cho mọi thao tác ghi
| và cho hồ sơ riêng / giấy tờ — đúng RLS is_hr() của Supabase.
*/

use App\Http\Controllers\Api\ContractController;
use App\Http\Controllers\Api\EmployeeAssetController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\EmployeeDependentController;
use App\Http\Controllers\Api\EmployeePhotoController;
use App\Http\Controllers\Api\EmployeeRecordController;
use Illuminate\Support\Facades\Route;

// ---- Danh bạ nhân sự ----
Route::get('employees', [EmployeeController::class, 'index'])->middleware('perm:employees,view');
Route::get('employees/{employee}', [EmployeeController::class, 'show'])->middleware('perm:employees,view');
Route::post('employees', [EmployeeController::class, 'store'])->middleware('perm:employees,create');
Route::patch('employees/{employee}', [EmployeeController::class, 'update'])->middleware('perm:employees,edit');
Route::delete('employees/{employee}', [EmployeeController::class, 'destroy'])->middleware('perm:employees,delete');

// ---- Ảnh nhân viên ----
Route::get('employees/{employee}/photo', [EmployeePhotoController::class, 'show'])->middleware('perm:employees,view');
Route::post('employees/{employee}/photo', [EmployeePhotoController::class, 'store'])->middleware('perm:employees,edit');
Route::delete('employees/{employee}/photo', [EmployeePhotoController::class, 'destroy'])->middleware('perm:employees,edit');

// ---- Hồ sơ & giấy tờ (chỉ HR) ----
Route::get('employees/{employee}/private', [EmployeeRecordController::class, 'show'])->middleware('perm:employees,view');
Route::put('employees/{employee}/private', [EmployeeRecordController::class, 'updatePrivate'])->middleware('perm:employees,edit');
Route::post('employees/{employee}/documents', [EmployeeRecordController::class, 'storeDocument'])->middleware('perm:employees,create');
Route::post('employees/{employee}/documents/read', [EmployeeRecordController::class, 'readDocument'])->middleware(['perm:employees,create', 'throttle:30,1']);
Route::get('employee-documents/{document}/file', [EmployeeRecordController::class, 'file'])->middleware('perm:employees,view');
Route::delete('employee-documents/{document}', [EmployeeRecordController::class, 'destroyDocument'])->middleware('perm:employees,delete');

// ---- Tài sản bàn giao (chỉ HR) ----
Route::get('employees/{employee}/assets', [EmployeeAssetController::class, 'index'])->middleware('perm:employees,view');
Route::post('employees/{employee}/assets', [EmployeeAssetController::class, 'store'])->middleware('perm:employees,create');
Route::patch('employee-assets/{asset}', [EmployeeAssetController::class, 'update'])->middleware('perm:employees,edit');
Route::delete('employee-assets/{asset}', [EmployeeAssetController::class, 'destroy'])->middleware('perm:employees,delete');

// ---- Hợp đồng lao động (đọc: lọc theo phạm vi trong controller — ai cũng thấy hợp đồng của chính mình) ----
Route::get('contracts', [ContractController::class, 'index']);
Route::get('contracts/{contract}', [ContractController::class, 'show']);
Route::post('contracts', [ContractController::class, 'store'])->middleware('perm:contracts,create');
Route::patch('contracts/{contract}', [ContractController::class, 'update'])->middleware('perm:contracts,edit');
Route::delete('contracts/{contract}', [ContractController::class, 'destroy'])->middleware('perm:contracts,delete');
Route::post('contracts/{contract}/restore', [ContractController::class, 'restore'])->middleware('perm:contracts,delete');

// ---- File hợp đồng ----
Route::get('contracts/{contract}/file', [ContractController::class, 'file']);
Route::post('contracts/{contract}/file', [ContractController::class, 'storeFile'])->middleware('perm:contracts,edit');
Route::delete('contracts/{contract}/file', [ContractController::class, 'destroyFile'])->middleware('perm:contracts,edit');

// ---- Người phụ thuộc thuế TNCN (chỉ HR, trong "Hồ sơ & giấy tờ") ----
Route::get('employees/{employee}/dependents', [EmployeeDependentController::class, 'index'])->middleware('perm:employees,view');
Route::post('employees/{employee}/dependents', [EmployeeDependentController::class, 'store'])->middleware('perm:employees,edit');
Route::patch('employee-dependents/{dependent}', [EmployeeDependentController::class, 'update'])->middleware('perm:employees,edit');
Route::delete('employee-dependents/{dependent}', [EmployeeDependentController::class, 'destroy'])->middleware('perm:employees,edit');
