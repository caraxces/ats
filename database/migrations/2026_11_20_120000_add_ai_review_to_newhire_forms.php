<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Gợi ý chấm của Claude cho bài kiểm tra (chỉ người chấm thấy; xoá khi bài làm bị sửa). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('newhire_forms', fn (Blueprint $t) => $t->json('ai_review')->nullable()->after('grader_note'));
    }

    public function down(): void
    {
        Schema::table('newhire_forms', fn (Blueprint $t) => $t->dropColumn('ai_review'));
    }
};
