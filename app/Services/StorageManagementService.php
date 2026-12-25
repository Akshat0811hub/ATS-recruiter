<?php

namespace App\Services;

use App\Models\AtsNotification;
use App\Models\Organisation;
use App\Models\StorageRecord;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class StorageManagementService
{
    public const ALLOWED_EXTENSIONS = [
        'pdf', 'doc', 'docx', 'rtf', 'txt', 'png', 'jpg', 'jpeg', 'csv', 'xlsx',
    ];

    public const ALLOWED_MIMES = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/rtf',
        'text/rtf',
        'text/plain',
        'image/png',
        'image/jpeg',
        'text/csv',
        'text/x-csv',
        'application/csv',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/octet-stream',
    ];

    public function getQuotaBytes(): int
    {
        $configured = SystemSetting::getValue('storage_quota_bytes');
        if ($configured && (int) $configured > 0) {
            return (int) $configured;
        }

        $org = Organisation::first();

        return $org?->storage_quota_bytes ?? (int) config('ats.max_storage_bytes', 19510000000);
    }

    public function getOverflowQuotaBytes(): int
    {
        $configured = SystemSetting::getValue('overflow_quota_bytes');
        if ($configured !== null && $configured !== '' && is_numeric($configured)) {
            return max(0, (int) $configured);
        }

        return max(0, (int) config('ats.overflow_quota_bytes', 10737418240));
    }

    public function getMaxFileUploadKb(): int
    {
        $configured = SystemSetting::getValue('max_file_upload_kb');
        if ($configured !== null && $configured !== '' && is_numeric($configured) && (int) $configured > 0) {
            return max(100, min(51200, (int) $configured));
        }

        return max(100, min(51200, (int) config('ats.max_upload_kb', 5120)));
    }

    public function getMaxFileUploadBytes(): int
    {
        return $this->getMaxFileUploadKb() * 1024;
    }

    public function getOverflowDiskName(): string
    {
        return (string) config('ats.overflow_disk', 'overflow');
    }

    public function getOverflowSwitchPercent(): float
    {
        $saved = SystemSetting::getValue('overflow_switch_percent');
        if ($saved !== null && $saved !== '' && is_numeric($saved)) {
            return max(10.0, min(99.0, (float) $saved));
        }

        return max(10.0, min(99.0, (float) config('ats.overflow_switch_percent', 85)));
    }

    public function isOverflowStorageConfigured(): bool
    {
        $enabledSetting = SystemSetting::getValue('overflow_storage_enabled');
        if ($enabledSetting !== null && filter_var($enabledSetting, FILTER_VALIDATE_BOOLEAN) === false) {
            return false;
        }

        $diskName = $this->getOverflowDiskName();
        $diskConfig = (array) config("filesystems.disks.{$diskName}", []);

        if (($diskConfig['driver'] ?? '') === 'local' && filter_var($enabledSetting, FILTER_VALIDATE_BOOLEAN)) {
            return true;
        }

        if (! empty($diskConfig['bucket']) && ! empty($diskConfig['key']) && ! empty($diskConfig['secret'])) {
            return true;
        }

        try {
            $encrypted = SystemSetting::getValue('overflow_s3_credentials');
            if (! empty($encrypted)) {
                $decoded = json_decode(Crypt::decryptString((string) $encrypted), true);

                return is_array($decoded)
                    && ! empty($decoded['bucket'])
                    && ! empty($decoded['key'])
                    && ! empty($decoded['secret']);
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    public function getStorageMetrics(): array
    {
        $quotaBytes = $this->getQuotaBytes();

        $byCategoryLocal = StorageRecord::query()
            ->where('disk', 'local')
            ->select('category', DB::raw('SUM(size_bytes) as total_bytes'), DB::raw('COUNT(*) as file_count'))
            ->groupBy('category')
            ->get()
            ->keyBy('category');

        $resumeBytes = (int) ($byCategoryLocal->get('resume')->total_bytes ?? 0);
        $jdBytes = (int) ($byCategoryLocal->get('jd')->total_bytes ?? 0);
        $offerBytes = (int) ($byCategoryLocal->get('offer_letter')->total_bytes ?? 0);
        $agreementBytes = (int) ($byCategoryLocal->get('agreement')->total_bytes ?? 0);
        $joiningBytes = (int) ($byCategoryLocal->get('joining_doc')->total_bytes ?? 0);
        $backupBytes = (int) ($byCategoryLocal->get('backup')->total_bytes ?? 0);
        $otherBytes = (int) ($byCategoryLocal->get('other')->total_bytes ?? 0);

        $localFileBytes = $resumeBytes + $jdBytes + $offerBytes + $agreementBytes + $joiningBytes + $backupBytes + $otherBytes;
        $localFilesCount = (int) StorageRecord::where('disk', 'local')->count();

        $overflowBytes = (int) StorageRecord::where('disk', '!=', 'local')->sum('size_bytes');
        $overflowFilesCount = (int) StorageRecord::where('disk', '!=', 'local')->count();
        $totalFileCount = $localFilesCount + $overflowFilesCount;

        $dbBytes = $this->estimateDatabaseBytes();
        $totalUsedBytes = $localFileBytes + $dbBytes;
        $remainingBytes = max(0, $quotaBytes - $totalUsedBytes);
        $utilisationPercent = $quotaBytes > 0 ? round(($totalUsedBytes / $quotaBytes) * 100, 2) : 0.0;

        $monthlyGrowthBytes = (int) StorageRecord::where('created_at', '>=', now()->subDays(30))->sum('size_bytes');

        $overflowConfigured = $this->isOverflowStorageConfigured();
        $overflowSwitchPercent = $this->getOverflowSwitchPercent();
        $overflowActive = $overflowConfigured && $utilisationPercent >= $overflowSwitchPercent;

        $alertLevel = 'healthy';
        if ($utilisationPercent >= 95) {
            $alertLevel = 'critical_95';
        } elseif ($utilisationPercent >= 85) {
            $alertLevel = 'high_85';
        } elseif ($utilisationPercent >= 70) {
            $alertLevel = 'warning_70';
        }

        return [
            'quota_bytes' => $quotaBytes,
            'total_used_bytes' => $totalUsedBytes,
            'total_file_bytes' => $localFileBytes,
            'database_bytes' => $dbBytes,
            'resume_bytes' => $resumeBytes,
            'jd_bytes' => $jdBytes,
            'offer_bytes' => $offerBytes,
            'agreement_bytes' => $agreementBytes,
            'joining_bytes' => $joiningBytes,
            'other_bytes' => $otherBytes + $backupBytes,
            'total_files_count' => $totalFileCount,
            'local_files_count' => $localFilesCount,
            'overflow_bytes' => $overflowBytes,
            'overflow_files_count' => $overflowFilesCount,
            'overflow_quota_bytes' => $this->getOverflowQuotaBytes(),
            'overflow_configured' => $overflowConfigured,
            'overflow_switch_percent' => $overflowSwitchPercent,
            'overflow_active' => $overflowActive,
            'max_upload_kb' => $this->getMaxFileUploadKb(),
            'max_upload_bytes' => $this->getMaxFileUploadBytes(),
            'remaining_bytes' => $remainingBytes,
            'utilisation_percent' => $utilisationPercent,
            'monthly_growth_bytes' => $monthlyGrowthBytes,
            'alert_level' => $alertLevel,
        ];
    }

    public function resolveTargetDisk(int $incomingBytes, ?array $metrics = null): string
    {
        $metrics ??= $this->getStorageMetrics();
        $quotaBytes = max(1, (int) $metrics['quota_bytes']);
        $projectedPercent = (($metrics['total_used_bytes'] + $incomingBytes) / $quotaBytes) * 100;

        if ($this->isOverflowStorageConfigured() && $projectedPercent >= $metrics['overflow_switch_percent']) {
            return $this->getOverflowDiskName();
        }

        return 'local';
    }

    public function storePrivateFile(
        UploadedFile $file,
        string $category = 'resume',
        ?string $ownerType = null,
        ?int $ownerId = null
    ): StorageRecord {
        if (! $file->isValid()) {
            throw new RuntimeException('Uploaded file is corrupted or incomplete. Please retry the upload.');
        }

        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        if (! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            throw new RuntimeException("File extension [.{$extension}] is not permitted for security reasons.");
        }

        $mime = strtolower((string) $file->getMimeType());
        $isOfficeZip = $mime === 'application/zip' && in_array($extension, ['xlsx', 'docx'], true);
        if (! $isOfficeZip && ! in_array($mime, self::ALLOWED_MIMES, true)) {
            throw new RuntimeException("File MIME type [{$mime}] is not permitted.");
        }

        // Content safety scan against disguised executable scripts (without false-positiving on compressed binary streams in PDF/DOCX/images)
        $realPath = $file->getRealPath();
        if ($realPath && file_exists($realPath)) {
            $binaryFormats = ['pdf', 'doc', 'docx', 'xlsx', 'png', 'jpg', 'jpeg'];
            if (in_array($extension, $binaryFormats, true)) {
                $head = strtolower(ltrim((string) file_get_contents($realPath, false, null, 0, 2048)));
                if (str_starts_with($head, '<?php') || str_starts_with($head, '<?=') || str_starts_with($head, '<script')) {
                    throw new RuntimeException('Security violation: Executable script payload detected in upload.');
                }
            } else {
                $scanSlice = strtolower((string) file_get_contents($realPath, false, null, 0, 2097152));
                if (str_contains($scanSlice, '<?php') || str_contains($scanSlice, '<?=') || str_contains($scanSlice, '<script')) {
                    throw new RuntimeException('Security violation: Executable script payload detected in upload.');
                }
            }
        }

        $sizeBytes = (int) $file->getSize();
        $maxFileBytes = $this->getMaxFileUploadBytes();
        if ($sizeBytes > $maxFileBytes) {
            $maxLabel = $maxFileBytes >= 1048576
                ? round($maxFileBytes / 1048576, 2).' MB'
                : round($maxFileBytes / 1024, 1).' KB';
            $actualLabel = $sizeBytes >= 1048576
                ? round($sizeBytes / 1048576, 2).' MB'
                : round($sizeBytes / 1024, 1).' KB';

            throw new RuntimeException("Upload blocked: File size ({$actualLabel}) exceeds the maximum allowed file limit of {$maxLabel}.");
        }

        $metrics = $this->getStorageMetrics();
        $disk = $this->resolveTargetDisk($sizeBytes, $metrics);

        if ($disk === 'local' && ($metrics['total_used_bytes'] + $sizeBytes) > $metrics['quota_bytes']) {
            if ($this->isOverflowStorageConfigured()) {
                $disk = $this->getOverflowDiskName();
            } else {
                throw new RuntimeException('Upload blocked: Primary Hostinger storage limit reached. Connect Overflow Storage #2 in Administration → Storage to continue uploading.');
            }
        }

        if ($disk !== 'local') {
            $overflowCap = (int) ($metrics['overflow_quota_bytes'] ?? 0);
            if ($overflowCap > 0 && ($metrics['overflow_bytes'] + $sizeBytes) > $overflowCap) {
                throw new RuntimeException('Upload blocked: Secondary Cloud Storage #2 quota limit reached. Increase the Storage #2 limit in Administration → Storage.');
            }
        }

        $checksum = $realPath && file_exists($realPath)
            ? hash_file('sha256', $realPath)
            : hash('sha256', (string) $file->get());

        // Deduplicate physical binary storage per target disk if an identical verified file already exists
        $existingRecord = StorageRecord::where('sha256_checksum', $checksum)
            ->where('category', $category)
            ->where('disk', $disk)
            ->where('is_quarantined', false)
            ->first();

        if ($existingRecord && Storage::disk($disk)->exists($existingRecord->file_path)) {
            $storedPath = $existingRecord->file_path;
            $secureFilename = $existingRecord->secure_filename;
            $recordedSize = 0;
        } else {
            $secureFilename = sprintf('%s_%s.%s', now()->format('Ymd_His'), Str::random(24), $extension);
            $directory = 'vault/'.$category.'/'.now()->format('Y/m');
            $targetPath = "{$directory}/{$secureFilename}";
            $binaryContents = $realPath && file_exists($realPath)
                ? (string) file_get_contents($realPath)
                : (string) $file->get();

            $written = Storage::disk($disk)->put($targetPath, $binaryContents, ['ContentType' => $mime]);
            if (! $written) {
                throw new RuntimeException("Unable to write file to [{$disk}] private storage vault.");
            }
            $storedPath = $targetPath;
            $recordedSize = $sizeBytes;
        }

        $record = StorageRecord::create([
            'disk' => $disk,
            'category' => $category,
            'file_path' => $storedPath,
            'secure_filename' => $secureFilename,
            'original_name' => basename($file->getClientOriginalName()),
            'mime_type' => $mime,
            'extension' => $extension,
            'size_bytes' => $recordedSize > 0 ? $recordedSize : $sizeBytes,
            'sha256_checksum' => $checksum,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'uploaded_by' => Auth::id(),
            'is_quarantined' => false,
            'scan_status' => 'verified',
        ]);

        $this->checkAndNotifyThresholds();

        return $record;
    }

    public function checkAndNotifyThresholds(): ?string
    {
        $metrics = $this->getStorageMetrics();
        $percent = $metrics['utilisation_percent'];

        if ($percent < 70) {
            return null;
        }

        $level = $percent >= 95 ? '95%' : ($percent >= 85 ? '85%' : '70%');
        $title = "Storage Alert: {$level} Utilisation Reached";
        $todayStr = now()->toDateString();

        $admins = User::whereHas('role', fn ($q) => $q->where('slug', 'super_admin'))->get();
        foreach ($admins as $admin) {
            $alreadyAlertedToday = AtsNotification::where('notifiable_type', User::class)
                ->where('notifiable_id', $admin->id)
                ->where('category', 'storage_alert')
                ->whereDate('created_at', $todayStr)
                ->get()
                ->contains(fn (AtsNotification $n) => ($n->data['title'] ?? '') === $title);

            if (! $alreadyAlertedToday) {
                $overflowNote = $metrics['overflow_active']
                    ? ' Auto-Overflow to Storage #2 is active for new uploads.'
                    : '';

                AtsNotification::sendToUser(
                    $admin,
                    $title,
                    "Primary Hostinger storage is at {$percent}%.{$overflowNote}",
                    'storage_alert',
                    '/admin/storage'
                );
            }
        }

        return $level;
    }

    private function estimateDatabaseBytes(): int
    {
        try {
            $driver = DB::connection()->getDriverName();
            if ($driver === 'sqlite') {
                $dbPath = DB::connection()->getDatabaseName();
                if ($dbPath && $dbPath !== ':memory:' && file_exists($dbPath)) {
                    return (int) filesize($dbPath);
                }
            } elseif ($driver === 'mysql') {
                $dbName = DB::connection()->getDatabaseName();
                $result = DB::selectOne(
                    'SELECT SUM(data_length + index_length) AS size_bytes FROM information_schema.TABLES WHERE table_schema = ?',
                    [$dbName]
                );

                return (int) ($result->size_bytes ?? 0);
            }
        } catch (\Throwable) {
            // Safe fallback if information_schema is restricted
        }

        return 0;
    }
}
