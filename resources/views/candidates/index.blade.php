@extends('layouts.app')
@section('title', 'Candidates')
@section('page_title', 'Candidates')
@section('page_subtitle', 'Find candidates, keep profiles up to date and add them to the right jobs.')

@section('content')
<div x-data="{
    showCreateModal: {{ request()->boolean('create') || session('duplicate_warning') || ($errors->any() && old('_form') !== 'candidate_import') ? 'true' : 'false' }},
    showImportModal: {{ request()->boolean('import') || ($errors->any() && old('_form') === 'candidate_import') ? 'true' : 'false' }}
}">
    <!-- Scope & Total Count Strip (Super Admin sees total organisation count; Recruiters see ONLY their own candidates) -->
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2 text-xs">
        @if(auth()->user()->isSuperAdmin())
            <div class="inline-flex items-center gap-2 rounded-lg border border-violet-200 bg-violet-50 px-3 py-1.5 font-semibold text-violet-900">
                <span>Total Candidates (All Recruiters):</span>
                <span class="rounded-full bg-violet-600 px-2 py-0.5 text-[11px] font-bold text-white tabular-nums">{{ number_format($totalOrganisationCandidates ?? $candidates->total()) }}</span>
                @if($candidates->total() !== ($totalOrganisationCandidates ?? $candidates->total()))
                    <span class="font-normal text-violet-700">· Showing {{ number_format($candidates->total()) }} matching filter</span>
                @endif
            </div>
        @else
            <div class="inline-flex items-center gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 font-semibold text-emerald-900">
                <span>My Talent Pool Candidates:</span>
                <span class="rounded-full bg-emerald-600 px-2 py-0.5 text-[11px] font-bold text-white tabular-nums">{{ number_format($candidates->total()) }}</span>
                <span class="font-normal text-emerald-700">(Only your own candidates are visible here)</span>
            </div>
        @endif
    </div>

    <!-- Filter & Action Toolbar -->
    <div class="mb-5 flex flex-wrap items-center justify-between gap-3 bg-white dark:bg-slate-900 p-4 rounded-xl border border-slate-200 dark:border-slate-800 text-xs">
        <form method="GET" action="{{ route('candidates.index') }}" class="flex flex-wrap items-center gap-2">
            <input type="text" name="search" value="{{ request('search') }}" placeholder="Search Name, ID, Phone, Email, Skill, Company..."
                   class="px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 bg-transparent w-64">
            <input type="text" name="location" value="{{ request('location') }}" placeholder="Location"
                   class="px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 bg-transparent w-32">
            @if(! auth()->user()->isRecruiter())
                <select name="recruiter_id" class="px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900">
                    <option value="">All Recruiters</option>
                    @foreach($recruiters as $rec)
                        <option value="{{ $rec->id }}" {{ request('recruiter_id') == $rec->id ? 'selected' : '' }}>{{ $rec->name }}</option>
                    @endforeach
                </select>
            @endif
            <input type="number" name="max_notice_days" value="{{ request('max_notice_days') }}" placeholder="Max Notice (Days)"
                   class="px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 bg-transparent w-36">
            <button type="submit" class="px-3.5 py-1.5 rounded-lg bg-[#0B1528] text-white font-semibold">Search</button>
            @if(request()->anyFilled(['search', 'location', 'recruiter_id', 'max_notice_days']))
                <a href="{{ route('candidates.index') }}" class="px-3 py-1.5 rounded-lg border border-slate-300 bg-white text-slate-600 font-semibold hover:bg-slate-50">Reset</a>
            @endif
        </form>

        <div class="flex items-center gap-2">
            @if(auth()->user()->aisensy_key_fingerprint)
                <a href="{{ route('whatsapp.scheduled.index') }}" class="btn-secondary">Scheduled WhatsApp</a>
            @endif
            @if(auth()->user()->hasRole(['super_admin', 'manager', 'team_leader']))
                <button type="button" @click="showImportModal = true" class="px-3 py-1.5 rounded-lg border border-violet-300 bg-violet-50 text-violet-800 font-semibold hover:bg-violet-600 hover:text-white transition">
                    ⬆ Import Excel / CSV
                </button>
            @endif
            @if(auth()->user()->hasRole(['super_admin', 'manager']))
                <a href="{{ route('candidates.export', request()->query()) }}" class="px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 font-semibold hover:bg-slate-100">
                    Export CSV
                </a>
            @endif
            <button type="button" @click="showCreateModal = true" class="px-4 py-2 rounded-lg bg-[#D3003B] text-white font-semibold">
                + Add candidate
            </button>
        </div>
    </div>

    @if(session('import_errors'))<details open class="panel mb-5 p-4 text-sm"><summary class="font-semibold">Import details</summary><ul class="mt-3 list-inside list-disc text-slate-600">@foreach(session('import_errors') as $error)<li>{{ $error }}</li>@endforeach</ul></details>@endif

    {{-- Recent Bulk Imports & 1-Click Undo Panel (Admin / Manager / TL) --}}
    @if(isset($recentImportLogs) && $recentImportLogs->isNotEmpty())
        @php
            $hasUndoable = $recentImportLogs->contains(fn ($l) => $l->canUndo());
            $autoExpandUndo = session()->has('last_import_log_id');
        @endphp
        <div x-data="{
                openUndoPanel: {{ $autoExpandUndo ? 'true' : 'false' }},
                lastImportLogId: {{ (int) session('last_import_log_id', 0) }},
                pendingResumes: {{ (int) ($pendingExternalResumesCount ?? 0) }},
                syncInitial: {{ (int) ($pendingExternalResumesCount ?? 0) }},
                syncRunning: false,
                syncStopped: false,
                syncDone: 0,
                syncFailed: 0,
                syncMsg: '',
                syncUrl: @js(route('candidates.import-sync-resumes')),
                csrf: @js(csrf_token()),
                init() {
                    if (this.lastImportLogId > 0 && this.pendingResumes > 0) {
                        this.startVaultSync(this.lastImportLogId);
                    }
                },
                async startVaultSync(importLogId = null) {
                    if (this.syncRunning) return;
                    this.syncRunning = true;
                    this.syncStopped = false;
                    this.syncMsg = 'Saving imported resumes into Private Storage Vault...';
                    while (this.pendingResumes > 0 && !this.syncStopped) {
                        try {
                            const res = await fetch(this.syncUrl, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf, 'X-Requested-With': 'XMLHttpRequest' },
                                body: JSON.stringify({ batch_size: 8, import_log_id: importLogId })
                            });
                            if (!res.ok) { this.syncMsg = 'Paused (' + res.status + '). Click to resume.'; break; }
                            const data = await res.json();
                            this.syncDone += Number(data.synced || 0);
                            this.syncFailed += Number(data.failed || 0);
                            this.pendingResumes = Number(data.remaining || 0);
                            this.syncMsg = 'Saved ' + this.syncDone + ' resume(s) into Storage Vault (' + this.pendingResumes + ' left' + (this.syncFailed > 0 ? ', ' + this.syncFailed + ' unreachable' : '') + ')';
                            if (Number(data.synced || 0) === 0 && Number(data.failed || 0) === 0) break;
                        } catch (e) {
                            this.syncMsg = 'Connection interrupted. Click to resume.';
                            break;
                        }
                    }
                    this.syncRunning = false;
                    if (this.pendingResumes === 0) {
                        this.syncMsg = '✓ All ' + this.syncDone + ' resume(s) saved into Private Storage Vault!';
                    }
                }
            }" class="mb-5 rounded-xl border {{ $hasUndoable ? 'border-amber-200 bg-amber-50/60' : 'border-slate-200 bg-white' }} p-3.5 text-xs shadow-2xs">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <span class="inline-flex size-6 items-center justify-center rounded-full {{ $hasUndoable ? 'bg-amber-600 text-white' : 'bg-slate-200 text-slate-600' }} text-[11px] font-bold">↩</span>
                    <div>
                        <span class="font-bold text-slate-900">Recent Bulk Imports &amp; Undo History</span>
                        <span class="ml-1 text-slate-600">({{ $recentImportLogs->count() }} recent batch{{ $recentImportLogs->count() === 1 ? '' : 'es' }})</span>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button"
                            x-show="pendingResumes > 0 && !syncRunning"
                            x-cloak
                            @click="startVaultSync()"
                            class="rounded-lg bg-indigo-600 px-3 py-1 text-[11px] font-bold text-white shadow-2xs hover:bg-indigo-700">
                        ⬇ Save <span x-text="pendingResumes"></span> Resumes to Storage Vault
                    </button>
                    <button type="button"
                            x-show="syncRunning"
                            x-cloak
                            @click="syncStopped = true"
                            class="rounded-lg border border-rose-300 bg-white px-3 py-1 text-[11px] font-bold text-rose-700">
                        ⏸ Pause Sync
                    </button>
                    <button type="button" @click="openUndoPanel = !openUndoPanel" class="rounded-lg border border-slate-300 bg-white px-3 py-1 text-[11px] font-bold text-slate-700 hover:bg-slate-100">
                        <span x-text="openUndoPanel ? 'Hide History ▲' : 'Show / Undo Imports ▼'"></span>
                    </button>
                    @if(auth()->user()->isSuperAdmin())
                        <a href="{{ route('admin.audit-logs') }}#bulk-import-history" class="rounded-lg border border-violet-200 bg-violet-50 px-2.5 py-1 text-[11px] font-bold text-violet-700 hover:bg-violet-100">
                            Full Activity History →
                        </a>
                    @endif
                </div>
            </div>
            <div x-show="syncMsg" x-cloak class="mt-2 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-[11px] font-semibold text-indigo-900" x-text="syncMsg"></div>
            <div x-show="openUndoPanel" x-cloak class="mt-3 max-h-80 space-y-2 overflow-y-auto border-t border-amber-200/70 pt-3 pr-1">
                @foreach($recentImportLogs as $impLog)
                    @php
                        $meta = is_array($impLog->rollback_metadata) ? $impLog->rollback_metadata : [];
                        $candCnt = count((array) ($meta['created_candidate_ids'] ?? []));
                        $appCnt = count((array) ($meta['created_application_ids'] ?? []));
                        $jobCnt = count((array) ($meta['created_job_ids'] ?? []));
                        $jobsSum = (array) ($meta['jobs_summary'] ?? []);
                    @endphp
                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border bg-white p-3 {{ (int) session('last_import_log_id') === (int) $impLog->id ? 'border-violet-400 ring-1 ring-violet-200' : 'border-slate-200' }}">
                        <div class="min-w-0 flex-1 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-bold text-slate-900">{{ $impLog->file_name }}</span>
                                @if(!empty($meta['client_name']))
                                    <span class="rounded bg-violet-100 px-2 py-0.5 text-[10px] font-bold text-violet-800">{{ $meta['client_name'] }}{{ !empty($meta['created_client_id']) ? ' (New Company)' : '' }}</span>
                                @endif
                                @if(!empty($meta['target_stage_label']))
                                    <span class="rounded bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-800">Stage: {{ $meta['target_stage_label'] }}</span>
                                @endif
                                @if($impLog->status === 'reverted' || $impLog->reverted_at)
                                    <span class="rounded-full bg-slate-200 px-2 py-0.5 text-[10px] font-bold text-slate-600">✓ Undone</span>
                                @endif
                            </div>
                            <div class="text-[11px] text-slate-500">
                                {{ $impLog->created_at?->timezone('Asia/Kolkata')->format('d M Y, g:i A') }} IST
                                · By {{ $impLog->user?->name ?? 'Admin' }}
                                · <strong>{{ $candCnt }}</strong> new candidates
                                @if($appCnt > 0) · <strong>{{ $appCnt }}</strong> job applications @endif
                                @if($jobCnt > 0) · <strong>{{ $jobCnt }}</strong> auto-created job openings @endif
                                @if($impLog->duplicate_rows > 0) · {{ $impLog->duplicate_rows }} skipped @endif
                            </div>
                            @if(!empty($jobsSum))
                                <div class="flex flex-wrap gap-1 pt-0.5">
                                    @foreach(array_slice($jobsSum, 0, 8) as $jsItem)
                                        <span class="rounded border border-slate-200 bg-slate-50 px-1.5 py-0.5 text-[10px] text-slate-600">
                                            {{ $jsItem['title'] ?? 'Job' }} ({{ $jsItem['count'] ?? 0 }}){{ !empty($jsItem['was_created']) ? ' · New' : '' }}
                                        </span>
                                    @endforeach
                                    @if(count($jobsSum) > 8)
                                        <span class="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold text-slate-500">+{{ count($jobsSum) - 8 }} more designations</span>
                                    @endif
                                </div>
                            @endif
                        </div>
                        <div class="shrink-0">
                            @if($impLog->canUndo())
                                <form method="POST" action="{{ route('candidates.import-undo', $impLog) }}"
                                      onsubmit="return confirm('Undo this entire import batch ({{ addslashes($impLog->file_name) }})? This will cleanly remove all {{ $appCnt }} job application(s), {{ $candCnt }} candidate profile(s), and {{ $jobCnt }} auto-created job opening(s) added by this batch.');">
                                    @csrf
                                    <button type="submit" class="rounded-lg bg-rose-600 px-3.5 py-2 text-[11px] font-bold text-white shadow-2xs transition hover:bg-rose-700">
                                        ↩ Undo This Import
                                    </button>
                                </form>
                            @elseif($impLog->reverted_at)
                                <span class="text-[10px] font-semibold text-slate-400">
                                    Undone {{ $impLog->reverted_at->timezone('Asia/Kolkata')->format('d M, g:i A') }}
                                </span>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    @endif
    <!-- Candidate Master Table -->
    <div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-50 dark:bg-slate-800/60 text-slate-500 uppercase text-[10px]">
                    <tr>
                        <th class="px-4 py-3">Candidate ID</th>
                        <th class="px-4 py-3">Name & Contact</th>
                        <th class="px-4 py-3">Current Role & Employer</th>
                        <th class="px-4 py-3">Skills</th>
                        <th class="px-4 py-3 text-right">Exp / Notice</th>
                        <th class="px-4 py-3 text-right">Current / Expected CTC</th>
                        <th class="px-4 py-3">Owner & Stage</th>
                        <th class="px-4 py-3 text-right">Quick Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800 tabular-nums">
                    @forelse($candidates as $cand)
                        <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                            <td class="px-4 py-3 font-mono font-bold text-[#D3003B]">
                                <a href="{{ route('candidates.show', $cand) }}">{{ $cand->candidate_code }}</a>
                            </td>
                            <td class="px-4 py-3">
                                <a href="{{ route('candidates.show', $cand) }}" class="font-bold text-slate-900 dark:text-white hover:text-[#D3003B]">{{ $cand->full_name }}</a>
                                <div class="text-[11px] text-slate-500">
                                    <a href="tel:{{ $cand->mobile_number }}" class="text-blue-600 hover:underline">{{ $cand->mobile_number }}</a>
                                    @if($cand->email) • {{ $cand->email }} @endif
                                </div>
                                <div class="text-[10px] text-slate-400">{{ $cand->current_location }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="font-medium">{{ $cand->current_designation ?? 'N/A' }}</div>
                                <div class="text-[11px] text-slate-500">{{ $cand->current_employer ?? 'N/A' }}</div>
                            </td>
                            <td class="px-4 py-3 max-w-xs">
                                @foreach($cand->skills->take(4) as $sk)
                                    <span class="inline-block px-1.5 py-0.5 mr-1 mb-1 rounded bg-slate-100 dark:bg-slate-800 text-[10px] font-medium">{{ $sk->skill_name }}</span>
                                @endforeach
                            </td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                <div class="font-semibold">{{ $cand->total_experience !== null ? $cand->total_experience.' Yrs' : '—' }}</div>
                                <div class="text-[11px] text-slate-500">{{ $cand->notice_period_days !== null ? $cand->notice_period_days.'d notice' : 'Notice N/A' }}</div>
                            </td>
                            <td class="px-4 py-3 text-right">
                                <div>{{ $cand->current_ctc ? number_format((float)$cand->current_ctc) : '-' }}</div>
                                <div class="text-[11px] text-emerald-600 font-semibold">→ {{ $cand->expected_ctc ? number_format((float)$cand->expected_ctc) : '-' }} {{ $cand->currency }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <span class="px-2 py-0.5 rounded bg-blue-50 dark:bg-blue-950 text-blue-700 dark:text-blue-300 text-[10px] font-semibold uppercase">{{ str_replace('_', ' ', $cand->current_stage) }}</span>
                                <div class="text-[10px] text-slate-400 mt-1">{{ $cand->assignedRecruiter?->name ?? 'Unassigned' }}</div>
                            </td>
                            <td class="px-4 py-3 text-right">
                                <div class="inline-flex items-center gap-2">
                                    <button type="button" @click="openCandidatePreview({{ $cand->id }})" class="text-[#1E40AF] font-semibold hover:underline">Preview</button>
                                    @php $extCvUrl = is_array($cand->custom_fields_data) ? ($cand->custom_fields_data['external_resume_url'] ?? null) : null; @endphp
                                    @if($cand->primaryResume)
                                        <a href="{{ route('documents.download', $cand->primaryResume->storage_record_id) }}" class="text-slate-600 hover:underline">CV</a>
                                    @elseif($extCvUrl)
                                        <a href="{{ $extCvUrl }}" target="_blank" rel="noopener noreferrer" class="text-violet-700 font-semibold hover:underline">CV ↗</a>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="px-4 py-8 text-center text-slate-400">No candidates found matching your criteria.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="p-4 border-t border-slate-100 dark:border-slate-800">
            {{ $candidates->links() }}
        </div>
    </div>

    <!-- Bulk Candidate Import Modal (CSV, Excel .xlsx, PDF Sheets + Auto Resume Linking) -->
    <div x-show="showImportModal" x-cloak role="dialog" aria-modal="true" aria-label="Import candidates" @keydown.escape.window="showImportModal = false" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/60 p-4">
        <div @click.away="showImportModal = false" class="max-h-[92vh] w-full max-w-xl overflow-y-auto bg-white dark:bg-slate-900 rounded-2xl shadow-2xl border border-slate-200 dark:border-slate-800 p-6 text-xs">
            <div class="flex items-center justify-between pb-3 border-b border-slate-200 dark:border-slate-800">
                <h3 class="text-sm font-bold text-slate-900 dark:text-white">Import candidates (CSV, Excel &amp; PDF)</h3>
                <button type="button" @click="showImportModal = false" class="text-slate-400">✕</button>
            </div>
            <p class="mt-3 text-slate-500">Upload a <strong>CSV, Excel (.xlsx), TXT, or PDF</strong> candidate record sheet (including IntelloHire exports). Candidate details are auto-filled, <strong>Resume links are downloaded &amp; attached automatically</strong>, and duplicate contacts are safely skipped.</p>
            <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
                <a href="{{ route('candidates.import-template') }}" class="text-[#1E40AF] font-semibold hover:underline">⬇ Download CSV template</a>
                <span class="rounded-full bg-emerald-50 px-2.5 py-0.5 text-[10px] font-semibold text-emerald-700 ring-1 ring-emerald-200">Auto-links Resume PDFs</span>
            </div>
            @if($errors->any() && old('_form') === 'candidate_import')
                <div class="mt-3 rounded-lg border border-rose-200 bg-rose-50 p-3 text-rose-800">
                    <div class="font-semibold">Unable to import candidates:</div>
                    <ul class="mt-1 list-inside list-disc">
                        @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                    </ul>
                </div>
            @endif
            <form method="POST" action="{{ route('candidates.import') }}" enctype="multipart/form-data"
                  x-data="{
                      importMode: @js(old('import_mode', 'client_designation')),
                      targetStage: @js(old('target_stage', 'submitted')),
                      selectedClientId: @js((string) old('client_id', '')),
                      newClientName: @js((string) old('new_client_name', '')),
                      existingClients: @js(($clients ?? collect())->map(fn ($c) => [
                          'id' => (string) $c->id,
                          'code' => $c->client_code,
                          'name' => $c->company_name,
                          'city' => $c->city ?? '',
                      ])->values()),
                      normalizeCompany(str) {
                          return (str || '').toLowerCase().replace(/[^a-z0-9\s]+/g, ' ').replace(/\s+/g, ' ').trim();
                      },
                      coreCompany(str) {
                          const suffixes = new Set(['private', 'pvt', 'limited', 'ltd', 'llp', 'llc', 'inc', 'incorporated', 'corp', 'corporation', 'company', 'co']);
                          return this.normalizeCompany(str).split(' ').filter(t => t && !suffixes.has(t)).join(' ');
                      },
                      similarClients() {
                          const raw = this.normalizeCompany(this.newClientName);
                          if (raw.length < 2) return [];
                          const core = this.coreCompany(this.newClientName);
                          const tokens = core ? core.split(' ') : raw.split(' ');
                          const scored = [];
                          for (const cl of this.existingClients) {
                              const cNorm = this.normalizeCompany(cl.name);
                              const cCore = this.coreCompany(cl.name);
                              if (!cNorm) continue;
                              let score = 0;
                              let reason = '';
                              if (cNorm === raw || (core.length >= 3 && cCore === core)) {
                                  score = 100;
                                  reason = 'Exact same company already exists';
                              } else if ((core.length >= 2 && cCore.includes(core)) || (cCore.length >= 3 && core.includes(cCore)) || cNorm.includes(raw)) {
                                  score = 80;
                                  reason = 'Very similar company name already exists';
                              } else {
                                  const cTokens = cCore ? cCore.split(' ') : cNorm.split(' ');
                                  const inter = tokens.filter(t => t.length >= 2 && cTokens.some(ct => ct === t || (t.length >= 3 && ct.startsWith(t))));
                                  const unionSize = new Set([...tokens, ...cTokens]).size;
                                  const ratio = unionSize > 0 ? inter.length / Math.min(tokens.length, cTokens.length) : 0;
                                  if (inter.length >= 1 && (ratio >= 0.5 || inter.length >= 2)) {
                                      score = Math.round(50 + ratio * 25);
                                      reason = 'Matching company found in ATS';
                                  }
                              }
                              if (score > 0) {
                                  scored.push({ ...cl, score, reason, isExact: score >= 100 });
                              }
                          }
                          return scored.sort((a, b) => b.score - a.score).slice(0, 5);
                      },
                      pickExistingClient(cl) {
                          this.selectedClientId = String(cl.id);
                          this.newClientName = '';
                      }
                  }"
                  class="mt-4 space-y-4">
                @csrf
                <input type="hidden" name="_form" value="candidate_import">
                <input type="hidden" name="import_mode" :value="importMode">

                <div>
                    <label class="block font-semibold mb-1">Select Candidate Sheet (Excel .xlsx / CSV / PDF) *</label>
                    <input type="file" name="import_file" accept=".csv,.txt,.xlsx,.pdf" required class="w-full rounded-lg border border-slate-300 bg-slate-50 p-2 text-xs">
                </div>

                <!-- Import Placement Mode Switcher -->
                <div class="grid grid-cols-2 gap-2">
                    <button type="button"
                            @click="importMode = 'client_designation'; targetStage = 'submitted'"
                            :class="importMode === 'client_designation' ? 'border-violet-600 bg-violet-50 text-violet-900 ring-1 ring-violet-300' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'"
                            class="rounded-xl border p-2.5 text-left transition">
                        <div class="font-bold">🏢 Map by Client &amp; Job Designation</div>
                        <div class="mt-0.5 text-[10px] opacity-80">Uses Excel's "Job Designation" column for multi-job sheets</div>
                    </button>
                    <button type="button"
                            @click="importMode = 'single_job'; targetStage = 'sourced'"
                            :class="importMode === 'single_job' ? 'border-violet-600 bg-violet-50 text-violet-900 ring-1 ring-violet-300' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'"
                            class="rounded-xl border p-2.5 text-left transition">
                        <div class="font-bold">📄 Single Job / Talent Pool</div>
                        <div class="mt-0.5 text-[10px] opacity-80">Attach all rows to 1 specific opening or Talent Pool only</div>
                    </button>
                </div>

                <!-- Mode A: Client (Existing OR Brand-New Company Name) + Auto-Map Job Designations -->
                <div x-show="importMode === 'client_designation'" class="space-y-3 rounded-xl border border-violet-200 bg-violet-50/40 p-3.5">
                    <div>
                        <label class="block font-semibold mb-1 text-slate-800">Select Existing Client Company</label>
                        <select name="client_id" x-model="selectedClientId" @change="if (selectedClientId) newClientName = ''" :required="importMode === 'client_designation' && !newClientName.trim()" class="field text-xs">
                            <option value="">-- Choose Existing Client --</option>
                            @foreach($clients ?? [] as $cl)
                                <option value="{{ $cl->id }}" @selected(old('client_id') == $cl->id)>{{ $cl->company_name }} ({{ $cl->client_code }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="relative flex items-center py-0.5">
                        <div class="grow border-t border-violet-200"></div>
                        <span class="mx-2.5 shrink-0 text-[10px] font-bold uppercase text-violet-500">OR Type New Company Name</span>
                        <div class="grow border-t border-violet-200"></div>
                    </div>
                    <div>
                        <label class="block font-semibold mb-1 text-slate-800">Company Not in ATS Yet? Just Type Company Name</label>
                        <input type="text"
                               name="new_client_name"
                               x-model="newClientName"
                               @input="if (newClientName.trim()) selectedClientId = ''"
                               :required="importMode === 'client_designation' && !selectedClientId"
                               :class="similarClients().some(c => c.isExact) ? 'border-rose-400 bg-rose-50/50 ring-1 ring-rose-300' : (similarClients().length > 0 ? 'border-amber-400 bg-amber-50/40' : 'bg-white')"
                               placeholder="e.g. RMES India Private Limited (auto-creates company + all job openings + candidates + resumes)"
                               class="field text-xs">

                        <!-- Instant Similar / Duplicate Company Alert -->
                        <div x-show="similarClients().length > 0" x-cloak class="mt-2 rounded-lg border p-2.5 text-[11px]"
                             :class="similarClients().some(c => c.isExact) ? 'border-rose-300 bg-rose-50 text-rose-900' : 'border-amber-300 bg-amber-50 text-amber-900'">
                            <div class="font-bold"
                                 x-text="similarClients().some(c => c.isExact) ? '🚫 Ye Company Pehle Se ATS Me Bani Hui Hai! Duplicate Mat Banao' : '⚠️ Milti-Julti Company Pehle Se ATS Me Maujood Hai — Check Kar Lo:'"></div>
                            <div class="mt-1.5 space-y-1.5">
                                <template x-for="sc in similarClients()" :key="sc.id">
                                    <div class="flex items-center justify-between gap-2 rounded-md border bg-white px-2.5 py-1.5"
                                         :class="sc.isExact ? 'border-rose-200' : 'border-amber-200'">
                                        <div class="min-w-0">
                                            <div class="truncate font-bold text-slate-900">
                                                <span x-text="sc.name"></span>
                                                <span class="ml-1 font-mono text-[10px] font-semibold text-violet-700" x-text="'(' + sc.code + ')'"></span>
                                            </div>
                                            <div class="truncate text-[10px]" :class="sc.isExact ? 'text-rose-700' : 'text-amber-700'"
                                                 x-text="sc.reason + (sc.city ? ' · ' + sc.city : '')"></div>
                                        </div>
                                        <button type="button"
                                                @click="pickExistingClient(sc)"
                                                class="shrink-0 rounded-md bg-violet-600 px-2.5 py-1 text-[10px] font-bold text-white hover:bg-violet-700">
                                            Use This Company →
                                        </button>
                                    </div>
                                </template>
                            </div>
                        </div>

                        <p class="mt-1 text-[10px] text-slate-500">Agar ye company ATS me nahi hai to apne aap create ho jayegi; agar pehle se exist karti hai to upar dikh jayegi taaki duplicate company na bane. <strong>Undo</strong> karne par new company bhi hat jayegi.</p>
                    </div>
                    <label class="flex cursor-pointer items-start gap-2 rounded-lg border border-violet-200 bg-white px-3 py-2 text-[11px] font-semibold text-slate-700">
                        <input type="checkbox" name="auto_create_missing_jobs" value="1" checked class="mt-0.5 size-4 rounded border-slate-300 text-violet-600">
                        <span>Auto-create missing Job Openings under this company if a Job Designation isn't created yet <span class="font-normal text-slate-500">(also fully removed on Undo)</span></span>
                    </label>
                </div>

                <!-- Mode B: Single Job or Talent Pool -->
                <div x-show="importMode === 'single_job'" x-cloak>
                    <label class="block font-semibold mb-1">Attach Imported Candidates to a Job <span class="font-normal text-slate-400">(optional)</span></label>
                    <select name="job_requirement_id" class="field text-xs">
                        <option value="">Talent Pool only (no job linked)</option>
                        @foreach($activeJobs as $job)
                            <option value="{{ $job->id }}" @selected(old('job_requirement_id') == $job->id)>{{ $job->title }} · {{ $job->client?->company_name }} ({{ $job->job_code }})</option>
                        @endforeach
                    </select>
                </div>

                <!-- Target Pipeline Stage Selector -->
                <div>
                    <label class="block font-semibold mb-1">Place Imported Profiles Into Stage *</label>
                    <select name="target_stage" x-model="targetStage" class="field text-xs font-semibold">
                        @foreach(\App\Services\ExportImportService::importStageOptions() as $stKey => $stLabel)
                            <option value="{{ $stKey }}">{{ $stLabel }}</option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-[10px] text-slate-500">Every import batch gets a <strong>1-Click Undo</strong> button right on this page so you can cleanly roll back all imported candidates, applications, and auto-created jobs anytime.</p>
                </div>

                <div class="flex justify-end gap-2">
                    <button type="button" @click="showImportModal = false" class="px-3.5 py-2 rounded-lg border border-slate-300">Cancel</button>
                    <button type="submit" class="px-4 py-2 rounded-lg bg-[#D3003B] text-white font-semibold hover:bg-rose-700">Import Candidates</button>
                </div>
            </form>
        </div>
    </div>


    <div x-show="showCreateModal" x-cloak role="dialog" aria-modal="true" aria-labelledby="add-candidate-title" @click.self="showCreateModal = false" @keydown.escape.window="showCreateModal = false" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/35 p-4 pt-[4vh]">
        <section class="w-full max-w-3xl max-h-[92dvh] overflow-y-auto rounded-2xl border border-slate-200 bg-white shadow-2xl">
            <div class="sticky top-0 z-10 flex items-center justify-between border-b border-slate-200 bg-white px-6 py-4"><div><h2 id="add-candidate-title" class="text-lg font-bold text-slate-900">Add Candidate (Auto-Fill from Resume)</h2><p class="mt-0.5 text-xs text-slate-500">Drop or upload any resume to automatically fetch Name, Phone, Email, Current City, Total Experience, Latest Role &amp; Academic Details.</p></div><button type="button" @click="showCreateModal = false" class="icon-button" aria-label="Close candidate form"><x-icon name="close" /></button></div>
            <form method="POST" action="{{ route('candidates.store') }}" enctype="multipart/form-data" x-data="resumeAutofill" data-resume-parse-url="{{ route('candidates.parse-resume') }}" @submit="if (parsingResume) $event.preventDefault()" class="space-y-5 p-6">
                @csrf
                <input type="hidden" name="_form" value="candidate_create">
                <input type="hidden" name="resume_autofilled" value="0">
                @if(session('duplicate_warning'))
                    <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">{{ session('duplicate_warning') }}</div>
                @endif
                @if($errors->any() && old('_form') !== 'candidate_import')
                    <div class="rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">
                        <p class="font-semibold">Please correct the highlighted details:</p>
                        <ul class="mt-1 list-inside list-disc">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                    </div>
                @endif

                {{-- Smart Resume Auto-Fetch Dropzone --}}
                <div @dragover.prevent="dragActive = true"
                     @dragleave.prevent="dragActive = false"
                     @drop.prevent="handleDrop($event)"
                     :class="dragActive ? 'border-emerald-500 bg-emerald-50/80 ring-2 ring-emerald-300/60' : 'border-violet-300 bg-gradient-to-r from-violet-50/70 via-white to-emerald-50/50 hover:border-emerald-400'"
                     class="rounded-xl border-2 border-dashed p-4 transition-all">
                    <label class="flex cursor-pointer flex-col items-center justify-center gap-2 text-center sm:flex-row sm:justify-between sm:text-left">
                        <div>
                            <span class="block text-xs font-bold text-slate-900">⚡ Drop or Upload Resume to Auto-Fetch All Details</span>
                            <span class="mt-0.5 block text-[11px] text-slate-500" x-show="!selectedFileName">PDF, DOCX, DOC, RTF, TXT · Instant extraction across all resume styles &amp; fonts</span>
                            <span class="mt-1 inline-flex items-center gap-1 rounded-full bg-emerald-100 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-800" x-show="selectedFileName" x-cloak x-text="'📄 ' + selectedFileName"></span>
                        </div>
                        <span class="inline-flex shrink-0 items-center gap-2 rounded-lg bg-slate-900 px-4 py-2 text-xs font-bold text-white shadow-xs transition hover:bg-emerald-700">
                            <span x-show="!parsingResume">Choose Resume</span>
                            <span x-show="parsingResume" x-cloak class="inline-flex items-center gap-1.5">
                                <span class="h-3 w-3 animate-spin rounded-full border-2 border-white/40 border-t-white"></span>
                                Scanning…
                            </span>
                        </span>
                        <input type="file" name="resume_file" accept=".pdf,.doc,.docx,.rtf,.txt" @change="parseResume($event)" class="hidden">
                    </label>
                    <div role="status" x-show="parseMessage" x-cloak class="mt-3 space-y-1.5 rounded-lg border border-emerald-200 bg-emerald-50/90 px-3 py-2 text-xs text-emerald-900">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-bold text-emerald-800" x-text="parseMessage"></span>
                            <button type="button" @click="refillAllFromLastParse()" class="rounded-md border border-emerald-300 bg-white px-2.5 py-0.5 text-[11px] font-bold text-emerald-800 hover:bg-emerald-600 hover:text-white">↻ Refill All</button>
                        </div>
                        <div class="flex flex-wrap gap-1.5" x-show="detectedBadges.length">
                            <template x-for="badge in detectedBadges" :key="badge">
                                <span class="rounded-full bg-white px-2.5 py-0.5 text-[11px] font-semibold text-emerald-700 ring-1 ring-emerald-200" x-text="'✓ ' + badge"></span>
                            </template>
                        </div>
                    </div>
                    <p role="status" x-show="parseNotice" x-cloak x-text="parseNotice" class="mt-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-800"></p>
                    <p role="alert" x-show="parseError" x-cloak x-text="parseError" class="mt-2 rounded-lg border border-rose-200 bg-rose-50 px-3 py-1.5 text-xs font-semibold text-rose-700"></p>
                </div>

                <div class="grid gap-4 sm:grid-cols-3">
                    <label class="text-sm font-medium">Full name *<input type="text" name="full_name" value="{{ old('full_name') }}" autocomplete="name" required class="field mt-1"></label>
                    <label class="text-sm font-medium">Mobile number *<input type="tel" name="mobile_number" value="{{ old('mobile_number') }}" autocomplete="tel" required class="field mt-1" placeholder="e.g. +91 98765 43210"></label>
                    <label class="text-sm font-medium">Email<input type="email" name="email" value="{{ old('email') }}" autocomplete="email" class="field mt-1"></label>
                    <div class="text-sm font-medium">
                        <label class="block">Current city</label>
                        <div class="mt-1">
                            <x-india-location-input name="current_location" :value="old('current_location', '')" placeholder="Type city or state (e.g. Delhi, Hyderabad)..." inputClass="field" />
                        </div>
                    </div>
                    <label class="text-sm font-medium">Total experience (yrs)<input type="number" name="total_experience" value="{{ old('total_experience') }}" min="0" max="60" step="0.1" placeholder="Sum of all companies" class="field mt-1"></label>
                    <label class="text-sm font-medium">Source<select name="source" class="field mt-1">@foreach((array) $sources as $source)<option value="{{ $source }}" @selected(old('source') === $source)>{{ $source }}</option>@endforeach</select></label>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="text-sm font-medium">Add to a job<select name="job_requirement_id" class="field mt-1"><option value="">Choose later</option>@foreach($activeJobs as $job)<option value="{{ $job->id }}" @selected(old('job_requirement_id') == $job->id)>{{ $job->title }} · {{ $job->client?->company_name }}</option>@endforeach</select></label>
                    <label class="text-sm font-medium">Candidate consent<select name="consent_status" class="field mt-1"><option value="pending" @selected(old('consent_status', 'pending') === 'pending')>Consent pending</option><option value="granted" @selected(old('consent_status') === 'granted')>Candidate has given consent</option></select></label>
                </div>

                {{-- Employment History --}}
                <div class="space-y-2.5 border-t border-slate-100 pt-4">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-bold text-slate-800">Employment History</h3>
                        <button type="button" @click="addExperience()" class="rounded-md border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-700 hover:bg-emerald-600 hover:text-white">+ Add experience</button>
                    </div>
                    <template x-for="(exp, eIdx) in experiences" :key="eIdx">
                        <div class="grid grid-cols-1 items-end gap-2.5 sm:grid-cols-12">
                            <div class="sm:col-span-4">
                                <label class="mb-1 block text-xs font-semibold text-slate-600">Company</label>
                                <input type="text" :name="'experiences[' + eIdx + '][company]'" x-model="exp.company" placeholder="Company name" class="field text-xs">
                            </div>
                            <div class="sm:col-span-3">
                                <label class="mb-1 block text-xs font-semibold text-slate-600">Title</label>
                                <input type="text" :name="'experiences[' + eIdx + '][title]'" x-model="exp.title" placeholder="Role / Designation" class="field text-xs">
                            </div>
                            <div class="sm:col-span-2">
                                <label class="mb-1 block text-xs font-semibold text-slate-600">From</label>
                                <input type="month" :name="'experiences[' + eIdx + '][from]'" x-model="exp.from" class="field text-xs">
                            </div>
                            <div class="sm:col-span-2">
                                <label class="mb-1 block text-xs font-semibold text-slate-600">Until</label>
                                <input type="month" :name="'experiences[' + eIdx + '][until]'" x-model="exp.until" class="field text-xs">
                            </div>
                            <div class="sm:col-span-1">
                                <button type="button" x-show="experiences.length > 1" @click="removeExperience(eIdx)" class="w-full rounded-lg bg-rose-600 px-2 py-2 text-xs font-bold text-white hover:bg-rose-700" title="Remove">✕</button>
                            </div>
                            <div class="sm:col-span-12">
                                <label class="mb-1 block text-xs font-semibold text-slate-600">Work location</label>
                                <input type="text" :name="'experiences[' + eIdx + '][location]'" x-model="exp.location" placeholder="City or work location" class="field text-xs">
                            </div>
                        </div>
                    </template>
                </div>

                {{-- Academic Details (Auto-fetched) --}}
                <div class="space-y-2.5 border-t border-slate-100 pt-4">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-bold text-slate-800">Academic Details</h3>
                        <button type="button" @click="addAcademic()" class="rounded-md border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-700 hover:bg-emerald-600 hover:text-white">+ Add education</button>
                    </div>
                    <template x-for="(acad, aIdx) in academics" :key="aIdx">
                        <div class="grid grid-cols-1 items-end gap-2.5 sm:grid-cols-12">
                            <div class="sm:col-span-4">
                                <label class="mb-1 block text-xs font-semibold text-slate-600">Education</label>
                                <input type="text" :name="'academics[' + aIdx + '][education]'" x-model="acad.education" placeholder="e.g. B.Tech / MBA / 12th" class="field text-xs">
                            </div>
                            <div class="sm:col-span-5">
                                <label class="mb-1 block text-xs font-semibold text-slate-600">College / School</label>
                                <input type="text" :name="'academics[' + aIdx + '][college]'" x-model="acad.college" placeholder="Institution name" class="field text-xs">
                            </div>
                            <div class="sm:col-span-2">
                                <label class="mb-1 block text-xs font-semibold text-slate-600">Passing year</label>
                                <input type="text" :name="'academics[' + aIdx + '][passing_year]'" x-model="acad.passing_year" placeholder="e.g. 2022" class="field text-xs">
                            </div>
                            <div class="sm:col-span-1">
                                <button type="button" x-show="academics.length > 1" @click="removeAcademic(aIdx)" class="w-full rounded-lg bg-rose-600 px-2 py-2 text-xs font-bold text-white hover:bg-rose-700" title="Remove">✕</button>
                            </div>
                        </div>
                    </template>
                </div>

                <details class="rounded-lg border border-slate-200" @if($errors->any()) open @endif><summary class="p-4 text-sm font-semibold text-slate-700">Salary, Skills &amp; other details <span class="font-normal text-slate-500">(auto-filled if present in resume)</span></summary><div class="grid gap-4 border-t border-slate-200 p-4 sm:grid-cols-2">
                    @foreach([
                        ['alternate_number', 'Alternate phone', 'tel'], ['preferred_location', 'Preferred location', 'text'], ['relevant_experience', 'Relevant experience (years)', 'number'], ['notice_period_days', 'Notice period (days)', 'number'], ['current_ctc', 'Current annual CTC (INR)', 'number'], ['expected_ctc', 'Expected annual CTC (INR)', 'number'],
                        ['linkedin_url', 'LinkedIn profile', 'url'], ['naukri_url', 'Naukri profile', 'url'], ['portfolio_url', 'Portfolio', 'url'],
                    ] as [$field, $label, $type])
                    <label class="text-sm font-medium">{{ $label }}<input type="{{ $type }}" name="{{ $field }}" value="{{ old($field) }}" @if($type === 'number') min="0" step="{{ str_contains($field, 'experience') || str_contains($field, 'ctc') ? 'any' : '1' }}" @endif class="field mt-1"></label>
                    @endforeach
                    <label class="text-sm font-medium sm:col-span-2">Skills<input type="text" name="skills_csv" value="{{ old('skills_csv') }}" placeholder="e.g. PHP, Laravel, SQL" class="field mt-1"><span class="mt-1 block text-xs font-normal text-slate-500">Separate skills with commas.</span></label>
                </div></details>
                @if(session('duplicate_warning') && auth()->user()->hasPermission('candidates.merge'))<label class="flex items-start gap-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900"><input type="checkbox" name="confirm_duplicate_override" value="1" class="mt-1">I reviewed the duplicate warning and this is a different person.</label>@endif
                @include('candidates.partials.whatsapp-schedule')
                <div class="flex justify-end gap-2 border-t border-slate-200 pt-5"><button type="button" @click="showCreateModal = false" class="btn-secondary">Cancel</button><button type="submit" :disabled="parsingResume" class="btn-primary">Save candidate</button></div>
            </form>
        </section>
    </div>
</div>
@endsection
