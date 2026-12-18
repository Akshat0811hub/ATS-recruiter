@extends('layouts.app')
@section('title', 'Home')
@section('hide_page_header', true)

@section('content')
@php
    $authUser = auth()->user();
    $user = $effectiveUser ?? $authUser;
    $canViewCandidates = $user->hasPermission('candidates.view');
    $canViewPipeline = $canViewCandidates && $user->hasPermission(\App\Models\Permission::PIPELINE_VIEW);
    $periodLabels = [
        'this_month' => 'This month',
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        'this_week' => 'This week',
        'all' => 'All time',
        'custom' => 'Custom dates',
    ];
    $currentPeriodLabel = $periodLabels[$effectivePeriod] ?? 'This month';
    $maxTimelineCount = max(1, (int) ($cvsSentTimeline->max('count') ?? 1));
@endphp

<div x-data="{
    commercialJob: null,
    showKnowledgeModal: false,
    @if($canOpenAssistant)
    assistantContent: '',
    assistantLoading: false,
    assistantError: '',
    async openAssistant() {
        if (!this.$refs.assistantDialog.open) {
            this.$refs.assistantDialog.showModal();
        }
        if (this.assistantContent || this.assistantLoading) return;

        this.assistantLoading = true;
        this.assistantError = '';
        try {
            const response = await fetch(this.$refs.assistantDialog.dataset.panelUrl);
            if (!response.ok || response.redirected) throw new Error();
            this.assistantContent = await response.text();
        } catch {
            this.assistantError = 'The assistant could not load. Try again or open the full page.';
        } finally {
            this.assistantLoading = false;
        }
    },
    @endif
    dismissWelcomeBanner: false,
    kpiCandidates: @js($kpiCandidates ?? []),
    kpiModal: null,
    loadedAt: Date.now(),
    openKpiModal(key, title, subtitle) {
        this.kpiModal = {
            key,
            title,
            subtitle,
            items: this.kpiCandidates[key] || [],
        };
    },
    init() {
        window.addEventListener('pageshow', (event) => {
            if (event.persisted) {
                window.location.reload();
            }
        });
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible' && !this.kpiModal && !this.commercialJob && !this.$refs.assistantDialog?.open && (Date.now() - this.loadedAt) > 8000) {
                window.location.reload();
            }
        });
    }
}" class="space-y-5">

    @if($canOpenAssistant)
        <section class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-violet-200 bg-violet-50 px-4 py-3 text-violet-950 shadow-2xs">
            <div class="flex items-center gap-3">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-violet-600 text-white">
                    <x-icon name="bulb" class="size-4" />
                </span>
                <div>
                    <h2 class="text-sm font-bold">ATS Assistant</h2>
                    <p class="text-xs text-violet-800">Upload résumés, find matching jobs, and check interviews.</p>
                </div>
            </div>
            <button id="dashboard-assistant-launcher" type="button" @click="openAssistant()" aria-haspopup="dialog" aria-controls="dashboard-assistant-dialog" class="btn-primary text-xs">
                Open Assistant
            </button>
        </section>

        <dialog id="dashboard-assistant-dialog" x-ref="assistantDialog" aria-labelledby="dashboard-assistant-title"
                data-panel-url="{{ route('admin.assistant.index', ['panel' => 1]) }}"
                class="fixed inset-0 m-auto max-h-[92dvh] w-[calc(100%-1rem)] max-w-6xl overflow-hidden rounded-2xl border border-slate-200 bg-[#F4F6FB] p-0 text-slate-800 shadow-xl backdrop:bg-slate-900/55 open:flex open:flex-col dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100">
            <header class="flex shrink-0 flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-white px-4 py-3 dark:border-slate-700 dark:bg-slate-900">
                <h2 id="dashboard-assistant-title" class="font-bold">ATS Assistant</h2>
                <div class="flex items-center gap-3">
                    <a href="{{ route('admin.assistant.index') }}" class="text-xs font-semibold text-violet-700 hover:underline dark:text-violet-300">Open full page</a>
                    <button type="button" autofocus @click="$refs.assistantDialog.close()" aria-label="Close ATS Assistant" class="icon-button">
                        <x-icon name="close" class="size-4" />
                    </button>
                </div>
            </header>
            <div class="min-h-0 flex-1 overflow-y-auto p-3 sm:p-5">
                <p x-show="assistantLoading" role="status" class="text-sm">Loading assistant…</p>
                <div x-show="assistantError" class="space-y-2">
                    <p role="alert" x-text="assistantError" class="text-sm text-rose-700 dark:text-rose-300"></p>
                    <button type="button" class="btn-secondary text-xs" @click="openAssistant()">Try again</button>
                </div>
                <div x-html="assistantContent"></div>
            </div>
        </dialog>
    @endif

    <!-- Top Actionable Alert Strips (IntelloHire Style) -->
    <div class="space-y-2.5">
        <div x-show="!dismissWelcomeBanner" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-emerald-200 bg-gradient-to-r from-emerald-50 via-teal-50/70 to-white px-4 py-2.5 text-xs shadow-2xs">
            <div class="flex items-center gap-2.5 font-medium text-emerald-900">
                <span class="flex size-6 items-center justify-center rounded-full bg-emerald-500/15 text-emerald-700">✦</span>
                <span>Welcome to your upgraded <strong>OrbiTouch Workspace</strong> — built with your team’s familiar quick-actions, cards, and guided job workflow.</span>
            </div>
            <div class="flex items-center gap-2">
                @if($user->isSuperAdmin() || $user->hasPermission('jobs.create'))
                    <a href="{{ route('jobs.create') }}" class="rounded-lg bg-violet-600 px-3.5 py-1.5 text-xs font-semibold text-white shadow-2xs transition hover:bg-violet-700">
                        + Add New Job
                    </a>
                @endif
                <button type="button" @click="dismissWelcomeBanner = true" class="rounded-md px-2 py-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label="Dismiss banner">✕</button>
            </div>
        </div>

        @foreach($missingCommercialJobs as $mJob)
            @php
                $ctcPreview = $mJob->max_salary ? number_format(((float) $mJob->max_salary) / 100000, 2) : 'Not set';
            @endphp
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-violet-200/80 bg-white px-4 py-2.5 text-xs shadow-2xs">
                <div class="font-medium text-slate-700">
                    Missing/Pending commercial for job —
                    <a href="{{ route('jobs.show', $mJob) }}" class="font-bold text-slate-900 hover:text-violet-700">
                        {{ $mJob->title }} @ {{ $mJob->client?->company_name }} ({{ $mJob->job_code }})
                    </a>
                    <span class="text-slate-500">· CTC {{ $ctcPreview }} L</span>
                </div>
                <button type="button"
                        @click="commercialJob = {{ Js::from([
                            'id' => $mJob->id,
                            'title' => $mJob->title . ' @ ' . ($mJob->client?->company_name ?? ''),
                            'code' => $mJob->job_code,
                            'fee_percentage' => $mJob->client?->placement_fee_percentage ?: 8.33,
                            'replacement_days' => $mJob->client?->replacement_period_days ?: 90,
                            'payment_terms_days' => $mJob->client?->payment_terms_days ?: 30,
                        ]) }}"
                        class="rounded-lg bg-gradient-to-r from-violet-600 to-indigo-600 px-4 py-1.5 text-xs font-semibold text-white shadow-2xs transition hover:from-violet-700 hover:to-indigo-700">
                    Set Commercial
                </button>
            </div>
        @endforeach
    </div>

    <!-- Role-Scoped Quick-Navigation Action Tiles (Admin sees all 8; TL sees TL tiles; Recruiter sees ONLY working tiles) -->
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
        @if($user->isSuperAdmin())
            <a href="{{ route('admin.users') }}" class="action-tile group">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-violet-100 text-violet-700 transition group-hover:bg-violet-600 group-hover:text-white">
                    <x-icon name="users" class="size-4" />
                </span>
                <span class="truncate">Manage Team</span>
            </a>
        @endif

        @if($user->hasPermission('jobs.view'))
        <a href="{{ route('jobs.index') }}" class="action-tile group">
            <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-indigo-100 text-indigo-700 transition group-hover:bg-indigo-600 group-hover:text-white">
                <x-icon name="briefcase" class="size-4" />
            </span>
            <span class="truncate">{{ $user->isRecruiter() ? 'My Assigned Jobs' : 'Manage Job Openings' }}</span>
        </a>
        @endif

        @if($canViewCandidates)
        <a href="{{ route('candidates.index') }}" class="action-tile group">
            <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-emerald-100 text-emerald-700 transition group-hover:bg-emerald-600 group-hover:text-white">
                <x-icon name="document" class="size-4" />
            </span>
            <span class="truncate">Talent Pool</span>
        </a>
        @endif

        @if($canViewCandidates)
        <a href="{{ route('applications.index') }}" class="action-tile group">
            <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-amber-100 text-amber-700 transition group-hover:bg-amber-500 group-hover:text-white">
                <x-icon name="pipeline" class="size-4" />
            </span>
            <span class="truncate">Application Tracker</span>
        </a>
        @endif

        @if($canViewCandidates && $user->hasPermission('candidates.import'))
        <a href="{{ route('candidates.index', ['import' => 1]) }}" class="action-tile group">
            <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-sky-100 text-sky-700 transition group-hover:bg-sky-600 group-hover:text-white">
                <x-icon name="upload" class="size-4" />
            </span>
            <span class="truncate">Import Candidates</span>
        </a>
        @endif

        @if(($user->hasRole(['super_admin', 'manager', 'team_leader']) && $user->hasPermission('reports.view')) || ($user->isRecruiter() && $user->hasPermission('dashboard.recruiter')))
            <a href="{{ route('management.recruiter-performance') }}" class="action-tile group">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-fuchsia-100 text-fuchsia-700 transition group-hover:bg-fuchsia-600 group-hover:text-white">
                    <x-icon name="chart" class="size-4" />
                </span>
                <span class="truncate">{{ $user->isRecruiter() ? 'My Recruiter Report' : 'Recruiter Report' }}</span>
            </a>
        @endif

        @if($user->isSuperAdmin())
            <button type="button" @click="showKnowledgeModal = true" class="action-tile group text-left">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-teal-100 text-teal-700 transition group-hover:bg-teal-600 group-hover:text-white">
                    <x-icon name="bulb" class="size-4" />
                </span>
                <span class="truncate">Knowledge Center</span>
            </button>
        @endif

        <a href="{{ route('notifications.index') }}" class="action-tile group justify-between">
            <span class="flex min-w-0 items-center gap-3">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-rose-100 text-rose-700 transition group-hover:bg-rose-600 group-hover:text-white">
                    <x-icon name="bell" class="size-4" />
                </span>
                <span class="truncate">Alerts</span>
            </span>
            @if($unreadNotificationsCount ?? 0)
                <span class="rounded-full bg-rose-600 px-2 py-0.5 text-[11px] font-bold text-white">{{ $unreadNotificationsCount }}</span>
            @endif
        </a>
    </div>

    {{-- View As Selector Bar: ONLY for Super Admin & Team Leaders (their assigned recruiters only). --}}
    @if($authUser->isSuperAdmin())
        <form method="POST" action="{{ route('view-as.switch') }}" class="flex flex-wrap items-center gap-2.5">
            @csrf
            <select name="user_id" aria-label="Select employee to view portal as" class="h-9 min-w-56 rounded-lg border border-slate-300 bg-white px-3 text-xs font-medium text-slate-700 shadow-2xs">
                <option value="{{ $authUser->id }}">{{ $authUser->name }} (Admin — All Team)</option>
                @foreach($viewAsCandidates ?? [] as $candUser)
                    <option value="{{ $candUser->id }}" @selected(($viewingAsUser?->id ?? '') == $candUser->id)>
                        {{ $candUser->name }} ({{ $candUser->role?->name ?? 'Employee' }})
                    </option>
                @endforeach
            </select>
            <button type="submit" class="h-9 rounded-lg border border-emerald-500 bg-emerald-50/70 px-4 text-xs font-semibold text-emerald-700 transition hover:bg-emerald-600 hover:text-white">
                View As
            </button>
            @if($viewingAsUser)
                <span class="inline-flex items-center gap-2 rounded-full border border-violet-200 bg-violet-50 px-3 py-1 text-xs font-semibold text-violet-800">
                    Viewing as: {{ $viewingAsUser->name }}
                </span>
            @endif
        </form>
    @elseif($authUser->isTeamLeader())
        <form method="POST" action="{{ route('view-as.switch') }}" class="flex flex-wrap items-center gap-2.5">
            @csrf
            <select name="user_id" aria-label="Select assigned recruiter to view dashboard as" class="h-9 min-w-56 rounded-lg border border-slate-300 bg-white px-3 text-xs font-medium text-slate-700 shadow-2xs">
                <option value="{{ $authUser->id }}">{{ $authUser->name }} (Team Leader — My Team)</option>
                @foreach($viewAsCandidates ?? [] as $assignedRec)
                    <option value="{{ $assignedRec->id }}" @selected(($viewingAsUser?->id ?? '') == $assignedRec->id)>
                        {{ $assignedRec->name }} (Recruiter)
                    </option>
                @endforeach
            </select>
            <button type="submit" class="h-9 rounded-lg border border-emerald-500 bg-emerald-50/70 px-4 text-xs font-semibold text-emerald-700 transition hover:bg-emerald-600 hover:text-white">
                View As Recruiter
            </button>
            @if(($viewAsCandidates ?? collect())->isEmpty())
                <span class="text-xs text-slate-400">No recruiters assigned under you yet.</span>
            @endif
        </form>
    @endif

    <!-- Analytics Section: Date Filter + # CVs Sent Timeline + 6 KPI Cards -->
    <section class="panel p-4 sm:p-5">
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <form method="GET" action="{{ route('dashboard') }}" class="flex flex-wrap items-center gap-2">
                @if(!empty($filters['recruiter_id']))
                    <input type="hidden" name="recruiter_id" value="{{ $filters['recruiter_id'] }}">
                @endif
                <div class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs">
                    <x-icon name="calendar" class="size-3.5 text-violet-600" />
                    <span class="font-medium text-slate-600">Date Filter:</span>
                    <select name="period" onchange="this.form.submit()" class="bg-transparent font-semibold text-violet-700 outline-none">
                        @foreach($periodLabels as $pKey => $pLabel)
                            @if($pKey !== 'custom')
                                <option value="{{ $pKey }}" @selected($effectivePeriod === $pKey)>{{ $pLabel }}</option>
                            @endif
                        @endforeach
                    </select>
                    @if($effectivePeriod !== 'all')
                        <a href="{{ route('dashboard', array_filter(['period' => 'all', 'recruiter_id' => $filters['recruiter_id'] ?? null])) }}"
                           class="ml-1 text-slate-400 hover:text-slate-700" title="Show All Time">✕</a>
                    @endif
                </div>
            </form>

            <div class="flex items-center gap-3 text-xs text-slate-500">
                <button type="button" onclick="window.location.reload()" class="rounded-lg border border-slate-200 bg-white px-2.5 py-1 text-[11px] font-semibold text-slate-600 transition hover:border-violet-300 hover:text-violet-700" title="Refresh live counts">
                    ↻ Refresh
                </button>
                @if($canViewPipeline)
                    <a href="{{ route('pipeline.index') }}" class="font-semibold text-violet-700 hover:underline">Open Kanban Pipeline →</a>
                @endif
            </div>
        </div>

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-12">
            <!-- Left: # CVs Sent Timeline Bar Chart (Visible to all staff for their own scoped data) -->
            <div class="flex flex-col justify-between rounded-xl border border-slate-200/90 bg-white p-4 lg:col-span-5">
                <div class="flex items-center justify-between">
                    <h2 class="text-xs font-bold text-slate-700"># CVs Sent Timeline</h2>
                    <span class="rounded-full bg-sky-50 px-2.5 py-0.5 text-[11px] font-semibold text-sky-700">
                        {{ $cvsSentTimeline->sum('count') }} CVs Sent
                    </span>
                </div>

                @if($cvsSentTimeline->isEmpty())
                    <div class="flex h-56 flex-col items-center justify-center text-center">
                        <div class="mb-2 rounded-full bg-slate-100 p-3 text-slate-400">
                            <x-icon name="chart" class="size-6" />
                        </div>
                        <p class="text-xs font-semibold text-slate-600">No CVs submitted in {{ strtolower($currentPeriodLabel) }}</p>
                        <p class="mt-1 text-[11px] text-slate-400">Submit candidate profiles to clients to see daily timeline bars here.</p>
                    </div>
                @else
                    @php
                        $midScale = $maxTimelineCount > 1 ? (int) ceil($maxTimelineCount / 2) : null;
                    @endphp
                    <div class="mt-5 flex items-stretch gap-2">
                        {{-- Y-Axis Scale --}}
                        <div class="flex h-48 flex-col justify-between pb-1 text-right text-[10px] font-semibold text-slate-400 tabular-nums">
                            <span>{{ $maxTimelineCount }}</span>
                            @if($midScale && $midScale < $maxTimelineCount)
                                <span>{{ $midScale }}</span>
                            @endif
                            <span>0</span>
                        </div>

                        {{-- Proportional Bar Plot Area --}}
                        <div class="relative flex h-48 flex-1 items-end justify-around gap-2 border-b border-l border-slate-200 px-3 pb-0.5">
                            <div class="pointer-events-none absolute inset-x-0 top-0 border-t border-dashed border-slate-100"></div>
                            <div class="pointer-events-none absolute inset-x-0 top-1/2 border-t border-dashed border-slate-100"></div>

                            @foreach($cvsSentTimeline as $point)
                                @php
                                    $barPx = max(10, (int) round(($point['count'] / $maxTimelineCount) * 156));
                                @endphp
                                <div class="group relative z-10 flex flex-1 flex-col items-center justify-end" title="{{ $point['label'] }}: {{ $point['count'] }} CV(s)">
                                    <span class="mb-1 text-[11px] font-bold text-slate-700 tabular-nums">{{ $point['count'] }}</span>
                                    <div class="w-full max-w-14 rounded-t-md bg-gradient-to-t from-sky-600 to-sky-400 shadow-2xs transition-all group-hover:from-violet-600 group-hover:to-indigo-500"
                                         style="height: {{ $barPx }}px"></div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                    <div class="mt-2 flex items-center justify-around gap-1 pl-6 text-[10px] font-medium text-slate-500">
                        @foreach($cvsSentTimeline as $point)
                            <span class="truncate text-center">{{ count($cvsSentTimeline) <= 4 ? $point['label'] : $point['short_label'] }}</span>
                        @endforeach
                    </div>
                    <p class="mt-1 text-center text-[10px] font-semibold text-slate-400">Sent Time</p>
                @endif
            </div>

            <!-- Right: 6 IntelloHire KPI Cards (2x3 Grid — All visible & clickable for recruiters/TLs/admins) -->
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3 lg:col-span-7">
                <button type="button" @click="openKpiModal('open_leads', 'Open Leads', 'Fresh sourced / lead candidates')" class="flex flex-col justify-between rounded-xl border border-slate-200/90 bg-white p-5 text-left transition hover:-translate-y-0.5 hover:border-violet-300 hover:shadow-md">
                    <div class="flex w-full items-center justify-between text-xs font-semibold text-slate-600">
                        <span># Open Leads</span>
                        <span class="size-2 rounded-full bg-violet-500"></span>
                    </div>
                    <div class="my-5 w-full text-center text-4xl font-bold tracking-tight text-slate-900 tabular-nums">{{ number_format($homeKpis['open_leads']) }}</div>
                    <div class="w-full text-center text-[11px] text-slate-400">Fresh sourced leads · Click to view</div>
                </button>

                <button type="button" @click="openKpiModal('in_pipeline', 'In Pipeline', 'Active screening & interview rounds')" class="flex flex-col justify-between rounded-xl border border-slate-200/90 bg-white p-5 text-left transition hover:-translate-y-0.5 hover:border-indigo-300 hover:shadow-md">
                    <div class="flex w-full items-center justify-between text-xs font-semibold text-slate-600">
                        <span>In Pipeline</span>
                        <span class="size-2 rounded-full bg-indigo-500"></span>
                    </div>
                    <div class="my-5 w-full text-center text-4xl font-bold tracking-tight text-slate-900 tabular-nums">{{ number_format($homeKpis['in_pipeline']) }}</div>
                    <div class="w-full text-center text-[11px] text-slate-400">Active screening &amp; rounds · Click to view</div>
                </button>

                <button type="button" @click="openKpiModal('internal_screening', 'Internal Screening', 'Screened & progressed candidates')" class="flex flex-col justify-between rounded-xl border border-slate-200/90 bg-white p-5 text-left transition hover:-translate-y-0.5 hover:border-emerald-300 hover:shadow-md">
                    <div class="flex w-full items-center justify-between text-xs font-semibold text-slate-600">
                        <span>Internal Screening</span>
                        <span class="size-2 rounded-full bg-emerald-500"></span>
                    </div>
                    <div class="my-5 w-full text-center text-4xl font-bold tracking-tight text-slate-900 tabular-nums">{{ $homeKpis['internal_screening_pct'] }}%</div>
                    <div class="w-full text-center text-[11px] text-slate-400">Screened progression rate · Click to view</div>
                </button>

                <div class="flex flex-col justify-between rounded-xl border border-slate-200/90 bg-white p-5">
                    <div class="flex w-full items-center justify-between text-xs font-semibold text-slate-600">
                        <span>Client Acceptance %</span>
                        <span class="size-2 rounded-full bg-amber-500"></span>
                    </div>
                    <div class="my-5 w-full text-center text-4xl font-bold tracking-tight text-slate-900 tabular-nums">{{ $homeKpis['client_acceptance_pct'] }}%</div>
                    <div class="w-full text-center text-[11px] text-slate-400">Shortlisted vs submitted</div>
                </div>

                <button type="button" @click="openKpiModal('offered', 'Offered Candidates', 'Offers released, accepted & joining pending')" class="flex flex-col justify-between rounded-xl border border-slate-200/90 bg-white p-5 text-left transition hover:-translate-y-0.5 hover:border-sky-300 hover:shadow-md">
                    <div class="flex w-full items-center justify-between text-xs font-semibold text-slate-600">
                        <span># Offered Candidates</span>
                        <span class="size-2 rounded-full bg-sky-500"></span>
                    </div>
                    <div class="my-5 w-full text-center text-4xl font-bold tracking-tight text-slate-900 tabular-nums">{{ number_format($homeKpis['offered_candidates']) }}</div>
                    <div class="w-full text-center text-[11px] text-slate-400">Offers released &amp; accepted · Click to view</div>
                </button>

                <button type="button" @click="openKpiModal('joinings', 'Joined Candidates', 'Confirmed onboardings')" class="flex flex-col justify-between rounded-xl border border-slate-200/90 bg-white p-5 text-left transition hover:-translate-y-0.5 hover:border-teal-300 hover:shadow-md">
                    <div class="flex w-full items-center justify-between text-xs font-semibold text-slate-600">
                        <span># Joinings</span>
                        <span class="size-2 rounded-full bg-teal-500"></span>
                    </div>
                    <div class="my-5 w-full text-center text-4xl font-bold tracking-tight text-emerald-700 tabular-nums">{{ number_format($homeKpis['joinings']) }}</div>
                    <div class="w-full text-center text-[11px] text-slate-400">Confirmed onboardings · Click to view</div>
                </button>
            </div>
        </div>
    </section>

    {{-- Interactive KPI Candidates Breakdown Modal (Recruiter / TL / Admin sees exact candidates in Open Leads, In Pipeline, etc.) --}}
    <div x-show="kpiModal !== null" x-cloak role="dialog" aria-modal="true" @keydown.escape.window="kpiModal = null" class="dialog-backdrop">
        <template x-if="kpiModal">
            <div @click.away="kpiModal = null" class="flex max-h-[85vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b border-slate-200 px-5 py-3.5">
                    <div>
                        <h3 class="text-sm font-bold text-slate-900" x-text="kpiModal.title + ' (' + kpiModal.items.length + ')'"></h3>
                        <p class="text-[11px] text-slate-500" x-text="kpiModal.subtitle"></p>
                    </div>
                    <button type="button" @click="kpiModal = null" class="icon-button" aria-label="Close">✕</button>
                </div>
                <div class="flex-1 overflow-y-auto p-4 text-xs">
                    <div x-show="kpiModal.items.length === 0" class="py-10 text-center text-slate-400">
                        No candidates in this bucket for the selected period.
                    </div>
                    <div x-show="kpiModal.items.length > 0" class="divide-y divide-slate-100">
                        <template x-for="item in kpiModal.items" :key="item.app_id">
                            <div class="flex flex-wrap items-center justify-between gap-2 py-2.5">
                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-bold text-slate-900" x-text="item.candidate_name"></span>
                                        <span class="rounded-full bg-violet-50 px-2 py-0.5 text-[10px] font-bold text-violet-700" x-text="item.stage_label"></span>
                                    </div>
                                    <div class="mt-0.5 text-[11px] text-slate-500">
                                        <span x-text="item.phone ? '📞 ' + item.phone + ' · ' : ''"></span>
                                        <span class="font-medium text-slate-700" x-text="item.job_title"></span>
                                        <span x-show="item.client_name" x-text="' @ ' + item.client_name"></span>
                                    </div>
                                    <div class="mt-0.5 text-[10px] text-slate-400" x-text="'Recruiter: ' + item.recruiter_name + (item.updated_label ? ' · Updated ' + item.updated_label : '')"></div>
                                </div>
                                <a :href="item.job_url" class="shrink-0 rounded-lg border border-violet-300 bg-violet-50 px-2.5 py-1 text-[11px] font-bold text-violet-700 transition hover:bg-violet-600 hover:text-white">
                                    Open Job →
                                </a>
                            </div>
                        </template>
                    </div>
                </div>
            </div>
        </template>
    </div>

    @if($user->hasPermission('interviews.schedule'))
    <!-- Scheduled Calls / Interviews Section (Screenshot 2) -->
    <section class="panel overflow-hidden">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 bg-slate-50/70 px-4 py-3 sm:px-5">
            <form method="GET" action="{{ route('dashboard') }}" class="flex flex-wrap items-center gap-2 text-xs">
                <input type="hidden" name="period" value="{{ $effectivePeriod }}">
                @if(!empty($filters['recruiter_id']))
                    <input type="hidden" name="recruiter_id" value="{{ $filters['recruiter_id'] }}">
                @endif

                <select name="call_recruiter_id" onchange="this.form.submit()" class="h-8 rounded-lg border border-slate-200 bg-white px-2.5 text-xs font-medium text-slate-700">
                    <option value="">Recruiter: All</option>
                    @foreach($recruiters as $rec)
                        <option value="{{ $rec->id }}" @selected(($filters['call_recruiter_id'] ?? '') == $rec->id)>{{ $rec->name }}</option>
                    @endforeach
                </select>

                <select name="call_client_id" onchange="this.form.submit()" class="h-8 rounded-lg border border-slate-200 bg-white px-2.5 text-xs font-medium text-slate-700">
                    <option value="">Client: All</option>
                    @foreach($clients as $cl)
                        <option value="{{ $cl->id }}" @selected(($filters['call_client_id'] ?? '') == $cl->id)>{{ $cl->company_name }}</option>
                    @endforeach
                </select>

                <input type="date" name="call_date" value="{{ $filters['call_date'] ?? '' }}" onchange="this.form.submit()" aria-label="Filter calls by date" class="h-8 rounded-lg border border-slate-200 bg-white px-2.5 text-xs font-medium text-slate-700">

                <select name="call_type" onchange="this.form.submit()" class="h-8 rounded-lg border border-slate-200 bg-white px-2.5 text-xs font-medium text-slate-700">
                    <option value="">Interview Type: All</option>
                    <option value="virtual" @selected(($filters['call_type'] ?? '') === 'virtual')>Virtual</option>
                    <option value="f2f" @selected(($filters['call_type'] ?? '') === 'f2f')>F2F (In-Person)</option>
                    <option value="telephonic" @selected(($filters['call_type'] ?? '') === 'telephonic')>Telephonic</option>
                </select>

                @if(!empty($filters['call_recruiter_id']) || !empty($filters['call_client_id']) || !empty($filters['call_date']) || !empty($filters['call_type']))
                    <a href="{{ route('dashboard', array_filter(['period' => $effectivePeriod, 'recruiter_id' => $filters['recruiter_id'] ?? null])) }}"
                       class="rounded-md px-2 py-1 text-xs font-semibold text-rose-600 hover:bg-rose-50">Clear</a>
                @endif
            </form>

            <a href="{{ route('interviews.index') }}" class="text-xs font-semibold text-violet-700 hover:underline">Manage All Interviews →</a>
        </div>

        <div class="px-4 py-3 sm:px-5">
            <h2 class="text-sm font-bold text-slate-800">Scheduled Calls</h2>
        </div>

        <div class="max-h-96 overflow-auto border-t border-slate-100">
            <table class="w-full text-left text-xs">
                <thead class="sticky top-0 bg-sky-50/90 text-[11px] font-semibold text-sky-900 backdrop-blur-xs">
                    <tr>
                        <th class="px-4 py-2.5">Candidate Name</th>
                        <th class="px-3 py-2.5">Phone</th>
                        <th class="px-3 py-2.5">Job</th>
                        <th class="px-3 py-2.5 text-right">CTC Min (Lakhs)</th>
                        <th class="px-3 py-2.5 text-right">CTC Max (Lakhs)</th>
                        <th class="px-3 py-2.5">Stage</th>
                        <th class="px-3 py-2.5">Interview Mode</th>
                        <th class="px-3 py-2.5">Interview Type</th>
                        <th class="px-3 py-2.5">Scheduled At</th>
                        <th class="px-3 py-2.5">Client</th>
                        <th class="px-4 py-2.5">Recruiter</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 tabular-nums">
                    @forelse($scheduledCalls as $call)
                        @php
                            $minLakhs = $call->jobRequirement?->min_salary ? round(((float) $call->jobRequirement->min_salary) / 100000, 1) : '—';
                            $maxLakhs = $call->jobRequirement?->max_salary ? round(((float) $call->jobRequirement->max_salary) / 100000, 1) : '—';
                            $typeLabel = match ($call->mode) {
                                'face_to_face' => 'F2F',
                                'telephonic' => 'Telephonic',
                                default => 'Virtual',
                            };
                            $scheduledDt = $call->interview_date
                                ? \Illuminate\Support\Carbon::parse($call->interview_date->format('Y-m-d').' '.($call->interview_time ?: '10:00'))->format('D, M j, Y, g:i A')
                                : '—';
                        @endphp
                        <tr class="hover:bg-violet-50/40">
                            <td class="px-4 py-2.5 font-semibold whitespace-nowrap">
                                @if($call->candidate)
                                    <a href="{{ route('candidates.show', $call->candidate) }}" class="text-sky-700 hover:text-violet-700 hover:underline">
                                        {{ strtoupper($call->candidate->full_name) }}
                                    </a>
                                @else
                                    <span class="text-slate-500">—</span>
                                @endif
                            </td>
                            <td class="px-3 py-2.5 whitespace-nowrap text-slate-700">{{ $call->candidate?->mobile_number ?? '—' }}</td>
                            <td class="px-3 py-2.5 font-medium text-slate-800">
                                @if($call->jobRequirement)
                                    <a href="{{ route('jobs.show', $call->jobRequirement) }}" class="hover:text-violet-700 hover:underline">
                                        {{ $call->jobRequirement->title }} @ {{ $call->client?->company_name }}
                                    </a>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="px-3 py-2.5 text-right font-semibold text-slate-700">{{ $minLakhs }}</td>
                            <td class="px-3 py-2.5 text-right font-semibold text-slate-700">{{ $maxLakhs }}</td>
                            <td class="px-3 py-2.5 whitespace-nowrap">
                                <span class="rounded bg-violet-50 px-2 py-0.5 text-[11px] font-semibold text-violet-800">
                                    Round - {{ $call->round_number }}
                                </span>
                            </td>
                            <td class="px-3 py-2.5 whitespace-nowrap font-medium text-slate-600 uppercase">INTERVIEW</td>
                            <td class="px-3 py-2.5 whitespace-nowrap">
                                <span class="rounded-full px-2 py-0.5 text-[11px] font-semibold {{ $typeLabel === 'F2F' ? 'bg-amber-100 text-amber-800' : 'bg-emerald-100 text-emerald-800' }}">
                                    {{ $typeLabel }}
                                </span>
                            </td>
                            <td class="px-3 py-2.5 whitespace-nowrap text-slate-700">{{ $scheduledDt }}</td>
                            <td class="px-3 py-2.5 whitespace-nowrap">
                                @if($call->client)
                                    <a href="{{ route('clients.show', $call->client) }}" class="font-medium text-sky-700 hover:underline">{{ $call->client->company_name }}</a>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="px-4 py-2.5 whitespace-nowrap font-medium text-sky-700">
                                {{ $call->candidateApplication?->recruiter?->name ?? 'Unassigned' }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="11" class="px-4 py-8 text-center text-xs text-slate-400">
                                No scheduled interviews/calls match the selected filters.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
    @endif

    @if($user->hasPermission('jobs.view'))
    <!-- Active Jobs Pipeline Table (Screenshot 3) -->
    <section class="panel overflow-hidden">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-4 py-3.5 sm:px-5">
            <div class="flex items-center gap-2.5">
                <h2 class="text-base font-bold text-slate-900">Active Jobs ({{ $activeJobs->total() }})</h2>
                <a href="{{ route('jobs.index') }}" class="rounded-md bg-violet-50 px-2.5 py-1 text-xs font-semibold text-violet-700 hover:bg-violet-100">
                    Card View →
                </a>
            </div>

            <form method="GET" action="{{ route('dashboard') }}" class="flex items-center gap-2 text-xs">
                <input type="hidden" name="period" value="{{ $effectivePeriod }}">
                @if(!empty($filters['recruiter_id']))
                    <input type="hidden" name="recruiter_id" value="{{ $filters['recruiter_id'] }}">
                @endif
                <label class="text-slate-500">Sort:</label>
                <select name="job_sort" onchange="this.form.submit()" class="h-8 rounded-lg border border-slate-200 bg-white px-2.5 text-xs font-semibold text-slate-700">
                    <option value="recent" @selected(($filters['job_sort'] ?? 'recent') === 'recent')>Sort by recent</option>
                    <option value="leads" @selected(($filters['job_sort'] ?? '') === 'leads')>Most leads</option>
                    <option value="inprocess" @selected(($filters['job_sort'] ?? '') === 'inprocess')>Most in-process</option>
                </select>
            </form>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="border-b border-slate-200 bg-slate-50/80 text-[11px] font-bold text-slate-600">
                    <tr>
                        <th class="w-[34%] px-5 py-3">Job</th>
                        <th class="w-[22%] border-l border-slate-100 px-5 py-3 text-center">Target</th>
                        <th class="w-[44%] border-l border-slate-100 px-5 py-3">Pipeline</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 tabular-nums">
                    @forelse($activeJobs as $aj)
                        <tr class="transition-colors hover:bg-violet-50/30">
                            <td class="px-5 py-3.5">
                                <a href="{{ route('jobs.show', $aj) }}" class="text-xs font-bold text-slate-900 hover:text-violet-700">
                                    {{ $aj->title }}<span class="text-violet-700">@</span>{{ $aj->job_code }}
                                </a>
                                <div class="mt-0.5 text-[11px] font-medium text-slate-500">{{ $aj->client?->company_name }}</div>
                                <div class="mt-2">
                                    <a href="{{ route('jobs.show', $aj) }}"
                                       class="inline-flex items-center justify-center rounded-md border border-violet-500 px-4 py-1 text-[11px] font-semibold text-violet-700 transition hover:bg-violet-600 hover:text-white">
                                        View Candidate(s)
                                    </a>
                                </div>
                            </td>

                            <td class="border-l border-slate-100 px-5 py-3.5 text-center">
                                @if(($aj->target_submissions_sum ?? 0) > 0)
                                    <span class="inline-flex flex-col items-center">
                                        <span class="font-bold text-slate-800">{{ (int) $aj->target_submissions_sum }} CVs Target</span>
                                        <span class="text-[11px] text-slate-500">{{ $aj->active_assignments_count }} recruiter(s) assigned</span>
                                    </span>
                                @else
                                    <span class="text-[11px] font-medium text-slate-400">No target assigned</span>
                                @endif
                            </td>

                            <td class="border-l border-slate-100 px-5 py-3.5">
                                <div class="grid grid-cols-4 gap-2 text-center">
                                    @if($canViewCandidates)
                                    <a href="{{ route('applications.index', ['job_id' => $aj->id, 'stage' => 'sourced']) }}" class="rounded-lg py-1.5 transition hover:bg-slate-100">
                                        <div class="text-base font-bold text-slate-900">{{ $aj->leads_count }}</div>
                                        <div class="text-[10px] font-bold tracking-wide text-slate-500 uppercase">LEADS</div>
                                    </a>
                                    <a href="{{ route('applications.index', ['job_id' => $aj->id]) }}" class="rounded-lg py-1.5 transition hover:bg-slate-100">
                                        <div class="text-base font-bold text-indigo-700">{{ $aj->inprocess_count }}</div>
                                        <div class="text-[10px] font-bold tracking-wide text-slate-500 uppercase">INPROCESS</div>
                                    </a>
                                    @endif
                                    @if($user->hasPermission('offers.manage'))
                                    <a href="{{ route('offers.index', ['job_id' => $aj->id]) }}" class="rounded-lg py-1.5 transition hover:bg-slate-100">
                                        <div class="text-base font-bold text-sky-700">{{ $aj->offered_count }}</div>
                                        <div class="text-[10px] font-bold tracking-wide text-slate-500 uppercase">OFFERED</div>
                                    </a>
                                    @endif
                                    @if($user->hasPermission('joinings.manage'))
                                    <a href="{{ route('joinings.index', ['job_id' => $aj->id]) }}" class="rounded-lg py-1.5 transition hover:bg-slate-100">
                                        <div class="text-base font-bold text-emerald-700">{{ $user->isRecruiter() ? $aj->visible_joined_count : $aj->joined_count }}</div>
                                        <div class="text-[10px] font-bold tracking-wide text-slate-500 uppercase">JOINED</div>
                                    </a>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3" class="px-5 py-10 text-center text-xs text-slate-400">
                                No active jobs found. Click <a href="{{ route('jobs.create') }}" class="font-semibold text-violet-700 underline">+ Add New Job</a> to publish your first opening.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($activeJobs->hasPages())
            <div class="border-t border-slate-100 px-5 py-3">
                {{ $activeJobs->links() }}
            </div>
        @endif
    </section>
    @endif

    @if($user->hasPermission('offers.manage'))
    <!-- Recently Offered Candidates Strip (Screenshot 3 Bottom) -->
    <section class="panel p-4 sm:p-5">
        <div class="mb-3.5 flex items-center justify-between">
            <h2 class="text-sm font-bold text-slate-900">Recently Offered Candidates</h2>
            <a href="{{ route('offers.index') }}" class="text-xs font-semibold text-sky-700 hover:text-violet-700 hover:underline">View All →</a>
        </div>

        @if($recentlyOffered->isEmpty())
            <p class="py-4 text-center text-xs text-slate-400">Recently offered & joined candidates will appear here.</p>
        @else
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
                @foreach($recentlyOffered->take(5) as $off)
                    @php
                        $joiningRec = $user->hasPermission('joinings.manage') ? $off->candidateApplication?->joiningRecord : null;
                        $isJoined = $joiningRec && in_array($joiningRec->status, ['joined', 'placement_completed'], true);
                        $statusBadge = $isJoined ? 'Joined' : ucwords(str_replace('_', ' ', $off->status));
                        $joinDateFormatted = ($joiningRec?->actual_joining_date ?? $off->expected_joining_date)?->format('jS M, Y') ?? 'TBD';
                        $salaryNumeric = (float) ($off->negotiated_salary ?: $off->offered_salary ?: 0);
                        $salaryLakhs = $salaryNumeric > 0 ? '₹'.number_format($salaryNumeric / 100000, 2).' L/Year' : '';
                    @endphp
                    <div class="rounded-xl border border-slate-200/90 bg-slate-50/40 p-3.5 transition hover:border-violet-300 hover:bg-white hover:shadow-xs">
                        <div class="truncate text-xs font-bold text-slate-900">
                            {{ $off->candidate?->full_name ?? 'Candidate' }} -
                            <span class="{{ $isJoined ? 'text-emerald-700' : 'text-violet-700' }}">{{ $statusBadge }}</span>
                        </div>
                        <div class="mt-1.5 text-[11px] font-medium text-slate-600">Joining date: {{ $joinDateFormatted }}</div>
                        <div class="mt-1 line-clamp-2 text-[11px] text-slate-500">
                            {{ $off->jobRequirement?->title }} @ {{ $off->client?->company_name }}
                            @if($salaryLakhs) with {{ $salaryLakhs }} @endif
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>
    @endif

    <!-- Quick Set Commercial Modal -->
    <div x-show="commercialJob !== null" x-cloak role="dialog" aria-modal="true" @keydown.escape.window="commercialJob = null" class="dialog-backdrop">
        <template x-if="commercialJob">
            <div @click.away="commercialJob = null" class="w-full max-w-lg rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl">
                <div class="flex items-center justify-between border-b border-slate-200 pb-3">
                    <div>
                        <h3 class="text-sm font-bold text-slate-900">Set Commercial Terms</h3>
                        <p class="mt-0.5 text-xs text-slate-500" x-text="commercialJob.title + ' (' + commercialJob.code + ')'"></p>
                    </div>
                    <button type="button" @click="commercialJob = null" class="icon-button">✕</button>
                </div>

                <form method="POST" :action="'{{ url('/jobs') }}/' + commercialJob.id + '/commercial'" class="mt-4 space-y-3.5 text-xs">
                    @csrf
                    <input type="hidden" name="commercial_type" value="percentage">
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Placement Fee (%)</label>
                            <input type="number" step="0.01" min="0" max="100" name="placement_fee_percentage" x-model="commercialJob.fee_percentage" required class="field">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Replacement Days</label>
                            <input type="number" min="0" max="365" name="replacement_period_days" x-model="commercialJob.replacement_days" required class="field">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Payment Terms (Days)</label>
                            <input type="number" min="0" max="365" name="payment_terms_days" x-model="commercialJob.payment_terms_days" required class="field">
                        </div>
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold text-slate-700">Commercial Notes (Optional)</label>
                        <input type="text" name="commercial_notes" placeholder="e.g. 8.33% of Annual CTC + GST, 90 days free replacement" class="field">
                    </div>
                    <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
                        <button type="button" @click="commercialJob = null" class="btn-secondary">Cancel</button>
                        <button type="submit" class="btn-primary">Save Commercial</button>
                    </div>
                </form>
            </div>
        </template>
    </div>

    @if($user->isSuperAdmin())
    {{-- Knowledge Center Modal (Super Admin Only) --}}
    <div x-show="showKnowledgeModal" x-cloak role="dialog" aria-modal="true" @keydown.escape.window="showKnowledgeModal = false" class="dialog-backdrop">
        <div @click.away="showKnowledgeModal = false" class="w-full max-w-2xl rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl">
            <div class="flex items-center justify-between border-b border-slate-200 pb-3">
                <div>
                    <h3 class="text-base font-bold text-slate-900">OrbiTouch Knowledge Center & Quick Guide</h3>
                    <p class="text-xs text-slate-500">Standard recruitment workflows, shortcuts & templates for your team.</p>
                </div>
                <button type="button" @click="showKnowledgeModal = false" class="icon-button">✕</button>
            </div>
            <div class="mt-4 grid grid-cols-1 gap-3 text-xs sm:grid-cols-2">
                <div class="rounded-xl border border-violet-100 bg-violet-50/50 p-3.5">
                    <div class="font-bold text-violet-900">1. Add & Assign Job Openings</div>
                    <p class="mt-1 text-slate-600">Open <strong>Manage Job Openings → + Add new Job</strong> to follow the 9-step guided flow (Client, Role, Screening Questions, Rounds, Assign Team, HR POC, Commercial).</p>
                </div>
                <div class="rounded-xl border border-emerald-100 bg-emerald-50/50 p-3.5">
                    <div class="font-bold text-emerald-900">2. Assign All or Specific Recruiters</div>
                    <p class="mt-1 text-slate-600">Click the green <strong>Assign Team</strong> bar on any job card to assign <em>All Recruiters</em> in one click or pick specific recruiters.</p>
                </div>
                <div class="rounded-xl border border-sky-100 bg-sky-50/50 p-3.5">
                    <div class="font-bold text-sky-900">3. Fast Global Search (`Ctrl + K`)</div>
                    <p class="mt-1 text-slate-600">Press <kbd class="rounded border bg-white px-1.5 py-0.5 font-mono">Ctrl + K</kbd> anywhere to find candidates by mobile number, name, skill, or job code.</p>
                </div>
                <div class="rounded-xl border border-amber-100 bg-amber-50/50 p-3.5">
                    <div class="font-bold text-amber-900">4. Bulk CSV Import & Deduplication</div>
                    <p class="mt-1 text-slate-600">Use <strong>Import Candidates</strong> to upload bulk Excel/CSV sheets — duplicate phone numbers and emails are automatically flagged.</p>
                </div>
            </div>
            <div class="mt-4 flex flex-wrap justify-between gap-2 border-t border-slate-100 pt-3">
                @if($user->isSuperAdmin())
                    <a href="{{ route('admin.email-templates') }}" class="btn-secondary text-xs">Manage Email Templates</a>
                @else
                    <span></span>
                @endif
                <button type="button" @click="showKnowledgeModal = false" class="btn-primary text-xs">Got it</button>
            </div>
        </div>
    </div>
    @endif
</div>
@endsection
