<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\MappingJob;
use App\Models\MappingScale;
use App\Models\Program;
use App\Models\User;
use App\Services\MappingJobCreator;
use App\Services\MappingJobSuggestionApplier;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MappingJobSuggestionApplierTest extends TestCase
{
    use DatabaseTransactions;

    private Course $course;
    private Program $program;
    private MappingJob $job;
    private int $cloId;
    private array $ploIds = [];
    private array $levelIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->course = Course::factory()->create();
        $this->program = Program::create(['program' => 'Apply suggestions test', 'level' => 'Undergraduate', 'status' => 0]);
        $this->program->courses()->attach($this->course->course_id);
        $this->cloId = $this->course->learningOutcomes()->create(['l_outcome' => 'Evaluate evidence.'])->l_outcome_id;
        foreach (['Evaluate research.', 'Manage forests.', 'Communicate plans.'] as $text) {
            $this->ploIds[] = $this->program->programLearningOutcomes()->create(['pl_outcome' => $text])->pl_outcome_id;
        }
        foreach (['USE', 'EVAL'] as $position => $label) {
            $level = MappingScale::create([
                'title' => $label, 'abbreviation' => $label, 'description' => 'Demonstrate '.$label, 'colour' => '#000000',
            ]);
            $this->levelIds[] = $level->map_scale_id;
            $this->program->mappingScaleLevels()->attach($level->map_scale_id, ['position' => $position + 1]);
        }
        MappingScale::firstOrCreate(['map_scale_id' => 0], [
            'title' => 'Not Applicable', 'abbreviation' => 'N/A', 'description' => 'No match.', 'colour' => '#ffffff',
        ]);
        $this->job = app(MappingJobCreator::class)->createOrGetActive($this->course, $this->program, User::factory()->create());
        $this->job->update(['status' => 'importing', 'processed_pairs' => 2, 'mapped_pairs' => 1, 'errored_pairs' => 1]);

        // Three imported outcomes: a match with two levels, a no-match, and a saved error.
        foreach ($this->ploIds as $index => $ploId) {
            $this->job->results()->create([
                'clo_id' => $this->cloId, 'plo_id' => $ploId, 'processed' => $index !== 2,
                'mapping_scales' => $index === 0 ? $this->levelIds : [],
                'explanation' => $index === 2 ? null : 'Checked the outcome.',
                'error' => $index === 2 ? 'Invalid model response.' : null,
            ]);
            $pair = ['l_outcome_id' => $this->cloId, 'pl_outcome_id' => $ploId];
            DB::table('outcome_map_ai_suggestions')->insert([...$pair, 'map_scale_id' => $index === 0 ? 0 : $this->levelIds[1]]);
            DB::table('outcome_maps')->insert([...$pair, 'map_scale_id' => $this->levelIds[1]]);
        }
    }

    #[TestWith(['importing'])]
    #[TestWith(['failed'])]
    public function test_it_replaces_only_successful_pairs_and_can_be_applied_again(string $status): void
    {
        $this->job->update(['status' => $status]);
        $manualMappings = DB::table('outcome_maps')->orderBy('pl_outcome_id')->get()->toArray();
        $savedResults = $this->job->results()->orderBy('id')->get()->toArray();
        $savedJob = $this->job->getAttributes();
        $otherClo = Course::factory()->create()->learningOutcomes()->create(['l_outcome' => 'Another course outcome.']);
        $unrelated = ['l_outcome_id' => $otherClo->l_outcome_id, 'pl_outcome_id' => $this->ploIds[0], 'map_scale_id' => 0];
        DB::table('outcome_map_ai_suggestions')->insert($unrelated);

        // Reapplying should keep the same levels, without duplicates or changes to manual mappings.
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->assertSame(2, app(MappingJobSuggestionApplier::class)->saveSuggestions($this->job));
            $this->assertSame($this->levelIds, $this->suggestedLevels($this->ploIds[0]));
            $this->assertSame([0], $this->suggestedLevels($this->ploIds[1]));
            $this->assertSame([$this->levelIds[1]], $this->suggestedLevels($this->ploIds[2]));
        }
        $this->assertDatabaseHas('outcome_map_ai_suggestions', $unrelated);
        $this->assertEquals($manualMappings, DB::table('outcome_maps')->orderBy('pl_outcome_id')->get()->toArray());
        $this->assertSame($savedResults, $this->job->results()->orderBy('id')->get()->toArray());
        $this->assertSame($savedJob, $this->job->fresh()->getAttributes());
        Http::assertNothingSent();
    }

    #[TestWith(['still processing'])]
    #[TestWith(['missing result'])]
    #[TestWith(['incorrect counts'])]
    #[TestWith(['changed CLO'])]
    #[TestWith(['changed PLO'])]
    #[TestWith(['changed level'])]
    #[TestWith(['removed level'])]
    public function test_incomplete_or_stale_results_leave_suggestions_unchanged(string $change): void
    {
        match ($change) {
            'still processing' => $this->job->update(['status' => 'in_progress']),
            'missing result' => $this->job->results()->where('plo_id', $this->ploIds[1])->delete(),
            'incorrect counts' => $this->job->update(['mapped_pairs' => 2]),
            'changed CLO' => $this->course->learningOutcomes()->update(['l_outcome' => 'Changed outcome.']),
            'changed PLO' => $this->program->programLearningOutcomes()->update(['pl_outcome' => 'Changed outcome.']),
            'changed level' => MappingScale::findOrFail($this->levelIds[0])->update(['description' => 'Changed meaning.']),
            'removed level' => $this->program->mappingScaleLevels()->detach($this->levelIds[0]),
        };
        $before = DB::table('outcome_map_ai_suggestions')->orderBy('pl_outcome_id')->get()->toArray();

        try {
            app(MappingJobSuggestionApplier::class)->saveSuggestions($this->job);
            $this->fail('Expected incomplete or stale results to be rejected.');
        } catch (DomainException) {
            $this->assertEquals($before, DB::table('outcome_map_ai_suggestions')->orderBy('pl_outcome_id')->get()->toArray());
        }
    }

    #[TestWith([false, 'Mapping result contains an unknown mapping level.'])]
    #[TestWith([true, 'Mapping result does not belong to this retry.'])]
    public function test_an_invalid_later_pair_rolls_back_earlier_suggestion_changes(bool $isRetry, string $message): void
    {
        if ($isRetry) {
            $source = $this->job->replicate();
            $source->job_id = (string) Str::uuid();
            $source->save();
            $inputs = $this->job->input_snapshot;
            // The second result has valid IDs, but must not replace suggestions outside this retry.
            $inputs['pairs'] = [['clo_id' => $this->cloId, 'plo_id' => $this->ploIds[0]]];
            $this->job->update(['retry_of_job_id' => $source->job_id, 'input_snapshot' => $inputs]);
        } else {
            // N/A exists, but wasn't a level offered to the model. Keep counts valid to reach pair validation.
            $this->job->results()->where('plo_id', $this->ploIds[1])->firstOrFail()->update(['mapping_scales' => [0]]);
            $this->job->update(['mapped_pairs' => 2]);
        }
        $before = DB::table('outcome_map_ai_suggestions')->orderBy('pl_outcome_id')->get()->toArray();

        try {
            app(MappingJobSuggestionApplier::class)->saveSuggestions($this->job);
            $this->fail('Expected the unrequested level to be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame($message, $exception->getMessage());
            $this->assertEquals($before, DB::table('outcome_map_ai_suggestions')->orderBy('pl_outcome_id')->get()->toArray());
        }
    }

    public function test_a_no_match_clears_old_suggestions_when_no_na_level_exists(): void
    {
        MappingScale::where('map_scale_id', 0)->orWhere('abbreviation', 'N/A')->delete();

        $this->assertSame(2, app(MappingJobSuggestionApplier::class)->saveSuggestions($this->job));
        $this->assertSame([], $this->suggestedLevels($this->ploIds[1]));
    }

    public function test_display_changes_and_additional_outcomes_do_not_invalidate_results(): void
    {
        MappingScale::findOrFail($this->levelIds[0])->update(['colour' => '#ffffff']);
        $this->program->mappingScaleLevels()->updateExistingPivot($this->levelIds[0], ['position' => 3]);
        $this->course->learningOutcomes()->create(['l_outcome' => 'A new outcome outside this job.']);

        $this->assertSame(2, app(MappingJobSuggestionApplier::class)->saveSuggestions($this->job));
        $this->assertSame($this->levelIds, $this->suggestedLevels($this->ploIds[0]));
    }

    public function test_a_course_removed_from_the_program_cannot_apply_suggestions(): void
    {
        $this->program->courses()->detach($this->course->course_id);

        $this->expectException(ModelNotFoundException::class);
        app(MappingJobSuggestionApplier::class)->saveSuggestions($this->job);
    }

    private function suggestedLevels(int $ploId): array
    {
        return DB::table('outcome_map_ai_suggestions')->where('l_outcome_id', $this->cloId)
            ->where('pl_outcome_id', $ploId)->orderBy('map_scale_id')->pluck('map_scale_id')->all();
    }
}
