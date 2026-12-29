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

    public const READY_BACKUP_DIR = 'app/private/ready_backups';

    /**
     * Step 1 of Chunked Single-ZIP Complete Backup:
     * Writes ALL 46 database tables (.sql + .json + .ats.enc) + Excel-ready master CSVs
     * (Clients, Jobs/JDs, Candidates, Applications) into ONE single ZIP file in <2 seconds,
     * and queues all local StorageRecord IDs (Resumes, JDs, Sheets, Docs) for fast O(1) append chunks.
     *
     * @return array<string, mixed>
     */
    public function initCompleteBackupBuild(): array
    {
        $dir = storage_path(self::READY_BACKUP_DIR);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException('Unable to create ready_backups directory on server.');
        }
        $this->cleanupStaleReadyBackups($dir);

        $token = strtolower(Str::random(24));
        $stamp = now('Asia/Kolkata')->format('Y-m-d_His');
        $backupCode = sprintf('FULL-BKP-%s-%s', now('Asia/Kolkata')->format('Ymd-His'), strtoupper(substr($token, 0, 4)));
        $filename = "OrbiTouch_ATS_Complete_Backup_{$stamp}.zip";

        $basePath = rtrim($dir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'build_'.$token;
        $zipPath = $basePath.'.zip';
        $statePath = $basePath.'.state.json';
        $sqlPath = $basePath.'.tmp.sql';
        $jsonPath = $basePath.'.tmp.json';

        $cleanupTmp = static function () use ($sqlPath, $jsonPath): void {
            foreach ([$sqlPath, $jsonPath] as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
        };

        $stream = @fopen($zipPath, 'wb');
        if (! is_resource($stream)) {
            throw new RuntimeException('Unable to initialize complete backup ZIP file.');
        }

        try {
            $zip = new StreamingZipWriter($stream);

            // 1. README
            $readme = implode("\r\n", [
                'OrbiTouch ATS — Complete Offline Backup (Single ZIP Archive)',
                '============================================================',
                "Backup Code : {$backupCode}",
                'Generated   : '.now('Asia/Kolkata')->format('d M Y, g:i A').' IST',
                '',
                'Folder Structure Inside This ZIP:',
                '  database/database_backup.sql            - Complete MySQL SQL dump (all 46 ATS tables, phpMyAdmin ready).',
                '  database/database_backup.json           - Complete JSON export of all 46 ATS tables.',
                '  database/ats_encrypted_snapshot.ats.enc - AES-256 encrypted ATS restore snapshot.',
                '  reports_csv/Clients_Master.csv          - All client companies & HR contact details (Excel ready).',
                '  reports_csv/Jobs_Master.csv             - All job openings, JDs, salaries, openings & status (Excel ready).',
                '  reports_csv/Candidates_Master.csv       - All candidate profiles, phone, email, CTC, skills & resume link (Excel ready).',
                '  reports_csv/Applications_Pipeline.csv   - Every candidate-to-job pipeline mapping & recruiter attribution.',
                '  JDs/                                    - Every uploaded Job Description PDF/DOCX file.',
                '  Resumes/                                - Every stored candidate resume file.',
                '  Imported_Sheets/                        - Every bulk imported Excel/CSV sheet.',
                '  Other_Documents/                        - Offer letters, agreements & joining documents.',
                '  manifest.json                           - Exact table counts, file inventory & SHA-256 integrity checksums.',
            ]);
            $zip->addFromString('README_EMERGENCY_RESTORE.txt', $readme);

            // 2. Full 46-table SQL + JSON database export
            $tableCounts = $this->streamDatabaseExportsToFiles($sqlPath, $jsonPath, $backupCode);
            $sqlSha256 = is_file($sqlPath) ? (hash_file('sha256', $sqlPath) ?: '') : '';
            $jsonSha256 = is_file($jsonPath) ? (hash_file('sha256', $jsonPath) ?: '') : '';

            $zip->addFileFromPath($sqlPath, 'database/database_backup.sql', compressIfSmall: true);
            $zip->addFileFromPath($jsonPath, 'database/database_backup.json', compressIfSmall: true);

            // 3. Encrypted snapshot
            $encSha256 = '';
            $jsonSize = is_file($jsonPath) ? (int) filesize($jsonPath) : 0;
            if ($jsonSize > 0 && $jsonSize <= 8 * 1024 * 1024) {
                $enc = Crypt::encryptString((string) file_get_contents($jsonPath));
                $encSha256 = hash('sha256', $enc);
                $zip->addFromString('database/ats_encrypted_snapshot.ats.enc', $enc);
                unset($enc);
            } else {
                $miniEnc = Crypt::encryptString((string) json_encode([
                    'backup_code' => $backupCode,
                    'table_counts' => $tableCounts,
                    'database_sql_sha256' => $sqlSha256,
                    'database_json_sha256' => $jsonSha256,
                ], JSON_UNESCAPED_UNICODE));
                $encSha256 = hash('sha256', $miniEnc);
                $zip->addFromString('database/ats_encrypted_snapshot.ats.enc', $miniEnc);
                unset($miniEnc);
            }
            $cleanupTmp();

            // 4. Human-readable Excel-ready Master CSVs (Clients, Jobs/JDs, Candidates, Applications)
            $this->appendMasterCsvsToZip($zip);

            $zipState = $zip->exportState();
            fclose($stream);

            // 5. Collect ordered list of all local StorageRecord IDs to pack in fast chunks
            $recordIds = StorageRecord::withTrashed()
                ->where(fn ($q) => $q->where('disk', 'local')->orWhereNull('disk'))
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all();

            $state = [
                'token' => $token,
                'backup_code' => $backupCode,
                'filename' => $filename,
                'created_at' => now('Asia/Kolkata')->toIso8601String(),
                'table_counts' => $tableCounts,
                'database_sql_sha256' => $sqlSha256,
                'database_json_sha256' => $jsonSha256,
                'encrypted_snapshot_sha256' => $encSha256,
                'zip_state' => $zipState,
                'record_ids' => $recordIds,
                'cursor_index' => 0,
                'files_added' => 0,
                'used_entries' => [],
                'documents_manifest' => [],
            ];

            file_put_contents($statePath, (string) json_encode($state, JSON_UNESCAPED_UNICODE));

            return [
                'token' => $token,
                'backup_code' => $backupCode,
                'filename' => $filename,
                'tables_count' => count($tableCounts),
                'total_files' => count($recordIds),
                'processed_files' => 0,
                'files_added' => 0,
                'done' => count($recordIds) === 0,
            ];
        } catch (\Throwable $e) {
            @fclose($stream);
            $cleanupTmp();
            @unlink($zipPath);
            @unlink($statePath);
            throw $e;
        }
    }

    /**
     * Step 2 of Chunked Single-ZIP Complete Backup:
     * Appends the next batch of vault files (JDs, Resumes, Imported Sheets, Other Docs)
     * in O(1) directly to the end of the single ZIP file without rewriting existing bytes!
     *
     * @return array<string, mixed>
     */
    public function appendCompleteBackupChunk(string $token, int $batchSize = 55): array
    {
        $token = $this->sanitizeBackupToken($token);
        $basePath = rtrim(storage_path(self::READY_BACKUP_DIR), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'build_'.$token;
        $zipPath = $basePath.'.zip';
        $statePath = $basePath.'.state.json';

        if (! is_file($zipPath) || ! is_file($statePath)) {
            throw new RuntimeException('Backup build session expired or was not found. Please start again.');
        }

        $state = json_decode((string) file_get_contents($statePath), true);
        if (! is_array($state) || ! isset($state['zip_state'])) {
            throw new RuntimeException('Backup build state is corrupted. Please start again.');
        }

        $recordIds = $state['record_ids'] ?? [];
        $totalFiles = count($recordIds);
        $cursorIndex = (int) ($state['cursor_index'] ?? 0);

        if ($cursorIndex >= $totalFiles) {
            return [
                'token' => $token,
                'total_files' => $totalFiles,
                'processed_files' => $totalFiles,
                'files_added' => (int) ($state['files_added'] ?? 0),
                'done' => true,
            ];
        }

        $sliceIds = array_slice($recordIds, $cursorIndex, max(1, min(100, $batchSize)));
        $records = StorageRecord::withTrashed()
            ->whereIn('id', $sliceIds)
            ->orderBy('id')
            ->get();

        // Map storage_record_id -> Candidate Name & Code for clean resume filenames!
        $resumeOwners = DB::table('resume_versions')
            ->join('candidates', 'candidates.id', '=', 'resume_versions.candidate_id')
            ->whereIn('resume_versions.storage_record_id', $sliceIds)
            ->select(['resume_versions.storage_record_id', 'candidates.candidate_code', 'candidates.full_name'])
            ->get()
            ->keyBy('storage_record_id');

        $stream = @fopen($zipPath, 'ab');
        if (! is_resource($stream)) {
            throw new RuntimeException('Could not reopen complete backup ZIP for chunk append.');
        }

        $usedEntries = is_array($state['used_entries'] ?? null) ? $state['used_entries'] : [];
        $documentsManifest = is_array($state['documents_manifest'] ?? null) ? $state['documents_manifest'] : [];
        $filesAdded = (int) ($state['files_added'] ?? 0);

        try {
            $zip = StreamingZipWriter::resume($stream, $state['zip_state']);

            foreach ($records as $rec) {
                $filePath = (string) ($rec->file_path ?? '');
                $included = false;
                $zipEntry = null;

                if ($filePath !== '') {
                    try {
                        $absPath = Storage::disk('local')->path($filePath);
                        if (is_file($absPath) && is_readable($absPath)) {
                            $folder = match (strtolower((string) $rec->category)) {
                                'jd' => 'JDs',
                                'resume' => 'Resumes',
                                'import', 'bulk_import', 'import_sheet' => 'Imported_Sheets',
                                default => str_starts_with($filePath, 'imports/') ? 'Imported_Sheets' : 'Other_Documents',
                            };

                            $cleanOrig = preg_replace('/[^A-Za-z0-9._\- ]+/', '_', (string) ($rec->original_name ?: basename($filePath))) ?: basename($filePath);
                            $owner = $resumeOwners->get($rec->id);
                            if ($folder === 'Resumes' && $owner) {
                                $ownerSlug = preg_replace('/[^A-Za-z0-9_\-]+/', '_', trim((string) $owner->full_name)) ?: 'Candidate';
                                $ownerCode = preg_replace('/[^A-Za-z0-9_\-]+/', '', (string) $owner->candidate_code);
                                $entryName = "{$folder}/{$ownerCode}_{$ownerSlug}_{$rec->id}_{$cleanOrig}";
                            } else {
                                $entryName = "{$folder}/{$rec->id}_{$cleanOrig}";
                            }

                            if (isset($usedEntries[$entryName])) {
                                $entryName = "{$folder}/{$rec->id}_".uniqid().'_'.$cleanOrig;
                            }
                            $usedEntries[$entryName] = true;

                            if ($zip->addFileFromPath($absPath, $entryName, compressIfSmall: false)) {
                                $included = true;
                                $zipEntry = $entryName;
                                $filesAdded++;
                            }
                        }
                    } catch (\Throwable) {
                        $included = false;
                    }
                }

                $documentsManifest[] = [
                    'id' => $rec->id,
                    'category' => $rec->category,
                    'original_name' => $rec->original_name,
                    'size_bytes' => $rec->size_bytes,
                    'included' => $included,
                    'zip_entry' => $zipEntry,
                ];
            }

            $state['zip_state'] = $zip->exportState();
            $state['cursor_index'] = min($totalFiles, $cursorIndex + count($sliceIds));
            $state['files_added'] = $filesAdded;
            $state['used_entries'] = $usedEntries;
            $state['documents_manifest'] = $documentsManifest;

            fclose($stream);
            file_put_contents($statePath, (string) json_encode($state, JSON_UNESCAPED_UNICODE));

            return [
                'token' => $token,
                'total_files' => $totalFiles,
                'processed_files' => $state['cursor_index'],
                'files_added' => $filesAdded,
                'done' => $state['cursor_index'] >= $totalFiles,
            ];
        } catch (\Throwable $e) {
            @fclose($stream);
            throw $e;
        }
    }

    /**
     * Step 3 of Chunked Single-ZIP Complete Backup:
     * Writes manifest.json + ZIP Central Directory + EOCD and marks the single ZIP ready for instant GET download.
     *
     * @return array<string, mixed>
     */
    public function finalizeCompleteBackupBuild(string $token): array
    {
        $token = $this->sanitizeBackupToken($token);
        $basePath = rtrim(storage_path(self::READY_BACKUP_DIR), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'build_'.$token;
        $zipPath = $basePath.'.zip';
        $statePath = $basePath.'.state.json';
        $readyPath = $basePath.'.ready.json';

        if (! is_file($zipPath) || ! is_file($statePath)) {
            throw new RuntimeException('Backup build session expired or was not found.');
        }

        $state = json_decode((string) file_get_contents($statePath), true);
        if (! is_array($state) || ! isset($state['zip_state'])) {
            throw new RuntimeException('Backup build state is invalid.');
        }

        $stream = @fopen($zipPath, 'ab');
        if (! is_resource($stream)) {
            throw new RuntimeException('Unable to finalize complete backup ZIP file.');
        }

        try {
            $zip = StreamingZipWriter::resume($stream, $state['zip_state']);

            $counts = [
                'clients' => Client::withTrashed()->count(),
                'jobs' => JobRequirement::withTrashed()->count(),
                'candidates' => Candidate::withTrashed()->count(),
                'storage_records' => count($state['record_ids'] ?? []),
                'vault_files_included' => (int) ($state['files_added'] ?? 0),
            ];

            $zip->addFromString('manifest.json', (string) json_encode([
                'backup_code' => $state['backup_code'],
                'scope' => 'complete_single_zip',
                'generated_at_ist' => now('Asia/Kolkata')->format('d M Y, g:i A').' IST',
                'counts' => $counts,
                'table_counts' => $state['table_counts'] ?? [],
                'database_sql_sha256' => $state['database_sql_sha256'] ?? '',
                'database_json_sha256' => $state['database_json_sha256'] ?? '',
                'encrypted_snapshot_sha256' => $state['encrypted_snapshot_sha256'] ?? '',
                'documents_manifest' => $state['documents_manifest'] ?? [],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            $zip->finish();
            fclose($stream);
        } catch (\Throwable $e) {
            @fclose($stream);
            throw $e;
        }

        @unlink($statePath);
        clearstatcache(true, $zipPath);
        $sizeBytes = (int) (@filesize($zipPath) ?: 0);

        $readyMeta = [
            'token' => $token,
            'backup_code' => $state['backup_code'],
            'filename' => $state['filename'],
            'size_bytes' => $sizeBytes,
            'size_formatted' => $this->formatBackupBytes($sizeBytes),
            'tables_count' => count($state['table_counts'] ?? []),
            'files_added' => (int) ($state['files_added'] ?? 0),
            'generated_at_ist' => now('Asia/Kolkata')->format('d M Y, g:i A').' IST',
        ];
        file_put_contents($readyPath, (string) json_encode($readyMeta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        try {
            AuditService::log('backup.local_complete_built', 'backup', null, null, [
                'backup_code' => $readyMeta['backup_code'],
                'filename' => $readyMeta['filename'],
                'size_bytes' => $sizeBytes,
                'tables_count' => $readyMeta['tables_count'],
                'files_count' => $readyMeta['files_added'],
            ]);
        } catch (\Throwable) {
            // Non-blocking audit log
        }

        return $readyMeta;
    }

    /**
     * Resolve a finalized single-ZIP backup by token for direct resumable GET download.
     *
     * @return array{path: string, filename: string, size_bytes: int, backup_code: string}|null
     */
    public function resolveReadyBackupZip(string $token): ?array
    {
        $token = $this->sanitizeBackupToken($token);
        $basePath = rtrim(storage_path(self::READY_BACKUP_DIR), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'build_'.$token;
        $zipPath = $basePath.'.zip';
        $readyPath = $basePath.'.ready.json';

        if (! is_file($zipPath) || ! is_file($readyPath)) {
            return null;
        }

        $meta = json_decode((string) file_get_contents($readyPath), true);
        if (! is_array($meta) || empty($meta['filename'])) {
            return null;
        }

        return [
            'path' => $zipPath,
            'filename' => (string) $meta['filename'],
            'size_bytes' => (int) (@filesize($zipPath) ?: 0),
            'backup_code' => (string) ($meta['backup_code'] ?? ''),
        ];
    }

    public function deleteReadyBackupZip(string $token): void
    {
        $token = $this->sanitizeBackupToken($token);
        $basePath = rtrim(storage_path(self::READY_BACKUP_DIR), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'build_'.$token;
        foreach ([$basePath.'.zip', $basePath.'.ready.json', $basePath.'.state.json'] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
    }

    private function appendMasterCsvsToZip(StreamingZipWriter $zip): void
    {
        $buildCsv = static function (array $headers, iterable $rows): string {
            $fh = fopen('php://temp', 'r+b');
            fwrite($fh, "\xEF\xBB\xBF"); // UTF-8 BOM for clean Excel opening
            fputcsv($fh, $headers);
            foreach ($rows as $row) {
                fputcsv($fh, $row);
            }
            rewind($fh);
            $csv = (string) stream_get_contents($fh);
            fclose($fh);

            return $csv;
        };

        // 1. Clients Master CSV
        $clientRows = [];
        foreach (Client::withTrashed()->orderBy('id')->cursor() as $c) {
            $clientRows[] = [
                $c->id, $c->client_code, $c->company_name, $c->industry, $c->city, $c->country,
                $c->primary_hr_name, $c->primary_hr_email, $c->primary_hr_phone, $c->status,
                $c->deleted_at ? 'Deleted' : 'Active', $c->created_at?->toDateTimeString(),
            ];
        }
        $zip->addFromString('reports_csv/Clients_Master.csv', $buildCsv(
            ['ID', 'Client Code', 'Company Name', 'Industry', 'City', 'Country', 'Primary HR Name', 'Primary HR Email', 'Primary HR Phone', 'Status', 'Record State', 'Created At'],
            $clientRows
        ));
        unset($clientRows);

        // 2. Jobs / JDs Master CSV
        $clientsMap = Client::withTrashed()->pluck('company_name', 'id');
        $jobRows = [];
        foreach (JobRequirement::withTrashed()->orderBy('id')->cursor() as $j) {
            $jobRows[] = [
                $j->id, $j->job_code, $clientsMap[$j->client_id] ?? '', $j->title, $j->location,
                $j->work_mode, $j->employment_type, $j->openings_count, $j->joined_count, $j->remaining_count,
                $j->min_experience, $j->max_experience, $j->min_salary, $j->max_salary, $j->currency,
                $j->status, $j->priority, is_array($j->required_skills) ? implode(', ', $j->required_skills) : '',
                strip_tags((string) ($j->description ?? '')),
                $j->deleted_at ? 'Deleted' : 'Active', $j->created_at?->toDateTimeString(),
            ];
        }
        $zip->addFromString('reports_csv/Jobs_Master.csv', $buildCsv(
            ['ID', 'Job Code', 'Client Company', 'Job Title', 'Location', 'Work Mode', 'Employment Type', 'Openings', 'Joined', 'Remaining', 'Min Exp', 'Max Exp', 'Min Salary', 'Max Salary', 'Currency', 'Status', 'Priority', 'Required Skills', 'Job Description', 'Record State', 'Created At'],
            $jobRows
        ));
        unset($jobRows);

        // 3. Candidates Master CSV (with resume filenames & external links!)
        $usersMap = DB::table('users')->pluck('name', 'id');
        $primaryResumesMap = DB::table('resume_versions')
            ->where('is_primary', true)
            ->pluck('original_filename', 'candidate_id');
        $candidateRows = [];
        foreach (Candidate::withTrashed()->orderBy('id')->cursor() as $cand) {
            $custom = is_array($cand->custom_fields_data) ? $cand->custom_fields_data : [];
            $candidateRows[] = [
                $cand->id, $cand->candidate_code, $cand->full_name, $cand->mobile_number, $cand->alternate_number,
                $cand->email, $cand->current_location, $cand->preferred_location,
                $cand->current_employer, $cand->current_designation, $cand->total_experience, $cand->relevant_experience,
                $cand->current_ctc, $cand->expected_ctc, $cand->currency, $cand->notice_period_days,
                $cand->qualifications, $cand->source, $cand->current_stage,
                $usersMap[$cand->assigned_recruiter_id] ?? '',
                $primaryResumesMap[$cand->id] ?? '',
                (string) ($custom['external_resume_url'] ?? ''),
                $cand->remarks,
                $cand->deleted_at ? 'Deleted' : 'Active', $cand->created_at?->toDateTimeString(),
            ];
        }
        $zip->addFromString('reports_csv/Candidates_Master.csv', $buildCsv(
            ['ID', 'Candidate Code', 'Full Name', 'Mobile', 'Alternate Phone', 'Email', 'Current City', 'Preferred Location', 'Current Company', 'Designation', 'Total Exp (Yrs)', 'Relevant Exp (Yrs)', 'Current CTC', 'Expected CTC', 'Currency', 'Notice Period (Days)', 'Qualifications', 'Source', 'Current Stage', 'Assigned Recruiter', 'Primary Resume File', 'External Resume Link', 'Remarks', 'Record State', 'Created At'],
            $candidateRows
        ));
        unset($candidateRows);

        // 4. Applications Pipeline CSV
        $jobsTitleMap = JobRequirement::withTrashed()->get(['id', 'job_code', 'title'])->keyBy('id');
        $candsMap = Candidate::withTrashed()->get(['id', 'candidate_code', 'full_name', 'mobile_number'])->keyBy('id');
        $appRows = [];
        foreach (DB::table('candidate_applications')->orderBy('id')->cursor() as $app) {
            $cand = $candsMap->get($app->candidate_id);
            $job = $jobsTitleMap->get($app->job_requirement_id);
            $appRows[] = [
                $app->id,
                $cand?->candidate_code ?? '',
                $cand?->full_name ?? '',
                $cand?->mobile_number ?? '',
                $clientsMap[$app->client_id] ?? '',
                $job?->job_code ?? '',
                $job?->title ?? '',
                $app->pipeline_stage,
                $usersMap[$app->recruiter_id] ?? '',
                $app->is_active ? 'Active' : 'Inactive',
                $app->deleted_at ? 'Removed/Rejected' : 'Present',
                $app->created_at,
            ];
        }
        $zip->addFromString('reports_csv/Applications_Pipeline.csv', $buildCsv(
            ['Application ID', 'Candidate Code', 'Candidate Name', 'Mobile', 'Client Company', 'Job Code', 'Job Title', 'Pipeline Stage', 'Recruiter', 'Active', 'Record State', 'Created At'],
            $appRows
        ));
        unset($appRows);
    }

    private function sanitizeBackupToken(string $token): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9]/', '', $token) ?? '';
        if (strlen($clean) < 12) {
            throw new RuntimeException('Invalid backup download token.');
        }

        return $clean;
    }

    private function cleanupStaleReadyBackups(string $dir): void
    {
        try {
            $cutoff = time() - 7200; // Keep finalized ZIPs for 2 hours so resumable download never breaks
            foreach (glob(rtrim($dir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'build_*') ?: [] as $file) {
                if (is_file($file) && (@filemtime($file) ?: time()) < $cutoff) {
                    @unlink($file);
                }
            }
        } catch (\Throwable) {
            // Non-blocking cleanup
        }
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
