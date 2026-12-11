<?php

use App\Http\Controllers\Api\CandidateCvParseFileController;
use Illuminate\Support\Facades\Route;

// Đọc CV phía server khi trình duyệt không rút được chữ (pdf.js worker lỗi nosniff trên production).
// File này nạp sau routes/api.php; POST candidates/parse-cv-file không đụng candidates/{candidate}
// (route {candidate} hiện chỉ là GET hoặc POST 3 segment: notes/cv/pool) — có test giữ thứ tự này.
Route::post('candidates/parse-cv-file', CandidateCvParseFileController::class)->middleware(['perm:candidates,create', 'throttle:30,1,parse-cv']);
