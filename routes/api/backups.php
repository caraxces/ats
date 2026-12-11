<?php

/*
| Sao lưu (tab "Sao lưu" trong Phân quyền). Chỉ HR / Quản trị (RLS is_hr() cũ, kiểm trong controller) + quyền nhóm "backups".
*/

use App\Http\Controllers\Api\BackupController;
use Illuminate\Support\Facades\Route;

Route::get('backups', [BackupController::class, 'index'])->middleware('perm:backups,view');
Route::post('backups', [BackupController::class, 'store'])->middleware(['perm:backups,create', 'throttle:6,1,backup-make']);
Route::get('backups/{slot}/download', [BackupController::class, 'download'])->whereNumber('slot')->middleware('perm:backups,view');
