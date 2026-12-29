<?php

namespace Tests\Feature;

use App\Models\AtsNotification;
use App\Models\CallLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Client;
use App\Models\ClientSubmission;
use App\Models\InterviewRecord;
use App\Models\JobAssignment;
use App\Models\JobRequirement;
use App\Models\JoiningRecord;
use App\Models\Organisation;
use App\Models\Permission;
use App\Models\Placement;
use App\Models\ReplacementRecord;
use App\Models\ResumeVersion;
use App\Models\Role;
use App\Models\StorageRecord;
use App\Models\SystemSetting;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use App\Services\CredentialVaultService;
use App\Services\PipelineService;
use App\Services\StorageManagementService;
use App\Services\TeamProvisioningService;
use App\Services\TwoFactorService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WorkspaceReliabilityTest extends TestCase
{
    use RefreshDatabase;

    protected User $superAdmin;

    protected User $manager;

    protected User $recruiter1;

    protected User $recruiter2;

    protected Client $clientA;

    protected Client $clientB;

    protected User $clientUserA;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        (new DatabaseSeeder)->seedCoreFoundation();

        $this->superAdmin = User::where('email', 'admin@orbitouch-hr.com')->firstOrFail();
        $managerRole = Role::where('slug', 'manager')->firstOrFail();
        $recruiterRole = Role::where('slug', 'recruiter')->firstOrFail();
        $clientRole = Role::where('slug', 'client')->firstOrFail();

        $this->manager = User::create([
            'employee_code' => 'ORB-MGR-201',
            'role_id' => $managerRole->id,
            'name' => 'Operations Manager',
            'email' => 'ops.mgr@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $team = Team::create([
            'code' => 'ORB-TM-201',
            'name' => 'Enterprise Delivery Team',
            'manager_id' => $this->manager->id,
            'is_active' => true,
        ]);

        $this->recruiter1 = User::create([
            'employee_code' => 'ORB-REC-201',
            'role_id' => $recruiterRole->id,
            'team_id' => $team->id,
            'name' => 'Priya Recruiter',
            'email' => 'priya@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $this->recruiter2 = User::create([
            'employee_code' => 'ORB-REC-202',
            'role_id' => $recruiterRole->id,
            'team_id' => $team->id,
            'name' => 'Karan Recruiter',
            'email' => 'karan@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $this->clientA = Client::create([
            'company_name' => 'Horizon Cloud Systems',
            'industry' => 'SaaS',
            'primary_hr_name' => 'Meera Iyer',
            'primary_hr_phone' => '+91 9821000111',
            'primary_hr_email' => 'meera@horizoncloud.example.com',
        ]);

        $this->clientB = Client::create([
            'company_name' => 'crestline Logistics Ltd',
            'industry' => 'Logistics',
            'primary_hr_name' => 'Rohan Desai',
            'primary_hr_phone' => '+91 9821000222',
            'primary_hr_email' => 'rohan@crestline.example.com',
        ]);

        $this->clientUserA = User::create([
            'employee_code' => 'CLT-HRZ-01',
            'role_id' => $clientRole->id,
            'client_id' => $this->clientA->id,
            'name' => 'Meera Iyer',
            'email' => 'meera@horizoncloud.example.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);
    }

    public function test_candidate_can_be_saved_updated_and_submitted_with_optional_fields_left_blank_and_defaults_to_pending_consent(): void
    {
        $job = JobRequirement::create([
            'client_id' => $this->clientA->id,
            'title' => 'Backend Laravel Engineer',
            'openings_count' => 1,
            'location' => 'Mumbai',
        ]);

        JobAssignment::create([
            'job_requirement_id' => $job->id,
            'recruiter_id' => $this->recruiter1->id,
            'assigned_by' => $this->superAdmin->id,
            'is_primary' => true,
            'status' => 'active',
        ]);

        $this->actingAs($this->recruiter1)->post('/candidates', [
            'full_name' => 'Minimal Candidate',
            'mobile_number' => '+91 9811223344',
            'email' => '',
            'current_location' => '',
            'preferred_location' => '',
            'total_experience' => '',
            'relevant_experience' => '',
            'current_ctc' => '',
            'expected_ctc' => '',
            'notice_period_days' => '',
            'job_requirement_id' => $job->id,
        ])->assertSessionHasNoErrors();

        $candidate = Candidate::where('full_name', 'Minimal Candidate')->firstOrFail();
        $this->assertNull($candidate->notice_period_days);
        $this->assertNull($candidate->current_location);
        $this->assertNull($candidate->current_ctc);
        $this->assertNull($candidate->expected_ctc);
        $this->assertSame('pending', $candidate->consent_status);
        $this->assertNull($candidate->consent_recorded_at);

        // Update candidate keeping optional fields blank and then granting consent
        $this->actingAs($this->recruiter1)->put("/candidates/{$candidate->id}", [
            'full_name' => 'Minimal Candidate Updated',
            'mobile_number' => '+91 9811223344',
            'notice_period_days' => '',
            'total_experience' => '',
            'consent_status' => 'granted',
        ])->assertSessionHasNoErrors();

        $candidate->refresh();
        $this->assertSame('Minimal Candidate Updated', $candidate->full_name);
        $this->assertNull($candidate->notice_period_days);
        $this->assertSame('granted', $candidate->consent_status);
        $this->assertNotNull($candidate->consent_recorded_at);

        // Candidate index and show pages render cleanly without "d notice" formatting glitches
        $this->actingAs($this->recruiter1)
            ->get('/candidates')
            ->assertOk()
            ->assertSee('Notice N/A');

        $this->actingAs($this->recruiter1)
            ->get("/candidates/{$candidate->id}")
            ->assertOk()
            ->assertSee('Not provided');

        // Submitting candidate with blank optional fields succeeds cleanly
        $application = CandidateApplication::where('candidate_id', $candidate->id)->firstOrFail();
        $this->actingAs($this->recruiter1)->post("/applications/{$application->id}/submit", [
            'screening_summary' => 'Strong backend fundamentals; notice period to be confirmed.',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('client_submissions', [
            'candidate_application_id' => $application->id,
            'snapshot_notice_period_days' => null,
        ]);
    }

    public function test_reports_apply_date_recruiter_client_and_job_filters_identically_to_ui_and_csv_export(): void
    {
        $jobA = JobRequirement::create([
            'client_id' => $this->clientA->id,
            'title' => 'Horizon DevOps Engineer',
            'openings_count' => 2,
            'location' => 'Mumbai',
        ]);
        $jobB = JobRequirement::create([
            'client_id' => $this->clientB->id,
            'title' => 'Crestline QA Lead',
            'openings_count' => 1,
            'location' => 'Pune',
        ]);

        $candA = Candidate::create([
            'full_name' => 'Filtered Match Candidate',
            'mobile_number' => '9870001111',
            'assigned_recruiter_id' => $this->recruiter1->id,
        ]);
        $candB = Candidate::create([
            'full_name' => 'Excluded Other Candidate',
            'mobile_number' => '9870002222',
            'assigned_recruiter_id' => $this->recruiter2->id,
        ]);

        $appA = CandidateApplication::create([
            'candidate_id' => $candA->id,
            'job_requirement_id' => $jobA->id,
            'client_id' => $this->clientA->id,
            'recruiter_id' => $this->recruiter1->id,
            'pipeline_stage' => 'submitted',
        ]);
        $appB = CandidateApplication::create([
            'candidate_id' => $candB->id,
            'job_requirement_id' => $jobB->id,
            'client_id' => $this->clientB->id,
            'recruiter_id' => $this->recruiter2->id,
            'pipeline_stage' => 'submitted',
        ]);

        ClientSubmission::create([
            'candidate_application_id' => $appA->id,
            'job_requirement_id' => $jobA->id,
            'client_id' => $this->clientA->id,
            'candidate_id' => $candA->id,
            'recruiter_id' => $this->recruiter1->id,
            'snapshot_candidate_name' => $candA->full_name,
            'screening_summary' => 'Matched filter submission',
            'client_decision' => 'shortlisted',
            'submitted_at' => '2026-06-15 10:00:00',
        ]);

        ClientSubmission::create([
            'candidate_application_id' => $appB->id,
            'job_requirement_id' => $jobB->id,
            'client_id' => $this->clientB->id,
            'candidate_id' => $candB->id,
            'recruiter_id' => $this->recruiter2->id,
            'snapshot_candidate_name' => $candB->full_name,
            'screening_summary' => 'Outside filter submission',
            'client_decision' => 'pending_review',
            'submitted_at' => '2026-05-01 10:00:00',
        ]);

        $query = [
            'report_type' => 'profile_submissions',
            'from_date' => '2026-06-01',
            'to_date' => '2026-06-30',
            'recruiter_id' => $this->recruiter1->id,
            'client_id' => $this->clientA->id,
            'job_id' => $jobA->id,
            'status' => 'shortlisted',
        ];

        $pageRes = $this->actingAs($this->manager)->get('/reports?'.http_build_query($query));
        $pageRes->assertOk()
            ->assertSee('Filtered Match Candidate')
            ->assertDontSee('Excluded Other Candidate');

        $csvRes = $this->actingAs($this->manager)->get('/reports/export?'.http_build_query($query));
        $csvRes->assertOk();
        $csvBody = $csvRes->getContent();
        $this->assertStringContainsString('Filtered Match Candidate', $csvBody);
        $this->assertStringNotContainsString('Excluded Other Candidate', $csvBody);
    }

    public function test_completing_recurring_task_multiple_times_does_not_create_duplicate_tasks(): void
    {
        $task = Task::create([
            'title' => 'Weekly Client Pipeline Sync',
            'task_type' => 'follow_up_client',
            'assigned_to' => $this->recruiter1->id,
            'created_by' => $this->recruiter1->id,
            'priority' => 'high',
            'due_date' => now()->toDateString(),
            'status' => 'pending',
            'is_recurring' => true,
            'recurrence_pattern' => 'weekly',
        ]);

        // First completion creates 1 next-occurrence task
        $this->actingAs($this->recruiter1)->post("/tasks/{$task->id}/complete")->assertRedirect();
        $this->assertEquals('completed', $task->fresh()->status);
        $this->assertEquals(2, Task::where('title', 'Weekly Client Pipeline Sync')->count());

        // Completing the same task a second and third time must NOT spawn duplicates
        $this->actingAs($this->recruiter1)->post("/tasks/{$task->id}/complete")->assertRedirect();
        $this->actingAs($this->recruiter1)->post("/tasks/{$task->id}/complete")->assertRedirect();

        $this->assertEquals(2, Task::where('title', 'Weekly Client Pipeline Sync')->count());
        $this->assertEquals(1, Task::where('title', 'Weekly Client Pipeline Sync')->where('status', 'pending')->count());
    }

    public function test_recruiter_and_client_data_access_and_resume_version_isolation(): void
    {
        $jobAssigned = JobRequirement::create([
            'client_id' => $this->clientA->id,
            'title' => 'Assigned Frontend Engineer',
            'openings_count' => 1,
            'location' => 'Mumbai',
        ]);
        JobAssignment::create([
            'job_requirement_id' => $jobAssigned->id,
            'recruiter_id' => $this->recruiter1->id,
            'assigned_by' => $this->superAdmin->id,
            'is_primary' => true,
            'status' => 'active',
        ]);

        $jobUnassigned = JobRequirement::create([
            'client_id' => $this->clientB->id,
            'title' => 'Restricted Secret Role',
            'openings_count' => 1,
            'location' => 'Bengaluru',
        ]);

        $candRec1 = Candidate::create([
            'full_name' => 'Priya Allowed Candidate',
            'mobile_number' => '9860001111',
            'assigned_recruiter_id' => $this->recruiter1->id,
        ]);
        $candRec2 = Candidate::create([
            'full_name' => 'Karan Private Candidate',
            'mobile_number' => '9860002222',
            'assigned_recruiter_id' => $this->recruiter2->id,
        ]);

        // Recruiter 1 sees allowed candidate & job, blocked from Recruiter 2's private candidate & unassigned job
        $this->actingAs($this->recruiter1)->get("/candidates/{$candRec1->id}")->assertOk();
        $this->actingAs($this->recruiter1)->get("/candidates/{$candRec2->id}")->assertForbidden();
        $this->actingAs($this->recruiter1)->get("/jobs/{$jobAssigned->id}")->assertOk();
        $this->actingAs($this->recruiter1)->get("/jobs/{$jobUnassigned->id}")->assertForbidden();

        // Create two resume versions on candRec1: v1 (submitted to Client A) and v2 (internal draft, NOT submitted)
        Storage::disk('local')->put('vault/resume/v1_shared.pdf', '%PDF-1.4 Shared v1');
        Storage::disk('local')->put('vault/resume/v2_internal.pdf', '%PDF-1.4 Internal v2');

        $recV1 = StorageRecord::create([
            'disk' => 'local',
            'category' => 'resume',
            'file_path' => 'vault/resume/v1_shared.pdf',
            'secure_filename' => 'v1_shared.pdf',
            'original_name' => 'v1_shared.pdf',
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size_bytes' => 18,
            'sha256_checksum' => hash('sha256', '%PDF-1.4 Shared v1'),
        ]);
        $recV2 = StorageRecord::create([
            'disk' => 'local',
            'category' => 'resume',
            'file_path' => 'vault/resume/v2_internal.pdf',
            'secure_filename' => 'v2_internal.pdf',
            'original_name' => 'v2_internal.pdf',
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size_bytes' => 20,
            'sha256_checksum' => hash('sha256', '%PDF-1.4 Internal v2'),
        ]);

        $rv1 = ResumeVersion::create([
            'candidate_id' => $candRec1->id,
            'version_number' => 1,
            'storage_record_id' => $recV1->id,
            'original_filename' => 'v1_shared.pdf',
            'mime_type' => 'application/pdf',
            'file_size_bytes' => 18,
            'sha256_checksum' => $recV1->sha256_checksum,
            'is_primary' => false,
        ]);
        ResumeVersion::create([
            'candidate_id' => $candRec1->id,
            'version_number' => 2,
            'storage_record_id' => $recV2->id,
            'original_filename' => 'v2_internal.pdf',
            'mime_type' => 'application/pdf',
            'file_size_bytes' => 20,
            'sha256_checksum' => $recV2->sha256_checksum,
            'is_primary' => true,
        ]);

        $app = CandidateApplication::create([
            'candidate_id' => $candRec1->id,
            'job_requirement_id' => $jobAssigned->id,
            'client_id' => $this->clientA->id,
            'recruiter_id' => $this->recruiter1->id,
            'pipeline_stage' => 'submitted',
        ]);

        ClientSubmission::create([
            'candidate_application_id' => $app->id,
            'job_requirement_id' => $jobAssigned->id,
            'client_id' => $this->clientA->id,
            'candidate_id' => $candRec1->id,
            'recruiter_id' => $this->recruiter1->id,
            'resume_version_id' => $rv1->id,
            'snapshot_candidate_name' => $candRec1->full_name,
            'screening_summary' => 'Shared v1 with Client A',
        ]);

        // Client A can download v1 (explicitly shared) but CANNOT download v2 (unsubmitted version)
        $this->actingAs($this->clientUserA)->get("/documents/{$recV1->id}/download")->assertOk();
        $this->actingAs($this->clientUserA)->get("/documents/{$recV2->id}/download")->assertForbidden();

        // Recruiter 2 (unassigned) cannot download candRec1's resume
        $this->actingAs($this->recruiter2)->get("/documents/{$recV1->id}/download")->assertForbidden();
    }

    public function test_csv_import_handles_bom_escaped_phones_validation_and_filtered_export(): void
    {
        $csvContent = "\xEF\xBB\xBFFull Name,Mobile Number,Email,Current Location,Total Experience,Notice Period Days,Skills\n"
            ."\"Ananya Rao\",\"'+91 9833001122\",ananya.rao@example.com,Bengaluru,5.5,30,\"Laravel, Vue\"\n"
            ."\"Bad Experience Row\",9833009999,bad@example.com,Mumbai,not_a_number,15,PHP\n";

        $file = UploadedFile::fake()->createWithContent('candidates.csv', $csvContent);

        $this->actingAs($this->manager)->post('/candidates/import', [
            '_form' => 'candidate_import',
            'import_file' => $file,
        ])->assertRedirect();

        $imported = Candidate::where('email', 'ananya.rao@example.com')->firstOrFail();
        $this->assertSame('+91 9833001122', $imported->mobile_number);
        $this->assertSame('9833001122', $imported->normalized_mobile);
        $this->assertSame('pending', $imported->consent_status);
        $this->assertNull($imported->consent_recorded_at);
        $this->assertDatabaseMissing('candidates', ['email' => 'bad@example.com']);

        // Filtered candidate export applies location filter
        Candidate::create([
            'full_name' => 'Delhi Candidate',
            'mobile_number' => '9844001122',
            'current_location' => 'Delhi',
            'assigned_recruiter_id' => $this->recruiter1->id,
        ]);

        $exportRes = $this->actingAs($this->manager)->get('/candidates/export?location=Bengaluru');
        $exportRes->assertOk();
        $this->assertStringContainsString('Ananya Rao', $exportRes->getContent());
        $this->assertStringNotContainsString('Delhi Candidate', $exportRes->getContent());
    }

    public function test_two_factor_setup_requires_code_verification_and_hides_secrets_after_activation(): void
    {
        $twoFactor = app(TwoFactorService::class);

        // Step 1: Initiate 2FA setup — must NOT enable 2FA yet
        $this->actingAs($this->manager)
            ->post('/profile/two-factor')
            ->assertRedirect();

        $this->manager->refresh();
        $this->assertFalse((bool) $this->manager->two_factor_enabled);
        $this->assertNull($this->manager->two_factor_secret);

        $pendingSecret = session('two_factor_setup_secret');
        $this->assertNotEmpty($pendingSecret);

        // Step 2: Submitting an invalid 6-digit code fails validation and keeps 2FA disabled
        $this->actingAs($this->manager)
            ->withSession(['two_factor_setup_secret' => $pendingSecret])
            ->post('/profile/two-factor/confirm', ['code' => '000000'])
            ->assertSessionHasErrors('code');

        $this->manager->refresh();
        $this->assertFalse((bool) $this->manager->two_factor_enabled);

        // Step 3: Submitting the valid TOTP code activates 2FA and flashes recovery codes once
        $validCode = $twoFactor->getCurrentTotpCode($pendingSecret);
        $confirmRes = $this->actingAs($this->manager)
            ->withSession(['two_factor_setup_secret' => $pendingSecret])
            ->post('/profile/two-factor/confirm', ['code' => $validCode]);

        $confirmRes->assertRedirect()->assertSessionHas('two_factor_recovery_codes_once');

        $this->manager->refresh();
        $this->assertTrue((bool) $this->manager->two_factor_enabled);
        $this->assertSame($pendingSecret, $this->manager->two_factor_secret);
        $this->assertNotNull($this->manager->two_factor_confirmed_at);

        $storedRecoveryCodes = json_decode((string) $this->manager->two_factor_recovery_codes, true);
        $this->assertCount(8, $storedRecoveryCodes);

        // Step 4: Immediate redirect visit shows the one-time recovery codes ONCE without exposing the secret key
        $firstVisit = $this->actingAs($this->manager)->get('/profile');

        $firstVisit->assertOk()
            ->assertSee('Active')
            ->assertSee($storedRecoveryCodes[0])
            ->assertDontSee($pendingSecret);

        // Step 5: Subsequent profile page visits must NOT leak the secret key, live TOTP code, or stored recovery codes
        $subsequentVisit = $this->actingAs($this->manager)->get('/profile');

        $subsequentVisit->assertOk()
            ->assertSee('Active')
            ->assertDontSee($pendingSecret)
            ->assertDontSee($storedRecoveryCodes[0]);
    }

    public function test_code_generation_multi_job_stage_replacement_guardrails_and_notification_deduplication(): void
    {
        $jobA = JobRequirement::create([
            'client_id' => $this->clientA->id,
            'title' => 'Principal Systems Architect',
            'openings_count' => 2,
            'location' => 'Mumbai',
        ]);
        $jobB = JobRequirement::create([
            'client_id' => $this->clientB->id,
            'title' => 'Staff Platform Lead',
            'openings_count' => 1,
            'location' => 'Pune',
        ]);

        JobAssignment::create([
            'job_requirement_id' => $jobA->id,
            'recruiter_id' => $this->recruiter1->id,
            'assigned_by' => $this->superAdmin->id,
            'is_primary' => true,
            'status' => 'active',
        ]);
        JobAssignment::create([
            'job_requirement_id' => $jobB->id,
            'recruiter_id' => $this->recruiter1->id,
            'assigned_by' => $this->superAdmin->id,
            'is_primary' => true,
            'status' => 'active',
        ]);

        $cand = Candidate::create([
            'full_name' => 'Multi Job Candidate',
            'mobile_number' => '9891001122',
            'assigned_recruiter_id' => $this->recruiter1->id,
        ]);

        $appA = CandidateApplication::create([
            'candidate_id' => $cand->id,
            'job_requirement_id' => $jobA->id,
            'client_id' => $this->clientA->id,
            'recruiter_id' => $this->recruiter1->id,
            'pipeline_stage' => 'offer_accepted',
        ]);
        $appB = CandidateApplication::create([
            'candidate_id' => $cand->id,
            'job_requirement_id' => $jobB->id,
            'client_id' => $this->clientB->id,
            'recruiter_id' => $this->recruiter1->id,
            'pipeline_stage' => 'screened',
        ]);

        // Rejecting on Job B soft-removes Job B application while preserving Candidate in ATS and active offer_accepted stage on Job A
        $this->actingAs($this->superAdmin);
        app(PipelineService::class)->transitionStage($appB, 'rejected', 'Client paused hiring');

        $this->assertSoftDeleted('candidate_applications', ['id' => $appB->id]);
        $this->assertSame('offer_accepted', $cand->fresh()->current_stage);
        $notif = AtsNotification::where('notifiable_id', $this->recruiter1->id)->where('category', 'pipeline_update')->latest()->firstOrFail();
        $this->assertSame("/candidates/{$cand->id}", $notif->action_url);
        $this->actingAs($this->recruiter1)->get($notif->action_url)->assertOk();

        // Soft-deleted rejected application is cleanly restored when re-associated instead of throwing unique constraint error
        $this->actingAs($this->recruiter1)->post('/applications', [
            'candidate_id' => $cand->id,
            'job_requirement_id' => $jobB->id,
        ])->assertSessionHasNoErrors();
        $this->assertNull($appB->fresh()->deleted_at);

        // Replacement guardrail: cannot open replacement on unjoined joining_pending record
        $pendingJoining = JoiningRecord::create([
            'candidate_application_id' => $appA->id,
            'job_requirement_id' => $jobA->id,
            'client_id' => $this->clientA->id,
            'candidate_id' => $cand->id,
            'recruiter_id' => $this->recruiter1->id,
            'expected_joining_date' => now()->addDays(5)->toDateString(),
            'status' => 'joining_pending',
        ]);

        $this->actingAs($this->superAdmin)->post("/joinings/{$pendingJoining->id}/replacement", [
            'exit_date' => now()->toDateString(),
            'exit_reason' => 'Premature attempt before joining',
        ])->assertSessionHasErrors('operation');
        $this->assertEquals(0, ReplacementRecord::count());

        // Confirm joining, then verify idempotent double-replacement & collision-free Placement codes after deletion
        $this->actingAs($this->recruiter1)->post("/joinings/{$pendingJoining->id}/confirm", [
            'actual_joining_date' => now()->toDateString(),
            'final_salary' => 2800000,
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->superAdmin)->post("/joinings/{$pendingJoining->id}/replacement", [
            'exit_date' => now()->addDays(10)->toDateString(),
            'exit_reason' => 'Relocated within warranty',
            'reopen_vacancy' => 1,
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->superAdmin)->post("/joinings/{$pendingJoining->id}/replacement", [
            'exit_date' => now()->addDays(10)->toDateString(),
            'exit_reason' => 'Duplicate click',
            'reopen_vacancy' => 1,
        ])->assertSessionHasNoErrors();

        $this->assertEquals(1, ReplacementRecord::where('joining_record_id', $pendingJoining->id)->count());

        // Storage alert deduplication: calling checkAndNotifyThresholds twice on the same day creates only 1 alert
        SystemSetting::setValue('storage_quota_bytes', 1000, 'storage', 'integer');
        StorageRecord::create([
            'disk' => 'local',
            'category' => 'resume',
            'file_path' => 'vault/resume/quota_test.pdf',
            'secure_filename' => 'quota_test.pdf',
            'original_name' => 'quota_test.pdf',
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size_bytes' => 850,
            'sha256_checksum' => hash('sha256', 'quota'),
        ]);

        $storageSvc = app(StorageManagementService::class);
        $storageSvc->checkAndNotifyThresholds();
        $storageSvc->checkAndNotifyThresholds();

        $this->assertEquals(
            1,
            AtsNotification::where('notifiable_id', $this->superAdmin->id)->where('category', 'storage_alert')->count()
        );

        // Client HR user creation requires client_id
        $clientRole = Role::where('slug', 'client')->firstOrFail();
        $this->actingAs($this->superAdmin)->post('/admin/users', [
            'name' => 'Missing Org Client User',
            'email' => 'missing.org@example.com',
            'role_id' => $clientRole->id,
        ])->assertSessionHasErrors('client_id');

        // Super Admin Encrypted Credentials Vault: captures newly added Recruiter & Client HR logins and blocks non-admins
        $recruiterRole = Role::where('slug', 'recruiter')->firstOrFail();
        $this->actingAs($this->superAdmin)->post('/admin/users', [
            'name' => 'Neha Vault Recruiter',
            'email' => 'neha.vault@orbitouch-hr.com',
            'role_id' => $recruiterRole->id,
            'password' => 'Recruiter@9988!',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->superAdmin)->post('/clients', [
            'company_name' => 'Vault Client Tech Ltd',
            'country' => 'India',
            'primary_hr_name' => 'Pooja HR',
            'primary_hr_phone' => '9812345678',
            'primary_hr_email' => 'pooja.hr@vaultclient.example.com',
            'status' => 'active',
            'placement_fee_percentage' => 8.33,
            'currency' => 'INR',
            'replacement_period_days' => 90,
            'payment_terms_days' => 30,
            'create_portal_user' => 1,
        ])->assertRedirect();

        $this->assertTrue(Storage::disk('local')->exists('vault/credentials/issued_credentials.enc'));
        $rawEncrypted = Storage::disk('local')->get('vault/credentials/issued_credentials.enc');
        $this->assertStringNotContainsString('Recruiter@9988!', (string) $rawEncrypted);

        $this->actingAs($this->manager)->get('/admin/credentials')->assertForbidden();
        $this->actingAs($this->recruiter1)->get('/admin/credentials')->assertForbidden();

        $vaultPage = $this->actingAs($this->superAdmin)->get('/admin/credentials');
        $vaultPage->assertOk()
            ->assertSee('neha.vault@orbitouch-hr.com')
            ->assertSee('Recruiter@9988!')
            ->assertSee('pooja.hr@vaultclient.example.com');

        // When user changes their own personal password on /profile, admin-issued password is cleared from vault
        $neha = User::where('email', 'neha.vault@orbitouch-hr.com')->firstOrFail();
        $this->actingAs($neha)->put('/profile', [
            'name' => 'Neha Vault Recruiter',
            'timezone' => 'Asia/Kolkata',
            'theme_preference' => 'light',
            'current_password' => 'Recruiter@9988!',
            'new_password' => 'MyPrivate@2026!',
            'new_password_confirmation' => 'MyPrivate@2026!',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->superAdmin)->get('/admin/credentials')
            ->assertOk()
            ->assertSee('Changed personally by user')
            ->assertDontSee('Recruiter@9988!')
            ->assertDontSee('MyPrivate@2026!');
    }

    public function test_tiered_auto_overflow_storage_switches_from_primary_local_to_overflow_disk_seamlessly(): void
    {
        Storage::fake('local');
        Storage::fake('overflow');

        config([
            'ats.overflow_disk' => 'overflow',
            'filesystems.disks.overflow.driver' => 'local',
        ]);

        $storageSvc = app(StorageManagementService::class);
        $baseDbBytes = (int) ($storageSvc->getStorageMetrics()['database_bytes'] ?? 0);
        $quotaBytes = max(1000, $baseDbBytes * 2);

        // Auto-Switch Threshold = 80% of quota (accounts for file-based SQLite DB bytes in CI)
        SystemSetting::setValue('storage_quota_bytes', $quotaBytes, 'storage', 'integer');
        SystemSetting::setValue('overflow_switch_percent', '80', 'storage', 'string');
        SystemSetting::setValue('overflow_storage_enabled', '1', 'storage', 'boolean');

        // File 1 (+20% of quota -> <= 70% < 80%): must save to Storage #1 ('local')
        $pdf1 = UploadedFile::fake()->createWithContent('resume_primary.pdf', str_repeat('A', (int) ($quotaBytes * 0.20)));
        $rec1 = $storageSvc->storePrivateFile($pdf1, 'resume');
        $this->assertSame('local', $rec1->disk);
        Storage::disk('local')->assertExists($rec1->file_path);

        // File 2 (+65% of quota -> >= 85% >= 80%): must automatically overflow to Storage #2 ('overflow')!
        $pdf2 = UploadedFile::fake()->createWithContent('resume_overflow.pdf', str_repeat('B', (int) ($quotaBytes * 0.65)));
        $rec2 = $storageSvc->storePrivateFile($pdf2, 'resume');
        $this->assertSame('overflow', $rec2->disk);
        Storage::disk('overflow')->assertExists($rec2->file_path);
        Storage::disk('local')->assertMissing($rec2->file_path);

        // Both Storage #1 and Storage #2 documents download seamlessly via DocumentController
        $this->actingAs($this->superAdmin)->get("/documents/{$rec1->id}/download")->assertOk();
        $this->actingAs($this->superAdmin)->get("/documents/{$rec2->id}/download")->assertOk();

        // Storage dashboard displays both tiers accurately
        $this->actingAs($this->superAdmin)->get('/admin/storage')
            ->assertOk()
            ->assertSee('Storage #1 · Hostinger')
            ->assertSee('Storage #2 · Overflow');

        // Verify Super Admin UI form saves encrypted S3/R2 credentials & AWS SigV4 adapter works end-to-end
        Http::fake([
            'https://test-account.r2.cloudflarestorage.com/*' => Http::response('MOCK-R2-PDF-BODY', 200, [
                'Content-Type' => 'application/pdf',
                'Content-Length' => '16',
            ]),
        ]);

        Storage::forgetDisk('overflow');
        config(['filesystems.disks.overflow.driver' => 's3_compatible']);

        $this->actingAs($this->superAdmin)->post('/admin/storage/overflow', [
            'overflow_switch_percent' => 75,
            'endpoint' => 'https://test-account.r2.cloudflarestorage.com',
            'bucket' => 'orbitouch-ats-overflow',
            'region' => 'auto',
            'key' => 'R2ACCESSKEY12345',
            'secret' => 'R2SECRETKEY67890ABCDEF',
        ])->assertSessionHasNoErrors();

        $rawCredSetting = (string) SystemSetting::where('key', 'overflow_s3_credentials')->value('value');
        $this->assertStringNotContainsString('R2SECRETKEY67890ABCDEF', $rawCredSetting);

        Storage::disk('overflow')->put('vault/resume/sigv4_check.pdf', 'MOCK-R2-PDF-BODY');
        $this->assertSame('MOCK-R2-PDF-BODY', Storage::disk('overflow')->get('vault/resume/sigv4_check.pdf'));

        Http::assertSent(function ($request) {
            return str_starts_with((string) $request->header('Authorization')[0], 'AWS4-HMAC-SHA256 Credential=R2ACCESSKEY12345/')
                && str_contains($request->url(), 'orbitouch-ats-overflow/vault/resume/sigv4_check.pdf');
        });
    }

    public function test_intellohire_part1_manage_team_job_cards_assign_all_or_selected_and_9_step_wizard(): void
    {
        // 1. Home page renders quick tiles, View As filter, CVs Sent Timeline, Scheduled Calls, Active Jobs
        $this->actingAs($this->superAdmin)
            ->get('/dashboard?recruiter_id='.$this->recruiter1->id)
            ->assertOk()
            ->assertSee('Manage Team')
            ->assertSee('Manage Job Openings')
            ->assertSee('# CVs Sent Timeline')
            ->assertSee('Scheduled Calls')
            ->assertSee('Active Jobs');

        // 2. Manage Team: Admin edits employee email, phone, role & password, and deletes an employee (while blocking self-delete)
        $tlRole = Role::where('slug', 'team_leader')->firstOrFail();
        $this->actingAs($this->superAdmin)->put("/admin/users/{$this->recruiter2->id}", [
            'name' => 'Rohan Promoted TL',
            'email' => 'rohan.tl@orbitouch-hr.com',
            'phone' => '+919988776655',
            'role_id' => $tlRole->id,
            'password' => 'NewTeamLead@2026!',
        ])->assertSessionHasNoErrors();

        $this->recruiter2->refresh();
        $this->assertSame('rohan.tl@orbitouch-hr.com', $this->recruiter2->email);
        $this->assertSame('+919988776655', $this->recruiter2->phone);
        $this->assertSame($tlRole->id, $this->recruiter2->role_id);
        $this->assertTrue(Hash::check('NewTeamLead@2026!', $this->recruiter2->password));

        // Self-delete blocked
        $this->actingAs($this->superAdmin)
            ->delete("/admin/users/{$this->superAdmin->id}")
            ->assertSessionHasErrors('user');

        // 3. 9-Step Add New Job Wizard with inline New Client creation, CTC in Lakhs, Screening Questions, Rounds, Commercials & Assign All Recruiters
        $this->actingAs($this->superAdmin)->post('/jobs', [
            'redirect_to_index' => 1,
            'client_mode' => 'new',
            'new_client_name' => 'Millennium Energy Global Pvt Ltd',
            'new_client_industry' => 'Renewable Energy',
            'new_client_city' => 'Noida',
            'title' => 'Sales Engineer & Business Development',
            'openings_count' => 3,
            'location' => 'Noida',
            'country' => 'India',
            'work_mode' => 'onsite',
            'employment_type' => 'full_time',
            'min_experience' => 2,
            'max_experience' => 5,
            'min_ctc_lakhs' => 4.5,
            'max_ctc_lakhs' => 7.5,
            'required_skills_csv' => 'B2B Sales, Solar EPC, Client Acquisition',
            'screening_questions' => [
                ['question' => 'Current & Expected CTC in LPA?', 'type' => 'text', 'mandatory' => 1],
                ['question' => 'Ready for field client meetings?', 'type' => 'boolean', 'mandatory' => 1],
            ],
            'interview_rounds' => [
                ['name' => 'Round 1: HR Screening', 'mode' => 'telephonic', 'duration' => 30],
                ['name' => 'Round 2: Sales Director F2F', 'mode' => 'face_to_face', 'duration' => 45],
            ],
            'assign_mode' => 'all',
            'submission_target' => 8,
            'hr_poc_name' => 'Karan Malhotra',
            'hr_poc_email' => 'karan.hr@millenniumenergy.example.com',
            'hr_poc_phone' => '9811223344',
            'commercial_type' => 'percentage',
            'placement_fee_percentage' => 8.33,
            'replacement_period_days' => 90,
            'payment_terms_days' => 30,
            'status' => 'assigned',
        ])->assertRedirect('/jobs');

        $wizardJob = JobRequirement::where('title', 'Sales Engineer & Business Development')->firstOrFail();
        $this->assertEquals(450000.00, (float) $wizardJob->min_salary);
        $this->assertEquals(750000.00, (float) $wizardJob->max_salary);
        $this->assertEquals(2, $wizardJob->screeningQuestions()->count());
        $this->assertEquals(2, $wizardJob->interviewRoundDefinitions()->count());
        $this->assertGreaterThanOrEqual(2, $wizardJob->activeAssignments()->count());

        // 4. Manage Job Openings Card Actions: Switch Assign Team from 'all' -> 'selected' (only recruiter1), Archive/Restore, and Delete
        $this->actingAs($this->superAdmin)->post("/jobs/{$wizardJob->id}/assign-team", [
            'assign_mode' => 'selected',
            'recruiter_ids' => [$this->recruiter1->id],
            'submission_target' => 6,
        ])->assertSessionHasNoErrors();

        $this->assertEquals(1, $wizardJob->activeAssignments()->count());
        $this->assertEquals($this->recruiter1->id, $wizardJob->activeAssignments()->firstOrFail()->recruiter_id);

        // Archive & Restore
        $this->actingAs($this->superAdmin)->post("/jobs/{$wizardJob->id}/archive")->assertSessionHasNoErrors();
        $this->assertSame('on_hold', $wizardJob->fresh()->status);
        $this->actingAs($this->superAdmin)->post("/jobs/{$wizardJob->id}/archive")->assertSessionHasNoErrors();
        $this->assertSame('assigned', $wizardJob->fresh()->status);

        // Delete Job Opening & Delete Employee
        $this->actingAs($this->superAdmin)->delete("/jobs/{$wizardJob->id}")->assertRedirect('/jobs');
        $this->assertSoftDeleted('job_requirements', ['id' => $wizardJob->id]);

        $this->actingAs($this->superAdmin)->delete("/admin/users/{$this->recruiter2->id}")->assertSessionHasNoErrors();
        $this->assertSoftDeleted('users', ['id' => $this->recruiter2->id]);
    }

    public function test_strict_file_upload_size_quota_guardrails_and_zero_overwrite_permanence_on_rerun(): void
    {
        Storage::fake('local');
        Storage::fake('overflow');

        // 1. Admin configures Max File Size = 0.5 MB (512 KB), Storage #1 = 2 GB, Storage #2 = 1 GB
        $this->actingAs($this->superAdmin)->post('/admin/storage/limits', [
            'max_file_upload_mb' => 0.5,
            'primary_quota_gb' => 2,
            'overflow_quota_gb' => 1,
        ])->assertSessionHasNoErrors();

        $storageSvc = app(StorageManagementService::class);
        $this->assertSame(512, $storageSvc->getMaxFileUploadKb());

        // Oversized file (600 KB > 512 KB) is strictly blocked before writing to disk
        $oversizedPdf = UploadedFile::fake()->createWithContent('huge_resume.pdf', str_repeat('X', 600 * 1024));
        try {
            $storageSvc->storePrivateFile($oversizedPdf, 'resume');
            $this->fail('Expected RuntimeException for oversized file was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('exceeds the maximum allowed file limit', $e->getMessage());
        }

        // Valid 100 KB file succeeds
        $validPdf = UploadedFile::fake()->createWithContent('clean_resume.pdf', str_repeat('Y', 100 * 1024));
        $rec = $storageSvc->storePrivateFile($validPdf, 'resume');
        $this->assertNotNull($rec->id);

        // Hard Storage #1 + Storage #2 total cap blocks upload when both tiers are full
        config(['ats.overflow_disk' => 'overflow', 'filesystems.disks.overflow.driver' => 'local']);
        SystemSetting::setValue('overflow_storage_enabled', '1', 'storage', 'boolean');
        SystemSetting::setValue('storage_quota_bytes', '100', 'storage', 'integer');
        SystemSetting::setValue('overflow_quota_bytes', '50', 'storage', 'integer');

        $capBlockedPdf = UploadedFile::fake()->createWithContent('cap_blocked.pdf', str_repeat('Z', 200));
        try {
            $storageSvc->storePrivateFile($capBlockedPdf, 'resume');
            $this->fail('Expected RuntimeException when total Storage #1 + #2 cap is reached.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Upload blocked:', $e->getMessage());
        }

        // 2. Zero-overwrite & zero-demo-data permanence across reruns/redeploys
        $org = Organisation::firstOrFail();
        $org->update(['name' => 'OrbiTouch Custom 2036 Brand']);
        $this->superAdmin->update([
            'name' => 'Jinendra Jain',
            'email' => 'jinendra@orbitouch.in',
            'password' => Hash::make('TenYearPermanent@2036!'),
        ]);

        $recruiterRole = Role::where('slug', 'recruiter')->firstOrFail();
        $customPermId = $recruiterRole->permissions()->firstOrFail()->id;
        $recruiterRole->permissions()->sync([$customPermId]);

        $usersBefore = User::withTrashed()->count();
        $clientsBefore = Client::withTrashed()->count();
        $candidatesBefore = Candidate::withTrashed()->count();

        // Simulate production redeploy / rerun (`ats:ensure-foundation` + `seedCoreFoundation`)
        $prevEnv = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $this->artisan('ats:ensure-foundation')->assertExitCode(0);
            (new DatabaseSeeder)->run();
        } finally {
            $this->app['env'] = $prevEnv;
        }

        $this->assertSame('OrbiTouch Custom 2036 Brand', $org->fresh()->name);
        $this->assertSame('jinendra@orbitouch.in', $this->superAdmin->fresh()->email);
        $this->assertTrue(Hash::check('TenYearPermanent@2036!', $this->superAdmin->fresh()->password));
        $this->assertEquals([$customPermId], $recruiterRole->fresh()->permissions()->pluck('permissions.id')->all());
        $this->assertSame($usersBefore, User::withTrashed()->count());
        $this->assertSame($clientsBefore, Client::withTrashed()->count());
        $this->assertSame($candidatesBefore, Candidate::withTrashed()->count());
    }

    public function test_part2_recruiter_report_online_view_as_access_control_resume_parser_and_18_team_roster(): void
    {
        // 1. Recruiter Report 4 sub-tabs render cleanly
        foreach (['recruiter', 'interview', 'revenue', 'funnel'] as $tab) {
            $this->actingAs($this->superAdmin)
                ->get("/management/recruiter-performance?tab={$tab}&period=all")
                ->assertOk();
        }
        $this->actingAs($this->superAdmin)
            ->get('/management/recruiter-performance?tab=recruiter&period=all')
            ->assertSee('# CVs sent to client by Recruiter')
            ->assertSee('Candidates Source Pie Chart');

        // 2. Global View As Switcher + Online Presence Heartbeat
        $this->actingAs($this->superAdmin)
            ->post('/view-as', ['user_id' => $this->recruiter1->id])
            ->assertRedirect('/dashboard');

        $this->actingAs($this->superAdmin)
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('Viewing Portal As:')
            ->assertSee($this->recruiter1->name);

        $this->actingAs($this->superAdmin)
            ->post('/view-as/exit')
            ->assertRedirect('/dashboard');

        // 3. Settings -> Access Control + Custom Role dynamically governs who can Add Job
        $this->actingAs($this->superAdmin)
            ->get('/admin/settings?tab=access_control')
            ->assertOk()
            ->assertSee('Access Control')
            ->assertSee('Add Job')
            ->assertSee('Restrict Talent Pool');

        $this->actingAs($this->superAdmin)
            ->post('/admin/roles', ['name' => 'Senior Recruiter', 'description' => 'Senior sourcing specialist'])
            ->assertRedirect('/admin/settings?tab=access_control');
        $this->assertDatabaseHas('roles', ['slug' => 'senior_recruiter']);

        $recruiterRole = Role::where('slug', 'recruiter')->firstOrFail();

        // Initially recruiter cannot access /jobs/create (403)
        $this->actingAs($this->recruiter1)->get('/jobs/create')->assertForbidden();

        // Admin grants "Add Job" (jobs.create) to Recruiter via Access Control matrix
        $this->actingAs($this->superAdmin)->put('/admin/access-control', [
            'matrix' => [
                $recruiterRole->id => [
                    'jobs.create' => '1',
                ],
            ],
        ])->assertRedirect('/admin/settings?tab=access_control');

        $this->recruiter1->refresh();
        $this->actingAs($this->recruiter1)->get('/jobs/create')->assertOk();

        // 4. Smart Resume Auto-Parser extracts Name, Phone, Email, Current CTC, Expected CTC, Experience, Notice, Location & Skills
        $resumeContent = implode("\n", [
            'ROHIT VERMA',
            'Email: rohit.verma@example.com | Mobile: +91 98765 43210',
            'Location: Noida',
            'Total Experience: 4.5 years',
            'Current CTC: 5.5 LPA',
            'Expected CTC: 8.0 LPA',
            'Notice Period: 30 days',
            'Skills: PHP, Laravel, MySQL, B2B Sales, Excel',
        ]);
        $resumeFile = UploadedFile::fake()->createWithContent('rohit_verma_cv.txt', $resumeContent);

        $parseResp = $this->actingAs($this->recruiter1)
            ->post('/candidates/parse-resume', ['resume_file' => $resumeFile])
            ->assertOk()
            ->json('data');

        $this->assertSame('Rohit Verma', $parseResp['full_name']);
        $this->assertSame('9876543210', $parseResp['mobile_number']);
        $this->assertSame('rohit.verma@example.com', $parseResp['email']);
        $this->assertSame(550000, $parseResp['current_ctc']);
        $this->assertSame(800000, $parseResp['expected_ctc']);
        $this->assertSame(4.5, (float) $parseResp['total_experience']);
        $this->assertSame(30, $parseResp['notice_period_days']);
        $this->assertSame('Noida', $parseResp['current_location']);
        $this->assertStringContainsString('Laravel', $parseResp['skills_csv']);

        // 5. 18-Employee OrbiTouch Team Roster Provisioning (non-overwriting)
        $provisioner = app(TeamProvisioningService::class);
        $res = $provisioner->ensureCompanyTeamRoster(true);
        $this->assertSame(18, $res['created']);

        $jinendra = User::where('email', 'jinendra@orbitouch-hr.com')->firstOrFail();
        $sakshi = User::where('email', 'sakshi@orbitouch-hr.com')->firstOrFail();
        $jyoti = User::where('email', 'jyoti.shah@orbitouch-hr.com')->firstOrFail();
        $shriparna = User::where('email', 'shriparna@orbitouch-hr.com')->firstOrFail();

        $this->assertSame('super_admin', $jinendra->roleSlug());
        $this->assertSame('recruiter', $sakshi->roleSlug());
        $this->assertSame('team_leader', $jyoti->roleSlug());
        $this->assertSame('Shriparna Acharya', $shriparna->name);
        $this->assertTrue(Hash::check('Sakshi@1234', $sakshi->password));
        $this->assertTrue(Hash::check('Jyoti@1234', $jyoti->password));
        $this->assertTrue(Hash::check('Shriparna@1234', $shriparna->password));

        // Second run must touch 0 accounts even if Sakshi changed her phone
        $sakshi->update(['phone' => '9999999999']);
        $res2 = $provisioner->ensureCompanyTeamRoster(false);
        $this->assertSame(0, $res2['created']);
        $this->assertSame('9999999999', $sakshi->fresh()->phone);
    }

    public function test_live_credentials_file_auto_updates_on_new_user_and_downloads_for_admin_only(): void
    {
        $recruiterRole = Role::where('slug', 'recruiter')->firstOrFail();

        $this->actingAs($this->superAdmin)->post('/admin/users', [
            'name' => 'Riya Verma',
            'email' => 'riya.verma@orbitouch-hr.com',
            'phone' => '9811223344',
            'role_id' => $recruiterRole->id,
            'password' => 'Riya@1234',
        ])->assertRedirect();

        $csv = (string) Storage::disk('local')->get(CredentialVaultService::LIVE_CSV_PATH);
        $txt = (string) Storage::disk('local')->get(CredentialVaultService::LIVE_TXT_PATH);

        $this->assertStringContainsString('Riya Verma', $csv);
        $this->assertStringContainsString('riya.verma@orbitouch-hr.com', $csv);
        $this->assertStringNotContainsString('Riya@1234', $csv);
        $this->assertStringContainsString('Riya Verma', $txt);
        $this->assertStringContainsString('riya.verma@orbitouch-hr.com', $txt);
        $this->assertStringNotContainsString('Riya@1234', $txt);

        // Updating user email & password auto-updates the live files without exposing plaintext password
        $riya = User::where('email', 'riya.verma@orbitouch-hr.com')->firstOrFail();
        $this->actingAs($this->superAdmin)->put("/admin/users/{$riya->id}", [
            'name' => 'Riya Verma',
            'email' => 'riya.v@orbitouch-hr.com',
            'phone' => '9811223344',
            'role_id' => $recruiterRole->id,
            'password' => 'RiyaNew@5678',
        ])->assertRedirect();

        $updatedCsv = (string) Storage::disk('local')->get(CredentialVaultService::LIVE_CSV_PATH);
        $this->assertStringContainsString('riya.v@orbitouch-hr.com', $updatedCsv);
        $this->assertStringNotContainsString('RiyaNew@5678', $updatedCsv);

        // Super Admin can download both CSV and TXT live files; Recruiter gets 403
        $this->actingAs($this->superAdmin)->get('/admin/credentials/download/csv')->assertOk();
        $this->actingAs($this->superAdmin)->get('/admin/credentials/download/txt')->assertOk();
        $this->actingAs($this->recruiter1)->get('/admin/credentials/download/csv')->assertForbidden();
    }

    public function test_role_scoped_view_as_tl_recruiter_assignment_and_clean_employee_portals(): void
    {
        $tlRole = Role::where('slug', 'team_leader')->firstOrFail();
        $teamLeader = User::create([
            'employee_code' => 'ORB-TL-901',
            'organisation_id' => $this->superAdmin->organisation_id,
            'role_id' => $tlRole->id,
            'name' => 'Jyoti TL Test',
            'email' => 'jyoti.tl.test@orbitouch-hr.com',
            'password' => Hash::make('Jyoti@1234'),
            'is_active' => true,
        ]);

        // 1. Admin assigns ONLY recruiter1 under teamLeader
        $this->actingAs($this->superAdmin)
            ->post("/admin/users/{$teamLeader->id}/assign-recruiters", [
                'recruiter_ids' => [$this->recruiter1->id],
            ])
            ->assertRedirect();

        $this->assertSame($teamLeader->id, $this->recruiter1->fresh()->reporting_manager_id);
        $this->assertNull($this->recruiter2->fresh()->reporting_manager_id);

        // 2. Recruiter dashboard exposes My Recruiter Report action tile while hiding View As, Manage Team, Knowledge Center, Client Analytics & Admin Settings
        $recDash = $this->actingAs($this->recruiter1)->get('/dashboard');
        $recDash->assertOk();
        $recDash->assertSee('My Recruiter Report');
        $recDash->assertSee('action-tile group', false);
        $recDash->assertSee(route('management.recruiter-performance'), false);
        $recDash->assertDontSee('View As');
        $recDash->assertDontSee('Manage Team');
        $recDash->assertDontSee('Knowledge Center');
        $recDash->assertDontSee('Client Analytics');
        $recDash->assertDontSee('Settings &amp; Access Control', false);

        // Recruiter attempting POST /view-as is strictly forbidden
        $this->actingAs($this->recruiter1)
            ->post('/view-as', ['user_id' => $this->recruiter2->id])
            ->assertForbidden();

        // 3. Team Leader sees View As Recruiter ONLY for assigned recruiter1, NOT Manage Team or Knowledge Center
        $tlDash = $this->actingAs($teamLeader)->get('/dashboard');
        $tlDash->assertOk();
        $tlDash->assertSee('View As Recruiter');
        $tlDash->assertSee($this->recruiter1->name);
        $tlDash->assertDontSee('Manage Team');
        $tlDash->assertDontSee('Knowledge Center');

        // TL CAN switch View As assigned recruiter1
        $this->actingAs($teamLeader)
            ->post('/view-as', ['user_id' => $this->recruiter1->id])
            ->assertRedirect('/dashboard');
        $this->assertSame($this->recruiter1->id, session('view_as_user_id'));

        // TL CANNOT switch View As unassigned recruiter2 or Super Admin
        $this->actingAs($teamLeader)
            ->post('/view-as', ['user_id' => $this->recruiter2->id])
            ->assertForbidden();
        $this->actingAs($teamLeader)
            ->post('/view-as', ['user_id' => $this->superAdmin->id])
            ->assertForbidden();

        // 4. Super Admin sees full Admin portal (Manage Team, Knowledge Center, View As)
        $adminDash = $this->actingAs($this->superAdmin)->get('/dashboard');
        $adminDash->assertOk();
        $adminDash->assertSee('Manage Team');
        $adminDash->assertSee('Knowledge Center');
        $adminDash->assertSee('View As');
    }

    public function test_job_publish_with_all_recruiters_and_skip_buttons_never_throws_403(): void
    {
        // Grant jobs.create to recruiter role (matches IntelloHire default Access Control)
        $addJobPerm = Permission::where('slug', 'jobs.create')->firstOrFail();
        $this->recruiter1->role->permissions()->syncWithoutDetaching([$addJobPerm->id]);
        $this->recruiter1->load('role.permissions');

        // Wizard shows Skip Step & Skip Rest & Publish Now buttons
        $wizard = $this->actingAs($this->recruiter1)->get('/jobs/create');
        $wizard->assertOk();
        $wizard->assertSee('Skip Step');
        $wizard->assertSee('Skip Rest &amp; Publish Now', false);

        // Recruiter publishes a new job assigning ALL recruiters (including recruiter2 outside their staffIds) — must NOT 403
        $publishRes = $this->actingAs($this->recruiter1)->post('/jobs', [
            'client_mode' => 'new',
            'new_client_name' => 'Quick Publish Pvt Ltd',
            'title' => 'Operations Executive',
            'openings_count' => 2,
            'location' => 'Mumbai',
            'recruiter_ids' => [$this->recruiter1->id, $this->recruiter2->id],
            'redirect_to_index' => 1,
        ]);
        $publishRes->assertRedirect('/jobs');

        $createdJob = JobRequirement::where('title', 'Operations Executive')->firstOrFail();

        // Creator can open their own job detail page without 403
        $this->actingAs($this->recruiter1)->get("/jobs/{$createdJob->id}")->assertOk();
    }

    public function test_applicant_tracker_resume_only_auto_fetch_edit_candidate_and_clean_talent_pool_profile(): void
    {
        $job = JobRequirement::create([
            'client_id' => $this->clientA->id,
            'title' => 'Civil Engineer',
            'openings_count' => 2,
            'remaining_count' => 2,
            'min_experience' => 1,
            'location' => 'Delhi',
            'status' => 'approved',
            'created_by' => $this->superAdmin->id,
        ]);

        // 1. Job Applicant Tracker renders + Candidate drawer, Screening Feedback & Edit Candidate modal (NO empty box)
        $tracker = $this->actingAs($this->superAdmin)->get("/jobs/{$job->id}");
        $tracker->assertOk();
        $tracker->assertSee('+ Candidate');
        $tracker->assertSee('Upload Resume (Auto-Fill)');
        $tracker->assertSee('Screening Feedback');
        $tracker->assertSee('Dehradun');
        $tracker->assertDontSee('No candidate selected yet');

        // 2. Resume-only submission (name & phone left blank) auto-fetches from resume and attaches to job
        $resumeText = "Deepoo Shukla\nMobile: 8707267794\nEmail: shukladeepu2005@gmail.com\nLocation: Dehradun\nExperience: 2.5 years\nCurrent CTC: 3.11 LPA\nExpected CTC: 4.00 LPA\nNotice Period: 30 days\n";
        $resumeFile = UploadedFile::fake()->createWithContent('deepoo_shukla.txt', $resumeText);

        $this->actingAs($this->superAdmin)->post('/candidates', [
            'job_requirement_id' => $job->id,
            'quick_attach_existing' => 1,
            'source' => 'Shine',
            'resume_file' => $resumeFile,
        ])->assertRedirect();

        $deepoo = Candidate::where('email', 'shukladeepu2005@gmail.com')->firstOrFail();
        $this->assertSame('Deepoo Shukla', $deepoo->full_name);
        $this->assertSame('8707267794', $deepoo->mobile_number);
        $this->assertDatabaseHas('candidate_applications', [
            'candidate_id' => $deepoo->id,
            'job_requirement_id' => $job->id,
        ]);

        // 3. IntelloHire Edit Candidate modal saves Lakhs CTC, Hike %, Experiences, Academics, Offer & City
        $this->actingAs($this->superAdmin)->put("/candidates/{$deepoo->id}", [
            'full_name' => 'DEEPOO SHUKLA',
            'mobile_number' => '8707267794',
            'email' => 'shukladeepu2005@gmail.com',
            'current_location' => 'Dehradun',
            'preferred_location' => 'Bengaluru',
            'total_experience' => 2.0,
            'notice_period_days' => 30,
            'current_ctc_lakhs' => 3.11,
            'expected_ctc_lakhs' => 4.00,
            'hike_percent' => 29,
            'offer_in_hand' => '2.70',
            'gender' => 'Male',
            'age' => 24,
            'experiences' => [
                ['company' => 'Rohan Builders India Private Limited', 'title' => 'Civil Engineer', 'from' => '01/2022', 'until' => ''],
            ],
            'academics' => [
                ['education' => 'Diploma in Civil Engineering', 'college' => 'Handia Polytechnic', 'passing_year' => '2023'],
            ],
        ])->assertRedirect();

        $deepoo->refresh();
        $this->assertSame('Dehradun', $deepoo->current_location);
        $this->assertSame('Bengaluru', $deepoo->preferred_location);
        $this->assertEquals(311000.0, (float) $deepoo->current_ctc);
        $this->assertEquals(400000.0, (float) $deepoo->expected_ctc);
        $this->assertSame('Rohan Builders India Private Limited', $deepoo->current_employer);
        $this->assertSame('Civil Engineer', $deepoo->current_designation);
        $this->assertSame('2.70', $deepoo->custom_fields_data['offer_in_hand'] ?? null);

        // 4. Clean Talent Pool full profile hides Record Call Discussion, Recruiter Notes & Activity Timeline
        //    and exposes inline View Resume + Delete Candidate
        $profile = $this->actingAs($this->superAdmin)->get("/candidates/{$deepoo->id}");
        $profile->assertOk();
        $profile->assertSee('Edit Profile');
        $profile->assertSee('View Resume');
        $profile->assertSee('Delete Candidate');
        $profile->assertSee('Rohan Builders India Private Limited');
        $profile->assertSee('Diploma in Civil Engineering');
        $profile->assertDontSee('Record Call Discussion');
        $profile->assertDontSee('Recruiter Notes');
        $profile->assertDontSee('Activity Timeline');

        // 5. Inline resume preview serves with Content-Disposition: inline (no forced download)
        $deepoo->load('primaryResume');
        $previewRes = $this->actingAs($this->superAdmin)
            ->get("/documents/{$deepoo->primaryResume->storage_record_id}/preview");
        $previewRes->assertOk();
        $this->assertStringContainsString('inline', (string) $previewRes->headers->get('Content-Disposition'));

        // 6. Delete candidate soft-deletes cleanly
        $this->actingAs($this->superAdmin)
            ->delete("/candidates/{$deepoo->id}")
            ->assertRedirect('/candidates');
        $this->assertSoftDeleted('candidates', ['id' => $deepoo->id]);
    }

    public function test_job_table_view_customize_columns_export_and_share_with_client_email(): void
    {
        $job = JobRequirement::create([
            'client_id' => $this->clientA->id,
            'title' => 'HR Intern',
            'openings_count' => 2,
            'remaining_count' => 2,
            'min_experience' => 0,
            'location' => 'Delhi',
            'status' => 'approved',
            'created_by' => $this->superAdmin->id,
        ]);

        $cand = Candidate::create([
            'full_name' => 'ANNU',
            'mobile_number' => '9650854649',
            'email' => 'annuy1915@gmail.com',
            'current_location' => 'Delhi',
            'current_designation' => 'HR Intern',
            'current_employer' => 'Glanz Studio',
            'total_experience' => 2.0,
            'current_ctc' => 50000,
            'expected_ctc' => 60000,
            'notice_period_days' => 0,
            'assigned_recruiter_id' => $this->superAdmin->id,
            'created_by' => $this->superAdmin->id,
        ]);

        $app = CandidateApplication::create([
            'candidate_id' => $cand->id,
            'job_requirement_id' => $job->id,
            'client_id' => $this->clientA->id,
            'recruiter_id' => $this->superAdmin->id,
            'pipeline_stage' => 'sourced',
        ]);

        // 1. Table View renders with Customize Table, Share with Client & Export
        $tableRes = $this->actingAs($this->superAdmin)->get("/jobs/{$job->id}/table");
        $tableRes->assertOk();
        $tableRes->assertSee('Customize Table');
        $tableRes->assertSee('Share with Client');
        $tableRes->assertSee('ANNU');

        // 2. Customize Table shows Examples & saves custom columns
        $custRes = $this->actingAs($this->superAdmin)->get("/jobs/{$job->id}/table/customize");
        $custRes->assertOk();
        $custRes->assertSee('Serial Number');
        $custRes->assertSee('Candidate alternate mobile number');

        $this->actingAs($this->superAdmin)->post("/jobs/{$job->id}/table/customize", [
            'columns' => [
                ['name' => 'S.No', 'value' => '{{ s_no }}'],
                ['name' => 'Candidate Name', 'value' => '{{ candidate_name }}'],
                ['name' => 'Last Company', 'value' => '{{ last_company }}'],
            ],
        ])->assertRedirect("/jobs/{$job->id}/table");

        $updatedTable = $this->actingAs($this->superAdmin)->get("/jobs/{$job->id}/table");
        $updatedTable->assertSee('S.No');
        $updatedTable->assertSee('Glanz Studio');

        // 3. Export CSV uses customized columns
        $exportRes = $this->actingAs($this->superAdmin)->get("/jobs/{$job->id}/table/export");
        $exportRes->assertOk();

        // 4. Share with Client page & POST email dispatch
        $sharePage = $this->actingAs($this->superAdmin)->get("/jobs/{$job->id}/share");
        $sharePage->assertOk();
        $sharePage->assertSee('Share via Email');
        $sharePage->assertSee('Profiles || HR Intern');

        $this->actingAs($this->superAdmin)->post("/jobs/{$job->id}/share", [
            'application_ids' => [$app->id],
            'from_email' => $this->superAdmin->email,
            'to_emails' => 'client.hr@example.com',
            'cc_emails' => 'cc@example.com',
            'subject' => 'Profiles || HR Intern @ Apex',
            'body' => "Dear Sir/Ma'am,\nPlease review.\n{{recruiter_name}}",
            'attach_resumes' => 1,
        ])->assertRedirect("/jobs/{$job->id}/share");

        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'client.hr@example.com',
            'subject' => 'Profiles || HR Intern @ Apex',
        ]);
        $this->assertDatabaseHas('client_submissions', [
            'candidate_application_id' => $app->id,
            'job_requirement_id' => $job->id,
        ]);
    }

    public function test_shared_job_strictly_isolates_recruiter_a_and_recruiter_b_candidates(): void
    {
        // Admin creates 1 job and assigns BOTH recruiter1 (A) and recruiter2 (B)
        $sharedJob = JobRequirement::create([
            'client_id' => $this->clientA->id,
            'title' => 'Shared Sales Role',
            'openings_count' => 5,
            'joined_count' => 2,
            'remaining_count' => 3,
            'min_experience' => 1,
            'location' => 'Delhi',
            'status' => 'assigned',
            'created_by' => $this->superAdmin->id,
        ]);

        JobAssignment::create([
            'job_requirement_id' => $sharedJob->id,
            'recruiter_id' => $this->recruiter1->id,
            'assigned_by' => $this->superAdmin->id,
            'submission_target' => 3,
            'status' => 'active',
        ]);
        JobAssignment::create([
            'job_requirement_id' => $sharedJob->id,
            'recruiter_id' => $this->recruiter2->id,
            'assigned_by' => $this->superAdmin->id,
            'submission_target' => 20,
            'status' => 'active',
        ]);

        // Employee A adds candidate Alpha; Employee B adds candidate Beta on the SAME job
        $candA = Candidate::create([
            'full_name' => 'Alpha Candidate A',
            'mobile_number' => '9811100001',
            'assigned_recruiter_id' => $this->recruiter1->id,
            'created_by' => $this->recruiter1->id,
        ]);
        $appA = CandidateApplication::create([
            'candidate_id' => $candA->id,
            'job_requirement_id' => $sharedJob->id,
            'client_id' => $this->clientA->id,
            'recruiter_id' => $this->recruiter1->id,
            'pipeline_stage' => 'sourced',
        ]);

        $candB = Candidate::create([
            'full_name' => 'Beta Candidate B',
            'mobile_number' => '9811100002',
            'assigned_recruiter_id' => $this->recruiter2->id,
            'created_by' => $this->recruiter1->id,
            'current_location' => 'Private Candidate City',
        ]);
        $appB = CandidateApplication::create([
            'candidate_id' => $candB->id,
            'job_requirement_id' => $sharedJob->id,
            'client_id' => $this->clientA->id,
            'recruiter_id' => $this->recruiter2->id,
            'pipeline_stage' => 'sourced',
        ]);

        foreach ([$appA, $appB] as $app) {
            $references = $app->only(['job_requirement_id', 'client_id', 'candidate_id']) + [
                'candidate_application_id' => $app->id,
            ];
            InterviewRecord::create($references + [
                'round_name' => 'Management interview',
                'scheduled_by' => $this->manager->id,
                'interview_date' => today(),
                'status' => 'scheduled',
            ]);
            JoiningRecord::create($references + [
                'recruiter_id' => $this->manager->id,
                'expected_joining_date' => today(),
                'actual_joining_date' => today(),
                'status' => 'joined',
            ]);
        }

        CallLog::create([
            'candidate_id' => $candB->id,
            'candidate_application_id' => $appB->id,
            'recruiter_id' => $this->recruiter1->id,
            'outcome' => 'interested',
            'discussion_summary' => 'Other recruiter candidate discussion',
        ]);

        Task::create([
            'title' => 'Other Recruiter Candidate Follow-up',
            'assigned_to' => $this->recruiter1->id,
            'candidate_id' => $candB->id,
            'candidate_application_id' => $appB->id,
            'due_date' => today(),
        ]);

        $this->actingAs($this->recruiter1)
            ->get('/dashboard?period=all&recruiter_id='.$this->recruiter2->id)
            ->assertOk()
            ->assertSee('ALPHA CANDIDATE A')
            ->assertDontSee('BETA CANDIDATE B')
            ->assertViewHas('homeKpis', fn ($kpis) => $kpis['open_leads'] === 1 && $kpis['joinings'] === 1)
            ->assertViewHas('activeJobs', function ($jobs) use ($sharedJob) {
                $row = $jobs->getCollection()->firstWhere('id', $sharedJob->id);

                return $row
                    && (int) $row->visible_joined_count === 1
                    && (int) $row->leads_count === 1
                    && (int) $row->target_submissions_sum === 3;
            });

        $this->get('/tasks')->assertOk()->assertDontSee('Other Recruiter Candidate Follow-up');
        $this->get('/my-work')->assertOk()->assertViewHas('callsToday', 0);
        $this->get("/candidates/{$candB->id}")->assertForbidden();
        $this->get("/jobs/{$sharedJob->id}/table")->assertOk()->assertDontSee('Private Candidate City');

        // Employee A sees only their own candidate across shared job views.
        foreach (["/jobs/{$sharedJob->id}", "/jobs/{$sharedJob->id}/table", "/jobs/{$sharedJob->id}/share", '/candidates', '/pipeline', '/my-work', '/calendar'] as $url) {
            $resA = $this->actingAs($this->recruiter1)->get($url);
            $resA->assertOk();
            $resA->assertSee('Alpha Candidate A');
            $resA->assertDontSee('Beta Candidate B');
        }

        // Employee B sees ONLY Beta — NEVER Alpha
        foreach (["/jobs/{$sharedJob->id}", "/jobs/{$sharedJob->id}/table", "/jobs/{$sharedJob->id}/share", '/candidates'] as $url) {
            $resB = $this->actingAs($this->recruiter2)->get($url);
            $resB->assertOk();
            $resB->assertSee('Beta Candidate B');
            $resB->assertDontSee('Alpha Candidate A');
        }

        $this->actingAs($this->superAdmin)
            ->withSession(['view_as_user_id' => $this->recruiter1->id])
            ->get('/dashboard?period=all&recruiter_id='.$this->recruiter2->id)
            ->assertOk()
            ->assertSee('ALPHA CANDIDATE A')
            ->assertDontSee('BETA CANDIDATE B');
        $this->post('/view-as/exit')->assertRedirect('/dashboard');

        // Super Admin sees BOTH Alpha & Beta
        $resAdmin = $this->actingAs($this->superAdmin)->get("/jobs/{$sharedJob->id}");
        $resAdmin->assertOk();
        $resAdmin->assertSee('Alpha Candidate A');
        $resAdmin->assertSee('Beta Candidate B');
    }

    public function test_admin_can_manage_recruiter_dashboard_and_visual_pipeline_access(): void
    {
        $this->actingAs($this->superAdmin)->get('/admin/roles')
            ->assertOk()
            ->assertSee('View Visual Pipeline');
        $this->get('/admin/settings?tab=access_control')
            ->assertOk()
            ->assertSee('Home Dashboard & My Daily Work')
            ->assertSee('View Candidates & Applications')
            ->assertSee('View Visual Pipeline');

        $roleId = $this->recruiter1->role_id;
        $this->put('/admin/access-control', ['matrix' => [$roleId => [
            Permission::PIPELINE_VIEW => '0',
        ]]])->assertRedirect();

        $this->actingAs($this->recruiter1->fresh())->get('/pipeline')->assertForbidden();
        $this->get('/dashboard')->assertOk()->assertDontSee('Visual Pipeline');

        $this->actingAs($this->superAdmin)->put('/admin/access-control', ['matrix' => [$roleId => [
            Permission::PIPELINE_VIEW => '1',
            'dashboard.recruiter' => '0',
        ]]])->assertRedirect();

        $this->actingAs($this->recruiter1->fresh())->get('/pipeline')->assertOk();
        $this->get('/dashboard')->assertRedirect('/jobs');
        $this->get('/my-work')->assertForbidden();
    }

    public function test_job_tracker_shows_recruiter_cards_and_records_job_status_details(): void
    {
        $job = JobRequirement::create([
            'client_id' => $this->clientA->id,
            'title' => 'Tracker QA Position',
            'openings_count' => 1,
            'location' => 'Delhi',
            'status' => 'assigned',
            'created_by' => $this->superAdmin->id,
        ]);
        JobAssignment::create([
            'job_requirement_id' => $job->id,
            'recruiter_id' => $this->recruiter1->id,
            'assigned_by' => $this->superAdmin->id,
            'status' => 'active',
        ]);

        $board = route('jobs.show', $job);
        $this->actingAs($this->recruiter1)->post(route('candidates.store'), [
            'full_name' => 'Job Status Candidate',
            'mobile_number' => '9811190087',
            'job_requirement_id' => $job->id,
            'quick_attach_existing' => '1',
        ])->assertRedirect($board);

        $application = $job->applications()->sole();
        $application->update(['pipeline_stage' => 'called']);
        $statusUrl = route('applications.job-status.update', $application);

        $this->actingAs($this->superAdmin)->get($board)
            ->assertOk()
            ->assertSee('Job Status Candidate')
            ->assertSee("x-text=\"filteredByCol('leads').length\">1</span>", false);

        $this->actingAs($this->recruiter2)
            ->patchJson($statusUrl, ['in_column' => true, 'lock_version' => $application->lock_version])
            ->assertForbidden();

        $this->actingAs($this->recruiter1)
            ->patchJson($statusUrl, ['in_column' => true, 'lock_version' => $application->lock_version])
            ->assertOk()
            ->assertJsonPath('lock_version', $application->lock_version + 1);
        $application->refresh();

        $this->patchJson($statusUrl, [
            'in_column' => true,
            'lock_version' => $application->lock_version,
            'details' => ['offered_salary' => -100, 'currency' => 'INR'],
        ])->assertUnprocessable()->assertJsonValidationErrors('details.offered_salary');

        $details = [
            'offered_salary' => '850000.00',
            'currency' => 'INR',
            'offered_designation' => 'QA Analyst',
            'offer_status' => 'offer_accepted',
            'joining_date' => '2026-12-28',
            'notes' => 'Package confirmed by hiring manager',
        ];
        $this->actingAs($this->superAdmin)->from($board)->patch($statusUrl, [
            'in_column' => '1',
            'lock_version' => $application->lock_version,
            'details' => $details,
        ])->assertRedirect($board)->assertSessionHasNoErrors();

        $this->get($board)->assertOk()
            ->assertSee("x-text=\"filteredByCol('leads').length\">0</span>", false)
            ->assertSee("x-text=\"filteredByCol('job-status').length\">1</span>", false)
            ->assertSee('850000.00');
        $saved = $application->fresh()->job_status_details;
        $this->assertTrue($saved['in_column']);
        $this->assertEquals($details, array_intersect_key($saved, $details));
        $this->assertSame('called', $application->fresh()->pipeline_stage);
        $this->assertDatabaseCount('joining_records', 0);
        $this->patchJson($statusUrl, ['in_column' => false, 'lock_version' => $application->lock_version])->assertConflict();

        $this->postJson(route('applications.transition', $application), [
            'target_stage' => 'screened',
            'leave_job_status' => true,
            'lock_version' => $application->fresh()->lock_version,
        ])->assertOk();
        $application->refresh();
        $this->assertFalse($application->job_status_details['in_column']);
        $this->assertSame('850000.00', $application->job_status_details['offered_salary']);
        $this->assertSame('screened', $application->pipeline_stage);
    }

    public function test_roles_and_permissions_see_every_client_vs_individual_client_toggle(): void
    {
        // Roles & Permissions and Settings -> Access Control both expose the client visibility option
        $this->actingAs($this->superAdmin)->get('/admin/roles')
            ->assertOk()
            ->assertSee('See Every Client');
        $this->actingAs($this->superAdmin)->get('/admin/settings?tab=access_control')
            ->assertOk()
            ->assertSee('See Every Client');

        $clientUnassigned = Client::create([
            'company_name' => 'Unassigned Global Corp',
            'primary_hr_name' => 'HR Head',
            'primary_hr_email' => 'hr@unassigned.example.com',
            'primary_hr_phone' => '9800000001',
            'status' => 'active',
            'created_by' => $this->superAdmin->id,
        ]);

        // Default (unchecked = See Individual Clients Only): recruiter1 does NOT see Unassigned Global Corp
        $this->actingAs($this->recruiter1)->get('/clients')
            ->assertOk()
            ->assertDontSee('Unassigned Global Corp');

        // Grant clients.view_all (See Every Client) to recruiter role
        $viewAllPerm = Permission::where('slug', 'clients.view_all')->firstOrFail();
        $this->recruiter1->role->permissions()->syncWithoutDetaching([$viewAllPerm->id]);
        $this->recruiter1->load('role.permissions');

        // Now recruiter1 sees EVERY client including Unassigned Global Corp
        $this->actingAs($this->recruiter1)->get('/clients')
            ->assertOk()
            ->assertSee('Unassigned Global Corp');
    }

    public function test_recruiter_pipeline_stage_drag_and_drop_permission_in_roles_and_access_control(): void
    {
        // Roles & Permissions and Settings -> Access Control both expose pipeline.move
        $this->actingAs($this->superAdmin)->get('/admin/roles')
            ->assertOk()
            ->assertSee('Move Candidates Across Pipeline Stages');
        $this->actingAs($this->superAdmin)->get('/admin/settings?tab=access_control')
            ->assertOk()
            ->assertSee('Move Candidates Across Pipeline Stages (Drag &amp; Drop)', false);

        $job = JobRequirement::create([
            'client_id' => $this->clientA->id,
            'title' => 'Recruiter Drag Drop Role',
            'openings_count' => 2,
            'location' => 'Delhi',
            'status' => 'active',
        ]);
        JobAssignment::create([
            'job_requirement_id' => $job->id,
            'recruiter_id' => $this->recruiter1->id,
            'assigned_by' => $this->superAdmin->id,
            'is_primary' => true,
            'status' => 'active',
        ]);

        $candidate = Candidate::create([
            'full_name' => 'Riya DragDrop Candidate',
            'mobile_number' => '9871234567',
            'assigned_recruiter_id' => $this->recruiter1->id,
        ]);
        $application = CandidateApplication::create([
            'candidate_id' => $candidate->id,
            'job_requirement_id' => $job->id,
            'client_id' => $this->clientA->id,
            'recruiter_id' => $this->recruiter1->id,
            'pipeline_stage' => 'sourced',
        ]);

        // By default, Recruiter HAS pipeline.move authority, while job tracker cards stay non-draggable with direct Name & Email copy buttons
        $this->assertTrue($this->recruiter1->canMovePipelineStages());
        $this->actingAs($this->recruiter1)->get("/jobs/{$job->id}")
            ->assertOk()
            ->assertSee('draggable="false"', false)
            ->assertDontSee('draggable="true"', false)
            ->assertSee('copyCardText(card.full_name', false)
            ->assertSee('copyCardText(card.email', false)
            ->assertSee('canMoveStage: true', false);

        $this->actingAs($this->recruiter1)
            ->postJson("/applications/{$application->id}/transition", [
                'target_stage' => 'screened',
                'lock_version' => $application->lock_version,
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'new_stage' => 'screened',
            ]);

        $this->assertSame('screened', $application->fresh()->pipeline_stage);

        // If Admin revokes pipeline.move from Recruiter role, stage transition controls & endpoint are blocked (403)
        $movePerm = Permission::where('slug', Permission::PIPELINE_MOVE)->firstOrFail();
        $this->recruiter1->role->permissions()->detach($movePerm->id);
        $this->recruiter1->load('role.permissions');

        $this->assertFalse($this->recruiter1->canMovePipelineStages());
        $this->actingAs($this->recruiter1)->get("/jobs/{$job->id}")
            ->assertOk()
            ->assertSee('draggable="false"', false)
            ->assertSee('canMoveStage: false', false);

        $this->actingAs($this->recruiter1)
            ->postJson("/applications/{$application->id}/transition", [
                'target_stage' => 'submitted',
                'lock_version' => $application->fresh()->lock_version,
            ])
            ->assertForbidden();
    }

    public function test_shriparna_migration_updates_existing_name_email_password_and_vault(): void
    {
        $teamLeaderRole = Role::where('slug', 'team_leader')->firstOrFail();

        $legacyUser = User::create([
            'employee_code' => 'ORB-USR-777',
            'organisation_id' => $this->superAdmin->organisation_id,
            'role_id' => $teamLeaderRole->id,
            'name' => 'Shreeparna Acharya',
            'email' => 'shreeparna@orbitouch-hr.com',
            'phone' => '7827481341',
            'designation' => 'Team Leader',
            'email_verified_at' => now(),
            'password' => Hash::make('Shreeparna@1234'),
            'is_active' => true,
        ]);

        $migration = require database_path('migrations/2026_12_14_082136_update_shriparna_user_credentials.php');
        $migration->up();

        $legacyUser->refresh();

        $this->assertSame('Shriparna Acharya', $legacyUser->name);
        $this->assertSame('shriparna@orbitouch-hr.com', $legacyUser->email);
        $this->assertTrue(Hash::check('Shriparna@1234', $legacyUser->password));

        $csv = (string) Storage::disk('local')->get(CredentialVaultService::LIVE_CSV_PATH);
        $this->assertStringContainsString('Shriparna Acharya', $csv);
        $this->assertStringContainsString('shriparna@orbitouch-hr.com', $csv);
        $this->assertStringNotContainsString('Shriparna@1234', $csv);
    }

    public function test_edit_profile_modal_enforces_all_mandatory_fields_experiences_and_first_academic_entry(): void
    {
        $candidate = Candidate::create([
            'full_name' => 'Test Candidate',
            'mobile_number' => '9876543210',
            'assigned_recruiter_id' => $this->recruiter1->id,
            'created_by' => $this->recruiter1->id,
        ]);

        // 1. Default mandatory rules: Experience only requires company, title, from (NOT until / location)
        $this->actingAs($this->recruiter1)
            ->put(route('candidates.update', $candidate), [
                '_form' => 'candidate_update',
                'full_name' => 'Test Candidate',
                'mobile_number' => '9876543210',
                'experiences' => [
                    ['company' => 'Acme Corp', 'title' => '', 'from' => '', 'until' => '', 'location' => ''],
                ],
                'academics' => [
                    ['education' => '', 'college' => '', 'passing_year' => ''],
                ],
            ])
            ->assertSessionHasErrors([
                'email',
                'current_location',
                'preferred_location',
                'total_experience',
                'relevant_experience',
                'notice_period_days',
                'currency',
                'pay_duration',
                'current_ctc_lakhs',
                'hike_percent',
                'expected_ctc_lakhs',
                'experiences.0.title',
                'experiences.0.from',
                'academics.0.education',
                'academics.0.college',
                'academics.0.passing_year',
            ])
            ->assertSessionDoesntHaveErrors([
                'experiences.0.until',
                'experiences.0.location',
            ]);

        // 2. Submitting with until & location blank PASSES under defaults (with 1 mandatory academic + 1 optional add-on)
        $this->actingAs($this->recruiter1)
            ->put(route('candidates.update', $candidate), [
                '_form' => 'candidate_update',
                'full_name' => 'Sushil Kumar',
                'mobile_number' => '9015447767',
                'email' => 'skbanuj2000@gmail.com',
                'current_location' => 'New Delhi',
                'preferred_location' => 'Noida',
                'total_experience' => 2.5,
                'relevant_experience' => 2.0,
                'notice_period_days' => 30,
                'currency' => 'INR',
                'pay_duration' => 'Yearly',
                'current_ctc_lakhs' => 5.5,
                'hike_percent' => 25,
                'expected_ctc_lakhs' => 6.88,
                'experiences' => [
                    [
                        'company' => 'Ingsol LLP',
                        'title' => 'Pre-Sales Executive',
                        'from' => '2025-08',
                        'until' => '',
                        'location' => '',
                    ],
                ],
                'academics' => [
                    [
                        'education' => 'B.Tech',
                        'college' => 'Galgotias College of Engineering and Technology',
                        'passing_year' => '2024',
                    ],
                    [
                        'education' => '',
                        'college' => '',
                        'passing_year' => '',
                    ],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $candidate->refresh();
        $this->assertSame('Sushil Kumar', $candidate->full_name);
        $this->assertCount(1, $candidate->custom_fields_data['experiences'] ?? []);
        $this->assertCount(1, $candidate->custom_fields_data['academics'] ?? []);

        // 3. Only Admin sees the in-form toggle button & can update mandatory field settings
        $this->actingAs($this->recruiter1)
            ->get(route('candidates.show', $candidate))
            ->assertOk()
            ->assertDontSee('Edit Mandatory Fields');

        $this->actingAs($this->superAdmin)
            ->get(route('candidates.show', $candidate))
            ->assertOk()
            ->assertSee('Edit Mandatory Fields');

        // Recruiter is forbidden from changing mandatory settings
        $this->actingAs($this->recruiter1)
            ->putJson(route('admin.settings.candidate-edit-fields'), [
                'fields' => ['hike_percent' => false, 'exp_location' => true, 'gender' => true],
            ])
            ->assertForbidden();

        // Super Admin updates mandatory settings -> immediately enforced on all recruiters
        $this->actingAs($this->superAdmin)
            ->putJson(route('admin.settings.candidate-edit-fields'), [
                'fields' => ['hike_percent' => false, 'exp_location' => true, 'gender' => true],
            ])
            ->assertOk()
            ->assertJsonPath('fields.hike_percent', false)
            ->assertJsonPath('fields.exp_location', true)
            ->assertJsonPath('fields.gender', true);

        // Recruiter now gets validation errors on exp_location & gender, while hike_percent is optional
        $this->actingAs($this->recruiter1)
            ->put(route('candidates.update', $candidate), [
                '_form' => 'candidate_update',
                'full_name' => 'Sushil Kumar',
                'mobile_number' => '9015447767',
                'email' => 'skbanuj2000@gmail.com',
                'current_location' => 'New Delhi',
                'preferred_location' => 'Noida',
                'total_experience' => 2.5,
                'relevant_experience' => 2.0,
                'notice_period_days' => 30,
                'currency' => 'INR',
                'pay_duration' => 'Yearly',
                'current_ctc_lakhs' => 5.5,
                'expected_ctc_lakhs' => 6.88,
                'experiences' => [
                    [
                        'company' => 'Ingsol LLP',
                        'title' => 'Pre-Sales Executive',
                        'from' => '2025-08',
                        'until' => '',
                        'location' => '',
                    ],
                ],
                'academics' => [
                    [
                        'education' => 'B.Tech',
                        'college' => 'Galgotias College of Engineering and Technology',
                        'passing_year' => '2024',
                    ],
                ],
            ])
            ->assertSessionHasErrors(['experiences.0.location', 'gender'])
            ->assertSessionDoesntHaveErrors(['hike_percent', 'experiences.0.until']);
    }

    public function test_recruiter_can_view_own_recruiter_report_and_job_client_share_counts_with_strict_isolation(): void
    {
        $client = Client::create([
            'company_name' => 'Orbit Tech Solutions',
            'primary_hr_name' => 'Riya HR',
            'primary_hr_email' => 'riya@orbittech.example.com',
            'primary_hr_phone' => '9811122334',
            'status' => 'active',
            'created_by' => $this->superAdmin->id,
        ]);

        $job = JobRequirement::create([
            'client_id' => $client->id,
            'title' => 'Senior PHP Developer',
            'openings_count' => 3,
            'location' => 'Noida',
            'status' => 'active',
            'created_by' => $this->superAdmin->id,
        ]);

        JobAssignment::create([
            'job_requirement_id' => $job->id,
            'recruiter_id' => $this->recruiter1->id,
            'assigned_by' => $this->superAdmin->id,
            'status' => 'active',
        ]);
        JobAssignment::create([
            'job_requirement_id' => $job->id,
            'recruiter_id' => $this->recruiter2->id,
            'assigned_by' => $this->superAdmin->id,
            'status' => 'active',
        ]);

        // Recruiter 1 works on 3 candidates: 1 shared (submitted), 1 shared+in-process (interview_scheduled), 1 not shared (sourced)
        $candShared = Candidate::create([
            'full_name' => 'Aarav Shared Candidate',
            'mobile_number' => '9811100001',
            'assigned_recruiter_id' => $this->recruiter1->id,
            'created_by' => $this->recruiter1->id,
        ]);
        $appShared = CandidateApplication::create([
            'candidate_id' => $candShared->id,
            'job_requirement_id' => $job->id,
            'client_id' => $client->id,
            'recruiter_id' => $this->recruiter1->id,
            'pipeline_stage' => 'submitted',
            'stage_updated_at' => now(),
        ]);
        ClientSubmission::create([
            'candidate_application_id' => $appShared->id,
            'candidate_id' => $candShared->id,
            'job_requirement_id' => $job->id,
            'client_id' => $client->id,
            'recruiter_id' => $this->recruiter1->id,
            'snapshot_candidate_name' => $candShared->full_name,
            'screening_summary' => 'Shared profile with client',
            'submitted_at' => now(),
            'client_decision' => 'pending_review',
        ]);

        $candProcess = Candidate::create([
            'full_name' => 'Meera Process Candidate',
            'mobile_number' => '9811100002',
            'assigned_recruiter_id' => $this->recruiter1->id,
            'created_by' => $this->recruiter1->id,
        ]);
        $appProcess = CandidateApplication::create([
            'candidate_id' => $candProcess->id,
            'job_requirement_id' => $job->id,
            'client_id' => $client->id,
            'recruiter_id' => $this->recruiter1->id,
            'pipeline_stage' => 'interview_scheduled',
            'stage_updated_at' => now(),
        ]);
        ClientSubmission::create([
            'candidate_application_id' => $appProcess->id,
            'candidate_id' => $candProcess->id,
            'job_requirement_id' => $job->id,
            'client_id' => $client->id,
            'recruiter_id' => $this->recruiter1->id,
            'snapshot_candidate_name' => $candProcess->full_name,
            'screening_summary' => 'Shortlisted for interview',
            'submitted_at' => now(),
            'client_decision' => 'interview_requested',
        ]);

        $candNotShared = Candidate::create([
            'full_name' => 'Rohan NotShared Candidate',
            'mobile_number' => '9811100003',
            'assigned_recruiter_id' => $this->recruiter1->id,
            'created_by' => $this->recruiter1->id,
        ]);
        CandidateApplication::create([
            'candidate_id' => $candNotShared->id,
            'job_requirement_id' => $job->id,
            'client_id' => $client->id,
            'recruiter_id' => $this->recruiter1->id,
            'pipeline_stage' => 'sourced',
            'stage_updated_at' => now(),
        ]);

        // Recruiter 2's candidate must NEVER leak into Recruiter 1's report
        $candOtherRec = Candidate::create([
            'full_name' => 'OtherRecruiter Private Candidate',
            'mobile_number' => '9811100099',
            'assigned_recruiter_id' => $this->recruiter2->id,
            'created_by' => $this->recruiter2->id,
        ]);
        CandidateApplication::create([
            'candidate_id' => $candOtherRec->id,
            'job_requirement_id' => $job->id,
            'client_id' => $client->id,
            'recruiter_id' => $this->recruiter2->id,
            'pipeline_stage' => 'submitted',
            'stage_updated_at' => now(),
        ]);

        // 1. Recruiter 1 accesses My Recruiter Report (attempting to query recruiter2's ID is ignored!)
        $report = $this->actingAs($this->recruiter1)
            ->get(route('management.recruiter-performance', ['recruiter_id' => $this->recruiter2->id, 'period' => 'all']));

        $report->assertOk()
            ->assertSee('My Recruiter Report')
            ->assertSee('Shared with Client')
            ->assertSee('Not Shared Yet')
            ->assertSee('Orbit Tech Solutions')
            ->assertSee('Aarav Shared Candidate')
            ->assertSee('Meera Process Candidate')
            ->assertSee('Rohan NotShared Candidate')
            ->assertDontSee('OtherRecruiter Private Candidate')
            ->assertDontSee('Revenue Report');

        $workSummary = $report->viewData('workSummary');
        $this->assertSame(3, $workSummary['total_worked']);
        $this->assertSame(2, $workSummary['shared_with_client']);
        $this->assertSame(1, $workSummary['not_shared']);
        $this->assertSame(2, $workSummary['in_process']);

        // 2. Recruiter is still blocked from agency-wide Client Analytics
        $this->actingAs($this->recruiter1)
            ->get(route('management.client-performance'))
            ->assertForbidden();

        // 3. Jobs listing card & Job Applicant Tracker show Shared vs Not Shared breakdown for that company
        $this->actingAs($this->recruiter1)
            ->get(route('jobs.index'))
            ->assertOk()
            ->assertSee('My Recruiter Report')
            ->assertSee('✓ Shared')
            ->assertSee('⏳ Not Shared');

        $this->actingAs($this->recruiter1)
            ->get(route('jobs.show', $job))
            ->assertOk()
            ->assertSee('Orbit Tech Solutions')
            ->assertSee('✓ Shared to Company')
            ->assertSee('⏳ Not Shared Yet');
    }

    public function test_bulk_import_supports_intellohire_csv_and_pdf_record_sheets_with_auto_resume_linking(): void
    {
        $fakeResumePdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n";

        Http::fake([
            'https://app.intellohire.com/v2/file/*/resume/Harshit.CV1.pdf*' => Http::response($fakeResumePdf, 200, ['Content-Type' => 'application/pdf']),
            'https://app.intellohire.com/v2/file/*/resume/SuryaPrakash_AfiliateExecutive_OrbitouchHR.pdf*' => Http::response('Not found', 404),
            'https://app.intellohire.com/v2/file/*/resume/Sagar_AffiliateExecutive_OrbitouchHR.pdf*' => Http::response($fakeResumePdf, 200, ['Content-Type' => 'application/pdf']),
        ]);

        // 1. IntelloHire CSV format: parses "1y", "0y 3m", Lakhs CTC ("2.64" -> 264000), downloads & links PDF resume, gracefully handles 404 URL & blocks SSRF
        $csv = implode("\n", [
            '"Resume","Profile","Candidate Name","Phone","Email","Total experience","Current ctc","Expected ctc","Notice period","Current location","Last company"',
            '"https://app.intellohire.com/v2/file/1a5a/resume/Harshit.CV1.pdf?t=abc","Affiliate Executive","HARSHIT PAL SINGH","9560778768","harshitpalsingh2003@gmail.com","1y","2.64","3.60","10","Delhi","TheSecondKey"',
            '"https://app.intellohire.com/v2/file/83b4/resume/SuryaPrakash_AfiliateExecutive_OrbitouchHR.pdf?t=def","Affiliate Executive","SURYA PRAKASH","8809639465","prakashsurya05932@gmail.com","0y 3m","1.80","2.40","0","Delhi","Vivansh Enterprise"',
            '"http://127.0.0.1/internal-secret.pdf","Affiliate Executive","SSRF Guard Candidate","9811199887","ssrf.test@example.com","2y","3.00","4.00","15","Noida","SafeCorp"',
        ]);

        $csvFile = UploadedFile::fake()->createWithContent('intellohire_export.csv', $csv);

        $this->actingAs($this->superAdmin)
            ->post(route('candidates.import'), [
                '_form' => 'candidate_import',
                'import_file' => $csvFile,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        Http::assertNotSent(fn ($req) => str_contains($req->url(), '127.0.0.1'));

        $harshit = Candidate::where('mobile_number', '9560778768')->firstOrFail();
        $this->assertSame('HARSHIT PAL SINGH', $harshit->full_name);
        $this->assertSame('Affiliate Executive', $harshit->current_designation);
        $this->assertSame('TheSecondKey', $harshit->current_employer);
        $this->assertEquals(1.0, (float) $harshit->total_experience);
        $this->assertEquals(264000.0, (float) $harshit->current_ctc);
        $this->assertEquals(360000.0, (float) $harshit->expected_ctc);
        $this->assertSame(10, $harshit->notice_period_days);
        $this->assertSame('Delhi', $harshit->current_location);
        $this->assertSame('TheSecondKey', $harshit->custom_fields_data['experiences'][0]['company'] ?? null);
        $this->assertNotNull($harshit->primaryResume);
        $this->assertSame('Harshit.CV1.pdf', $harshit->primaryResume->original_filename);

        $surya = Candidate::where('mobile_number', '8809639465')->firstOrFail();
        $this->assertEquals(0.3, (float) $surya->total_experience);
        $this->assertEquals(180000.0, (float) $surya->current_ctc);
        $this->assertEquals(240000.0, (float) $surya->expected_ctc);
        $this->assertSame(0, $surya->notice_period_days);
        $this->assertNull($surya->primaryResume); // 404 did not block import; external URL preserved
        $this->assertStringContainsString('SuryaPrakash_AfiliateExecutive_OrbitouchHR.pdf', (string) ($surya->custom_fields_data['external_resume_url'] ?? ''));

        // 2. PDF candidate record sheet import + optional attachment to a Job Requirement
        $client = Client::create([
            'company_name' => 'Orbit Client Co',
            'primary_hr_name' => 'HR',
            'primary_hr_email' => 'hr@orbitclient.example.com',
            'primary_hr_phone' => '9800011223',
            'status' => 'active',
            'created_by' => $this->superAdmin->id,
        ]);
        $job = JobRequirement::create([
            'client_id' => $client->id,
            'title' => 'Affiliate Executive',
            'openings_count' => 2,
            'location' => 'Delhi',
            'status' => 'active',
            'created_by' => $this->superAdmin->id,
        ]);

        $pdfStream = "BT\n/F1 10 Tf\n1 0 0 1 20 750 Tm\n"
            .'("Resume","Profile","Candidate Name","Phone","Email","Total experience","Current ctc","Expected ctc","Notice period","Current location","Last company") Tj'
            ."\n0 -16 Td\n"
            .'("https://app.intellohire.com/v2/file/9c9f/resume/Sagar_AffiliateExecutive_OrbitouchHR.pdf?t=xyz","Affiliate Executive","Sagar","7818978083","ssagar92109@gmail.com","1y","2.40","3.00","0","Faridabad","NDR group") Tj'
            ."\nET";
        $compressed = gzcompress($pdfStream);
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Count 1 /Kids [3 0 R] >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Length '.strlen($compressed)." /Filter /FlateDecode >>\nstream\n".$compressed."\nendstream",
        ];
        $pdfBytes = "%PDF-1.4\n";
        $xref = "0000000000 65535 f \n";
        foreach ($objects as $i => $obj) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdfBytes));
            $pdfBytes .= ($i + 1)." 0 obj\n{$obj}\nendobj\n";
        }
        $xrefPos = strlen($pdfBytes);
        $pdfBytes .= 'xref'."\n0 ".(count($objects) + 1)."\n{$xref}trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";

        $pdfFile = UploadedFile::fake()->createWithContent('candidates_sheet.pdf', $pdfBytes);

        $this->actingAs($this->superAdmin)
            ->post(route('candidates.import'), [
                '_form' => 'candidate_import',
                'import_file' => $pdfFile,
                'job_requirement_id' => $job->id,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $sagar = Candidate::where('mobile_number', '7818978083')->firstOrFail();
        $this->assertSame('Sagar', $sagar->full_name);
        $this->assertSame('Faridabad', $sagar->current_location);
        $this->assertSame('NDR group', $sagar->current_employer);
        $this->assertEquals(240000.0, (float) $sagar->current_ctc);
        $this->assertEquals(300000.0, (float) $sagar->expected_ctc);
        $this->assertNotNull($sagar->primaryResume);
        $this->assertSame('Sagar_AffiliateExecutive_OrbitouchHR.pdf', $sagar->primaryResume->original_filename);
        $this->assertDatabaseHas('candidate_applications', [
            'candidate_id' => $sagar->id,
            'job_requirement_id' => $job->id,
            'pipeline_stage' => 'sourced',
        ]);
    }
}
