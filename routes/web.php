<?php

use App\Http\Controllers\Api\InviteController;
use App\Http\Controllers\GoogleConnectController;
use App\Http\Controllers\PublicNewHireFormController;
use Illuminate\Support\Facades\Route;

// Nhận lời mời: khách (chưa đăng nhập) đặt mật khẩu lần đầu bằng token trong thư mời.
Route::post('/accept-invite', [InviteController::class, 'accept'])
    ->middleware(['guest', 'throttle:10,1'])
    ->name('invite.accept');

// Kết nối Google của người đang đăng nhập (OAuth): chuyển sang Google rồi nhận kết quả về.
Route::middleware(['auth', 'active'])->group(function () {
    Route::get('/google/connect', [GoogleConnectController::class, 'connect'])->middleware('throttle:20,1')->name('google.connect');
    Route::get('/google/callback', [GoogleConnectController::class, 'callback'])->name('google.callback');
});

// Mọi đường dẫn còn lại (trừ /api, /legacy, /build) trả về giao diện SPA; router phía trình duyệt lo phần còn lại.
// Trang làm bài kiểm tra / biểu mẫu nhân sự mới — không đăng nhập (giao diện ở /bai-kiem-tra).
Route::get('/newhire-forms/catalog', [PublicNewHireFormController::class, 'catalog'])->middleware('throttle:60,1');
Route::post('/newhire-forms/submit', [PublicNewHireFormController::class, 'submit'])->middleware('throttle:10,1');

Route::view('/login', 'app')->name('login');
Route::view('/{path?}', 'app')
    ->where('path', '^(?!api/|api$|user/|legacy/|build/|google/|up$).*')
    ->name('spa');
