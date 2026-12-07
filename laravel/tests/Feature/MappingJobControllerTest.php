<?php

namespace Tests\Feature;

use App\Jobs\ProcessMappingJob;
use App\Models\Course;
use App\Models\MappingJob;
use App\Models\MappingScale;
use App\Models\Program;
use App\Models\Role;
use App\Models\User;
use App\Services\MappingJobCreator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class MappingJobControllerTest extends TestCase
{
    use DatabaseTransactions;

    private Course $course;
    private Program $program;
    private User $user;
    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        // Use the real database queue without running a worker. Any HTTP requests stay fake.
        Http::fake();
        $this->user = User::factory()->create();
        $this->course = Course::factory()->create();
        $this->program = Program::create(['program' => 'Mapping endpoint test', 'level' => 'Undergraduate', 'status' => 0]);
        $this->program->courses()->attach($this->course->course_id);
        $this->course->learningOutcomes()->create(['l_outcome' => 'Apply ecological principles.']);
        foreach (['Restore ecosystems.', 'Evaluate evidence.', 'Communicate findings.'] as $text) {
            $this->program->programLearningOutcomes()->create(['pl_outcome' => $text]);
        }
        $scale = MappingScale::create([
            'title' => 'Apply', 'abbreviation' => 'USE', 'description' => 'Apply principles.', 'colour' => '#000000',
        ]);
        $this->program->mappingScaleLevels()->attach($scale->map_scale_id, ['position' => 1]);
        $this->url = route('mapping-jobs.store', ['course' => $this->course->course_id, 'program' => $this->program->program_id]);
    }

    #[TestWith(['/api/microservices/lo-mapping/ai-suggestions/store'])]
    #[TestWith(['/courseWizard/1/1/aiSuggestion'])]
    #[TestWith(['/courseWizard/1/1/generate-ai-suggestions'])]
    #[TestWith(['/courseWizard/1/1/check-ai-results'])]
    #[TestWith(['/courseWizard/1/1/check-in-flight'])]
    public function test_legacy_mapping_routes_are_unavailable(string $path): void
    {
        // These old routes bypass the new job flow, so they should stay unavailable even after login.
        $this->postJson($path)->assertNotFound();
        $this->actingAs($this->user)->postJson($path)->assertNotFound();
        Http::assertNothingSent();
    }

    #[TestWith([1, null])]
    #[TestWith([2, null])]
    #[TestWith([null, 'administrator'])]
    #[TestWith([null, 'program director'])]
    #[TestWith([null, 'department head'])]
    public function test_edit_access_starts_a_job_and_repeated_submissions_do_not_queue_it_twice(?int $permission, ?string $roleName): void
    {
        if ($roleName !== null) {
            $role = Role::where('role', $roleName)->firstOrFail();
            $this->user->roles()->attach($role->id);
            $this->user->coursesWithElevatedRoleAccess()->attach($this->course->course_id, ['role_id' => $role->id]);
        } else {
            $this->user->courses()->attach($this->course->course_id, ['permission' => $permission]);
        }

        $response = $this->actingAs($this->user)->postJson($this->url)
            ->assertStatus(202)->assertJsonPath('status', 'pending')->assertJsonPath('total_pairs', 3);
        $jobId = $response->json('job_id');
        // Another click should return this job without adding another queue entry.
        $this->postJson($this->url)->assertStatus(202)->assertJsonPath('job_id', $jobId);
        $this->assertDatabaseCount('mapping_jobs', 1);
        $this->assertDatabaseHas('mapping_jobs', [
            'job_id' => $jobId, 'course_id' => $this->course->course_id,
            'program_id' => $this->program->program_id, 'requested_by' => $this->user->id,
        ]);
        $payload = json_decode(DB::table('jobs')->where('queue', 'mapping')->sole()->payload, true);
        $worker = unserialize($payload['data']['command']);
        $this->assertInstanceOf(ProcessMappingJob::class, $worker);
        $this->assertSame($jobId, $worker->jobId);
        $this->getJson($this->url.'/'.$jobId)->assertOk()->assertJsonPath('job_id', $jobId);
        Http::assertNothingSent();
    }

    public function test_viewers_can_read_local_progress_but_cannot_start_mapping(): void
    {
        $job = app(MappingJobCreator::class)->createOrGetActive($this->course, $this->program, $this->user);
        $job->update(['status' => 'importing', 'processed_pairs' => 2, 'mapped_pairs' => 1, 'errored_pairs' => 1]);
        $this->user->courses()->attach($this->course->course_id, ['permission' => 3]);

        $this->actingAs($this->user)->postJson($this->url)->assertForbidden();
        $this->postJson($this->url.'/'.$job->job_id.'/retry')->assertForbidden();
        // Return saved counts and status, without exposing the input snapshot or requester.
        $this->getJson($this->url.'/'.$job->job_id)->assertOk()->assertExactJson([
            'job_id' => $job->job_id, 'course_id' => $this->course->course_id,
            'program_id' => $this->program->program_id, 'status' => 'importing',
            'total_clos' => 1, 'total_plos' => 3, 'total_pairs' => 3,
            'processed_pairs' => 2, 'mapped_pairs' => 1, 'errored_pairs' => 1,
            'can_retry' => false,
        ]);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
    }

    #[TestWith(['guest', 401])]
    #[TestWith(['unverified', 403])]
    #[TestWith(['no course access', 403])]
    public function test_all_routes_require_verified_course_access(string $access, int $status): void
    {
        $job = app(MappingJobCreator::class)->createOrGetActive($this->course, $this->program, $this->user);
        if ($access === 'unverified') {
            $this->user->forceFill(['email_verified_at' => null])->save();
            $this->user->courses()->attach($this->course->course_id, ['permission' => 1]);
        }
        if ($access !== 'guest') {
            $this->actingAs($this->user);
        }

        $this->postJson($this->url)->assertStatus($status);
        $this->getJson($this->url.'/'.$job->job_id)->assertStatus($status);
        $this->postJson($this->url.'/'.$job->job_id.'/retry')->assertStatus($status);
        $this->assertDatabaseCount('jobs', 0);
    }


    #[TestWith(['course'])]
    #[TestWith(['program'])]
    public function test_progress_and_retry_reject_a_job_from_another_course_or_program(string $differentScope): void
    {
        $job = app(MappingJobCreator::class)->createOrGetActive($this->course, $this->program, $this->user);
        $course = $this->course;
        $program = $this->program;
        if ($differentScope === 'course') {
            $course = Course::factory()->create();
        } else {
            $program = Program::create(['program' => 'Other program', 'level' => 'Undergraduate', 'status' => 0]);
        }
        // This is a valid, accessible course/program link, but the job belongs to another one.
        $program->courses()->attach($course->course_id);
        $this->user->courses()->attach($course->course_id, ['permission' => 1]);

        $this->actingAs($this->user)->getJson(route('mapping-jobs.show', [
            'course' => $course->course_id, 'program' => $program->program_id, 'jobId' => $job->job_id,
        ]))->assertNotFound();
        $this->postJson(route('mapping-jobs.retry', [
            'course' => $course->course_id, 'program' => $program->program_id, 'jobId' => $job->job_id,
        ]))->assertNotFound();
    }

    public function test_all_routes_require_the_course_program_link(): void
    {
        $job = app(MappingJobCreator::class)->createOrGetActive($this->course, $this->program, $this->user);
        $this->program->courses()->detach($this->course->course_id);
        $this->user->courses()->attach($this->course->course_id, ['permission' => 1]);

        $this->actingAs($this->user)->postJson($this->url)->assertNotFound();
        $this->getJson($this->url.'/'.$job->job_id)->assertNotFound();
        $this->postJson($this->url.'/'.$job->job_id.'/retry')->assertNotFound();
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_invalid_inputs_return_validation_errors_without_creating_or_queueing_a_job(): void
    {
        $this->user->courses()->attach($this->course->course_id, ['permission' => 1]);
        $this->course->learningOutcomes()->delete();

        $this->actingAs($this->user)->postJson($this->url)
            ->assertUnprocessable()->assertJsonValidationErrors('course_learning_outcomes');
        $this->assertDatabaseCount('mapping_jobs', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_a_queue_failure_rolls_back_the_job_and_queue_entry(bool $isRetry): void
    {
        $this->withoutExceptionHandling();
        $this->user->courses()->attach($this->course->course_id, ['permission' => 1]);
        $url = $this->url;
        if ($isRetry) {
            $source = $this->createFinishedJob();
            $url .= '/'.$source->job_id.'/retry';
        }
        // Fail after the queue row is inserted, so we check that both database writes roll back.
        Event::listen(JobQueued::class, function () {
            throw new RuntimeException('Simulated queue failure.');
        });

        try {
            $this->actingAs($this->user)->postJson($url);
            $this->fail('Expected queueing to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated queue failure.', $exception->getMessage());
        }
        $this->assertDatabaseCount('mapping_jobs', $isRetry ? 1 : 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    #[TestWith(['editor'])]
    #[TestWith(['administrator'])]
    public function test_retry_keeps_exact_failed_pairs_and_queues_only_once(string $access): void
    {
        if ($access === 'editor') {
            $this->user->courses()->attach($this->course->course_id, ['permission' => 2]);
        } else {
            $role = Role::where('role', $access)->firstOrFail();
            $this->user->roles()->attach($role->id);
            $this->user->coursesWithElevatedRoleAccess()->attach($this->course->course_id, ['role_id' => $role->id]);
        }
        $source = $this->createFinishedJob();
        $original = $source->getAttributes();
        $originalResults = $source->results()->orderBy('id')->get()->toArray();
        $inputs = $source->input_snapshot;
        // Retrying must use the saved inputs, even if the course has since been edited.
        $this->course->learningOutcomes()->update(['l_outcome' => 'Edited after the original job.']);
        $url = $this->url.'/'.$source->job_id.'/retry';

        $response = $this->actingAs($this->user)->postJson($url)->assertStatus(202)
            ->assertJsonPath('status', 'pending')->assertJsonPath('total_pairs', 2);
        $retry = MappingJob::findOrFail($response->json('job_id'));
        // These two failures use different CLOs and PLOs. We must not retry all four combinations.
        $inputs['job_id'] = $retry->job_id;
        $inputs['program_learning_outcomes'] = array_slice($inputs['program_learning_outcomes'], 0, 2);
        $inputs['pairs'] = [
            ['clo_id' => $inputs['course_learning_outcomes'][0]['l_outcome_id'], 'plo_id' => $inputs['program_learning_outcomes'][0]['pl_outcome_id']],
            ['clo_id' => $inputs['course_learning_outcomes'][1]['l_outcome_id'], 'plo_id' => $inputs['program_learning_outcomes'][1]['pl_outcome_id']],
        ];
        $this->assertSame($inputs, $retry->input_snapshot);
        $this->assertSame($source->job_id, $retry->retry_of_job_id);
        $this->postJson($url)->assertStatus(202)->assertJsonPath('job_id', $retry->job_id);
        $this->assertDatabaseCount('mapping_jobs', 2);
        $payload = json_decode(DB::table('jobs')->where('queue', 'mapping')->sole()->payload, true);
        $this->assertSame($retry->job_id, unserialize($payload['data']['command'])->jobId);
        $this->assertSame($original, $source->fresh()->getAttributes());
        $this->assertSame($originalResults, $source->results()->orderBy('id')->get()->toArray());
        Http::assertNothingSent();
    }

    #[TestWith(['unfinished'])]
    #[TestWith(['missing results'])]
    #[TestWith(['no failed pairs'])]
    #[TestWith(['another active job'])]
    public function test_retry_rejects_ineligible_jobs_without_queueing(string $case): void
    {
        $this->user->courses()->attach($this->course->course_id, ['permission' => 1]);
        $source = $this->createFinishedJob();
        match ($case) {
            'unfinished' => $source->update(['status' => 'in_progress']),
            'missing results' => $source->results()->firstOrFail()->delete(),
            'no failed pairs' => [
                $source->results()->update(['processed' => true, 'error' => null, 'explanation' => 'Checked.']),
                $source->update(['status' => 'completed', 'processed_pairs' => 6, 'errored_pairs' => 0]),
            ],
            'another active job' => app(MappingJobCreator::class)->createOrGetActive($this->course, $this->program, $this->user),
        };
        $jobCount = MappingJob::count();

        $this->actingAs($this->user)->postJson($this->url.'/'.$source->job_id.'/retry')
            ->assertUnprocessable()->assertJsonValidationErrors('job');
        $this->assertDatabaseCount('mapping_jobs', $jobCount);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
    }

    private function createFinishedJob(): MappingJob
    {
        $this->course->learningOutcomes()->create(['l_outcome' => 'Evaluate restoration plans.']);
        $job = app(MappingJobCreator::class)->createOrGetActive($this->course, $this->program, $this->user);
        $inputs = $job->input_snapshot;
        foreach ($inputs['course_learning_outcomes'] as $cloIndex => $clo) {
            foreach ($inputs['program_learning_outcomes'] as $ploIndex => $plo) {
                $failed = $cloIndex === $ploIndex;
                $job->results()->create([
                    'clo_id' => $clo['l_outcome_id'], 'plo_id' => $plo['pl_outcome_id'], 'processed' => !$failed,
                    'mapping_scales' => $failed ? [] : [$inputs['mapping_scales'][0]['map_scale_id']],
                    'explanation' => $failed ? null : 'Both outcomes apply principles.',
                    'error' => $failed ? 'Invalid model response.' : null,
                ]);
            }
        }
        $job->update(['status' => 'failed', 'processed_pairs' => 4, 'mapped_pairs' => 4, 'errored_pairs' => 2]);

        return $job;
    }
}
