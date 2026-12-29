@extends('layouts.app')
@section('title', 'Manage Job Openings')
@section('hide_page_header', true)

@section('content')
@php
    $effUser = \App\Services\RecruitmentAccess::effectiveUser() ?? auth()->user();
    $canCreateJobs = $effUser->hasPermission('jobs.create');
    $canEditJobs = $effUser->hasPermission('jobs.update') || $canCreateJobs;
    $canAssignTeam = $effUser->hasPermission('jobs.assign');
    $canManageJobs = $canCreateJobs || $canEditJobs || $canAssignTeam;
    $allRecruiterIds = $recruiters->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
@endphp

<div x-data="{
    assignModalJob: null,
    selectedRecruiterIds: [],
    assignMode: 'selected',
    recruiterSearch: '',
    submissionTarget: 5,
    deleteJobTarget: null,
    allIds: @js($allRecruiterIds),
    loadedAt: Date.now(),
    init() {
        window.addEventListener('pageshow', (event) => {
            if (event.persisted) {
                window.location.reload();
            }
        });
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible' && !this.assignModalJob && !this.deleteJobTarget && (Date.now() - this.loadedAt) > 8000) {
                window.location.reload();
            }
        });
    },
    openAssignModal(jobPayload) {
        this.assignModalJob = jobPayload;
        this.selectedRecruiterIds = [...jobPayload.assigned_ids];
        this.assignMode = (this.allIds.length > 0 && this.selectedRecruiterIds.length === this.allIds.length) ? 'all' : 'selected';
        this.recruiterSearch = '';
    },
    selectAllRecruiters() {
        this.assignMode = 'all';
        this.selectedRecruiterIds = [...this.allIds];
    },
    selectOnlyCustom() {
        this.assignMode = 'selected';
    },
    clearAllRecruiters() {
        this.assignMode = 'clear';
        this.selectedRecruiterIds = [];
    },
    toggleRecruiter(id) {
        const idx = this.selectedRecruiterIds.indexOf(id);
        if (idx > -1) {
            this.selectedRecruiterIds.splice(idx, 1);
        } else {
            this.selectedRecruiterIds.push(id);
        }
        this.assignMode = (this.allIds.length > 0 && this.selectedRecruiterIds.length === this.allIds.length)
            ? 'all'
            : (this.selectedRecruiterIds.length === 0 ? 'clear' : 'selected');
    }
}" class="space-y-5">

    <!-- IntelloHire Header Bar (Screenshot 4) -->
    <div class="flex flex-wrap items-center justify-between gap-3 border-b-2 border-violet-600 pb-3">
        <div class="flex items-center gap-3">
            <h1 class="text-lg font-bold text-slate-900 sm:text-xl">
                {{ $showArchived ? 'Archived Jobs' : 'Active Jobs' }} : ({{ $showArchived ? $archivedTotalCount : $activeTotalCount }})
            </h1>
            @if($showArchived)
                <span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-800">Archive Vault</span>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <a href="{{ route('management.recruiter-performance') }}" class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3.5 text-xs font-semibold text-indigo-700 shadow-2xs transition hover:bg-indigo-600 hover:text-white">
                <x-icon name="chart" class="size-4" />
                {{ $effUser->isRecruiter() ? 'My Recruiter Report' : 'Recruiter Report' }}
            </a>
            @if($canCreateJobs)
                <a href="{{ route('jobs.create') }}" class="inline-flex h-9 items-center gap-1.5 rounded-lg bg-emerald-600 px-4 text-xs font-semibold text-white shadow-xs transition hover:bg-emerald-700">
                    <x-icon name="plus" class="size-4" />
                    Add new Job
                </a>
            @endif

            @if($showArchived)
                <a href="{{ route('jobs.index') }}" class="inline-flex h-9 items-center gap-1.5 rounded-lg bg-violet-600 px-4 text-xs font-semibold text-white shadow-xs transition hover:bg-violet-700">
                    ← Active Jobs ({{ $activeTotalCount }})
                </a>
            @else
                <a href="{{ route('jobs.index', ['archived' => 1]) }}" class="inline-flex h-9 items-center gap-1.5 rounded-lg bg-amber-500 px-4 text-xs font-semibold text-white shadow-xs transition hover:bg-amber-600">
                    <x-icon name="archive" class="size-4" />
                    Archive Jobs ({{ $archivedTotalCount }})
                </a>
            @endif
        </div>
    </div>

    <!-- Duplicate Active Openings Tracker Banner (Spots any existing duplicate openings right away) -->
    @if(isset($duplicateJobGroups) && $duplicateJobGroups->isNotEmpty())
        <div x-data="{ openDupTracker: false }" class="rounded-xl border border-rose-200 bg-rose-50/80 p-3.5 text-xs shadow-2xs">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <span class="inline-flex size-6 items-center justify-center rounded-full bg-rose-600 text-[11px] font-bold text-white">!</span>
                    <div>
                        <span class="font-bold text-rose-900">Duplicate Opening Tracker:</span>
                        <span class="text-rose-800">{{ $duplicateJobGroups->count() }} active role(s) have multiple openings under the same client.</span>
                    </div>
                </div>
                <button type="button" @click="openDupTracker = !openDupTracker" class="rounded-lg border border-rose-300 bg-white px-3 py-1 text-[11px] font-bold text-rose-700 hover:bg-rose-100">
                    <span x-text="openDupTracker ? 'Hide Duplicates ▲' : 'View Duplicate Openings ▼'"></span>
                </button>
            </div>
            <div x-show="openDupTracker" x-cloak class="mt-3 space-y-2 border-t border-rose-200/80 pt-3">
                @foreach($duplicateJobGroups as $dupGroup)
                    <div class="rounded-lg border border-rose-200 bg-white p-2.5">
                        <div class="mb-1.5 flex flex-wrap items-center justify-between gap-2">
                            <span class="font-bold text-slate-900">{{ $dupGroup['title'] }} <span class="font-normal text-slate-500">— {{ $dupGroup['client_name'] }}</span></span>
                            <span class="rounded-full bg-rose-100 px-2 py-0.5 text-[10px] font-bold text-rose-700">{{ $dupGroup['count'] }} Active Openings</span>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            @foreach($dupGroup['jobs'] as $dj)
                                <a href="{{ $dj['url'] }}" class="inline-flex items-center gap-1.5 rounded-md border border-slate-200 bg-slate-50 px-2.5 py-1 text-[11px] font-semibold text-slate-700 hover:border-violet-300 hover:bg-violet-50 hover:text-violet-800">
                                    <span class="font-mono text-[10px] font-bold text-violet-700">{{ $dj['job_code'] }}</span>
                                    <span>{{ $dj['location'] }}</span>
                                    <span class="text-slate-400">· by {{ $dj['created_by'] }} ({{ $dj['created_at'] }})</span>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <!-- 5-Column Filter Toolbar (Exact Screenshot 4 Layout) -->
    <form method="GET" action="{{ route('jobs.index') }}" class="panel p-4">
        @if($showArchived)
            <input type="hidden" name="archived" value="1">
        @endif
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-12">
            <div class="lg:col-span-3">
                <label class="mb-1 block text-xs font-semibold text-slate-700">Search Keywords</label>
                <input type="text" name="search" value="{{ request('search') }}" placeholder="e.g. backend developer, J082..." class="field h-9 text-xs">
            </div>

            @php
                $clientFilterOptions = $clients->map(fn ($cl) => [
                    'id' => (string) $cl->id,
                    'name' => (string) $cl->company_name,
                ])->values()->all();
            @endphp
            <div class="relative lg:col-span-2"
                 x-data="{
                     open: false,
                     query: '',
                     selectedId: @js((string) request('client_id', '')),
                     options: @js($clientFilterOptions),
                     get selectedLabel() {
                         if (!this.selectedId) return 'All';
                         const found = this.options.find(o => o.id === String(this.selectedId));
                         return found ? found.name : 'All';
                     },
                     get filteredOptions() {
                         const q = this.query.trim().toLowerCase();
                         if (!q) return this.options;
                         return this.options.filter(o => o.name.toLowerCase().includes(q));
                     },
                     toggle() {
                         this.open = !this.open;
                         if (this.open) {
                             this.query = '';
                             this.$nextTick(() => this.$refs.clientSearchInput?.focus());
                         }
                     },
                     choose(id) {
                         this.selectedId = String(id || '');
                         this.open = false;
                         this.query = '';
                     },
                     chooseFirst() {
                         if (this.filteredOptions.length > 0) {
                             this.choose(this.filteredOptions[0].id);
                         } else if (!this.query.trim()) {
                             this.choose('');
                         }
                     }
                 }"
                 @click.outside="open = false"
                 @keydown.escape.window="open = false">
                <label class="mb-1 block text-xs font-semibold text-slate-700">Select Client</label>
                <input type="hidden" name="client_id" :value="selectedId">
                <button type="button"
                        @click="toggle()"
                        :aria-expanded="open"
                        class="field flex h-9 w-full items-center justify-between gap-1.5 text-left text-xs">
                    <span class="truncate" :class="selectedId ? 'font-medium text-slate-900' : 'text-slate-600'" x-text="selectedLabel"></span>
                    <span class="flex shrink-0 items-center gap-1 text-slate-400">
                        <span x-show="selectedId"
                              x-cloak
                              @click.stop="choose('')"
                              title="Clear client"
                              class="rounded px-1 text-[10px] font-bold text-slate-400 hover:bg-slate-100 hover:text-rose-600">✕</span>
                        <span class="text-[10px]" x-text="open ? '▲' : '▼'"></span>
                    </span>
                </button>

                <div x-show="open"
                     x-cloak
                     x-transition.origin.top
                     class="absolute left-0 right-0 z-40 mt-1 min-w-[220px] overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xl">
                    <div class="border-b border-slate-100 bg-slate-50 p-2">
                        <input type="text"
                               x-ref="clientSearchInput"
                               x-model="query"
                               @keydown.enter.prevent="chooseFirst()"
                               placeholder="Search client..."
                               autocomplete="off"
                               class="w-full rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs text-slate-800 placeholder:text-slate-400 focus:border-violet-400 focus:outline-none focus:ring-2 focus:ring-violet-100">
                    </div>
                    <div class="max-h-60 overflow-y-auto py-1 text-xs">
                        <button type="button"
                                x-show="!query.trim() || 'all'.includes(query.trim().toLowerCase())"
                                @click="choose('')"
                                class="flex w-full items-center justify-between px-3 py-1.5 text-left transition hover:bg-violet-50 hover:text-violet-800"
                                :class="!selectedId ? 'bg-violet-50/80 font-semibold text-violet-800' : 'text-slate-700'">
                            <span>All</span>
                            <span x-show="!selectedId" class="text-[11px] font-bold text-violet-700">✓</span>
                        </button>
                        <template x-for="opt in filteredOptions" :key="opt.id">
                            <button type="button"
                                    @click="choose(opt.id)"
                                    class="flex w-full items-center justify-between gap-2 px-3 py-1.5 text-left transition hover:bg-violet-50 hover:text-violet-800"
                                    :class="String(selectedId) === opt.id ? 'bg-violet-50/80 font-semibold text-violet-800' : 'text-slate-700'">
                                <span class="truncate" x-text="opt.name"></span>
                                <span x-show="String(selectedId) === opt.id" class="shrink-0 text-[11px] font-bold text-violet-700">✓</span>
                            </button>
                        </template>
                        <div x-show="filteredOptions.length === 0 && query.trim() !== ''"
                             class="px-3 py-3 text-center text-[11px] text-slate-400">
                            No matching client found
                        </div>
                    </div>
                </div>
            </div>

            <div class="lg:col-span-2">
                <label class="mb-1 block text-xs font-semibold text-slate-700">Filter By Recruiter</label>
                <select name="recruiter_id" class="field h-9 text-xs">
                    <option value="">Select Recruiter</option>
                    @foreach($recruiters as $rec)
                        <option value="{{ $rec->id }}" @selected(request('recruiter_id') == $rec->id)>{{ $rec->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="lg:col-span-2">
                <label class="mb-1 block text-xs font-semibold text-slate-700">Filter By Account Manager</label>
                <select name="account_manager_id" class="field h-9 text-xs">
                    <option value="">All</option>
                    @foreach($accountManagers as $am)
                        <option value="{{ $am->id }}" @selected(request('account_manager_id') == $am->id)>{{ $am->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="lg:col-span-2">
                <label class="mb-1 block text-xs font-semibold text-slate-700">Select Date Range</label>
                <select name="date_range" class="field h-9 text-xs">
                    <option value="">All</option>
                    <option value="today" @selected(request('date_range') === 'today')>Today</option>
                    <option value="7d" @selected(request('date_range') === '7d')>Last 7 Days</option>
                    <option value="this_month" @selected(request('date_range') === 'this_month')>This Month</option>
                    <option value="30d" @selected(request('date_range') === '30d')>Last 30 Days</option>
                </select>
            </div>

            <div class="flex items-end gap-1.5 lg:col-span-1">
                <button type="submit" class="h-9 w-full rounded-lg border border-emerald-500 bg-emerald-50/70 px-3 text-xs font-semibold text-emerald-700 transition hover:bg-emerald-600 hover:text-white">
                    Filter
                </button>
            </div>
        </div>

        @if(request()->anyFilled(['search', 'client_id', 'recruiter_id', 'account_manager_id', 'date_range', 'priority', 'status']))
            <div class="mt-2.5 flex items-center justify-end">
                <a href="{{ route('jobs.index', $showArchived ? ['archived' => 1] : []) }}" class="text-xs font-semibold text-rose-600 hover:underline">
                    ✕ Reset Active Filters
                </a>
            </div>
        @endif
    </form>

    <!-- 4-Column Job Cards Grid (Screenshot 4) -->
    @if($jobs->isEmpty())
        <div class="panel py-14 text-center">
            <div class="mx-auto mb-3 flex size-12 items-center justify-center rounded-2xl bg-violet-50 text-violet-600">
                <x-icon name="briefcase" class="size-6" />
            </div>
            <h3 class="text-sm font-bold text-slate-800">No job openings found</h3>
            <p class="mt-1 text-xs text-slate-500">Adjust your filters or add a new job opening to start assigning recruiters.</p>
            @if($canManageJobs)
                <a href="{{ route('jobs.create') }}" class="btn-emerald mt-4 text-xs">+ Add new Job</a>
            @endif
        </div>
    @else
        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
            @foreach($jobs as $job)
                @php
                    $daysOld = max(0, (int) $job->created_at?->diffInDays(now()));
                    $postedLabel = ($daysOld === 0 ? 'Today' : $daysOld.' days').' ('.($job->created_at?->format('j M, y') ?? '').')';
                    $assignedIds = $job->assignments->pluck('recruiter_id')->map(fn ($id) => (int) $id)->values()->all();
                    $assignedNames = $job->assignments->map(fn ($a) => $a->recruiter?->name)->filter()->values();
                @endphp
                <article class="group flex flex-col justify-between overflow-hidden rounded-xl border border-slate-200/95 bg-white shadow-xs transition-all hover:-translate-y-0.5 hover:border-violet-300 hover:shadow-md">
                    <div class="p-4">
                        <!-- Card Header: Role @ Client (Code) + 3-Dots Menu -->
                        <div class="flex items-start justify-between gap-2">
                            <a href="{{ route('jobs.show', $job) }}" class="line-clamp-2 text-sm leading-snug font-bold text-slate-900 hover:text-violet-700" title="{{ $job->title }} @ {{ $job->client?->company_name }} ({{ $job->job_code }})">
                                {{ $job->title }} @ {{ $job->client?->company_name }} ({{ $job->job_code }})
                            </a>

                            @if($canManageJobs)
                                <div class="relative shrink-0" x-data="{ menuOpen: false }" @click.outside="menuOpen = false">
                                    <button type="button" @click="menuOpen = !menuOpen" class="rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-800" aria-label="Job options">
                                        <x-icon name="dots" class="size-4" />
                                    </button>
                                    <div x-show="menuOpen" x-cloak class="absolute right-0 z-30 mt-1 w-44 rounded-xl border border-slate-200 bg-white p-1.5 text-xs shadow-xl">
                                        <a href="{{ route('jobs.show', $job) }}" class="flex items-center gap-2 rounded-lg px-2.5 py-1.5 font-medium text-slate-700 hover:bg-violet-50 hover:text-violet-800">
                                            <x-icon name="eye" class="size-3.5" /> View Details
                                        </a>
                                        <a href="{{ route('jobs.edit', $job) }}" class="flex items-center gap-2 rounded-lg px-2.5 py-1.5 font-medium text-slate-700 hover:bg-violet-50 hover:text-violet-800">
                                            <x-icon name="edit" class="size-3.5" /> Edit Job Opening
                                        </a>
                                        <form method="POST" action="{{ route('jobs.duplicate', $job) }}">
                                            @csrf
                                            <button type="submit" class="flex w-full items-center gap-2 rounded-lg px-2.5 py-1.5 text-left font-medium text-slate-700 hover:bg-violet-50 hover:text-violet-800">
                                                <x-icon name="document" class="size-3.5" /> Clone Opening
                                            </button>
                                        </form>
                                        <form method="POST" action="{{ route('jobs.archive', $job) }}">
                                            @csrf
                                            <button type="submit" class="flex w-full items-center gap-2 rounded-lg px-2.5 py-1.5 text-left font-medium text-amber-700 hover:bg-amber-50">
                                                <x-icon name="archive" class="size-3.5" /> {{ $showArchived ? 'Restore to Active' : 'Archive Job' }}
                                            </button>
                                        </form>
                                        <button type="button"
                                                @click="menuOpen = false; deleteJobTarget = {{ Js::from(['id' => $job->id, 'title' => $job->title, 'code' => $job->job_code]) }}"
                                                class="flex w-full items-center gap-2 rounded-lg px-2.5 py-1.5 text-left font-medium text-rose-700 hover:bg-rose-50">
                                            <x-icon name="trash" class="size-3.5" /> Delete Opening
                                        </button>
                                    </div>
                                </div>
                            @endif
                        </div>

                        <!-- Location & CTC Meta Chips -->
                        <div class="mt-2 flex flex-wrap items-center gap-1.5 text-[11px] text-slate-500">
                            <span class="rounded bg-slate-100 px-2 py-0.5 font-medium text-slate-600">{{ $job->location }}</span>
                            <span class="rounded bg-violet-50 px-2 py-0.5 font-medium text-violet-700">{{ $job->openings_count }} Opening{{ $job->openings_count > 1 ? 's' : '' }}</span>
                            @if($job->max_salary)
                                <span class="rounded bg-emerald-50 px-2 py-0.5 font-semibold text-emerald-700">
                                    ₹{{ round(((float) ($job->min_salary ?? 0)) / 100000, 1) }}–{{ round(((float) $job->max_salary) / 100000, 1) }} LPA
                                </span>
                            @endif
                        </div>

                        <!-- Age + Candidates Link Row -->
                        <div class="mt-3.5 flex items-center justify-between border-t border-slate-100 pt-3 text-xs">
                            <span class="text-[11px] text-slate-400">{{ $postedLabel }}</span>
                            <a href="{{ route('jobs.show', $job) }}" class="inline-flex items-center gap-1 text-xs font-semibold text-violet-700 hover:text-violet-900 hover:underline">
                                <x-icon name="eye" class="size-3.5" />
                                Candidates
                            </a>
                        </div>

                        <!-- 2x2 Pipeline Stats + Client Share Bar (Click any tile to preview exact candidates right inside the card!) -->
                        @php
                            $jobJoinedDisplay = $effUser->isRecruiter()
                                ? max((int) ($job->visible_joined_count ?? 0), (int) ($job->joined_apps_count ?? 0))
                                : max((int) ($job->joined_count ?? 0), (int) ($job->joined_apps_count ?? 0));

                            $sharedStageSet = [
                                'submitted', 'client_shortlisted', 'interview_scheduled', 'interview_in_progress',
                                'selected', 'offer_released', 'offer_accepted', 'joining_pending', 'joined', 'client_rejected',
                            ];
                            $inactiveStageSet = ['rejected', 'internal_rejected', 'client_rejected', 'withdrawn', 'did_not_join', 'offer_declined'];
                            $submittedAppMap = $job->submissions->keyBy('candidate_application_id');

                            $mapCardApp = function ($app) use ($submittedAppMap, $sharedStageSet) {
                                $sub = $submittedAppMap->get($app->id);
                                $isShared = $sub !== null || in_array($app->pipeline_stage, $sharedStageSet, true);

                                return [
                                    'id' => $app->id,
                                    'name' => $app->candidate?->full_name ?? 'Candidate',
                                    'phone' => $app->candidate?->mobile_number ?? '',
                                    'stage' => $app->stageLabel(),
                                    'recruiter' => $app->recruiter?->name ?? '',
                                    'shared_at' => $sub?->submitted_at
                                        ? \Illuminate\Support\Carbon::parse($sub->submitted_at)->timezone('Asia/Kolkata')->format('d M')
                                        : ($isShared && $app->stage_updated_at ? \Illuminate\Support\Carbon::parse($app->stage_updated_at)->timezone('Asia/Kolkata')->format('d M') : ''),
                                ];
                            };

                            $sharedAppsList = $job->applications
                                ->filter(fn ($a) => $submittedAppMap->has($a->id) || in_array($a->pipeline_stage, $sharedStageSet, true))
                                ->map($mapCardApp)
                                ->values()
                                ->all();
                            $notSharedAppsList = $job->applications
                                ->filter(fn ($a) => ! $submittedAppMap->has($a->id)
                                    && ! in_array($a->pipeline_stage, $sharedStageSet, true)
                                    && ! in_array($a->pipeline_stage, $inactiveStageSet, true))
                                ->map($mapCardApp)
                                ->values()
                                ->all();

                            $cardBuckets = [
                                'shared' => $sharedAppsList,
                                'not_shared' => $notSharedAppsList,
                                'leads' => $job->applications->whereIn('pipeline_stage', ['sourced', 'called', 'contacted', 'interested'])->map($mapCardApp)->values()->all(),
                                'inprocess' => $job->applications->whereIn('pipeline_stage', ['screened', 'submitted', 'client_shortlisted', 'interview_scheduled', 'interview_in_progress', 'selected'])->map($mapCardApp)->values()->all(),
                                'offered' => $job->applications->whereIn('pipeline_stage', ['offer_released', 'offer_accepted', 'joining_pending'])->map($mapCardApp)->values()->all(),
                                'joined' => $job->applications->where('pipeline_stage', 'joined')->map($mapCardApp)->values()->all(),
                            ];
                        @endphp
                        <div x-data="{ cardTab: null, buckets: @js($cardBuckets) }" class="mt-3 space-y-2">
                            {{-- Company Client-Share Strip (Shared vs Not Shared) --}}
                            <div class="grid grid-cols-2 gap-1.5 text-[11px] tabular-nums">
                                <button type="button"
                                        @click="cardTab = cardTab === 'shared' ? null : 'shared'"
                                        :class="cardTab === 'shared' ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-indigo-50/70 text-indigo-800 border-indigo-200 hover:bg-indigo-100'"
                                        class="flex items-center justify-between gap-1 rounded-lg border px-2.5 py-1.5 font-semibold transition"
                                        title="Candidates shared with {{ $job->client?->company_name }}">
                                    <span class="truncate">✓ Shared</span>
                                    <strong class="shrink-0">{{ count($sharedAppsList) }}</strong>
                                </button>
                                <button type="button"
                                        @click="cardTab = cardTab === 'not_shared' ? null : 'not_shared'"
                                        :class="cardTab === 'not_shared' ? 'bg-amber-500 text-white border-amber-500' : 'bg-amber-50/80 text-amber-800 border-amber-200 hover:bg-amber-100'"
                                        class="flex items-center justify-between gap-1 rounded-lg border px-2.5 py-1.5 font-semibold transition"
                                        title="Active candidates not yet shared with {{ $job->client?->company_name }}">
                                    <span class="truncate">⏳ Not Shared</span>
                                    <strong class="shrink-0">{{ count($notSharedAppsList) }}</strong>
                                </button>
                            </div>

                            <div class="grid grid-cols-2 gap-1.5 rounded-lg bg-slate-50/80 p-2 text-xs tabular-nums">
                                <button type="button"
                                        @click="cardTab = cardTab === 'leads' ? null : 'leads'"
                                        :class="cardTab === 'leads' ? 'bg-amber-100/80 text-amber-900 ring-1 ring-amber-300' : 'text-slate-600 hover:bg-white hover:text-violet-700'"
                                        class="flex items-center gap-1.5 rounded-md px-2 py-1 text-left transition">
                                    <x-icon name="bulb" class="size-3.5 text-amber-500" />
                                    <span>Leads : <strong class="text-slate-900">{{ $job->leads_count }}</strong></span>
                                </button>
                                <button type="button"
                                        @click="cardTab = cardTab === 'offered' ? null : 'offered'"
                                        :class="cardTab === 'offered' ? 'bg-sky-100/80 text-sky-900 ring-1 ring-sky-300' : 'text-slate-600 hover:bg-white hover:text-violet-700'"
                                        class="flex items-center gap-1.5 rounded-md px-2 py-1 text-left transition">
                                    <x-icon name="document" class="size-3.5 text-sky-500" />
                                    <span>Offered : <strong class="text-slate-900">{{ $job->offered_count }}</strong></span>
                                </button>
                                <button type="button"
                                        @click="cardTab = cardTab === 'inprocess' ? null : 'inprocess'"
                                        :class="cardTab === 'inprocess' ? 'bg-indigo-100/80 text-indigo-900 ring-1 ring-indigo-300' : 'text-slate-600 hover:bg-white hover:text-violet-700'"
                                        class="flex items-center gap-1.5 rounded-md px-2 py-1 text-left transition">
                                    <x-icon name="pipeline" class="size-3.5 text-indigo-500" />
                                    <span>Inprocess : <strong class="text-slate-900">{{ $job->inprocess_count }}</strong></span>
                                </button>
                                <button type="button"
                                        @click="cardTab = cardTab === 'joined' ? null : 'joined'"
                                        :class="cardTab === 'joined' ? 'bg-emerald-100/80 text-emerald-900 ring-1 ring-emerald-300' : 'text-slate-600 hover:bg-white hover:text-violet-700'"
                                        class="flex items-center gap-1.5 rounded-md px-2 py-1 text-left transition">
                                    <x-icon name="check" class="size-3.5 text-emerald-600" />
                                    <span>Joined : <strong class="text-emerald-700">{{ $jobJoinedDisplay }}</strong></span>
                                </button>
                            </div>

                            {{-- Inline Expandable Candidate Preview (Shows exact candidates without leaving the Jobs page!) --}}
                            <div x-show="cardTab !== null" x-cloak class="rounded-lg border border-slate-200 bg-white p-2.5 text-[11px] shadow-2xs">
                                <div class="mb-1.5 flex items-center justify-between gap-2 border-b border-slate-100 pb-1">
                                    <span class="font-bold uppercase tracking-wide text-slate-700"
                                          x-text="cardTab === 'shared' ? 'Shared with {{ addslashes($job->client?->company_name ?? 'Client') }}' : (cardTab === 'not_shared' ? 'Not Shared Yet' : (cardTab === 'leads' ? 'Leads' : (cardTab === 'inprocess' ? 'In Process' : (cardTab === 'offered' ? 'Offered' : 'Joined'))))"></span>
                                    <button type="button" @click="cardTab = null" class="text-[10px] font-semibold text-slate-400 hover:text-slate-700">✕ Close</button>
                                </div>
                                <div x-show="(buckets[cardTab] || []).length === 0" class="py-2 text-center text-[11px] text-slate-400">
                                    No candidates in this bucket.
                                </div>
                                <div x-show="(buckets[cardTab] || []).length > 0" class="max-h-36 space-y-1.5 overflow-y-auto pr-0.5">
                                    <template x-for="c in (buckets[cardTab] || [])" :key="c.id">
                                        <div class="flex items-center justify-between gap-2 rounded bg-slate-50 px-2 py-1">
                                            <div class="min-w-0">
                                                <div class="truncate font-semibold text-slate-900" x-text="c.name"></div>
                                                <div class="truncate text-[10px] text-slate-500" x-text="(c.phone ? '📞 ' + c.phone : '') + (c.shared_at && cardTab === 'shared' ? ' · Sent ' + c.shared_at : (c.recruiter ? ' · ' + c.recruiter.split(' ')[0] : ''))"></div>
                                            </div>
                                            <span class="shrink-0 rounded-full bg-violet-50 px-2 py-0.5 text-[9px] font-bold text-violet-700" x-text="c.stage"></span>
                                        </div>
                                    </template>
                                </div>
                                <div class="mt-2 border-t border-slate-100 pt-1.5 text-right">
                                    <a href="{{ route('jobs.show', $job) }}" class="text-[10px] font-bold text-violet-700 hover:underline">Open Full Tracker →</a>
                                </div>
                            </div>
                        </div>

                        <!-- Assigned Recruiter Names Preview -->
                        <div class="mt-2.5 truncate text-[11px] text-slate-500" title="{{ $assignedNames->implode(', ') }}">
                            @if($assignedNames->isNotEmpty())
                                <span class="font-medium text-slate-600">Assigned:</span> {{ $assignedNames->take(3)->implode(', ') }}{{ $assignedNames->count() > 3 ? ' +' . ($assignedNames->count() - 3) . ' more' : '' }}
                            @else
                                <span class="italic text-slate-400">No recruiters assigned yet</span>
                            @endif
                        </div>
                    </div>

                    <!-- Full-Width Emerald Bottom Bar: Assign Team ( X Assigned ) -->
                    @if($canAssignTeam)
                        <button type="button"
                                @click="openAssignModal({{ Js::from([
                                    'id' => $job->id,
                                    'title' => $job->title,
                                    'client' => $job->client?->company_name ?? '',
                                    'code' => $job->job_code,
                                    'assigned_ids' => $assignedIds,
                                ]) }})"
                                class="flex w-full items-center justify-center gap-2 bg-emerald-600 px-4 py-2.5 text-xs font-bold text-white transition hover:bg-emerald-700">
                            <x-icon name="users" class="size-3.5" />
                            <span>Assign Team ( {{ $job->active_assignments_count }} Assigned )</span>
                        </button>
                    @else
                        <a href="{{ route('jobs.show', $job) }}" class="flex w-full items-center justify-center gap-2 bg-violet-600 px-4 py-2.5 text-xs font-bold text-white transition hover:bg-violet-700">
                            Open Job Workspace ({{ $job->active_assignments_count }} Assigned)
                        </a>
                    @endif
                </article>
            @endforeach
        </div>

        @if($jobs->hasPages())
            <div class="panel p-4">
                {{ $jobs->links() }}
            </div>
        @endif
    @endif

    <!-- Assign Team Modal (Select All Recruiters / Only Selected Recruiters) -->
    @if($canManageJobs)
        <div x-show="assignModalJob !== null" x-cloak role="dialog" aria-modal="true" aria-label="Assign team to job" @keydown.escape.window="assignModalJob = null" class="dialog-backdrop">
            <template x-if="assignModalJob">
                <div @click.away="assignModalJob = null" class="w-full max-w-xl rounded-2xl border border-slate-200 bg-white p-6 text-xs shadow-2xl">
                    <div class="flex items-start justify-between gap-3 border-b border-slate-200 pb-3.5">
                        <div>
                            <span class="rounded bg-violet-100 px-2 py-0.5 font-mono text-[11px] font-semibold text-violet-800" x-text="assignModalJob.code"></span>
                            <h3 class="mt-1.5 text-base font-bold text-slate-900" x-text="'Assign Team — ' + assignModalJob.title"></h3>
                            <p class="text-xs text-slate-500" x-text="assignModalJob.client"></p>
                        </div>
                        <button type="button" @click="assignModalJob = null" class="icon-button">✕</button>
                    </div>

                    <form method="POST" :action="'{{ url('/jobs') }}/' + assignModalJob.id + '/assign-team'" class="mt-4 space-y-4">
                        @csrf
                        <input type="hidden" name="assign_mode" :value="assignMode">

                        <!-- Quick Selection Mode Buttons -->
                        <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-slate-50 p-2.5">
                            <div class="flex flex-wrap gap-2">
                                <button type="button"
                                        @click="selectAllRecruiters()"
                                        :class="assignMode === 'all' ? 'bg-emerald-600 text-white shadow-xs' : 'bg-white text-slate-700 border border-slate-300 hover:bg-emerald-50'"
                                        class="rounded-lg px-3 py-1.5 text-xs font-semibold transition">
                                    ✓ Select All Recruiters ({{ $recruiters->count() }})
                                </button>
                                <button type="button"
                                        @click="selectOnlyCustom()"
                                        :class="assignMode === 'selected' ? 'bg-violet-600 text-white shadow-xs' : 'bg-white text-slate-700 border border-slate-300 hover:bg-violet-50'"
                                        class="rounded-lg px-3 py-1.5 text-xs font-semibold transition">
                                    Only Selected Recruiters
                                </button>
                                <button type="button"
                                        @click="clearAllRecruiters()"
                                        class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-rose-600 transition hover:bg-rose-50">
                                    Clear All
                                </button>
                            </div>
                            <span class="font-bold text-emerald-700" x-text="selectedRecruiterIds.length + ' Selected'"></span>
                        </div>

                        <!-- Search Recruiter Input -->
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            <div class="sm:col-span-2">
                                <input type="search" x-model="recruiterSearch" placeholder="Search recruiter by name or email..." class="field h-9 text-xs">
                            </div>
                            <div>
                                <div class="flex items-center gap-1.5">
                                    <label class="shrink-0 font-semibold text-slate-600">Target:</label>
                                    <input type="number" name="submission_target" x-model="submissionTarget" min="1" max="200" class="field h-9 text-xs" title="Submission target per recruiter">
                                </div>
                            </div>
                        </div>

                        <!-- Recruiter Checklist -->
                        <div class="max-h-64 space-y-1.5 overflow-y-auto rounded-xl border border-slate-200 p-2.5">
                            @forelse($recruiters as $rec)
                                <label x-show="!recruiterSearch || @js(strtolower($rec->name . ' ' . $rec->email)).includes(recruiterSearch.toLowerCase())"
                                       class="flex cursor-pointer items-center justify-between gap-3 rounded-lg border border-transparent px-3 py-2 transition hover:border-violet-200 hover:bg-violet-50/50"
                                       :class="selectedRecruiterIds.includes({{ $rec->id }}) ? 'bg-emerald-50/70 border-emerald-200' : ''">
                                    <div class="flex items-center gap-3">
                                        <input type="checkbox"
                                               name="recruiter_ids[]"
                                               value="{{ $rec->id }}"
                                               :checked="selectedRecruiterIds.includes({{ $rec->id }})"
                                               @change="toggleRecruiter({{ $rec->id }})"
                                               class="size-4 rounded border-slate-300 text-emerald-600 focus:ring-emerald-500">
                                        <div>
                                            <div class="font-bold text-slate-900">{{ $rec->name }}</div>
                                            <div class="text-[11px] text-slate-500">{{ $rec->email }}</div>
                                        </div>
                                    </div>
                                    <span class="rounded bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-600">
                                        {{ $rec->designation ?: 'Recruiter' }}
                                    </span>
                                </label>
                            @empty
                                <p class="py-6 text-center text-slate-400">
                                    No active recruiters yet. Add recruiters first from <a href="{{ route('admin.users') }}" class="font-semibold text-violet-700 underline">Manage Team</a>.
                                </p>
                            @endforelse
                        </div>

                        <div class="flex items-center justify-between border-t border-slate-200 pt-3.5">
                            <span class="text-[11px] text-slate-500">Selected recruiters receive instant dashboard notifications.</span>
                            <div class="flex gap-2">
                                <button type="button" @click="assignModalJob = null" class="btn-secondary text-xs">Cancel</button>
                                <button type="submit" class="btn-emerald text-xs">Save Assigned Team</button>
                            </div>
                        </div>
                    </form>
                </div>
            </template>
        </div>

        <!-- Delete Job Confirmation Modal -->
        <div x-show="deleteJobTarget !== null" x-cloak role="dialog" aria-modal="true" @keydown.escape.window="deleteJobTarget = null" class="dialog-backdrop">
            <template x-if="deleteJobTarget">
                <div @click.away="deleteJobTarget = null" class="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 text-xs shadow-2xl">
                    <h3 class="text-base font-bold text-slate-900">Delete Job Opening?</h3>
                    <p class="mt-2 text-slate-600">
                        Are you sure you want to delete <strong class="text-slate-900" x-text="deleteJobTarget.title"></strong> (<span x-text="deleteJobTarget.code"></span>)?
                        You can still recover deleted jobs anytime from Admin Recovery.
                    </p>
                    <form method="POST" :action="'{{ url('/jobs') }}/' + deleteJobTarget.id" class="mt-5 flex justify-end gap-2">
                        @csrf
                        @method('DELETE')
                        <button type="button" @click="deleteJobTarget = null" class="btn-secondary text-xs">Cancel</button>
                        <button type="submit" class="rounded-lg bg-rose-600 px-4 py-2 text-xs font-semibold text-white hover:bg-rose-700">
                            Yes, Delete Opening
                        </button>
                    </form>
                </div>
            </template>
        </div>
    @endif
</div>
@endsection
