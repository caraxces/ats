<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gom tên phòng ban trùng nghĩa về mã dùng trong danh bạ nhân sự: "Finance & Accounting" → ACC,
 * "Marketing" → MKT (bộ lọc phòng ban và màu sơ đồ tổ chức đang tách thành hai nhóm).
 */
return new class extends Migration
{
    private const MERGE = ['Finance & Accounting' => 'ACC', 'Marketing' => 'MKT'];

    public function up(): void
    {
        foreach (self::MERGE as $from => $to) {
            DB::table('employees')->where('department', $from)->update(['department' => $to]);
        }
    }

    public function down(): void
    {
        // Không tách lại: không còn biết dòng nào từng mang tên cũ.
    }
};
