<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\JobAssignment;
use App\Models\JobRequirement;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class JobDescriptionEditAndPdfTest extends TestCase
{
    use RefreshDatabase;

    protected User $superAdmin;

    protected User $recruiter;

    protected User $unassignedRecruiter;

    protected Client $client;

    protected JobRequirement $job;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        (new DatabaseSeeder)->seedCoreFoundation();

        $this->superAdmin = User::where('email', 'admin@orbitouch-hr.com')->firstOrFail();
        $recruiterRole = Role::where('slug', 'recruiter')->firstOrFail();

        $this->recruiter = User::create([
            'employee_code' => 'ORB-REC-601',
            'role_id' => $recruiterRole->id,
            'name' => 'Assigned Recruiter',
            'email' => 'rec601@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $this->unassignedRecruiter = User::create([
            'employee_code' => 'ORB-REC-602',
            'role_id' => $recruiterRole->id,
            'name' => 'Unassigned Recruiter',
            'email' => 'rec602@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $this->client = Client::create([
            'company_name' => 'JD Update Test Corp',
            'primary_hr_name' => 'HR Lead',
            'primary_hr_email' => 'hr@jdupdate.example.com',
            'primary_hr_phone' => '9811223344',
            'status' => 'active',
            'created_by' => $this->superAdmin->id,
        ]);

        $this->job = JobRequirement::create([
            'client_id' => $this->client->id,
            'title' => 'Product Manager',
            'openings_count' => 2,
            'location' => 'Noida',
            'work_mode' => 'hybrid',
            'priority' => 'high',
            'status' => 'assigned',
            'description' => 'Old initial description text.',
            'created_by' => $this->superAdmin->id,
        ]);

        JobAssignment::create([
            'job_requirement_id' => $this->job->id,
            'recruiter_id' => $this->recruiter->id,
            'assigned_by' => $this->superAdmin->id,
            'is_primary' => true,
            'status' => 'active',
        ]);
    }

    public function test_editing_jd_persists_latest_lines_and_shows_immediately_in_job_info(): void
    {
        $updatedDescription = "Company Name- Updated Acme Corp\nSalary- 18 LPA Fixed\nAbout Company: Fast-growing SaaS leader.\nKey Responsibilities:\n- Own product roadmap\n- Lead engineering sprints";

        $response = $this->actingAs($this->superAdmin)
            ->put(route('jobs.update', $this->job), [
                'title' => 'Senior Product Manager',
                'description' => $updatedDescription,
                'return_to' => 'show',
            ]);

        $response->assertRedirect(route('jobs.show', $this->job));
        $response->assertSessionHas('open_job_info', true);

        $this->job->refresh();
        $this->assertSame('Senior Product Manager', $this->job->title);
        $this->assertSame($updatedDescription, $this->job->description);

        $showResponse = $this->actingAs($this->recruiter)->get(route('jobs.show', $this->job));
        $showResponse->assertOk();
        $this->assertStringContainsString('no-store', (string) $showResponse->headers->get('Cache-Control'));
        $showResponse->assertSee('Updated Acme Corp');
        $showResponse->assertSee('18 LPA Fixed');
        $showResponse->assertSee('Own product roadmap');
        $showResponse->assertDontSee('Old initial description text.');
    }

    public function test_uploading_jd_pdf_shows_view_and_download_in_job_info_for_authorized_users(): void
    {
        $pdfContent = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF";
        $pdfFile = UploadedFile::fake()->createWithContent('Senior_PM_JD.pdf', $pdfContent);

        $this->actingAs($this->superAdmin)
            ->put(route('jobs.update', $this->job), [
                'title' => $this->job->title,
                'description' => 'Updated JD with attached PDF',
                'jd_file' => $pdfFile,
                'return_to' => 'show',
            ])
            ->assertRedirect(route('jobs.show', $this->job))
            ->assertSessionHasNoErrors();

        $this->job->refresh()->load('jdStorage');
        $this->assertNotNull($this->job->jd_storage_id);
        $this->assertSame('Senior_PM_JD.pdf', $this->job->jdStorage->original_name);

        // Edit page shows existing attached JD PDF with View & Download links
        $this->actingAs($this->superAdmin)
            ->get(route('jobs.edit', ['job' => $this->job, 'return_to' => 'show']))
            ->assertOk()
            ->assertSee('Senior_PM_JD.pdf')
            ->assertSee(route('documents.preview', $this->job->jd_storage_id), false)
            ->assertSee(route('documents.download', $this->job->jd_storage_id), false);

        // Job Info on jobs.show displays the attached JD PDF + View PDF + Download buttons
        $this->actingAs($this->recruiter)
            ->get(route('jobs.show', $this->job))
            ->assertOk()
            ->assertSee('Senior_PM_JD.pdf')
            ->assertSee('View PDF')
            ->assertSee('Download')
            ->assertSee(route('documents.download', $this->job->jd_storage_id), false);

        // Assigned recruiter can both preview inline (application/pdf) and download the JD PDF
        $this->actingAs($this->recruiter)
            ->get(route('documents.preview', $this->job->jd_storage_id))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->actingAs($this->recruiter)
            ->get(route('documents.download', $this->job->jd_storage_id))
            ->assertOk();

        // Unassigned recruiter is blocked (403)
        $this->actingAs($this->unassignedRecruiter)
            ->get(route('documents.preview', $this->job->jd_storage_id))
            ->assertForbidden();
    }

    public function test_creating_job_with_jd_pdf_attaches_pdf_immediately(): void
    {
        $pdfContent = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF";
        $pdfFile = UploadedFile::fake()->createWithContent('New_Role_JD.pdf', $pdfContent);

        $this->actingAs($this->superAdmin)
            ->post(route('jobs.store'), [
                'client_mode' => 'existing',
                'client_id' => $this->client->id,
                'title' => 'Data Analyst',
                'openings_count' => 1,
                'location' => 'Delhi',
                'work_mode' => 'onsite',
                'description' => 'SQL and PowerBI experience required.',
                'jd_file' => $pdfFile,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $createdJob = JobRequirement::where('title', 'Data Analyst')->with('jdStorage')->firstOrFail();
        $this->assertNotNull($createdJob->jdStorage);
        $this->assertSame('New_Role_JD.pdf', $createdJob->jdStorage->original_name);

        $this->actingAs($this->superAdmin)
            ->get(route('jobs.show', $createdJob))
            ->assertOk()
            ->assertSee('New_Role_JD.pdf')
            ->assertSee('View PDF')
            ->assertSee('Download');
    }
}
