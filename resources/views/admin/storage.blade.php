@extends('layouts.app')
@section('title', 'Document storage')
@section('page_title', 'Document Storage & Auto-Overflow')
@section('page_subtitle', 'Monitor primary Hostinger 20 GB capacity and connect secondary S3 / Cloudflare R2 auto-overflow storage.')

@section('content')
@php
    $fmt = fn(int $b) => $b >= 1073741824 ? number_format($b / 1073741824, 2).' GB' : ($b >= 1048576 ? number_format($b / 1048576, 2).' MB' : number_format($b / 1024, 1).' KB');
@endphp

<!-- Emergency Local Computer Backup Card (Downloads Finite Hostinger-Safe ZIPs Directly to Admin's Computer) -->
<div class="mb-6 rounded-xl border border-emerald-200 bg-gradient-to-r from-emerald-50/80 via-white to-sky-50/60 p-5 text-xs shadow-2xs space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div class="max-w-2xl">
            <div class="flex items-center gap-2">
                <span class="inline-flex size-6 items-center justify-center rounded-full bg-emerald-600 text-xs font-bold text-white">💾</span>
                <h2 class="text-sm font-bold text-slate-900">Emergency Local Computer Backup</h2>
                <span class="rounded-full bg-emerald-100 px-2.5 py-0.5 text-[10px] font-bold text-emerald-800">Offline Safe Copy</span>
            </div>
            <p class="mt-1 text-slate-600">
                Download your <strong>complete ATS database (.sql + .json + encrypted snapshot — all 46 tables)</strong> in 1 second, plus download all stored resumes, JDs &amp; Excel sheets below in fast ~40 MB ZIP parts (zero timeout).
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2 shrink-0">
            <form method="POST" action="{{ route('admin.storage.download-local-backup') }}" data-allow-repeat="true" class="shrink-0">
                @csrf
                <input type="hidden" name="scope" value="database">
                <button type="submit"
                        class="inline-flex items-center gap-2 rounded-xl bg-emerald-600 px-5 py-2.5 text-xs font-bold text-white shadow-sm transition hover:bg-emerald-700">
                    <span>⬇ Download Complete Database (.sql + .json .zip)</span>
                </button>
            </form>
            @if(count($vaultBackupParts ?? []) <= 1)
                <form method="POST" action="{{ route('admin.storage.download-local-backup') }}" data-allow-repeat="true" class="shrink-0">
                    @csrf
                    <input type="hidden" name="scope" value="full">
                    <button type="submit"
                            class="inline-flex items-center gap-1.5 rounded-xl border border-emerald-300 bg-white px-4 py-2.5 text-xs font-bold text-emerald-800 shadow-2xs transition hover:bg-emerald-50">
                        <span>📦 Download Full Backup to My Computer (.zip)</span>
                    </button>
                </form>
            @endif
        </div>
    </div>

    @if(!empty($vaultBackupParts))
        <div class="rounded-lg border border-emerald-200/80 bg-white/90 p-3.5">
            <div class="flex flex-wrap items-center justify-between gap-2 mb-2.5">
                <div class="font-bold text-slate-800">
                    📁 Stored Resumes, JDs &amp; Documents ({{ count($vaultBackupParts) }} fast ZIP {{ \Illuminate\Support\Str::plural('part', count($vaultBackupParts)) }})
                </div>
                <span class="text-[11px] text-slate-500">Split into ~40 MB parts so Hostinger never times out</span>
            </div>
            <div class="flex flex-wrap gap-2">
                @foreach($vaultBackupParts as $vp)
                    <form method="POST" action="{{ route('admin.storage.download-local-backup') }}" data-allow-repeat="true">
                        @csrf
                        <input type="hidden" name="scope" value="vault_part">
                        <input type="hidden" name="part" value="{{ $vp['part'] }}">
                        <button type="submit"
                                class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-3 py-1.5 text-[11px] font-semibold text-slate-800 transition hover:border-emerald-400 hover:bg-emerald-50 hover:text-emerald-900">
                            <span>⬇ Part {{ $vp['part'] }}/{{ count($vaultBackupParts) }}</span>
                            <span class="text-slate-500">({{ $vp['count'] }} files · {{ $vp['size_formatted'] }})</span>
                        </button>
                    </form>
                @endforeach
            </div>
        </div>
    @endif
</div>

<!-- Strict File Upload Filter & Quota Guardrails Panel -->
<div class="mb-6 rounded-xl border border-violet-200 bg-gradient-to-r from-violet-50/70 via-white to-emerald-50/50 p-5 text-xs shadow-2xs">
    <div class="flex flex-wrap items-center justify-between gap-3 mb-3">
        <div>
            <h2 class="text-sm font-bold text-slate-900">Strict File Size & Total Storage Guardrails</h2>
            <p class="text-slate-500 mt-0.5">
                Any file larger than <strong>{{ round($metrics['max_upload_kb'] / 1024, 1) }} MB</strong> (or outside allowed formats: PDF, DOC, DOCX, RTF, TXT, PNG, JPG, CSV, XLSX) is automatically blocked before upload.
            </p>
        </div>
        <span class="rounded-full bg-emerald-100 px-3 py-1 text-[11px] font-bold text-emerald-800">
            Active Filter: Max {{ round($metrics['max_upload_kb'] / 1024, 1) }} MB / File
        </span>
    </div>

    <form method="POST" action="{{ route('admin.storage.limits') }}" class="grid grid-cols-1 gap-3 sm:grid-cols-4 items-end">
        @csrf
        <div>
            <label class="block font-semibold text-slate-700 mb-1">Max Single File Size (MB) *</label>
            <input type="number" step="0.5" min="0.5" max="50" name="max_file_upload_mb" value="{{ round($metrics['max_upload_kb'] / 1024, 1) }}" required class="field text-xs">
        </div>
        <div>
            <label class="block font-semibold text-slate-700 mb-1">Storage #1 Hostinger Cap (GB) *</label>
            <input type="number" step="0.5" min="1" max="500" name="primary_quota_gb" value="{{ round($metrics['quota_bytes'] / 1073741824, 2) }}" required class="field text-xs">
        </div>
        <div>
            <label class="block font-semibold text-slate-700 mb-1">Storage #2 Cloud Cap (GB · 0 = Unlimited) *</label>
            <input type="number" step="0.5" min="0" max="10000" name="overflow_quota_gb" value="{{ round(($metrics['overflow_quota_bytes'] ?? 0) / 1073741824, 2) }}" required class="field text-xs">
        </div>
        <div>
            <button type="submit" class="btn-primary w-full text-xs">Save Upload & Storage Limits</button>
        </div>
    </form>
</div>

<!-- Storage #1 & Storage #2 Tiered Overview -->
<div class="grid grid-cols-1 lg:grid-cols-12 gap-5 mb-6 text-xs">
    <!-- Storage #1: Hostinger Primary Disk -->
    <div class="lg:col-span-7 bg-white rounded-xl border border-slate-200 p-6 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <div class="flex items-center gap-2">
                    <h2 class="text-sm font-bold text-slate-900">Storage #1: Hostinger Primary Disk ({{ $metrics['utilisation_percent'] }}%)</h2>
                    <span class="px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 text-[11px] font-semibold">Primary</span>
                </div>
                <p class="text-slate-500 mt-0.5">Used: <strong>{{ $fmt($metrics['total_used_bytes']) }}</strong> of <strong>{{ $fmt($metrics['quota_bytes']) }}</strong> ({{ $metrics['local_files_count'] }} files) • Free: <strong class="text-emerald-600">{{ $fmt($metrics['remaining_bytes']) }}</strong></p>
            </div>
            <div class="flex items-center gap-1.5">
                <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase {{ $metrics['utilisation_percent'] >= 70 ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-600' }}">70% Warn</span>
                <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase {{ $metrics['utilisation_percent'] >= 85 ? 'bg-orange-100 text-orange-800' : 'bg-slate-100 text-slate-600' }}">85% High</span>
                <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase {{ $metrics['utilisation_percent'] >= 95 ? 'bg-rose-100 text-rose-800' : 'bg-slate-100 text-slate-600' }}">95% Critical</span>
            </div>
        </div>
        <div class="w-full h-3 bg-slate-100 rounded-full overflow-hidden">
            <div class="h-full {{ $metrics['utilisation_percent'] >= 85 ? 'bg-rose-600' : ($metrics['utilisation_percent'] >= 70 ? 'bg-amber-500' : 'bg-emerald-600') }}"
                 style="width: {{ max(1, min(100, $metrics['utilisation_percent'])) }}%"></div>
        </div>
        <p class="text-[11px] text-slate-500">All resumes and documents save to Storage #1 first until it reaches <strong>{{ $metrics['overflow_switch_percent'] }}%</strong>.</p>
    </div>

    <!-- Storage #2: Auto-Overflow Cloud Vault -->
    <div class="lg:col-span-5 bg-white rounded-xl border border-slate-200 p-6 space-y-3">
        <div class="flex items-start justify-between gap-2">
            <div>
                <h2 class="text-sm font-bold text-slate-900">Storage #2: Auto-Overflow Cloud Vault</h2>
                <p class="text-slate-500 mt-0.5">Cloudflare R2 (10 GB Free) / AWS S3 / Backblaze B2</p>
            </div>
            @if($metrics['overflow_active'])
                <span class="px-2.5 py-0.5 rounded-full bg-blue-100 text-blue-800 text-[11px] font-bold">Active (Overflowing)</span>
            @elseif($metrics['overflow_configured'])
                <span class="px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 text-[11px] font-semibold">Standby (Ready at {{ $metrics['overflow_switch_percent'] }}%)</span>
            @else
                <span class="px-2.5 py-0.5 rounded-full bg-slate-100 text-slate-600 text-[11px] font-semibold">Not Connected</span>
            @endif
        </div>

        <div class="grid grid-cols-2 gap-3 p-3 rounded-lg bg-slate-50 border border-slate-100 tabular-nums">
            <div>
                <span class="text-[10px] text-slate-400 uppercase block">Overflow Files</span>
                <strong class="text-sm text-slate-900">{{ $metrics['overflow_files_count'] }}</strong>
            </div>
            <div>
                <span class="text-[10px] text-slate-400 uppercase block">Overflow Stored</span>
                <strong class="text-sm text-blue-700">{{ $fmt($metrics['overflow_bytes']) }}</strong>
            </div>
        </div>

        <details class="pt-1" @if($errors->any()) open @endif>
            <summary class="text-xs font-semibold text-blue-700 hover:underline">
                {{ $metrics['overflow_configured'] ? 'Update Storage #2 Credentials & Switch %' : '+ Connect Storage #2 (Cloudflare R2 / S3)' }}
            </summary>
            <form method="POST" action="{{ route('admin.storage.overflow') }}" class="mt-3 space-y-2.5 pt-3 border-t border-slate-100">
                @csrf
                <div class="grid grid-cols-2 gap-2.5">
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Auto-Switch At (%) *</label>
                        <input type="number" step="1" min="10" max="99" name="overflow_switch_percent" value="{{ old('overflow_switch_percent', $metrics['overflow_switch_percent']) }}" required class="w-full px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white">
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Bucket Name *</label>
                        <input type="text" name="bucket" value="{{ old('bucket', $savedOverflowMeta['bucket'] ?? '') }}" placeholder="orbitouch-ats-vault" required class="w-full px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white">
                    </div>
                    <div class="col-span-2">
                        <label class="block font-semibold text-slate-700 mb-1">S3 / R2 Endpoint URL</label>
                        <input type="url" name="endpoint" value="{{ old('endpoint', $savedOverflowMeta['endpoint'] ?? '') }}" placeholder="https://<account_id>.r2.cloudflarestorage.com" class="w-full px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white">
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Region *</label>
                        <input type="text" name="region" value="{{ old('region', $savedOverflowMeta['region'] ?? 'auto') }}" required class="w-full px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white">
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Access Key ID *</label>
                        <input type="text" name="key" required placeholder="Access Key" class="w-full px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white">
                    </div>
                    <div class="col-span-2">
                        <label class="block font-semibold text-slate-700 mb-1">Secret Access Key *</label>
                        <input type="password" name="secret" required placeholder="Encrypted with AES-256" class="w-full px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white">
                    </div>
                </div>
                <div class="flex justify-end">
                    <button type="submit" class="px-3.5 py-1.5 rounded-lg bg-[#D3003B] text-white font-semibold">Save Storage #2</button>
                </div>
            </form>
        </details>
    </div>
</div>

<!-- Category Breakdown Cards -->
<div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 gap-3 mb-6 text-xs tabular-nums">
    <div class="p-3.5 rounded-xl bg-white border border-slate-200">
        <div class="text-[10px] text-slate-400 uppercase">Hostinger Used</div>
        <div class="text-sm font-bold mt-1">{{ $fmt($metrics['total_used_bytes']) }}</div>
    </div>
    <div class="p-3.5 rounded-xl bg-white border border-slate-200">
        <div class="text-[10px] text-slate-400 uppercase">Resume Vault</div>
        <div class="text-sm font-bold text-[#1E40AF] mt-1">{{ $fmt($metrics['resume_bytes']) }}</div>
    </div>
    <div class="p-3.5 rounded-xl bg-white border border-slate-200">
        <div class="text-[10px] text-slate-400 uppercase">JD Storage</div>
        <div class="text-sm font-bold mt-1">{{ $fmt($metrics['jd_bytes']) }}</div>
    </div>
    <div class="p-3.5 rounded-xl bg-white border border-slate-200">
        <div class="text-[10px] text-slate-400 uppercase">Offer Letters</div>
        <div class="text-sm font-bold mt-1">{{ $fmt($metrics['offer_bytes']) }}</div>
    </div>
    <div class="p-3.5 rounded-xl bg-white border border-slate-200">
        <div class="text-[10px] text-slate-400 uppercase">Other Docs</div>
        <div class="text-sm font-bold mt-1">{{ $fmt($metrics['other_bytes'] + $metrics['agreement_bytes'] + $metrics['joining_bytes']) }}</div>
    </div>
    <div class="p-3.5 rounded-xl bg-white border border-slate-200">
        <div class="text-[10px] text-slate-400 uppercase">Database Usage</div>
        <div class="text-sm font-bold mt-1">{{ $fmt($metrics['database_bytes']) }}</div>
    </div>
    <div class="p-3.5 rounded-xl bg-white border border-slate-200">
        <div class="text-[10px] text-slate-400 uppercase">Total Files</div>
        <div class="text-sm font-bold mt-1">{{ $metrics['total_files_count'] }}</div>
    </div>
    <div class="p-3.5 rounded-xl bg-white border border-slate-200">
        <div class="text-[10px] text-slate-400 uppercase">30-Day Growth</div>
        <div class="text-sm font-bold text-emerald-600 mt-1">+{{ $fmt($metrics['monthly_growth_bytes']) }}</div>
    </div>
</div>

<!-- Imported External Resumes -> Local Storage Vault Sync Panel -->
@if(($pendingExternalResumesCount ?? 0) > 0)
    <div x-data="{
            initialTotal: {{ (int) $pendingExternalResumesCount }},
            remaining: {{ (int) $pendingExternalResumesCount }},
            synced: 0,
            failed: 0,
            running: false,
            stopped: false,
            statusText: '',
            syncUrl: @js(route('candidates.import-sync-resumes')),
            csrf: @js(csrf_token()),
            progressPct() {
                if (this.initialTotal <= 0) return 100;
                return Math.min(100, Math.round(((this.initialTotal - this.remaining) / this.initialTotal) * 100));
            },
            async startSync() {
                if (this.running) return;
                this.running = true;
                this.stopped = false;
                this.statusText = 'Downloading imported resumes into Private File Storage Vault (batch of 8)...';
                while (this.remaining > 0 && !this.stopped) {
                    try {
                        const res = await fetch(this.syncUrl, {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': this.csrf,
                                'X-Requested-With': 'XMLHttpRequest'
                            },
                            body: JSON.stringify({ batch_size: 8 })
                        });
                        if (!res.ok) {
                            this.statusText = 'Paused due to network/server response (' + res.status + '). Click Resume to continue.';
                            break;
                        }
                        const data = await res.json();
                        this.synced += Number(data.synced || 0);
                        this.failed += Number(data.failed || 0);
                        this.remaining = Number(data.remaining || 0);
                        this.statusText = 'Saved ' + this.synced + ' resume PDF(s) to Hostinger Storage Vault (' + this.remaining + ' left' + (this.failed > 0 ? ', ' + this.failed + ' unreachable' : '') + ')...';
                        if (Number(data.synced || 0) === 0 && Number(data.failed || 0) === 0) break;
                    } catch (e) {
                        this.statusText = 'Connection interrupted. Click Resume to continue from where it stopped.';
                        break;
                    }
                }
                this.running = false;
                if (this.remaining === 0) {
                    this.statusText = '✓ Complete! ' + this.synced + ' imported resume(s) saved into Private File Storage Vault. Reloading...';
                    setTimeout(() => window.location.reload(), 1000);
                }
            },
            stopSync() {
                this.stopped = true;
                this.statusText = 'Paused at ' + this.synced + ' saved (' + this.remaining + ' remaining).';
            }
        }"
        class="mb-6 rounded-xl border border-indigo-200 bg-indigo-50/70 p-4 text-xs shadow-2xs">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <div class="font-bold text-indigo-950">
                    📥 <span x-text="remaining"></span> Bulk-Imported Resume Link(s) Ready to Save into Storage Vault
                </div>
                <p class="mt-0.5 text-[11px] text-indigo-800">
                    Large Excel imports link external resume URLs first so import finishes in 1–2 seconds without timeout. Click below to download all PDFs into your Hostinger Private Storage Vault (SHA-256 deduplicated).
                </p>
            </div>
            <div class="flex items-center gap-2">
                <button type="button" x-show="!running && remaining > 0" @click="startSync()"
                        class="rounded-lg bg-indigo-600 px-4 py-2 text-xs font-bold text-white shadow-xs transition hover:bg-indigo-700">
                    <span x-text="synced > 0 ? '▶ Resume Sync (' + remaining + ' left)' : '⬇ Download All to Storage Vault'"></span>
                </button>
                <button type="button" x-show="running" x-cloak @click="stopSync()"
                        class="rounded-lg border border-rose-300 bg-white px-3.5 py-2 text-xs font-bold text-rose-700 hover:bg-rose-50">
                    ⏸ Pause
                </button>
            </div>
        </div>
        <div x-show="running || synced > 0 || failed > 0 || statusText" x-cloak class="mt-3 space-y-1.5">
            <div class="h-2.5 w-full overflow-hidden rounded-full bg-indigo-100">
                <div class="h-full bg-indigo-600 transition-all duration-300" :style="'width:' + progressPct() + '%'"></div>
            </div>
            <div class="flex items-center justify-between text-[11px] font-semibold text-indigo-900">
                <span x-text="statusText"></span>
                <span x-text="progressPct() + '%'"></span>
            </div>
        </div>
    </div>
@endif

<!-- Bulk Imported Candidate Sheets & Batches Ledger -->
@if(isset($recentImportLogs) && $recentImportLogs->isNotEmpty())
    <div class="mb-6 rounded-xl border border-slate-200 bg-white overflow-hidden text-xs shadow-2xs">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-4 py-3">
            <div>
                <h3 class="text-sm font-bold text-slate-900">Bulk Imported Candidate Sheets ({{ $recentImportLogs->count() }})</h3>
                <p class="text-[11px] text-slate-500">All Excel / CSV / PDF candidate imports processed in ATS, with quick 1-click Undo.</p>
            </div>
            <a href="{{ route('candidates.index') }}" class="text-xs font-semibold text-violet-700 hover:underline">Manage in Candidates →</a>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-50 text-[10px] uppercase text-slate-500">
                    <tr>
                        <th class="px-4 py-2.5">Imported File</th>
                        <th class="px-4 py-2.5">Company &amp; Stage</th>
                        <th class="px-4 py-2.5">Records Imported</th>
                        <th class="px-4 py-2.5">Uploaded By</th>
                        <th class="px-4 py-2.5">Status</th>
                        <th class="px-4 py-2.5 text-right">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 tabular-nums">
                    @foreach($recentImportLogs as $imp)
                        @php
                            $meta = is_array($imp->rollback_metadata) ? $imp->rollback_metadata : [];
                            $candCnt = count((array) ($meta['created_candidate_ids'] ?? []));
                            $appCnt = count((array) ($meta['created_application_ids'] ?? []));
                            $jobCnt = count((array) ($meta['created_job_ids'] ?? []));
                        @endphp
                        <tr class="hover:bg-slate-50">
                            <td class="px-4 py-2.5 font-semibold text-slate-900">
                                <div>{{ $imp->file_name }}</div>
                                <div class="text-[10px] font-normal text-slate-400">{{ $imp->created_at?->timezone('Asia/Kolkata')->format('d M Y, g:i A') }} IST</div>
                            </td>
                            <td class="px-4 py-2.5">
                                @if(!empty($meta['client_name']))
                                    <span class="rounded bg-violet-100 px-2 py-0.5 text-[10px] font-bold text-violet-800">{{ $meta['client_name'] }}</span>
                                @else
                                    <span class="text-slate-400">—</span>
                                @endif
                                @if(!empty($meta['target_stage_label']))
                                    <div class="mt-0.5 text-[10px] font-semibold text-emerald-700">{{ $meta['target_stage_label'] }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-2.5 text-slate-700">
                                <strong>{{ $imp->processed_rows }}</strong> rows
                                @if($candCnt > 0 || $appCnt > 0)
                                    <div class="text-[10px] text-slate-500">{{ $candCnt }} candidates · {{ $appCnt }} apps{{ $jobCnt > 0 ? ' · '.$jobCnt.' new jobs' : '' }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-2.5 text-slate-600">{{ $imp->user?->name ?? 'Admin' }}</td>
                            <td class="px-4 py-2.5">
                                @if($imp->status === 'reverted' || $imp->reverted_at)
                                    <span class="rounded-full bg-slate-200 px-2 py-0.5 text-[10px] font-bold text-slate-600">Undone</span>
                                @else
                                    <span class="rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-800">{{ ucwords(str_replace('_', ' ', (string) $imp->status)) }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-2.5 text-right">
                                @if($imp->canUndo())
                                    <form method="POST" action="{{ route('candidates.import-undo', $imp) }}" onsubmit="return confirm('Undo this entire import batch ({{ addslashes($imp->file_name) }})?');">
                                        @csrf
                                        <button type="submit" class="rounded bg-rose-600 px-2.5 py-1 text-[10px] font-bold text-white hover:bg-rose-700">↩ Undo</button>
                                    </form>
                                @else
                                    <span class="text-[10px] text-slate-400">—</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif

<!-- Private Files Ledger -->
<div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
    <div class="flex flex-wrap items-center justify-between gap-2 p-4 border-b border-slate-200">
        <h3 class="text-sm font-bold text-slate-900">Private File Storage Vault (SHA-256 Deduplicated across Storage #1 & #2)</h3>
        @if(($pendingExternalResumesCount ?? 0) > 0)
            <span class="rounded-full bg-indigo-100 px-2.5 py-0.5 text-[11px] font-bold text-indigo-800">
                + {{ $pendingExternalResumesCount }} imported resume link(s) pending download above
            </span>
        @endif
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-left text-xs">
            <thead class="bg-slate-50 text-slate-500 uppercase text-[10px]">
                <tr>
                    <th class="px-4 py-3">Category</th>
                    <th class="px-4 py-3">Original Filename</th>
                    <th class="px-4 py-3">Storage Tier</th>
                    <th class="px-4 py-3">MIME & Size</th>
                    <th class="px-4 py-3">SHA-256 Checksum</th>
                    <th class="px-4 py-3">Uploaded By</th>
                    <th class="px-4 py-3 text-right">Download</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 tabular-nums">
                @forelse($recentFiles as $file)
                    <tr class="hover:bg-slate-50">
                        <td class="px-4 py-3 uppercase font-bold text-[10px] text-[#D3003B]">{{ $file->category }}</td>
                        <td class="px-4 py-3 font-semibold">{{ $file->original_name }}</td>
                        <td class="px-4 py-3 whitespace-nowrap">
                            @if($file->disk === 'local')
                                <span class="px-2 py-0.5 rounded bg-slate-100 text-slate-700 text-[10px] font-semibold">Storage #1 · Hostinger</span>
                            @else
                                <span class="px-2 py-0.5 rounded bg-blue-50 text-blue-800 border border-blue-200 text-[10px] font-semibold">Storage #2 · Overflow</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap">{{ $file->mime_type }} • {{ $file->formattedSize() }}</td>
                        <td class="px-4 py-3 font-mono text-[11px] text-slate-500">{{ substr($file->sha256_checksum, 0, 20) }}...</td>
                        <td class="px-4 py-3">{{ $file->uploader?->name ?? 'System' }}</td>
                        <td class="px-4 py-3 text-right">
                            <a href="{{ route('documents.download', $file) }}" class="px-2.5 py-1 rounded bg-[#0B1528] text-white font-semibold text-[11px]">Download</a>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-4 py-8 text-center text-slate-400">No private documents uploaded yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="p-4 border-t border-slate-100">{{ $recentFiles->links() }}</div>
</div>
@endsection
