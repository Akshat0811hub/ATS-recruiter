<?php

namespace App\Services;

use App\Models\AtsNotification;
use App\Models\BackupLog;
use App\Models\Candidate;
use App\Models\Client;
use App\Models\ImportExportLog;
use App\Models\JobRequirement;
use App\Models\ScheduledWhatsAppMessage;
use App\Models\StorageRecord;
use App\Models\SystemSetting;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AtsHealthMonitor
{
    public const SNAPSHOT = 'ats_assistant_health';

    public const LAST_FULL_CHECK_KEY = 'ats_assistant_last_full_check';

    public const SLOT_MORNING_KEY = 'ats_assistant_slot_10am';

    public const SLOT_MIDDAY_KEY = 'ats_assistant_slot_2pm';

    private static ?string $testLogPath = null;

    public function __construct(
        private readonly StorageManagementService $storage,
        private readonly ExportImportService $imports,
    ) {}

    public static function useLogFileForTesting(?string $path): void
    {
        self::$testLogPath = $path;
    }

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

    /**
     * Run the full 10-point non-disruptive live ATS diagnostics (zero downtime, no proc_open)
     * and persist the latest structured report for the Assistant workspace.
     *
     * @return array<string, mixed>
     */
    public function runFullDiagnostics(bool $recordSnapshot = true): array
    {
        $summary = retry(2, fn (): array => $this->collectStatus(), 300, fn ($error): bool => $error instanceof QueryException);
        $now = now();
        $summary['last_check'] = $now->toDayDateTimeString();

        if ($recordSnapshot) {
            $previous = SystemSetting::getValue(self::SNAPSHOT, []);
            SystemSetting::setValue(self::SNAPSHOT, [
                'checked_at' => $now->toIso8601String(),
                'issues' => is_array($previous['issues'] ?? null) ? $previous['issues'] : $summary['issues'],
            ], 'system', 'json');

            SystemSetting::setValue(self::LAST_FULL_CHECK_KEY, [
                'checked_at' => $now->toIso8601String(),
                'checked_at_ist' => $summary['checked_at_ist'],
                'passed_count' => $summary['passed_count'],
                'total_checks' => $summary['total_checks'],
                'attention_count' => $summary['attention_count'],
                'overall_status' => $summary['overall_status'],
                'issues' => $summary['issues'],
            ], 'system', 'json');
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
            $url = route('admin.assistant.index', ['check' => 1], false);

            foreach ($new as $key => $message) {
                AuditService::log('assistant.health.incident', SystemSetting::class, newValues: ['check' => $key], reason: $message);
                foreach (User::query()->where('is_active', true)->whereHas('role', fn ($query) => $query->where('slug', 'super_admin'))->cursor() as $admin) {
                    AtsNotification::sendToUser($admin, 'ATS health alert', $message, 'assistant_health', $url, ['is_urgent' => true]);
                }
            }
            foreach ($resolved as $key => $message) {
                AuditService::log('assistant.health.recovered', SystemSetting::class, newValues: ['check' => $key], reason: 'Resolved: '.$message);
            }

            SystemSetting::setValue(self::SNAPSHOT, ['checked_at' => now()->toIso8601String(), 'issues' => $issues], 'system', 'json');
        });
    }

    /**
     * Find all active duplicate job opening groups across the entire ATS (same client + normalized title).
     *
     * @return array<int, array<string, mixed>>
     */
    public function findAllActiveDuplicateJobGroups(): array
    {
        $activeJobs = JobRequirement::query()
            ->with(['client:id,company_name', 'creator:id,name'])
            ->whereNotIn('status', array_merge(JobDuplicateService::INACTIVE_STATUSES, ['on_hold']))
            ->orderByDesc('id')
            ->get(['id', 'job_code', 'client_id', 'title', 'location', 'status', 'created_by', 'created_at']);

        return $activeJobs
            ->groupBy(fn (JobRequirement $job): string => $job->client_id.'|'.JobDuplicateService::normalizeText($job->title))
            ->filter(fn ($group): bool => $group->count() > 1)
            ->map(function ($group): array {
                $first = $group->first();

                return [
                    'client_name' => $first->client?->company_name ?? 'Client',
                    'title' => $first->title,
                    'count' => $group->count(),
                    'job_codes' => $group->pluck('job_code')->all(),
                    'url' => route('jobs.show', $first, false),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Find active candidate duplicate groups by normalized phone or normalized email.
     *
     * @return array{phone_groups: int, email_groups: int, total_groups: int, samples: array<int, array<string, mixed>>}
     */
    public function findDuplicateCandidateSummary(): array
    {
        $phoneGroups = Candidate::query()
            ->whereNotNull('normalized_mobile')
            ->where('normalized_mobile', '!=', '')
            ->selectRaw('normalized_mobile, COUNT(*) as total')
            ->groupBy('normalized_mobile')
            ->havingRaw('COUNT(*) > 1')
            ->orderByDesc('total')
            ->limit(25)
            ->get();

        $emailGroups = Candidate::query()
            ->whereNotNull('normalized_email')
            ->where('normalized_email', '!=', '')
            ->selectRaw('normalized_email, COUNT(*) as total')
            ->groupBy('normalized_email')
            ->havingRaw('COUNT(*) > 1')
            ->orderByDesc('total')
            ->limit(25)
            ->get();

        $samples = [];
        foreach ($phoneGroups->take(5) as $row) {
            $names = Candidate::query()
                ->where('normalized_mobile', $row->normalized_mobile)
                ->limit(3)
                ->pluck('full_name')
                ->implode(', ');
            $samples[] = [
                'title' => "Duplicate Phone: {$row->normalized_mobile} ({$row->total} profiles)",
                'details' => $names ?: 'Multiple active candidate records',
                'url' => route('candidates.index', ['search' => $row->normalized_mobile], false),
            ];
        }

        foreach ($emailGroups->take(5) as $row) {
            $names = Candidate::query()
                ->where('normalized_email', $row->normalized_email)
                ->limit(3)
                ->pluck('full_name')
                ->implode(', ');
            $samples[] = [
                'title' => "Duplicate Email: {$row->normalized_email} ({$row->total} profiles)",
                'details' => $names ?: 'Multiple active candidate records',
                'url' => route('candidates.index', ['search' => $row->normalized_email], false),
            ];
        }

        $phoneCount = $phoneGroups->count();
        $emailCount = $emailGroups->count();

        return [
            'phone_groups' => $phoneCount,
            'email_groups' => $emailCount,
            'total_groups' => $phoneCount + $emailCount,
            'samples' => $samples,
        ];
    }

    /**
     * Find duplicate client companies sharing the same normalized core name.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findDuplicateCompanyGroups(): array
    {
        $clients = Client::query()
            ->where('status', '!=', 'inactive')
            ->orderBy('id')
            ->get(['id', 'client_code', 'company_name']);

        return $clients
            ->groupBy(fn (Client $c): string => ExportImportService::normalizeCompanyCoreName($c->company_name))
            ->filter(fn ($group, string $key): bool => $key !== '' && $group->count() > 1)
            ->map(function ($group): array {
                $first = $group->first();

                return [
                    'company_name' => $first->company_name,
                    'count' => $group->count(),
                    'names' => $group->pluck('company_name')->all(),
                    'url' => route('clients.index', ['search' => $first->company_name], false),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Safely inspect recent Laravel log errors without exposing sensitive stack traces or payloads.
     *
     * @return array{count: int, latest_summary: ?string}
     */
    public function scanRecentLogErrors(int $hours = 12): array
    {
        $logPath = $this->resolveLogPath();
        if (! $logPath || ! is_file($logPath) || ! is_readable($logPath)) {
            return ['count' => 0, 'latest_summary' => null];
        }

        $size = filesize($logPath);
        if ($size === false || $size === 0) {
            return ['count' => 0, 'latest_summary' => null];
        }

        $maxBytes = 131072; // Tail last 128 KB safely in memory
        $handle = @fopen($logPath, 'rb');
        if (! $handle) {
            return ['count' => 0, 'latest_summary' => null];
        }

        if ($size > $maxBytes) {
            fseek($handle, -$maxBytes, SEEK_END);
        }
        $chunk = stream_get_contents($handle) ?: '';
        fclose($handle);

        $cutoff = now()->subHours($hours);
        $count = 0;
        $latestSummary = null;

        if (preg_match_all('/^\[(\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2})\]\s+[a-z0-9_-]+\.(ERROR|CRITICAL|EMERGENCY):\s+([^\r\n]+)/mi', $chunk, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                try {
                    $loggedAt = Carbon::parse($match[1]);
                } catch (\Throwable) {
                    continue;
                }

                if ($loggedAt->lt($cutoff)) {
                    continue;
                }

                $count++;
                // Strip any inline JSON context payloads so no credentials/stack details leak
                $cleanHeadline = trim((string) preg_replace('/\s*\{.*$/', '', $match[3]));
                $latestSummary = mb_substr($cleanHeadline, 0, 140);
            }
        }

        return [
            'count' => $count,
            'latest_summary' => $latestSummary,
        ];
    }

    private function resolveLogPath(): ?string
    {
        if (self::$testLogPath !== null) {
            return self::$testLogPath;
        }

        if (app()->runningUnitTests()) {
            return null;
        }

        $todayDaily = storage_path('logs/laravel-'.now()->format('Y-m-d').'.log');
        if (is_file($todayDaily)) {
            return $todayDaily;
        }

        $defaultLog = storage_path('logs/laravel.log');

        return is_file($defaultLog) ? $defaultLog : null;
    }

    private function collectStatus(): array
    {
        $nowIst = now(AssistantQueries::TIMEZONE);
        $todayIst = $nowIst->toDateString();

        // 1. Database & Core Connectivity
        $dbHealthy = true;
        $activeSuperAdmins = 0;
        try {
            DB::select('SELECT 1');
            $activeSuperAdmins = User::query()
                ->where('is_active', true)
                ->whereHas('role', fn ($q) => $q->where('slug', 'super_admin'))
                ->count();
        } catch (\Throwable) {
            $dbHealthy = false;
        }

        // 2. Storage Vault, Missing Files & Pending External Resumes
        $storage = $this->storage->getStorageMetrics();
        $storagePercent = (float) ($storage['utilisation_percent'] ?? 0);
        $storageUsedFormatted = $this->formatBytes((int) ($storage['total_used_bytes'] ?? 0));
        $storageFreeFormatted = $this->formatBytes((int) ($storage['remaining_bytes'] ?? 0));
        $storageQuotaFormatted = $this->formatBytes((int) ($storage['quota_bytes'] ?? 0));
        $storageFilesCount = (int) ($storage['total_files_count'] ?? 0);
        $pendingExternalResumes = $this->imports->countPendingExternalResumes();
        $missingVaultFiles = 0;
        $recentHostingerRecords = StorageRecord::query()
            ->where('disk', 'local')
            ->latest('id')
            ->limit(25)
            ->get(['id', 'file_path']);
        foreach ($recentHostingerRecords as $record) {
            if ($record->file_path && ! Storage::disk('local')->exists($record->file_path)) {
                $missingVaultFiles++;
            }
        }

        // 3. Job Opening Duplicacy
        $duplicateJobGroups = $this->findAllActiveDuplicateJobGroups();
        $duplicateJobCount = count($duplicateJobGroups);

        // 4. Candidate Duplicacy
        $candidateDupes = $this->findDuplicateCandidateSummary();
        $duplicateCandidateCount = $candidateDupes['total_groups'];

        // 5. Company (Client) Duplicacy
        $duplicateCompanyGroups = $this->findDuplicateCompanyGroups();
        $duplicateCompanyCount = count($duplicateCompanyGroups);

        // 6. Bulk Imports Health (last 14 days, non-reverted)
        $failedImportBatches = ImportExportLog::query()
            ->where('operation_type', 'import')
            ->whereNull('reverted_at')
            ->where('status', '!=', 'reverted')
            ->where('created_at', '>=', now()->subDays(14))
            ->where(fn ($q) => $q->where('status', 'failed')->orWhere('failed_rows', '>', 0))
            ->count();

        // 7. Queue & Background Jobs
        $failed = DB::table('failed_jobs')->count();
        $pending = DB::table('jobs')->count();
        $stalled = DB::table('jobs')->where('available_at', '<', now()->subMinutes(30)->timestamp)->exists();

        // 8. Backups Health
        $latestBackup = BackupLog::query()->latest('id')->first(['status', 'completed_at']);
        $lastSuccessfulBackup = BackupLog::query()->where('status', 'completed')->latest('completed_at')->value('completed_at');
        $backupEnabled = (bool) config('ats.backup_enabled');
        $backupOverdue = $backupEnabled && (! $lastSuccessfulBackup || Carbon::parse($lastSuccessfulBackup)->lt(now()->subHours(36)));
        $backupFailed = $backupEnabled && $latestBackup?->status === 'failed';

        // 9. Application Error Logs (Last 12h)
        $logErrors = $this->scanRecentLogErrors(12);

        // 10. Operational Follow-ups & WhatsApp Queue
        $overdueFollowups = Task::query()
            ->whereDate('due_date', '<', $todayIst)
            ->whereIn('status', ['pending', 'in_progress'])
            ->count();
        $whatsappFailed = ScheduledWhatsAppMessage::query()
            ->whereIn('status', ['failed', 'unknown'])
            ->count();
        $whatsappDue = ScheduledWhatsAppMessage::query()
            ->where('status', 'scheduled')
            ->where('send_at', '<=', now()->subMinutes(10))
            ->count();
        $operationsCount = $overdueFollowups + $whatsappFailed + $whatsappDue;

        // Build structured issues map (preserving all legacy keys & messages!)
        $issues = [];
        if (! $dbHealthy || $activeSuperAdmins === 0) {
            $issues['database'] = 'Core database check failed or no active Super Admin account found.';
        }
        if ($failed > 0) {
            $issues['queue_failed'] = 'Background jobs have failed. Review them before retrying.';
        }
        if ($stalled) {
            $issues['queue_waiting'] = 'A queued job has been waiting more than 30 minutes.';
        }
        if ($backupOverdue) {
            $issues['backup_overdue'] = 'No successful backup recorded in the last 36 hours.';
        }
        if ($backupFailed) {
            $issues['backup_failed'] = 'The latest backup attempt failed.';
        }
        if ($storagePercent >= 85) {
            $issues['storage'] = 'Private storage has reached at least 85% of its quota.';
        }
        if ($missingVaultFiles > 0) {
            $issues['vault_missing_files'] = "{$missingVaultFiles} recent storage vault file(s) are missing from disk.";
        }
        if ($pendingExternalResumes > 0) {
            $issues['pending_resume_sync'] = "{$pendingExternalResumes} imported resume link(s) are still pending sync to Hostinger Storage Vault.";
        }
        if ($duplicateJobCount > 0) {
            $issues['duplicate_jobs'] = "{$duplicateJobCount} duplicate active job opening group(s) detected across clients.";
        }
        if ($duplicateCandidateCount > 0) {
            $issues['duplicate_candidates'] = "{$duplicateCandidateCount} duplicate candidate group(s) share the same phone or email.";
        }
        if ($duplicateCompanyCount > 0) {
            $issues['duplicate_companies'] = "{$duplicateCompanyCount} duplicate company group(s) detected in Clients.";
        }
        if ($failedImportBatches > 0) {
            $issues['failed_imports'] = "{$failedImportBatches} recent bulk import batch(es) completed with failed rows.";
        }
        if ($logErrors['count'] > 0) {
            $issues['recent_errors'] = "{$logErrors['count']} application error(s) logged in the last 12 hours".($logErrors['latest_summary'] ? " ({$logErrors['latest_summary']})" : '.');
        }

        // Build the 10-point live checklist
        $checks = [
            [
                'id' => 'database',
                'label' => 'Database & Core Access',
                'status' => ($dbHealthy && $activeSuperAdmins > 0) ? 'pass' : 'fail',
                'summary' => ($dbHealthy && $activeSuperAdmins > 0)
                    ? "Connected · {$activeSuperAdmins} active Super Admin(s)"
                    : 'Database connection or Super Admin check failed',
                'count' => ($dbHealthy && $activeSuperAdmins > 0) ? 0 : 1,
                'url' => route('admin.system-health', absolute: false),
            ],
            [
                'id' => 'storage_vault',
                'label' => 'Hostinger Storage Vault',
                'status' => ($storagePercent >= 85 || $missingVaultFiles > 0)
                    ? 'fail'
                    : (($storagePercent >= 70 || $pendingExternalResumes > 0) ? 'warn' : 'pass'),
                'summary' => sprintf(
                    '%.2f%% used (%s / %s · %d files)%s%s',
                    $storagePercent,
                    $storageUsedFormatted,
                    $storageQuotaFormatted,
                    $storageFilesCount,
                    $pendingExternalResumes > 0 ? " · {$pendingExternalResumes} external resume(s) pending sync" : '',
                    $missingVaultFiles > 0 ? " · {$missingVaultFiles} missing disk file(s)" : ''
                ),
                'count' => $missingVaultFiles + $pendingExternalResumes + ($storagePercent >= 70 ? 1 : 0),
                'url' => route('admin.storage', absolute: false),
            ],
            [
                'id' => 'job_duplicacy',
                'label' => 'Job Opening Duplicacy',
                'status' => $duplicateJobCount > 0 ? 'warn' : 'pass',
                'summary' => $duplicateJobCount > 0
                    ? "{$duplicateJobCount} duplicate active job opening group(s) found"
                    : '0 duplicate active job openings',
                'count' => $duplicateJobCount,
                'url' => route('jobs.index', absolute: false),
            ],
            [
                'id' => 'candidate_duplicacy',
                'label' => 'Candidate Duplicacy',
                'status' => $duplicateCandidateCount > 0 ? 'warn' : 'pass',
                'summary' => $duplicateCandidateCount > 0
                    ? "{$duplicateCandidateCount} duplicate group(s) ({$candidateDupes['phone_groups']} phone · {$candidateDupes['email_groups']} email)"
                    : '0 duplicate active candidates',
                'count' => $duplicateCandidateCount,
                'url' => route('candidates.index', absolute: false),
            ],
            [
                'id' => 'company_duplicacy',
                'label' => 'Company (Client) Duplicacy',
                'status' => $duplicateCompanyCount > 0 ? 'warn' : 'pass',
                'summary' => $duplicateCompanyCount > 0
                    ? "{$duplicateCompanyCount} similar/duplicate company group(s) found"
                    : '0 duplicate client companies',
                'count' => $duplicateCompanyCount,
                'url' => route('clients.index', absolute: false),
            ],
            [
                'id' => 'bulk_imports',
                'label' => 'Bulk Imports & Sync',
                'status' => $failedImportBatches > 0 ? 'warn' : 'pass',
                'summary' => $failedImportBatches > 0
                    ? "{$failedImportBatches} recent import batch(es) had failed rows"
                    : 'All recent bulk imports clean',
                'count' => $failedImportBatches,
                'url' => route('admin.audit-logs', absolute: false).'#bulk-import-history',
            ],
            [
                'id' => 'queue_worker',
                'label' => 'Queue & Background Jobs',
                'status' => ($failed > 0 || $stalled) ? 'fail' : 'pass',
                'summary' => ($failed > 0 || $stalled)
                    ? "{$failed} failed · {$pending} queued".($stalled ? ' (stalled >30m)' : '')
                    : "0 failed · {$pending} queued",
                'count' => $failed + ($stalled ? 1 : 0),
                'url' => route('admin.system-health', absolute: false),
            ],
            [
                'id' => 'backups',
                'label' => 'Encrypted Backups',
                'status' => ($backupOverdue || $backupFailed) ? 'warn' : 'pass',
                'summary' => match (true) {
                    ! $backupEnabled => 'Automatic ATS backups are disabled',
                    $backupFailed => 'Latest backup attempt failed',
                    $backupOverdue => 'No successful backup in the last 36 hours',
                    default => 'Latest backup healthy ('.Carbon::parse($lastSuccessfulBackup)->timezone(AssistantQueries::TIMEZONE)->format('d M, g:i A').' IST)',
                },
                'count' => ($backupOverdue || $backupFailed) ? 1 : 0,
                'url' => route('admin.backups', absolute: false),
            ],
            [
                'id' => 'app_errors',
                'label' => 'Runtime Errors (Last 12h)',
                'status' => $logErrors['count'] > 0 ? 'fail' : 'pass',
                'summary' => $logErrors['count'] > 0
                    ? "{$logErrors['count']} error(s) detected".($logErrors['latest_summary'] ? " · {$logErrors['latest_summary']}" : '')
                    : '0 application errors in last 12 hours',
                'count' => $logErrors['count'],
                'url' => route('admin.system-health', absolute: false),
            ],
            [
                'id' => 'operations',
                'label' => 'Follow-ups & WhatsApp Queue',
                'status' => ($whatsappFailed > 0 || $whatsappDue > 0) ? 'warn' : ($overdueFollowups > 0 ? 'warn' : 'pass'),
                'summary' => $operationsCount > 0
                    ? "{$overdueFollowups} overdue follow-up(s) · {$whatsappFailed} failed / {$whatsappDue} delayed WhatsApp"
                    : 'All follow-ups & scheduled WhatsApp on track',
                'count' => $operationsCount,
                'url' => $overdueFollowups > 0 ? route('tasks.index', ['filter' => 'overdue'], false) : route('whatsapp.scheduled.index', absolute: false),
            ],
        ];

        $passedCount = collect($checks)->where('status', 'pass')->count();
        $totalChecks = count($checks);
        $attentionCount = $totalChecks - $passedCount;

        $morningAt = SystemSetting::getValue(self::SLOT_MORNING_KEY.'_at');
        $middayAt = SystemSetting::getValue(self::SLOT_MIDDAY_KEY.'_at');

        return [
            'failed_jobs' => $failed,
            'queued_jobs' => $pending,
            'storage_percent' => $storagePercent,
            'storage_used' => $storageUsedFormatted,
            'storage_free' => $storageFreeFormatted,
            'storage_quota' => $storageQuotaFormatted,
            'storage_files' => $storageFilesCount,
            'last_backup' => $lastSuccessfulBackup ? Carbon::parse($lastSuccessfulBackup)->toDayDateTimeString() : null,
            'issues' => $issues,
            'checks' => $checks,
            'passed_count' => $passedCount,
            'total_checks' => $totalChecks,
            'attention_count' => $attentionCount,
            'overall_status' => $attentionCount === 0 ? 'healthy' : 'attention',
            'checked_at_ist' => $nowIst->format('d M Y, g:i A').' IST',
            'metrics' => [
                'duplicate_job_groups' => $duplicateJobCount,
                'duplicate_candidate_groups' => $duplicateCandidateCount,
                'duplicate_company_groups' => $duplicateCompanyCount,
                'pending_external_resumes' => $pendingExternalResumes,
                'missing_vault_files' => $missingVaultFiles,
                'recent_log_errors' => $logErrors['count'],
                'failed_import_batches' => $failedImportBatches,
                'overdue_followups' => $overdueFollowups,
                'whatsapp_issues' => $whatsappFailed + $whatsappDue,
            ],
            'schedule' => [
                'morning_time' => '10:00 AM IST',
                'midday_time' => '2:00 PM IST',
                'last_morning_run' => $morningAt ? Carbon::parse($morningAt)->timezone(AssistantQueries::TIMEZONE)->format('d M, g:i A').' IST' : null,
                'last_midday_run' => $middayAt ? Carbon::parse($middayAt)->timezone(AssistantQueries::TIMEZONE)->format('d M, g:i A').' IST' : null,
            ],
        ];
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2).' GB';
        }
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2).' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 1).' KB';
        }

        return $bytes.' B';
    }
}
