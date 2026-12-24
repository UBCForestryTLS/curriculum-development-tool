<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mapping_job_results', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('job_id')->constrained('mapping_jobs', 'job_id')->cascadeOnDelete();
            // Keep the original outcome IDs if an outcome is deleted after the job starts.
            $table->unsignedBigInteger('clo_id');
            $table->unsignedBigInteger('plo_id');
            // Match the API: a no-match is processed with no levels; a saved error is not processed.
            $table->boolean('processed');
            $table->json('mapping_scales');
            $table->text('explanation')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            // Reading the same results page again must not create duplicate pair results.
            $table->unique(['job_id', 'clo_id', 'plo_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mapping_job_results');
    }
};
