<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessMappingJob;
use App\Models\Course;
use App\Models\MappingJob;
use App\Models\Program;
use App\Services\MappingJobCreator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MappingJobController extends Controller
{
    public function __construct()
    {
        $this->middleware(['auth', 'verified']);
    }

    /** Start mapping in the background, or return the active job if it was already requested. */
    public function store(Request $request, Course $course, Program $program, MappingJobCreator $creator): JsonResponse
    {
        $this->verifyCourseAccess($request, $course, $program, [1, 2]);

        $job = DB::transaction(function () use ($request, $course, $program, $creator) {
            $job = $creator->createOrGetActive($course, $program, $request->user());

            if ($job->wasRecentlyCreated) {
                // The mapping queue uses this same database. Save its entry in this transaction
                // so a queue failure cannot leave a pending job with no worker queued for it.
                // Workers only see the queue entry once this transaction commits.
                ProcessMappingJob::dispatch($job->job_id)->beforeCommit();
            }

            return $job;
        });

        return $this->progressResponse($job, 202);
    }

    /** Queue a new job for saved failed pairs, or reuse an active retry of this same job. */
    public function retry(Request $request, Course $course, Program $program, string $jobId, MappingJobCreator $creator): JsonResponse
    {
        $this->verifyCourseAccess($request, $course, $program, [1, 2]);
        $sourceJob = MappingJob::where('course_id', $course->course_id)
            ->where('program_id', $program->program_id)
            ->where('job_id', $jobId)->firstOrFail();

        $job = DB::transaction(function () use ($request, $sourceJob, $creator) {
            $job = $creator->createRetryOrGetActive($sourceJob, $request->user());
            if ($job->wasRecentlyCreated) {
                // Save the retry and its queue entry together, just like a normal mapping job.
                // Repeated clicks return the active retry without queueing another worker.
                ProcessMappingJob::dispatch($job->job_id)->beforeCommit();
            }

            return $job;
        });

        return $this->progressResponse($job, 202);
    }

    /** Read saved progress locally. Polling this route does not send requests to AWS. */
    public function show(Request $request, Course $course, Program $program, string $jobId): JsonResponse
    {
        $this->verifyCourseAccess($request, $course, $program, [1, 2, 3]);

        $job = MappingJob::where('course_id', $course->course_id)
            ->where('program_id', $program->program_id)
            ->where('job_id', $jobId)->firstOrFail();

        return $this->progressResponse($job);
    }

    /** Use the course wizard's permissions, including elevated roles, and require a linked program. */
    private function verifyCourseAccess(Request $request, Course $course, Program $program, array $permissions): void
    {
        abort_unless(in_array($request->user()->effectivePermissionForCourse($course->course_id), $permissions, true), 403);
        abort_unless($course->programs()->whereKey($program->program_id)->exists(), 404);
    }

    /** Return only the fields the page needs to track this job, keeping its input snapshot server-side. */
    private function progressResponse(MappingJob $job, int $status = 200): JsonResponse
    {
        return response()->json($job->only([
            'job_id', 'course_id', 'program_id', 'status',
            'total_clos', 'total_plos', 'total_pairs',
            'processed_pairs', 'mapped_pairs', 'errored_pairs',
        ]) + ['can_retry' => $job->canRetryFailedPairs()], $status);
    }
}
