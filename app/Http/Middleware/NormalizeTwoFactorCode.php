<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * App xác thực hiển thị mã dạng "218 198"; người dùng hay gõ/dán cả dấu cách hoặc gạch nối.
 * Chuẩn hoá trước khi Fortify kiểm tra: mã 2FA chỉ giữ chữ số, mã khôi phục bỏ khoảng trắng.
 */
class NormalizeTwoFactorCode
{
    public function handle(Request $request, Closure $next): Response
    {
        if (is_string($code = $request->input('code'))) {
            $request->merge(['code' => preg_replace('/\D+/', '', $code)]);
        }
        if (is_string($recovery = $request->input('recovery_code'))) {
            $request->merge(['recovery_code' => preg_replace('/\s+/', '', $recovery)]);
        }

        return $next($request);
    }
}
