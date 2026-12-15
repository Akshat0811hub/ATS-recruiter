<?php

namespace Tests\Feature;

use App\Models\AtsNotification;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Client;
use App\Models\ClientSubmission;
use App\Models\JobAssignment;
use App\Models\JobRequirement;
use App\Models\Role;
use App\Models\StatusHistory;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CandidateTransferTest extends TestCase
{
    use RefreshDatabase;

    protected User $superAdmin;

    protected User $teamLeader;

    protected User $manager;

    protected User $recruiter;

    protected User $outsideRecruiter;

    protected User $clientUser;

    protected Client $client;

    protected JobRequirement $job;

    protected Candidate $candidate;

    protected CandidateApplication $application;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        (new DatabaseSeeder)->seedCoreFoundation();

        $this->superAdmin = User::where('email', 'admin@orbitouch-hr.com')->firstOrFail();
        $tlRole = Role::where('slug', 'team_leader')->firstOrFail();
        $managerRole = Role::where('slug', 'manager')->firstOrFail();
        $recruiterRole = Role::where('slug', 'recruiter')->firstOrFail();
        $clientRole = Role::where('slug', 'client')->firstOrFail();

        $this->teamLeader = User::create([
            'employee_code' => 'ORB-TL-401',
            'role_id' => $tlRole->id,
            'name' => 'TL One',
            'email' => 'tl401@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $this->manager = User::create([
            'employee_code' => 'ORB-MGR-401',
            'role_id' => $managerRole->id,
            'name' => 'Manager One',
            'email' => 'mgr401@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $this->recruiter = User::create([
            'employee_code' => 'ORB-REC-401',
            'role_id' => $recruiterRole->id,
            'reporting_manager_id' => $this->teamLeader->id,
            'name' => 'Team Recruiter',
            'email' => 'rec401@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $this->outsideRecruiter = User::create([
            'employee_code' => 'ORB-REC-402',
            'role_id' => $recruiterRole->id,
            'name' => 'Outside Recruiter',
            'email' => 'rec402@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $this->client = Client::create([
            'company_name' => 'Transfer Test Corp',
            'primary_hr_name' => 'Transfer HR Contact',
            'primary_hr_email' => 'hr@transfertest.example.com',
            'primary_hr_phone' => '9811000000',
            'status' => 'active',
            'created_by' => $this->superAdmin->id,
        ]);

        $this->clientUser = User::create([
            'employee_code' => 'CLT-USR-401',
            'role_id' => $clientRole->id,
            'client_id' => $this->client->id,
            'name' => 'Client HR',
            'email' => 'client401@transfertest.example.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $this->job = JobRequirement::create([
            'client_id' => $this->client->id,
            'title' => 'Senior Laravel Engineer',
            'openings_count' => 2,
            'location' => 'Noida',
            'work_mode' => 'hybrid',
            'status' => 'active',
            'created_by' => $this->teamLeader->id,
        ]);

        JobAssignment::create([
            'job_requirement_id' => $this->job->id,
            'recruiter_id' => $this->teamLeader->id,
            'assigned_by' => $this->superAdmin->id,
            'is_primary' => true,
            'status' => 'active',
        ]);

        JobAssignment::create([
            'job_requirement_id' => $this->job->id,
            'recruiter_id' => $this->recruiter->id,
            'assigned_by' => $this->teamLeader->id,
            'is_primary' => false,
            'status' => 'active',
        ]);

        JobAssignment::create([
            'job_requirement_id' => $this->job->id,
            'recruiter_id' => $this->manager->id,
            'assigned_by' => $this->superAdmin->id,
            'is_primary' => false,
            'status' => 'active',
        ]);

        $this->candidate = Candidate::create([
            'full_name' => 'Aarav Transferable',
            'mobile_number' => '9811001122',
            'email' => 'aarav.transfer@example.com',
            'assigned_recruiter_id' => $this->teamLeader->id,
            'created_by' => $this->teamLeader->id,
        ]);

        $this->application = CandidateApplication::create([
            'candidate_id' => $this->candidate->id,
            'job_requirement_id' => $this->job->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->teamLeader->id,
            'pipeline_stage' => 'screened',
        ]);
    }

    public function test_transfer_button_is_visible_only_to_admin_and_team_leader(): void
    {
        $this->actingAs($this->superAdmin)
            ->get(route('jobs.show', $this->job))
            ->assertOk()
            ->assertSee('⇄ TRANSFER', false);

        $this->actingAs($this->teamLeader)
            ->get(route('jobs.show', $this->job))
            ->assertOk()
            ->assertSee('⇄ TRANSFER', false);

        $this->actingAs($this->recruiter)
            ->get(route('jobs.show', $this->job))
            ->assertOk()
            ->assertDontSee('⇄ TRANSFER', false);

        $this->actingAs($this->manager)
            ->get(route('jobs.show', $this->job))
            ->assertOk()
            ->assertDontSee('⇄ TRANSFER', false);
    }

    public function test_team_leader_can_transfer_candidate_to_any_active_member_and_recipient_gets_job_access(): void
    {
        $this->actingAs($this->teamLeader)
            ->post(route('applications.transfer', $this->application), [
                'target_user_id' => $this->outsideRecruiter->id,
                'reason' => 'Please take over interview coordination',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->application->refresh();
        $this->candidate->refresh();

        $this->assertSame($this->outsideRecruiter->id, $this->application->recruiter_id);
        $this->assertSame($this->outsideRecruiter->id, $this->candidate->assigned_recruiter_id);

        $this->assertDatabaseHas('job_assignments', [
            'job_requirement_id' => $this->job->id,
            'recruiter_id' => $this->outsideRecruiter->id,
            'status' => 'active',
        ]);

        $this->assertTrue(
            StatusHistory::where('trackable_id', $this->application->id)
                ->where('reason', 'like', '%Transferred from TL One to Outside Recruiter%')
                ->exists()
        );

        $this->assertTrue(
            AtsNotification::where('notifiable_id', $this->outsideRecruiter->id)
                ->where('category', 'candidate_transferred')
                ->exists()
        );

        // Recipient can now immediately open the job tracker and see the transferred candidate
        $this->actingAs($this->outsideRecruiter)
            ->get(route('jobs.show', $this->job))
            ->assertOk()
            ->assertSee('Aarav Transferable');
    }

    public function test_super_admin_transfer_updates_linked_submission_ownership(): void
    {
        $submission = ClientSubmission::create([
            'submission_code' => 'SUB-TRF-001',
            'candidate_application_id' => $this->application->id,
            'candidate_id' => $this->candidate->id,
            'job_requirement_id' => $this->job->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->teamLeader->id,
            'snapshot_candidate_name' => $this->candidate->full_name,
            'screening_summary' => 'Screened and ready for client review.',
            'client_decision' => 'pending',
        ]);

        $this->actingAs($this->superAdmin)
            ->post(route('applications.transfer', $this->application), [
                'target_user_id' => $this->recruiter->id,
                'reason' => 'Reassigning client follow-up',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame($this->recruiter->id, $this->application->fresh()->recruiter_id);
        $this->assertSame($this->recruiter->id, $submission->fresh()->recruiter_id);
    }

    public function test_recruiter_manager_and_client_cannot_transfer_candidates(): void
    {
        $this->actingAs($this->recruiter)
            ->post(route('applications.transfer', $this->application), [
                'target_user_id' => $this->outsideRecruiter->id,
            ])
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->post(route('applications.transfer', $this->application), [
                'target_user_id' => $this->outsideRecruiter->id,
            ])
            ->assertForbidden();

        $this->actingAs($this->clientUser)
            ->post(route('applications.transfer', $this->application), [
                'target_user_id' => $this->outsideRecruiter->id,
            ])
            ->assertForbidden();

        $this->assertSame($this->teamLeader->id, $this->application->fresh()->recruiter_id);
    }

    public function test_cannot_transfer_to_client_user_or_same_current_owner(): void
    {
        $this->actingAs($this->superAdmin)
            ->post(route('applications.transfer', $this->application), [
                'target_user_id' => $this->clientUser->id,
            ])
            ->assertSessionHasErrors('target_user_id');

        $this->actingAs($this->superAdmin)
            ->post(route('applications.transfer', $this->application), [
                'target_user_id' => $this->teamLeader->id,
            ])
            ->assertSessionHasErrors('target_user_id');

        $this->assertSame($this->teamLeader->id, $this->application->fresh()->recruiter_id);
    }
}
