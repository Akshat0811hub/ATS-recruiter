@extends('layouts.app')
@section('title', 'Share Candidates on ' . $job->title . ' @ ' . ($job->client?->company_name ?? ''))
@section('hide_page_header', true)

@section('content')
@php
    $unsharedApplications = $unsharedApplications ?? $applications->filter(fn ($a) => ! $a->clientSubmission)->values();
    $sharedApplications = $sharedApplications ?? $applications->filter(fn ($a) => (bool) $a->clientSubmission)->values();
    $allAppIds = $applications->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    $unsharedIds = $unsharedApplications->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
@endphp
<div x-data="{
    allIds: @js($allAppIds),
    unsharedIds: @js($unsharedIds),
    selectedIds: [],
    showAlreadyShared: false,
    sending: false,
    candidateSearch: '',
    liveStatus: @js($latestShareEmailLog?->delivery_status ?? 'none'),
    liveMessage: @js($latestShareEmailLog?->smtp_response ?? ''),
    liveSentAt: @js($latestShareEmailLog?->sent_at?->timezone('Asia/Kolkata')->format('j M, g:i A') ?? $latestShareEmailLog?->created_at?->timezone('Asia/Kolkata')->format('j M, g:i A') ?? ''),
    pollCount: 0,
    statusUrl: @js(route('jobs.share.status', $job)),
    init() {
        if (this.liveStatus === 'queued' || this.liveStatus === 'sending') {
            this.pollDeliveryStatus();
        }
    },
    async pollDeliveryStatus() {
        if (this.pollCount >= 15 || (this.liveStatus !== 'queued' && this.liveStatus !== 'sending')) return;
        this.pollCount++;
        setTimeout(async () => {
            try {
                const res = await fetch(this.statusUrl, { headers: { Accept: 'application/json' } });
                if (res.ok) {
                    const data = await res.json();
                    if (data.status) {
                        this.liveStatus = data.status;
                        this.liveMessage = data.message || '';
                        if (data.sent_at) this.liveSentAt = data.sent_at;
                    }
                }
            } catch (e) {}
            if (this.liveStatus === 'queued' || this.liveStatus === 'sending') {
                this.pollDeliveryStatus();
            }
        }, 3000);
    },
    matchesSearch(haystack) {
        const q = this.candidateSearch.trim().toLowerCase();
        return !q || String(haystack || '').toLowerCase().includes(q);
    },
    toggleAll(checked) {
        this.selectedIds = checked ? [...this.allIds] : [];
    },
    selectUnshared() {
        this.selectedIds = [...this.unsharedIds];
    },
    clearSelection() {
        this.selectedIds = [];
    },
    toggleOne(id, checked) {
        const numId = Number(id);
        if (checked) {
            if (!this.selectedIds.includes(numId)) this.selectedIds.push(numId);
        } else {
            this.selectedIds = this.selectedIds.filter(i => i !== numId);
        }
    },
    toggleRow(id) {
        const numId = Number(id);
        this.toggleOne(numId, !this.selectedIds.includes(numId));
    }
}" class="space-y-4 text-xs">

    {{-- Top Header --}}
    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-2xs">
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('jobs.table', $job) }}" class="font-semibold text-violet-700 hover:underline">← Back to Table View</a>
            <span class="text-slate-300">|</span>
            <h1 class="text-sm font-bold text-slate-900 sm:text-base">
                Share Candidates on {{ $job->title }} @ {{ $job->client?->company_name }} ({{ $job->job_code }})
            </h1>
        </div>
        <span class="rounded-full bg-emerald-50 px-3 py-1 font-bold text-emerald-700 border border-emerald-200">
            <span x-text="selectedIds.length"></span> Candidate(s) Selected
        </span>
    </div>

    <div x-show="liveStatus === 'failed'" x-cloak class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-2.5 text-xs text-rose-800 shadow-2xs">
        <span class="font-bold">Last Email Delivery Failed<span x-show="liveSentAt" x-text="' (' + liveSentAt + ')'"></span>:</span>
        <span x-text="liveMessage || 'Check Settings → Email Configuration.'"></span>
    </div>
    <div x-show="liveStatus === 'queued' || liveStatus === 'sending'" x-cloak role="status" class="flex items-center gap-2 rounded-xl border border-indigo-200 bg-indigo-50 px-4 py-2.5 text-xs text-indigo-900">
        <span class="inline-block size-3 animate-spin rounded-full border-2 border-indigo-600 border-t-transparent"></span>
        <span>Email is sending in the background… Status updates automatically here (your selections will not reset).</span>
    </div>
    <div x-show="liveStatus === 'smtp_accepted'" x-cloak role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-xs text-emerald-900">
        <span>✓ Last email accepted by the SMTP provider<span x-show="liveSentAt" x-text="' (' + liveSentAt + ')'"></span>.</span>
    </div>

    {{-- Filter Bar (Screenshot 5) --}}
    <form method="GET" action="{{ route('jobs.share', $job) }}" class="grid grid-cols-1 gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-2xs sm:grid-cols-2 lg:grid-cols-7">
        <div>
            <label class="mb-1 block font-semibold text-slate-600">Filter by status</label>
            <select name="status_filter" class="field text-xs">
                <option value="active" @selected(request('status_filter', 'active') === 'active')>Show active candidates</option>
                <option value="all" @selected(request('status_filter') === 'all')>Show all candidates</option>
            </select>
        </div>
        <div>
            <label class="mb-1 block font-semibold text-slate-600">Interview Rounds</label>
            <select name="stage" class="field text-xs">
                <option value="">Show all rounds</option>
                @foreach(\App\Models\CandidateApplication::allStages() as $sKey => $sLabel)
                    @if(! in_array($sKey, \App\Http\Controllers\JobRequirementController::REJECTED_STAGES, true))
                        <option value="{{ $sKey }}" @selected(request('stage') === $sKey)>{{ $sLabel }}</option>
                    @endif
                @endforeach
            </select>
        </div>
        <div>
            <label class="mb-1 block font-semibold text-slate-600">From</label>
            <input type="date" name="from_date" value="{{ request('from_date') }}" class="field text-xs">
        </div>
        <div>
            <label class="mb-1 block font-semibold text-slate-600">To</label>
            <input type="date" name="to_date" value="{{ request('to_date') }}" class="field text-xs">
        </div>
        <div>
            <label class="mb-1 block font-semibold text-slate-600">Filter By Recruiter</label>
            <select name="recruiter_id" class="field text-xs">
                <option value="">Show all recruiter data</option>
                @foreach($recruiters as $rec)
                    <option value="{{ $rec->id }}" @selected((string) request('recruiter_id') === (string) $rec->id)>{{ $rec->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="mb-1 block font-semibold text-slate-600">Filter By Location</label>
            <select name="location" class="field text-xs">
                <option value="">Select Location</option>
                @foreach($locations as $loc)
                    <option value="{{ $loc }}" @selected(request('location') === $loc)>{{ $loc }}</option>
                @endforeach
            </select>
        </div>
        <div class="flex items-end">
            <button type="submit" class="h-9 w-full rounded-lg bg-emerald-600 px-4 font-bold text-white hover:bg-emerald-700">Filter</button>
        </div>
    </form>

    {{-- Candidate Selection + Email Composer Form (Screenshots 5 & 6) --}}
    <form method="POST" action="{{ route('jobs.share.send', $job) }}" enctype="multipart/form-data" @submit="if (selectedIds.length === 0 || sending) { $event.preventDefault(); return; } sending = true;" class="space-y-5">
        @csrf

        {{-- Select Candidates Table (Unshared on TOP, Already Shared separated at BOTTOM; None pre-selected) --}}
        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-2xs">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-slate-50/70 px-4 py-2.5 text-[11px]">
                <div class="flex flex-wrap items-center gap-2 font-semibold text-slate-700">
                    <span class="rounded-full bg-violet-100 px-2.5 py-0.5 text-violet-800">Not Shared Yet: {{ $unsharedApplications->count() }}</span>
                    <span class="rounded-full bg-emerald-100 px-2.5 py-0.5 text-emerald-800">Already Shared: {{ $sharedApplications->count() }}</span>
                    <input type="text"
                           x-model="candidateSearch"
                           placeholder="Search candidate name, phone..."
                           class="w-52 rounded-lg border border-slate-200 bg-white px-2.5 py-1 text-xs font-normal text-slate-800 placeholder:text-slate-400 focus:border-violet-400 focus:outline-none focus:ring-2 focus:ring-violet-100">
                </div>
                <div class="flex items-center gap-2">
                    @if($unsharedApplications->isNotEmpty())
                        <button type="button" @click="selectUnshared()" class="rounded-md border border-violet-300 bg-white px-2.5 py-1 font-semibold text-violet-700 hover:bg-violet-50">
                            Select Unshared ({{ $unsharedApplications->count() }})
                        </button>
                    @endif
                    <button type="button" x-show="selectedIds.length > 0" x-cloak @click="clearSelection()" class="rounded-md border border-slate-300 bg-white px-2.5 py-1 font-semibold text-slate-600 hover:bg-slate-100">
                        Clear Selection
                    </button>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="border-b border-slate-200 bg-slate-50 font-bold text-slate-700">
                        <tr>
                            <th class="w-12 px-4 py-3">
                                <input type="checkbox"
                                       title="Select / Deselect All"
                                       :checked="allIds.length > 0 && selectedIds.length === allIds.length"
                                       @change="toggleAll($event.target.checked)"
                                       class="size-4 rounded border-slate-300 text-violet-600 focus:ring-violet-500">
                            </th>
                            <th class="whitespace-nowrap px-4 py-3">Share Status</th>
                            @foreach($columns as $col)
                                <th class="whitespace-nowrap px-4 py-3">{{ $col['name'] }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @if($unsharedApplications->isNotEmpty())
                            <tr class="bg-violet-50/50">
                                <td colspan="{{ count($columns) + 2 }}" class="px-4 py-2 text-[11px] font-bold uppercase tracking-wide text-violet-800">
                                    Not Shared Yet ({{ $unsharedApplications->count() }})
                                </td>
                            </tr>
                            @foreach($unsharedApplications as $idx => $app)
                                @php
                                    $rowSearchText = strtolower(trim(($app->candidate?->full_name ?? '').' '.($app->candidate?->mobile_number ?? '').' '.($app->candidate?->email ?? '').' '.($app->recruiter?->name ?? '')));
                                @endphp
                                <tr x-show="matchesSearch(@js($rowSearchText))"
                                    @click="toggleRow({{ $app->id }})"
                                    :class="selectedIds.includes({{ $app->id }}) ? 'bg-violet-50/80' : 'hover:bg-violet-50/30'"
                                    class="cursor-pointer transition-colors">
                                    <td class="px-4 py-3" @click.stop>
                                        <input type="checkbox"
                                               name="application_ids[]"
                                               value="{{ $app->id }}"
                                               :checked="selectedIds.includes({{ $app->id }})"
                                               @change="toggleOne({{ $app->id }}, $event.target.checked)"
                                               class="size-4 rounded border-slate-300 text-violet-600 focus:ring-violet-500">
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span class="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-bold text-amber-700 border border-amber-200">Not Shared</span>
                                    </td>
                                    @foreach($columns as $col)
                                        <td class="whitespace-nowrap px-4 py-3 text-slate-700">
                                            {{ \App\Http\Controllers\JobRequirementController::resolveTableColumnValue($col['value'], $app, $idx + 1) }}
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        @endif

                        @if($sharedApplications->isNotEmpty())
                            <tr class="border-t-2 border-emerald-200 bg-emerald-50/70 transition hover:bg-emerald-100/70">
                                <td colspan="{{ count($columns) + 2 }}" class="p-0">
                                    <button type="button"
                                            @click="showAlreadyShared = !showAlreadyShared"
                                            :aria-expanded="showAlreadyShared"
                                            class="flex w-full items-center justify-between gap-2 px-4 py-2.5 text-left text-[11px] font-bold uppercase tracking-wide text-emerald-800">
                                        <span class="inline-flex items-center gap-2">
                                            <span>Already Shared with Client ({{ $sharedApplications->count() }})</span>
                                            <span class="rounded-full bg-white/90 px-2 py-0.5 text-[10px] font-semibold normal-case tracking-normal text-emerald-700 ring-1 ring-emerald-200"
                                                  x-text="showAlreadyShared ? 'Showing all {{ $sharedApplications->count() }}' : 'Click to expand list'"></span>
                                        </span>
                                        <span class="inline-flex items-center gap-1 rounded-md border border-emerald-300 bg-white px-2.5 py-0.5 text-[10px] font-bold normal-case tracking-normal text-emerald-700">
                                            <span x-text="showAlreadyShared ? 'Hide ▲' : 'Show ▼'"></span>
                                        </span>
                                    </button>
                                </td>
                            </tr>
                            @foreach($sharedApplications as $sIdx => $app)
                                @php
                                    $sharedRowSearchText = strtolower(trim(($app->candidate?->full_name ?? '').' '.($app->candidate?->mobile_number ?? '').' '.($app->candidate?->email ?? '').' '.($app->recruiter?->name ?? '')));
                                @endphp
                                <tr x-show="(showAlreadyShared || candidateSearch.trim() !== '') && matchesSearch(@js($sharedRowSearchText))"
                                    x-cloak
                                    @click="toggleRow({{ $app->id }})"
                                    :class="selectedIds.includes({{ $app->id }}) ? 'bg-emerald-50/70 text-slate-800' : 'bg-slate-50/50 text-slate-500 hover:bg-emerald-50/30'"
                                    class="cursor-pointer transition-colors">
                                    <td class="px-4 py-3" @click.stop>
                                        <input type="checkbox"
                                               name="application_ids[]"
                                               value="{{ $app->id }}"
                                               :checked="selectedIds.includes({{ $app->id }})"
                                               @change="toggleOne({{ $app->id }}, $event.target.checked)"
                                               class="size-4 rounded border-slate-300 text-emerald-600 focus:ring-emerald-500">
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span class="inline-flex items-center gap-1 rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-800">
                                            ✓ Shared{{ $app->clientSubmission?->submitted_at ? ' · '.$app->clientSubmission->submitted_at->timezone('Asia/Kolkata')->format('j M') : '' }}
                                        </span>
                                    </td>
                                    @foreach($columns as $col)
                                        <td class="whitespace-nowrap px-4 py-3">
                                            {{ \App\Http\Controllers\JobRequirementController::resolveTableColumnValue($col['value'], $app, $unsharedApplications->count() + $sIdx + 1) }}
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        @endif

                        @if($unsharedApplications->isEmpty() && $sharedApplications->isEmpty())
                            <tr>
                                <td colspan="{{ count($columns) + 2 }}" class="px-4 py-10 text-center text-slate-400">
                                    No candidates available to share. Add candidates to this job first.
                                </td>
                            </tr>
                        @endif
                    </tbody>
                </table>
            </div>
        </div>

        {{-- Share via Email Panel (Exact Screenshot 6) --}}
        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-2xs">
            <div class="flex items-center justify-between border-b border-slate-200 px-5 pt-3">
                <span class="inline-block border-b-2 border-slate-900 pb-2.5 text-sm font-bold text-slate-900">Share via Email</span>
                @if(!empty($hasSavedTemplate))
                    <span class="mb-2 rounded-full bg-emerald-50 border border-emerald-200 px-2.5 py-0.5 text-[10px] font-bold text-emerald-700">✓ Last edited email remembered for this job</span>
                @endif
            </div>

            <div class="space-y-4 p-5">
                {{-- Dynamic Placeholder Guide --}}
                <div class="rounded-lg border border-slate-200 bg-slate-50/80 p-3.5 text-[11px] text-slate-600 space-y-1">
                    <div>• <code class="font-mono font-semibold text-violet-700">@{{candidates_table}}</code> : Automatically inserts the selected candidates table right here (above Warm Regards)</div>
                    <div>• <code class="font-mono font-semibold text-violet-700">@{{recruiter_name}}</code> : Use this for adding name of user who is sending email</div>
                    <div>• <code class="font-mono font-semibold text-violet-700">@{{recruiter_email}}</code> : Use this for adding email of user who is sending email</div>
                    <div>• <code class="font-mono font-semibold text-violet-700">@{{recruiter_phone}}</code> : Use this for adding phone of user who is sending email</div>
                    <div>• <code class="font-mono font-semibold text-violet-700">@{{recruiter_designation}}</code> : Use this for adding designation of user who is sending email</div>
                </div>

                <div class="space-y-3">
                    <div>
                        <div class="mb-1 flex items-center justify-between">
                            <label class="font-semibold text-slate-600">From (Fixed Official Sender)</label>
                            <span class="rounded bg-violet-100 px-2 py-0.5 text-[10px] font-bold text-violet-700">Locked: orbitouch.neetu@gmail.com</span>
                        </div>
                        <input type="email" name="from_email" value="orbitouch.neetu@gmail.com" readonly class="field cursor-not-allowed bg-slate-100 font-semibold text-slate-700 text-xs">
                    </div>

                    <div>
                        <label class="mb-1 block font-semibold text-slate-600">To <span class="text-rose-600">*</span> <span class="font-normal text-slate-400">(Enter any client email or multiple emails separated by comma)</span></label>
                        <input type="text" name="to_emails" value="{{ old('to_emails', $defaultTo) }}" required placeholder="e.g. client.hr@company.com, manager@company.com" class="field text-xs">
                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block font-semibold text-slate-600">Cc</label>
                            <input type="text" name="cc_emails" value="{{ old('cc_emails', $defaultCc ?? '') }}" placeholder="CC email(s), optional" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-600">Bcc</label>
                            <input type="text" name="bcc_emails" value="{{ old('bcc_emails', $defaultBcc ?? '') }}" placeholder="BCC email(s), optional" class="field text-xs">
                        </div>
                    </div>

                    <div>
                        <label class="mb-1 block font-semibold text-slate-600">Subject <span class="text-rose-600">*</span></label>
                        <input type="text" name="subject" value="{{ old('subject', $defaultSubject) }}" required class="field text-xs font-semibold">
                    </div>

                    <div>
                        <label class="mb-1 block font-semibold text-slate-600">Email Body <span class="font-normal text-slate-400">(Selected candidates table is automatically attached below this text)</span></label>
                        <textarea name="body" rows="8" required class="field font-sans text-xs leading-relaxed">{{ old('body', $defaultBody) }}</textarea>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-slate-200 bg-slate-50 p-3.5">
                        <label class="inline-flex items-center gap-2 font-semibold text-slate-700">
                            <input type="checkbox" name="attach_resumes" value="1" checked class="size-4 rounded border-slate-300 text-emerald-600">
                            <span>Automatically attach selected candidates' resumes</span>
                        </label>
                        <div class="flex flex-wrap items-center gap-2">
                            <label class="font-semibold text-slate-600">Additional Attachment (Optional):</label>
                            <input type="file" name="extra_attachment" class="text-[11px]">
                        </div>
                    </div>
                </div>

                <div class="flex justify-end border-t border-slate-100 pt-3">
                    <button type="submit"
                            :disabled="selectedIds.length === 0 || sending"
                            class="rounded-lg bg-emerald-600 px-6 py-2.5 text-xs font-bold text-white shadow-sm transition hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50">
                        <span x-show="!sending">📧 Send Email to Client (<span x-text="selectedIds.length"></span> Candidate(s))</span>
                        <span x-show="sending" x-cloak>⏳ Sharing Candidates...</span>
                    </button>
                </div>
            </div>
        </div>
    </form>
</div>
@endsection
