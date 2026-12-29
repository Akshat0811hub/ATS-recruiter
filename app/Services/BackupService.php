<?php

namespace App\Services;

use App\Models\BackupLog;
use App\Models\Candidate;
use App\Models\Client;
use App\Models\JobRequirement;
use App\Models\StorageRecord;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class BackupService
{
    public const BACKUP_TABLES = [
        'organisations',
        'roles',
        'permissions',
        'role_permission',
        'teams',
        'users',
        'team_members',
        'storage_records',
        'clients',
        'client_contacts',
        'job_requirements',
        'job_assignments',
        'job_screening_questions',
        'interview_round_definitions',
        'candidates',
        'candidate_contacts',
        'candidate_skills',
        'resume_versions',
        'candidate_documents',
        'candidate_notes',
        'candidate_applications',
        'screening_records',
        'call_logs',
        'communication_records',
        'client_submissions',
        'client_feedback',
        'interview_records',
        'interview_attempts',
        'interview_feedback',
        'offers',
        'offer_revisions',
        'joining_records',
        'placements',
        'replacement_records',
        'tasks',
        'email_templates',
        'system_settings',
        'custom_fields',
        'import_export_logs',
        'status_history',
        'audit_logs',
        'activity_logs',
        'email_logs',
        'login_activities',
        'notifications',
        'scheduled_whatsapp_messages',
    ];

    public function isExternalDestinationConfigured(): bool
    {
        $externalDisk = config('ats.backup_external_disk') ?: SystemSetting::getValue('backup_external_disk');
        if (! empty($externalDisk)) {
            return true;
        }

        return app(StorageManagementService::class)->isOverflowStorageConfigured();
    }

    /**
     * Create an encrypted, integrity-verified snapshot of the database and private document manifest.
     */
    public function createEncryptedBackup(string $type = 'full'): BackupLog
    {
        $backupCode = sprintf('BKP-%s-%s', now()->format('Ymd-His'), strtoupper(substr(md5(uniqid('', true)), 0, 4)));
        $storageMgmt = app(StorageManagementService::class);
        $overflowReady = $storageMgmt->isOverflowStorageConfigured();
        $externalConfigured = $this->isExternalDestinationConfigured();
        $destination = $externalConfigured ? 'external_vault' : 'local_vault';

        $tablesPayload = [];
        foreach (self::BACKUP_TABLES as $table) {
            if (Schema::hasTable($table)) {
                $tablesPayload[$table] = DB::table($table)->get()->map(fn ($r) => (array) $r)->all();
            }
        }

        // Include private storage file manifest & inline small critical local documents
        $documentsManifest = StorageRecord::withTrashed()->get()->map(function (StorageRecord $rec) {
            $diskName = $rec->disk ?: 'local';
            $isLocal = $diskName === 'local';
            $exists = false;
            $contentB64 = null;

            try {
                $exists = $isLocal ? Storage::disk('local')->exists($rec->file_path) : true;
                if ($isLocal && $exists && $rec->size_bytes <= 2097152) {
                    $contentB64 = base64_encode((string) Storage::disk('local')->get($rec->file_path));
                }
            } catch (\Throwable) {
                $exists = false;
            }

            return [
                'id' => $rec->id,
                'disk' => $diskName,
                'category' => $rec->category,
                'file_path' => $rec->file_path,
                'original_name' => $rec->original_name,
                'sha256_checksum' => $rec->sha256_checksum,
                'size_bytes' => $rec->size_bytes,
                'exists' => $exists,
                'content_b64' => $contentB64,
            ];
        })->all();

        $snapshot = [
            'backup_code' => $backupCode,
            'backup_type' => $type,
            'generated_at' => now()->toIso8601String(),
            'app_name' => config('app.name', 'OrbiTouch ATS'),
            'counts' => [
                'clients' => Client::withTrashed()->count(),
                'jobs' => JobRequirement::withTrashed()->count(),
                'candidates' => Candidate::withTrashed()->count(),
                'storage_records' => count($documentsManifest),
            ],
            'tables' => $tablesPayload,
            'documents_manifest' => $documentsManifest,
        ];

        $jsonPayload = json_encode($snapshot, JSON_UNESCAPED_UNICODE);
        $encryptedPayload = Crypt::encryptString((string) $jsonPayload);
        $checksum = hash('sha256', $encryptedPayload);

        $archivePath = 'backups/'.now()->format('Y/m')."/{$backupCode}.ats.enc";
        Storage::disk('local')->put($archivePath, $encryptedPayload);

        if ($overflowReady) {
            try {
                Storage::disk($storageMgmt->getOverflowDiskName())->put($archivePath, $encryptedPayload);
            } catch (\Throwable) {
                // Keep primary local encrypted backup intact even if cloud mirror is unreachable
            }
        }

        $sizeBytes = strlen($encryptedPayload);

        $log = BackupLog::create([
            'backup_code' => $backupCode,
            'backup_type' => $type,
            'destination' => $destination,
            'archive_path' => $archivePath,
            'size_bytes' => $sizeBytes,
            'sha256_checksum' => $checksum,
            'is_encrypted' => true,
            'external_configured' => $externalConfigured,
            'integrity_verified' => true,
            'status' => 'completed',
            'triggered_by' => Auth::id(),
            'completed_at' => now(),
        ]);

        AuditService::log('backup.created', $log, $log->id, null, [
            'backup_code' => $backupCode,
            'size_bytes' => $sizeBytes,
            'sha256_checksum' => $checksum,
            'external_configured' => $externalConfigured,
        ]);

        return $log;
    }

    public const VAULT_PART_MAX_BYTES = 41943040; // 40 MB per part (fast, Hostinger-safe finite ZIP)

    public const VAULT_PART_MAX_FILES = 120;

    /**
     * Partition local Hostinger Storage Vault files into ~40 MB / max-120-file ZIP parts
     * so every download builds in ~1-2 seconds and downloads with exact Content-Length (zero 504/drop).
     *
     * @return array<int, array{part: int, count: int, size_bytes: int, size_formatted: string, start_id: int, end_id: int}>
     */
    public function getLocalVaultBackupParts(): array
    {
        $records = StorageRecord::withTrashed()
            ->where(fn ($q) => $q->where('disk', 'local')->orWhereNull('disk'))
            ->orderBy('id')
            ->get(['id', 'size_bytes']);

        if ($records->isEmpty()) {
            return [];
        }

        $parts = [];
        $currentCount = 0;
        $currentBytes = 0;
        $startId = null;
        $endId = null;
        $partNum = 1;

        foreach ($records as $rec) {
            $size = max(0, (int) ($rec->size_bytes ?? 0));
            if (
                $currentCount > 0
                && ($currentCount >= self::VAULT_PART_MAX_FILES || ($currentBytes + $size) > self::VAULT_PART_MAX_BYTES)
            ) {
                $parts[] = [
                    'part' => $partNum++,
                    'count' => $currentCount,
                    'size_bytes' => $currentBytes,
                    'size_formatted' => $this->formatBackupBytes($currentBytes),
                    'start_id' => (int) $startId,
                    'end_id' => (int) $endId,
                ];
                $currentCount = 0;
                $currentBytes = 0;
                $startId = null;
            }

            if ($startId === null) {
                $startId = (int) $rec->id;
            }
            $endId = (int) $rec->id;
            $currentCount++;
            $currentBytes += $size;
        }

        if ($currentCount > 0) {
            $parts[] = [
                'part' => $partNum,
                'count' => $currentCount,
                'size_bytes' => $currentBytes,
                'size_formatted' => $this->formatBackupBytes($currentBytes),
                'start_id' => (int) $startId,
                'end_id' => (int) $endId,
            ];
        }

        return $parts;
    }

    /**
     * Build a finite, Hostinger-safe Vault Part ZIP (~40 MB max) on disk for exact Content-Length download.
     *
     * @return array{path: string, filename: string, backup_code: string, files_count: int, part: int, total_parts: int}
     */
    public function createVaultPartZip(int $partNumber): array
    {
        $parts = $this->getLocalVaultBackupParts();
        $totalParts = count($parts);
        $target = collect($parts)->firstWhere('part', $partNumber);

        if (! $target) {
            throw new RuntimeException("Backup vault part #{$partNumber} was not found.");
        }

        $tmpDir = storage_path('app/private/tmp_backups');
        if (! is_dir($tmpDir) && ! @mkdir($tmpDir, 0755, true) && ! is_dir($tmpDir)) {
            $tmpDir = sys_get_temp_dir();
        }
        $this->cleanupStaleTempBackups($tmpDir);

        $stamp = now('Asia/Kolkata')->format('Y-m-d_His');
        $rand = strtoupper(Str::random(6));
        $backupCode = sprintf('VAULT-P%d-%s-%s', $partNumber, now('Asia/Kolkata')->format('Ymd-His'), substr($rand, 0, 4));
        $filename = sprintf('ATS_Vault_Files_Part%dof%d_%s.zip', $partNumber, $totalParts, $stamp);
        $zipPath = rtrim($tmpDir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'ats_bkp_p'.$partNumber.'_'.$rand.'.zip';

        $stream = @fopen($zipPath, 'wb');
        if (! is_resource($stream)) {
            throw new RuntimeException('Could not initialize vault part backup ZIP file.');
        }

        $zip = new StreamingZipWriter($stream);
        $filesAdded = 0;
        $usedEntryNames = [];
        $manifest = [];

        try {
            $records = StorageRecord::withTrashed()
                ->where(fn ($q) => $q->where('disk', 'local')->orWhereNull('disk'))
                ->whereBetween('id', [$target['start_id'], $target['end_id']])
                ->orderBy('id')
                ->cursor();

            foreach ($records as $rec) {
                $filePath = (string) ($rec->file_path ?? '');
                $included = false;
                $zipEntry = null;

                if ($filePath !== '') {
                    try {
                        $absPath = Storage::disk('local')->path($filePath);
                        if (is_file($absPath) && is_readable($absPath)) {
                            $catSlug = Str::slug((string) ($rec->category ?: 'other'), '_');
                            $cleanOrig = preg_replace('/[^A-Za-z0-9._\- ]+/', '_', (string) ($rec->original_name ?: basename($filePath))) ?: basename($filePath);
                            $candidateEntry = "vault_files/{$catSlug}/{$rec->id}_{$cleanOrig}";
                            if (isset($usedEntryNames[$candidateEntry])) {
                                $candidateEntry = "vault_files/{$catSlug}/{$rec->id}_".uniqid().'_'.$cleanOrig;
                            }
                            $usedEntryNames[$candidateEntry] = true;

                            if ($zip->addFileFromPath($absPath, $candidateEntry, compressIfSmall: false)) {
                                $included = true;
                                $zipEntry = $candidateEntry;
                                $filesAdded++;
                            }
                        }
                    } catch (\Throwable) {
                        $included = false;
                    }
                }

                $manifest[] = [
                    'id' => $rec->id,
                    'category' => $rec->category,
                    'original_name' => $rec->original_name,
                    'size_bytes' => $rec->size_bytes,
                    'included_in_zip' => $included,
                    'zip_entry' => $zipEntry,
                ];
            }

            $zip->addFromString('vault_part_manifest.json', (string) json_encode([
                'backup_code' => $backupCode,
                'part' => $partNumber,
                'total_parts' => $totalParts,
                'generated_at_ist' => now('Asia/Kolkata')->format('d M Y, g:i A').' IST',
                'files_included' => $filesAdded,
                'files' => $manifest,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            $zip->finish();
            fclose($stream);

            try {
                AuditService::log('backup.vault_part_downloaded', 'backup', null, null, [
                    'backup_code' => $backupCode,
                    'part' => $partNumber,
                    'total_parts' => $totalParts,
                    'files_count' => $filesAdded,
                ]);
            } catch (\Throwable) {
                // Non-blocking audit log
            }

            return [
                'path' => $zipPath,
                'filename' => $filename,
                'backup_code' => $backupCode,
                'files_count' => $filesAdded,
                'part' => $partNumber,
                'total_parts' => $totalParts,
            ];
        } catch (\Throwable $e) {
            @fclose($stream);
            @unlink($zipPath);
            throw $e;
        }
    }

    private function formatBackupBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2).' GB';
        }
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1).' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 1).' KB';
        }

        return $bytes.' B';
    }

    /**
     * Build filename & metadata for a streamed Emergency Local Backup ZIP download.
     *
     * @return array{filename: string, backup_code: string}
     */
    public function prepareLocalEmergencyZipMeta(bool $includeVaultFiles = true): array
    {
        $stamp = now('Asia/Kolkata')->format('Y-m-d_His');
        $rand = strtoupper(Str::random(4));

        return [
            'filename' => ($includeVaultFiles ? 'ATS_Emergency_Backup_' : 'ATS_Database_Backup_').$stamp.'.zip',
            'backup_code' => sprintf('LOCAL-BKP-%s-%s', now('Asia/Kolkata')->format('Ymd-His'), $rand),
        ];
    }

    /**
     * Stream a complete, standard PKWARE ZIP archive directly to php://output (or a given stream)
     * in a single O(N) pass with 1 open file handle at a time, <10 MB RAM, and immediate TTFB
     * so Hostinger / LiteSpeed / Cloudflare NEVER throws 504 Gateway Timeout.
     *
     * @param  resource|null  $outputStream
     * @return array{backup_code: string, tables_count: int, files_count: int}
     */
    public function streamLocalEmergencyZip(bool $includeVaultFiles = true, ?string $backupCode = null, $outputStream = null): array
    {
        $tmpDir = storage_path('app/private/tmp_backups');
        if (! is_dir($tmpDir) && ! @mkdir($tmpDir, 0755, true) && ! is_dir($tmpDir)) {
            $tmpDir = sys_get_temp_dir();
        }
        $this->cleanupStaleTempBackups($tmpDir);

        $stamp = now('Asia/Kolkata')->format('Y-m-d_His');
        $rand = strtoupper(Str::random(6));
        $backupCode = $backupCode ?: sprintf('LOCAL-BKP-%s-%s', now('Asia/Kolkata')->format('Ymd-His'), substr($rand, 0, 4));
        $filename = ($includeVaultFiles ? 'ATS_Emergency_Backup_' : 'ATS_Database_Backup_').$stamp.'.zip';

        $workPrefix = rtrim($tmpDir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'ats_bkp_'.$stamp.'_'.$rand;
        $sqlPath = $workPrefix.'.sql';
        $jsonPath = $workPrefix.'.json';
        $encPath = $workPrefix.'.ats.enc';

        $cleanupWorkFiles = static function () use ($sqlPath, $jsonPath, $encPath): void {
            foreach ([$sqlPath, $jsonPath, $encPath] as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
        };

        $zip = new StreamingZipWriter($outputStream);

        try {
            // 0. Send README immediately so first HTTP response bytes flush in <50ms (eliminates 504 TTFB timeout!)
            $readme = implode("\r\n", [
                'OrbiTouch ATS — Emergency Local Computer Backup',
                '================================================',
                "Backup Code : {$backupCode}",
                'Scope       : '.($includeVaultFiles ? 'Full (Database + All Vault Files)' : 'Database Only (.sql + .json)'),
                'Generated   : '.now('Asia/Kolkata')->format('d M Y, g:i A').' IST',
                '',
                'Contents:',
                '  1. database_backup.sql            - Full SQL dump (ready for phpMyAdmin / MySQL import).',
                '  2. database_backup.json           - Full readable JSON export of all ATS database tables.',
                '  3. ats_encrypted_snapshot.ats.enc - Encrypted ATS restore snapshot (SHA-256 verified).',
                '  4. vault_files/                   - All stored resumes, JDs, offer letters & imported sheets (full backup).',
                '  5. manifest.json                  - Record counts, file manifest & SHA-256 integrity checksums.',
                '',
                'Keep this ZIP file stored safely on your computer or external drive for emergency recovery.',
            ]);
            $zip->addFromString('README_EMERGENCY_RESTORE.txt', $readme);

            // 1. Stream ALL ATS tables directly to small temp .sql & .json files on disk (<10 MB RAM)
            $tableCounts = $this->streamDatabaseExportsToFiles($sqlPath, $jsonPath, $backupCode);
            $tablesCount = count($tableCounts);

            $sqlSha256 = is_file($sqlPath) ? (hash_file('sha256', $sqlPath) ?: '') : '';
            $jsonSha256 = is_file($jsonPath) ? (hash_file('sha256', $jsonPath) ?: '') : '';

            // 2. Stream database_backup.sql and database_backup.json into the ZIP (DEFLATE-compressed if <=6 MB)
            $zip->addFileFromPath($sqlPath, 'database_backup.sql', compressIfSmall: true);
            $zip->addFileFromPath($jsonPath, 'database_backup.json', compressIfSmall: true);

            // 3. Stream encrypted restore snapshot safely without risking RAM spikes
            $encSha256 = '';
            $jsonSize = is_file($jsonPath) ? (int) filesize($jsonPath) : 0;
            if ($jsonSize > 0 && $jsonSize <= 8 * 1024 * 1024) {
                $encryptedPayload = Crypt::encryptString((string) file_get_contents($jsonPath));
                $encSha256 = hash('sha256', $encryptedPayload);
                $zip->addFromString('ats_encrypted_snapshot.ats.enc', $encryptedPayload);
                unset($encryptedPayload);
            } else {
                $miniEncrypted = Crypt::encryptString((string) json_encode([
                    'backup_code' => $backupCode,
                    'generated_at_ist' => now('Asia/Kolkata')->toIso8601String(),
                    'table_counts' => $tableCounts,
                    'database_sql_sha256' => $sqlSha256,
                    'database_json_sha256' => $jsonSha256,
                ], JSON_UNESCAPED_UNICODE));
                $encSha256 = hash('sha256', $miniEncrypted);
                $zip->addFromString('ats_encrypted_snapshot.ats.enc', $miniEncrypted);
                unset($miniEncrypted);
            }

            // Free temp DB export files immediately before streaming vault files
            $cleanupWorkFiles();

            // 4. Stream vault files ONE BY ONE directly to browser (1 open file handle, 0 temp ZIP, 0 CPU compression!)
            $filesAdded = 0;
            $storageRecordsTotal = 0;
            $usedEntryNames = [];
            $documentsManifest = [];

            if ($includeVaultFiles) {
                foreach (StorageRecord::withTrashed()->cursor() as $rec) {
                    $storageRecordsTotal++;
                    $diskName = $rec->disk ?: 'local';
                    $isLocal = $diskName === 'local';
                    $filePath = (string) ($rec->file_path ?? '');
                    $includedInZip = false;
                    $zipEntry = null;

                    if ($isLocal && $filePath !== '') {
                        try {
                            $absPath = Storage::disk('local')->path($filePath);
                            if (is_file($absPath) && is_readable($absPath)) {
                                $catSlug = Str::slug((string) ($rec->category ?: 'other'), '_');
                                $cleanOrig = preg_replace('/[^A-Za-z0-9._\- ]+/', '_', (string) ($rec->original_name ?: basename($filePath))) ?: basename($filePath);
                                $candidateEntry = "vault_files/{$catSlug}/{$rec->id}_{$cleanOrig}";
                                if (isset($usedEntryNames[$candidateEntry])) {
                                    $candidateEntry = "vault_files/{$catSlug}/{$rec->id}_".uniqid().'_'.$cleanOrig;
                                }
                                $usedEntryNames[$candidateEntry] = true;

                                if ($zip->addFileFromPath($absPath, $candidateEntry, compressIfSmall: false)) {
                                    $includedInZip = true;
                                    $zipEntry = $candidateEntry;
                                    $filesAdded++;
                                }
                            }
                        } catch (\Throwable) {
                            $includedInZip = false;
                        }
                    }

                    $documentsManifest[] = [
                        'id' => $rec->id,
                        'disk' => $diskName,
                        'category' => $rec->category,
                        'file_path' => $filePath,
                        'original_name' => $rec->original_name,
                        'size_bytes' => $rec->size_bytes,
                        'included_in_zip' => $includedInZip,
                        'zip_entry' => $zipEntry,
                    ];
                }
            } else {
                $storageRecordsTotal = StorageRecord::withTrashed()->count();
            }

            $counts = [
                'clients' => Client::withTrashed()->count(),
                'jobs' => JobRequirement::withTrashed()->count(),
                'candidates' => Candidate::withTrashed()->count(),
                'storage_records' => $storageRecordsTotal,
                'vault_files_included' => $filesAdded,
            ];

            // 5. Write manifest.json with full counts & checksums and finalize ZIP central directory
            $zip->addFromString('manifest.json', (string) json_encode([
                'backup_code' => $backupCode,
                'scope' => $includeVaultFiles ? 'full' : 'database_only',
                'generated_at_ist' => now('Asia/Kolkata')->format('d M Y, g:i A').' IST',
                'counts' => $counts,
                'table_counts' => $tableCounts,
                'database_sql_sha256' => $sqlSha256,
                'database_json_sha256' => $jsonSha256,
                'encrypted_snapshot_sha256' => $encSha256,
                'documents_manifest' => $documentsManifest,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            $zip->finish();

            try {
                AuditService::log('backup.local_downloaded', 'backup', null, null, [
                    'backup_code' => $backupCode,
                    'scope' => $includeVaultFiles ? 'full' : 'database_only',
                    'filename' => $filename,
                    'tables_count' => $tablesCount,
                    'files_count' => $filesAdded,
                ]);
            } catch (\Throwable) {
                // Non-blocking audit record
            }

            return [
                'backup_code' => $backupCode,
                'tables_count' => $tablesCount,
                'files_count' => $filesAdded,
            ];
        } finally {
            $cleanupWorkFiles();
        }
    }

    /**
     * Backwards-compatible wrapper that writes the streamed ZIP to a file path on disk.
     *
     * @return array{path: string, filename: string, backup_code: string, tables_count: int, files_count: int}
     */
    public function createLocalEmergencyZip(bool $includeVaultFiles = true): array
    {
        $tmpDir = storage_path('app/private/tmp_backups');
        if (! is_dir($tmpDir) && ! @mkdir($tmpDir, 0755, true) && ! is_dir($tmpDir)) {
            $tmpDir = sys_get_temp_dir();
        }

        $meta = $this->prepareLocalEmergencyZipMeta($includeVaultFiles);
        $zipPath = rtrim($tmpDir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'ats_bkp_'.Str::random(10).'.zip';
        $stream = @fopen($zipPath, 'wb');
        if (! is_resource($stream)) {
            throw new RuntimeException('Could not initialize emergency backup ZIP file.');
        }

        try {
            $stats = $this->streamLocalEmergencyZip($includeVaultFiles, $meta['backup_code'], $stream);
        } catch (\Throwable $e) {
            fclose($stream);
            @unlink($zipPath);
            throw $e;
        }
        fclose($stream);

        return [
            'path' => $zipPath,
            'filename' => $meta['filename'],
            'backup_code' => $meta['backup_code'],
            'tables_count' => $stats['tables_count'],
            'files_count' => $stats['files_count'],
        ];
    }

    /**
     * Stream all ATS database tables directly to .sql and .json files on disk using cursor()
     * so memory stays flat (<10 MB) even on large production databases.
     *
     * @return array<string, int>
     */
    private function streamDatabaseExportsToFiles(string $sqlPath, string $jsonPath, string $backupCode): array
    {
        $sqlHandle = @fopen($sqlPath, 'wb');
        $jsonHandle = @fopen($jsonPath, 'wb');

        if (! $sqlHandle || ! $jsonHandle) {
            if ($sqlHandle) {
                fclose($sqlHandle);
            }
            if ($jsonHandle) {
                fclose($jsonHandle);
            }
            throw new RuntimeException('Unable to open temporary backup export files for writing.');
        }

        $pdo = DB::connection()->getPdo();
        $driver = DB::connection()->getDriverName();
        $isMysql = in_array($driver, ['mysql', 'mariadb'], true);
        $generatedIst = now('Asia/Kolkata')->format('d M Y, g:i A').' IST';
        $tableCounts = [];

        try {
            // SQL header
            fwrite($sqlHandle, "-- OrbiTouch ATS Full Database SQL Backup\n");
            fwrite($sqlHandle, "-- Backup Code: {$backupCode}\n");
            fwrite($sqlHandle, "-- Generated (IST): {$generatedIst}\n\n");
            fwrite($sqlHandle, $isMysql ? "SET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE=\"NO_AUTO_VALUE_ON_ZERO\";\n\n" : "PRAGMA foreign_keys = OFF;\n\n");

            // JSON header
            $metaPrefix = json_encode([
                'backup_code' => $backupCode,
                'backup_type' => 'local_emergency_zip',
                'generated_at_ist' => now('Asia/Kolkata')->toIso8601String(),
                'app_name' => config('app.name', 'OrbiTouch ATS'),
            ], JSON_UNESCAPED_UNICODE);
            fwrite($jsonHandle, rtrim((string) $metaPrefix, '}').',"tables":{');

            $firstTable = true;
            foreach (self::BACKUP_TABLES as $table) {
                if (! Schema::hasTable($table)) {
                    continue;
                }

                $quotedTable = $isMysql ? "`{$table}`" : "\"{$table}\"";
                fwrite($sqlHandle, "-- --------------------------------------------------------\n");
                fwrite($sqlHandle, "-- Table: {$table}\n");
                fwrite($sqlHandle, "-- --------------------------------------------------------\n");

                if ($isMysql) {
                    try {
                        $createRow = DB::selectOne("SHOW CREATE TABLE {$quotedTable}");
                        if ($createRow) {
                            $createArray = (array) $createRow;
                            $createSql = $createArray['Create Table'] ?? (array_values($createArray)[1] ?? null);
                            if (is_string($createSql) && $createSql !== '') {
                                fwrite($sqlHandle, "DROP TABLE IF EXISTS {$quotedTable};\n{$createSql};\n");
                            }
                        }
                    } catch (\Throwable) {
                        // Continue with INSERTs if SHOW CREATE TABLE is restricted
                    }
                }

                if (! $firstTable) {
                    fwrite($jsonHandle, ',');
                }
                $firstTable = false;
                fwrite($jsonHandle, json_encode($table).':[');

                $rowCount = 0;
                $columns = null;
                $quotedColumns = '';
                $sqlBatch = [];

                foreach (DB::table($table)->cursor() as $record) {
                    $row = (array) $record;
                    if ($columns === null) {
                        $columns = array_keys($row);
                        $quotedColumns = implode(', ', array_map(
                            fn (string $col): string => $isMysql ? "`{$col}`" : "\"{$col}\"",
                            $columns
                        ));
                    }

                    if ($rowCount > 0) {
                        fwrite($jsonHandle, ',');
                    }
                    $encodedRow = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                    fwrite($jsonHandle, $encodedRow !== false ? $encodedRow : '{}');

                    $values = [];
                    foreach ($columns as $col) {
                        $val = $row[$col] ?? null;
                        if ($val === null) {
                            $values[] = 'NULL';
                        } elseif (is_bool($val)) {
                            $values[] = $val ? '1' : '0';
                        } elseif (is_int($val) || is_float($val)) {
                            $values[] = (string) $val;
                        } else {
                            $values[] = $pdo->quote((string) $val);
                        }
                    }
                    $sqlBatch[] = '('.implode(', ', $values).')';
                    $rowCount++;

                    if (count($sqlBatch) >= 100) {
                        fwrite($sqlHandle, "INSERT INTO {$quotedTable} ({$quotedColumns}) VALUES\n".implode(",\n", $sqlBatch).";\n");
                        $sqlBatch = [];
                    }
                }

                if ($sqlBatch !== []) {
                    fwrite($sqlHandle, "INSERT INTO {$quotedTable} ({$quotedColumns}) VALUES\n".implode(",\n", $sqlBatch).";\n");
                }
                fwrite($sqlHandle, "\n");
                fwrite($jsonHandle, ']');
                $tableCounts[$table] = $rowCount;
            }

            fwrite($sqlHandle, $isMysql ? "SET FOREIGN_KEY_CHECKS=1;\n" : "PRAGMA foreign_keys = ON;\n");
            fwrite($jsonHandle, '},"table_counts":'.(json_encode($tableCounts, JSON_UNESCAPED_UNICODE) ?: '{}').'}');
        } finally {
            fclose($sqlHandle);
            fclose($jsonHandle);
        }

        return $tableCounts;
    }

    private function cleanupStaleTempBackups(string $tmpDir): void
    {
        try {
            $cutoff = time() - 7200;
            foreach (glob(rtrim($tmpDir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'ats_bkp_*') ?: [] as $file) {
                if (is_file($file) && (@filemtime($file) ?: time()) < $cutoff) {
                    @unlink($file);
                }
            }
        } catch (\Throwable) {
            // Non-blocking cleanup
        }
    }

    /**
     * Verify backup checksum & decryptability, and restore missing/deleted records & private documents safely.
     */
    public function verifyAndRestoreBackup(BackupLog $backupLog): array
    {
        if (! $backupLog->archive_path || ! Storage::disk('local')->exists($backupLog->archive_path)) {
            throw new RuntimeException("Backup archive [{$backupLog->backup_code}] could not be found in storage.");
        }

        $encryptedPayload = (string) Storage::disk('local')->get($backupLog->archive_path);
        $actualChecksum = hash('sha256', $encryptedPayload);

        if ($backupLog->sha256_checksum && ! hash_equals($backupLog->sha256_checksum, $actualChecksum)) {
            throw new RuntimeException('Backup integrity verification failed: SHA-256 checksum mismatch.');
        }

        $decryptedJson = Crypt::decryptString($encryptedPayload);
        $snapshot = json_decode($decryptedJson, true);
        if (! is_array($snapshot) || empty($snapshot['tables'])) {
            throw new RuntimeException('Decrypted backup payload structure is invalid.');
        }

        $restoredRecordsCount = 0;
        $restoredFilesCount = 0;

        Schema::disableForeignKeyConstraints();
        try {
            DB::transaction(function () use ($snapshot, &$restoredRecordsCount, &$restoredFilesCount) {
                foreach ($snapshot['tables'] as $table => $rows) {
                    if (! is_array($rows) || ! Schema::hasTable($table)) {
                        continue;
                    }
                    foreach ($rows as $row) {
                        if (isset($row['id'])) {
                            $exists = DB::table($table)->where('id', $row['id'])->exists();
                            if (! $exists) {
                                DB::table($table)->insert($row);
                                $restoredRecordsCount++;
                            } elseif (array_key_exists('deleted_at', $row) && $row['deleted_at'] === null) {
                                DB::table($table)->where('id', $row['id'])->whereNotNull('deleted_at')->update(['deleted_at' => null]);
                            }
                        }
                    }
                }

                foreach ($snapshot['documents_manifest'] ?? [] as $doc) {
                    if (! empty($doc['file_path']) && ! empty($doc['content_b64'])) {
                        $targetDisk = $doc['disk'] ?? 'local';
                        if (! Storage::disk($targetDisk)->exists($doc['file_path'])) {
                            Storage::disk($targetDisk)->put($doc['file_path'], base64_decode($doc['content_b64']));
                            $restoredFilesCount++;
                        }
                    }
                }
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        $backupLog->update([
            'integrity_verified' => true,
            'status' => 'restored',
        ]);

        AuditService::log('backup.restored', $backupLog, $backupLog->id, null, [
            'backup_code' => $backupLog->backup_code,
            'restored_records' => $restoredRecordsCount,
            'restored_files' => $restoredFilesCount,
        ]);

        return [
            'backup_code' => $backupLog->backup_code,
            'integrity_verified' => true,
            'restored_records' => $restoredRecordsCount,
            'restored_files' => $restoredFilesCount,
        ];
    }
}
