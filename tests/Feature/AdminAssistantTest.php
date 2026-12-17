<?php

namespace Tests\Feature;

use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Client;
use App\Models\InterviewRecord;
use App\Models\JobRequirement;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Services\AtsHealthMonitor;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminAssistantTest extends TestCase
{
    use RefreshDatabase;

    public function test_assistant_page_and_actions_require_super_admin_context(): void
    {
        $admin = $this->admin();
        $recruiter = User::factory()->create(['is_active' => true, 'role_id' => Role::where('slug', 'recruiter')->value('id')]);

        $this->actingAs($recruiter)->get(route('dashboard'))->assertOk()->assertDontSee('dashboard-assistant-launcher');
        $this->get(route('admin.assistant.index', ['panel' => 1]))->assertForbidden();
        $this->postJson(route('admin.assistant.preview'), ['message' => 'System health'])->assertForbidden();
        $this->postJson(route('admin.assistant.confirm'), ['assistant_token' => 'invalid'])->assertForbidden();
        $this->actingAs($admin)->withSession(['view_as_user_id' => $recruiter->id])
            ->get(route('admin.assistant.index'))->assertForbidden();
        $this->withSession(['view_as_user_id' => $recruiter->id])->get(route('dashboard'))->assertOk()->assertDontSee('dashboard-assistant-launcher');
        $this->withSession(['view_as_user_id' => null])->get(route('dashboard'))
            ->assertOk()->assertSee('dashboard-assistant-launcher');
        $this->get(route('admin.assistant.index', ['panel' => 1]))
            ->assertOk()->assertSee('Attach résumé')->assertDontSee('Open Assistant');
        $this->get(route('admin.assistant.index'))
            ->assertOk()->assertSee('ATS Assistant')->assertSee('What should we check?');
    }

    public function test_preview_matches_open_jobs_without_creating_candidate_and_confirmation_adds_round_two(): void
    {
        Storage::fake('local');
        $this->actingAs($this->admin());
        $job = $this->job();
        $closed = $this->job('successfully_closed');
        $resume = $this->resume();

        $preview = $this->postJson(route('admin.assistant.preview'), [
            'message' => "Isko {$job->job_code} mein 2nd round mein add krde",
            'resume_file' => $resume,
        ])->assertOk()
            ->assertJsonPath('profile.full_name', 'Neha Rao')
            ->assertJsonPath('matches.0.code', $job->job_code)
            ->assertJsonMissing(['code' => $closed->job_code])
            ->assertJsonPath('draft.stage', 'Round 2');
        $this->assertDatabaseCount('candidates', 0);
        $this->assertDatabaseCount('candidate_applications', 0);

        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $token = $preview->json('draft.token');
        $this->postJson(route('candidates.store'), [
            'assistant_token' => $token,
            'resume_file' => UploadedFile::fake()->createWithContent('wrong.txt', 'Other Candidate'),
            'full_name' => 'Neha Rao', 'mobile_number' => '9812345678',
        ])->assertUnprocessable()->assertJsonValidationErrors('preview');

        $payload = [
            'assistant_token' => $token, 'resume_file' => $resume, 'resume_autofilled' => '1',
            'full_name' => 'Neha Rao', 'mobile_number' => '9812345678', 'email' => 'neha.rao@example.com',
            'job_requirement_id' => $closed->id,
        ];
        $this->postJson(route('candidates.store'), $payload)->assertCreated()
            ->assertJsonPath('job_url', route('jobs.show', $job));

        $candidate = Candidate::sole();
        $application = CandidateApplication::sole();
        $this->assertSame($candidate->id, $application->candidate_id);
        $this->assertSame($job->id, $application->job_requirement_id);
        $this->assertSame('interview_in_progress', $application->pipeline_stage);
        $this->assertSame('pending', $candidate->consent_status);
        $this->assertDatabaseHas('resume_versions', ['candidate_id' => $candidate->id, 'is_primary' => true]);
        $this->assertDatabaseCount('interview_records', 0);
        $this->assertDatabaseHas('audit_logs', ['auditable_id' => $application->id, 'action' => 'assistant.application_confirmed']);

        $this->postJson(route('candidates.store'), $payload)->assertUnprocessable()->assertJsonValidationErrors('candidate');
        $this->assertDatabaseCount('candidate_applications', 1);
        $this->postJson(route('admin.assistant.preview'), ['message' => "Show Round 2 in {$job->job_code}"])
            ->assertOk()->assertJsonPath('records.0.title', 'Neha Rao');
    }

    public function test_existing_candidate_preview_is_explicit_and_stale_confirmation_is_rejected(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $job = $this->job();
        $candidate = Candidate::create([
            'full_name' => 'Neha Rao', 'mobile_number' => '9812345678',
            'assigned_recruiter_id' => $admin->id, 'created_by' => $admin->id,
        ]);

        $this->postJson(route('admin.assistant.preview'), [
            'resume_file' => $this->resume(), 'job_id' => $job->id, 'stage' => 'interview_in_progress',
        ])->assertOk()->assertJsonPath('candidates.0.id', $candidate->id)->assertJsonMissingPath('draft');
        $this->assertDatabaseCount('candidate_applications', 0);

        $confirm = $this->postJson(route('admin.assistant.preview'), [
            'candidate_id' => $candidate->id, 'job_id' => $job->id, 'stage' => 'interview_in_progress',
        ])->assertOk()->json('draft.token');
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $this->postJson(route('admin.assistant.confirm'), ['assistant_token' => $confirm])->assertOk();
        $application = CandidateApplication::sole();
        $this->assertSame('interview_in_progress', $application->pipeline_stage);

        $move = $this->postJson(route('admin.assistant.preview'), [
            'message' => "Move {$candidate->candidate_code} to {$job->job_code} Round 1",
        ])->assertOk()->json('draft.token');
        $application->increment('lock_version');
        $this->postJson(route('admin.assistant.confirm'), ['assistant_token' => $move])
            ->assertUnprocessable()->assertJsonValidationErrors('preview');
        $this->assertSame('interview_in_progress', $application->refresh()->pipeline_stage);
        $this->assertDatabaseCount('candidates', 1);
    }

    public function test_confirmation_checks_job_open_status_again(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $job = $this->job();
        $candidate = Candidate::create([
            'full_name' => 'Dev Sharma', 'mobile_number' => '9812345679',
            'assigned_recruiter_id' => $admin->id, 'created_by' => $admin->id,
        ]);
        $draft = $this->postJson(route('admin.assistant.preview'), [
            'candidate_id' => $candidate->id, 'job_id' => $job->id,
        ])->assertOk()->json('draft.token');
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $job->update(['status' => 'cancelled']);

        $this->postJson(route('admin.assistant.confirm'), ['assistant_token' => $draft])
            ->assertUnprocessable()->assertJsonValidationErrors('job');
        $this->assertDatabaseCount('candidate_applications', 0);
    }

    public function test_scheduled_health_monitor_records_new_incidents_once_and_records_recovery(): void
    {
        $this->actingAs($this->admin());
        DB::table('failed_jobs')->insert([
            'uuid' => 'test-failed-job', 'connection' => 'database', 'queue' => 'default',
            'payload' => 'private job payload', 'exception' => 'private error detail', 'failed_at' => now(),
        ]);

        $monitor = app(AtsHealthMonitor::class);
        $monitor->check();
        $monitor->check();
        $this->assertSame(2, DB::table('notifications')->where('category', 'assistant_health')->count());
        $this->postJson(route('admin.assistant.preview'), ['message' => 'System health'])
            ->assertOk()->assertJsonPath('health.failed_jobs', 1)
            ->assertJsonPath('health.issues.queue_failed', 'Background jobs have failed. Review them before retrying.')
            ->assertDontSee('private error detail')->assertDontSee('private job payload');

        DB::table('failed_jobs')->where('uuid', 'test-failed-job')->delete();
        $monitor->check();
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'assistant.health.recovered',
            'reason' => 'Resolved: Background jobs have failed. Review them before retrying.',
        ]);
    }

    public function test_chat_answers_hinglish_and_remembers_read_only_interview_context(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 16)->setTime(19, 30));
        $this->actingAs($this->admin());
        $job = $this->job();
        $otherJob = $this->job();
        $candidate = Candidate::create(['full_name' => 'Riya Singh', 'mobile_number' => '9812345671']);

        foreach ([$job, $otherJob] as $posting) {
            $application = CandidateApplication::create([
                'candidate_id' => $candidate->id, 'job_requirement_id' => $posting->id, 'client_id' => $posting->client_id,
            ]);
            InterviewRecord::create([
                'candidate_application_id' => $application->id, 'candidate_id' => $candidate->id,
                'job_requirement_id' => $posting->id, 'client_id' => $posting->client_id, 'round_name' => 'Round 1',
                'status' => 'scheduled', 'interview_date' => '2026-12-18', 'interview_time' => '10:30',
            ]);
        }
        $url = route('admin.assistant.preview');
        $this->postJson($url, ['message' => 'kya kya kaam kr skta hai ?'])
            ->assertOk()->assertJsonPath('read_only', true)->assertSee('Main ATS records');
        $this->postJson($url, ['message' => 'Aaj ke interviews'])
            ->assertOk()->assertJsonCount(0, 'records')->assertSee('17 Dec 2026');
        $result = $this->postJson($url, ['message' => "Aaj ke interviews {$job->job_code}"])
            ->assertOk()->assertJsonPath('context.job_code', $job->job_code);
        $this->postJson($url, ['message' => 'Aur kal?', 'context' => $result->json('context')])
            ->assertOk()->assertJsonCount(1, 'records')->assertJsonPath('records.0.title', 'Riya Singh')
            ->assertSee('10:30 AM');
        $this->postJson($url, ['message' => 'Kal ke interviews', 'context' => $result->json('context')])
            ->assertOk()->assertJsonCount(2, 'records');
        $this->postJson($url, ['message' => 'Show interviews on 31/02/2026'])
            ->assertOk()->assertJsonMissingPath('records')->assertSee('Which day');
        $this->postJson($url, ['message' => "Move {$candidate->candidate_code} to this job Round 2", 'context' => $result->json('context')])
            ->assertOk()->assertJsonMissingPath('draft');
        $this->postJson($url, ['message' => 'Who is in Round 2?'])
            ->assertOk()->assertJsonPath('context.topic', 'round_two');
        $this->postJson($url, ['message' => $job->job_code, 'context' => ['topic' => 'round_two']])
            ->assertOk()->assertJsonPath('context.job_code', $job->job_code);
        $this->assertDatabaseCount('candidate_applications', 2);
    }

    public function test_scheduled_assistant_sends_one_daily_internal_brief_to_active_super_admins(): void
    {
        $admin = $this->admin();
        User::factory()->create(['is_active' => true, 'role_id' => Role::where('slug', 'recruiter')->value('id')]);
        $this->travelTo(now('UTC')->setDate(2026, 12, 17)->setTime(3, 44));
        Task::create(['title' => 'Confirm Dev for interview', 'due_date' => '2026-12-16', 'assigned_to' => $admin->id]);
        Task::create(['title' => 'Review feedback today', 'due_date' => '2026-12-17', 'assigned_to' => $admin->id]);

        $this->artisan('ats:assistant-check')->assertSuccessful();
        $this->assertSame(0, DB::table('notifications')->where('category', 'assistant_brief')->count());
        $this->travel(1)->minutes();
        $this->artisan('ats:assistant-check')->assertSuccessful();
        $this->artisan('ats:assistant-check')->assertSuccessful();
        $this->assertSame(1, DB::table('notifications')->where('category', 'assistant_brief')->count());
        $this->assertDatabaseHas('notifications', [
            'category' => 'assistant_brief', 'notifiable_id' => $admin->id,
            'action_url' => route('admin.assistant.index', ['brief' => 1], false),
        ]);

        $this->actingAs($admin)->postJson(route('admin.assistant.preview'), ['message' => 'What needs attention?'])
            ->assertOk()->assertJsonPath('metrics.1.value', 1);
        $this->postJson(route('admin.assistant.preview'), ['message' => 'Aaj ke follow-ups'])
            ->assertOk()->assertJsonPath('records.0.title', 'Review feedback today');
        $this->postJson(route('admin.assistant.preview'), ['message' => 'Meri absence mein kya hua?'])
            ->assertOk()->assertJsonPath('metrics.3.label', 'New system incidents');
        $this->travel(1)->day();
        $this->artisan('ats:assistant-check')->assertSuccessful();
        $this->assertSame(2, DB::table('notifications')->where('category', 'assistant_brief')->count());
    }

    private function admin(): User
    {
        (new DatabaseSeeder)->seedCoreFoundation();

        return User::query()->whereHas('role', fn ($query) => $query->where('slug', 'super_admin'))->firstOrFail();
    }

    private function job(string $status = 'sourcing_in_progress'): JobRequirement
    {
        $client = Client::firstOrCreate(['company_name' => 'Maple Services'], ['status' => 'active', 'primary_hr_name' => 'Test HR', 'primary_hr_email' => 'hr@example.test', 'primary_hr_phone' => '9812345670']);

        return JobRequirement::create([
            'client_id' => $client->id, 'title' => 'PHP Developer', 'location' => 'Noida',
            'status' => $status, 'openings_count' => 2, 'min_experience' => 2,
            'required_skills' => ['PHP', 'Laravel', 'PostgreSQL'],
        ]);
    }

    private function resume(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('candidate.txt', implode("\n", [
            'Candidate Name: Neha Rao', 'Mobile: 9812345678', 'Email: neha.rao@example.com',
            'Current Location: Noida', 'Total Experience: 3 years', 'Technical Skills: PHP, Laravel',
        ]));
    }
}
