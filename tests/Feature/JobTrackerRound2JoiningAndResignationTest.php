<?php

namespace Tests\Feature;

use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Client;
use App\Models\ClientSubmission;
use App\Models\InterviewRoundDefinition;
use App\Models\JobAssignment;
use App\Models\JobRequirement;
use App\Models\JoiningRecord;
use App\Models\Permission;
use App\Models\Placement;
use App\Models\Role;
use App\Models\StatusHistory;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class JobTrackerRound2JoiningAndResignationTest extends TestCase
{
    use RefreshDatabase;

    protected User $superAdmin;

    protected User $recruiter;

    protected User $otherRecruiter;

    protected Client $client;

    protected JobRequirement $job;

    protected CandidateApplication $application;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        (new DatabaseSeeder)->seedCoreFoundation();

        $this->superAdmin = User::where('email', 'admin@orbitouch-hr.com')->firstOrFail();
        $recruiterRole = Role::where('slug', 'recruiter')->firstOrFail();

        $this->recruiter = User::create([
            'employee_code' => 'ORB-REC-301',
            'role_id' => $recruiterRole->id,
            'name' => 'Test Recruiter',
            'email' => 'recruiter301@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $this->otherRecruiter = User::create([
            'employee_code' => 'ORB-REC-302',
            'role_id' => $recruiterRole->id,
            'name' => 'Unassigned Recruiter',
            'email' => 'recruiter302@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $this->client = Client::create([
            'company_name' => 'RMES India Private Limited',
            'industry' => 'Finance',
            'city' => 'Mumbai',
            'primary_hr_name' => 'HR Lead',
            'primary_hr_email' => 'hr@rmes.example.com',
            'primary_hr_phone' => '9876543210',
            'account_manager_id' => $this->superAdmin->id,
            'replacement_period_days' => 90,
            'created_by' => $this->superAdmin->id,
        ]);

        $this->job = JobRequirement::create([
            'client_id' => $this->client->id,
            'title' => 'Finance Controller',
            'openings_count' => 1,
            'min_experience' => 4,
            'max_experience' => 8,
            'location' => 'Mumbai',
            'status' => 'sourcing_in_progress',
            'created_by' => $this->superAdmin->id,
        ]);

        InterviewRoundDefinition::create([
            'job_requirement_id' => $this->job->id,
            'round_number' => 1,
            'round_name' => 'Round - 1 (Virtual)',
            'interview_mode' => 'video',
            'default_duration_minutes' => 45,
        ]);

        InterviewRoundDefinition::create([
            'job_requirement_id' => $this->job->id,
            'round_number' => 2,
            'round_name' => 'Round - 2 (Final)',
            'interview_mode' => 'face_to_face',
            'default_duration_minutes' => 45,
        ]);

        JobAssignment::create([
            'job_requirement_id' => $this->job->id,
            'recruiter_id' => $this->recruiter->id,
            'status' => 'active',
        ]);

        $candidate = Candidate::create([
            'full_name' => 'Govind Bhimireddy',
            'mobile_number' => '9876501234',
            'email' => 'govind@example.com',
            'assigned_recruiter_id' => $this->recruiter->id,
        ]);

        $this->application = CandidateApplication::create([
            'candidate_id' => $candidate->id,
            'job_requirement_id' => $this->job->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->recruiter->id,
            'pipeline_stage' => 'interview_in_progress',
        ]);
    }

    public function test_tracker_displays_round_1_and_round_2_without_offered_column_and_renders_joining_and_resign_controls(): void
    {
        $response = $this->actingAs($this->recruiter)->get(route('jobs.show', $this->job));

        $response->assertOk();
        $response->assertSee('Round - 1 (Virtual)');
        $response->assertSee('Round - 2 (Final)');
        $response->assertSee('Joined');
        $response->assertDontSee('<div class="truncate text-xs font-bold text-slate-800">Offered</div>', false);
        $response->assertSee('name="final_salary"', false);
        $response->assertSee('name="joining_datetime"', false);
        $response->assertSee('name="resigned_at"', false);
        $response->assertSee('Select reason');
        $response->assertSee('Mark Resigned');
        $response->assertSee('+ Add Joining Details');
        $response->assertSee('openResignForm(selectedApp)', false);
        $response->assertSee('openJobStatusForm(selectedApp)', false);
        $response->assertSee("selectedApp.stage === 'joined' && selectedApp.column !== 'job-status'", false);
        $response->assertSee('Previous Feedbacks');
    }

    public function test_round_2_shortlist_confirms_joining_with_manual_salary_and_datetime_and_updates_vacancies(): void
    {
        $response = $this->actingAs($this->recruiter)->post(route('applications.join.store', $this->application), [
            'final_salary' => '1450000',
            'joining_datetime' => '2026-12-15T10:30',
            'remarks' => 'Offer closed smoothly after Round 2',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();
        $response->assertSessionHas('selected_app_id', $this->application->id);

        $this->application->refresh();
        $this->assertSame('joined', $this->application->pipeline_stage);
        $this->assertTrue($this->application->is_active);

        $joining = JoiningRecord::where('candidate_application_id', $this->application->id)->firstOrFail();
        $this->assertSame('joined', $joining->status);
        $this->assertEquals(1450000.0, (float) $joining->final_salary);
        $this->assertSame('2026-12-15', $joining->actual_joining_date->toDateString());
        $this->assertSame('2026-12-15 10:30:00', $joining->actual_joining_at->format('Y-m-d H:i:s'));

        $this->assertDatabaseHas('placements', [
            'candidate_application_id' => $this->application->id,
            'joining_record_id' => $joining->id,
            'status' => 'active_warranty',
        ]);

        $this->job->refresh();
        $this->assertSame(1, $this->job->joined_count);
        $this->assertSame(0, $this->job->remaining_count);
        $this->assertSame('successfully_closed', $this->job->status);

        $history = StatusHistory::where('trackable_type', CandidateApplication::class)
            ->where('trackable_id', $this->application->id)
            ->where('to_status', 'joined')
            ->latest('id')
            ->firstOrFail();
        $this->assertStringContainsString('1,450,000', (string) $history->reason);
        $this->assertStringContainsString('15 Dec 2026', (string) $history->reason);
    }

    public function test_joined_candidate_can_be_marked_resigned_with_date_reason_feedback_and_reopens_vacancy(): void
    {
        $this->actingAs($this->recruiter)->post(route('applications.join.store', $this->application), [
            'final_salary' => '1200000',
            'joining_datetime' => '2026-12-01T09:30',
            'remarks' => 'Joined on time',
        ])->assertSessionHasNoErrors();

        $resignResponse = $this->actingAs($this->recruiter)->post(route('applications.resign', $this->application), [
            'resigned_at' => '2026-12-10',
            'reason' => 'Better Opportunity / Higher Offer',
            'feedback' => 'Candidate received a counter offer from previous employer.',
        ]);

        $resignResponse->assertRedirect();
        $resignResponse->assertSessionHasNoErrors();
        $resignResponse->assertSessionHas('selected_app_id', $this->application->id);

        $this->application->refresh();
        $this->assertSame('resigned', $this->application->pipeline_stage);
        $this->assertFalse($this->application->is_active);

        $joining = JoiningRecord::where('candidate_application_id', $this->application->id)->firstOrFail();
        $this->assertSame('left_after_joining', $joining->status);
        $this->assertSame('2026-12-10', $joining->resigned_at->toDateString());
        $this->assertSame('Better Opportunity / Higher Offer', $joining->resignation_reason);
        $this->assertSame('Candidate received a counter offer from previous employer.', $joining->resignation_feedback);
        $this->assertFalse($joining->vacancy_counted);

        $placement = Placement::where('joining_record_id', $joining->id)->firstOrFail();
        $this->assertSame('replacement_triggered', $placement->status);
        $this->assertDatabaseHas('replacement_records', [
            'joining_record_id' => $joining->id,
            'exit_reason' => 'Better Opportunity / Higher Offer',
            'status' => 'open',
        ]);

        $this->job->refresh();
        $this->assertSame(0, $this->job->joined_count);
        $this->assertSame(1, $this->job->remaining_count);
        $this->assertNotSame('successfully_closed', $this->job->status);

        $history = StatusHistory::where('trackable_type', CandidateApplication::class)
            ->where('trackable_id', $this->application->id)
            ->where('to_status', 'resigned')
            ->latest('id')
            ->firstOrFail();
        $this->assertStringContainsString('Better Opportunity / Higher Offer', (string) $history->reason);
        $this->assertStringContainsString('Candidate received a counter offer', (string) $history->reason);
    }

    public function test_joining_and_resignation_validation_and_authorization_boundaries(): void
    {
        // Validation errors when required fields are omitted
        $this->actingAs($this->recruiter)
            ->post(route('applications.join.store', $this->application), [])
            ->assertSessionHasErrors(['final_salary', 'joining_datetime']);

        $this->actingAs($this->recruiter)
            ->post(route('applications.resign', $this->application), [])
            ->assertSessionHasErrors(['resigned_at', 'reason']);

        // Unassigned recruiter cannot access another recruiter's application
        $this->actingAs($this->otherRecruiter)
            ->post(route('applications.join.store', $this->application), [
                'final_salary' => '1000000',
                'joining_datetime' => '2026-12-15T10:00',
            ])
            ->assertForbidden();

        // Revoking pipeline.move blocks joining and resignation mutations
        $movePerm = Permission::where('slug', Permission::PIPELINE_MOVE)->firstOrFail();
        $this->recruiter->role->permissions()->detach($movePerm->id);
        $this->recruiter->load('role.permissions');

        $this->actingAs($this->recruiter)
            ->post(route('applications.join.store', $this->application), [
                'final_salary' => '1000000',
                'joining_datetime' => '2026-12-15T10:00',
            ])
            ->assertForbidden();

        $this->actingAs($this->recruiter)
            ->post(route('applications.resign', $this->application), [
                'resigned_at' => '2026-12-16',
                'reason' => 'Personal / Family Reasons',
            ])
            ->assertForbidden();
    }

    public function test_recruiter_dashboard_graph_counts_screening_submitted_candidates_accurately_without_double_counting(): void
    {
        // Existing $this->application is in interview_in_progress (counts as 1)
        // Add 3 more candidates moved to Screening (Client) -> submitted (total 4)
        $apps = [$this->application];
        foreach ([1, 2, 3] as $i) {
            $cand = Candidate::create([
                'full_name' => "Screening Candidate {$i}",
                'mobile_number' => "987650129{$i}",
                'email' => "screen{$i}@example.com",
                'assigned_recruiter_id' => $this->recruiter->id,
            ]);
            $apps[] = CandidateApplication::create([
                'candidate_id' => $cand->id,
                'job_requirement_id' => $this->job->id,
                'client_id' => $this->client->id,
                'recruiter_id' => $this->recruiter->id,
                'pipeline_stage' => 'submitted',
                'stage_updated_at' => now(),
            ]);
        }

        // Also record an explicit ClientSubmission for one of them -> must NOT double-count (still 4, not 5)
        ClientSubmission::create([
            'candidate_application_id' => $apps[1]->id,
            'job_requirement_id' => $this->job->id,
            'client_id' => $this->client->id,
            'candidate_id' => $apps[1]->candidate_id,
            'recruiter_id' => $this->recruiter->id,
            'snapshot_candidate_name' => 'Screening Candidate 1',
            'screening_summary' => 'Screened and submitted',
            'submitted_at' => now(),
            'client_decision' => 'pending_review',
        ]);

        $response = $this->actingAs($this->recruiter)->get(route('dashboard'));
        $response->assertOk();
        $response->assertSee('4 CVs Sent');
    }

    public function test_share_with_client_excludes_rejected_candidates_even_when_showing_all_and_blocks_sending_them(): void
    {
        $rejectedCandidate = Candidate::create([
            'full_name' => 'Rejected Candidate Hidden',
            'mobile_number' => '9876599999',
            'email' => 'rejected@example.com',
            'assigned_recruiter_id' => $this->recruiter->id,
        ]);
        $rejectedApp = CandidateApplication::create([
            'candidate_id' => $rejectedCandidate->id,
            'job_requirement_id' => $this->job->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->recruiter->id,
            'pipeline_stage' => 'rejected',
            'is_active' => false,
        ]);

        // Default Share with Client view must hide rejected candidate and show active candidate
        $this->actingAs($this->recruiter)
            ->get(route('jobs.share', $this->job))
            ->assertOk()
            ->assertSee('Govind Bhimireddy')
            ->assertDontSee('Rejected Candidate Hidden');

        // Even with status_filter=all, rejected candidate must NEVER appear in Share with Client
        $this->actingAs($this->recruiter)
            ->get(route('jobs.share', [$this->job, 'status_filter' => 'all']))
            ->assertOk()
            ->assertSee('Govind Bhimireddy')
            ->assertDontSee('Rejected Candidate Hidden');

        // Direct POST attempting to email a rejected candidate must be rejected
        $this->actingAs($this->recruiter)
            ->post(route('jobs.share.send', $this->job), [
                'application_ids' => [$rejectedApp->id],
                'to_emails' => 'client@example.com',
                'subject' => 'Profiles',
                'body' => 'Please review.',
            ])
            ->assertSessionHasErrors('application_ids');
    }

    public function test_recruiter_sees_own_dashboard_kpis_graph_and_inline_job_card_candidates_with_no_cache(): void
    {
        // Add an Open Lead for $this->recruiter and another candidate for $this->otherRecruiter
        $ownLead = Candidate::create([
            'full_name' => 'Priya Own Lead',
            'mobile_number' => '9876511111',
            'assigned_recruiter_id' => $this->recruiter->id,
        ]);
        CandidateApplication::create([
            'candidate_id' => $ownLead->id,
            'job_requirement_id' => $this->job->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->recruiter->id,
            'pipeline_stage' => 'sourced',
        ]);

        $otherCand = Candidate::create([
            'full_name' => 'Other Recruiter Secret Candidate',
            'mobile_number' => '9876522222',
            'assigned_recruiter_id' => $this->otherRecruiter->id,
        ]);
        CandidateApplication::create([
            'candidate_id' => $otherCand->id,
            'job_requirement_id' => $this->job->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->otherRecruiter->id,
            'pipeline_stage' => 'sourced',
        ]);

        // Dashboard shows graph + all 6 KPI cards + recruiter's own candidates (never other recruiter's) with no-store header
        $dash = $this->actingAs($this->recruiter)->get(route('dashboard'));
        $dash->assertOk();
        $this->assertStringContainsString('no-store', (string) $dash->headers->get('Cache-Control'));
        $dash->assertSee('# CVs Sent Timeline');
        $dash->assertSee('# Open Leads');
        $dash->assertSee('In Pipeline');
        $dash->assertSee('Internal Screening');
        $dash->assertSee('Client Acceptance %');
        $dash->assertSee('# Offered Candidates');
        $dash->assertSee('# Joinings');
        $dash->assertSee('Priya Own Lead');
        $dash->assertSee('Govind Bhimireddy');
        $dash->assertDontSee('Other Recruiter Secret Candidate');

        // Manage Job Openings card includes inline candidate preview buckets for the recruiter's own candidates only
        $jobsPage = $this->actingAs($this->recruiter)->get(route('jobs.index'));
        $jobsPage->assertOk();
        $this->assertStringContainsString('no-store', (string) $jobsPage->headers->get('Cache-Control'));
        $jobsPage->assertSee('Priya Own Lead');
        $jobsPage->assertSee('Govind Bhimireddy');
        $jobsPage->assertDontSee('Other Recruiter Secret Candidate');
    }

    public function test_candidate_can_be_moved_back_to_previous_stage_from_round_2_and_joined(): void
    {
        // Candidate accidentally shortlisted into Round 2 (interview_in_progress)
        $this->application->update(['pipeline_stage' => 'interview_in_progress']);

        $this->actingAs($this->recruiter)
            ->get(route('jobs.show', $this->job))
            ->assertOk()
            ->assertSee('← Back', false)
            ->assertSee('\u0022prev_stage\u0022:\u0022interview_scheduled\u0022', false);

        // Move back from Round 2 -> Round 1
        $this->actingAs($this->recruiter)
            ->post(route('applications.transition', $this->application), [
                'lock_version' => $this->application->fresh()->lock_version,
                'target_stage' => 'interview_scheduled',
                'reason' => 'Moved back to Round - 1',
            ])
            ->assertRedirect()
            ->assertSessionHas('selected_app_id', $this->application->id);

        $this->assertSame('interview_scheduled', $this->application->fresh()->pipeline_stage);

        // Move back from Round 1 -> Screening (Client) -> Internal Screening -> Candidate Leads
        foreach (['submitted', 'screened', 'sourced'] as $stage) {
            $this->actingAs($this->recruiter)
                ->post(route('applications.transition', $this->application), [
                    'lock_version' => $this->application->fresh()->lock_version,
                    'target_stage' => $stage,
                    'reason' => "Moved back to {$stage}",
                ])
                ->assertRedirect();

            $this->assertSame($stage, $this->application->fresh()->pipeline_stage);
        }

        // Confirm joining, then verify moving back from Joined -> Round 2 recalculates vacancies
        $this->application->update(['pipeline_stage' => 'interview_in_progress']);

        $this->actingAs($this->recruiter)
            ->post(route('applications.join.store', $this->application), [
                'final_salary' => 750000,
                'joining_datetime' => '2026-12-20T10:00',
                'remarks' => 'Joined',
            ])
            ->assertRedirect();

        $this->assertSame('joined', $this->application->fresh()->pipeline_stage);
        $this->assertSame(1, $this->job->fresh()->joined_count);

        $this->actingAs($this->recruiter)
            ->post(route('applications.transition', $this->application), [
                'lock_version' => $this->application->fresh()->lock_version,
                'target_stage' => 'interview_in_progress',
                'reason' => 'Moved back to Round - 2',
            ])
            ->assertRedirect();

        $this->assertSame('interview_in_progress', $this->application->fresh()->pipeline_stage);
        $this->assertSame('joining_pending', $this->application->fresh()->joiningRecord->status);
        $this->assertFalse((bool) $this->application->fresh()->joiningRecord->vacancy_counted);
        $this->assertSame(0, $this->job->fresh()->joined_count);
    }
}
