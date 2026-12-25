<?php

namespace Tests\Feature;

use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Client;
use App\Models\ImportExportLog;
use App\Models\JobRequirement;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BulkSheetImportAndUndoTest extends TestCase
{
    use RefreshDatabase;

    protected User $superAdmin;

    protected User $recruiterSakshi;

    protected Client $rmesClient;

    protected function setUp(): void
    {
        parent::setUp();
        (new DatabaseSeeder)->seedCoreFoundation();

        $this->superAdmin = User::where('email', 'admin@orbitouch-hr.com')->firstOrFail();
        $managerRole = Role::where('slug', 'manager')->firstOrFail();
        $recruiterRole = Role::where('slug', 'recruiter')->firstOrFail();

        $manager = User::create([
            'employee_code' => 'ORB-MGR-701',
            'role_id' => $managerRole->id,
            'name' => 'Operations Head',
            'email' => 'ops.head@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $team = Team::create([
            'code' => 'ORB-TM-701',
            'name' => 'RMES Delivery Team',
            'manager_id' => $manager->id,
            'is_active' => true,
        ]);

        $this->recruiterSakshi = User::create([
            'employee_code' => 'ORB-REC-701',
            'role_id' => $recruiterRole->id,
            'team_id' => $team->id,
            'name' => 'Sakshi Kaur',
            'email' => 'sakshi.kaur@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $this->rmesClient = Client::create([
            'company_name' => 'RMES India Private Limited',
            'industry' => 'Engineering & Technology',
            'city' => 'Hyderabad',
            'primary_hr_name' => 'RMES HR',
            'primary_hr_phone' => '+91 9800000001',
            'primary_hr_email' => 'hr@rmesindia.example.com',
            'status' => 'active',
        ]);
    }

    public function test_client_designation_import_places_all_profiles_in_client_screening_and_undo_reverts_cleanly(): void
    {
        // Pre-existing job & pre-existing candidate that MUST NOT be deleted on Undo!
        $existingJob = JobRequirement::create([
            'job_code' => 'JOB-RMES-EXIST',
            'client_id' => $this->rmesClient->id,
            'title' => 'Project Engineer',
            'location' => 'Hyderabad',
            'openings_count' => 3,
            'status' => 'assigned',
            'created_by' => $this->superAdmin->id,
        ]);

        $preExistingCandidate = Candidate::create([
            'full_name' => 'Pre Existing Profile',
            'mobile_number' => '9999988888',
            'created_by' => $this->superAdmin->id,
        ]);

        $csvContent = implode("\n", [
            'Job ID,Job Designation,Job Creation Date,Recruiter,Candidate,Candidate,Candidate Resume,Mobile Number,Candidate Status,Feedback,Hiring Type',
            '44495,"Project  Engineer","Tue, Sep 2, 2025",Sakshi Kaur,Hari Narayana,Hari Narayana,https://app.intellohire.com/public/file/aaa/resume/cv,9490720289,In process by client,,PERMANENT',
            '44488,"Field Service Engineer","Tue, Sep 2, 2025",Sakshi Kaur,Shyam Dubey,Shyam Dubey,https://app.intellohire.com/public/file/bbb/resume/cv,8738927073,Rejected by client,Not a good fit,PERMANENT',
            // Same candidate (Hari Narayana) applying to a second designation -> should reuse candidate & create 2nd application!
            '44488,"Field Service Engineer","Tue, Sep 2, 2025",Sakshi Kaur,Hari Narayana,Hari Narayana,https://app.intellohire.com/public/file/aaa/resume/cv,9490720289,In process by client,,PERMANENT',
            // Duplicate of Hari Narayana in the EXACT same Project Engineer job -> skipped!
            '44495,"Project Engineer","Tue, Sep 2, 2025",Sakshi Kaur,Hari Narayana,Hari Narayana,https://app.intellohire.com/public/file/aaa/resume/cv,9490720289,In process by client,,PERMANENT',
            // Pre-existing ATS candidate added to a newly auto-created job -> candidate must survive Undo while application & auto-created job are removed!
            '75163,"Junior Word Press Developer","Tue, Sep 8, 2026",Sakshi Kaur,Pre Existing Profile,Pre Existing Profile,https://app.intellohire.com/public/file/ccc/resume/cv,9999988888,In process by client,,PERMANENT',
        ]);

        $upload = UploadedFile::fake()->createWithContent('rmes_candidates.csv', $csvContent);

        $this->actingAs($this->superAdmin)
            ->post(route('candidates.import'), [
                'import_file' => $upload,
                'import_mode' => 'client_designation',
                'client_id' => $this->rmesClient->id,
                'target_stage' => 'submitted',
                'auto_create_missing_jobs' => 1,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('last_import_log_id');

        // 1 existing job reused + 2 missing jobs auto-created = 3 total RMES jobs
        $this->assertSame(3, JobRequirement::where('client_id', $this->rmesClient->id)->count());
        $this->assertSame(1, JobRequirement::where('client_id', $this->rmesClient->id)->where('title', 'Project Engineer')->count());

        // 2 new candidates created + 1 pre-existing = 3 candidates total
        $this->assertSame(3, Candidate::count());

        // 4 applications created (Hari->PE, Shyam->FSE, Hari->FSE, PreExisting->WP), ALL in Screening (Client) = 'submitted'
        $apps = CandidateApplication::where('client_id', $this->rmesClient->id)->get();
        $this->assertCount(4, $apps);
        foreach ($apps as $app) {
            $this->assertSame('submitted', $app->pipeline_stage);
            $this->assertSame($this->recruiterSakshi->id, (int) $app->recruiter_id);
        }

        // External resume URL is saved cleanly on imported candidates
        $shyam = Candidate::where('mobile_number', '8738927073')->firstOrFail();
        $this->assertSame(
            'https://app.intellohire.com/public/file/bbb/resume/cv',
            $shyam->custom_fields_data['external_resume_url'] ?? null
        );

        // Candidates index page renders the Undo button for this batch
        $log = ImportExportLog::orderByDesc('id')->firstOrFail();
        $this->assertTrue($log->canUndo());

        $this->actingAs($this->superAdmin)
            ->get(route('candidates.index'))
            ->assertOk()
            ->assertSee('Recent Bulk Imports')
            ->assertSee('rmes_candidates.csv')
            ->assertSee('Undo This Import');

        // Perform 1-Click Undo!
        $this->actingAs($this->superAdmin)
            ->post(route('candidates.import-undo', $log))
            ->assertRedirect()
            ->assertSessionHas('success');

        $log->refresh();
        $this->assertSame('reverted', $log->status);
        $this->assertNotNull($log->reverted_at);
        $this->assertFalse($log->canUndo());

        // All 4 batch applications removed
        $this->assertSame(0, CandidateApplication::withTrashed()->count());
        // Both batch-created candidates removed, while pre-existing candidate is 100% preserved!
        $this->assertSame(1, Candidate::withTrashed()->count());
        $this->assertNotNull(Candidate::find($preExistingCandidate->id));
        // Both auto-created jobs removed, while pre-existing Project Engineer job is 100% preserved!
        $this->assertSame(1, JobRequirement::withTrashed()->where('client_id', $this->rmesClient->id)->count());
        $this->assertNotNull(JobRequirement::find($existingJob->id));

        // Second Undo click is safely idempotent
        $this->actingAs($this->superAdmin)
            ->post(route('candidates.import-undo', $log))
            ->assertRedirect()
            ->assertSessionHas('status');
    }
}
