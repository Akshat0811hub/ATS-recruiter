<?php

namespace Tests\Feature;

use App\Models\AtsNotification;
use App\Models\BackupLog;
use App\Models\Candidate;
use App\Models\Client;
use App\Models\ImportExportLog;
use App\Models\JobRequirement;
use App\Models\Role;
use App\Models\StorageRecord;
use App\Models\User;
use App\Services\AssistantDuty;
use App\Services\AtsHealthMonitor;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AssistantScheduledHealthCheckTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        AtsHealthMonitor::useLogFileForTesting(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_ten_point_diagnostics_detects_duplicates_storage_imports_and_log_errors(): void
    {
        Storage::fake('local');
        $admin = $this->seedAdmin();

        // Healthy backup so backup check passes
        BackupLog::create([
            'backup_code' => 'BKP-TEST-001',
            'backup_type' => 'full',
            'archive_path' => 'backups/test.ats.enc',
            'size_bytes' => 1024,
            'status' => 'completed',
            'completed_at' => now()->subHour(),
            'triggered_by' => $admin->id,
        ]);

        // 1. Duplicate companies (same normalized core name)
        $clientA = Client::create([
            'company_name' => 'Apex Systems Pvt Ltd',
            'status' => 'active',
            'primary_hr_name' => 'HR A',
            'primary_hr_email' => 'a@apex.test',
            'primary_hr_phone' => '9811111111',
        ]);
        Client::create([
            'company_name' => 'Apex Systems Private Limited',
            'status' => 'active',
            'primary_hr_name' => 'HR B',
            'primary_hr_email' => 'b@apex.test',
            'primary_hr_phone' => '9811111112',
        ]);

        // 2. Duplicate active job openings under same client
        JobRequirement::create([
            'client_id' => $clientA->id,
            'title' => 'Senior Laravel Engineer',
            'location' => 'Noida',
            'status' => 'sourcing_in_progress',
            'openings_count' => 2,
        ]);
        JobRequirement::create([
            'client_id' => $clientA->id,
            'title' => 'Senior Laravel Engineer',
            'location' => 'Gurgaon',
            'status' => 'sourcing_in_progress',
            'openings_count' => 1,
        ]);

        // 3. Duplicate candidates (same normalized phone)
        Candidate::create([
            'full_name' => 'Amit Verma',
            'mobile_number' => '9876543210',
            'normalized_mobile' => '9876543210',
            'email' => 'amit1@example.test',
            'normalized_email' => 'amit1@example.test',
            'created_by' => $admin->id,
        ]);
        Candidate::create([
            'full_name' => 'Amit K Verma',
            'mobile_number' => '9876543210',
            'normalized_mobile' => '9876543210',
            'email' => 'amit2@example.test',
            'normalized_email' => 'amit2@example.test',
            'created_by' => $admin->id,
        ]);

        // 4. Missing physical file in Hostinger Storage Vault
        StorageRecord::create([
            'category' => 'resume',
            'original_name' => 'missing-resume.pdf',
            'secure_filename' => 'missing-resume-secure.pdf',
            'file_path' => 'resumes/does-not-exist.pdf',
            'disk' => 'local',
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size_bytes' => 2048,
            'sha256_checksum' => hash('sha256', 'missing'),
            'uploaded_by' => $admin->id,
        ]);

        // 5. Recent bulk import with failed rows
        ImportExportLog::create([
            'user_id' => $admin->id,
            'operation_type' => 'import',
            'entity_type' => 'candidates',
            'file_name' => 'bad_sheet.xlsx',
            'total_rows' => 10,
            'processed_rows' => 8,
            'duplicate_rows' => 0,
            'failed_rows' => 2,
            'status' => 'completed',
        ]);

        // 6. Simulated runtime error in Laravel log within last 12 hours
        $tempLog = tempnam(sys_get_temp_dir(), 'ats_log_');
        $logLine = '['.now()->subMinutes(15)->format('Y-m-d H:i:s').'] production.ERROR: SQLSTATE[HY000] Simulated timeout {"secret":"must_not_leak"}'."\n";
        file_put_contents($tempLog, $logLine);
        AtsHealthMonitor::useLogFileForTesting($tempLog);

        try {
            $report = app(AtsHealthMonitor::class)->runFullDiagnostics();

            $this->assertSame(10, $report['total_checks']);
            $this->assertSame('attention', $report['overall_status']);
            $this->assertSame(1, $report['metrics']['duplicate_job_groups']);
            $this->assertSame(1, $report['metrics']['duplicate_candidate_groups']);
            $this->assertSame(1, $report['metrics']['duplicate_company_groups']);
            $this->assertSame(1, $report['metrics']['missing_vault_files']);
            $this->assertSame(1, $report['metrics']['failed_import_batches']);
            $this->assertSame(1, $report['metrics']['recent_log_errors']);

            $this->assertArrayHasKey('duplicate_jobs', $report['issues']);
            $this->assertArrayHasKey('duplicate_candidates', $report['issues']);
            $this->assertArrayHasKey('duplicate_companies', $report['issues']);
            $this->assertArrayHasKey('vault_missing_files', $report['issues']);
            $this->assertArrayHasKey('failed_imports', $report['issues']);
            $this->assertArrayHasKey('recent_errors', $report['issues']);
            $this->assertStringNotContainsString('must_not_leak', $report['issues']['recent_errors']);
        } finally {
            @unlink($tempLog);
        }
    }

    public function test_scheduled_auto_checks_fire_once_at_10am_and_2pm_ist_for_super_admin_only(): void
    {
        $admin = $this->seedAdmin();
        $recruiter = User::factory()->create([
            'is_active' => true,
            'role_id' => Role::where('slug', 'recruiter')->value('id'),
        ]);

        // Ensure a recent healthy backup so 10 AM slot is 10/10 green
        BackupLog::create([
            'backup_code' => 'BKP-TEST-002',
            'backup_type' => 'full',
            'archive_path' => 'backups/ok.ats.enc',
            'size_bytes' => 512,
            'status' => 'completed',
            'completed_at' => Carbon::create(2026, 12, 28, 2, 0, 0, 'Asia/Kolkata'),
            'triggered_by' => $admin->id,
        ]);

        // 09:50 IST -> Neither 10 AM nor 2 PM slot should run
        $this->travelTo(Carbon::create(2026, 12, 28, 9, 50, 0, 'Asia/Kolkata'));
        $ranEarly = app(AssistantDuty::class)->runScheduledSlotsIfDue();
        $this->assertSame([], $ranEarly);
        $this->assertSame(0, AtsNotification::where('category', 'assistant_scheduled_check')->count());

        // 10:00 IST -> Morning 10 AM check runs ONCE and notifies ONLY Super Admin (healthy = non-urgent)
        $this->travelTo(Carbon::create(2026, 12, 28, 10, 0, 0, 'Asia/Kolkata'));
        $ranMorning = app(AssistantDuty::class)->runScheduledSlotsIfDue();
        $this->assertSame(['morning_10am'], $ranMorning);

        // Repeat call at 10:15 IST -> Idempotent (no duplicate notification)
        $this->travelTo(Carbon::create(2026, 12, 28, 10, 15, 0, 'Asia/Kolkata'));
        $this->assertSame([], app(AssistantDuty::class)->runScheduledSlotsIfDue());

        $this->assertSame(1, AtsNotification::where('category', 'assistant_scheduled_check')->where('notifiable_id', $admin->id)->count());
        $this->assertSame(0, AtsNotification::where('category', 'assistant_scheduled_check')->where('notifiable_id', $recruiter->id)->count());

        $morningNotif = AtsNotification::where('category', 'assistant_scheduled_check')->firstOrFail();
        $this->assertStringContainsString('10:00 AM Morning ATS Check', $morningNotif->data['title']);
        $this->assertStringContainsString('All 10/10 Healthy', $morningNotif->data['title']);
        $this->assertFalse((bool) ($morningNotif->data['is_urgent'] ?? true));

        // Introduce a duplicate job before 2:00 PM IST
        $client = Client::create([
            'company_name' => 'Orbit Tech',
            'status' => 'active',
            'primary_hr_name' => 'HR',
            'primary_hr_email' => 'hr@orbit.test',
            'primary_hr_phone' => '9800000001',
        ]);
        JobRequirement::create(['client_id' => $client->id, 'title' => 'Data Analyst', 'location' => 'Noida', 'status' => 'sourcing_in_progress', 'openings_count' => 1]);
        JobRequirement::create(['client_id' => $client->id, 'title' => 'Data Analyst', 'location' => 'Gurgaon', 'status' => 'sourcing_in_progress', 'openings_count' => 1]);

        // 2:00 PM IST -> Triggered automatically via livePollNotifications fallback for Super Admin!
        $this->travelTo(Carbon::create(2026, 12, 28, 14, 0, 0, 'Asia/Kolkata'));
        $this->actingAs($admin)
            ->getJson(route('notifications.live-poll'))
            ->assertOk()
            ->assertJsonPath('unread_count', 2);

        $middayNotif = AtsNotification::where('category', 'assistant_scheduled_check')->latest('created_at')->firstOrFail();
        $this->assertStringContainsString('2:00 PM Mid-Day ATS Check', $middayNotif->data['title']);
        $this->assertStringContainsString('need attention', $middayNotif->data['title']);
        $this->assertStringContainsString('Job Opening Duplicacy', $middayNotif->data['message']);
        $this->assertTrue((bool) ($middayNotif->data['is_urgent'] ?? false));

        // Subsequent poll at 2:05 PM does NOT create a third scheduled check notification
        $this->travelTo(Carbon::create(2026, 12, 28, 14, 5, 0, 'Asia/Kolkata'));
        $this->actingAs($admin)->getJson(route('notifications.live-poll'))->assertOk();
        $this->assertSame(2, AtsNotification::where('category', 'assistant_scheduled_check')->count());
    }

    public function test_manual_run_check_endpoint_cli_and_hinglish_diagnostic_queries(): void
    {
        $admin = $this->seedAdmin();
        $recruiter = User::factory()->create([
            'is_active' => true,
            'role_id' => Role::where('slug', 'recruiter')->value('id'),
        ]);

        // Recruiter cannot trigger run-check
        $this->actingAs($recruiter)
            ->postJson(route('admin.assistant.run-check'))
            ->assertForbidden();

        // Super Admin can run 1-click full check
        $this->actingAs($admin)
            ->postJson(route('admin.assistant.run-check'))
            ->assertOk()
            ->assertJsonPath('read_only', true)
            ->assertJsonPath('health.total_checks', 10)
            ->assertJsonCount(10, 'health.checks');

        // Hinglish & English diagnostic prompts work cleanly
        $this->postJson(route('admin.assistant.preview'), ['message' => 'poora ats check kar do'])
            ->assertOk()
            ->assertJsonPath('read_only', true)
            ->assertJsonPath('health.total_checks', 10);

        $this->postJson(route('admin.assistant.preview'), ['message' => 'duplicacy check kr de'])
            ->assertOk()
            ->assertJsonPath('read_only', true)
            ->assertJsonPath('metrics.0.label', 'Duplicate job groups');

        $this->postJson(route('admin.assistant.preview'), ['message' => 'storage aur backup batao'])
            ->assertOk()
            ->assertJsonPath('read_only', true)
            ->assertJsonPath('metrics.0.label', 'Hostinger storage used');

        $this->postJson(route('admin.assistant.preview'), ['message' => 'bulk imports dikhao'])
            ->assertOk()
            ->assertJsonPath('read_only', true)
            ->assertJsonPath('metrics.0.label', 'Total import batches');

        $this->postJson(route('admin.assistant.preview'), ['message' => 'recruiter report batao'])
            ->assertOk()
            ->assertJsonPath('read_only', true)
            ->assertJsonPath('metrics.0.label', 'Candidates added today');

        // CLI command works cleanly
        $this->artisan('ats:assistant-full-check')->assertSuccessful();
        $this->assertDatabaseHas('audit_logs', ['action' => 'assistant.full_check.manual']);
        $this->assertGreaterThanOrEqual(2, DB::table('audit_logs')->where('action', 'assistant.full_check.manual')->count());
    }

    private function seedAdmin(): User
    {
        (new DatabaseSeeder)->seedCoreFoundation();

        return User::query()
            ->whereHas('role', fn ($q) => $q->where('slug', 'super_admin'))
            ->firstOrFail();
    }
}
