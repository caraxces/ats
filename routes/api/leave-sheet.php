<?php

/*
| Đồng bộ Nghỉ phép từ Google Form / Sheet — chỉ HR (kiểm thêm trong LeaveSheetController).
| Nạp tự động từ routes/api.php (web + auth + active, tiền tố /api).
*/

use App\Http\Controllers\Api\LeaveSheetController;
use Illuminate\Support\Facades\Route;

Route::get('leave-sheet', [LeaveSheetController::class, 'show'])->middleware('perm:leave,view');
Route::put('leave-sheet', [LeaveSheetController::class, 'update'])->middleware('perm:leave,edit');
Route::post('leave-sheet/test', [LeaveSheetController::class, 'test'])->middleware(['perm:leave,edit', 'throttle:20,1,leave-sheet-test']);
Route::post('leave-sheet/sync', [LeaveSheetController::class, 'sync'])->middleware(['perm:leave,edit', 'throttle:6,1,leave-sheet-sync']);
Route::get('leave-sheet/rows', [LeaveSheetController::class, 'rows'])->middleware('perm:leave,view');
Route::post('leave-sheet/rows/{row}/assign', [LeaveSheetController::class, 'assign'])->middleware('perm:leave,edit');
Route::post('leave-sheet/rows/{row}/ignore', [LeaveSheetController::class, 'ignore'])->middleware('perm:leave,edit');
Route::post('leave-sheet/rows/{row}/restore', [LeaveSheetController::class, 'restore'])->middleware('perm:leave,edit');
Route::post('leave-sheet/rows/{row}/writeback', [LeaveSheetController::class, 'writeback'])->middleware(['perm:leave,edit', 'throttle:30,1,leave-sheet-wb']);
Route::post('leave-sheet/balances', [LeaveSheetController::class, 'balances'])->middleware(['perm:leave,edit', 'throttle:20,1,leave-sheet-bal']);
