<?php

// Save completed mapping results as AI suggestions. Accepting them as manual mappings is a separate step.

namespace App\Services;

use App\Models\CourseProgram;
use App\Models\MappingJob;
use App\Models\MappingScale;
use DomainException;
use Illuminate\Support\Facades\DB;

class MappingJobSuggestionApplier
{
    /** Save fully imported outcomes as AI suggestions and return the number of successful pairs saved. */
    public function saveSuggestions(MappingJob $job): int
    {
        return DB::transaction(function () use ($job) {
            // Use the same course/program lock as job creation. The course must still belong to this program.
            CourseProgram::where('course_id', $job->course_id)
                ->where('program_id', $job->program_id)
                ->orderBy('id')->lockForUpdate()->firstOrFail();
            $job = MappingJob::whereKey($job->job_id)->lockForUpdate()->firstOrFail();
            $results = $job->results()->get(['clo_id', 'plo_id', 'processed', 'mapping_scales', 'error']);
            $successfulResults = $results->where('processed', true)->whereNull('error');

            // A failed job can still have successful pairs. Check the counts rather than rejecting all
            // failed jobs, but don't apply a job that stopped before its results were fully imported.
            if (!in_array($job->status, ['importing', 'completed', 'failed'], true)
                || $job->processed_pairs + $job->errored_pairs !== $job->total_pairs
                || $results->count() !== $job->total_pairs
                || $successfulResults->count() !== $job->processed_pairs
                || $successfulResults->filter(fn ($result) => $result->mapping_scales !== [])->count() !== $job->mapped_pairs
                || $results->where('processed', false)->whereNotNull('error')->count() !== $job->errored_pairs) {
                throw new DomainException('Mapping results must be fully imported before applying suggestions.');
            }
            $this->ensureInputsAreCurrent($job);

            $inputs = $job->input_snapshot;
            $cloIds = array_column($inputs['course_learning_outcomes'], 'l_outcome_id');
            $ploIds = array_column($inputs['program_learning_outcomes'], 'pl_outcome_id');
            $levelIds = array_column($inputs['mapping_scales'], 'map_scale_id');
            // Keep the existing no-match behaviour, preferring the shared N/A level with ID 0.
            $notApplicableId = MappingScale::where('map_scale_id', 0)->orWhere('abbreviation', 'N/A')
                ->orderBy('map_scale_id')->sharedLock()->value('map_scale_id');

            foreach ($successfulResults as $result) {
                // Only replace suggestions for pairs and levels from this job's original request.
                if (!in_array($result->clo_id, $cloIds, true)
                    || !in_array($result->plo_id, $ploIds, true)
                    || !is_array($result->mapping_scales) || !array_is_list($result->mapping_scales)) {
                    throw new DomainException('Mapping result does not match the saved inputs.');
                }
                // Only the exact failed pairs may replace suggestions during a retry.
                if ($job->retry_of_job_id !== null && !in_array(
                    ['clo_id' => $result->clo_id, 'plo_id' => $result->plo_id], $inputs['pairs'] ?? [], true,
                )) {
                    throw new DomainException('Mapping result does not belong to this retry.');
                }
                foreach ($result->mapping_scales as $levelId) {
                    if (!in_array($levelId, $levelIds, true)) {
                        throw new DomainException('Mapping result contains an unknown mapping level.');
                    }
                }

                $suggestedLevels = array_unique($result->mapping_scales);
                if ($suggestedLevels === [] && $notApplicableId !== null) {
                    $suggestedLevels = [$notApplicableId];
                }
                $pair = ['l_outcome_id' => $result->clo_id, 'pl_outcome_id' => $result->plo_id];

                // Replace this pair's old AI levels so reruns don't leave conflicting suggestions behind.
                // Saved errors never enter this loop. Manual mappings in outcome_maps are left alone.
                DB::table('outcome_map_ai_suggestions')->where($pair)->delete();
                if ($suggestedLevels !== []) {
                    $now = now();
                    $rows = array_map(fn ($levelId) => [
                        ...$pair, 'map_scale_id' => $levelId, 'created_at' => $now, 'updated_at' => $now,
                    ], $suggestedLevels);
                    DB::table('outcome_map_ai_suggestions')->insert($rows);
                }
                // Without an N/A level, a no-match just clears this pair's previous AI suggestions.
            }

            // The caller will handle job/UI status. Keep explanations and errors in the job result records.
            return $successfulResults->count();
        });
    }

    /** Reject changed inputs before writing suggestions; compare the same fields sent to the model. */
    private function ensureInputsAreCurrent(MappingJob $job): void
    {
        $inputs = $job->input_snapshot;
        $originalClos = array_column($inputs['course_learning_outcomes'], 'l_outcome', 'l_outcome_id');
        $originalPlos = array_column($inputs['program_learning_outcomes'], 'pl_outcome', 'pl_outcome_id');
        $currentClos = $job->course()->firstOrFail()->learningOutcomes()->sharedLock()
            ->pluck('l_outcome', 'l_outcome_id')->all();
        $program = $job->program()->firstOrFail();
        $currentPlos = $program->programLearningOutcomes()->sharedLock()
            ->pluck('pl_outcome', 'pl_outcome_id')->all();
        $levelFields = ['map_scale_id', 'title', 'abbreviation', 'description'];
        $currentLevels = $program->mappingScaleLevels()->sharedLock()->get()
            ->map(fn ($level) => $level->only($levelFields))->keyBy('map_scale_id')->sortKeys()->all();
        $originalLevels = collect($inputs['mapping_scales'])->keyBy('map_scale_id')->sortKeys()->all();

        // Only compare outcomes included in this job, so a failed-pair retry can use a smaller set.
        // Any change to the available levels matters, since the model chose from that whole list.
        // Colour and display order aren't part of a level's meaning and don't invalidate its result.
        if (array_diff_assoc($originalClos, $currentClos) !== []
            || array_diff_assoc($originalPlos, $currentPlos) !== []
            || $originalLevels !== $currentLevels) {
            throw new DomainException('Mapping inputs changed after this job was created. Generate new suggestions.');
        }
    }
}
