<?php

namespace Tests\Feature;

use App\Models\AtsNotification;
use App\Models\Candidate;
use App\Models\Client;
use App\Models\JobAssignment;
use App\Models\JobRequirement;
use App\Models\Role;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use App\Services\FollowUpReminderService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FollowUpReminderNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected User $superAdmin;

    protected User $recruiter1;

    protected User $recruiter2;

    protected Client $client;

    protected JobRequirement $job;

    protected Candidate $candidate;

    protected function setUp(): void
    {
        parent::setUp();
        (new DatabaseSeeder)->seedCoreFoundation();

        $this->superAdmin = User::where('email', 'admin@orbitouch-hr.com')->firstOrFail();
        $managerRole = Role::where('slug', 'manager')->firstOrFail();
        $recruiterRole = Role::where('slug', 'recruiter')->firstOrFail();

        $manager = User::create([
            'employee_code' => 'ORB-MGR-901',
            'role_id' => $managerRole->id,
            'name' => 'Lead Manager',
            'email' => 'lead.mgr@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $team = Team::create([
            'code' => 'ORB-TM-901',
            'name' => 'Reminder Test Team',
            'manager_id' => $manager->id,
            'is_active' => true,
        ]);

        $this->recruiter1 = User::create([
            'employee_code' => 'ORB-REC-901',
            'role_id' => $recruiterRole->id,
            'team_id' => $team->id,
            'name' => 'Riya Recruiter',
            'email' => 'riya.recruiter@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $this->recruiter2 = User::create([
            'employee_code' => 'ORB-REC-902',
            'role_id' => $recruiterRole->id,
            'team_id' => $team->id,
            'name' => 'Kabir Recruiter',
            'email' => 'kabir.recruiter@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $this->client = Client::create([
            'company_name' => 'Orbit Tech Corp',
            'industry' => 'IT',
            'primary_hr_name' => 'Neha Sharma',
            'primary_hr_phone' => '+91 9811122233',
            'primary_hr_email' => 'neha@orbittech.example.com',
        ]);

        $this->job = JobRequirement::create([
            'job_code' => 'JOB-REM-001',
            'client_id' => $this->client->id,
            'title' => 'Senior Laravel Engineer',
            'location' => 'Bengaluru',
            'openings' => 2,
            'status' => 'open',
            'assigned_team_id' => $team->id,
            'primary_recruiter_id' => $this->recruiter1->id,
            'created_by' => $this->superAdmin->id,
        ]);

        JobAssignment::create([
            'job_requirement_id' => $this->job->id,
            'recruiter_id' => $this->recruiter1->id,
            'assigned_by' => $this->superAdmin->id,
            'role' => 'primary',
            'is_active' => true,
        ]);

        $this->candidate = Candidate::create([
            'candidate_code' => 'CND-REM-001',
            'full_name' => 'Ananya Verma',
            'mobile_number' => '9876543210',
            'email' => 'ananya.verma@example.com',
            'current_location' => 'Bengaluru',
            'created_by' => $this->recruiter1->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_default_15_min_and_5_min_reminders_fire_for_recruiter_and_super_admin_without_duplication(): void
    {
        // Freeze time to 13:30 IST
        Carbon::setTestNow(Carbon::parse('2026-12-23 13:30:00', FollowUpReminderService::TIMEZONE));

        $this->actingAs($this->recruiter1)
            ->post(route('tasks.store'), [
                'title' => 'Call Ananya for interview slot',
                'task_type' => 'call_candidate',
                'priority' => 'high',
                'due_date' => '2026-12-23',
                'due_time' => '14:00',
                'candidate_id' => $this->candidate->id,
                'job_requirement_id' => $this->job->id,
                'reminder_before_minutes' => 15,
                'second_reminder_before_minutes' => 5,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $task = Task::where('title', 'Call Ananya for interview slot')->firstOrFail();
        $this->assertSame(15, $task->reminder_before_minutes);
        $this->assertSame(5, $task->second_reminder_before_minutes);
        $this->assertNull($task->first_reminder_sent_at);

        // 20 minutes before (13:40 IST) -> no reminders yet
        Carbon::setTestNow(Carbon::parse('2026-12-23 13:40:00', FollowUpReminderService::TIMEZONE));
        $this->actingAs($this->recruiter1)
            ->getJson(route('notifications.live-poll'))
            ->assertOk()
            ->assertJsonPath('unread_count', 0);

        // 15 minutes before (13:45 IST) -> 1st reminder fires for Recruiter 1 AND Super Admin
        Carbon::setTestNow(Carbon::parse('2026-12-23 13:45:00', FollowUpReminderService::TIMEZONE));
        $recruiterPoll = $this->actingAs($this->recruiter1)
            ->getJson(route('notifications.live-poll'))
            ->assertOk()
            ->assertJsonPath('unread_count', 1);

        $this->assertSame('followup_reminder', $recruiterPoll->json('notifications.0.category'));
        $this->assertSame($task->id, $recruiterPoll->json('notifications.0.task_id'));
        $this->assertFalse($recruiterPoll->json('notifications.0.is_urgent'));

        // Re-polling at 13:46 must NOT duplicate the 1st reminder
        Carbon::setTestNow(Carbon::parse('2026-12-23 13:46:00', FollowUpReminderService::TIMEZONE));
        $this->actingAs($this->recruiter1)
            ->getJson(route('notifications.live-poll'))
            ->assertOk()
            ->assertJsonPath('unread_count', 1);

        // Super Admin also received the 1st reminder labeled with [Riya Recruiter]
        $adminPoll = $this->actingAs($this->superAdmin)
            ->getJson(route('notifications.live-poll'))
            ->assertOk()
            ->assertJsonPath('unread_count', 1);
        $this->assertStringContainsString('[Riya Recruiter]', (string) $adminPoll->json('notifications.0.title'));

        // Unrelated Recruiter 2 must receive ZERO notifications
        $this->actingAs($this->recruiter2)
            ->getJson(route('notifications.live-poll'))
            ->assertOk()
            ->assertJsonPath('unread_count', 0);

        // 5 minutes before (13:55 IST), task is STILL pending -> 2nd urgent reminder fires for Recruiter 1 & Super Admin
        Carbon::setTestNow(Carbon::parse('2026-12-23 13:55:00', FollowUpReminderService::TIMEZONE));
        $urgentPoll = $this->actingAs($this->recruiter1)
            ->getJson(route('notifications.live-poll'))
            ->assertOk()
            ->assertJsonPath('unread_count', 2);

        $categories = collect($urgentPoll->json('notifications'))->pluck('category')->all();
        $this->assertContains('followup_reminder_urgent', $categories);

        $adminUrgentPoll = $this->actingAs($this->superAdmin)
            ->getJson(route('notifications.live-poll'))
            ->assertOk()
            ->assertJsonPath('unread_count', 2);

        $adminUrgentNotif = collect($adminUrgentPoll->json('notifications'))
            ->firstWhere('category', 'followup_reminder_urgent');
        $this->assertNotNull($adminUrgentNotif);
        $this->assertStringContainsString('[Riya Recruiter]', (string) $adminUrgentNotif['title']);
    }

    public function test_completing_followup_after_first_reminder_prevents_second_reminder(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-23 15:00:00', FollowUpReminderService::TIMEZONE));

        $this->actingAs($this->recruiter1)
            ->post(route('tasks.store'), [
                'title' => 'Confirm candidate joining docs',
                'task_type' => 'confirm_joining',
                'priority' => 'critical',
                'due_date' => '2026-12-23',
                'due_time' => '16:00',
                'reminder_before_minutes' => 15,
                'second_reminder_before_minutes' => 5,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $task = Task::where('title', 'Confirm candidate joining docs')->firstOrFail();

        // 15 minutes before (15:45 IST) -> 1st reminder sent to Recruiter & Admin
        Carbon::setTestNow(Carbon::parse('2026-12-23 15:45:00', FollowUpReminderService::TIMEZONE));
        $this->actingAs($this->recruiter1)
            ->getJson(route('notifications.live-poll'))
            ->assertOk()
            ->assertJsonPath('unread_count', 1);

        // Recruiter marks task completed via 1-click JSON action from floating alert
        $this->actingAs($this->recruiter1)
            ->postJson(route('tasks.complete', $task))
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        $task->refresh();
        $this->assertSame('completed', $task->status);
        $this->assertNotNull($task->completed_at);

        // Unread notification for recruiter is automatically marked read
        $this->assertSame(
            0,
            AtsNotification::where('notifiable_id', $this->recruiter1->id)->whereNull('read_at')->count()
        );

        // 5 minutes before (15:55 IST) -> 2nd reminder MUST NOT fire for either Recruiter or Super Admin
        Carbon::setTestNow(Carbon::parse('2026-12-23 15:55:00', FollowUpReminderService::TIMEZONE));
        $dispatched = app(FollowUpReminderService::class)->dispatchDueReminders();
        $this->assertSame(0, $dispatched);

        $this->assertSame(
            0,
            AtsNotification::where('category', 'followup_reminder_urgent')->count()
        );
    }

    public function test_recruiter_can_customize_reminder_lead_times_and_views_render_controls(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-23 10:00:00', FollowUpReminderService::TIMEZONE));

        $this->actingAs($this->recruiter1)
            ->post(route('tasks.store'), [
                'title' => 'Follow up with HR on shortlist',
                'task_type' => 'request_client_feedback',
                'priority' => 'medium',
                'due_date' => '2026-12-23',
                'due_time' => '11:30',
                'reminder_before_minutes' => 30,
                'second_reminder_before_minutes' => 10,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $task = Task::where('title', 'Follow up with HR on shortlist')->firstOrFail();
        $this->assertSame(30, $task->reminder_before_minutes);
        $this->assertSame(10, $task->second_reminder_before_minutes);

        // 35 min before (10:55 IST) -> nothing yet
        Carbon::setTestNow(Carbon::parse('2026-12-23 10:55:00', FollowUpReminderService::TIMEZONE));
        $this->artisan('ats:send-followup-reminders')->assertExitCode(0);
        $this->assertSame(0, AtsNotification::where('category', 'followup_reminder')->count());

        // 30 min before (11:00 IST) -> 1st reminder fires via Artisan command
        Carbon::setTestNow(Carbon::parse('2026-12-23 11:00:00', FollowUpReminderService::TIMEZONE));
        $this->artisan('ats:send-followup-reminders')->assertExitCode(0);
        $this->assertSame(2, AtsNotification::where('category', 'followup_reminder')->count()); // Recruiter + Super Admin

        // 10 min before (11:20 IST) -> 2nd urgent reminder fires
        Carbon::setTestNow(Carbon::parse('2026-12-23 11:20:00', FollowUpReminderService::TIMEZONE));
        $this->artisan('ats:send-followup-reminders')->assertExitCode(0);
        $this->assertSame(2, AtsNotification::where('category', 'followup_reminder_urgent')->count());

        // Tasks & Job pages render reminder timing controls
        $this->actingAs($this->recruiter1)
            ->get(route('tasks.index'))
            ->assertOk()
            ->assertSee('1st Reminder (Before Due Time)')
            ->assertSee('2nd Reminder (If Still Not Done)')
            ->assertSee('30m & 10m before');

        $this->actingAs($this->recruiter1)
            ->get(route('jobs.show', $this->job))
            ->assertOk()
            ->assertSee('Schedule Follow-up Reminder');
    }

    public function test_super_admin_own_task_sends_single_notification_without_duplicate(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-23 12:00:00', FollowUpReminderService::TIMEZONE));

        $this->actingAs($this->superAdmin)
            ->post(route('tasks.store'), [
                'title' => 'Review client SLA renewal',
                'task_type' => 'request_client_feedback',
                'priority' => 'high',
                'assigned_to' => $this->superAdmin->id,
                'due_date' => '2026-12-23',
                'due_time' => '12:30',
                'reminder_before_minutes' => 15,
                'second_reminder_before_minutes' => 5,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        Carbon::setTestNow(Carbon::parse('2026-12-23 12:15:00', FollowUpReminderService::TIMEZONE));
        $dispatched = app(FollowUpReminderService::class)->dispatchDueReminders();
        $this->assertSame(1, $dispatched);
        $this->assertSame(
            1,
            AtsNotification::where('notifiable_id', $this->superAdmin->id)
                ->where('category', 'followup_reminder')
                ->count()
        );
    }
}
