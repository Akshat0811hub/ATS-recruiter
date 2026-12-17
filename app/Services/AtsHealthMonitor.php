<?php

namespace App\Services;

use App\Models\AtsNotification;
use App\Models\BackupLog;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AtsHealthMonitor
{
    private const SNAPSHOT = 'ats_assistant_health';

    public function __construct(private readonly StorageManagementService $storage) {}

    public function status(): array
    {
        $snapshot = SystemSetting::getValue(self::SNAPSHOT, []);
        $lastCheck = isset($snapshot['checked_at']) ? Carbon::parse($snapshot['checked_at']) : null;
        $summary = $this->collectStatus();
        $summary['last_check'] = $lastCheck?->toDayDateTimeString();
        if (! $lastCheck || $lastCheck->lt(now()->subMinutes(20))) {
            $summary['issues']['scheduler'] = 'No scheduled health check in the last 20 minutes. Check the ATS cron job.';
        }

        return $summary;
    }

    /** Record changes and send an internal alert when a scheduled check detects a new incident. */
    public function check(): void
    {
        $summary = retry(2, fn (): array => $this->collectStatus(), 300, fn ($error): bool => $error instanceof QueryException);
        DB::transaction(function () use ($summary): void {
            $previous = SystemSetting::getValue(self::SNAPSHOT, []);
            $issues = $summary['issues'];
            $new = array_diff_key($issues, $previous['issues'] ?? []);
            $resolved = array_diff_key($previous['issues'] ?? [], $issues);
            $url = route('admin.assistant.index', absolute: false);

            foreach ($new as $key => $message) {
                AuditService::log('assistant.health.incident', SystemSetting::class, newValues: ['check' => $key], reason: $message);
                foreach (User::query()->where('is_active', true)->whereHas('role', fn ($query) => $query->where('slug', 'super_admin'))->cursor() as $admin) {
                    AtsNotification::sendToUser($admin, 'ATS health alert', $message, 'assistant_health', $url);
                }
            }
            foreach ($resolved as $key => $message) {
                AuditService::log('assistant.health.recovered', SystemSetting::class, newValues: ['check' => $key], reason: 'Resolved: '.$message);
            }

            SystemSetting::setValue(self::SNAPSHOT, ['checked_at' => now()->toIso8601String(), 'issues' => $issues], 'system', 'json');
        });
    }

    private function collectStatus(): array
    {
        $storage = $this->storage->getStorageMetrics();
        $failed = DB::table('failed_jobs')->count();
        $pending = DB::table('jobs')->count();
        $stalled = DB::table('jobs')->where('available_at', '<', now()->subMinutes(30)->timestamp)->exists();
        $latestBackup = BackupLog::query()->latest('id')->first(['status', 'completed_at']);
        $lastSuccessfulBackup = BackupLog::query()->where('status', 'completed')->latest('completed_at')->value('completed_at');
        $issues = [];
        if ($failed > 0) {
            $issues['queue_failed'] = 'Background jobs have failed. Review them before retrying.';
        }
        if ($stalled) {
            $issues['queue_waiting'] = 'A queued job has been waiting more than 30 minutes.';
        }
        if (! $lastSuccessfulBackup || Carbon::parse($lastSuccessfulBackup)->lt(now()->subHours(36))) {
            $issues['backup_overdue'] = 'No successful backup recorded in the last 36 hours.';
        }
        if ($latestBackup?->status === 'failed') {
            $issues['backup_failed'] = 'The latest backup attempt failed.';
        }
        if ($storage['utilisation_percent'] >= 85) {
            $issues['storage'] = 'Private storage has reached at least 85% of its quota.';
        }

        return [
            'failed_jobs' => $failed, 'queued_jobs' => $pending,
            'storage_percent' => $storage['utilisation_percent'],
            'last_backup' => $lastSuccessfulBackup ? Carbon::parse($lastSuccessfulBackup)->toDayDateTimeString() : null,
            'issues' => $issues,
        ];
    }
}
