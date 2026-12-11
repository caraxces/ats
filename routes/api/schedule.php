<?php

/*
| Lịch hẹn: phỏng vấn / họp → Google Calendar của người tổ chức → thư mời.
| Nạp từ routes/api.php (đã có web + auth + active, tiền tố /api).
| Quyền theo loại lịch (phỏng vấn: candidates.edit; loại khác: mail.create) và phạm vi xem kiểm trong
| AppointmentRequest / AppointmentController (App\Services\Appointments) — perm: một module không diễn tả được.
*/

use App\Http\Controllers\Api\AppointmentController;
use Illuminate\Support\Facades\Route;

Route::get('appointments', [AppointmentController::class, 'index']);
Route::post('appointments/free-busy', [AppointmentController::class, 'freeBusy'])->middleware('throttle:60,1,appt-freebusy');
Route::post('appointments', [AppointmentController::class, 'store'])->middleware('throttle:30,1,appt-write');

Route::whereUuid('appointment')->group(function () {
    Route::get('appointments/{appointment}', [AppointmentController::class, 'show']);
    Route::get('appointments/{appointment}/ics', [AppointmentController::class, 'ics']);
    Route::patch('appointments/{appointment}', [AppointmentController::class, 'update'])->middleware('throttle:30,1,appt-write');
    Route::post('appointments/{appointment}/cancel', [AppointmentController::class, 'cancel'])->middleware('throttle:30,1,appt-write');
    Route::post('appointments/{appointment}/complete', [AppointmentController::class, 'complete']);
    Route::post('appointments/{appointment}/sync', [AppointmentController::class, 'sync'])->middleware('throttle:20,1,appt-sync');
    Route::post('appointments/{appointment}/mail/draft', [AppointmentController::class, 'mailDraft'])->middleware('throttle:120,1,appt-draft');
    Route::post('appointments/{appointment}/mail/send', [AppointmentController::class, 'mailSend'])->middleware('throttle:10,1,mail-send');
});
