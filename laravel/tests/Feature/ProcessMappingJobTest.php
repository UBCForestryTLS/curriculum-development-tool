<?php

namespace Tests\Feature;

use App\Jobs\ProcessMappingJob;
use App\Models\Course;
use App\Models\MappingJob;
use App\Models\MappingScale;
use App\Models\Program;
use App\Models\User;
use App\Services\MappingJobCreator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class ProcessMappingJobTest extends TestCase
{
    use DatabaseTransactions;

    private int $cloId;
    private array $ploIds;
    private int $levelId;

    protected function setUp(): void
    {
        parent::setUp();
        // Use the real database queue, but keep locks in memory and block unfaked HTTP calls.
        config(['cache.default' => 'array', 'queue.default' => 'sync', 'services.lo_mapping_api' => [
            'base_url' => 'https://mapping.example.test',
            'key_id' => 'test-id', 'key_secret' => 'test-secret',
            'timeout' => 35, 'connect_timeout' => 5,
        ]]);
        Http::preventStrayRequests();
        // Successful steps should run back to back. Only advance the clock for retries and lock waits.
        $this->freezeTime();
    }

    public function test_dispatch_uses_the_background_queue_after_commit(): void
    {
        $job = $this->createMappingJob();
        DB::transaction(function () use ($job) {
            ProcessMappingJob::dispatch($job->job_id);
            // Another worker must not pick this up before the local transaction finishes.
            $this->assertSame(0, DB::table('jobs')->where('queue', 'mapping')->count());
        });

        $payload = DB::table('jobs')->where('queue', 'mapping')->sole()->payload;
        $this->assertStringContainsString($job->job_id, $payload);
        $this->assertStringNotContainsString('Evaluate evidence.', $payload);
        $this->assertStringNotContainsString('test-secret', $payload);
        Http::assertNothingSent();
    }

    public function test_partial_imports_resume_between_batches_and_finish_with_a_full_read(): void
    {
        $job = $this->createMappingJob();
        // Three pairs let us check two partial reads before the final pass.
        $thirdPlo = $job->program->programLearningOutcomes()->create(['pl_outcome' => 'Assess research methods.']);
        $inputs = $job->input_snapshot;
        $inputs['program_learning_outcomes'][] = $thirdPlo->only(['pl_outcome_id', 'pl_outcome']);
        $job->update(['total_plos' => 3, 'total_pairs' => 3, 'input_snapshot' => $inputs]);
        $mapped = $this->pairResult();
        $noMatch = $this->pairResult(['plo_id' => $this->ploIds[1], 'mapping_scales' => [], 'explanation' => 'No match.']);
        $thirdResult = $this->pairResult(['plo_id' => $thirdPlo->pl_outcome_id]);
        Http::fakeSequence()
            // POST /jobs creates the job, then POST /jobs/{id}/run processes the first batch.
            ->push($this->jobSummary($job, 'pending'))
            ->push($this->jobSummary($job, 'in_progress', processed: 1, mapped: 1))
            // GET /jobs/{id}/results returns the first mapped pair and a cursor.
            ->push($this->jobSummary($job, 'in_progress', processed: 1, mapped: 1)
                + ['results' => [$mapped], 'next_cursor' => 'later-pairs'])

            // GET /jobs/{id} checks progress before POST /jobs/{id}/run starts the second batch.
            ->push($this->jobSummary($job, 'in_progress', processed: 1, mapped: 1))
            ->push($this->jobSummary($job, 'in_progress', processed: 2, mapped: 2))
            // GET /jobs/{id}/results picks up from the cursor. This page has no finished pairs yet.
            ->push($this->jobSummary($job, 'in_progress', processed: 2, mapped: 2)
                + ['results' => [], 'next_cursor' => 'last-pairs'])

            // GET /jobs/{id} checks progress again, then POST /jobs/{id}/run finishes the job.
            ->push($this->jobSummary($job, 'in_progress', processed: 2, mapped: 2))
            ->push($this->jobSummary($job, 'completed', processed: 3, mapped: 2))
            // We call GET /jobs/{id}/results twice to read both pages from the start and catch any pairs we missed.
            ->push($this->jobSummary($job, 'completed', processed: 3, mapped: 2)
                + ['results' => [$mapped], 'next_cursor' => 'later-pairs'])
            ->push($this->jobSummary($job, 'completed', processed: 3, mapped: 2)
                + ['results' => [$noMatch, $thirdResult], 'next_cursor' => null]);

        ProcessMappingJob::dispatch($job->job_id);
        $this->runWorker();
        $this->assertDatabaseHas('mapping_jobs', [
            'job_id' => $job->job_id, 'status' => 'in_progress',
            'processed_pairs' => 1, 'mapped_pairs' => 1, 'errored_pairs' => 0,
        ]);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'mapping')->count());
        Http::assertSentCount(2);

        // Save one page, then run another batch before continuing from its cursor.
        $this->runWorker();
        $this->assertSame(1, $job->results()->count());
        // Imported rows aren't suggestions yet. Wait until the final import is complete.
        $this->assertDatabaseMissing('outcome_map_ai_suggestions', ['l_outcome_id' => $this->cloId]);
        $savedId = $job->results()->sole()->id;
        Http::assertSentCount(3);
        $this->runWorker();
        $this->assertSame('in_progress', $job->fresh()->status);
        $this->assertSame(2, $job->fresh()->processed_pairs);
        Http::assertSentCount(5);

        // An empty page with a cursor should also give way to the next batch.
        $this->runWorker();
        $this->assertSame(1, $job->results()->count());
        Http::assertSentCount(6);

        $this->runWorker();
        $this->assertDatabaseHas('mapping_jobs', [
            'job_id' => $job->job_id, 'status' => 'importing',
            'processed_pairs' => 3, 'mapped_pairs' => 2, 'errored_pairs' => 0,
        ]);
        $this->assertDatabaseMissing('outcome_map_ai_suggestions', ['l_outcome_id' => $this->cloId]);
        // AWS has finished, but Laravel must make a fresh pass before marking its job complete.
        $this->runWorker();
        $this->assertSame('importing', $job->fresh()->status);
        $this->assertDatabaseMissing('outcome_map_ai_suggestions', ['l_outcome_id' => $this->cloId]);
        $this->runWorker();
        $this->assertSame('completed', $job->fresh()->status);
        $this->assertDatabaseHas('outcome_map_ai_suggestions', [
            'l_outcome_id' => $this->cloId, 'pl_outcome_id' => $this->ploIds[0], 'map_scale_id' => $this->levelId,
        ]);
        $this->assertDatabaseMissing('outcome_maps', ['l_outcome_id' => $this->cloId]);
        $this->assertSame(3, $job->results()->count());
        $this->assertSame($savedId, $job->results()->where('plo_id', $this->ploIds[0])->sole()->id);
        $this->assertSame([], $job->results()->where('plo_id', $this->ploIds[1])->sole()->mapping_scales);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'mapping')->count());
        $url = 'https://mapping.example.test/jobs/'.$job->job_id;
        Http::assertSentInOrder([
            fn ($request) => $request->method() === 'POST' && $request->url() === 'https://mapping.example.test/jobs'
                && $request->data() === $job->input_snapshot,
            fn ($request) => $request->method() === 'POST' && $request->url() === $url.'/run',
            fn ($request) => $request->method() === 'GET' && $request->url() === $url.'/results?limit=50',
            fn ($request) => $request->method() === 'GET' && $request->url() === $url,
            fn ($request) => $request->method() === 'POST' && $request->url() === $url.'/run',
            fn ($request) => $request->method() === 'GET' && $request['cursor'] === 'later-pairs',
            fn ($request) => $request->method() === 'GET' && $request->url() === $url,
            fn ($request) => $request->method() === 'POST' && $request->url() === $url.'/run',
            fn ($request) => $request->method() === 'GET' && $request->url() === $url.'/results?limit=50',
            fn ($request) => $request->method() === 'GET' && $request['cursor'] === 'later-pairs',
        ]);
        Http::assertSentCount(10);
    }

    #[TestWith(['completed', 2, 0])]
    #[TestWith(['failed', 1, 1])]
    public function test_finished_api_jobs_go_to_importing_without_another_batch(string $status, int $processed, int $errors): void
    {
        $job = $this->createMappingJob('in_progress');
        $oldSuggestion = ['l_outcome_id' => $this->cloId, 'pl_outcome_id' => $this->ploIds[1], 'map_scale_id' => $this->levelId];
        DB::table('outcome_map_ai_suggestions')->insert($oldSuggestion);
        // A finished API job with pair errors still has outcomes we need to import.
        $progress = $this->jobSummary($job, $status, processed: $processed, mapped: 1, errors: $errors);
        $secondResult = $this->pairResult([
            'plo_id' => $this->ploIds[1], 'processed' => $errors === 0, 'mapping_scales' => [],
            'explanation' => $errors === 0 ? 'No match.' : null,
            'error' => $errors === 0 ? null : 'Invalid model response.',
        ]);
        Http::fakeSequence()->push($progress)
            ->push($progress + ['results' => [$this->pairResult(), $secondResult], 'next_cursor' => null]);

        ProcessMappingJob::dispatch($job->job_id);
        $this->runWorker();

        $this->assertDatabaseHas('mapping_jobs', [
            'job_id' => $job->job_id, 'status' => 'importing',
            'processed_pairs' => $processed, 'mapped_pairs' => 1, 'errored_pairs' => $errors,
        ]);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && $request->url() === 'https://mapping.example.test/jobs/'.$job->job_id);
        $this->runWorker();
        $this->assertSame($status, $job->fresh()->status);
        $this->assertDatabaseHas('outcome_map_ai_suggestions', [...$oldSuggestion, 'pl_outcome_id' => $this->ploIds[0]]);
        // A saved error leaves its old suggestion alone; a successful no-match replaces it.
        if ($errors > 0) {
            $this->assertDatabaseHas('outcome_map_ai_suggestions', $oldSuggestion);
        } else {
            $this->assertDatabaseMissing('outcome_map_ai_suggestions', $oldSuggestion);
        }
        $this->assertSame(2, $job->results()->count());
        $this->assertSame($secondResult['error'], $job->results()->where('plo_id', $this->ploIds[1])->sole()->error);
        Http::assertSentCount(2);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'mapping')->count());
    }

    #[TestWith(['changed inputs'])]
    #[TestWith(['final status save'])]
    public function test_application_failures_keep_imported_results_and_existing_suggestions(string $failure): void
    {
        $job = $this->createMappingJob('importing');
        $job->update(['processed_pairs' => 2, 'mapped_pairs' => 1]);
        MappingScale::firstOrCreate(['map_scale_id' => 0], [
            'title' => 'Not Applicable', 'abbreviation' => 'N/A', 'description' => 'No match.', 'colour' => '#ffffff',
        ]);
        $pair = ['l_outcome_id' => $this->cloId, 'pl_outcome_id' => $this->ploIds[0]];
        DB::table('outcome_map_ai_suggestions')->insert([...$pair, 'map_scale_id' => 0]);
        $before = DB::table('outcome_map_ai_suggestions')->where('l_outcome_id', $this->cloId)->get()->toArray();
        $noMatch = $this->pairResult(['plo_id' => $this->ploIds[1], 'mapping_scales' => [], 'explanation' => 'No match.']);
        Http::fakeSequence()->push($this->jobSummary($job, 'completed', processed: 2, mapped: 1)
            + ['results' => [$this->pairResult(), $noMatch], 'next_cursor' => null]);

        $suggestionsWrittenBeforeStatus = false;
        if ($failure === 'changed inputs') {
            $job->course->learningOutcomes()->update(['l_outcome' => 'Changed since the job started.']);
        } else {
            // Fail at the final status save, after suggestions should have been written. Both must roll back.
            Event::listen('eloquent.updating: '.MappingJob::class, function (MappingJob $finishingJob) use ($pair, &$suggestionsWrittenBeforeStatus) {
                if ($finishingJob->status === 'completed') {
                    $suggestionsWrittenBeforeStatus = DB::table('outcome_map_ai_suggestions')
                        ->where([...$pair, 'map_scale_id' => $this->levelId])->exists();
                    throw new RuntimeException('Simulate a failed final status save.');
                }
            });
        }

        ProcessMappingJob::dispatch($job->job_id);
        $this->runWorker();

        $this->assertSame($failure === 'final status save', $suggestionsWrittenBeforeStatus);
        $this->assertSame('failed', $job->fresh()->status);
        $this->assertSame(2, $job->results()->count());
        $this->assertEquals($before, DB::table('outcome_map_ai_suggestions')->where('l_outcome_id', $this->cloId)->get()->toArray());
        // Neither failure should queue another attempt or ask AWS to process the pairs again.
        $this->assertSame(0, DB::table('jobs')->where('queue', 'mapping')->count());
        Http::assertSentCount(1);
    }

    #[TestWith(['completed'])]
    #[TestWith(['failed'])]
    #[TestWith(['deleted'])]
    public function test_inactive_or_deleted_local_jobs_do_not_send_requests(string $status): void
    {
        Http::fake();
        $job = $this->createMappingJob();
        if ($status === 'deleted') {
            $job->delete();
        } else {
            $job->update(['status' => $status]);
        }
        ProcessMappingJob::dispatch($job->job_id);
        $this->runWorker();

        Http::assertNothingSent();
        $this->assertSame(0, DB::table('jobs')->where('queue', 'mapping')->count());
    }

    public function test_a_locked_job_skips_duplicate_work(): void
    {
        Http::fake();
        $job = $this->createMappingJob();
        // Hold the lock as if another worker is already processing this job.
        $lock = Cache::lock('mapping-job:'.$job->job_id, 90);
        $this->assertTrue($lock->get());
        try {
            ProcessMappingJob::dispatch($job->job_id);
            $this->runWorker();
            Http::assertNothingSent();
            $this->assertSame($job->getAttributes(), $job->fresh()->getAttributes());
            $this->assertSame(0, DB::table('jobs')->where('queue', 'mapping')->count());
        } finally {
            $lock->release();
        }
    }

    public function test_lost_responses_reuse_the_job_and_check_progress_before_running_again(): void
    {
        $job = $this->createMappingJob();
        // Creation loses its response, then a batch times out even though AWS finishes the work.
        Http::fakeSequence()->pushFailedConnection()
            ->push($this->jobSummary($job, 'pending'))->pushStatus(504)
            ->push($this->jobSummary($job, 'completed', processed: 2, mapped: 1));

        ProcessMappingJob::dispatch($job->job_id);
        $this->runWorker();
        $this->assertSame('pending', $job->fresh()->status);
        $this->advanceToNextAttempt(5);
        $this->runWorker();
        $this->assertSame('in_progress', $job->fresh()->status);
        $this->advanceToNextAttempt(10);
        $this->runWorker();

        $this->assertDatabaseHas('mapping_jobs', [
            'job_id' => $job->job_id, 'status' => 'importing',
            'processed_pairs' => 2, 'mapped_pairs' => 1, 'errored_pairs' => 0,
        ]);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'mapping')->count());
        $url = 'https://mapping.example.test/jobs/'.$job->job_id;
        // Both creation attempts must use the original inputs, and recovery must not run another batch.
        Http::assertSentInOrder([
            fn ($request) => $request->method() === 'POST' && $request->url() === 'https://mapping.example.test/jobs'
                && $request->data() === $job->input_snapshot,
            fn ($request) => $request->method() === 'POST' && $request->url() === 'https://mapping.example.test/jobs'
                && $request->data() === $job->input_snapshot,
            fn ($request) => $request->method() === 'POST' && $request->url() === $url.'/run',
            fn ($request) => $request->method() === 'GET' && $request->url() === $url,
        ]);
        Http::assertSentCount(4);
    }

    public function test_worker_waits_until_the_pairs_are_ready_before_running_again(): void
    {
        $job = $this->createMappingJob('in_progress');
        $ready = $this->jobSummary($job, 'pending');
        Http::fakeSequence()->push($ready)->push(['detail' => ['action' => 'wait']], 409)
            ->push([...$ready, 'pairs_ready' => false])
            ->push($ready)->push($this->jobSummary($job, 'completed', processed: 2, mapped: 1));

        ProcessMappingJob::dispatch($job->job_id);
        $this->runWorker();
        $this->advanceToNextAttempt(15);
        $this->runWorker();
        // The pairs still aren't ready, so only the status check should have gone through.
        Http::assertSentCount(3);
        $this->advanceToNextAttempt(15);
        $this->runWorker();

        $this->assertSame('importing', $job->fresh()->status);
        Http::assertSentCount(5);
    }

    #[TestWith([[503, 503, 503], [5, 10]])]
    #[TestWith([[409, 409, 409, 409, 409, 409, 409], [15, 15, 15, 15, 15, 15]])]
    #[TestWith([[503, 409, 503, 409, 503], [5, 15, 10, 15]])]
    #[TestWith([[200, 200, 200], [5, 10]])]
    public function test_retries_and_lock_waits_stop_without_erasing_progress(array $statuses, array $delays): void
    {
        $job = $this->createMappingJob('in_progress');
        $job->update(['processed_pairs' => 1, 'mapped_pairs' => 1]);
        $progress = $this->jobSummary($job, 'in_progress', processed: 1, mapped: 1);
        $sequence = Http::fakeSequence();
        // Status reads succeed, but no new pairs finish. Even a 200 batch response must not loop forever.
        foreach ($statuses as $status) {
            $sequence->push($progress);
            if ($status === 200) {
                $sequence->push($progress);
            } else {
                $sequence->push(['detail' => ['action' => $status === 409 ? 'wait' : 'retry']], $status);
            }
        }

        ProcessMappingJob::dispatch($job->job_id);
        foreach ($delays as $delay) {
            $this->runWorker();
            $this->assertSame('in_progress', $job->fresh()->status);
            $this->advanceToNextAttempt($delay);
        }
        $this->runWorker();

        $this->assertDatabaseHas('mapping_jobs', [
            'job_id' => $job->job_id, 'status' => 'failed',
            'processed_pairs' => 1, 'mapped_pairs' => 1, 'errored_pairs' => 0,
        ]);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'mapping')->count());
        Http::assertSentCount(count($statuses) * 2);
    }

    #[TestWith([401])]
    #[TestWith([503])]
    public function test_permanent_api_errors_stop_immediately_and_keep_progress(int $status): void
    {
        $job = $this->createMappingJob('in_progress');
        $job->update(['processed_pairs' => 1, 'mapped_pairs' => 1]);
        // A 503 can be a permanent setup problem too. Respect the API's stop instruction.
        Http::fakeSequence()->push(['detail' => ['action' => 'stop']], $status);

        ProcessMappingJob::dispatch($job->job_id);
        $this->runWorker();

        $this->assertDatabaseHas('mapping_jobs', [
            'job_id' => $job->job_id, 'status' => 'failed',
            'processed_pairs' => 1, 'mapped_pairs' => 1, 'errored_pairs' => 0,
        ]);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'mapping')->count());
        Http::assertSentCount(1);
    }

    #[TestWith(['retry', 503, 5])]
    #[TestWith(['wait', 409, 15])]
    public function test_new_progress_resets_the_retry_and_wait_limits(string $action, int $status, int $delay): void
    {
        $job = $this->createMappingJob('in_progress');
        Http::fakeSequence()->push($this->jobSummary($job, 'in_progress', processed: 1, mapped: 1))
            ->push(['detail' => ['action' => $action]], $status)
            ->push($this->jobSummary($job, 'completed', processed: 2, mapped: 1));
        // Start at both limits. Discovering new saved progress should allow another retry or wait.
        $worker = new ProcessMappingJob($job->job_id);
        $worker->failureCount = 2;
        $worker->lockWaitCount = 6;
        dispatch($worker);
        $this->runWorker();
        $this->assertSame(1, $job->fresh()->processed_pairs);
        $this->advanceToNextAttempt($delay);
        $this->runWorker();

        $this->assertSame('importing', $job->fresh()->status);
        $this->assertSame(2, $job->fresh()->processed_pairs);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'mapping')->count());
        Http::assertSentCount(3);
    }

    public function test_an_import_retry_resumes_the_failed_page_and_keeps_saved_results(): void
    {
        $job = $this->createMappingJob('importing');
        $job->update(['processed_pairs' => 2, 'mapped_pairs' => 1]);
        $progress = $this->jobSummary($job, 'completed', processed: 2, mapped: 1);
        $noMatch = $this->pairResult(['plo_id' => $this->ploIds[1], 'mapping_scales' => [], 'explanation' => 'No match.']);
        Http::fakeSequence()->push($progress + ['results' => [$this->pairResult()], 'next_cursor' => 'next-page'])
            ->pushStatus(503)->push($progress + ['results' => [$noMatch], 'next_cursor' => null]);

        // Saving a new page resets exhausted retry counters. Re-reading old rows wouldn't reset them.
        $worker = new ProcessMappingJob($job->job_id);
        $worker->failureCount = 2;
        $worker->lockWaitCount = 6;
        dispatch($worker);
        $this->runWorker();
        $savedId = $job->results()->sole()->id;
        $this->runWorker();
        $this->assertSame('importing', $job->fresh()->status);
        $this->assertSame($savedId, $job->results()->sole()->id);
        $this->advanceToNextAttempt(5);
        $this->runWorker();

        $this->assertSame('completed', $job->fresh()->status);
        $this->assertSame(2, $job->results()->count());
        Http::assertSentInOrder([
            fn ($request) => !isset($request['cursor']),
            fn ($request) => $request['cursor'] === 'next-page',
            fn ($request) => $request['cursor'] === 'next-page',
        ]);
        Http::assertSentCount(3);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'mapping')->count());
    }

    public function test_incomplete_final_imports_stop_after_bounded_retries(): void
    {
        $job = $this->createMappingJob('importing');
        $job->update(['processed_pairs' => 2, 'mapped_pairs' => 1]);
        // AWS reports two finished pairs, but keeps returning only one. Don't claim the import is complete.
        $page = $this->jobSummary($job, 'completed', processed: 2, mapped: 1)
            + ['results' => [$this->pairResult()], 'next_cursor' => null];
        Http::fakeSequence()->push($page)->push($page)->push($page);
        ProcessMappingJob::dispatch($job->job_id);
        foreach ([5, 10] as $delay) {
            $this->runWorker();
            $this->assertSame('importing', $job->fresh()->status);
            $this->advanceToNextAttempt($delay);
        }
        $this->runWorker();

        $this->assertSame('failed', $job->fresh()->status);
        $this->assertSame(1, $job->results()->count());
        $this->assertSame(2, $job->fresh()->processed_pairs);
        // Each retry starts the final read over; it must never submit another processing request.
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET' || isset($request['cursor']));
        $this->assertSame(0, DB::table('jobs')->where('queue', 'mapping')->count());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_failed_pair_retries_recover_a_lost_response_and_preserve_original_work(bool $failsAgain): void
    {
        $source = $this->createMappingJob('failed');
        $error = $this->pairResult([
            'plo_id' => $this->ploIds[1], 'processed' => false, 'mapping_scales' => [],
            'explanation' => null, 'error' => 'Invalid model response.',
        ]);
        $source->results()->createMany([$this->pairResult(), $error]);
        $source->update(['processed_pairs' => 1, 'mapped_pairs' => 1, 'errored_pairs' => 1]);
        $original = $source->getAttributes();
        $originalResults = $source->results()->orderBy('id')->get()->toArray();
        $suggestion = ['l_outcome_id' => $this->cloId, 'pl_outcome_id' => $this->ploIds[0], 'map_scale_id' => $this->levelId];
        $manual = [...$suggestion, 'pl_outcome_id' => $this->ploIds[1]];
        DB::table('outcome_map_ai_suggestions')->insert($suggestion);
        DB::table('outcome_maps')->insert($manual);
        $user = User::factory()->create();
        $user->courses()->attach($source->course_id, ['permission' => 1]);
        $retry = app(MappingJobCreator::class)->createRetryOrGetActive($source, $user);
        $finished = $this->jobSummary($retry, $failsAgain ? 'failed' : 'completed',
            processed: $failsAgain ? 0 : 1, mapped: $failsAgain ? 0 : 1, errors: $failsAgain ? 1 : 0);
        $result = $failsAgain ? $error : $this->pairResult(['plo_id' => $this->ploIds[1]]);

        // Losing the creation response must reuse this retry ID, not create another job or run all pairs.
        Http::fakeSequence()->pushFailedConnection()->push($this->jobSummary($retry, 'pending'))
            ->push($finished)->push($finished + ['results' => [$result], 'next_cursor' => null]);
        ProcessMappingJob::dispatch($retry->job_id);
        $this->runWorker();
        $this->assertSame('pending', $retry->fresh()->status);
        $this->advanceToNextAttempt(5);
        $this->runWorker();
        $this->assertSame('importing', $retry->fresh()->status);
        $this->runWorker();

        $this->assertSame($finished['status'], $retry->fresh()->status);
        $this->assertSame($result, $retry->results()->sole()->only(array_keys($result)));
        $this->assertDatabaseHas('outcome_map_ai_suggestions', $suggestion);
        $this->assertSame($failsAgain ? 0 : 1, DB::table('outcome_map_ai_suggestions')->where($manual)->count());
        $this->assertSame($manual, (array) DB::table('outcome_maps')->sole(array_keys($manual)));
        $this->assertSame($original, $source->fresh()->getAttributes());
        $this->assertSame($originalResults, $source->results()->orderBy('id')->get()->toArray());
        $this->assertSame(0, DB::table('jobs')->where('queue', 'mapping')->count());
        $createRetryRequest = fn ($request) => $request->method() === 'POST'
            && $request->url() === 'https://mapping.example.test/jobs/'.$source->job_id.'/retry'
            && $request->data() === ['job_id' => $retry->job_id, 'fallback_inputs' => $retry->input_snapshot];
        Http::assertSentInOrder([
            $createRetryRequest, $createRetryRequest,
            fn ($request) => $request->method() === 'POST' && $request->url() === 'https://mapping.example.test/jobs/'.$retry->job_id.'/run',
            fn ($request) => $request->method() === 'GET' && $request->url() === 'https://mapping.example.test/jobs/'.$retry->job_id.'/results?limit=50',
        ]);
        Http::assertSentCount(4);
    }

    public function test_progress_from_the_wrong_retry_source_stops_before_running_a_batch(): void
    {
        $job = $this->createMappingJob();
        $progress = $this->jobSummary($job, 'pending');
        $progress['retry_of_job_id'] = (string) Str::uuid();
        Http::fakeSequence()->push($progress)->push($this->jobSummary($job, 'completed', processed: 2, mapped: 2));

        ProcessMappingJob::dispatch($job->job_id);
        $this->runWorker();

        $this->assertSame('failed', $job->fresh()->status);
        $this->assertSame(0, $job->fresh()->processed_pairs);
        Http::assertSentCount(1);
    }

    private function pairResult(array $changes = []): array
    {
        return array_replace([
            'clo_id' => $this->cloId, 'plo_id' => $this->ploIds[0], 'processed' => true, 'mapping_scales' => [$this->levelId],
            'explanation' => 'Both outcomes evaluate evidence.', 'error' => null,
        ], $changes);
    }

    private function createMappingJob(string $status = 'pending'): MappingJob
    {
        $course = Course::factory()->create();
        $program = Program::create(['program' => 'Mapping worker test', 'level' => 'Undergraduate', 'status' => 0]);
        // Applying suggestions needs real outcomes and levels belonging to this course and program.
        $program->courses()->attach($course->course_id);
        $clo = $course->learningOutcomes()->create(['l_outcome' => 'Evaluate evidence.']);
        $plos = $program->programLearningOutcomes()->createMany([
            ['pl_outcome' => 'Evaluate research.'], ['pl_outcome' => 'Communicate evidence.'],
        ]);
        $level = MappingScale::create([
            'title' => 'Use', 'abbreviation' => 'USE', 'description' => 'Apply knowledge.', 'colour' => '#000000',
        ]);
        $program->mappingScaleLevels()->attach($level->map_scale_id, ['position' => 1]);
        $this->cloId = $clo->l_outcome_id;
        $this->ploIds = $plos->pluck('pl_outcome_id')->all();
        $this->levelId = $level->map_scale_id;
        $jobId = (string) Str::uuid();

        return MappingJob::create([
            'job_id' => $jobId, 'course_id' => $course->course_id, 'program_id' => $program->program_id,
            'status' => $status, 'total_clos' => 1, 'total_plos' => 2, 'total_pairs' => 2,
            'input_snapshot' => [
                'job_id' => $jobId, 'course_id' => $course->course_id, 'program_id' => $program->program_id,
                'course_learning_outcomes' => [$clo->only(['l_outcome_id', 'l_outcome'])],
                'program_learning_outcomes' => $plos->map(fn ($plo) => $plo->only(['pl_outcome_id', 'pl_outcome']))->all(),
                'mapping_scales' => [$level->only(['map_scale_id', 'title', 'abbreviation', 'description'])],
            ],
        ])->refresh();
    }

    private function jobSummary(MappingJob $job, string $status, int $processed = 0, int $mapped = 0, int $errors = 0): array
    {
        return [
            'job_id' => $job->job_id, 'course_id' => $job->course_id, 'program_id' => $job->program_id,
            'retry_of_job_id' => $job->retry_of_job_id,
            'status' => $status, 'total_pairs' => $job->total_pairs, 'pairs_ready' => true,
            'processed_pairs' => $processed, 'mapped_pairs' => $mapped, 'errored_pairs' => $errors,
        ];
    }

    private function runWorker(): void
    {
        $this->app->make('queue.worker')->runNextJob('mapping', 'mapping', new WorkerOptions(sleep: 0));
    }

    private function advanceToNextAttempt(int $seconds): void
    {
        // sole() also checks that we queued exactly one next attempt.
        $queued = DB::table('jobs')->where('queue', 'mapping')->sole();
        $this->assertSame(now()->getTimestamp() + $seconds, (int) $queued->available_at);
        $this->travel($seconds)->seconds();
    }
}
