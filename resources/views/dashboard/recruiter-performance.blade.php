@extends('layouts.app')
@section('title', !empty($isSelfRecruiter) ? 'My Recruiter Report' : 'Recruiter Report')
@section('hide_page_header', true)

@section('content')
@php
    $isSelfRecruiter = (bool) ($isSelfRecruiter ?? false);
    $periodLabels = [
        'all' => 'All time',
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        'this_week' => 'This week',
        'this_month' => 'This month',
        'last_30_days' => 'Last 30 days',
    ];
    $currentPeriodLabel = $periodLabels[$period] ?? 'All time';
    $circumference = 2 * pi() * 72; // r = 72 for main donut
    $sourceCircumference = 2 * pi() * 72;
    $workSummary = $workSummary ?? [
        'total_worked' => 0, 'shared_with_client' => 0, 'not_shared' => 0,
        'in_process' => 0, 'offered' => 0, 'joined' => 0, 'rejected' => 0,
    ];
    $jobShareSummary = $jobShareSummary ?? collect();
    $workedCandidates = $workedCandidates ?? [];
    $reportTabs = $isSelfRecruiter
        ? ['recruiter' => 'My Recruiter Report', 'interview' => 'Interview Journey', 'funnel' => 'Funnel Report']
        : ['recruiter' => 'Recruiter Report', 'interview' => 'Interview Journey', 'revenue' => 'Revenue Report', 'funnel' => 'Funnel Report'];
    $canExportReports = (bool) ((\App\Services\RecruitmentAccess::effectiveUser() ?? auth()->user())?->hasPermission('reports.export'));
@endphp

<div x-data="{
    hoveredRecruiterId: null,
    showDonutTooltip: false,
    candidateFilter: 'all',
    candidateSearch: '',
    candidates: @js($workedCandidates),
    filteredCandidates() {
        const q = (this.candidateSearch || '').trim().toLowerCase();
        return this.candidates.filter(c => {
            if (this.candidateFilter === 'shared' && !c.is_shared) return false;
            if (this.candidateFilter === 'not_shared' && !c.is_not_shared) return false;
            if (this.candidateFilter === 'in_process' && !c.is_in_process) return false;
            if (this.candidateFilter === 'offered' && !c.is_offered) return false;
            if (this.candidateFilter === 'joined' && !c.is_joined) return false;
            if (this.candidateFilter === 'rejected' && !c.is_rejected) return false;
            if (q) {
                const hay = (c.candidate_name + ' ' + c.phone + ' ' + c.job_title + ' ' + c.job_code + ' ' + c.client_name + ' ' + c.stage_label).toLowerCase();
                if (!hay.includes(q)) return false;
            }
            return true;
        });
    },
    jumpToFilter(filterKey) {
        this.candidateFilter = filterKey;
        this.$nextTick(() => {
            document.getElementById('worked-candidates-section')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    }
}" class="space-y-4">

    <!-- Report Tabs + Export -->
    <div class="flex flex-wrap items-center justify-between gap-3 rounded-t-xl border-b border-slate-200 bg-white px-4 pt-2 shadow-2xs">
        <div class="flex flex-wrap items-center gap-1 text-xs font-semibold">
            @foreach($reportTabs as $tKey => $tLabel)
                <a href="{{ route('management.recruiter-performance', array_merge($filters, ['tab' => $tKey])) }}"
                   class="border-b-2 px-4 py-3 transition {{ $activeTab === $tKey ? 'border-sky-600 text-sky-700 font-bold' : 'border-transparent text-slate-600 hover:text-violet-700' }}">
                    {{ $tLabel }}
                </a>
            @endforeach
        </div>

        <div class="mb-1 flex items-center gap-2">
            @if($isSelfRecruiter)
                <span class="rounded-full bg-violet-50 px-3 py-1 text-[11px] font-bold text-violet-800 ring-1 ring-violet-200">
                    👤 {{ $reportOwnerName ?? auth()->user()?->name }}
                </span>
            @endif
            @if($canExportReports)
                <a href="{{ route('reports.export', ['report_type' => 'daily_recruiter_activity']) }}"
                   class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs font-semibold text-slate-700 transition hover:border-violet-300 hover:bg-violet-50 hover:text-violet-800"
                   title="Download Recruiter Report CSV">
                    <x-icon name="upload" class="size-3.5 rotate-180" />
                    <span>Export CSV</span>
                </a>
            @endif
        </div>
    </div>

    <!-- Filter Pills Bar -->
    <form method="GET" action="{{ route('management.recruiter-performance') }}" class="flex flex-wrap items-center gap-2.5 text-xs">
        <input type="hidden" name="tab" value="{{ $activeTab }}">

        @if(!$isSelfRecruiter)
            <select name="team_lead_id" onchange="this.form.submit()" class="h-9 rounded-lg border border-slate-200 bg-white px-3 font-medium text-slate-700 shadow-2xs">
                <option value="">Team Lead: All</option>
                @foreach($teamLeads as $tl)
                    <option value="{{ $tl->id }}" @selected(($filters['team_lead_id'] ?? '') == $tl->id)>{{ $tl->name }}</option>
                @endforeach
            </select>

            <select name="recruiter_id" onchange="this.form.submit()" class="h-9 rounded-lg border border-slate-200 bg-white px-3 font-medium text-slate-700 shadow-2xs">
                <option value="">Recruiter: All</option>
                @foreach($allRecruiters as $rec)
                    <option value="{{ $rec->id }}" @selected(($filters['recruiter_id'] ?? '') == $rec->id)>{{ $rec->name }}</option>
                @endforeach
            </select>
        @endif

        <select name="job_id" onchange="this.form.submit()" class="h-9 max-w-56 rounded-lg border border-slate-200 bg-white px-3 font-medium text-slate-700 shadow-2xs">
            <option value="">Job: All</option>
            @foreach($allJobs as $jb)
                <option value="{{ $jb->id }}" @selected(($filters['job_id'] ?? '') == $jb->id)>{{ $jb->title }} ({{ $jb->job_code }})</option>
            @endforeach
        </select>

        <select name="client_id" onchange="this.form.submit()" class="h-9 max-w-52 rounded-lg border border-slate-200 bg-white px-3 font-medium text-slate-700 shadow-2xs">
            <option value="">Company: All</option>
            @foreach($allClients as $cl)
                <option value="{{ $cl->id }}" @selected(($filters['client_id'] ?? '') == $cl->id)>{{ $cl->company_name }}</option>
            @endforeach
        </select>

        <div class="inline-flex h-9 items-center gap-2 rounded-lg border border-sky-200 bg-white px-3 shadow-2xs">
            <x-icon name="calendar" class="size-3.5 text-sky-600" />
            <span class="text-slate-500">Date Range:</span>
            <select name="period" onchange="this.form.submit()" class="bg-transparent font-bold text-sky-700 outline-none">
                @foreach($periodLabels as $pKey => $pLabel)
                    <option value="{{ $pKey }}" @selected($period === $pKey)>{{ $pLabel }}</option>
                @endforeach
            </select>
            @if($period !== 'all')
                <a href="{{ route('management.recruiter-performance', array_merge($filters, ['tab' => $activeTab, 'period' => 'all'])) }}" class="text-slate-400 hover:text-slate-700" title="Show All Time">✕</a>
            @endif
        </div>
    </form>

    @if($activeTab === 'recruiter')
        <!-- LIVE WORK & CLIENT-SHARING SUMMARY (Worked On, Shared, Not Shared, In Process, Offered, Joined, Rejected) -->
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-7">
            <button type="button" @click="jumpToFilter('all')"
                    :class="candidateFilter === 'all' ? 'ring-2 ring-violet-500 border-violet-300' : 'border-slate-200/90 hover:border-violet-300'"
                    class="rounded-xl border bg-white p-3.5 text-left shadow-2xs transition">
                <div class="text-[11px] font-semibold text-slate-500">Total Worked On</div>
                <div class="mt-1.5 text-2xl font-extrabold text-slate-900 tabular-nums">{{ number_format($workSummary['total_worked']) }}</div>
                <div class="mt-0.5 text-[10px] text-slate-400">All candidates worked</div>
            </button>
            <button type="button" @click="jumpToFilter('shared')"
                    :class="candidateFilter === 'shared' ? 'ring-2 ring-indigo-500 border-indigo-300' : 'border-indigo-200/80 hover:border-indigo-400'"
                    class="rounded-xl border bg-indigo-50/40 p-3.5 text-left shadow-2xs transition">
                <div class="text-[11px] font-semibold text-indigo-700">Shared with Client</div>
                <div class="mt-1.5 text-2xl font-extrabold text-indigo-800 tabular-nums">{{ number_format($workSummary['shared_with_client']) }}</div>
                <div class="mt-0.5 text-[10px] text-indigo-600/80">Sent to company</div>
            </button>
            <button type="button" @click="jumpToFilter('not_shared')"
                    :class="candidateFilter === 'not_shared' ? 'ring-2 ring-amber-500 border-amber-300' : 'border-amber-200/80 hover:border-amber-400'"
                    class="rounded-xl border bg-amber-50/50 p-3.5 text-left shadow-2xs transition">
                <div class="text-[11px] font-semibold text-amber-800">Not Shared Yet</div>
                <div class="mt-1.5 text-2xl font-extrabold text-amber-700 tabular-nums">{{ number_format($workSummary['not_shared']) }}</div>
                <div class="mt-0.5 text-[10px] text-amber-700/80">Pending client share</div>
            </button>
            <button type="button" @click="jumpToFilter('in_process')"
                    :class="candidateFilter === 'in_process' ? 'ring-2 ring-sky-500 border-sky-300' : 'border-sky-200/80 hover:border-sky-400'"
                    class="rounded-xl border bg-sky-50/40 p-3.5 text-left shadow-2xs transition">
                <div class="text-[11px] font-semibold text-sky-700">In Process</div>
                <div class="mt-1.5 text-2xl font-extrabold text-sky-800 tabular-nums">{{ number_format($workSummary['in_process']) }}</div>
                <div class="mt-0.5 text-[10px] text-sky-600/80">Screening / Interviews</div>
            </button>
            <button type="button" @click="jumpToFilter('offered')"
                    :class="candidateFilter === 'offered' ? 'ring-2 ring-violet-500 border-violet-300' : 'border-violet-200/80 hover:border-violet-400'"
                    class="rounded-xl border bg-violet-50/40 p-3.5 text-left shadow-2xs transition">
                <div class="text-[11px] font-semibold text-violet-700">Offered</div>
                <div class="mt-1.5 text-2xl font-extrabold text-violet-800 tabular-nums">{{ number_format($workSummary['offered']) }}</div>
                <div class="mt-0.5 text-[10px] text-violet-600/80">Offer / Joining pending</div>
            </button>
            <button type="button" @click="jumpToFilter('joined')"
                    :class="candidateFilter === 'joined' ? 'ring-2 ring-emerald-500 border-emerald-300' : 'border-emerald-200/80 hover:border-emerald-400'"
                    class="rounded-xl border bg-emerald-50/50 p-3.5 text-left shadow-2xs transition">
                <div class="text-[11px] font-semibold text-emerald-700">Joined</div>
                <div class="mt-1.5 text-2xl font-extrabold text-emerald-700 tabular-nums">{{ number_format($workSummary['joined']) }}</div>
                <div class="mt-0.5 text-[10px] text-emerald-600/80">Confirmed joinings</div>
            </button>
            <button type="button" @click="jumpToFilter('rejected')"
                    :class="candidateFilter === 'rejected' ? 'ring-2 ring-rose-500 border-rose-300' : 'border-rose-200/80 hover:border-rose-400'"
                    class="rounded-xl border bg-rose-50/40 p-3.5 text-left shadow-2xs transition">
                <div class="text-[11px] font-semibold text-rose-700">Rejected / Dropped</div>
                <div class="mt-1.5 text-2xl font-extrabold text-rose-700 tabular-nums">{{ number_format($workSummary['rejected']) }}</div>
                <div class="mt-0.5 text-[10px] text-rose-600/80">Closed / Dropped</div>
            </button>
        </div>

        <!-- JOB & COMPANY-WISE CLIENT SHARING REPORT -->
        <div class="panel overflow-hidden">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 px-5 py-3.5">
                <div>
                    <h3 class="text-sm font-bold text-slate-900">Job &amp; Company-Wise Candidate Sharing Breakdown</h3>
                    <p class="text-[11px] text-slate-500">Exact count of candidates worked on, shared with each job's company, not shared yet, and in process.</p>
                </div>
                <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-[11px] font-semibold text-slate-600">{{ $jobShareSummary->count() }} Job{{ $jobShareSummary->count() === 1 ? '' : 's' }} · {{ $currentPeriodLabel }}</span>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs tabular-nums">
                    <thead class="bg-slate-50 text-[11px] uppercase text-slate-500">
                        <tr>
                            <th class="px-4 py-3">Job Opening</th>
                            <th class="px-4 py-3">Company</th>
                            <th class="px-4 py-3 text-right">Worked On</th>
                            <th class="px-4 py-3 text-right">Shared to Company</th>
                            <th class="px-4 py-3 text-right">Not Shared</th>
                            <th class="px-4 py-3 text-right">In Process</th>
                            <th class="px-4 py-3 text-right">Offered</th>
                            <th class="px-4 py-3 text-right">Joined</th>
                            <th class="px-4 py-3 text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse($jobShareSummary as $jRow)
                            <tr class="hover:bg-violet-50/40">
                                <td class="px-4 py-3">
                                    <a href="{{ $jRow['job_url'] }}" class="font-bold text-slate-900 hover:text-violet-700 hover:underline">{{ $jRow['job_title'] }}</a>
                                    <span class="ml-1.5 rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[10px] text-slate-600">{{ $jRow['job_code'] }}</span>
                                </td>
                                <td class="px-4 py-3 font-medium text-slate-700">{{ $jRow['client_name'] }}</td>
                                <td class="px-4 py-3 text-right font-bold text-slate-900">{{ $jRow['worked_on'] }}</td>
                                <td class="px-4 py-3 text-right">
                                    <span class="inline-flex rounded-full bg-indigo-50 px-2.5 py-0.5 font-bold text-indigo-700 ring-1 ring-indigo-200">{{ $jRow['shared'] }}</span>
                                </td>
                                <td class="px-4 py-3 text-right">
                                    <span class="inline-flex rounded-full bg-amber-50 px-2.5 py-0.5 font-bold text-amber-800 ring-1 ring-amber-200">{{ $jRow['not_shared'] }}</span>
                                </td>
                                <td class="px-4 py-3 text-right font-semibold text-sky-700">{{ $jRow['in_process'] }}</td>
                                <td class="px-4 py-3 text-right font-semibold text-violet-700">{{ $jRow['offered'] }}</td>
                                <td class="px-4 py-3 text-right font-bold text-emerald-700">{{ $jRow['joined'] }}</td>
                                <td class="px-4 py-3 text-right">
                                    <a href="{{ $jRow['job_url'] }}" class="inline-flex items-center gap-1 rounded-md border border-violet-200 bg-violet-50 px-2.5 py-1 text-[11px] font-bold text-violet-700 transition hover:bg-violet-600 hover:text-white">
                                        Open Job →
                                    </a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="px-4 py-8 text-center text-slate-400">No candidates worked on in {{ strtolower($currentPeriodLabel) }}.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <!-- INTERACTIVE WORKED CANDIDATES LIST (Shared / Not Shared / In Process / Offered / Joined / Rejected) -->
        <div id="worked-candidates-section" class="panel overflow-hidden">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-3.5">
                <div class="flex flex-wrap items-center gap-1.5 text-xs">
                    <span class="mr-1 font-bold text-slate-900">Candidates Worked On:</span>
                    @foreach([
                        ['all', 'All', $workSummary['total_worked']],
                        ['shared', '✓ Shared', $workSummary['shared_with_client']],
                        ['not_shared', '⏳ Not Shared', $workSummary['not_shared']],
                        ['in_process', 'In Process', $workSummary['in_process']],
                        ['offered', 'Offered', $workSummary['offered']],
                        ['joined', 'Joined', $workSummary['joined']],
                        ['rejected', 'Rejected', $workSummary['rejected']],
                    ] as [$fKey, $fLabel, $fCnt])
                        <button type="button"
                                @click="candidateFilter = '{{ $fKey }}'"
                                :class="candidateFilter === '{{ $fKey }}' ? 'bg-violet-600 text-white border-violet-600' : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-violet-50 hover:text-violet-700'"
                                class="rounded-full border px-2.5 py-1 text-[11px] font-semibold transition">
                            {{ $fLabel }} ({{ $fCnt }})
                        </button>
                    @endforeach
                </div>
                <input type="text"
                       x-model="candidateSearch"
                       placeholder="Search candidate, job, or company…"
                       class="field h-8 w-full max-w-xs text-xs">
            </div>
            <div class="max-h-96 overflow-auto">
                <table class="w-full text-left text-xs">
                    <thead class="sticky top-0 bg-slate-50 text-[11px] uppercase text-slate-500">
                        <tr>
                            <th class="px-4 py-2.5">Candidate</th>
                            <th class="px-4 py-2.5">Job &amp; Company</th>
                            @if(!$isSelfRecruiter)
                                <th class="px-4 py-2.5">Recruiter</th>
                            @endif
                            <th class="px-4 py-2.5">Client Share Status</th>
                            <th class="px-4 py-2.5">Current Stage</th>
                            <th class="px-4 py-2.5 text-right">Updated</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <template x-for="c in filteredCandidates()" :key="c.app_id">
                            <tr class="hover:bg-violet-50/30">
                                <td class="px-4 py-2.5">
                                    <div class="font-bold text-slate-900" x-text="c.candidate_name"></div>
                                    <div class="text-[11px] text-slate-500" x-text="[c.phone, c.email].filter(Boolean).join(' · ')"></div>
                                </td>
                                <td class="px-4 py-2.5">
                                    <a :href="c.job_url" class="font-semibold text-violet-700 hover:underline" x-text="c.job_title"></a>
                                    <div class="text-[11px] text-slate-500" x-text="c.client_name + (c.job_code ? ' (' + c.job_code + ')' : '')"></div>
                                </td>
                                @if(!$isSelfRecruiter)
                                    <td class="px-4 py-2.5 text-slate-700" x-text="c.recruiter_name"></td>
                                @endif
                                <td class="px-4 py-2.5">
                                    <span x-show="c.is_shared" class="inline-flex items-center gap-1 rounded-full bg-indigo-50 px-2.5 py-0.5 text-[11px] font-bold text-indigo-700 ring-1 ring-indigo-200" x-text="'✓ Shared' + (c.shared_at ? ' · ' + c.shared_at : '')"></span>
                                    <span x-show="!c.is_shared && !c.is_rejected" class="inline-flex items-center gap-1 rounded-full bg-amber-50 px-2.5 py-0.5 text-[11px] font-bold text-amber-800 ring-1 ring-amber-200">⏳ Not Shared Yet</span>
                                    <span x-show="!c.is_shared && c.is_rejected" class="inline-flex items-center gap-1 rounded-full bg-rose-50 px-2.5 py-0.5 text-[11px] font-bold text-rose-700 ring-1 ring-rose-200">✕ Not Shared (Rejected)</span>
                                </td>
                                <td class="px-4 py-2.5">
                                    <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-[10px] font-bold text-slate-700" x-text="c.stage_label"></span>
                                </td>
                                <td class="px-4 py-2.5 text-right text-[11px] text-slate-500" x-text="c.updated_at"></td>
                            </tr>
                        </template>
                        <tr x-show="filteredCandidates().length === 0">
                            <td colspan="{{ $isSelfRecruiter ? 5 : 6 }}" class="px-4 py-8 text-center text-slate-400">No matching candidates for this filter.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- ROW 1: Left # CVs Sent by Recruiter Donut + Right 6 KPI Cards -->
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-12">
            <!-- Interactive Donut Chart Card with Dark Hover Breakdown Tooltip (Screenshots 1 & 2) -->
            <div class="relative rounded-xl border border-slate-200/90 bg-white p-5 shadow-xs lg:col-span-6"
                 @mouseenter="showDonutTooltip = true"
                 @mouseleave="showDonutTooltip = false; hoveredRecruiterId = null">
                <div class="mb-4 flex items-center justify-between">
                    <h2 class="flex items-center gap-1.5 text-xs font-bold text-slate-800">
                        <span># CVs sent to client by Recruiter</span>
                        <span class="inline-flex size-4 items-center justify-center rounded-full border border-slate-300 text-[10px] text-slate-400" title="Hover chart or legend for exact recruiter count & percentage breakdown">i</span>
                    </h2>
                    <span class="text-[11px] font-semibold text-slate-400">{{ $currentPeriodLabel }}</span>
                </div>

                @if($cvByRecruiter->isEmpty())
                    <div class="flex h-64 flex-col items-center justify-center text-center">
                        <div class="flex size-36 items-center justify-center rounded-full border-[14px] border-slate-100">
                            <div>
                                <div class="text-2xl font-bold text-slate-700">0</div>
                                <div class="text-[11px] text-slate-400">Total</div>
                            </div>
                        </div>
                        <p class="mt-3 text-xs text-slate-400">No client CV submissions recorded in {{ strtolower($currentPeriodLabel) }}.</p>
                    </div>
                @else
                    <div class="grid grid-cols-1 items-center gap-4 sm:grid-cols-12">
                        <!-- Left Legend -->
                        <div class="max-h-64 space-y-1.5 overflow-y-auto pr-1 text-xs sm:col-span-5">
                            @foreach($cvByRecruiter as $row)
                                <div @mouseenter="hoveredRecruiterId = {{ $row['recruiter_id'] }}"
                                     class="flex cursor-pointer items-center justify-between gap-2 rounded-md px-2 py-1 transition"
                                     :class="hoveredRecruiterId === {{ $row['recruiter_id'] }} ? 'bg-slate-900 text-white font-semibold' : 'text-slate-700 hover:bg-slate-50'">
                                    <span class="flex min-w-0 items-center gap-2">
                                        <span class="size-2.5 shrink-0 rounded-full" style="background-color: {{ $row['color'] }}"></span>
                                        <span class="truncate">{{ $row['name'] }}</span>
                                    </span>
                                    <span class="shrink-0 font-mono text-[11px] opacity-80">{{ $row['percent'] }}%</span>
                                </div>
                            @endforeach
                        </div>

                        <!-- Right SVG Donut -->
                        <div class="relative flex items-center justify-center sm:col-span-7">
                            <svg viewBox="0 0 200 200" class="size-56 -rotate-90">
                                @php $offset = 0.0; @endphp
                                @foreach($cvByRecruiter as $row)
                                    @php
                                        $segLen = $cvTotalForDonut > 0 ? ($row['count'] / $cvTotalForDonut) * $circumference : 0;
                                    @endphp
                                    <circle cx="100" cy="100" r="72"
                                            fill="transparent"
                                            stroke="{{ $row['color'] }}"
                                            stroke-width="32"
                                            stroke-dasharray="{{ max(0, $segLen - 1.5) }} {{ $circumference }}"
                                            stroke-dashoffset="-{{ $offset }}"
                                            @mouseenter="hoveredRecruiterId = {{ $row['recruiter_id'] }}"
                                            class="cursor-pointer transition-opacity duration-150"
                                            :opacity="hoveredRecruiterId && hoveredRecruiterId !== {{ $row['recruiter_id'] }} ? 0.35 : 1" />
                                    @php $offset += $segLen; @endphp
                                @endforeach
                            </svg>
                            <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center text-center">
                                <span class="text-2xl font-bold text-slate-900 tabular-nums">{{ $cvTotalForDonut }}</span>
                                <span class="text-xs font-medium text-slate-500">Total</span>
                            </div>
                        </div>
                    </div>

                    <!-- Dark Hover Breakdown Tooltip (Exact Screenshot 2) -->
                    <div x-show="showDonutTooltip" x-cloak x-transition.opacity
                         class="pointer-events-none absolute top-4 right-4 z-20 hidden w-72 rounded-xl border border-slate-700 bg-slate-900/95 p-3.5 text-xs text-white shadow-2xl md:block">
                        <div class="mb-2 border-b border-slate-700 pb-1.5 text-[11px] font-bold text-slate-300">
                            Users - Assigned User → Name
                        </div>
                        <div class="max-h-56 space-y-1 overflow-y-auto tabular-nums">
                            @foreach($cvByRecruiter as $row)
                                <div class="flex items-center justify-between gap-2 rounded px-1.5 py-0.5"
                                     :class="hoveredRecruiterId === {{ $row['recruiter_id'] }} ? 'bg-white/15 font-bold' : ''">
                                    <span class="flex min-w-0 items-center gap-2">
                                        <span class="size-2 shrink-0 rounded-full" style="background-color: {{ $row['color'] }}"></span>
                                        <span class="truncate">{{ $row['name'] }}</span>
                                    </span>
                                    <span class="flex shrink-0 items-center gap-3 font-mono text-[11px]">
                                        <span class="font-bold">{{ $row['count'] }}</span>
                                        <span class="w-12 text-right text-slate-300">{{ number_format($row['percent'], 2) }}%</span>
                                    </span>
                                </div>
                            @endforeach
                        </div>
                        <div class="mt-2 flex items-center justify-between border-t border-slate-700 pt-1.5 font-mono text-[11px] font-bold text-emerald-300">
                            <span>Total</span>
                            <span>{{ $cvTotalForDonut }} &nbsp;&nbsp; 100%</span>
                        </div>
                    </div>
                @endif
            </div>

            <!-- Right 2x3 KPI Grid (Exact Screenshot 1) -->
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3 lg:col-span-6">
                <div class="flex flex-col justify-between rounded-xl border border-slate-200/90 bg-white p-5 shadow-xs">
                    <div class="truncate text-xs font-semibold text-slate-600" title="# CVs pending for internal screening"># CVs pending for internal...</div>
                    <div class="my-6 text-center text-4xl font-bold text-slate-900 tabular-nums">{{ number_format($reportKpis['pending_internal_screening']) }}</div>
                </div>
                <div class="flex flex-col justify-between rounded-xl border border-slate-200/90 bg-white p-5 shadow-xs">
                    <div class="truncate text-xs font-semibold text-slate-600" title="# CVs pending in client review"># CVs pending in client...</div>
                    <div class="my-6 text-center text-4xl font-bold text-slate-900 tabular-nums">{{ number_format($reportKpis['pending_client_review']) }}</div>
                </div>
                <div class="flex flex-col justify-between rounded-xl border border-slate-200/90 bg-white p-5 shadow-xs">
                    <div class="truncate text-xs font-semibold text-slate-600"># Offered Candidates</div>
                    <div class="my-6 text-center text-4xl font-bold text-violet-700 tabular-nums">{{ number_format($reportKpis['offered_candidates']) }}</div>
                </div>
                <div class="flex flex-col justify-between rounded-xl border border-slate-200/90 bg-white p-5 shadow-xs">
                    <div class="truncate text-xs font-semibold text-slate-600" title="# CVs Sent to Internal Screening"># CVs Sent to Internal S...</div>
                    <div class="my-6 text-center text-4xl font-bold text-slate-900 tabular-nums">{{ number_format($reportKpis['sent_to_internal_screening']) }}</div>
                </div>
                <div class="flex flex-col justify-between rounded-xl border border-slate-200/90 bg-white p-5 shadow-xs">
                    <div class="truncate text-xs font-semibold text-slate-600">Client Submission</div>
                    <div class="my-6 text-center text-4xl font-bold text-indigo-700 tabular-nums">{{ number_format($reportKpis['client_submissions']) }}</div>
                </div>
                <div class="flex flex-col justify-between rounded-xl border border-slate-200/90 bg-white p-5 shadow-xs">
                    <div class="truncate text-xs font-semibold text-slate-600"># Joinings</div>
                    <div class="my-6 text-center text-4xl font-bold text-emerald-700 tabular-nums">{{ number_format($reportKpis['joinings']) }}</div>
                </div>
            </div>
        </div>

        <!-- ROW 2: 6 KPI Cards Across (Exact Screenshot 1 & 3) -->
        <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-6">
            <div class="rounded-xl border border-slate-200/90 bg-white p-5 shadow-xs">
                <div class="truncate text-xs font-semibold text-slate-600">Candidates Sourced</div>
                <div class="mt-6 text-center text-3xl font-bold text-slate-900 tabular-nums">{{ number_format($reportKpis['candidates_sourced']) }}</div>
            </div>
            <div class="rounded-xl border border-slate-200/90 bg-white p-5 shadow-xs">
                <div class="truncate text-xs font-semibold text-slate-600"># Candidate Calls</div>
                <div class="mt-6 text-center text-3xl font-bold text-slate-900 tabular-nums">{{ number_format($reportKpis['candidate_calls']) }}</div>
            </div>
            <div class="rounded-xl border border-slate-200/90 bg-white p-5 shadow-xs">
                <div class="truncate text-xs font-semibold text-slate-600" title="# Drops/Termination After Joining"># Drops/Termination After Jo...</div>
                <div class="mt-6 text-center text-3xl font-bold text-rose-600 tabular-nums">{{ number_format($reportKpis['drops_after_joining']) }}</div>
            </div>
            <div class="rounded-xl border border-slate-200/90 bg-white p-5 shadow-xs">
                <div class="truncate text-xs font-semibold text-slate-600" title="# Offer Rejected Candidates"># Offer Rejected Candid...</div>
                <div class="mt-6 text-center text-3xl font-bold text-amber-600 tabular-nums">{{ number_format($reportKpis['offer_rejected']) }}</div>
            </div>
            <div class="flex flex-col items-center justify-between rounded-xl border border-slate-200/90 bg-white p-4 shadow-xs">
                <div class="w-full truncate text-xs font-semibold text-slate-600">Lead Close Status-Wise</div>
                <div class="mt-2 flex size-20 items-center justify-center rounded-full border-[10px] border-teal-300">
                    <div class="text-center leading-tight">
                        <div class="text-lg font-bold text-slate-900 tabular-nums">{{ $reportKpis['lead_closed_total'] }}</div>
                        <div class="text-[9px] text-slate-400">Total</div>
                    </div>
                </div>
            </div>
            <div class="rounded-xl border border-slate-200/90 bg-white p-5 shadow-xs">
                <div class="truncate text-xs font-semibold text-slate-600" title="# Feedback Pending Candidates"># Feedback Pending Candidat...</div>
                <div class="mt-6 text-center text-3xl font-bold text-slate-900 tabular-nums">{{ number_format($reportKpis['feedback_pending']) }}</div>
            </div>
        </div>

        <!-- ROW 3: Candidates Source Pie Chart + # Screening/Evaluation (Exact Screenshot 3) -->
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-12">
            <div class="rounded-xl border border-slate-200/90 bg-white p-5 shadow-xs lg:col-span-9">
                <h2 class="mb-4 text-xs font-bold text-slate-800">Candidates Source Pie Chart</h2>

                @if($sourceBreakdown->isEmpty())
                    <div class="py-12 text-center text-xs text-slate-400">No sourced candidates in {{ strtolower($currentPeriodLabel) }}.</div>
                @else
                    <div class="grid grid-cols-1 items-center gap-6 sm:grid-cols-12">
                        <div class="space-y-2 text-xs sm:col-span-5 sm:pl-6">
                            @foreach($sourceBreakdown as $src)
                                <div class="flex items-center justify-between gap-4">
                                    <span class="flex items-center gap-2 font-medium text-slate-700">
                                        <span class="size-2.5 rounded-full" style="background-color: {{ $src['color'] }}"></span>
                                        <span>{{ $src['label'] }}</span>
                                    </span>
                                    <span class="font-mono font-semibold text-slate-600">{{ number_format($src['percent'], 2) }}% ({{ $src['count'] }})</span>
                                </div>
                            @endforeach
                        </div>
                        <div class="relative flex items-center justify-center sm:col-span-7">
                            <svg viewBox="0 0 200 200" class="size-56 -rotate-90">
                                @php $srcOffset = 0.0; @endphp
                                @foreach($sourceBreakdown as $src)
                                    @php $segLen = $sourceTotal > 0 ? ($src['count'] / $sourceTotal) * $sourceCircumference : 0; @endphp
                                    <circle cx="100" cy="100" r="72"
                                            fill="transparent"
                                            stroke="{{ $src['color'] }}"
                                            stroke-width="34"
                                            stroke-dasharray="{{ max(0, $segLen - 1.5) }} {{ $sourceCircumference }}"
                                            stroke-dashoffset="-{{ $srcOffset }}" />
                                    @php $srcOffset += $segLen; @endphp
                                @endforeach
                            </svg>
                            <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center text-center">
                                <span class="text-2xl font-bold text-slate-900 tabular-nums">{{ $sourceTotal }}</span>
                                <span class="text-xs font-medium text-slate-500">Total</span>
                            </div>
                        </div>
                    </div>
                @endif
            </div>

            <div class="flex flex-col justify-between rounded-xl border border-slate-200/90 bg-white p-5 shadow-xs lg:col-span-3">
                <div class="text-xs font-semibold text-slate-600"># Screening / Evaluation</div>
                <div class="my-auto py-10 text-center text-5xl font-bold text-slate-900 tabular-nums">
                    {{ number_format($reportKpis['screening_evaluations']) }}
                </div>
                <div class="text-center text-[11px] text-slate-400">Completed recruiter evaluations</div>
            </div>
        </div>

        <!-- Recruiter Leaderboard Table -->
        <div class="panel overflow-hidden">
            <div class="border-b border-slate-100 px-5 py-3.5">
                <h3 class="text-sm font-bold text-slate-900">Team Member Performance Scoreboard</h3>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs tabular-nums">
                    <thead class="bg-slate-50 text-[11px] text-slate-500 uppercase">
                        <tr>
                            <th class="px-4 py-3">Employee</th>
                            <th class="px-4 py-3 text-right">Sourced</th>
                            <th class="px-4 py-3 text-right">Calls</th>
                            <th class="px-4 py-3 text-right">Submitted</th>
                            <th class="px-4 py-3 text-right">Shortlisted</th>
                            <th class="px-4 py-3 text-right">Offers</th>
                            <th class="px-4 py-3 text-right">Joined</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse($recruiters as $row)
                            <tr class="hover:bg-violet-50/40">
                                <td class="px-4 py-3 font-bold text-slate-900">{{ $row['name'] ?? ($row->name ?? 'Employee') }}</td>
                                <td class="px-4 py-3 text-right">{{ $row['candidates_sourced'] ?? 0 }}</td>
                                <td class="px-4 py-3 text-right">{{ $row['calls_made'] ?? 0 }}</td>
                                <td class="px-4 py-3 text-right font-semibold text-indigo-700">{{ $row['profiles_submitted'] ?? 0 }}</td>
                                <td class="px-4 py-3 text-right">{{ $row['client_shortlists'] ?? 0 }}</td>
                                <td class="px-4 py-3 text-right">{{ $row['offers_released'] ?? 0 }}</td>
                                <td class="px-4 py-3 text-right font-bold text-emerald-700">{{ $row['joinings_confirmed'] ?? 0 }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-8 text-center text-slate-400">No recruiter metrics recorded yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

    @elseif($activeTab === 'interview')
        <!-- TAB 2: INTERVIEW JOURNEY -->
        <div class="panel overflow-hidden">
            <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3.5">
                <h2 class="text-sm font-bold text-slate-900">Interview Journey ({{ $interviewsList->count() }} Rounds)</h2>
                <a href="{{ route('interviews.index') }}" class="text-xs font-semibold text-violet-700 hover:underline">Schedule / Update Rounds →</a>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs tabular-nums">
                    <thead class="bg-slate-50 text-[11px] text-slate-500 uppercase">
                        <tr>
                            <th class="px-4 py-3">Candidate</th>
                            <th class="px-4 py-3">Job & Client</th>
                            <th class="px-4 py-3">Round</th>
                            <th class="px-4 py-3">Date & Time</th>
                            <th class="px-4 py-3">Recruiter</th>
                            <th class="px-4 py-3">Result Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse($interviewsList as $iv)
                            <tr class="hover:bg-violet-50/30">
                                <td class="px-4 py-3 font-bold text-slate-900">{{ $iv->candidate?->full_name }}</td>
                                <td class="px-4 py-3">{{ $iv->jobRequirement?->title }} @ {{ $iv->client?->company_name }}</td>
                                <td class="px-4 py-3"><span class="rounded bg-violet-100 px-2 py-0.5 font-semibold text-violet-800">Round {{ $iv->round_number }} · {{ $iv->round_name }}</span></td>
                                <td class="px-4 py-3">{{ $iv->interview_date?->format('d M Y') }} {{ $iv->interview_time }}</td>
                                <td class="px-4 py-3">{{ $iv->candidateApplication?->recruiter?->name ?? '—' }}</td>
                                <td class="px-4 py-3"><span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-[10px] font-bold uppercase">{{ str_replace('_', ' ', $iv->status) }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-10 text-center text-slate-400">No interview rounds recorded for the selected filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

    @elseif($activeTab === 'revenue')
        <!-- TAB 3: REVENUE REPORT -->
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div class="panel p-5">
                <div class="text-xs font-semibold text-slate-500">Confirmed Placements</div>
                <div class="mt-2 text-3xl font-bold text-slate-900 tabular-nums">{{ $placements->count() }}</div>
            </div>
            <div class="panel p-5">
                <div class="text-xs font-semibold text-slate-500">Total Billable Placement Fee (INR)</div>
                <div class="mt-2 text-3xl font-bold text-emerald-700 tabular-nums">₹{{ number_format($reportKpis['total_billable_revenue'], 0) }}</div>
            </div>
            <div class="panel p-5">
                <div class="text-xs font-semibold text-slate-500">Active Offers in Pipeline</div>
                <div class="mt-2 text-3xl font-bold text-violet-700 tabular-nums">{{ $reportKpis['offered_candidates'] }}</div>
            </div>
        </div>
        <div class="panel overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs tabular-nums">
                    <thead class="bg-slate-50 text-[11px] text-slate-500 uppercase">
                        <tr>
                            <th class="px-4 py-3">Placement Code</th>
                            <th class="px-4 py-3">Candidate</th>
                            <th class="px-4 py-3">Client & Role</th>
                            <th class="px-4 py-3">Recruiter</th>
                            <th class="px-4 py-3 text-right">Final CTC</th>
                            <th class="px-4 py-3 text-right">Billable Fee</th>
                            <th class="px-4 py-3">Joined Date</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse($placements as $pl)
                            <tr>
                                <td class="px-4 py-3 font-mono font-bold text-violet-700">{{ $pl->placement_code }}</td>
                                <td class="px-4 py-3 font-bold text-slate-900">{{ $pl->candidate?->full_name }}</td>
                                <td class="px-4 py-3">{{ $pl->jobRequirement?->title }} @ {{ $pl->client?->company_name }}</td>
                                <td class="px-4 py-3">{{ $pl->recruiter?->name ?? '—' }}</td>
                                <td class="px-4 py-3 text-right">₹{{ number_format((float) $pl->final_ctc, 0) }}</td>
                                <td class="px-4 py-3 text-right font-bold text-emerald-700">₹{{ number_format((float) $pl->billable_fee, 0) }}</td>
                                <td class="px-4 py-3">{{ $pl->joined_date?->format('d M Y') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-10 text-center text-slate-400">No confirmed placement revenue entries in this date range.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

    @elseif($activeTab === 'funnel')
        <!-- TAB 4: FUNNEL REPORT -->
        @php
            $funnelStages = [
                ['Candidates Sourced', $reportKpis['candidates_sourced'], 'bg-violet-600'],
                ['Internal Screening', $reportKpis['sent_to_internal_screening'], 'bg-indigo-600'],
                ['Client Submissions', $reportKpis['client_submissions'], 'bg-sky-600'],
                ['Client Shortlisted', $reportKpis['client_shortlisted'], 'bg-teal-600'],
                ['Interviews Scheduled', $reportKpis['interviews_total'], 'bg-amber-500'],
                ['Offers Released', $reportKpis['offered_candidates'], 'bg-fuchsia-600'],
                ['Joined', $reportKpis['joinings'], 'bg-emerald-600'],
            ];
            $funnelMax = max(1, (int) collect($funnelStages)->max(fn ($s) => $s[1]));
        @endphp
        <div class="panel p-6 space-y-4">
            <h2 class="text-sm font-bold text-slate-900">Recruitment Conversion Funnel ({{ $currentPeriodLabel }})</h2>
            <div class="space-y-3">
                @foreach($funnelStages as [$sLabel, $sCount, $sColor])
                    @php $wPct = $sCount > 0 ? max(8, (int) round(($sCount / $funnelMax) * 100)) : 2; @endphp
                    <div class="grid grid-cols-12 items-center gap-3 text-xs">
                        <div class="col-span-4 font-semibold text-slate-700 sm:col-span-3">{{ $sLabel }}</div>
                        <div class="col-span-6 sm:col-span-7">
                            <div class="h-7 w-full overflow-hidden rounded-lg bg-slate-100">
                                <div class="flex h-full items-center px-2.5 font-bold text-white {{ $sColor }}" style="width: {{ $wPct }}%">
                                    @if($wPct >= 18) {{ $sCount }} @endif
                                </div>
                            </div>
                        </div>
                        <div class="col-span-2 text-right font-mono font-bold text-slate-900">{{ number_format($sCount) }}</div>
                    </div>
                @endforeach
            </div>
        </div>
    @endif
</div>
@endsection
