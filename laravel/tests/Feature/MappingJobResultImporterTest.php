<?php

namespace Tests\Feature;

use App\Exceptions\MappingApiException;
use App\Models\Course;
use App\Models\MappingJob;
use App\Models\Program;
use App\Services\MappingJobResultImporter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MappingJobResultImporterTest extends TestCase
{
    use DatabaseTransactions;

    private MappingJob $job;
    private MappingJobResultImporter $importer;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.lo_mapping_api' => [
            'base_url' => 'https://mapping.example.test', 'key_id' => 'test-id', 'key_secret' => 'test-secret',
        ]]);
        $course = Course::factory()->create();
        $program = Program::create(['program' => 'Mapping import test', 'level' => 'Undergraduate', 'status' => 0]);
        // Only the saved input IDs are needed here. Importing must still work if the original outcomes were deleted.
        $this->job = MappingJob::create([
            'job_id' => (string) Str::uuid(), 'course_id' => $course->course_id, 'program_id' => $program->program_id,
            'status' => 'in_progress', 'total_clos' => 1, 'total_plos' => 3, 'total_pairs' => 3,
            'input_snapshot' => [
                'course_learning_outcomes' => [['l_outcome_id' => 11]],
                'program_learning_outcomes' => [['pl_outcome_id' => 21], ['pl_outcome_id' => 22], ['pl_outcome_id' => 23]],
                'mapping_scales' => [['map_scale_id' => 31], ['map_scale_id' => 32]],
            ],
        ])->fresh();
        $this->importer = app(MappingJobResultImporter::class);
    }

    public function test_it_imports_matches_no_matches_and_errors_across_pages(): void
    {
        $mapped = $this->pairResult();
        $noMatch = $this->pairResult(['plo_id' => 22, 'mapping_scales' => [], 'explanation' => 'No match.']);
        $error = $this->pairResult([
            'plo_id' => 23, 'processed' => false, 'mapping_scales' => [],
            'explanation' => null, 'error' => 'Invalid model response.',
        ]);
        // DynamoDB can return an empty page before later pairs that have saved outcomes.
        Http::fakeSequence()->push($this->page([$mapped], 'opaque+/='))
            ->push($this->page([], 'next-page'))
            ->push($this->page([$noMatch, $error], status: 'failed'));

        $firstPage = $this->importer->importPage($this->job);
        $this->assertSame(['imported_count' => 1, 'next_cursor' => 'opaque+/='], $firstPage);
        $emptyPage = $this->importer->importPage($this->job, $firstPage['next_cursor']);
        $this->assertSame(['imported_count' => 0, 'next_cursor' => 'next-page'], $emptyPage);
        $lastPage = $this->importer->importPage($this->job, $emptyPage['next_cursor']);
        $this->assertSame(['imported_count' => 2, 'next_cursor' => null], $lastPage);
        $this->assertSame([$mapped, $noMatch, $error], $this->job->results()->orderBy('plo_id')->get(array_keys($mapped))->toArray());
        // Importing outcomes doesn't decide the job's final status or change its progress counts.
        $this->assertSame('in_progress', $this->job->fresh()->status);
        $this->assertSame(0, $this->job->fresh()->processed_pairs);
        Http::assertSentInOrder([
            fn ($request) => $request->method() === 'GET'
                && $request->url() === 'https://mapping.example.test/jobs/'.$this->job->job_id.'/results?limit=50',
            fn ($request) => $request['cursor'] === 'opaque+/=',
            fn ($request) => $request['cursor'] === 'next-page',
        ]);
        Http::assertSentCount(3);
    }

    public function test_repeated_imports_pick_up_new_outcomes_without_replacing_saved_results(): void
    {
        $mapped = $this->pairResult();
        $newResult = $this->pairResult(['plo_id' => 22]);
        $changedResult = $this->pairResult(['explanation' => 'Changed on a repeated read.']);
        Http::fakeSequence()->push($this->page([$mapped]))
            ->push($this->page([$mapped, $newResult]))->push($this->page([$changedResult, $newResult]));

        $this->assertSame(1, $this->importer->importPage($this->job)['imported_count']);
        $savedId = $this->job->results()->sole()->id;
        // The next read starts over and finds a newly finished pair. The third read adds nothing.
        $this->assertSame(1, $this->importer->importPage($this->job)['imported_count']);
        $this->assertSame(0, $this->importer->importPage($this->job)['imported_count']);
        $this->assertSame(2, $this->job->results()->count());
        $this->assertSame($savedId, $this->job->results()->where('plo_id', 21)->sole()->id);
        $this->assertSame($mapped['explanation'], $this->job->results()->where('plo_id', 21)->sole()->explanation);
        $this->assertSame('in_progress', $this->job->fresh()->status);
        Http::assertSentInOrder([
            fn ($request) => !isset($request['cursor']),
            fn ($request) => !isset($request['cursor']),
            fn ($request) => !isset($request['cursor']),
        ]);
    }

    #[DataProvider('invalidResponses')]
    public function test_invalid_responses_stop_before_saving_any_of_the_page(string $field, mixed $value): void
    {
        $page = $this->page([$this->pairResult(), $this->pairResult(['plo_id' => 22])]);
        data_set($page, $field, $value);
        Http::fakeSequence()->push($page);

        try {
            $this->importer->importPage($this->job);
            $this->fail('Expected the invalid response to be rejected.');
        } catch (MappingApiException $exception) {
            $this->assertSame('stop', $exception->action);
            // Even the valid first result must stay unsaved when another result on this page is invalid.
            $this->assertSame(0, $this->job->results()->count());
        }
        Http::assertSentCount(1);
    }

    public static function invalidResponses(): array
    {
        return [
            'wrong job' => ['job_id', 'another-job'],
            'wrong retry source' => ['retry_of_job_id', 'another-job'],
            'wrong course' => ['course_id', 0],
            'wrong program' => ['program_id', 0],
            'wrong total' => ['total_pairs', 99],
            'unknown CLO' => ['results.1.clo_id', 999],
            'unknown PLO' => ['results.1.plo_id', 999],
            'unknown level' => ['results.1.mapping_scales', [999]],
            'duplicate levels' => ['results.1.mapping_scales', [31, 31]],
            'non-boolean processed flag' => ['results.1.processed', 'true'],
            'blank explanation' => ['results.1.explanation', ' '],
            'pending pair without an outcome' => ['results.1', [
                'clo_id' => 11, 'plo_id' => 22, 'processed' => false,
                'mapping_scales' => [], 'explanation' => null, 'error' => null,
            ]],
            'invalid cursor' => ['next_cursor', 7],
        ];
    }

    public function test_a_later_request_failure_preserves_saved_pages_for_the_next_import(): void
    {
        $mapped = $this->pairResult();
        $newResult = $this->pairResult(['plo_id' => 22]);
        Http::fakeSequence()->push($this->page([$mapped], 'next-page'))
            ->push(['detail' => ['action' => 'retry']], 503)
            ->push($this->page([$mapped, $newResult]));

        $firstPage = $this->importer->importPage($this->job);
        try {
            $this->importer->importPage($this->job, $firstPage['next_cursor']);
            $this->fail('Expected the API failure to reach the caller.');
        } catch (MappingApiException $exception) {
            $this->assertSame('retry', $exception->action);
            $this->assertSame(1, $this->job->results()->count());
            Http::assertSentCount(2);
        }
        // The importer doesn't retry itself. A later call keeps the first page and adds only the missing pair.
        $this->assertSame(1, $this->importer->importPage($this->job, $firstPage['next_cursor'])['imported_count']);
        $this->assertSame(2, $this->job->results()->count());
        Http::assertSentCount(3);
    }

    public function test_repeated_cursors_stop_the_import_without_losing_saved_results(): void
    {
        // Check a cursor cycle as well as keeping the result saved before it happened.
        Http::fakeSequence()->push($this->page([$this->pairResult()], 'first-cursor'))
            ->push($this->page([], 'second-cursor'))->push($this->page([], 'first-cursor'));

        $firstPage = $this->importer->importPage($this->job);
        $seenCursors = [hash('sha256', $firstPage['next_cursor']) => true];
        $secondPage = $this->importer->importPage($this->job, $firstPage['next_cursor'], $seenCursors);
        $seenCursors[hash('sha256', $secondPage['next_cursor'])] = true;
        try {
            $this->importer->importPage($this->job, $secondPage['next_cursor'], $seenCursors);
            $this->fail('Expected the repeated cursor to stop the import.');
        } catch (MappingApiException $exception) {
            $this->assertSame('stop', $exception->action);
            $this->assertSame(1, $this->job->results()->count());
        }
        Http::assertSentCount(3);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_retry_import_rejects_unrequested_pairs_even_when_both_outcome_ids_are_allowed(bool $isError): void
    {
        $source = $this->job->replicate();
        $source->job_id = (string) Str::uuid();
        $source->save();
        $inputs = $this->job->input_snapshot;
        $inputs['course_learning_outcomes'][] = ['l_outcome_id' => 12];
        $inputs['pairs'] = [['clo_id' => 11, 'plo_id' => 21], ['clo_id' => 12, 'plo_id' => 22]];
        $this->job->update(['retry_of_job_id' => $source->job_id, 'input_snapshot' => $inputs, 'total_clos' => 2, 'total_pairs' => 2]);
        // 12/21 uses valid IDs but isn't one of the two failed pairs. Reject successes and errors alike.
        $extraPair = $this->pairResult([
            'clo_id' => 12, 'processed' => !$isError, 'mapping_scales' => $isError ? [] : [31],
            'explanation' => $isError ? null : 'Both apply knowledge.', 'error' => $isError ? 'Invalid response.' : null,
        ]);
        $page = $this->page([$this->pairResult(), $extraPair]);
        $page['retry_of_job_id'] = $source->job_id;
        Http::fakeSequence()->push($page);

        try {
            $this->importer->importPage($this->job);
            $this->fail('Expected the extra pair to be rejected.');
        } catch (MappingApiException $exception) {
            $this->assertSame('Mapping API returned a pair outside this retry.', $exception->getMessage());
        }
        $this->assertSame(0, $this->job->results()->count());
    }

    private function pairResult(array $changes = []): array
    {
        return array_replace([
            'clo_id' => 11, 'plo_id' => 21, 'processed' => true,
            'mapping_scales' => [31, 32], 'explanation' => 'Both outcomes apply ecological principles.', 'error' => null,
        ], $changes);
    }

    private function page(array $results, ?string $cursor = null, string $status = 'in_progress'): array
    {
        return [
            'job_id' => $this->job->job_id, 'course_id' => (int) $this->job->course_id,
            'program_id' => (int) $this->job->program_id, 'total_pairs' => $this->job->total_pairs,
            'status' => $status, 'pairs_ready' => true, 'results' => $results, 'next_cursor' => $cursor,
        ];
    }
}
