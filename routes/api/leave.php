<?php

/*
| Nghỉ phép (tab "leave"). Nạp từ routes/api.php — đã có web + auth + active, tiền tố /api.
| Quyền module ở middleware perm:leave,*; phạm vi bản ghi (của mình / cấp dưới trực tiếp / HR) ở controller.
*/

use App\Http\Controllers\Api\LeaveBalanceController;
use App\Http\Controllers\Api\LeaveController;
use App\Http\Controllers\Api\LeaveSummaryController;
use App\Http\Controllers\Api\LeaveTypeController;
use Illuminate\Support\Facades\Route;

Route::get('leave-requests', [LeaveController::class, 'index'])->middleware('perm:leave,view');
Route::post('leave-requests', [LeaveController::class, 'store'])->middleware('perm:leave,create');
Route::patch('leave-requests/{leaveRequest}', [LeaveController::class, 'update'])->middleware('perm:leave,edit');
Route::post('leave-requests/{leaveRequest}/decide', [LeaveController::class, 'decide'])->middleware('perm:leave,approve');
Route::delete('leave-requests/{leaveRequest}', [LeaveController::class, 'destroy'])->middleware('perm:leave,delete');

Route::get('leave-balances', [LeaveBalanceController::class, 'index'])->middleware('perm:leave,view');
Route::put('leave-balances', [LeaveBalanceController::class, 'update'])->middleware('perm:leave,edit');

Route::get('leave-summary', [LeaveSummaryController::class, 'index'])->middleware('perm:leave,view');
Route::post('leave-summary/refresh', [LeaveSummaryController::class, 'refresh'])->middleware(['perm:leave,edit', 'throttle:12,1,leave-summary-refresh']);
Route::get('leave-summary/export', [LeaveSummaryController::class, 'export'])->middleware('perm:leave,view');

// Danh mục loại nghỉ: ai cũng đọc được (app cũ: leave_types_read = true).
Route::get('leave-types', [LeaveTypeController::class, 'index']);
Route::post('leave-types', [LeaveTypeController::class, 'store'])->middleware('perm:leave,create');
Route::patch('leave-types/{leaveType}', [LeaveTypeController::class, 'update'])->middleware('perm:leave,edit');
Route::delete('leave-types/{leaveType}', [LeaveTypeController::class, 'destroy'])->middleware('perm:leave,delete');
