<?php

/*
| Nhân sự mới: onboarding + thử việc. Nạp từ routes/api.php (đã có web + auth + active, tiền tố /api).
| Quyền ma trận ở middleware perm:module,action; vai trò HR & phạm vi (RLS của app cũ) kiểm trong controller.
*/

use App\Http\Controllers\Api\NewHireController;
use App\Http\Controllers\Api\NewHireFormController;
use App\Http\Controllers\Api\OnboardingController;
use App\Http\Controllers\Api\OnboardingTemplateController;
use App\Http\Controllers\Api\ProbationReviewController;
use Illuminate\Support\Facades\Route;

// Tổng hợp cho tab (mọi vai trò; phần không có quyền xem trả rỗng).
Route::get('newhire', [NewHireController::class, 'index']);

// Mẫu checklist: ai cũng xem được (như app cũ); ghi cần HR + quyền onboarding.
Route::get('onboarding-templates', [OnboardingTemplateController::class, 'index']);
Route::post('onboarding-templates', [OnboardingTemplateController::class, 'store'])->middleware('perm:onboarding,create');
Route::patch('onboarding-templates/{template}', [OnboardingTemplateController::class, 'update'])->middleware('perm:onboarding,edit');
Route::delete('onboarding-templates/{template}', [OnboardingTemplateController::class, 'destroy'])->middleware('perm:onboarding,delete');

// Checklist của từng nhân sự.
Route::get('employees/{employee}/onboarding', [OnboardingController::class, 'index'])->middleware('perm:onboarding,view');
Route::post('employees/{employee}/onboarding/apply', [OnboardingController::class, 'apply'])->middleware('perm:onboarding,create');
Route::post('employees/{employee}/onboarding', [OnboardingController::class, 'store'])->middleware('perm:onboarding,create');
Route::delete('employees/{employee}/onboarding', [OnboardingController::class, 'clear'])->middleware('perm:onboarding,delete');
Route::patch('onboarding-items/{item}', [OnboardingController::class, 'update'])->middleware('perm:onboarding,edit');
Route::delete('onboarding-items/{item}', [OnboardingController::class, 'destroy'])->middleware('perm:onboarding,delete');

// Đánh giá thử việc.
Route::get('probation-reviews', [ProbationReviewController::class, 'index'])->middleware('perm:probation,view');
Route::post('probation-reviews', [ProbationReviewController::class, 'store'])->middleware('perm:probation,create');
Route::patch('probation-reviews/{review}', [ProbationReviewController::class, 'update'])->middleware('perm:probation,edit');
Route::delete('probation-reviews/{review}', [ProbationReviewController::class, 'destroy'])->middleware('perm:probation,delete');
Route::post('employees/{employee}/probation/confirm', [ProbationReviewController::class, 'confirm'])->middleware('perm:probation,approve');

// Bài kiểm tra & biểu mẫu onboarding (HRD-09-F.01…F.04). Phạm vi & ai làm / ai chấm kiểm trong controller.
Route::get('newhire-forms', [NewHireFormController::class, 'recent'])->middleware('perm:onboarding,view');
Route::get('employees/{employee}/forms', [NewHireFormController::class, 'index'])->middleware('perm:onboarding,view');
Route::post('employees/{employee}/forms', [NewHireFormController::class, 'store'])->middleware('perm:onboarding,view');
Route::patch('newhire-forms/{form}', [NewHireFormController::class, 'update'])->middleware('perm:onboarding,view');
Route::post('newhire-forms/{form}/ai-review', [NewHireFormController::class, 'aiReview'])->middleware(['perm:onboarding,view', 'throttle:20,1']);
Route::delete('newhire-forms/{form}', [NewHireFormController::class, 'destroy'])->middleware('perm:onboarding,delete');
