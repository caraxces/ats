<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Hợp đồng phải giữ lại hết: "Xoá" chỉ cất vào lưu trữ (deleted_at), bản ghi và file vẫn còn. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', fn (Blueprint $t) => $t->softDeletes());
    }

    public function down(): void
    {
        Schema::table('contracts', fn (Blueprint $t) => $t->dropSoftDeletes());
    }
};
