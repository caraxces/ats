<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Bổ sung cột danh bạ HR vào hồ sơ riêng (email cá nhân, hôn nhân, chi nhánh NH, nơi KCB BHXH). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_private', function (Blueprint $table) {
            $table->string('personal_email', 255)->nullable()->after('gender');
            $table->string('marital_status', 32)->nullable()->after('personal_email');
            $table->string('bank_branch')->nullable()->after('bank_name');
            $table->string('health_insurance_place')->nullable()->after('social_insurance_no');
        });
    }

    public function down(): void
    {
        Schema::table('employee_private', function (Blueprint $table) {
            $table->dropColumn(['personal_email', 'marital_status', 'bank_branch', 'health_insurance_place']);
        });
    }
};
