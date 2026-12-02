@extends('layouts.app')
@section('title', 'Recruiter Report')
@section('hide_page_header', true)

@section('content')
@php
    $periodLabels = [
        'this_week' => 'This week',
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        'this_month' => 'This month',
        'last_30_days' => 'Last 30 days',
        'all' => 'All time',
    ];
    $currentPeriodLabel = $periodLabels[$period] ?? 'This week';
    $circumference = 2 * pi() * 72; // r = 72 for main donut
    $sourceCircumference = 2 * pi() * 72;
@endphp

<div x-data="{
    hoveredRecruiterId: null,
    showDonutTooltip: false
}" class="space-y-4">

    <!-- 4 Report Tabs + Cloud Export Icon (Exact Screenshots 1-3) -->
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 bg-white px-4 pt-2 rounded-t-xl shadow-2xs">
        <div class="flex flex-wrap items-center gap-1 text-xs font-semibold">
            @foreach([
                'recruiter' => 'Recruiter Report',
                'interview' => 'Interview Journey',
                'revenue' => 'Revenue Report',
                'funnel' => 'Funnel Report',
            ] as $tKey => $tLabel)
                <a href="{{ route('management.recruiter-performance', array_merge($filters, ['tab' => $tKey])) }}"
                   class="border-b-2 px-4 py-3 transition {{ $activeTab === $tKey ? 'border-sky-600 text-sky-700 font-bold' : 'border-transparent text-slate-600 hover:text-violet-700' }}">
                    {{ $tLabel }}
                </a>
            @endforeach
        </div>

        <a href="{{ route('reports.export', ['report_type' => 'daily_recruiter_activity']) }}"
           class="mb-1 inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs font-semibold text-slate-700 transition hover:border-violet-300 hover:bg-violet-50 hover:text-violet-800"
           title="Download Recruiter Report CSV">
            <x-icon name="upload" class="size-3.5 rotate-180" />
            <span>Export CSV</span>
        </a>
    </div>

    <!-- 5 Filter Pills Bar (Team Lead, Recruiter, Job, Company, Date Range) -->
    <form method="GET" action="{{ route('management.recruiter-performance') }}" class="flex flex-wrap items-center gap-2.5 text-xs">
        <input type="hidden" name="tab" value="{{ $activeTab }}">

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
