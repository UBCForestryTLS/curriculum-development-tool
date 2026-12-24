<?php

use App\Models\Course;
use App\Models\MappingJob;
use App\Models\MappingScale;
use App\Models\Program;
use App\Models\StandardCategory;
use App\Models\User;
use App\Services\MappingJobCreator;
use App\Services\MappingJobSuggestionApplier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(Tests\TestCase::class, DatabaseTransactions::class)->group('mapping-jobs-browser');

beforeEach(function () {
    // Use the real Laravel routes and queue, but don't run a worker or send requests to AWS.
    Http::fake();
    $this->user = User::factory()->create();
    $this->course = Course::factory()->create([
        'standard_category_id' => StandardCategory::firstOrFail()->standard_category_id,
    ]);
    $this->user->courses()->attach($this->course->course_id, ['permission' => 1]);
    $this->program = Program::create(['program' => 'Mapping browser test', 'level' => 'Undergraduate', 'status' => 0]);
    $this->course->programs()->attach($this->program->program_id);
    $this->clo = $this->course->learningOutcomes()->create(['l_outcome' => 'Apply ecological principles.']);
    $this->plos = collect(['Restore ecosystems.', 'Evaluate evidence.'])
        ->map(fn ($text) => $this->program->programLearningOutcomes()->create(['pl_outcome' => $text]));
    $this->scale = MappingScale::create([
        'title' => 'Apply', 'abbreviation' => 'USE', 'description' => 'Apply principles.', 'colour' => '#000000',
    ]);
    $this->program->mappingScaleLevels()->attach($this->scale->map_scale_id, ['position' => 1]);

    $this->suffix = $this->course->course_id.'-'.$this->program->program_id;
    $this->wizardUrl = '/courseWizard/'.$this->course->course_id.'/step5';
    $this->programToggle = '[data-bs-target="#collapseProgramAccordion'.$this->program->program_id.'"]';
    $this->cloToggle = '[data-bs-target="#collapse'.$this->program->program_id.'-'.$this->clo->l_outcome_id.'"]';
    $this->firstMapping = 'input[name="map['.$this->clo->l_outcome_id.']['.$this->plos[0]->pl_outcome_id.'][]"]';
    $this->firstSuggestion = $this->firstMapping.'[value="'.$this->scale->map_scale_id.'"] + img';
    $this->actingAs($this->user);
});

afterEach(function () {
    Http::assertNothingSent();
});

// Simulate imported results for this fixture's one CLO, then use the real suggestion applier.
// Worker behaviour is covered separately; these tests check how the page reacts to its updates.
function finishMappingBrowserJob(MappingJob $job, ?int $failedPloId = null): void
{
    $inputs = $job->input_snapshot;
    foreach ($inputs['program_learning_outcomes'] as $plo) {
        $failed = $plo['pl_outcome_id'] === $failedPloId;
        $job->results()->create([
            'clo_id' => $inputs['course_learning_outcomes'][0]['l_outcome_id'],
            'plo_id' => $plo['pl_outcome_id'], 'processed' => !$failed,
            'mapping_scales' => $failed ? [] : [$inputs['mapping_scales'][0]['map_scale_id']],
            'explanation' => $failed ? null : 'The outcomes align.',
            'error' => $failed ? 'Invalid model response.' : null,
        ]);
    }
    $errors = $failedPloId === null ? 0 : 1;
    $job->update([
        'status' => 'importing', 'processed_pairs' => $job->total_pairs - $errors,
        'mapped_pairs' => $job->total_pairs - $errors, 'errored_pairs' => $errors,
    ]);
    app(MappingJobSuggestionApplier::class)->saveSuggestions($job);
    $job->update(['status' => $errors === 0 ? 'completed' : 'failed']);
}

it('shows manual mapping and AI suggestion controls to course editors', function () {
    $this->user->courses()->updateExistingPivot($this->course->course_id, ['permission' => 2]);
    $modal = '#AiSuggestionConfirmation'.$this->course->course_id.$this->program->program_id;
    $page = visit($this->wizardUrl);
    $page->click($this->programToggle)
        ->assertVisible('[id^="buttonManualMap"]')
        ->assertVisible('form:has(#mappingOptions-'.$this->suffix.') button[type="submit"]')
        ->assertVisible('#buttonAISuggestionCenter-'.$this->suffix)
        ->click('#buttonAISuggestionCenter-'.$this->suffix)
        ->assertVisible($modal.' .btn-success')
        ->assertVisible($modal.' .btn-secondary');

    // The retry button only shows up once a pair has failed.
    $job = app(MappingJobCreator::class)->createOrGetActive($this->course, $this->program, $this->user);
    finishMappingBrowserJob($job, $this->plos[1]->pl_outcome_id);
    $page->refresh()->assertVisible('#aiRetryHeader-'.$this->suffix);
});

it('redirects course viewers to the summary without mapping controls', function () {
    $this->user->courses()->updateExistingPivot($this->course->course_id, ['permission' => 3]);

    visit($this->wizardUrl)
        ->assertRoute('courseWizard.step7', ['course' => $this->course->course_id])
        ->assertNotPresent('[id^="buttonManualMap"]')
        ->assertNotPresent('[id^="buttonAISuggestion"]')
        ->assertNotPresent('[id^="aiRetry"]');
});

it('starts mapping, follows progress and displays suggestions without selecting them', function () {
    $modal = '#AiSuggestionConfirmation'.$this->course->course_id.$this->program->program_id;
    $page = visit($this->wizardUrl);
    $page->click($this->programToggle)
        ->click('#buttonAISuggestionCenter-'.$this->suffix)
        ->assertVisible($modal)
        ->click($modal.' .btn-success')
        ->assertSeeIn('#aiStatusMessage-'.$this->suffix, '0 of 2 pairs finished');
    $job = MappingJob::sole();
    $this->assertDatabaseCount('jobs', 1);

    // Importing is still active. Don't reload before the worker has saved the suggestions.
    $job->update(['status' => 'in_progress', 'processed_pairs' => 1]);
    $page->assertSeeIn('#aiStatusMessage-'.$this->suffix, '1 of 2 pairs finished');
    $job->update(['status' => 'importing', 'processed_pairs' => 2]);
    $page->assertSeeIn('#aiStatusMessage-'.$this->suffix, 'Saving AI suggestions...');
    finishMappingBrowserJob($job);

    // With no unsaved edits, completion reloads the page and shows the saved AI icons.
    $page->assertAttribute('#mappingOptions-'.$this->suffix, 'data-mapping-job-status', 'completed')
        ->assertPresent($this->firstSuggestion)
        ->click($this->programToggle)
        ->click($this->cloToggle)
        ->assertVisible($this->firstSuggestion)
        ->assertNotChecked($this->firstMapping.'[value="'.$this->scale->map_scale_id.'"]')
        ->assertMissing('#aiRetryHeader-'.$this->suffix)
        ->assertNoJavaScriptErrors();
    // The icon explains the suggestion without selecting the checkbox beside it.
    $page->assertSee('Hover over a purple AI icon to view the explanation.')
        ->hover($this->firstSuggestion)
        ->assertSeeIn('.tooltip-inner', 'The outcomes align.')
        ->assertNotChecked($this->firstMapping.'[value="'.$this->scale->map_scale_id.'"]');
    $this->assertDatabaseCount('outcome_maps', 0);
});

it('offers an update after an outcome is added and keeps manual mappings', function () {
    $job = app(MappingJobCreator::class)->createOrGetActive($this->course, $this->program, $this->user);
    finishMappingBrowserJob($job);
    $manualMapping = [
        'l_outcome_id' => $this->clo->l_outcome_id, 'pl_outcome_id' => $this->plos[0]->pl_outcome_id, 'map_scale_id' => 0,
    ];
    DB::table('outcome_maps')->insert($manualMapping);
    $button = '#buttonAISuggestionHeader-'.$this->suffix;
    $modal = '#AiSuggestionConfirmation'.$this->course->course_id.$this->program->program_id;
    $page = visit($this->wizardUrl);
    $page->assertMissing($button);

    // Changing the inputs should offer a new job, but only queue it once the user confirms.
    $this->program->programLearningOutcomes()->create(['pl_outcome' => 'Interpret field data.']);
    $page->refresh()->assertSeeIn($button, 'Update AI Suggestions')->click($button)->assertVisible($modal);
    $this->assertDatabaseCount('jobs', 0);
    $page->click($modal.' .btn-success')->assertVisible('#aiCheckingHeader-'.$this->suffix)
        ->assertMissing($button)->assertPresent($this->firstSuggestion);
    $update = MappingJob::where('status', 'pending')->sole();
    expect($update->total_pairs)->toBe(3);
    finishMappingBrowserJob($update);

    $page->assertAttribute('#mappingOptions-'.$this->suffix, 'data-mapping-job-status', 'completed')
        ->assertMissing($button)->assertNoJavaScriptErrors();
    $this->assertDatabaseCount('outcome_map_ai_suggestions', 3);
    $this->assertDatabaseHas('outcome_maps', $manualMapping);
});

it('resumes the same job and keeps unsaved manual edits when suggestions finish', function () {
    $this->postJson(route('mapping-jobs.store', [$this->course->course_id, $this->program->program_id]))->assertStatus(202);
    $job = MappingJob::sole();
    $job->update(['status' => 'in_progress', 'processed_pairs' => 1]);

    // Coming back should read this job's progress, without submitting or queueing another job.
    $page = visit($this->wizardUrl);
    $page->click($this->programToggle)
        ->assertAttribute('#mappingOptions-'.$this->suffix, 'data-mapping-job-id', $job->job_id)
        ->assertSeeIn('#aiStatusMessage-'.$this->suffix, '1 of 2 pairs finished')
        ->click('[id="buttonManualMap['.$this->course->course_id.']['.$this->program->program_id.']"]')
        ->click($this->cloToggle)
        ->check($this->firstMapping.'[value="'.$this->scale->map_scale_id.'"]');
    finishMappingBrowserJob($job);

    // Both automatic completion and the refresh button must leave the edited checkbox alone.
    $page->assertSeeIn('#aiStatusMessage-'.$this->suffix, 'Save your unsaved changes')
        ->click('#aiRefreshHeader-'.$this->suffix)
        ->assertSeeIn('#aiStatusMessage-'.$this->suffix, 'Save your unsaved changes before reloading')
        ->assertChecked($this->firstMapping.'[value="'.$this->scale->map_scale_id.'"]');
    $this->assertDatabaseCount('outcome_maps', 0);

    // Saving the form should keep the manual choice and make the new suggestions visible.
    $page->click('form:has(#mappingOptions-'.$this->suffix.') button[type="submit"]')
        ->assertSee('Your answers have been saved successfully.')
        ->click($this->programToggle)->click($this->cloToggle)
        ->assertChecked($this->firstMapping.'[value="'.$this->scale->map_scale_id.'"]')
        ->assertVisible($this->firstSuggestion)
        ->assertNoJavaScriptErrors();
    $this->assertDatabaseCount('mapping_jobs', 1);
    $this->assertDatabaseCount('jobs', 1);
});

it('offers a failed-pair retry and follows the child job through completion', function () {
    $job = app(MappingJobCreator::class)->createOrGetActive($this->course, $this->program, $this->user);
    DB::table('outcome_maps')->insert([
        'l_outcome_id' => $this->clo->l_outcome_id, 'pl_outcome_id' => $this->plos[0]->pl_outcome_id, 'map_scale_id' => 0,
    ]);
    $page = visit($this->wizardUrl);
    $page->click($this->programToggle)->assertSeeIn('#aiStatusMessage-'.$this->suffix, '0 of 2 pairs finished');
    finishMappingBrowserJob($job, $this->plos[1]->pl_outcome_id);
    $page->assertSeeIn('#aiStatusMessage-'.$this->suffix, '1 pairs processed, 1 pair errors.')
        ->assertVisible('#aiRetryCenter-'.$this->suffix)
        ->click('#aiRetryCenter-'.$this->suffix)
        ->assertSeeIn('#aiStatusMessage-'.$this->suffix, '0 of 1 pairs finished');
    $retry = MappingJob::where('retry_of_job_id', $job->job_id)->sole();
    $page->assertAttribute('#mappingOptions-'.$this->suffix, 'data-mapping-job-id', $retry->job_id);

    // Reloading must keep following the retry, even if both jobs were created in the same second.
    $retry->forceFill(['created_at' => $job->created_at])->save();
    $page->refresh()->click($this->programToggle)
        ->assertAttribute('#mappingOptions-'.$this->suffix, 'data-mapping-job-id', $retry->job_id)
        ->assertSeeIn('#aiStatusMessage-'.$this->suffix, '0 of 1 pairs finished');
    finishMappingBrowserJob($retry);
    $page->assertAttribute('#mappingOptions-'.$this->suffix, 'data-mapping-job-status', 'completed')
        ->assertAttribute('#mappingOptions-'.$this->suffix, 'data-mapping-job-id', $retry->job_id)
        ->assertPresent('input[name="map['.$this->clo->l_outcome_id.']['.$this->plos[1]->pl_outcome_id.'][]"][value="'.$this->scale->map_scale_id.'"] + img')
        ->click($this->programToggle)->click($this->cloToggle)
        ->assertChecked($this->firstMapping.'[value="0"]')
        ->assertMissing('#aiRetryHeader-'.$this->suffix)
        ->assertNoJavaScriptErrors();

    // The retry only contains the second pair. The first pair still uses its original explanation.
    $page->hover($this->firstSuggestion)->assertSeeIn('.tooltip-inner', 'The outcomes align.');
    $page->assertMissing('#buttonAISuggestionHeader-'.$this->suffix);
    $this->course->learningOutcomes()->create(['l_outcome' => 'Identify local species.']);
    $page->refresh()->assertSeeIn('#buttonAISuggestionHeader-'.$this->suffix, 'Update AI Suggestions');

    // The retry adds the missing suggestion without replacing the original job or manual mapping.
    expect($job->fresh()->status)->toBe('failed');
    $this->assertDatabaseCount('outcome_map_ai_suggestions', 2);
    $this->assertDatabaseCount('outcome_maps', 1);
    $this->assertDatabaseCount('mapping_jobs', 2);
    $this->assertDatabaseCount('jobs', 1);
});

it('does not offer a failed-pair retry when the job stopped before all results were imported', function () {
    $job = app(MappingJobCreator::class)->createOrGetActive($this->course, $this->program, $this->user);
    $job->update(['status' => 'failed', 'processed_pairs' => 1, 'errored_pairs' => 1]);
    $job->results()->create([
        'clo_id' => $this->clo->l_outcome_id, 'plo_id' => $this->plos[1]->pl_outcome_id,
        'processed' => false, 'mapping_scales' => [], 'error' => 'Invalid model response.',
    ]);

    // The counts look finished, but one result is missing. Refresh should not expose a retry.
    $page = visit($this->wizardUrl);
    $page->click($this->programToggle)
        ->assertAttribute('#mappingOptions-'.$this->suffix, 'data-can-retry', 'false')
        ->assertMissing('#aiRetryCenter-'.$this->suffix)
        ->assertMissing('#aiCheckingCenter-'.$this->suffix)
        ->refresh()
        ->click($this->programToggle)
        ->assertMissing('#aiRetryCenter-'.$this->suffix)
        ->assertNoJavaScriptErrors();
    $this->assertDatabaseCount('jobs', 0);
});
