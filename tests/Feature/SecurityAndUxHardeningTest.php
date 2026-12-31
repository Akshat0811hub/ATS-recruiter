<?php

namespace Tests\Feature;

use App\Jobs\SendCandidateShareEmail;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Client;
use App\Models\EmailLog;
use App\Models\InterviewRecord;
use App\Models\JobAssignment;
use App\Models\JobRequirement;
use App\Models\Permission;
use App\Models\ResumeVersion;
use App\Models\Role;
use App\Models\ScheduledWhatsAppMessage;
use App\Models\StorageRecord;
use App\Models\User;
use App\Services\CredentialVaultService;
use App\Services\ResumeParserService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Tests\TestCase;

class SecurityAndUxHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $recruiter;

    private Client $client;

    private JobRequirement $job;

    protected function setUp(): void
    {
        parent::setUp();
        (new DatabaseSeeder)->seedCoreFoundation();

        $this->superAdmin = User::whereHas('role', fn ($q) => $q->where('slug', 'super_admin'))->firstOrFail();
        $recruiterRole = Role::where('slug', 'recruiter')->firstOrFail();

        $this->recruiter = User::factory()->create([
            'is_active' => true,
            'role_id' => $recruiterRole->id,
        ]);

        $this->client = Client::create([
            'company_name' => 'OrbiTouch Test Corp',
            'status' => 'active',
            'primary_hr_name' => 'HR Lead',
            'primary_hr_email' => 'hr@orbitouch.test',
            'primary_hr_phone' => '9811110000',
        ]);

        $this->job = JobRequirement::create([
            'client_id' => $this->client->id,
            'title' => 'Full Stack Engineer',
            'location' => 'Noida',
            'status' => 'sourcing_in_progress',
            'openings_count' => 2,
        ]);

        JobAssignment::create([
            'job_requirement_id' => $this->job->id,
            'recruiter_id' => $this->recruiter->id,
            'assigned_by' => $this->superAdmin->id,
            'status' => 'active',
        ]);
    }

    public function test_all_sidebar_routes_render_cleanly_for_super_admin_and_recruiter(): void
    {
        $adminRoutes = [
            'dashboard', 'jobs.index', 'candidates.index', 'applications.index', 'pipeline.index',
            'submissions.index', 'interviews.index', 'offers.index', 'joinings.index', 'clients.index',
            'my-work', 'tasks.index', 'calendar', 'management.recruiter-performance',
            'management.client-performance', 'reports.index', 'admin.teams', 'admin.assistant.index',
            'admin.users', 'admin.credentials', 'admin.roles', 'admin.settings', 'admin.email-templates',
            'admin.custom-fields', 'admin.storage', 'admin.backups', 'admin.recovery',
            'admin.audit-logs', 'admin.system-health',
        ];

        foreach ($adminRoutes as $routeName) {
            $this->actingAs($this->superAdmin)
                ->get(route($routeName))
                ->assertOk();
        }

        $recruiterRoutes = [
            'dashboard', 'jobs.index', 'candidates.index', 'applications.index', 'pipeline.index',
            'submissions.index', 'interviews.index', 'offers.index', 'joinings.index', 'clients.index',
            'my-work', 'tasks.index', 'calendar', 'management.recruiter-performance',
        ];

        foreach ($recruiterRoutes as $routeName) {
            $this->actingAs($this->recruiter)
                ->get(route($routeName))
                ->assertOk();
        }
    }

    public function test_storage_page_hides_removed_download_database_buttons_and_job_tracker_renders_floating_panel(): void
    {
        $this->actingAs($this->superAdmin)
            ->get(route('admin.storage'))
            ->assertOk()
            ->assertDontSee('Complete ATS Emergency Backup')
            ->assertDontSee('Database Only (.zip)');

        $this->actingAs($this->superAdmin)
            ->get(route('jobs.index'))
            ->assertOk()
            ->assertSee('Search client...', false)
            ->assertSee('name="client_id"', false);

        $this->actingAs($this->superAdmin)
            ->get(route('jobs.share', $this->job))
            ->assertOk()
            ->assertSee('showAlreadyShared: false', false);

        $this->actingAs($this->superAdmin)
            ->get(route('jobs.show', $this->job))
            ->assertOk()
            ->assertSee('fixed right-3 top-16 bottom-3 z-40')
            ->assertSee('selectedApp: null', false)
            ->assertDontSee('const firstActive = this.apps.find', false)
            ->assertDontSee("session('selected_app_id')", false);
    }

    public function test_resume_parser_handles_emails_without_missing_method_crash(): void
    {
        $file = UploadedFile::fake()->createWithContent('cv.txt', implode("\n", [
            'Rahul Verma',
            'Candidate Email: rahul.verma@example.com',
            'HR Contact: hr@company.com',
            'Mobile: 9812345678',
            'Location: Noida',
            'Total Experience: 4 years',
        ]));

        $parsed = app(ResumeParserService::class)->parseUploadedFile($file);
        $this->assertSame('rahul.verma@example.com', $parsed['email']);
        $this->assertSame('9812345678', $parsed['mobile_number']);
    }

    public function test_credential_vault_never_writes_plaintext_passwords_to_disk_csv_or_txt(): void
    {
        Storage::fake('local');
        $vault = app(CredentialVaultService::class);
        $vault->recordIssuedPassword($this->recruiter, 'SuperSecret!9988', 'Test');

        $csv = (string) Storage::disk('local')->get(CredentialVaultService::LIVE_CSV_PATH);
        $txt = (string) Storage::disk('local')->get(CredentialVaultService::LIVE_TXT_PATH);

        $this->assertStringContainsString($this->recruiter->email, $csv);
        $this->assertStringNotContainsString('SuperSecret!9988', $csv);
        $this->assertStringNotContainsString('SuperSecret!9988', $txt);
    }

    public function test_candidate_delete_requires_separate_delete_permission(): void
    {
        $candidate = Candidate::create([
            'full_name' => 'Protected Candidate',
            'mobile_number' => '9876501234',
            'assigned_recruiter_id' => $this->recruiter->id,
            'created_by' => $this->recruiter->id,
        ]);

        // Recruiter has candidates.update but NOT candidates.delete -> 403 Forbidden
        $this->assertTrue($this->recruiter->hasPermission('candidates.update'));
        $this->assertFalse($this->recruiter->hasPermission(Permission::CANDIDATES_DELETE));

        $this->actingAs($this->recruiter)
            ->delete(route('candidates.destroy', $candidate))
            ->assertForbidden();
        $this->assertDatabaseHas('candidates', ['id' => $candidate->id, 'deleted_at' => null]);

        // Super Admin can delete cleanly
        $this->actingAs($this->superAdmin)
            ->delete(route('candidates.destroy', $candidate))
            ->assertRedirect();
        $this->assertSoftDeleted('candidates', ['id' => $candidate->id]);
    }

    public function test_interview_blocks_overlapping_duration_slots_and_cancels_stale_whatsapp_reminders_on_reschedule(): void
    {
        $cand1 = Candidate::create([
            'full_name' => 'Slot Candidate One',
            'mobile_number' => '9876501111',
            'assigned_recruiter_id' => $this->superAdmin->id,
            'created_by' => $this->superAdmin->id,
        ]);
        $cand2 = Candidate::create([
            'full_name' => 'Slot Candidate Two',
            'mobile_number' => '9876502222',
            'assigned_recruiter_id' => $this->superAdmin->id,
            'created_by' => $this->superAdmin->id,
        ]);

        $app1 = CandidateApplication::create([
            'candidate_id' => $cand1->id,
            'job_requirement_id' => $this->job->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->superAdmin->id,
            'pipeline_stage' => 'submitted',
        ]);
        $app2 = CandidateApplication::create([
            'candidate_id' => $cand2->id,
            'job_requirement_id' => $this->job->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->superAdmin->id,
            'pipeline_stage' => 'submitted',
        ]);

        // Schedule Round 1 for Candidate 1 at 10:00 for 60 mins with Panelist Ananya
        $this->actingAs($this->superAdmin)
            ->post(route('applications.interviews.schedule', $app1), [
                'round_number' => 1,
                'interview_date' => '2026-12-30',
                'interview_time' => '10:00',
                'duration_minutes' => 60,
                'mode' => 'video',
                'interviewer_name' => 'Ananya Director',
                'interviewer_email' => 'ananya@orbitouch.test',
            ])
            ->assertRedirect();

        // Overlapping slot (10:30, 45 mins) for SAME Interviewer Ananya must be blocked!
        $this->actingAs($this->superAdmin)
            ->post(route('applications.interviews.schedule', $app2), [
                'round_number' => 1,
                'interview_date' => '2026-12-30',
                'interview_time' => '10:30',
                'duration_minutes' => 45,
                'mode' => 'video',
                'interviewer_name' => 'Ananya Director',
                'interviewer_email' => 'ananya@orbitouch.test',
            ])
            ->assertSessionHasErrors('conflict');

        // Queue a pending WhatsApp interview reminder for old 10:00 slot
        $reminder = ScheduledWhatsAppMessage::create([
            'candidate_application_id' => $app1->id,
            'candidate_id' => $cand1->id,
            'recruiter_id' => $this->superAdmin->id,
            'template_key' => 'interview_reminder',
            'campaign_name' => 'interview_rem',
            'sender_number' => '919999999999',
            'sender_key_fingerprint' => 'abc',
            'recipient_number' => '919876501111',
            'parameters' => ['Slot Candidate One'],
            'interview_at' => Carbon::parse('2026-12-30 10:00:00', 'Asia/Kolkata')->utc(),
            'send_at' => Carbon::parse('2026-12-30 09:00:00', 'Asia/Kolkata')->utc(),
            'status' => 'scheduled',
        ]);

        // Reschedule Candidate 1 Round 1 to 15:00 -> stale 10:00 WhatsApp reminder must be cancelled automatically!
        $this->actingAs($this->superAdmin)
            ->post(route('applications.interviews.schedule', $app1), [
                'round_number' => 1,
                'interview_date' => '2026-12-30',
                'interview_time' => '15:00',
                'duration_minutes' => 45,
                'mode' => 'video',
                'interviewer_name' => 'Ananya Director',
                'interviewer_email' => 'ananya@orbitouch.test',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $reminder->fresh()->status);
        $this->assertSame(1, InterviewRecord::where('candidate_application_id', $app1->id)->count());
    }

    public function test_share_candidates_email_records_submission_and_valid_email_log_without_sql_error(): void
    {
        $candidate = Candidate::create([
            'full_name' => 'Share Flow Candidate',
            'mobile_number' => '9876540011',
            'email' => 'share.flow@example.com',
            'assigned_recruiter_id' => $this->superAdmin->id,
            'created_by' => $this->superAdmin->id,
        ]);

        $app = CandidateApplication::create([
            'candidate_id' => $candidate->id,
            'job_requirement_id' => $this->job->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->superAdmin->id,
            'pipeline_stage' => 'screened',
        ]);

        $extraFile = UploadedFile::fake()->create('jd_note.pdf', 12, 'application/pdf');

        $this->actingAs($this->superAdmin)
            ->post(route('jobs.share.send', $this->job), [
                'application_ids' => [$app->id],
                'to_emails' => 'client.hr@example.com',
                'subject' => 'Profiles for Operations Manager',
                'body' => "Dear Team,\n\n{{candidates_table}}\n\nWarm Regards",
                'attach_resumes' => '1',
                'extra_attachment' => $extraFile,
            ])
            ->assertRedirect(route('jobs.share', $this->job))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('client_submissions', [
            'candidate_application_id' => $app->id,
            'job_requirement_id' => $this->job->id,
        ]);

        $log = EmailLog::where('related_type', JobRequirement::class)
            ->where('related_id', $this->job->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame('share_candidates_with_client', $log->template_slug);
        $this->assertSame('client.hr@example.com', $log->recipient_email);
        $this->assertSame($this->superAdmin->id, $log->triggered_by);
        $this->assertNotNull($log->sent_at);

        // Verify temporary extra attachment files are cleaned up after terminating callback
        $remainingTemps = glob(storage_path('app/private/tmp_share_mail/share_'.$this->job->id.'_*.bin')) ?: [];
        $this->assertSame([], $remainingTemps);
    }

    public function test_live_candidate_share_delivers_immediately_switches_gmail_ports_and_never_reloads_page_on_stale_queue(): void
    {
        cache()->forget('ats_gmail_working_port');
        config([
            'mail.mailers.smtp.host' => 'smtp.gmail.com',
            'mail.mailers.smtp.port' => 465,
            'mail.mailers.smtp.username' => 'sender@example.com',
            'mail.mailers.smtp.password' => 'test-smtp-password',
        ]);

        // Seed an old stale 'queued' EmailLog (> 2 minutes old) -> loading Share page must auto-expire it & NEVER reload page!
        $staleLog = EmailLog::create([
            'template_slug' => 'share_candidates_with_client',
            'recipient_email' => 'old@example.com',
            'subject' => 'Stale Share',
            'body_preview' => 'Old',
            'delivery_status' => 'queued',
            'related_type' => JobRequirement::class,
            'related_id' => $this->job->id,
            'triggered_by' => $this->superAdmin->id,
        ]);
        EmailLog::whereKey($staleLog->id)->update(['created_at' => now()->subMinutes(5)]);

        $this->actingAs($this->superAdmin)
            ->get(route('jobs.share', $this->job))
            ->assertOk()
            ->assertDontSee('window.location.reload()', false);

        $this->assertSame('failed', $staleLog->fresh()->delivery_status);

        $candidate = Candidate::create([
            'full_name' => 'Instant Share Candidate',
            'mobile_number' => '9876540012',
            'assigned_recruiter_id' => $this->superAdmin->id,
            'created_by' => $this->superAdmin->id,
        ]);
        $application = CandidateApplication::create([
            'candidate_id' => $candidate->id,
            'job_requirement_id' => $this->job->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->superAdmin->id,
            'pipeline_stage' => 'screened',
        ]);

        $firstTransport = $this->mock(SmtpTransport::class, fn ($mock) => $mock
            ->shouldReceive('start')->once()->andThrow(new TransportException('Connection timed out')));
        $firstMailer = \Mockery::mock(Mailer::class);
        $firstMailer->shouldReceive('getSymfonyTransport')->once()->andReturn($firstTransport);
        $secondTransport = \Mockery::mock(SmtpTransport::class);
        $secondTransport->shouldReceive('start')->once();
        $secondMailer = \Mockery::mock(Mailer::class);
        $secondMailer->shouldReceive('getSymfonyTransport')->once()->andReturn($secondTransport);
        $secondMailer->shouldReceive('html')->once()->andReturn(\Mockery::mock(SentMessage::class));

        Mail::shouldReceive('build')->with(\Mockery::on(fn (array $config): bool => $config['port'] === 465))->once()->andReturn($firstMailer);
        Mail::shouldReceive('build')->with(\Mockery::on(fn (array $config): bool => $config['port'] === 587 && $config['require_tls']))->once()->andReturn($secondMailer);

        $this->actingAs($this->superAdmin)->post(route('jobs.share.send', $this->job), [
            'application_ids' => [$application->id],
            'to_emails' => 'client.hr@example.com',
            'subject' => 'Candidate shortlist',
            'body' => 'Please review these candidates.',
        ])->assertRedirect(route('jobs.share', $this->job))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $log = EmailLog::where('template_slug', 'share_candidates_with_client')->latest('id')->firstOrFail();
        $this->assertSame('smtp_accepted', $log->delivery_status);
        $this->assertDatabaseHas('client_submissions', ['candidate_application_id' => $application->id]);
        $this->assertSame(587, cache('ats_gmail_working_port'));

        $this->actingAs($this->superAdmin)
            ->getJson(route('jobs.share.status', $this->job))
            ->assertOk()
            ->assertJsonPath('status', 'smtp_accepted');
    }

    public function test_candidate_share_returns_202_once_and_its_fallback_can_deliver_without_a_second_send(): void
    {
        config(['mail.mailers.smtp.password' => 'test-smtp-password', 'queue.default' => 'database']);
        Bus::fake([SendCandidateShareEmail::class]);
        $payload = $this->sharePayload();
        $url = route('jobs.share.send', $this->job);

        $response = $this->actingAs($this->superAdmin)->postJson($url, $payload)
            ->assertAccepted()->assertJsonPath('status', 'queued')
            ->assertJsonPath('request_id', $payload['request_id']);
        $id = $response->json('id');
        $this->postJson($url, $payload)->assertAccepted()->assertJsonPath('id', $id);

        $this->assertDatabaseCount('email_logs', 1);
        $this->assertDatabaseCount('client_submissions', 0);
        Bus::assertDispatchedAfterResponseTimes(SendCandidateShareEmail::class, 1);
        $primary = Bus::dispatchedAfterResponse(SendCandidateShareEmail::class)->sole();
        $fallback = Bus::dispatched(SendCandidateShareEmail::class)->sole();
        $this->assertSame($id, $fallback->emailLogId);
        $mailer = Mail::mailer('array');
        Mail::shouldReceive('build')->once()->andReturn($mailer);

        $fallback->handle();
        $primary->handle();

        $this->getJson(route('jobs.share.status', [$this->job, 'request_id' => $payload['request_id']]))
            ->assertOk()->assertJsonPath('status', 'smtp_accepted')
            ->assertJsonPath('shared_ids', $payload['application_ids']);
        $this->assertDatabaseCount('client_submissions', 1);
    }

    public function test_candidate_share_status_only_tracks_the_requested_send_for_this_job_and_recruiter(): void
    {
        config(['mail.mailers.smtp.password' => 'test-smtp-password']);
        Bus::fake([SendCandidateShareEmail::class]);
        $payload = $this->sharePayload();
        $first = $this->actingAs($this->superAdmin)->postJson(route('jobs.share.send', $this->job), $payload)
            ->assertAccepted()->json('id');
        $payload['request_id'] = (string) Str::uuid();
        $this->postJson(route('jobs.share.send', $this->job), $payload)->assertAccepted();
        $link = route('jobs.share.status', [$this->job, 'id' => $first]);

        $this->getJson($link)->assertOk()->assertJsonPath('id', $first);
        $this->actingAs($this->recruiter)->getJson($link)->assertNotFound();
        $this->getJson(route('jobs.share.status', $this->job))->assertOk()->assertJsonPath('status', 'none');
        $this->postJson(route('jobs.share.send', $this->job), $payload)->assertForbidden();
        $this->assertDatabaseCount('email_logs', 2);
    }

    public function test_candidate_share_does_not_mark_sent_or_resend_when_smtp_acceptance_is_unknown(): void
    {
        config(['mail.mailers.smtp.password' => 'test-smtp-password']);
        $payload = $this->sharePayload();
        $mailer = \Mockery::mock(Mailer::class);
        $mailer->shouldReceive('getSymfonyTransport')->andReturn(null);
        $mailer->shouldReceive('html')->once()->andReturn(null);
        Mail::shouldReceive('build')->once()->andReturn($mailer);

        $response = $this->actingAs($this->superAdmin)->postJson(route('jobs.share.send', $this->job), $payload)
            ->assertAccepted();
        $this->getJson(route('jobs.share.status', [$this->job, 'id' => $response->json('id')]))
            ->assertOk()->assertJsonPath('status', 'failed')
            ->assertJsonPath('sent_at', null)->assertJsonPath('shared_ids', []);
        $this->postJson(route('jobs.share.send', $this->job), $payload)
            ->assertOk()->assertJsonPath('status', 'failed');
        $this->assertDatabaseCount('client_submissions', 0);
    }

    public function test_candidate_share_rejects_invalid_recipients_with_422_and_preserves_the_saved_template(): void
    {
        $payload = $this->sharePayload();
        $payload['to_emails'] = 'valid@example.com, invalid-email';

        $this->actingAs($this->superAdmin)->postJson(route('jobs.share.send', $this->job), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors(['to_emails']);

        $this->assertDatabaseCount('email_logs', 0);
        $this->assertSame($this->job->custom_fields_data, $this->job->fresh()->custom_fields_data);
    }

    public function test_candidate_share_requires_smtp_in_production_instead_of_recording_an_unsent_email(): void
    {
        $payload = $this->sharePayload();
        config(['mail.mailers.smtp.password' => null]);
        $this->app->detectEnvironment(fn (): string => 'production');
        $payload['_token'] = Str::random(40);
        $this->withSession(['_token' => $payload['_token']]);

        $this->actingAs($this->superAdmin)->postJson(route('jobs.share.send', $this->job), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors(['email']);
        $this->assertDatabaseCount('client_submissions', 0);
        $this->assertDatabaseCount('email_logs', 0);
    }

    public function test_candidate_share_waits_for_the_worker_to_read_resumes_and_reports_missing_files(): void
    {
        config(['mail.mailers.smtp.password' => 'test-smtp-password']);
        Bus::fake([SendCandidateShareEmail::class]);
        $payload = $this->sharePayload();
        Storage::fake('overflow');
        $record = StorageRecord::create([
            'disk' => 'overflow', 'category' => 'resume', 'file_path' => 'missing.pdf',
            'secure_filename' => 'missing.pdf', 'original_name' => 'resume.pdf', 'mime_type' => 'application/pdf',
            'extension' => 'pdf', 'size_bytes' => 64, 'sha256_checksum' => hash('sha256', 'missing'),
        ]);
        ResumeVersion::create([
            'candidate_id' => CandidateApplication::findOrFail($payload['application_ids'][0])->candidate_id,
            'version_number' => 1, 'storage_record_id' => $record->id, 'original_filename' => 'resume.pdf',
            'mime_type' => 'application/pdf', 'file_size_bytes' => 64, 'sha256_checksum' => $record->sha256_checksum,
            'is_primary' => true,
        ]);
        $payload['extra_attachment'] = UploadedFile::fake()->create('note.pdf', 12, 'application/pdf');
        $this->actingAs($this->superAdmin)->post(route('jobs.share.send', $this->job), $payload, ['Accept' => 'application/json'])
            ->assertAccepted();
        $job = Bus::dispatchedAfterResponse(SendCandidateShareEmail::class)->sole();
        $temporaryPath = $job->message['attachments'][1]['local_path'];
        $this->assertFileExists($temporaryPath);
        Mail::shouldReceive('build')->never();
        $job->handle();

        $this->assertFileDoesNotExist($temporaryPath);
        $this->assertDatabaseHas('email_logs', ['id' => $job->emailLogId, 'delivery_status' => 'failed']);
        $this->assertDatabaseCount('client_submissions', 0);
    }

    /** @return array{application_ids:list<int>, request_id:string, to_emails:string, subject:string, body:string} */
    private function sharePayload(): array
    {
        $candidate = Candidate::create([
            'full_name' => 'Client Share Candidate',
            'mobile_number' => '9876540031',
            'assigned_recruiter_id' => $this->superAdmin->id,
            'created_by' => $this->superAdmin->id,
        ]);
        $application = CandidateApplication::create([
            'candidate_id' => $candidate->id,
            'job_requirement_id' => $this->job->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->superAdmin->id,
            'pipeline_stage' => 'screened',
        ]);

        return [
            'application_ids' => [$application->id],
            'request_id' => (string) Str::uuid(),
            'to_emails' => 'client@example.com',
            'subject' => 'Candidate shortlist',
            'body' => 'Please review {{candidates_table}}',
        ];
    }

    public function test_share_email_never_deletes_permanent_candidate_resume_file_on_local_disk(): void
    {
        $tmpResumePath = storage_path('app/private/resumes/test_permanent_resume_'.uniqid().'.pdf');
        if (! is_dir(dirname($tmpResumePath))) {
            @mkdir(dirname($tmpResumePath), 0775, true);
        }
        file_put_contents($tmpResumePath, '%PDF-1.4 sample');

        try {
            $log = EmailLog::create([
                'template_slug' => 'share_candidates_with_client',
                'recipient_email' => 'client@example.com',
                'subject' => 'Resume Preservation Check',
                'body_preview' => 'Testing',
                'delivery_status' => 'queued',
                'related_type' => JobRequirement::class,
                'related_id' => $this->job->id,
                'triggered_by' => $this->superAdmin->id,
            ]);

            $job = new SendCandidateShareEmail($log->id, [
                'to' => ['client@example.com'],
                'cc' => [],
                'bcc' => [],
                'subject' => 'Resume Preservation Check',
                'html' => '<p>Hello</p>',
                'reply_email' => 'sender@example.com',
                'reply_name' => 'Sender',
                'attachments' => [[
                    'disk' => 'local',
                    'file_path' => 'resumes/'.basename($tmpResumePath),
                    'local_path' => $tmpResumePath,
                    'is_temp' => false,
                    'name' => 'Candidate_CV.pdf',
                    'mime' => 'application/pdf',
                ]],
            ], []);

            // Even when SMTP fails/runs, permanent candidate resume file MUST remain intact on disk!
            $job->failed(new \RuntimeException('Simulated failure'));

            $this->assertFileExists($tmpResumePath);
        } finally {
            @unlink($tmpResumePath);
        }
    }

    public function test_team_leader_can_view_and_move_all_candidates_forward_and_backward_in_pipeline(): void
    {
        $tlRole = Role::where('slug', 'team_leader')->firstOrFail();
        $teamLeader = User::create([
            'employee_code' => 'ORB-TL-PIPE1',
            'organisation_id' => $this->superAdmin->organisation_id,
            'role_id' => $tlRole->id,
            'name' => 'Team Leader Pipeline',
            'email' => 'tl.pipeline@orbitouch.test',
            'password' => bcrypt('Secret@123'),
            'is_active' => true,
        ]);

        // Candidate & application owned by Super Admin (NOT under TL's reporting_manager_id!)
        $adminCandidate = Candidate::create([
            'full_name' => 'Admin Sourced Candidate',
            'mobile_number' => '9876549988',
            'email' => 'admin.cand@example.com',
            'assigned_recruiter_id' => $this->superAdmin->id,
            'created_by' => $this->superAdmin->id,
        ]);
        $adminApp = CandidateApplication::create([
            'candidate_id' => $adminCandidate->id,
            'job_requirement_id' => $this->job->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->superAdmin->id,
            'pipeline_stage' => 'sourced',
        ]);

        // Candidate & application owned by an unassigned Recruiter (NOT under TL's reporting_manager_id!)
        $recCandidate = Candidate::create([
            'full_name' => 'Recruiter Sourced Candidate',
            'mobile_number' => '9876549977',
            'email' => 'rec.cand@example.com',
            'assigned_recruiter_id' => $this->recruiter->id,
            'created_by' => $this->recruiter->id,
        ]);
        $recApp = CandidateApplication::create([
            'candidate_id' => $recCandidate->id,
            'job_requirement_id' => $this->job->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->recruiter->id,
            'pipeline_stage' => 'screened',
        ]);

        // TL sees both candidates on Job Tracker (with direct Forward/Back stage jumper) & Visual Pipeline
        $this->actingAs($teamLeader)
            ->get(route('jobs.show', $this->job))
            ->assertOk()
            ->assertSee('Admin Sourced Candidate')
            ->assertSee('Recruiter Sourced Candidate')
            ->assertSee('Move to Any Stage (Forward / Back)');

        $this->actingAs($teamLeader)
            ->get(route('pipeline.index'))
            ->assertOk()
            ->assertSee('Admin Sourced Candidate')
            ->assertSee('Recruiter Sourced Candidate');

        // TL moves Admin's candidate FORWARD (sourced -> interview_scheduled -> joined) and BACKWARD (joined -> screened)
        $this->actingAs($teamLeader)
            ->postJson(route('applications.transition', $adminApp), [
                'target_stage' => 'interview_scheduled',
                'lock_version' => $adminApp->lock_version,
            ])
            ->assertOk()
            ->assertJsonPath('new_stage', 'interview_scheduled');

        $this->actingAs($teamLeader)
            ->postJson(route('applications.transition', $adminApp), [
                'target_stage' => 'joined',
                'lock_version' => $adminApp->fresh()->lock_version,
            ])
            ->assertOk()
            ->assertJsonPath('new_stage', 'joined');

        $this->actingAs($teamLeader)
            ->postJson(route('applications.transition', $adminApp), [
                'target_stage' => 'screened',
                'lock_version' => $adminApp->fresh()->lock_version,
            ])
            ->assertOk()
            ->assertJsonPath('new_stage', 'screened');

        // TL also moves unassigned Recruiter's candidate backward (screened -> sourced)
        $this->actingAs($teamLeader)
            ->postJson(route('applications.transition', $recApp), [
                'target_stage' => 'sourced',
                'lock_version' => $recApp->lock_version,
            ])
            ->assertOk()
            ->assertJsonPath('new_stage', 'sourced');

        // Recruiter STILL remains isolated and cannot move Admin's candidate
        $this->actingAs($this->recruiter)
            ->postJson(route('applications.transition', $adminApp), [
                'target_stage' => 'submitted',
                'lock_version' => $adminApp->fresh()->lock_version,
            ])
            ->assertForbidden();
    }

    public function test_share_email_places_candidates_table_below_intro_lines_and_above_signature_when_placeholder_removed(): void
    {
        config([
            'mail.mailers.smtp.host' => 'smtp.gmail.com',
            'mail.mailers.smtp.port' => 587,
            'mail.mailers.smtp.username' => 'orbitouch.neetu@gmail.com',
            'mail.mailers.smtp.password' => 'test-app-password',
        ]);
        Bus::fake([SendCandidateShareEmail::class]);

        $candidate = Candidate::create([
            'full_name' => 'Chiragkumar Chauhan',
            'mobile_number' => '9601287669',
            'email' => 'chirag@example.com',
            'assigned_recruiter_id' => $this->superAdmin->id,
            'created_by' => $this->superAdmin->id,
        ]);
        $application = CandidateApplication::create([
            'candidate_id' => $candidate->id,
            'job_requirement_id' => $this->job->id,
            'client_id' => $this->client->id,
            'recruiter_id' => $this->superAdmin->id,
            'pipeline_stage' => 'screened',
        ]);

        $bodyWithoutPlaceholder = "Dear Payal,\n\nHope you are doing well!\n\nPlease find the profiles below, and help us with the feedback.\n\nJyoti Shah\n9211711373";

        $this->actingAs($this->superAdmin)
            ->postJson(route('jobs.share.send', $this->job), [
                'application_ids' => [$application->id],
                'to_emails' => 'client@example.com',
                'subject' => 'Profiles || Quality Control Head',
                'body' => $bodyWithoutPlaceholder,
                'attach_resumes' => '0',
            ])
            ->assertStatus(202);

        $dispatched = Bus::dispatchedAfterResponse(SendCandidateShareEmail::class)->sole();
        $html = $dispatched->message['html'];

        $posDear = strpos($html, 'Dear Payal,');
        $posHope = strpos($html, 'Hope you are doing well!');
        $posIntro = strpos($html, 'Please find the profiles below, and help us with the feedback.');
        $posTable = strpos($html, '<table');
        $posSig = strpos($html, 'Jyoti Shah');

        $this->assertNotFalse($posDear);
        $this->assertNotFalse($posHope);
        $this->assertNotFalse($posIntro);
        $this->assertNotFalse($posTable);
        $this->assertNotFalse($posSig);

        $this->assertLessThan($posHope, $posDear);
        $this->assertLessThan($posIntro, $posHope);
        $this->assertLessThan($posTable, $posIntro);
        $this->assertLessThan($posSig, $posTable);
    }
}
