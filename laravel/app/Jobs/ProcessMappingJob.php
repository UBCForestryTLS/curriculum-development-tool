<?php

namespace App\Jobs;

use App\Exceptions\MappingApiException;
use App\Models\MappingJob;
use App\Services\MappingApiClient;
use App\Services\MappingJobResultImporter;
use App\Services\MappingJobSuggestionApplier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessMappingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // Two delayed retries give us three failed attempts before stopping.
    private const RETRY_DELAYS = [5, 10];
    private const MAX_LOCK_WAITS = 6;
    private const LOCK_WAIT_SECONDS = 15;

    // Allow two API requests at the default 35 seconds each, plus time to save progress.
    // Keep this below the mapping queue's retry_after so another worker doesn't pick it up early
    public int $timeout = 80;
    public bool $failOnTimeout = true;

    // We queue retries ourselves below. Unexpected errors and worker timeouts still stop the job.
    public int $tries = 1;

    // Keep these in the queued payload so limits survive separate worker executions.
    public int $failureCount = 0;
    public int $lockWaitCount = 0;
    public bool $importResults = false;
    public ?string $resultsCursor = null;
    public array $seenResultsCursors = [];

    public function __construct(public string $jobId)
    {
        // Queue the ID and continuation state. Inputs stay in our database and credentials stay in config.
        $this->onConnection('mapping');
        $this->onQueue('mapping');
    }

    /** Run one batch or import one results page, applying suggestions once the final import is complete. */
    public function handle(
        MappingApiClient $client,
        MappingJobResultImporter $importer,
        MappingJobSuggestionApplier $suggestionApplier,
    ): void
    {
        // Workers must share the cache store for this lock. The API also has its own batch lock.
        // If another worker owns this job, let that worker save progress and queue the next batch.
        $nextDelay = Cache::lock('mapping-job:'.$this->jobId, 90)->get(function () use ($client, $importer, $suggestionApplier) {
            try {
                $job = MappingJob::find($this->jobId);
                if (!$job || !in_array($job->status, MappingJob::ACTIVE_STATUSES, true)) {
                    return null;
                }
                if ($job->status === 'importing' || $this->importResults) {
                    return $this->importResultsPage($job, $importer, $suggestionApplier) ? 0 : null;
                }

                $this->processBatch($job, $client);
                // Once AWS finishes, start a fresh read so pairs skipped earlier are picked up too.
                if ($job->status === 'importing') {
                    $this->resultsCursor = null;
                    $this->seenResultsCursors = [];
                }
                $this->importResults = true;

                return 0;
            } catch (MappingApiException $exception) {
                return $this->retryDelay($exception);
            }
        });

        // Queue after releasing the lock. Carry retry counts forward without copying the running queue job.
        // Queue successful steps right away so the worker doesn't go to sleep between batches and imports.
        if (is_int($nextDelay)) {
            $next = new self($this->jobId);
            $next->failureCount = $this->failureCount;
            $next->lockWaitCount = $this->lockWaitCount;
            $next->importResults = $this->importResults;
            $next->resultsCursor = $this->resultsCursor;
            $next->seenResultsCursors = $this->seenResultsCursors;
            dispatch($next->delay($nextDelay));
        }
    }

    /** Check saved progress and run one batch if AWS still has unfinished pairs. */
    private function processBatch(MappingJob $job, MappingApiClient $client): void
    {
        if ($job->status === 'pending') {
            // Reuse the saved UUID and inputs if creation succeeded but its response was lost.
            if ($job->retry_of_job_id !== null) {
                // The retry endpoint normally reads failures from AWS. Our saved snapshot lets it
                // rebuild those exact pairs if the source has expired, without repeating successful work.
                $progress = $client->createRetryJob($job->retry_of_job_id, $job->job_id, $job->input_snapshot);
            } else {
                $progress = $client->createJob($job->input_snapshot);
            }
        } else {
            // Read saved progress first; AWS may already have finished a previous request.
            $progress = $client->getJob($job->job_id);
        }
        $this->saveProgress($job, $progress);
        if ($job->status === 'importing') {
            return;
        }

        $finishedPairs = $job->processed_pairs + $job->errored_pairs;
        $this->saveProgress($job, $client->runBatch($job->job_id));
        if ($job->status === 'importing') {
            return;
        }
        // Don't keep scheduling successful HTTP responses that never finish any pairs.
        if ($job->processed_pairs + $job->errored_pairs <= $finishedPairs) {
            throw new MappingApiException('Mapping batch made no progress.', 'retry');
        }
    }

    /** Import one page per execution so a large job cannot spend the worker's whole timeout on pagination. */
    private function importResultsPage(
        MappingJob $job,
        MappingJobResultImporter $importer,
        MappingJobSuggestionApplier $suggestionApplier,
    ): bool
    {
        $page = $importer->importPage($job, $this->resultsCursor, $this->seenResultsCursors);
        if ($page['imported_count'] > 0) {
            // New saved rows count as progress too. Re-reading the same rows must not reset retry limits.
            $this->failureCount = 0;
            $this->lockWaitCount = 0;
        }

        $this->resultsCursor = $page['next_cursor'];
        if ($this->resultsCursor !== null) {
            // Carry the cursor across executions, including empty pages. Hashes let us catch cursor cycles
            // without putting another full copy of every cursor in the queued payload.
            $this->seenResultsCursors[hash('sha256', $this->resultsCursor)] = true;
        } else {
            $this->seenResultsCursors = [];
        }

        if ($job->status !== 'importing') {
            // Only read one page between batches. Keep the cursor for the next read instead
            // of delaying the remaining mapping work while we go through every page.
            $this->importResults = false;

            return true;
        }
        if ($this->resultsCursor !== null) {
            // Processing is finished, so continue the final read one page per execution.
            return true;
        }

        // AWS finishing is not enough: all outcomes, including no-matches and errors, must be saved here.
        // If a final read is incomplete, bounded retries repeat that read without running more inference.
        if ($job->results()->count() !== $job->total_pairs
            || $job->results()->where('processed', true)->count() !== $job->processed_pairs
            || $job->results()->whereJsonLength('mapping_scales', '>', 0)->count() !== $job->mapped_pairs
            || $job->results()->where('processed', false)->count() !== $job->errored_pairs) {
            throw new MappingApiException('Mapping results do not match the finished job counts.', 'retry');
        }
        // Save suggestions and final status together. If saving fails (including changed inputs),
        // roll back this step and let failed() stop the job. Already imported results stay saved.
        DB::transaction(function () use ($job, $suggestionApplier) {
            $suggestionApplier->saveSuggestions($job);
            // Pair errors still allow successful suggestions to be saved, but the job remains failed.
            $job->update(['status' => $job->errored_pairs > 0 ? 'failed' : 'completed']);
        });

        return false;
    }

    /** Choose a bounded delay, or let Laravel fail the job when we must stop. */
    private function retryDelay(MappingApiException $exception): int
    {
        if ($exception->action === 'retry' && $this->failureCount < count(self::RETRY_DELAYS)) {
            return self::RETRY_DELAYS[$this->failureCount++];
        }
        // Give job setup or the active batch time to finish, but stop after six waits without progress.
        if ($exception->action === 'wait' && $this->lockWaitCount < self::MAX_LOCK_WAITS) {
            $this->lockWaitCount++;

            return self::LOCK_WAIT_SECONDS;
        }

        // Permanent failures and exhausted limits use failed(), which preserves the saved counts.
        throw $exception;
    }

    /** Save only matching, consistent progress; finished API jobs still need their results imported. */
    private function saveProgress(MappingJob $job, array $progress): void
    {
        foreach (['processed_pairs', 'mapped_pairs', 'errored_pairs'] as $field) {
            if (!is_int($progress[$field] ?? null) || $progress[$field] < $job->$field) {
                throw new MappingApiException('Mapping API returned invalid progress.');
            }
        }

        $finished = in_array($progress['status'], ['completed', 'failed'], true);
        $finishedPairs = $progress['processed_pairs'] + $progress['errored_pairs'];
        $pairsReady = $progress['pairs_ready'] ?? null;
        if ($progress['job_id'] !== $job->job_id
            || ($progress['retry_of_job_id'] ?? null) !== $job->retry_of_job_id
            || ($progress['course_id'] ?? null) !== (int) $job->course_id
            || ($progress['program_id'] ?? null) !== (int) $job->program_id
            || ($progress['total_pairs'] ?? null) !== $job->total_pairs
            || !is_bool($pairsReady)
            || (!$pairsReady && ($progress['status'] !== 'pending' || $finishedPairs !== 0))
            || $progress['mapped_pairs'] > $progress['processed_pairs']
            || $finishedPairs > $job->total_pairs
            || ($finished && $finishedPairs !== $job->total_pairs)) {
            throw new MappingApiException('Mapping API returned invalid progress.');
        }

        // The status check can succeed while the API is still saving the pairs.
        if (!$pairsReady) {
            throw new MappingApiException('Mapping job is not ready for processing.', 'wait');
        }

        // API status "failed" means processing finished with pair errors. Import those too.
        // Keep the local job active until those outcomes have been imported and suggestions applied.
        $madeProgress = $finishedPairs > $job->processed_pairs + $job->errored_pairs;
        $job->update([
            'status' => $finished ? 'importing' : 'in_progress',
            'processed_pairs' => $progress['processed_pairs'],
            'mapped_pairs' => $progress['mapped_pairs'],
            'errored_pairs' => $progress['errored_pairs'],
        ]);

        // Reset only when more pairs finish, not just when a status request succeeds.
        // Keeping both counts otherwise also bounds failures that alternate between retry and wait.
        if ($madeProgress) {
            $this->failureCount = 0;
            $this->lockWaitCount = 0;
        }
    }

    /** Keep saved progress and results when processing, importing or applying fails or times out. */
    public function failed(?Throwable $exception): void
    {
        MappingJob::where('job_id', $this->jobId)
            ->whereIn('status', MappingJob::ACTIVE_STATUSES)
            ->update(['status' => 'failed']);
    }
}
