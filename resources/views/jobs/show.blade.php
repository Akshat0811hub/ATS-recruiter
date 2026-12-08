@extends('layouts.app')
@section('title', 'Applicant Tracker - ' . $job->title . ' @ ' . ($job->client?->company_name ?? '') . ' (' . $job->job_code . ')')
@section('hide_page_header', true)

@section('content')
@php
    $effUser = $effectiveUser ?? auth()->user();
    $canMoveStage = $effUser->canMovePipelineStages();
    $stageColumns = [
        ['key' => 'leads', 'label' => 'Candidate Leads', 'stages' => ['sourced', 'contacted', 'interested'], 'drop_stage' => 'sourced', 'next' => 'screened'],
        ['key' => 'internal', 'label' => 'Internal Screening', 'stages' => ['screened'], 'drop_stage' => 'screened', 'next' => 'submitted'],
        ['key' => 'screening', 'label' => 'Screening (Client)', 'stages' => ['submitted', 'client_shortlisted'], 'drop_stage' => 'submitted', 'next' => 'interview_scheduled'],
        ['key' => 'interview', 'label' => $job->interviewRoundDefinitions->first()?->round_name ?: 'Round - 1 (Interview)', 'stages' => ['interview_scheduled', 'interview_in_progress', 'selected'], 'drop_stage' => 'interview_scheduled', 'next' => 'offer_released'],
        ['key' => 'offered', 'label' => 'Offered', 'stages' => ['offer_released', 'offer_accepted', 'joining_pending'], 'drop_stage' => 'offer_released', 'next' => 'joined'],
        ['key' => 'joined', 'label' => 'Joined', 'stages' => ['joined'], 'drop_stage' => 'joined', 'next' => 'joined'],
    ];

    $buildCandidateEditPayload = function ($cand) {
        if (! $cand) {
            return null;
        }
        $custom = is_array($cand->custom_fields_data) ? $cand->custom_fields_data : [];
        $curLacs = $cand->current_ctc ? round(((float) $cand->current_ctc) / 100000, 2) : '';
        $expLacs = $cand->expected_ctc ? round(((float) $cand->expected_ctc) / 100000, 2) : '';
        $hike = $custom['hike_percent'] ?? (($curLacs > 0 && $expLacs > 0) ? round((($expLacs - $curLacs) / $curLacs) * 100) : '');
        $normalizeMonth = function ($raw) {
            $raw = trim((string) $raw);
            if ($raw === '' || preg_match('/^\d{4}-\d{2}$/', $raw)) {
                return $raw;
            }
            if (preg_match('/^(0?[1-9]|1[0-2])[\/\-](\d{4})$/', $raw, $m)) {
                return $m[2].'-'.str_pad($m[1], 2, '0', STR_PAD_LEFT);
            }
            if (preg_match('/^(\d{4})$/', $raw, $m)) {
                return $m[1].'-01';
            }

            return '';
        };
        $experiences = ! empty($custom['experiences'])
            ? array_map(fn ($e) => [
                'company' => $e['company'] ?? '',
                'title' => $e['title'] ?? '',
                'from' => $normalizeMonth($e['from'] ?? ''),
                'until' => $normalizeMonth($e['until'] ?? ''),
            ], $custom['experiences'])
            : [
                ['company' => $cand->current_employer ?? '', 'title' => $cand->current_designation ?? '', 'from' => '', 'until' => ''],
            ];
        $academics = ! empty($custom['academics']) ? $custom['academics'] : [
            ['education' => $cand->qualifications ?? '', 'college' => '', 'passing_year' => ''],
        ];

        return [
            'id' => $cand->id,
            'full_name' => $cand->full_name,
            'mobile_number' => $cand->mobile_number,
            'alternate_number' => $cand->alternate_number ?? '',
            'email' => $cand->email ?? '',
            'current_location' => $cand->current_location ?? '',
            'preferred_location' => $cand->preferred_location ?? '',
            'total_experience' => $cand->total_experience ?? '',
            'notice_period_days' => $cand->notice_period_days ?? '',
            'currency' => $cand->currency ?: 'INR',
            'pay_duration' => $custom['pay_duration'] ?? 'Yearly',
            'current_ctc_lakhs' => $curLacs,
            'expected_ctc_lakhs' => $expLacs,
            'hike_percent' => $hike,
            'skills_csv' => $cand->skills?->pluck('skill_name')->implode(', ') ?? '',
            'may_also_know' => $custom['may_also_know'] ?? '',
            'labels' => $custom['labels'] ?? '',
            'experiences' => $experiences,
            'academics' => $academics,
            'offer_in_hand' => $custom['offer_in_hand'] ?? '',
            'naukri_url' => $custom['naukri_url'] ?? '',
            'linkedin_url' => $custom['linkedin_url'] ?? '',
            'portfolio_url' => $custom['portfolio_url'] ?? '',
            'source' => $cand->source ?: 'By Recruiter',
            'last_working_date' => $cand->last_working_date?->format('Y-m-d') ?? '',
            'gender' => $custom['gender'] ?? '',
            'age' => $custom['age'] ?? '',
            'resume_url' => $cand->primaryResume ? route('documents.download', $cand->primaryResume->storage_record_id) : null,
            'resume_filename' => $cand->primaryResume?->original_filename,
            'new_resume_name' => '',
        ];
    };

    $appCards = $job->applications->map(function ($app) use ($buildCandidateEditPayload, $stageColumns) {
        $cand = $app->candidate;
        $col = collect($stageColumns)->first(fn ($c) => in_array($app->pipeline_stage, $c['stages'], true));

        return [
            'app_id' => $app->id,
            'lock_version' => (int) ($app->lock_version ?? 1),
            'stage' => $app->pipeline_stage,
            'stage_label' => $app->stageLabel(),
            'next_stage' => $col['next'] ?? 'screened',
            'column' => $col['key'] ?? 'other',
            'is_active' => ! in_array($app->pipeline_stage, array_keys(\App\Models\CandidateApplication::ALTERNATIVE_STATES), true),
            'recruiter_id' => (int) ($app->recruiter_id ?? 0),
            'recruiter_name' => $app->recruiter?->name ?? $cand?->assignedRecruiter?->name ?? 'Unassigned',
            'created_label' => $app->created_at?->format('jS M') ?? '',
            'created_full' => $app->created_at?->format('j M Y, g:i A') ?? '',
            'candidate_id' => $cand?->id,
            'candidate_code' => $cand?->candidate_code ?? '',
            'full_name' => $cand?->full_name ?? 'Candidate',
            'phone' => $cand?->mobile_number ?? '',
            'email' => $cand?->email ?? '',
            'source' => $cand?->source ?: 'By Recruiter',
            'location' => $cand?->current_location ?: '—',
            'designation' => $cand?->current_designation ?: '—',
            'employer' => $cand?->current_employer ?: '—',
            'experience' => $cand?->total_experience !== null ? $cand->total_experience . ' Yrs' : '—',
            'current_ctc' => $cand?->current_ctc ? '₹' . number_format(((float) $cand->current_ctc) / 100000, 2) . ' L' : '—',
            'expected_ctc' => $cand?->expected_ctc ? '₹' . number_format(((float) $cand->expected_ctc) / 100000, 2) . ' L' : '—',
            'notice' => $cand?->notice_period_days !== null ? $cand->notice_period_days . ' Days' : '—',
            'resume_url' => $cand?->primaryResume ? route('documents.download', $cand->primaryResume->storage_record_id) : null,
            'resume_preview_url' => $cand?->primaryResume ? route('documents.preview', $cand->primaryResume->storage_record_id) : null,
            'resume_filename' => $cand?->primaryResume?->original_filename,
            'profile_url' => $cand ? route('candidates.show', $cand) : '#',
            'edit_payload' => $buildCandidateEditPayload($cand),
        ];
    })->values();
@endphp

<div x-data="{
    apps: @js($appCards),
    selectedApp: null,
    showAddDrawer: false,
    showJobSpec: false,
    showDroppedPanel: false,
    onlyActive: true,
    filterRecruiter: '',
    editCandidate: null,
    resumeModal: null,
    deleteCandidateTarget: null,

    // Trello-style Drag & Drop state
    canMoveStage: @js($canMoveStage),
    draggingAppId: null,
    dragOverCol: null,
    toastMessage: '',
    toastType: 'success',

    init() {
        const firstActive = this.apps.find(a => a.is_active) || this.apps[0] || null;
        this.selectedApp = firstActive;
    },

    filteredByCol(colKey) {
        return this.apps.filter(a => {
            if (a.column !== colKey) return false;
            if (this.onlyActive && !a.is_active) return false;
            if (this.filterRecruiter && String(a.recruiter_id) !== String(this.filterRecruiter)) return false;
            return true;
        });
    },

    inactiveCards() {
        return this.apps.filter(a => {
            if (a.is_active) return false;
            if (this.filterRecruiter && String(a.recruiter_id) !== String(this.filterRecruiter)) return false;
            return true;
        });
    },

    showToast(msg, type = 'success') {
        this.toastMessage = msg;
        this.toastType = type;
        clearTimeout(this._toastTimer);
        this._toastTimer = setTimeout(() => { this.toastMessage = ''; }, 3200);
    },

    startDrag(card, event) {
        if (!this.canMoveStage) return;
        this.draggingAppId = card.app_id;
        if (event.dataTransfer) {
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', String(card.app_id));
        }
    },

    endDrag() {
        this.draggingAppId = null;
        this.dragOverCol = null;
    },

    async dropOnColumn(colKey, targetStage, nextStage, colLabel) {
        if (!this.canMoveStage) return;
        const appId = this.draggingAppId;
        this.dragOverCol = null;
        this.draggingAppId = null;
        if (!appId) return;

        const card = this.apps.find(a => a.app_id === appId);
        if (!card || card.column === colKey) return;

        const prev = {
            column: card.column,
            stage: card.stage,
            stage_label: card.stage_label,
            next_stage: card.next_stage,
            lock_version: card.lock_version,
        };

        // Optimistic instant move (Trello feel)
        card.column = colKey;
        card.stage = targetStage;
        card.stage_label = colLabel;
        card.next_stage = nextStage;

        try {
            const res = await fetch('{{ url('/applications') }}/' + card.app_id + '/transition', {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                },
                body: JSON.stringify({
                    target_stage: targetStage,
                    lock_version: prev.lock_version,
                }),
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.message || 'Could not move candidate.');
            }
            card.stage = data.new_stage || targetStage;
            card.stage_label = data.stage_label || colLabel;
            card.lock_version = data.lock_version ?? (prev.lock_version + 1);
            this.showToast('✓ Moved ' + card.full_name + ' to ' + colLabel, 'success');
        } catch (err) {
            // Revert cleanly on error
            card.column = prev.column;
            card.stage = prev.stage;
            card.stage_label = prev.stage_label;
            card.next_stage = prev.next_stage;
            card.lock_version = prev.lock_version;
            this.showToast(err.message || 'Stage update failed', 'error');
        }
    },

}" class="space-y-4">

    {{-- Top IntelloHire Applicant Tracker Header Bar --}}
    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-2xs">
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <a href="{{ route('jobs.index') }}" class="font-semibold text-violet-700 hover:underline">← Manage Job Openings</a>
                <span class="text-slate-300">|</span>
                <h1 class="truncate text-sm font-bold text-slate-900 sm:text-base">
                    Applicant Tracker - {{ $job->title }} @ {{ $job->client?->company_name }} ({{ $job->job_code }})
                </h1>
            </div>
            <div class="mt-1 flex flex-wrap items-center gap-3 text-[11px] text-slate-500">
                <button type="button" @click="onlyActive = !onlyActive" class="font-semibold text-sky-600 hover:underline" x-text="onlyActive ? '• Only active candidates' : '• Showing all candidates (incl. rejected/hold)'"></button>
                <span>• {{ $job->location }} ({{ strtoupper($job->work_mode) }})</span>
                <span>• Openings: <strong class="text-slate-800">{{ $job->openings_count }}</strong> · Joined: <strong class="text-emerald-700">{{ $job->joined_count }}</strong> · Open: <strong class="text-violet-700">{{ $job->remaining_count }}</strong></span>
                <select x-model="filterRecruiter" class="rounded border border-slate-200 bg-slate-50 px-2 py-0.5 text-[11px] font-medium text-sky-700">
                    <option value="">All Recruiters</option>
                    @foreach($job->assignments as $asgn)
                        @if($asgn->recruiter)
                            <option value="{{ $asgn->recruiter->id }}">{{ $asgn->recruiter->name }}</option>
                        @endif
                    @endforeach
                </select>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <button type="button" @click="showAddDrawer = true" class="inline-flex items-center gap-1.5 rounded-lg bg-violet-600 px-4 py-2 text-xs font-bold text-white shadow-sm transition hover:bg-violet-700">
                + Candidate
            </button>
            <button type="button"
                    x-show="inactiveCards().length > 0"
                    x-cloak
                    @click="showDroppedPanel = !showDroppedPanel"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs font-bold text-amber-800 transition hover:bg-amber-100"
                    title="View & restore accidentally dropped, rejected, or on-hold candidates">
                <span>↺ Dropped / Hold</span>
                <span class="rounded-full bg-amber-600 px-1.5 py-0.5 text-[10px] font-bold text-white tabular-nums" x-text="inactiveCards().length"></span>
            </button>
            <a href="{{ route('jobs.table', $job) }}" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 transition hover:bg-violet-50 hover:text-violet-800" title="Switch to Table View">
                ▦ Table View
            </a>
            <a href="{{ route('jobs.share', $job) }}" class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-2 text-xs font-semibold text-emerald-700 transition hover:bg-emerald-600 hover:text-white" title="Share Selected Candidates with Client via Email">
                ➤ Share with Client
            </a>
            <button type="button" @click="showJobSpec = !showJobSpec" class="btn-secondary text-xs">
                <span x-text="showJobSpec ? 'Hide Job Info' : 'Job Info'"></span>
            </button>
            @if($effUser->isSuperAdmin() || $effUser->hasPermission('jobs.update'))
                <a href="{{ route('jobs.edit', $job) }}" class="btn-secondary text-xs">Edit Job</a>
            @endif
        </div>
    </div>

    @if(session('duplicate_warning'))
        <div role="alert" class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-xs font-semibold text-amber-900 shadow-2xs">
            ⚠ {{ session('duplicate_warning') }}
        </div>
    @endif

    {{-- Restore Accidentally Dropped / Rejected / On Hold Candidates Panel --}}
    <div x-show="showDroppedPanel && inactiveCards().length > 0" x-cloak class="rounded-xl border border-amber-200 bg-amber-50/70 p-4 text-xs shadow-2xs">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="text-sm font-bold text-amber-950">Dropped, Rejected & On-Hold Candidates</h2>
                <p class="text-[11px] text-amber-800">Accidentally dropped a candidate? Choose a stage and click <strong>Restore</strong> to bring them back into the active Kanban pipeline.</p>
            </div>
            <button type="button" @click="showDroppedPanel = false" class="rounded-lg border border-amber-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-amber-900 hover:bg-amber-100">Close</button>
        </div>

        <div class="grid grid-cols-1 gap-2.5 md:grid-cols-2 xl:grid-cols-3">
            <template x-for="card in inactiveCards()" :key="'dropped-' + card.app_id">
                <div class="flex flex-col justify-between gap-2.5 rounded-lg border border-amber-200 bg-white p-3 shadow-2xs">
                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <span class="truncate font-bold text-slate-900" x-text="card.full_name"></span>
                            <span class="shrink-0 rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-800" x-text="card.stage_label"></span>
                        </div>
                        <div class="mt-1 text-[11px] text-slate-600" x-text="'📞 ' + card.phone + (card.email ? ' · ✉ ' + card.email : '')"></div>
                        <div class="mt-0.5 text-[10px] text-slate-400" x-text="'Recruiter: ' + card.recruiter_name"></div>
                    </div>

                    @if($canMoveStage)
                        <form method="POST" :action="'{{ url('/applications') }}/' + card.app_id + '/transition'" class="flex items-center gap-1.5 border-t border-slate-100 pt-2">
                            @csrf
                            <input type="hidden" name="lock_version" :value="card.lock_version">
                            <input type="hidden" name="reason" value="Restored to active pipeline">
                            <select name="target_stage" class="flex-1 rounded-md border border-slate-300 bg-slate-50 px-2 py-1 text-[11px] font-medium text-slate-800">
                                <option value="sourced">Candidate Leads</option>
                                <option value="screened">Internal Screening</option>
                                <option value="submitted">Screening (Client)</option>
                                <option value="interview_scheduled">Interview</option>
                            </select>
                            <button type="submit" class="shrink-0 rounded-md bg-emerald-600 px-3 py-1 text-[11px] font-bold text-white transition hover:bg-emerald-700">
                                ↺ Restore
                            </button>
                        </form>
                    @endif
                </div>
            </template>
        </div>
    </div>

    {{-- Structured, Clean Job Info Panel (Auto-Formatted Headings & Bullets) --}}
    @php
        $formattedJd = $job->formattedDescription();
        $reqSkillsList = is_array($job->required_skills) ? array_filter($job->required_skills) : [];
    @endphp
    <div x-show="showJobSpec" x-cloak class="overflow-hidden rounded-xl border border-slate-200 bg-white text-xs shadow-sm">
        {{-- Top Key Specs Grid --}}
        <div class="grid grid-cols-2 gap-3 border-b border-slate-100 bg-gradient-to-r from-violet-50/70 via-white to-indigo-50/50 p-4 sm:grid-cols-3 lg:grid-cols-6">
            <div class="rounded-lg border border-slate-200/80 bg-white px-3 py-2.5">
                <div class="text-[10px] font-bold uppercase tracking-wide text-slate-400">Client Company</div>
                <div class="mt-0.5 font-bold text-slate-900">{{ $job->client?->company_name ?: '—' }}</div>
            </div>
            <div class="rounded-lg border border-slate-200/80 bg-white px-3 py-2.5">
                <div class="text-[10px] font-bold uppercase tracking-wide text-slate-400">Location & Mode</div>
                <div class="mt-0.5 font-bold text-slate-900">{{ $job->location }} · {{ strtoupper($job->work_mode) }}</div>
            </div>
            <div class="rounded-lg border border-slate-200/80 bg-white px-3 py-2.5">
                <div class="text-[10px] font-bold uppercase tracking-wide text-slate-400">Experience</div>
                <div class="mt-0.5 font-bold text-slate-900">{{ $job->min_experience }}–{{ $job->max_experience ?? '+' }} Years</div>
            </div>
            <div class="rounded-lg border border-slate-200/80 bg-white px-3 py-2.5">
                <div class="text-[10px] font-bold uppercase tracking-wide text-slate-400">CTC Range</div>
                <div class="mt-0.5 font-bold text-emerald-700">
                    {{ $job->min_salary ? '₹' . number_format(((float)$job->min_salary)/100000, 2) . 'L' : '—' }} – {{ $job->max_salary ? '₹' . number_format(((float)$job->max_salary)/100000, 2) . 'L' : '—' }}
                </div>
            </div>
            <div class="rounded-lg border border-slate-200/80 bg-white px-3 py-2.5">
                <div class="text-[10px] font-bold uppercase tracking-wide text-slate-400">Notice Period</div>
                <div class="mt-0.5 font-bold text-slate-900">{{ $job->notice_period_preference ?: 'Any' }}</div>
            </div>
            <div class="rounded-lg border border-slate-200/80 bg-white px-3 py-2.5">
                <div class="text-[10px] font-bold uppercase tracking-wide text-slate-400">Assigned Team</div>
                <div class="mt-0.5 font-bold text-violet-700">{{ $job->assignments->where('status', 'active')->count() }} Recruiter(s)</div>
            </div>
        </div>

        {{-- Extra Chips: Working Days, Website, Education, Skills --}}
        @if(!empty($formattedJd['meta']) || $job->required_education || !empty($reqSkillsList))
            <div class="flex flex-wrap items-center gap-2 border-b border-slate-100 bg-slate-50/60 px-4 py-2.5">
                @foreach($formattedJd['meta'] as $mLabel => $mVal)
                    <span class="inline-flex items-center gap-1 rounded-full border border-slate-200 bg-white px-2.5 py-1 text-[11px]">
                        <span class="font-semibold text-slate-500">{{ $mLabel }}:</span>
                        <span class="font-bold text-slate-800">{{ $mVal }}</span>
                    </span>
                @endforeach
                @if($job->required_education)
                    <span class="inline-flex items-center gap-1 rounded-full border border-slate-200 bg-white px-2.5 py-1 text-[11px]">
                        <span class="font-semibold text-slate-500">Education:</span>
                        <span class="font-bold text-slate-800">{{ $job->required_education }}</span>
                    </span>
                @endif
                @foreach($reqSkillsList as $sk)
                    <span class="rounded-full bg-violet-100 px-2.5 py-0.5 text-[11px] font-semibold text-violet-800">{{ $sk }}</span>
                @endforeach
            </div>
        @endif

        {{-- Structured Job Description Sections (Headings + Clean Bullet Points) --}}
        @if(!empty($formattedJd['sections']))
            <div class="space-y-4 p-5">
                @foreach($formattedJd['sections'] as $sec)
                    <div class="space-y-1.5">
                        <h3 class="flex items-center gap-2 text-sm font-bold text-violet-900">
                            <span class="h-4 w-1 rounded-full bg-violet-600"></span>
                            <span>{{ $sec['heading'] }}</span>
                        </h3>
                        @if($sec['is_bullets'])
                            <ul class="ml-3 list-disc space-y-1.5 pl-3 leading-relaxed text-slate-700 marker:text-violet-500">
                                @foreach($sec['items'] as $bullet)
                                    <li>{{ $bullet }}</li>
                                @endforeach
                            </ul>
                        @else
                            <div class="space-y-1.5 pl-3 leading-relaxed text-slate-700">
                                @foreach($sec['items'] as $para)
                                    <p>{{ $para }}</p>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif

        {{-- Interview Rounds Footer Strip --}}
        @if($job->interviewRoundDefinitions->isNotEmpty())
            <div class="flex flex-wrap items-center gap-2 border-t border-slate-100 bg-slate-50/70 px-5 py-3">
                <span class="text-[11px] font-bold uppercase text-slate-500">Interview Process:</span>
                @foreach($job->interviewRoundDefinitions as $rd)
                    <span class="rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-0.5 text-[11px] font-semibold text-indigo-800">
                        {{ $rd->round_name }} ({{ ucfirst(str_replace('_', ' ', $rd->interview_mode)) }})
                    </span>
                @endforeach
            </div>
        @endif
    </div>

    {{-- Floating Drag & Drop Status Toast --}}
    <div x-show="toastMessage"
         x-cloak
         x-transition
         class="fixed bottom-5 right-5 z-50 rounded-xl px-4 py-2.5 text-xs font-bold text-white shadow-xl"
         :class="toastType === 'error' ? 'bg-rose-600' : 'bg-emerald-600'"
         x-text="toastMessage"></div>

    {{-- Main Layout: Full-Width Wide Trello-Style Drag & Drop Kanban Columns (Right Panel opens only when a candidate is clicked) --}}
    <div class="grid grid-cols-1 gap-4 xl:grid-cols-12">
        {{-- Kanban Columns --}}
        <div :class="selectedApp ? 'xl:col-span-8' : 'xl:col-span-12'" class="overflow-x-auto pb-2">
            <div class="flex min-w-full gap-4">
                @foreach($stageColumns as $col)
                    <div @dragover.prevent="dragOverCol = '{{ $col['key'] }}'"
                         @dragleave="if (dragOverCol === '{{ $col['key'] }}') dragOverCol = null"
                         @drop.prevent="dropOnColumn('{{ $col['key'] }}', '{{ $col['drop_stage'] }}', '{{ $col['next'] }}', @js($col['label']))"
                         class="flex min-w-[270px] flex-1 flex-col rounded-xl border bg-white/90 shadow-2xs transition"
                         :class="dragOverCol === '{{ $col['key'] }}' ? 'border-violet-500 bg-violet-50/60 ring-2 ring-violet-400' : 'border-slate-200/90'">
                        <div class="border-b border-slate-100 px-4 py-3 text-center">
                            <div class="truncate text-xs font-bold text-slate-800">{{ $col['label'] }}</div>
                            <span class="mt-1 inline-flex items-center gap-1 rounded-full bg-slate-100 px-2.5 py-0.5 text-[10px] font-bold text-slate-600"
                                  x-text="filteredByCol('{{ $col['key'] }}').length"></span>
                        </div>

                        <div class="min-h-[420px] space-y-3 p-3">
                            <template x-for="card in filteredByCol('{{ $col['key'] }}')" :key="card.app_id">
                                <div draggable="{{ $canMoveStage ? 'true' : 'false' }}"
                                     @dragstart="startDrag(card, $event)"
                                     @dragend="endDrag()"
                                     @click="selectedApp = card"
                                     class="w-full {{ $canMoveStage ? 'cursor-grab active:cursor-grabbing' : 'cursor-pointer' }} rounded-lg border-t-2 bg-white p-3.5 text-left text-xs shadow-xs transition hover:shadow-md"
                                     :class="[
                                        selectedApp && selectedApp.app_id === card.app_id
                                            ? 'border-t-emerald-500 border-x border-b border-violet-400 bg-violet-50/40 ring-1 ring-violet-300'
                                            : 'border-t-emerald-500 border-x border-b border-slate-200',
                                        draggingAppId === card.app_id ? 'opacity-50 ring-2 ring-violet-400' : ''
                                     ]">
                                    <div class="flex items-center justify-between gap-2">
                                        <div class="truncate font-bold text-slate-900" x-text="card.full_name"></div>
                                        @if($canMoveStage)
                                            <span class="shrink-0 text-[10px] text-slate-300" title="Drag to move stage">⋮⋮</span>
                                        @endif
                                    </div>
                                    <div class="mt-1 truncate text-[11px] text-slate-600" x-text="'📞 ' + card.phone"></div>
                                    <div class="mt-0.5 truncate text-[11px] text-slate-500" x-show="card.email" x-text="'✉ ' + card.email"></div>
                                    <div class="mt-2 flex items-center justify-between text-[10px] text-slate-400">
                                        <span x-text="'📅 ' + card.created_label"></span>
                                        <span class="truncate max-w-24 font-medium text-violet-700" x-text="card.recruiter_name.split(' ')[0]"></span>
                                    </div>
                                </div>
                            </template>

                            <div x-show="filteredByCol('{{ $col['key'] }}').length === 0"
                                 class="rounded-lg border border-dashed py-10 text-center text-[11px] transition"
                                 :class="dragOverCol === '{{ $col['key'] }}' ? 'border-violet-400 bg-violet-50 font-semibold text-violet-700' : 'border-transparent text-slate-300'"
                                 x-text="dragOverCol === '{{ $col['key'] }}' ? 'Drop candidate here' : 'No candidates'">
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        {{-- Right-Side Candidate Detail & Screening Feedback Panel (Shown ONLY when a candidate is selected) --}}
        <div x-show="selectedApp !== null" x-cloak class="xl:col-span-4">
            <template x-if="selectedApp">
                <div class="sticky top-18 rounded-xl border border-slate-200 bg-white p-5 text-xs shadow-sm space-y-4">
                    {{-- Candidate Header --}}
                    <div class="flex items-start justify-between gap-3">
                        <div class="flex items-center gap-3 min-w-0">
                            <div class="flex size-11 shrink-0 items-center justify-center rounded-full border-2 border-violet-200 bg-violet-50 text-sm font-bold text-violet-700"
                                 x-text="(selectedApp.full_name || 'C').charAt(0).toUpperCase()"></div>
                            <div class="min-w-0">
                                <div class="truncate text-sm font-bold uppercase text-slate-900" x-text="selectedApp.full_name"></div>
                                <div class="text-[11px] text-slate-500" x-text="'Sourced by: ' + selectedApp.recruiter_name"></div>
                                <div class="text-[11px] text-slate-500" x-text="'Sourced from: ' + selectedApp.source"></div>
                            </div>
                        </div>
                        <div class="flex shrink-0 items-center gap-1.5">
                            <a :href="'https://wa.me/91' + (selectedApp.phone || '').replace(/\D/g, '').slice(-10)" target="_blank"
                               class="flex size-7 items-center justify-center rounded-full bg-emerald-100 text-emerald-700 hover:bg-emerald-600 hover:text-white" title="WhatsApp">💬</a>
                            <a x-show="selectedApp.email" :href="'mailto:' + selectedApp.email"
                               class="flex size-7 items-center justify-center rounded-full bg-amber-100 text-amber-700 hover:bg-amber-600 hover:text-white" title="Email">✉</a>
                            <button type="button" @click="selectedApp = null" class="flex size-7 items-center justify-center rounded-full bg-slate-100 text-slate-500 hover:bg-slate-200 hover:text-slate-800" title="Close panel">✕</button>
                        </div>
                    </div>

                    {{-- Quick Action Links Strip (VIEW RESUME Inline / EDIT PROFILE / FULL PROFILE / DELETE) --}}
                    <div class="flex flex-wrap items-center justify-between gap-2 border-y border-slate-100 py-2.5 text-[11px] font-bold uppercase">
                        <div class="flex flex-wrap items-center gap-3">
                            <button type="button"
                                    x-show="selectedApp.resume_preview_url"
                                    @click="resumeModal = { title: selectedApp.full_name + ' — Resume', filename: selectedApp.resume_filename, preview_url: selectedApp.resume_preview_url, download_url: selectedApp.resume_url }"
                                    class="text-violet-700 hover:underline">
                                👁 VIEW RESUME
                            </button>
                            <span x-show="!selectedApp.resume_preview_url" class="text-slate-300">NO RESUME</span>
                            <button type="button"
                                    @click="editCandidate = JSON.parse(JSON.stringify(selectedApp.edit_payload))"
                                    class="text-emerald-600 hover:underline">
                                EDIT PROFILE
                            </button>
                            <a :href="selectedApp.profile_url" class="text-sky-600 hover:underline">FULL PROFILE</a>
                        </div>
                        <div class="flex items-center gap-2.5">
                            @if($canMoveStage)
                                <form method="POST" :action="'{{ url('/applications') }}/' + selectedApp.app_id + '/transition'">
                                    @csrf
                                    <input type="hidden" name="lock_version" :value="selectedApp.lock_version">
                                    <input type="hidden" name="target_stage" value="on_hold">
                                    <button type="submit" class="text-[10px] font-bold text-amber-600 hover:underline">ON HOLD</button>
                                </form>
                            @endif
                            <button type="button"
                                    @click="deleteCandidateTarget = { id: selectedApp.candidate_id, name: selectedApp.full_name, code: selectedApp.candidate_code }"
                                    class="text-[10px] font-bold text-rose-600 hover:underline">
                                DELETE
                            </button>
                        </div>
                    </div>

                    {{-- Screening Feedback 1-Click Buttons --}}
                    @if($canMoveStage)
                        <div class="space-y-2">
                            <div class="text-xs font-bold text-slate-800">Screening Feedback</div>
                            <div class="flex flex-wrap items-center gap-2">
                                <form method="POST" :action="'{{ url('/applications') }}/' + selectedApp.app_id + '/transition'">
                                    @csrf
                                    <input type="hidden" name="lock_version" :value="selectedApp.lock_version">
                                    <input type="hidden" name="target_stage" :value="selectedApp.next_stage">
                                    <button type="submit" class="rounded-md border border-emerald-400 bg-emerald-50 px-3.5 py-1.5 text-xs font-bold text-emerald-700 transition hover:bg-emerald-600 hover:text-white">
                                        Shortlisted
                                    </button>
                                </form>

                                <form method="POST" :action="'{{ url('/applications') }}/' + selectedApp.app_id + '/transition'">
                                    @csrf
                                    <input type="hidden" name="lock_version" :value="selectedApp.lock_version">
                                    <input type="hidden" name="target_stage" value="rejected">
                                    <button type="submit" class="rounded-md border border-rose-400 bg-rose-50 px-3.5 py-1.5 text-xs font-bold text-rose-700 transition hover:bg-rose-600 hover:text-white">
                                        Rejected
                                    </button>
                                </form>

                                <form method="POST" :action="'{{ url('/applications') }}/' + selectedApp.app_id + '/transition'">
                                    @csrf
                                    <input type="hidden" name="lock_version" :value="selectedApp.lock_version">
                                    <input type="hidden" name="target_stage" value="dropped_out">
                                    <button type="submit" class="rounded-md border border-amber-400 bg-amber-50 px-3.5 py-1.5 text-xs font-bold text-amber-700 transition hover:bg-amber-500 hover:text-white">
                                        Dropped
                                    </button>
                                </form>
                            </div>
                        </div>
                    @endif

                    {{-- Clean Profile Snapshot --}}
                    <div class="space-y-2 border-t border-slate-100 pt-3">
                        <div class="flex justify-between"><span class="text-slate-500">Current Stage</span><span class="font-bold text-violet-700" x-text="selectedApp.stage_label"></span></div>
                        <div class="flex justify-between"><span class="text-slate-500">Current Designation</span><span class="font-semibold text-slate-900" x-text="selectedApp.designation"></span></div>
                        <div class="flex justify-between"><span class="text-slate-500">Current Company</span><span class="font-semibold text-slate-900" x-text="selectedApp.employer"></span></div>
                        <div class="flex justify-between"><span class="text-slate-500">Current City</span><span class="font-semibold text-slate-900" x-text="selectedApp.location"></span></div>
                        <div class="flex justify-between"><span class="text-slate-500">Experience</span><span class="font-semibold text-slate-900" x-text="selectedApp.experience"></span></div>
                        <div class="flex justify-between"><span class="text-slate-500">Current / Expected CTC</span><span class="font-semibold text-emerald-700" x-text="selectedApp.current_ctc + ' → ' + selectedApp.expected_ctc"></span></div>
                        <div class="flex justify-between"><span class="text-slate-500">Notice Period</span><span class="font-semibold text-slate-900" x-text="selectedApp.notice"></span></div>
                    </div>
                </div>
            </template>
        </div>
    </div>

    {{-- Confirm Delete Candidate Modal --}}
    <div x-show="deleteCandidateTarget !== null" x-cloak role="dialog" aria-modal="true" @keydown.escape.window="deleteCandidateTarget = null" class="dialog-backdrop">
        <template x-if="deleteCandidateTarget">
            <div @click.away="deleteCandidateTarget = null" class="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 text-xs shadow-2xl">
                <h3 class="text-base font-bold text-slate-900">Delete Candidate?</h3>
                <p class="mt-2 text-slate-600">
                    Are you sure you want to delete <strong class="text-slate-900" x-text="deleteCandidateTarget.name"></strong> (<span x-text="deleteCandidateTarget.code"></span>)?
                </p>
                <form method="POST" :action="'{{ url('/candidates') }}/' + deleteCandidateTarget.id" class="mt-5 flex justify-end gap-2">
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="redirect_to" value="{{ route('jobs.show', $job) }}">
                    <button type="button" @click="deleteCandidateTarget = null" class="btn-secondary text-xs">Cancel</button>
                    <button type="submit" class="rounded-lg bg-rose-600 px-4 py-2 text-xs font-semibold text-white hover:bg-rose-700">Yes, Delete Candidate</button>
                </form>
            </div>
        </template>
    </div>

    {{-- Right-Side "+ Candidate" Slide-Over Drawer (Screenshot 2) --}}
    <div x-show="showAddDrawer" x-cloak class="fixed inset-0 z-50 flex justify-end bg-slate-900/45" @click.self="showAddDrawer = false" @keydown.escape.window="showAddDrawer = false">
        <div class="flex h-dvh w-full max-w-sm flex-col bg-white shadow-2xl">
            <div class="flex items-center justify-between border-b border-slate-200 px-5 py-3.5">
                <h2 class="text-sm font-bold text-slate-900">Add Candidate to Job</h2>
                <button type="button" @click="showAddDrawer = false" class="rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700">✕</button>
            </div>

            <form method="POST" action="{{ route('candidates.store') }}" enctype="multipart/form-data" x-data="resumeAutofill" data-resume-parse-url="{{ route('candidates.parse-resume') }}" @submit="if (parsingResume) $event.preventDefault()" class="flex flex-1 flex-col overflow-y-auto p-5 text-xs space-y-4">
                @csrf
                <input type="hidden" name="job_requirement_id" value="{{ $job->id }}">
                <input type="hidden" name="quick_attach_existing" value="1">
                <input type="hidden" name="resume_autofilled" value="0">

                <div>
                    <label class="flex w-full cursor-pointer items-center justify-center gap-2 rounded-lg bg-emerald-600 px-4 py-2.5 text-xs font-bold text-white shadow-xs transition hover:bg-emerald-700">
                        <span x-show="!parsingResume">⬆ Upload Resume (Auto-Fill)</span>
                        <span x-show="parsingResume" x-cloak>⏳ Reading Resume...</span>
                        <input type="file" name="resume_file" accept=".pdf,.doc,.docx,.rtf,.txt" class="hidden" @change="parseResume($event)">
                    </label>
                    <p role="status" x-show="parseMessage" x-cloak class="mt-1.5 rounded-lg bg-emerald-50 px-2.5 py-1.5 text-[11px] font-semibold text-emerald-700" x-text="parseMessage"></p>
                    <p role="status" x-show="parseNotice" x-cloak class="mt-1.5 rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1.5 text-[11px] font-semibold text-amber-800" x-text="parseNotice"></p>
                    <p role="alert" x-show="parseError" x-cloak class="mt-1.5 text-[11px] text-rose-600" x-text="parseError"></p>
                </div>

                <div class="border-t border-slate-100 pt-3">
                    <h3 class="mb-3 text-sm font-bold text-slate-900">Basic Details</h3>

                    <div class="space-y-3.5">
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Phone Number <span class="text-rose-600">*</span></label>
                            <input type="tel" name="mobile_number" value="{{ old('mobile_number') }}" required placeholder="Phone number (auto-filled from resume)" class="field text-xs">
                        </div>

                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Full Name <span class="text-rose-600">*</span></label>
                            <input type="text" name="full_name" value="{{ old('full_name') }}" required placeholder="Candidate name (auto-filled from resume)" class="field text-xs">
                        </div>

                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Email Id</label>
                            <input type="email" name="email" value="{{ old('email') }}" placeholder="Email ID (auto-filled from resume)" class="field text-xs">
                        </div>

                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Source</label>
                            <select name="source" class="field text-xs">
                                @foreach(['By Recruiter', 'Naukri', 'Shine', 'LinkedIn', 'Indeed', 'Foundit', 'Reference', 'Walk-in', 'Other'] as $srcOpt)
                                    <option value="{{ $srcOpt }}">{{ $srcOpt }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>

                <details class="rounded-lg border border-slate-200 p-3">
                    <summary class="cursor-pointer font-semibold text-slate-700">Experience, salary & other details</summary>
                    <div class="mt-3 grid grid-cols-2 gap-3">
                        @foreach([
                            ['current_location', 'Current location', 'text', null],
                            ['total_experience', 'Total experience (years)', 'number', '0.1'],
                            ['current_ctc', 'Current annual CTC (INR)', 'number', 'any'],
                            ['expected_ctc', 'Expected annual CTC (INR)', 'number', 'any'],
                            ['notice_period_days', 'Notice period (days)', 'number', '1'],
                            ['skills_csv', 'Skills', 'text', null],
                        ] as [$field, $label, $type, $step])
                            <label>{{ $label }}
                                <input type="{{ $type }}" name="{{ $field }}" value="{{ old($field) }}" @if($step) min="0" step="{{ $step }}" @endif class="field mt-1 text-xs">
                            </label>
                        @endforeach
                    </div>
                </details>
                <button type="submit" :disabled="parsingResume" class="mt-2 w-full rounded-lg bg-emerald-600 px-4 py-2.5 text-xs font-bold text-white shadow-xs transition hover:bg-emerald-700">
                    Add Candidate
                </button>
            </form>
        </div>
    </div>

    {{-- Reusable IntelloHire Edit Candidate Modal (Screenshots 3 & 4) --}}
    @include('candidates.partials.edit-modal')

    {{-- Inline Resume Preview Modal (View without downloading!) --}}
    @include('candidates.partials.resume-viewer-modal')
</div>
@endsection
