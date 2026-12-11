<?php

/*
| Thư & Email: offer letter, mẫu thư, soạn / gửi email, lịch sử email.
| Nạp từ routes/api.php (đã có web + auth + active, tiền tố /api, tên api.*).
| Quyền: perm:<module>,<hành động> ở đây; phạm vi HR (RLS is_hr() của app cũ) kiểm trong controller.
*/

use App\Http\Controllers\Api\EmailLogController;
use App\Http\Controllers\Api\EmailTemplateController;
use App\Http\Controllers\Api\MailController;
use App\Http\Controllers\Api\OfferController;
use Illuminate\Support\Facades\Route;

// ---- Offer letter ----
Route::get('offers', [OfferController::class, 'index'])->middleware('perm:offers,view');
Route::get('offers/{offer}', [OfferController::class, 'show'])->middleware('perm:offers,view');
Route::post('offers', [OfferController::class, 'store'])->middleware('perm:offers,create');
Route::patch('offers/{offer}', [OfferController::class, 'update'])->middleware('perm:offers,edit');
Route::delete('offers/{offer}', [OfferController::class, 'destroy'])->middleware('perm:offers,delete');

// ---- Mẫu thư (ai đăng nhập cũng đọc được, như RLS cũ) ----
Route::get('email-templates', [EmailTemplateController::class, 'index']);
Route::post('email-templates', [EmailTemplateController::class, 'store'])->middleware('perm:mail,create');
Route::patch('email-templates/{template}', [EmailTemplateController::class, 'update'])->middleware('perm:mail,edit');
Route::delete('email-templates/{template}', [EmailTemplateController::class, 'destroy'])->middleware('perm:mail,delete');

// ---- Soạn & gửi ----
Route::get('mail/status', [MailController::class, 'status'])->middleware('perm:mail,view|create');
Route::post('mail/draft', [MailController::class, 'draft'])->middleware(['perm:mail,view|create', 'throttle:120,1,mail-draft']);
Route::post('mail/gmail', [MailController::class, 'gmail'])->middleware(['perm:mail,create', 'throttle:30,1,mail-gmail'])->name('mail.gmail');
Route::post('mail/send', [MailController::class, 'send'])->middleware(['perm:mail,create', 'throttle:10,1,mail-send'])->name('mail.send');

// ---- Lịch sử email ----
Route::get('email-log', [EmailLogController::class, 'index'])->middleware('perm:mail,view');
Route::get('email-log/{log}', [EmailLogController::class, 'show'])->middleware('perm:mail,view');
