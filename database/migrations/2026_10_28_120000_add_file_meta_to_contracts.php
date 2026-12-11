<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tên gốc + thời điểm tải file hợp đồng (file_path đã có từ bảng gốc). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->string('file_name')->nullable()->after('file_path');
            $table->timestamp('file_uploaded_at')->nullable()->after('file_name');
        });
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn(['file_name', 'file_uploaded_at']);
        });
    }
};
