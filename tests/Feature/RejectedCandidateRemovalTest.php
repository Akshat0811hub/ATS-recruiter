<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateSkill;
use App\Models\Client;
use App\Models\ClientSubmission;
use App\Models\JobAssignment;
use App\Models\JobRequirement;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RejectedCandidateRemovalTest extends TestCase
{
    use RefreshDatabase;

    protected User $superAdmin;

    protected User $recruiter;

    protected User $otherRecruiter;

    protected Client $client;

    protected JobRequirement $jobA;

    protected JobRequirement $jobB;

    protected Candidate $candidate;

    protected CandidateApplication $appA;

    protected CandidateApplication $appB;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        (new DatabaseSeeder)->seedCoreFoundation();

        $this->superAdmin = User::where('email', 'admin@orbitouch-hr.com')->firstOrFail();
        $recruiterRole = Role::where('slug', 'recruiter')->firstOrFail();

        $this->recruiter = User::create([
            'employee_code' => 'ORB-REC-501',
            'role_id' => $recruiterRole->id,
            'name' => 'Recruiter Reject Test',
            'email' => 'rec501@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $this->otherRecruiter = User::create([
            'employee_code' => 'ORB-REC-502',
            'role_id' => $recruiterRole->id,
            'name' => 'Other Recruiter',
            'email' => 'rec502@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $this->client = Client::create([
            'company_name' => 'Rejection Policy Corp',
            'primary_hr_name' => 'HR Manager',
            'primary_hr_email' => 'hr@rejectionpolicy.example.com',
            'primary_hr_phone' => '9811223344',
            'status' => 'active',
            'created_by' => $this->superAdmin->id,
        ]);

        $this->jobA = JobRequirement::create([
            'client_id' => $this->client->id,
            'title' => 'Backend Engineer',
            'openings_count' => 2,
            'location' => 'Noida',
            'work_mode' => 'hybrid',
            'status' => 'active',
            'created_by' => $this->superAdmin->id,
        ]);

        $this->jobB = JobRequirement::create([
            'client_id' => $this->client->id,
            'title' => 'Full Stack Developer',
            'openings_count' => 2,
            'location' => 'Bengaluru',
            'work_mode' => 'remote',
            'status' => 'active',
            'created_by' => $this->superAdmin->id,
        ]);

        foreach ([$this->jobA, $this->jobB] as $job) {
            JobAssignment::create([
                'job_requirement_id' => $job->id,
                'recruiter_id' => $this->recruiter->id,
                'assigned_by' => $this->superAdmin->id,
                'is_primary' => true,
                'status' => 'active',
            ]);
            JobAssignment::create([
                'job_requirement_id' => $job->id,
                'recruiter_id' => $this->otherRecruiter->id,
                'assigned_by' => $this->superAdmin->id,
                'is_primary' => false,
                'status' => 'active',
            ]);
        }

        $this->candidate = Candidate::create([
            'full_name' => 'Neha Rejectable',
            'mobile_number' => '9876500111',
            'email' => 'neha.rejectable@example.com',
            'assigned_recruiter_id' => $this->recruiter->id,
            'created_by' => $this->recruiter->id,
            'current_stage' => 'interview_scheduled',
        ]);

        CandidateSkill::create([
            'candidate_id' => $this->candidate->id,
            'skill_name' => 'Laravel',
            'experience_years' => 4,
            'proficiency' => 'advanced',
        ]);

        $this->appA = CandidateApplication::create([
            'candidate_id' => $this->candidate->id,
            'job_requirement_id' => $this->jobA->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->recruiter->id,
            'pipeline_stage' => 'interview_scheduled',
        ]);

        $this->appB = CandidateApplication::create([
            'candidate_id' => $this->candidate->id,
            'job_requirement_id' => $this->jobB->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->recruiter->id,
            'pipeline_stage' => 'screened',
        ]);
    }

    public function test_rejecting_candidate_soft_removes_from_active_job_shows_in_date_filters_and_can_be_restored(): void
    {
        $this->actingAs($this->recruiter)
            ->post(route('applications.transition', $this->appA), [
                'lock_version' => $this->appA->lock_version,
                'target_stage' => 'rejected',
                'reason' => 'Notice period too long',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        // Soft-deleted (not permanently destroyed) so history & restore work seamlessly
        $this->assertSoftDeleted('candidate_applications', ['id' => $this->appA->id]);

        // Hidden from default active job board, table, and Share with Client
        $jobAResponse = $this->actingAs($this->recruiter)->get(route('jobs.show', $this->jobA))->assertOk();
        $this->assertCount(0, $jobAResponse->viewData('job')->applications);
        $this->assertCount(1, $jobAResponse->viewData('rejectedHistoryApps'));
        $jobAResponse->assertSee('Past 7 Days (Active + Rejected)');
        $jobAResponse->assertSee('Past 2 Weeks (Active + Rejected)');
        $jobAResponse->assertSee('Past 1 Month (Active + Rejected)');
        $jobAResponse->assertSee('Past 12 Months (Active + Rejected)');
        $jobAResponse->assertSee('✕ REJECTED', false);

        // Other recruiter does NOT see this recruiter's rejected candidate history
        $otherResponse = $this->actingAs($this->otherRecruiter)->get(route('jobs.show', $this->jobA))->assertOk();
        $this->assertCount(0, $otherResponse->viewData('rejectedHistoryApps'));

        $this->actingAs($this->recruiter)->get(route('jobs.table', $this->jobA))
            ->assertOk()
            ->assertDontSee('Neha Rejectable');

        $this->actingAs($this->recruiter)->get(route('jobs.share', ['job' => $this->jobA, 'status_filter' => 'all']))
            ->assertOk()
            ->assertDontSee('Neha Rejectable');

        // Candidate remains fully present in ATS Talent Pool & untouched on Job B
        $this->assertDatabaseHas('candidates', ['id' => $this->candidate->id, 'full_name' => 'Neha Rejectable']);
        $this->assertSame('screened', $this->candidate->fresh()->current_stage);
        $this->assertDatabaseHas('candidate_applications', ['id' => $this->appB->id, 'deleted_at' => null]);

        $this->actingAs($this->recruiter)->get(route('candidates.index'))
            ->assertOk()
            ->assertSee('Neha Rejectable');

        // Unauthorized recruiter cannot restore someone else's rejected application
        $this->actingAs($this->otherRecruiter)
            ->post(route('applications.restore', $this->appA))
            ->assertForbidden();

        // Authorized recruiter can restore candidate right back to their previous stage (Round 1 / interview_scheduled)
        $this->actingAs($this->recruiter)
            ->post(route('applications.restore', $this->appA))
            ->assertRedirect()
            ->assertSessionHas('success')
            ->assertSessionHas('selected_app_id', $this->appA->id);

        $restored = CandidateApplication::findOrFail($this->appA->id);
        $this->assertNull($restored->deleted_at);
        $this->assertSame('interview_scheduled', $restored->pipeline_stage);
        $this->assertTrue((bool) $restored->is_active);
    }

    public function test_rejected_candidate_can_be_re_added_to_same_job_without_conflict(): void
    {
        $this->actingAs($this->recruiter)
            ->post(route('applications.transition', $this->appA), [
                'lock_version' => $this->appA->lock_version,
                'target_stage' => 'rejected',
            ])
            ->assertRedirect();

        $this->assertSoftDeleted('candidate_applications', ['id' => $this->appA->id]);

        // Re-adding via /applications restores cleanly with zero duplicate constraint error
        $this->actingAs($this->recruiter)
            ->post(route('applications.store'), [
                'candidate_id' => $this->candidate->id,
                'job_requirement_id' => $this->jobA->id,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $readded = CandidateApplication::findOrFail($this->appA->id);
        $this->assertNull($readded->deleted_at);
        $this->assertSame('sourced', $readded->pipeline_stage);
        $this->assertTrue((bool) $readded->is_active);
    }

    public function test_client_rejection_soft_removes_from_job_while_keeping_candidate_in_ats(): void
    {
        $submission = ClientSubmission::create([
            'submission_code' => 'SUB-REJ-002',
            'candidate_application_id' => $this->appA->id,
            'candidate_id' => $this->candidate->id,
            'job_requirement_id' => $this->jobA->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->recruiter->id,
            'snapshot_candidate_name' => $this->candidate->full_name,
            'screening_summary' => 'Submitted for client decision',
            'client_decision' => 'pending',
        ]);

        $this->actingAs($this->recruiter)
            ->post(route('submissions.decision', $submission), [
                'client_decision' => 'rejected',
                'rejection_reason' => 'Not matching domain',
            ])
            ->assertRedirect();

        $this->assertSoftDeleted('candidate_applications', ['id' => $this->appA->id]);
        $this->assertDatabaseHas('candidates', ['id' => $this->candidate->id, 'full_name' => 'Neha Rejectable']);
        $this->assertDatabaseHas('candidate_applications', ['id' => $this->appB->id, 'deleted_at' => null]);
    }

    public function test_cleanup_migration_soft_deletes_existing_rejected_applications_while_keeping_candidates_in_ats(): void
    {
        $this->appA->update(['pipeline_stage' => 'rejected', 'is_active' => false]);

        $migration = require database_path('migrations/2026_12_15_120147_remove_existing_rejected_job_applications.php');
        $migration->up();

        $this->assertSoftDeleted('candidate_applications', ['id' => $this->appA->id]);
        $this->assertDatabaseHas('candidates', ['id' => $this->candidate->id, 'full_name' => 'Neha Rejectable']);
        $this->assertDatabaseHas('candidate_applications', ['id' => $this->appB->id, 'deleted_at' => null]);
    }

    public function test_topbar_shows_last_2_days_candidate_history_to_admin_only(): void
    {
        ActivityLog::create([
            'user_id' => $this->recruiter->id,
            'subject_type' => Candidate::class,
            'subject_id' => $this->candidate->id,
            'event' => 'stage_changed',
            'title' => 'Moved to Round 2 Today',
            'description' => 'Cleared Round 1 technical discussion',
            'created_at' => now()->subHours(6),
        ]);

        ActivityLog::create([
            'user_id' => $this->recruiter->id,
            'subject_type' => Candidate::class,
            'subject_id' => $this->candidate->id,
            'event' => 'stage_changed',
            'title' => 'Ancient 5-Day-Old Change',
            'description' => 'Should not appear in 2-day dropdown',
            'created_at' => now()->subDays(5),
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('jobs.show', $this->jobA))
            ->assertOk()
            ->assertSee('Recent History (Last 2 Days)')
            ->assertSee('Moved to Round 2 Today')
            ->assertSee('Neha Rejectable')
            ->assertDontSee('Ancient 5-Day-Old Change');

        $this->actingAs($this->recruiter)
            ->get(route('jobs.show', $this->jobA))
            ->assertOk()
            ->assertDontSee('Recent History (Last 2 Days)');
    }
}
