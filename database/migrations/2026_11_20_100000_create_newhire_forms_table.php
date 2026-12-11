<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Bài làm của nhân sự mới cho các biểu mẫu onboarding (App\Support\NewHireForms): kiểm tra, báo cáo, góp ý. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('newhire_forms', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('form_code', 64);
            $table->json('answers');            // [{a, s?, q?}] theo thứ tự câu của biểu mẫu
            $table->json('grades')->nullable(); // [true|false|null] — người chấm đánh dấu đúng / sai
            $table->decimal('score', 5, 1)->nullable();
            $table->enum('status', ['draft', 'submitted', 'graded'])->default('draft');
            $table->text('grader_note')->nullable();
            $table->uuid('filled_by')->nullable();
            $table->uuid('graded_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('graded_at')->nullable();
            $table->timestamps();
            $table->index(['employee_id', 'form_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('newhire_forms');
    }
};
