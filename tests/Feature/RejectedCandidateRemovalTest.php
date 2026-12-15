<?php

namespace Tests\Feature;

use App\Models\CallLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateNote;
use App\Models\CandidateSkill;
use App\Models\Client;
use App\Models\ClientSubmission;
use App\Models\CommunicationRecord;
use App\Models\InterviewRecord;
use App\Models\JobAssignment;
use App\Models\JobRequirement;
use App\Models\Role;
use App\Models\ScreeningRecord;
use App\Models\StatusHistory;
use App\Models\Task;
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

    public function test_rejecting_candidate_deletes_all_data_for_that_job_but_preserves_candidate_in_ats_and_other_jobs(): void
    {
        ScreeningRecord::create([
            'candidate_application_id' => $this->appA->id,
            'candidate_id' => $this->candidate->id,
            'job_requirement_id' => $this->jobA->id,
            'recruiter_id' => $this->recruiter->id,
            'communication_rating' => 4,
            'screening_status' => 'passed',
            'assessment_summary' => 'Passed initial screening for Job A',
        ]);

        ClientSubmission::create([
            'submission_code' => 'SUB-REJ-001',
            'candidate_application_id' => $this->appA->id,
            'candidate_id' => $this->candidate->id,
            'job_requirement_id' => $this->jobA->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->recruiter->id,
            'snapshot_candidate_name' => $this->candidate->full_name,
            'screening_summary' => 'Submitted to client for Job A',
            'client_decision' => 'pending',
        ]);

        InterviewRecord::create([
            'candidate_application_id' => $this->appA->id,
            'job_requirement_id' => $this->jobA->id,
            'client_id' => $this->client->id,
            'candidate_id' => $this->candidate->id,
            'round_number' => 1,
            'round_name' => 'Round - 1',
            'interviewer_name' => 'Tech Lead',
            'interview_date' => now()->addDay()->toDateString(),
            'interview_time' => '11:00',
            'scheduled_at' => now()->addDay()->setTime(11, 0),
            'mode' => 'video',
            'status' => 'scheduled',
            'scheduled_by' => $this->recruiter->id,
        ]);

        CallLog::create([
            'candidate_id' => $this->candidate->id,
            'job_requirement_id' => $this->jobA->id,
            'candidate_application_id' => $this->appA->id,
            'recruiter_id' => $this->recruiter->id,
            'called_at' => now(),
            'outcome' => 'connected',
            'discussion_summary' => 'Discussed Job A role',
        ]);

        Task::create([
            'title' => 'Follow up for Job A',
            'assigned_to' => $this->recruiter->id,
            'created_by' => $this->recruiter->id,
            'candidate_id' => $this->candidate->id,
            'job_requirement_id' => $this->jobA->id,
            'candidate_application_id' => $this->appA->id,
            'due_date' => now()->addDay()->toDateString(),
            'status' => 'pending',
        ]);

        $jobANote = CandidateNote::create([
            'candidate_id' => $this->candidate->id,
            'job_requirement_id' => $this->jobA->id,
            'user_id' => $this->recruiter->id,
            'note' => 'Job A specific note',
        ]);

        $generalNote = CandidateNote::create([
            'candidate_id' => $this->candidate->id,
            'job_requirement_id' => null,
            'user_id' => $this->recruiter->id,
            'note' => 'General ATS profile note',
        ]);

        CommunicationRecord::create([
            'channel' => 'email',
            'candidate_id' => $this->candidate->id,
            'client_id' => $this->client->id,
            'job_requirement_id' => $this->jobA->id,
            'user_id' => $this->recruiter->id,
            'subject' => 'Job A invite',
            'summary' => 'Sent interview invite for Job A',
        ]);

        StatusHistory::create([
            'trackable_type' => CandidateApplication::class,
            'trackable_id' => $this->appA->id,
            'from_status' => 'screened',
            'to_status' => 'interview_scheduled',
            'changed_by' => $this->recruiter->id,
            'reason' => 'Shortlisted to Round 1',
            'created_at' => now(),
        ]);

        // Reject candidate from Job A
        $this->actingAs($this->recruiter)
            ->post(route('applications.transition', $this->appA), [
                'lock_version' => $this->appA->lock_version,
                'target_stage' => 'rejected',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        // All Job A data for this candidate is completely deleted
        $this->assertDatabaseMissing('candidate_applications', ['id' => $this->appA->id]);
        $this->assertDatabaseMissing('screening_records', ['candidate_application_id' => $this->appA->id]);
        $this->assertDatabaseMissing('client_submissions', ['candidate_application_id' => $this->appA->id]);
        $this->assertDatabaseMissing('interview_records', ['candidate_application_id' => $this->appA->id]);
        $this->assertDatabaseMissing('call_logs', ['candidate_id' => $this->candidate->id, 'job_requirement_id' => $this->jobA->id]);
        $this->assertDatabaseMissing('tasks', ['candidate_id' => $this->candidate->id, 'job_requirement_id' => $this->jobA->id]);
        $this->assertDatabaseMissing('candidate_notes', ['id' => $jobANote->id]);
        $this->assertDatabaseMissing('communication_records', ['candidate_id' => $this->candidate->id, 'job_requirement_id' => $this->jobA->id]);
        $this->assertDatabaseMissing('status_history', ['trackable_type' => CandidateApplication::class, 'trackable_id' => $this->appA->id]);

        // Candidate is NO LONGER present in Job A views (tracker, table, share)
        $jobAResponse = $this->actingAs($this->recruiter)->get(route('jobs.show', $this->jobA))->assertOk();
        $this->assertCount(0, $jobAResponse->viewData('job')->applications);

        // Fresh load without the one-time flash banner contains zero mention of the rejected candidate
        $this->actingAs($this->recruiter)->get(route('jobs.show', $this->jobA))
            ->assertOk()
            ->assertDontSee('Neha Rejectable');

        $this->actingAs($this->recruiter)->get(route('jobs.table', $this->jobA))
            ->assertOk()
            ->assertDontSee('Neha Rejectable');

        $this->actingAs($this->recruiter)->get(route('jobs.share', ['job' => $this->jobA, 'status_filter' => 'all']))
            ->assertOk()
            ->assertDontSee('Neha Rejectable');

        // Candidate IS STILL present in ATS Talent Pool with skills & general notes intact
        $this->assertDatabaseHas('candidates', ['id' => $this->candidate->id, 'full_name' => 'Neha Rejectable']);
        $this->assertDatabaseHas('candidate_skills', ['candidate_id' => $this->candidate->id, 'skill_name' => 'Laravel']);
        $this->assertDatabaseHas('candidate_notes', ['id' => $generalNote->id]);
        $this->assertSame('screened', $this->candidate->fresh()->current_stage);

        $this->actingAs($this->recruiter)->get(route('candidates.index'))
            ->assertOk()
            ->assertSee('Neha Rejectable');

        $this->actingAs($this->recruiter)->get(route('candidates.show', $this->candidate))
            ->assertOk()
            ->assertSee('Neha Rejectable');

        // Candidate's application on Job B is 100% untouched
        $this->assertDatabaseHas('candidate_applications', ['id' => $this->appB->id, 'pipeline_stage' => 'screened']);
        $this->actingAs($this->recruiter)->get(route('jobs.show', $this->jobB))
            ->assertOk()
            ->assertSee('Neha Rejectable');
    }

    public function test_client_rejection_on_submission_removes_candidate_from_that_job_but_keeps_candidate_in_ats(): void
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

        $this->assertDatabaseMissing('candidate_applications', ['id' => $this->appA->id]);
        $this->assertDatabaseMissing('client_submissions', ['id' => $submission->id]);
        $this->assertDatabaseHas('candidates', ['id' => $this->candidate->id, 'full_name' => 'Neha Rejectable']);
        $this->assertDatabaseHas('candidate_applications', ['id' => $this->appB->id]);
    }

    public function test_cleanup_migration_removes_existing_rejected_applications_while_keeping_candidates_in_ats(): void
    {
        $this->appA->update(['pipeline_stage' => 'rejected', 'is_active' => false]);

        $migration = require database_path('migrations/2026_12_15_120147_remove_existing_rejected_job_applications.php');
        $migration->up();

        $this->assertDatabaseMissing('candidate_applications', ['id' => $this->appA->id]);
        $this->assertDatabaseHas('candidates', ['id' => $this->candidate->id, 'full_name' => 'Neha Rejectable']);
        $this->assertDatabaseHas('candidate_applications', ['id' => $this->appB->id]);
    }
}
