<?php

namespace App\Services;

use App\Exceptions\MappingApiException;
use App\Models\MappingJob;
use Illuminate\Support\Facades\DB;

class MappingJobResultImporter
{
    public function __construct(private readonly MappingApiClient $client) {}

    /** Save available pair outcomes and return how many were newly added, without changing job status. */
    public function importAvailableResults(MappingJob $job): int
    {
        // Start from the beginning each time. Pairs skipped earlier may have finished since our last read.
        $cursor = null;
        $seenCursors = [];
        $importedCount = 0;

        do {
            $page = $this->importPage($job, $cursor, $seenCursors);
            $importedCount += $page['imported_count'];
            $nextCursor = $page['next_cursor'];

            // Keep earlier pages if a later request fails. An empty page can still have more pages after it.
            $cursor = $nextCursor;
            if ($cursor !== null) {
                $seenCursors[hash('sha256', $cursor)] = true;
            }
        } while ($cursor !== null);

        // Reaching the last page only finishes this read. The worker will decide when the job is complete.
        return $importedCount;
    }

    /** Save one page and return its new row count and cursor, so a worker can continue later. */
    public function importPage(MappingJob $job, ?string $cursor = null, array $seenCursors = []): array
    {
        $page = $this->client->getResultsPage($job->job_id, $cursor);
        $this->validatePage($job, $page);
        $nextCursor = $page['next_cursor'];
        if ($nextCursor !== null && ($nextCursor === $cursor || isset($seenCursors[hash('sha256', $nextCursor)]))) {
            throw new MappingApiException('Mapping API repeated a results cursor.');
        }

        // Validate the whole page before writing any of it. Check against the saved inputs,
        // since the course's outcomes or mapping levels may have been edited while AWS was working.
        $inputs = $job->input_snapshot;
        $results = array_map(
            fn ($result) => $this->validateResult($result, $inputs, $job->retry_of_job_id !== null),
            $page['results'],
        );
        $importedCount = DB::transaction(function () use ($job, $results) {
            $savedCount = 0;
            foreach ($results as $result) {
                // A pair's saved outcome is final. Repeated pages reuse it; failed-pair retries use a new job.
                $saved = $job->results()->firstOrCreate([
                    'clo_id' => $result['clo_id'],
                    'plo_id' => $result['plo_id'],
                ], $result);
                if ($saved->wasRecentlyCreated) {
                    $savedCount++;
                }
            }

            return $savedCount;
        });

        return ['imported_count' => $importedCount, 'next_cursor' => $nextCursor];
    }

    /** Check that this is a results page for the local job before trusting its contents or cursor. */
    private function validatePage(MappingJob $job, array $page): void
    {
        if (($page['job_id'] ?? null) !== $job->job_id
            || ($page['retry_of_job_id'] ?? null) !== $job->retry_of_job_id
            || ($page['course_id'] ?? null) !== (int) $job->course_id
            || ($page['program_id'] ?? null) !== (int) $job->program_id
            || ($page['total_pairs'] ?? null) !== $job->total_pairs
            || ($page['pairs_ready'] ?? null) !== true
            || !in_array($page['status'] ?? null, ['pending', 'in_progress', 'completed', 'failed'], true)
            || !is_array($page['results'] ?? null) || !array_is_list($page['results'])
            || !array_key_exists('next_cursor', $page)) {
            throw new MappingApiException('Mapping API returned an invalid results page.');
        }

        $cursor = $page['next_cursor'];
        if ($cursor !== null && (!is_string($cursor) || trim($cursor) === '' || strlen($cursor) > 1024)) {
            throw new MappingApiException('Mapping API returned an invalid results cursor.');
        }
    }

    /** Accept only saved successes or errors for outcomes and levels included in the original request. */
    private function validateResult(mixed $result, array $inputs, bool $isRetry): array
    {
        if (!is_array($result)
            || !in_array($result['clo_id'] ?? null, array_column($inputs['course_learning_outcomes'], 'l_outcome_id'), true)
            || !in_array($result['plo_id'] ?? null, array_column($inputs['program_learning_outcomes'], 'pl_outcome_id'), true)
            || !is_bool($result['processed'] ?? null)
            || !is_array($result['mapping_scales'] ?? null) || !array_is_list($result['mapping_scales'])
            || !array_key_exists('explanation', $result) || !array_key_exists('error', $result)) {
            throw new MappingApiException('Mapping API returned an invalid pair result.');
        }

        // A CLO and PLO can both belong to a retry without their combination being a failed pair.
        if ($isRetry && !in_array(
            ['clo_id' => $result['clo_id'], 'plo_id' => $result['plo_id']], $inputs['pairs'] ?? [], true,
        )) {
            throw new MappingApiException('Mapping API returned a pair outside this retry.');
        }

        $allowedLevelIds = array_column($inputs['mapping_scales'], 'map_scale_id');
        foreach ($result['mapping_scales'] as $levelId) {
            if (!in_array($levelId, $allowedLevelIds, true)) {
                throw new MappingApiException('Mapping API returned an unknown mapping level.');
            }
        }
        if (count(array_unique($result['mapping_scales'])) !== count($result['mapping_scales'])) {
            throw new MappingApiException('Mapping API returned duplicate mapping levels.');
        }

        // A successful no-match has no levels but still has an explanation. Pending pairs have no
        // outcome yet and must not be saved as errors just because processed is false.
        if ($result['processed']) {
            if ($result['error'] !== null || !is_string($result['explanation']) || trim($result['explanation']) === '') {
                throw new MappingApiException('Mapping API returned an invalid successful pair result.');
            }
        } elseif ($result['mapping_scales'] !== [] || $result['explanation'] !== null
            || !is_string($result['error']) || trim($result['error']) === '') {
            throw new MappingApiException('Mapping API returned an invalid pair error.');
        }

        // Only pass result fields to the model, even if a future API response includes more information.
        return [
            'clo_id' => $result['clo_id'],
            'plo_id' => $result['plo_id'],
            'processed' => $result['processed'],
            'mapping_scales' => $result['mapping_scales'],
            'explanation' => $result['explanation'],
            'error' => $result['error'],
        ];
    }
}
