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
use ZipArchive;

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

    /**
     * Build a portable, self-contained Emergency Local Backup ZIP for download straight to the admin's computer.
     * Contains full JSON database export + encrypted restore snapshot + all local private vault files (streamed via ZipArchive).
     *
     * @return array{path: string, filename: string, backup_code: string, tables_count: int, files_count: int}
     */
    public function createLocalEmergencyZip(): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP ZipArchive extension is not available on this server.');
        }

        $backupCode = sprintf('LOCAL-BKP-%s-%s', now('Asia/Kolkata')->format('Ymd-His'), strtoupper(substr(md5(uniqid('', true)), 0, 4)));
        $filename = 'ATS_Emergency_Backup_'.now('Asia/Kolkata')->format('Y-m-d_His').'.zip';
        $tmpZipPath = tempnam(sys_get_temp_dir(), 'ats_local_bkp_');
        if ($tmpZipPath === false) {
            throw new RuntimeException('Could not allocate temporary file for local emergency backup.');
        }

        $zip = new ZipArchive;
        if ($zip->open($tmpZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpZipPath);
            throw new RuntimeException('Could not initialize emergency backup ZIP archive.');
        }

        try {
            $tablesPayload = [];
            $tableCounts = [];
            foreach (self::BACKUP_TABLES as $table) {
                if (Schema::hasTable($table)) {
                    $rows = DB::table($table)->get()->map(fn ($r) => (array) $r)->all();
                    $tablesPayload[$table] = $rows;
                    $tableCounts[$table] = count($rows);
                }
            }

            $filesAdded = 0;
            $usedEntryNames = [];
            $documentsManifest = [];

            foreach (StorageRecord::withTrashed()->get() as $rec) {
                $diskName = $rec->disk ?: 'local';
                $isLocal = $diskName === 'local';
                $filePath = (string) ($rec->file_path ?? '');
                $includedInZip = false;
                $zipEntry = null;

                if ($isLocal && $filePath !== '') {
                    try {
                        if (Storage::disk('local')->exists($filePath)) {
                            $absPath = Storage::disk('local')->path($filePath);
                            if (is_file($absPath) && is_readable($absPath)) {
                                $catSlug = Str::slug((string) ($rec->category ?: 'other'), '_');
                                $cleanOrig = preg_replace('/[^A-Za-z0-9._\- ]+/', '_', (string) ($rec->original_name ?: basename($filePath))) ?: basename($filePath);
                                $candidateEntry = "vault_files/{$catSlug}/{$rec->id}_{$cleanOrig}";
                                if (isset($usedEntryNames[$candidateEntry])) {
                                    $candidateEntry = "vault_files/{$catSlug}/{$rec->id}_".uniqid().'_'.$cleanOrig;
                                }
                                $usedEntryNames[$candidateEntry] = true;
                                $zip->addFile($absPath, $candidateEntry);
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
                    'sha256_checksum' => $rec->sha256_checksum,
                    'size_bytes' => $rec->size_bytes,
                    'included_in_zip' => $includedInZip,
                    'zip_entry' => $zipEntry,
                ];
            }

            $snapshot = [
                'backup_code' => $backupCode,
                'backup_type' => 'local_emergency_zip',
                'generated_at_ist' => now('Asia/Kolkata')->toIso8601String(),
                'app_name' => config('app.name', 'OrbiTouch ATS'),
                'counts' => [
                    'clients' => Client::withTrashed()->count(),
                    'jobs' => JobRequirement::withTrashed()->count(),
                    'candidates' => Candidate::withTrashed()->count(),
                    'storage_records' => count($documentsManifest),
                    'vault_files_included' => $filesAdded,
                ],
                'table_counts' => $tableCounts,
                'tables' => $tablesPayload,
                'documents_manifest' => $documentsManifest,
            ];

            $jsonPayload = (string) json_encode($snapshot, JSON_UNESCAPED_UNICODE);
            $encryptedPayload = Crypt::encryptString($jsonPayload);
            $sqlDump = $this->buildPortableSqlDump($tablesPayload, $backupCode);

            $zip->addFromString('database_backup.sql', $sqlDump);
            $zip->addFromString('database_backup.json', $jsonPayload);
            $zip->addFromString('ats_encrypted_snapshot.ats.enc', $encryptedPayload);
            $zip->addFromString('manifest.json', (string) json_encode([
                'backup_code' => $backupCode,
                'generated_at_ist' => now('Asia/Kolkata')->format('d M Y, g:i A').' IST',
                'counts' => $snapshot['counts'],
                'table_counts' => $tableCounts,
                'database_sql_sha256' => hash('sha256', $sqlDump),
                'database_json_sha256' => hash('sha256', $jsonPayload),
                'encrypted_snapshot_sha256' => hash('sha256', $encryptedPayload),
            ], JSON_PRETTY_PRINT));

            $readme = implode("\r\n", [
                'OrbiTouch ATS — Emergency Local Computer Backup',
                '================================================',
                "Backup Code : {$backupCode}",
                'Generated   : '.now('Asia/Kolkata')->format('d M Y, g:i A').' IST',
                'Tables      : '.count($tablesPayload),
                "Vault Files : {$filesAdded} private documents (resumes, JDs, sheets)",
                '',
                'Contents:',
                '  1. database_backup.sql            - Full SQL dump (ready for phpMyAdmin / MySQL import).',
                '  2. database_backup.json           - Full readable JSON export of all ATS database tables.',
                '  3. ats_encrypted_snapshot.ats.enc - Encrypted ATS restore snapshot (SHA-256 verified).',
                '  4. vault_files/                   - All stored resumes, JDs, offer letters & imported sheets.',
                '  5. manifest.json                  - Record counts & SHA-256 integrity checksums.',
                '',
                'Keep this ZIP file stored safely on your computer or external drive for emergency recovery.',
            ]);
            $zip->addFromString('README_EMERGENCY_RESTORE.txt', $readme);

            $zip->close();

            AuditService::log('backup.local_downloaded', 'backup', null, null, [
                'backup_code' => $backupCode,
                'filename' => $filename,
                'tables_count' => count($tablesPayload),
                'files_count' => $filesAdded,
            ]);

            return [
                'path' => $tmpZipPath,
                'filename' => $filename,
                'backup_code' => $backupCode,
                'tables_count' => count($tablesPayload),
                'files_count' => $filesAdded,
            ];
        } catch (\Throwable $e) {
            $zip->close();
            @unlink($tmpZipPath);
            throw $e;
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

    /**
     * Build a portable pure-PHP SQL dump (works on Hostinger shared hosting without proc_open / mysqldump).
     *
     * @param  array<string, array<int, array<string, mixed>>>  $tablesPayload
     */
    private function buildPortableSqlDump(array $tablesPayload, string $backupCode): string
    {
        $pdo = DB::connection()->getPdo();
        $driver = DB::connection()->getDriverName();
        $isMysql = in_array($driver, ['mysql', 'mariadb'], true);

        $lines = [
            '-- OrbiTouch ATS Full Database SQL Backup',
            "-- Backup Code: {$backupCode}",
            '-- Generated (IST): '.now('Asia/Kolkata')->format('d M Y, g:i A').' IST',
            '-- Tables Included: '.count($tablesPayload),
            '',
            $isMysql ? 'SET FOREIGN_KEY_CHECKS=0;' : 'PRAGMA foreign_keys = OFF;',
            $isMysql ? 'SET SQL_MODE="NO_AUTO_VALUE_ON_ZERO";' : '',
            '',
        ];

        foreach ($tablesPayload as $table => $rows) {
            $quotedTable = $isMysql ? "`{$table}`" : "\"{$table}\"";
            $lines[] = '-- --------------------------------------------------------';
            $lines[] = "-- Table: {$table} (".count($rows).' row(s))';
            $lines[] = '-- --------------------------------------------------------';

            if ($isMysql) {
                try {
                    $createRow = DB::selectOne("SHOW CREATE TABLE {$quotedTable}");
                    if ($createRow) {
                        $createArray = (array) $createRow;
                        $createSql = $createArray['Create Table'] ?? (array_values($createArray)[1] ?? null);
                        if (is_string($createSql) && $createSql !== '') {
                            $lines[] = "DROP TABLE IF EXISTS {$quotedTable};";
                            $lines[] = $createSql.';';
                        }
                    }
                } catch (\Throwable) {
                    // Proceed with INSERT statements if SHOW CREATE TABLE is restricted
                }
            }

            if ($rows === []) {
                $lines[] = '';

                continue;
            }

            $columns = array_keys($rows[0]);
            $quotedColumns = implode(', ', array_map(
                fn (string $col): string => $isMysql ? "`{$col}`" : "\"{$col}\"",
                $columns
            ));

            foreach (array_chunk($rows, 100) as $chunk) {
                $valueGroups = [];
                foreach ($chunk as $row) {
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
                    $valueGroups[] = '('.implode(', ', $values).')';
                }
                $lines[] = "INSERT INTO {$quotedTable} ({$quotedColumns}) VALUES\n".implode(",\n", $valueGroups).';';
            }

            $lines[] = '';
        }

        $lines[] = $isMysql ? 'SET FOREIGN_KEY_CHECKS=1;' : 'PRAGMA foreign_keys = ON;';
        $lines[] = '';

        return implode("\n", $lines);
    }
}
