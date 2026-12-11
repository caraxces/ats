<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\NewHireFormController;
use App\Models\Employee;
use App\Models\NewHireForm;
use App\Support\Audit;
use App\Support\NewHireForms;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Trang làm bài không cần đăng nhập (/bai-kiem-tra): chỉ có câu hỏi, không bao giờ có đáp án hay bài của người khác.
 * Người làm nhập email công ty; email phải có trong danh bạ nhân sự để phiếu gắn đúng hồ sơ.
 */
class PublicNewHireFormController extends Controller
{
    public function catalog(): JsonResponse
    {
        return response()->json(['forms' => NewHireForms::forViewer(false)]);
    }

    public function submit(Request $request): JsonResponse
    {
        $d = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'form_code' => ['required', Rule::in(array_keys(NewHireForms::all()))],
        ], [], ['email' => 'email']);
        $email = mb_strtolower(trim($d['email']));
        $employee = Employee::whereRaw('lower(email) = ?', [$email])->where('status', '!=', 'left')->first();
        if (! $employee) {
            throw ValidationException::withMessages(['email' => 'Email này chưa có trong danh bạ nhân sự — kiểm tra lại hoặc liên hệ HR.']);
        }

        $row = new NewHireForm(['employee_id' => $employee->id, 'form_code' => $d['form_code'], 'status' => 'draft', 'respondent_email' => $email]);
        $request->merge(['submit' => true]);
        NewHireFormController::fill($request, $row, NewHireForms::get($d['form_code']));
        Audit::log('newhire_forms.public_submit', $row, ['employee_id' => $employee->id, 'form_code' => $row->form_code, 'email' => $email]);

        return response()->json(['message' => 'Đã ghi nhận phiếu. Cảm ơn bạn!'], 201);
    }
}
