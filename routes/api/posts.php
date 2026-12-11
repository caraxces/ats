<?php

/*
| Chính sách & thông báo nội bộ — nạp từ routes/api.php.
| Đọc: perm:posts,view + lọc theo ngày (trừ HR/Quản trị). Ghi & file: perm + is_hr trong controller.
*/

use App\Http\Controllers\Api\HrPostController;
use Illuminate\Support\Facades\Route;

Route::get('hr-posts', [HrPostController::class, 'index'])->middleware('perm:posts,view');
Route::get('hr-posts/{hrPost}', [HrPostController::class, 'show'])->middleware('perm:posts,view');
Route::post('hr-posts', [HrPostController::class, 'store'])->middleware('perm:posts,create');
Route::patch('hr-posts/{hrPost}', [HrPostController::class, 'update'])->middleware('perm:posts,edit');
Route::delete('hr-posts/{hrPost}', [HrPostController::class, 'destroy'])->middleware('perm:posts,delete');

Route::get('hr-posts/{hrPost}/file', [HrPostController::class, 'file'])->middleware('perm:posts,view');
Route::post('hr-posts/{hrPost}/file', [HrPostController::class, 'storeFile'])->middleware('perm:posts,edit');
Route::delete('hr-posts/{hrPost}/file', [HrPostController::class, 'destroyFile'])->middleware('perm:posts,edit');