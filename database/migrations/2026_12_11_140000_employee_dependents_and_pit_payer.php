<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Người phụ thuộc đăng ký giảm trừ thuế TNCN + người trả thuế TNCN (trong "Hồ sơ & giấy tờ", chỉ HR). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_dependents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('full_name');
            $table->string('relationship', 32);
            $table->date('dob')->nullable();
            $table->string('tax_code', 32)->nullable();
            $table->string('id_number', 32)->nullable();
            $table->string('from_month', 7)->nullable(); // YYYY-MM
            $table->string('to_month', 7)->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index('employee_id');
        });
        Schema::table('employee_private', function (Blueprint $table) {
            $table->string('pit_payer', 16)->nullable()->after('dependents'); // company | employee
        });
    }

    public function down(): void
    {
        Schema::table('employee_private', fn (Blueprint $table) => $table->dropColumn('pit_payer'));
        Schema::dropIfExists('employee_dependents');
    }
};
