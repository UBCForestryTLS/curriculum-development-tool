<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mapping_jobs', function (Blueprint $table) {
            // Normal jobs have no source. A retry keeps a link to the job whose pairs failed.
            $table->foreignUuid('retry_of_job_id')->nullable()
                ->constrained('mapping_jobs', 'job_id')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mapping_jobs', function (Blueprint $table) {
            $table->dropForeign(['retry_of_job_id']);
            $table->dropColumn('retry_of_job_id');
        });
    }
};
