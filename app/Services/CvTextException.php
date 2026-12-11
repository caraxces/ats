<?php

namespace App\Services;

/**
 * Lỗi đọc CV. $code là mã chuỗi của hợp đồng:
 * - pdf_password: PDF có mật khẩu
 * - no_text:      không rút được chữ (CV scan/ảnh, quá ít ký tự)
 * - unsupported:  đuôi file ngoài .pdf/.docx/.txt
 * - pdf_invalid:  file hỏng / sai định dạng / TXT không phải văn bản (mọi lỗi "hỏng" dùng chung mã này)
 */
class CvTextException extends \RuntimeException
{
    public function __construct(string $code, string $message)
    {
        parent::__construct($message);
        $this->code = $code; // $code của Exception là protected int — gán chuỗi sau khi gọi parent.
    }
}
