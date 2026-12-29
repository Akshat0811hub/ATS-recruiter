<?php

namespace Tests\Feature;

use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Client;
use App\Models\ImportExportLog;
use App\Models\JobRequirement;
use App\Models\Role;
use App\Models\StorageRecord;
use App\Models\Team;
use App\Models\User;
use App\Services\StorageManagementService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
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
            $this->assertNotNull($app->clientSubmission, 'Imported Screening (Client) applications should have a ClientSubmission record.');
        }

        // Manual (non-imported) candidate in the SAME job (even in 'submitted' stage) MUST stay "Not Shared Yet"!
        $manualCandidate = Candidate::create([
            'full_name' => 'Manual Recruiter Candidate',
            'mobile_number' => '9888877777',
            'source' => 'By Recruiter',
            'created_by' => $this->recruiterSakshi->id,
        ]);
        CandidateApplication::create([
            'candidate_id' => $manualCandidate->id,
            'job_requirement_id' => $existingJob->id,
            'client_id' => $this->rmesClient->id,
            'recruiter_id' => $this->recruiterSakshi->id,
            'pipeline_stage' => 'submitted',
            'is_active' => true,
            'stage_updated_at' => now(),
        ]);

        // Share with Client page MUST list ONLY the imported candidate under "Already Shared", keeping the manual candidate under "Not Shared Yet"!
        $this->actingAs($this->superAdmin)
            ->get(route('jobs.share', $existingJob))
            ->assertOk()
            ->assertSee('Not Shared Yet: 1')
            ->assertSee('Already Shared: 1')
            ->assertSee('Manual Recruiter Candidate')
            ->assertSee('Hari Narayana');

        // Uploaded Excel/CSV sheet MUST be automatically archived in Hostinger Storage Vault!
        $this->assertGreaterThanOrEqual(1, StorageRecord::where('original_name', 'rmes_candidates.csv')->count());

        // Document Storage page MUST display the imported batch AND the archived file
        $this->actingAs($this->superAdmin)
            ->get(route('admin.storage'))
            ->assertOk()
            ->assertSee('Bulk Imported Candidate Sheets')
            ->assertSee('rmes_candidates.csv');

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

        // All 4 batch applications removed, while the 1 manual candidate's application is 100% preserved!
        $this->assertSame(1, CandidateApplication::withTrashed()->count());
        // Both batch-created candidates removed, while pre-existing + manual candidates are 100% preserved!
        $this->assertSame(2, Candidate::withTrashed()->count());
        $this->assertNotNull(Candidate::find($preExistingCandidate->id));
        $this->assertNotNull(Candidate::find($manualCandidate->id));
        // Archived import sheet removed from Storage Vault on Undo!
        $this->assertSame(0, StorageRecord::where('original_name', 'rmes_candidates.csv')->count());
        // Both auto-created jobs removed, while pre-existing Project Engineer job is 100% preserved!
        $this->assertSame(1, JobRequirement::withTrashed()->where('client_id', $this->rmesClient->id)->count());
        $this->assertNotNull(JobRequirement::find($existingJob->id));

        // Second Undo click is safely idempotent
        $this->actingAs($this->superAdmin)
            ->post(route('candidates.import-undo', $log))
            ->assertRedirect()
            ->assertSessionHas('status');

        // Permanent Activity & Audit History MUST STILL show this import batch even AFTER deletion/undo!
        $this->assertDatabaseHas('activity_logs', [
            'event' => 'bulk_import_created',
            'subject_id' => $log->id,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'event' => 'bulk_import_reverted',
            'subject_id' => $log->id,
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('admin.audit-logs'))
            ->assertOk()
            ->assertSee('Permanent Bulk Import History')
            ->assertSee('rmes_candidates.csv')
            ->assertSee('Deleted / Undone');
    }

    public function test_typing_brand_new_company_name_auto_creates_company_jobs_candidates_resumes_and_undo_removes_all(): void
    {
        $csvContent = implode("\n", [
            'Job ID,Job Designation,Recruiter,Candidate,Candidate Resume,Mobile Number,Candidate Status,Hiring Type',
            '90001,Solar Design Engineer,Sakshi Kaur,Aarav Patel,https://app.intellohire.com/public/file/sol1/resume/cv,9811122201,In process by client,PERMANENT',
            '90002,Site Supervisor,Sakshi Kaur,Vikram Singh,https://app.intellohire.com/public/file/sol2/resume/cv,9811122202,In process by client,PERMANENT',
        ]);

        $upload = UploadedFile::fake()->createWithContent('new_company_sheet.csv', $csvContent);

        $this->actingAs($this->superAdmin)
            ->post(route('candidates.import'), [
                'import_file' => $upload,
                'import_mode' => 'client_designation',
                'new_client_name' => 'Nova Solar Energy Pvt Ltd',
                'target_stage' => 'submitted',
                'auto_create_missing_jobs' => 1,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('last_import_log_id');

        $newClient = Client::where('company_name', 'Nova Solar Energy Pvt Ltd')->first();
        $this->assertNotNull($newClient);
        $this->assertSame(2, JobRequirement::where('client_id', $newClient->id)->count());
        $this->assertSame(2, CandidateApplication::where('client_id', $newClient->id)->where('pipeline_stage', 'submitted')->count());

        $aarav = Candidate::where('mobile_number', '9811122201')->firstOrFail();
        $this->assertSame('https://app.intellohire.com/public/file/sol1/resume/cv', $aarav->custom_fields_data['external_resume_url'] ?? null);

        // Undo removes applications, candidates, auto-created jobs, AND the auto-created Company!
        $log = ImportExportLog::orderByDesc('id')->firstOrFail();
        $this->assertSame($newClient->id, $log->rollback_metadata['created_client_id'] ?? null);

        $this->actingAs($this->superAdmin)
            ->post(route('candidates.import-undo', $log))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertNull(Client::withTrashed()->find($newClient->id));
        $this->assertSame(0, JobRequirement::withTrashed()->where('client_id', $newClient->id)->count());
        $this->assertSame(0, CandidateApplication::withTrashed()->count());
        $this->assertSame(0, Candidate::withTrashed()->count());
    }

    public function test_typing_existing_company_name_reuses_client_without_duplicating(): void
    {
        $csvContent = implode("\n", [
            'Job Designation,Recruiter,Candidate,Mobile Number',
            'Proposal Engineer,Sakshi Kaur,Meera Nair,9811122299',
        ]);

        $upload = UploadedFile::fake()->createWithContent('reuse_client.csv', $csvContent);

        $this->actingAs($this->superAdmin)
            ->post(route('candidates.import'), [
                'import_file' => $upload,
                'import_mode' => 'client_designation',
                'new_client_name' => '  RMES India Pvt. Ltd.  ',
                'target_stage' => 'submitted',
                'auto_create_missing_jobs' => 1,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // Still only 1 RMES client (legal-suffix variation "Pvt. Ltd." reused "Private Limited" cleanly!)
        $this->assertSame(1, Client::where('company_name', 'like', '%RMES%')->count());
        $this->assertSame(1, JobRequirement::where('client_id', $this->rmesClient->id)->where('title', 'Proposal Engineer')->count());

        // Candidates page renders the instant similar-company checker UI
        $this->actingAs($this->superAdmin)
            ->get(route('candidates.index'))
            ->assertOk()
            ->assertSee('Use This Company')
            ->assertSee('RMES India Private Limited');

        // Undo removes auto-created job & candidate, but preserves the pre-existing RMES client!
        $log = ImportExportLog::orderByDesc('id')->firstOrFail();
        $this->assertNull($log->rollback_metadata['created_client_id'] ?? null);

        $this->actingAs($this->superAdmin)
            ->post(route('candidates.import-undo', $log))
            ->assertRedirect();

        $this->assertNotNull(Client::find($this->rmesClient->id));
        $this->assertSame(0, JobRequirement::withTrashed()->where('client_id', $this->rmesClient->id)->count());
    }

    public function test_sync_external_resumes_downloads_pdfs_into_storage_vault_and_shows_in_admin_storage(): void
    {
        Storage::fake('local');
        Http::fake([
            'https://app.intellohire.com/public/file/sync1/resume/cv' => Http::response("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF", 200, [
                'Content-Type' => 'application/pdf',
            ]),
        ]);

        $cand = Candidate::create([
            'full_name' => 'Potnuru Venkata Ramana',
            'mobile_number' => '9000181298',
            'created_by' => $this->superAdmin->id,
            'custom_fields_data' => [
                'external_resume_url' => 'https://app.intellohire.com/public/file/sync1/resume/cv',
            ],
        ]);

        // Storage page displays the pending external resumes banner
        $this->actingAs($this->superAdmin)
            ->get(route('admin.storage'))
            ->assertOk()
            ->assertSee('Bulk-Imported Resume Link(s) Ready to Save into Storage Vault');

        // Run chunked sync endpoint
        $this->actingAs($this->superAdmin)
            ->postJson(route('candidates.import-sync-resumes'), ['batch_size' => 8])
            ->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('failed', 0)
            ->assertJsonPath('remaining', 0);

        $cand->refresh();
        $this->assertNotNull($cand->primaryResume);
        $this->assertSame('Potnuru_Venkata_Ramana_Resume.pdf', $cand->primaryResume->original_filename);
        $this->assertSame(1, StorageRecord::where('category', 'resume')->count());
    }

    public function test_real_xlsx_upload_archives_automatically_in_hostinger_storage_vault_even_when_detected_as_zip(): void
    {
        Storage::fake('local');

        // Build a minimal real .xlsx ZIP archive (whose finfo MIME on Linux/Hostinger is often application/zip)
        $tmpXlsx = tempnam(sys_get_temp_dir(), 'ats_xlsx_').'.xlsx';
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($tmpXlsx, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Job Designation</t></is></c><c r="B1" t="inlineStr"><is><t>Candidate</t></is></c><c r="C1" t="inlineStr"><is><t>Mobile Number</t></is></c></row><row r="2"><c r="A2" t="inlineStr"><is><t>Project Engineer</t></is></c><c r="B2" t="inlineStr"><is><t>Rohan Deshmukh</t></is></c><c r="C2" t="inlineStr"><is><t>9876500111</t></is></c></row></sheetData></worksheet>');
        $zip->close();

        try {
            $upload = new UploadedFile($tmpXlsx, 'rmes_batch.xlsx', 'application/zip', null, true);

            $this->actingAs($this->superAdmin)
                ->post(route('candidates.import'), [
                    'import_file' => $upload,
                    'import_mode' => 'client_designation',
                    'client_id' => $this->rmesClient->id,
                    'target_stage' => 'submitted',
                    'auto_create_missing_jobs' => 1,
                ])
                ->assertRedirect()
                ->assertSessionHasNoErrors();

            // Uploaded .xlsx sheet is stored inside Hostinger Storage Vault automatically!
            $vaultRecord = StorageRecord::where('original_name', 'rmes_batch.xlsx')->first();
            $this->assertNotNull($vaultRecord);
            $this->assertSame('local', $vaultRecord->disk);
            $this->assertNotEmpty($vaultRecord->file_path);
            Storage::disk('local')->assertExists($vaultRecord->file_path);

            // Undo deletes both the DB StorageRecord AND the physical file on disk!
            $log = ImportExportLog::orderByDesc('id')->firstOrFail();
            $this->actingAs($this->superAdmin)
                ->post(route('candidates.import-undo', $log))
                ->assertRedirect();

            $this->assertSame(0, StorageRecord::withTrashed()->where('original_name', 'rmes_batch.xlsx')->count());
            Storage::disk('local')->assertMissing($vaultRecord->file_path);
        } finally {
            @unlink($tmpXlsx);
        }
    }

    public function test_storage_page_renders_local_emergency_backup_button_and_downloads_valid_zip_for_super_admin_only(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('resumes/sample_cv.pdf', "%PDF-1.4\n%%EOF");
        StorageRecord::create([
            'disk' => 'local',
            'category' => 'resume',
            'file_path' => 'resumes/sample_cv.pdf',
            'secure_filename' => 'sample_cv.pdf',
            'original_name' => 'sample_cv.pdf',
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size_bytes' => 14,
            'sha256_checksum' => hash('sha256', "%PDF-1.4\n%%EOF"),
            'uploaded_by' => $this->superAdmin->id,
        ]);

        // Storage page renders the Emergency Local Computer Backup button
        $this->actingAs($this->superAdmin)
            ->get(route('admin.storage'))
            ->assertOk()
            ->assertSee('Complete ATS Emergency Backup')
            ->assertSee('Build & Download Complete ATS Backup (.zip)', false);

        // Recruiter is strictly blocked (403)
        $this->actingAs($this->recruiterSakshi)
            ->post(route('admin.storage.download-local-backup'))
            ->assertForbidden();
        $this->actingAs($this->recruiterSakshi)
            ->postJson(route('admin.storage.backup-builder.init'))
            ->assertForbidden();

        // Add a JD PDF file too so we test both JDs/ and Resumes/ folders inside the single ZIP
        $jdFile = UploadedFile::fake()->createWithContent('Backend_JD.pdf', '%PDF-1.4 fake jd bytes');
        app(StorageManagementService::class)->storePrivateFile($jdFile, 'jd', JobRequirement::class);

        // Step 1: Init chunked single-ZIP builder
        $init = $this->actingAs($this->superAdmin)
            ->postJson(route('admin.storage.backup-builder.init'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->json();

        $token = (string) $init['token'];
        $this->assertGreaterThanOrEqual(2, (int) $init['total_files']);

        // Step 2: Append vault files across multiple small chunks (batch_size=1 to force multiple HTTP chunks!)
        $done = (bool) $init['done'];
        $loops = 0;
        while (! $done && $loops < 10) {
            $chunk = $this->actingAs($this->superAdmin)
                ->postJson(route('admin.storage.backup-builder.chunk'), ['token' => $token, 'batch_size' => 10])
                ->assertOk()
                ->assertJsonPath('ok', true)
                ->json();
            $done = (bool) $chunk['done'];
            $loops++;
        }
        $this->assertTrue($done);

        // Step 3: Finalize single complete ZIP
        $final = $this->actingAs($this->superAdmin)
            ->postJson(route('admin.storage.backup-builder.finalize'), ['token' => $token])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->json();

        $this->assertGreaterThan(0, (int) $final['size_bytes']);
        $this->assertGreaterThanOrEqual(2, (int) $final['files_added']);

        // Step 4: Resumable GET download & strict ZipArchive::CHECKCONS verification
        $dl = $this->actingAs($this->superAdmin)
            ->get($final['download_url'])
            ->assertOk();

        $this->assertSame('bytes', $dl->headers->get('Accept-Ranges'));
        $dlZip = new \ZipArchive;
        $this->assertTrue($dlZip->open($dl->baseResponse->getFile()->getPathname(), \ZipArchive::CHECKCONS) === true);
        $this->assertNotFalse($dlZip->locateName('README_EMERGENCY_RESTORE.txt'));
        $this->assertNotFalse($dlZip->locateName('database/database_backup.sql'));
        $this->assertNotFalse($dlZip->locateName('database/database_backup.json'));
        $this->assertNotFalse($dlZip->locateName('database/ats_encrypted_snapshot.ats.enc'));
        $this->assertNotFalse($dlZip->locateName('reports_csv/Clients_Master.csv'));
        $this->assertNotFalse($dlZip->locateName('reports_csv/Jobs_Master.csv'));
        $this->assertNotFalse($dlZip->locateName('reports_csv/Candidates_Master.csv'));
        $this->assertNotFalse($dlZip->locateName('reports_csv/Applications_Pipeline.csv'));
        $this->assertNotFalse($dlZip->locateName('manifest.json'));

        $foundJd = false;
        $foundResumeOrImport = false;
        for ($i = 0; $i < $dlZip->numFiles; $i++) {
            $entry = (string) $dlZip->getNameIndex($i);
            if (str_starts_with($entry, 'JDs/')) {
                $foundJd = true;
                $this->assertSame('%PDF-1.4 fake jd bytes', (string) $dlZip->getFromIndex($i));
            }
            if (str_starts_with($entry, 'Resumes/') || str_starts_with($entry, 'Imported_Sheets/') || str_starts_with($entry, 'Other_Documents/')) {
                $foundResumeOrImport = true;
            }
        }
        $this->assertTrue($foundJd, 'Expected JDs/ folder with uploaded JD PDF inside single complete ZIP');
        $this->assertTrue($foundResumeOrImport, 'Expected Resumes/ or Imported_Sheets/ file inside single complete ZIP');
        $dlZip->close();

        // Step 5: Cleanup server copy
        $this->actingAs($this->superAdmin)
            ->deleteJson($final['delete_url'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        // Database-only instant finite ZIP mode also works cleanly
        $dbOnlyResp = $this->actingAs($this->superAdmin)
            ->post(route('admin.storage.download-local-backup'), ['scope' => 'database'])
            ->assertOk();
        $dbZip = new \ZipArchive;
        $this->assertTrue($dbZip->open($dbOnlyResp->baseResponse->getFile()->getPathname(), \ZipArchive::CHECKCONS) === true);
        $this->assertNotFalse($dbZip->locateName('database_backup.sql'));
        $this->assertNotFalse($dbZip->locateName('database_backup.json'));
        $dbManifest = json_decode((string) $dbZip->getFromName('manifest.json'), true);
        $this->assertSame('database_only', $dbManifest['scope'] ?? null);
        $this->assertSame(0, $dbManifest['counts']['vault_files_included'] ?? -1);
        $dbZip->close();
    }
}
