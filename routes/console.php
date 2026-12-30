<?php

use App\Models\AtsNotification;
use App\Models\InterviewRecord;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Services\AssistantDuty;
use App\Services\BackupService;
use App\Services\CredentialVaultService;
use App\Services\FollowUpReminderService;
use App\Services\StorageManagementService;
use App\Services\TeamProvisioningService;
use App\Services\WhatsAppSchedulingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schedule;

Artisan::command('ats:ensure-foundation', function () {
    if (Role::count() === 0 || User::withTrashed()->count() === 0) {
        (new DatabaseSeeder)->seedCoreFoundation();
        $this->info('Initial core foundation bootstrapped.');
    } else {
        $this->info('Existing workspace data detected — skipping initial foundation seed (zero records touched).');
    }
})->purpose('Bootstrap core roles, permissions, and initial admin ONLY once when database is completely empty');

Artisan::command('ats:provision-team {--force}', function (TeamProvisioningService $teamProvisioner) {
    (new DatabaseSeeder)->seedCoreFoundation();
    $result = $teamProvisioner->ensureCompanyTeamRoster((bool) $this->option('force'));
    $this->info("OrbiTouch Team Roster synced: {$result['created']} created, {$result['skipped']} already existed (untouched).");
})->purpose('Safely provision the 18 OrbiTouch employees without overwriting existing accounts');

Artisan::command('ats:reset-admin {email=admin@orbitouch-hr.com} {password=OrbiTouch@2026!}', function () {
    $org = (new DatabaseSeeder)->seedCoreFoundation();
    $role = Role::where('slug', 'super_admin')->firstOrFail();
    $email = strtolower(trim((string) $this->argument('email')));
    $plainPassword = (string) $this->argument('password');

    $existing = User::withTrashed()->where('email', $email)->first();

    $user = User::withTrashed()->updateOrCreate(
        ['email' => $email],
        [
            'employee_code' => $existing?->employee_code ?: 'ORB-ADM-001',
            'organisation_id' => $org->id,
            'role_id' => $role->id,
            'name' => $existing?->name ?: 'Super Admin',
            'designation' => $existing?->designation ?: 'Managing Director & Super Admin',
            'email_verified_at' => now(),
            'password' => Hash::make($plainPassword),
            'is_active' => true,
            'failed_login_attempts' => 0,
            'locked_until' => null,
            'deleted_at' => null,
        ]
    );

    app(CredentialVaultService::class)->recordIssuedPassword($user, $plainPassword, 'CLI ats:reset-admin');

    $this->info("Super Admin ready -> Email: {$user->email}");
})->purpose('Ensure or reset the Super Admin account credentials and unlock login');

Artisan::command('ats:backup {--type=full}', function (BackupService $backupService) {
    $log = $backupService->createEncryptedBackup((string) $this->option('type'));
    $this->info("Encrypted backup [{$log->backup_code}] completed ({$log->size_bytes} bytes).");
})->purpose('Create an encrypted daily backup of OrbiTouch ATS database and private document vault');

Artisan::command('ats:storage-check', function (StorageManagementService $storageService) {
    $level = $storageService->checkAndNotifyThresholds();
    $metrics = $storageService->getStorageMetrics();
    $this->info("Storage utilisation: {$metrics['utilisation_percent']}% (Alert: ".($level ?? 'None').').');
})->purpose('Inspect Hostinger 20 GB storage utilisation and emit 70%/85%/95% alerts');

Artisan::command('ats:send-reminders', function () {
    $today = Carbon::today()->toDateString();

    $overdueTasks = Task::whereIn('status', ['pending', 'in_progress'])
        ->whereDate('due_date', '<', $today)
        ->limit(50)
        ->get();

    foreach ($overdueTasks as $task) {
        if (! $task->assigned_to) {
            continue;
        }
        $title = "Overdue Follow-up: {$task->title}";
        $alreadySent = AtsNotification::where('notifiable_type', User::class)
            ->where('notifiable_id', $task->assigned_to)
            ->where('category', 'overdue_followup')
            ->whereDate('created_at', $today)
            ->get()
            ->contains(fn (AtsNotification $n) => ($n->data['title'] ?? '') === $title);

        if (! $alreadySent) {
            AtsNotification::sendToUser(
                $task->assigned_to,
                $title,
                "Task was due on {$task->due_date->format('d M Y')}.",
                'overdue_followup',
                '/tasks?filter=overdue'
            );
        }
    }

    $todaysInterviews = InterviewRecord::with(['candidate', 'jobRequirement', 'candidateApplication'])
        ->whereDate('interview_date', $today)
        ->whereIn('status', ['scheduled', 'rescheduled'])
        ->get();

    foreach ($todaysInterviews as $interview) {
        $recruiterId = $interview->candidateApplication?->recruiter_id;
        if ($recruiterId) {
            $title = "Today's Interview: {$interview->round_name} ({$interview->interview_code})";
            $alreadySent = AtsNotification::where('notifiable_type', User::class)
                ->where('notifiable_id', $recruiterId)
                ->where('category', 'upcoming_interview')
                ->whereDate('created_at', $today)
                ->get()
                ->contains(fn (AtsNotification $n) => ($n->data['title'] ?? '') === $title);

            if (! $alreadySent) {
                AtsNotification::sendToUser(
                    $recruiterId,
                    $title,
                    "{$interview->candidate?->full_name} at {$interview->interview_time} ({$interview->jobRequirement?->title}).",
                    'upcoming_interview',
                    '/interviews?date='.$today
                );
            }
        }
    }

    $this->info('Dispatched overdue task and interview reminders.');
})->purpose('Send daily overdue follow-up and interview reminders');

Artisan::command('ats:send-followup-reminders', function (FollowUpReminderService $reminders): void {
    $count = $reminders->dispatchDueReminders();
    $this->info("Dispatched {$count} follow-up reminder notification(s).");
})->purpose('Send 15-min / custom & 5-min escalating follow-up reminders to recruiters and admins');

Schedule::call(function (): void {
    app(FollowUpReminderService::class)->dispatchDueReminders();
})->name('ats-followup-reminders')
    ->everyMinute()
    ->withoutOverlapping(2);

Artisan::command('ats:send-scheduled-whatsapp', function (WhatsAppSchedulingService $whatsapp): void {
    $whatsapp->dispatchDue();
})->purpose('Send scheduled candidate WhatsApp messages that are due');

Schedule::command('ats:send-scheduled-whatsapp')->everyMinute()->withoutOverlapping(2);

// Hostinger Shared Hosting Cron Schedule (runs in-process without proc_open via `* * * * * php artisan schedule:run`)
Schedule::call(function (): void {
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--max-time' => 50]);
})->name('ats-queue-worker')
    ->everyMinute()
    ->withoutOverlapping(2);

if (config('ats.backup_enabled')) {
    Schedule::call(function (): void {
        Artisan::call('ats:backup', ['--type' => 'full']);
    })->name('ats-daily-backup')
        ->dailyAt('02:00')
        ->timezone('Asia/Kolkata')
        ->withoutOverlapping();
}

Schedule::call(function (): void {
    Artisan::call('ats:storage-check');
})->name('ats-hourly-storage-check')
    ->hourly()
    ->withoutOverlapping();

Schedule::call(function (): void {
    Artisan::call('ats:send-reminders');
})->name('ats-daily-reminders')
    ->dailyAt('09:45')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping();

Artisan::command('ats:assistant-check', function (AssistantDuty $duty): void {
    $duty->run();
})->purpose('Check ATS health and prepare the internal daily assistant brief');

Artisan::command('ats:assistant-full-check {--notify}', function (AssistantDuty $duty): void {
    $report = $duty->runManualFullCheck(null, (bool) $this->option('notify'));
    $this->info(sprintf(
        'ATS Full Check (%s): %d/%d checks passed, %d need attention.',
        $report['checked_at_ist'],
        $report['passed_count'],
        $report['total_checks'],
        $report['attention_count']
    ));
    foreach ($report['checks'] as $check) {
        $tag = strtoupper($check['status']);
        $this->line(" [{$tag}] {$check['label']}: {$check['summary']}");
    }
})->purpose('Run a complete non-disruptive 10-point ATS health & duplicacy check');

Schedule::call(fn () => app(AssistantDuty::class)->run())
    ->name('ats-assistant-health')
    ->everyFiveMinutes()
    ->withoutOverlapping(5);

Schedule::call(fn () => app(AssistantDuty::class)->runScheduledSlotsIfDue())
    ->name('ats-assistant-10am-check')
    ->dailyAt('10:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(5);

Schedule::call(fn () => app(AssistantDuty::class)->runScheduledSlotsIfDue())
    ->name('ats-assistant-2pm-check')
    ->dailyAt('14:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(5);
