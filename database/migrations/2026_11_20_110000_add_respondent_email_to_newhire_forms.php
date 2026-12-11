<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Email người làm bài nhập ở trang /bai-kiem-tra (không đăng nhập). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('newhire_forms', fn (Blueprint $t) => $t->string('respondent_email')->nullable()->after('filled_by'));
    }

    public function down(): void
    {
        Schema::table('newhire_forms', fn (Blueprint $t) => $t->dropColumn('respondent_email'));
    }
};
