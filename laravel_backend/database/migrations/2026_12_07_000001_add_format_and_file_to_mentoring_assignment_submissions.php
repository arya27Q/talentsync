<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mentoring_assignment_submissions', function (Blueprint $table) {
            if (! Schema::hasColumn('mentoring_assignment_submissions', 'submission_format')) {
                $table->string('submission_format', 20)->default('link')->after('student_id');
            }
            if (! Schema::hasColumn('mentoring_assignment_submissions', 'file_name')) {
                $table->string('file_name', 255)->nullable()->after('deliverable_url');
            }
        });
    }

    public function down(): void
    {
        Schema::table('mentoring_assignment_submissions', function (Blueprint $table) {
            if (Schema::hasColumn('mentoring_assignment_submissions', 'file_name')) {
                $table->dropColumn('file_name');
            }
            if (Schema::hasColumn('mentoring_assignment_submissions', 'submission_format')) {
                $table->dropColumn('submission_format');
            }
        });
    }
};
