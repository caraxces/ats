<?php

use App\Models\JobOpening;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Danh mục mô tả công việc theo vị trí (tab Vị trí & JD). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jobs', function (Blueprint $table) {
            $table->string('title_en', 255)->nullable()->after('title');
            $table->string('dept_code', 16)->nullable()->after('department');
            $table->string('position_no', 2)->nullable()->after('dept_code');
            $table->string('level_code', 16)->nullable()->after('position_no');
            $table->string('position_code', 64)->nullable()->unique()->after('level_code');
            $table->string('report_to', 255)->nullable()->after('position_code');
            $table->date('started_on')->nullable()->after('report_to');
            $table->date('ended_on')->nullable()->after('started_on');
            $table->string('country', 3)->nullable()->after('ended_on');
            $table->string('position_status', 16)->nullable()->after('country');
            $table->index(['dept_code', 'position_status']);
        });

        if (! app()->runningUnitTests()) {
            JobOpening::seedPositionCatalog();
        }
    }

    public function down(): void
    {
        Schema::table('jobs', function (Blueprint $table) {
            $table->dropIndex(['dept_code', 'position_status']);
            $table->dropUnique(['position_code']);
            $table->dropColumn([
                'title_en', 'dept_code', 'position_no', 'level_code', 'position_code',
                'report_to', 'started_on', 'ended_on', 'country', 'position_status',
            ]);
        });
    }
};