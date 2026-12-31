@extends('layouts.app')
@section('title', 'Share Candidates on ' . $job->title . ' @ ' . ($job->client?->company_name ?? ''))
@section('hide_page_header', true)

@section('content')
@php
    $unsharedApplications = $unsharedApplications ?? $applications->filter(fn ($a) => ! $a->clientSubmission)->values();
    $sharedApplications = $sharedApplications ?? $applications->filter(fn ($a) => (bool) $a->clientSubmission)->values();
    $allAppIds = $applications->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    $sharedIds = $sharedApplications->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
@endphp
<div x-data="candidateShare({
    allIds: @js($allAppIds),
    sharedIds: @js($sharedIds),
    selectedIds: [],
    showAlreadyShared: false,
    hasSavedTemplate: @js($hasSavedTemplate),
    liveId: @js($latestShareEmailLog?->id),
    liveStatus: @js($latestShareEmailLog?->delivery_status ?? 'none'),
    liveMessage: @js($latestShareEmailLog?->smtp_response ?? ''),
    liveSentAt: @js($latestShareEmailLog?->sent_at?->timezone('Asia/Kolkata')->format('j M, g:i A') ?? ''),
    statusUrl: @js(route('jobs.share.status', $job)),
})" class="space-y-4 text-xs">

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

    <div x-show="!submittedHere && liveStatus !== 'none'" x-cloak role="status"
         class="flex flex-wrap items-center gap-2 rounded-xl border px-4 py-2.5 text-xs"
         :class="busy ? 'border-indigo-200 bg-indigo-50 text-indigo-900' : liveStatus === 'smtp_accepted' ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-rose-200 bg-rose-50 text-rose-800'">
        <span class="font-bold" x-text="busy ? 'Email in progress' : 'Last email'"></span>
        <span x-text="liveMessage"></span>
        <span x-show="liveSentAt" x-text="liveSentAt"></span>
        <button type="button" x-show="liveStatus === 'unknown'" @click="trackDelivery()" class="font-semibold underline">Check status</button>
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
    <form method="POST" action="{{ route('jobs.share.send', $job) }}" enctype="multipart/form-data" @submit.prevent="submitShare($event.target)" class="space-y-5">
        @csrf

        {{-- Select Candidates Table (Unshared on TOP, Already Shared separated at BOTTOM; None pre-selected) --}}
        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-2xs">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-slate-50/70 px-4 py-2.5 text-[11px]">
                <div class="flex flex-wrap items-center gap-2 font-semibold text-slate-700">
                    <span x-text="'Not Shared Yet: ' + unsharedIds.length" class="rounded-full bg-violet-100 px-2.5 py-0.5 text-violet-800">Not Shared Yet: {{ $unsharedApplications->count() }}</span>
                    <span x-text="'Already Shared: ' + sharedIds.size" class="rounded-full bg-emerald-100 px-2.5 py-0.5 text-emerald-800">Already Shared: {{ $sharedApplications->count() }}</span>
                    <input type="text"
                           x-model="candidateSearch"
                           @keydown.enter.prevent
                           placeholder="Search candidate name, phone..."
                           class="w-52 rounded-lg border border-slate-200 bg-white px-2.5 py-1 text-xs font-normal text-slate-800 placeholder:text-slate-400 focus:border-violet-400 focus:outline-none focus:ring-2 focus:ring-violet-100">
                </div>
                <div class="flex items-center gap-2">
                    @if($unsharedApplications->isNotEmpty())
                        <button type="button" @click="selectUnshared()" x-show="unsharedIds.length" x-text="'Select Unshared (' + unsharedIds.length + ')'" class="rounded-md border border-violet-300 bg-white px-2.5 py-1 font-semibold text-violet-700 hover:bg-violet-50">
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
                    @foreach ([$unsharedApplications, $sharedApplications] as $group => $rows)
                        <tbody>
                            @if ($group === 0)
                                <tr class="bg-violet-50/50" x-show="unsharedIds.length">
                                    <td colspan="{{ count($columns) + 2 }}" class="px-4 py-2 text-[11px] font-bold uppercase tracking-wide text-violet-800"
                                        x-text="'Not Shared Yet (' + unsharedIds.length + ')'">
                                        Not Shared Yet ({{ $unsharedApplications->count() }})
                                    </td>
                                </tr>
                            @else
                                <tr x-show="sharedIds.size" x-cloak class="border-t-2 border-emerald-200 bg-emerald-50/70 transition hover:bg-emerald-100/70">
                                    <td colspan="{{ count($columns) + 2 }}" class="p-0">
                                        <button type="button" @click="showAlreadyShared = !showAlreadyShared" :aria-expanded="showAlreadyShared"
                                                class="flex w-full items-center justify-between gap-2 px-4 py-2.5 text-left text-[11px] font-bold uppercase tracking-wide text-emerald-800">
                                            <span x-text="'Already Shared with Client (' + sharedIds.size + ')'">Already Shared with Client ({{ $sharedApplications->count() }})</span>
                                            <span class="rounded-full bg-white/90 px-2 py-0.5 text-[10px] font-bold normal-case text-emerald-700" x-text="showAlreadyShared ? 'Hide ▲' : 'Show ▼'"></span>
                                        </button>
                                    </td>
                                </tr>
                            @endif
                        </tbody>
                        <tbody x-ref="{{ $group === 0 ? 'unsharedRows' : 'sharedRows' }}" class="divide-y divide-slate-100">
                            @foreach ($rows as $idx => $app)
                                @php
                                    $rowSearchText = strtolower(trim(($app->candidate?->full_name ?? '').' '.($app->candidate?->mobile_number ?? '').' '.($app->candidate?->email ?? '').' '.($app->recruiter?->name ?? '')));
                                    $serialNo = ($group === 0 ? 0 : $unsharedApplications->count()) + $idx + 1;
                                @endphp
                                <tr data-id="{{ $app->id }}" x-cloak
                                    x-show="(!sharedIds.has({{ $app->id }}) || showAlreadyShared || candidateSearch.trim()) && matchesSearch(@js($rowSearchText))"
                                    @click="toggleRow({{ $app->id }})"
                                    :class="selectedIds.includes({{ $app->id }}) ? 'bg-violet-50/80' : 'hover:bg-violet-50/30'"
                                    class="cursor-pointer transition-colors">
                                    <td class="px-4 py-3" @click.stop>
                                        <input type="checkbox" name="application_ids[]" value="{{ $app->id }}"
                                               :checked="selectedIds.includes({{ $app->id }})"
                                               @change="toggleOne({{ $app->id }}, $event.target.checked)"
                                               class="size-4 rounded border-slate-300 text-violet-600 focus:ring-violet-500">
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span x-show="!sharedIds.has({{ $app->id }})" class="inline-flex items-center rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[10px] font-bold text-amber-700">Not Shared</span>
                                        <span x-show="sharedIds.has({{ $app->id }})" class="inline-flex items-center rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-800">
                                            ✓ Shared{{ $app->clientSubmission?->submitted_at ? ' · '.$app->clientSubmission->submitted_at->timezone('Asia/Kolkata')->format('j M') : '' }}
                                        </span>
                                    </td>
                                    @foreach ($columns as $col)
                                        <td class="whitespace-nowrap px-4 py-3 text-slate-700">
                                            {{ \App\Http\Controllers\JobRequirementController::resolveTableColumnValue($col['value'], $app, $serialNo) }}
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                    @if ($applications->isEmpty())
                        <tbody>
                            <tr>
                                <td colspan="{{ count($columns) + 2 }}" class="px-4 py-10 text-center text-slate-400">
                                    No candidates available to share. Add candidates to this job first.
                                </td>
                            </tr>
                        </tbody>
                    @endif
                </table>
            </div>
        </div>

        {{-- Share via Email Panel (Exact Screenshot 6) --}}
        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-2xs">
            <div class="flex items-center justify-between border-b border-slate-200 px-5 pt-3">
                <span class="inline-block border-b-2 border-slate-900 pb-2.5 text-sm font-bold text-slate-900">Share via Email</span>
                <span x-show="hasSavedTemplate" x-cloak class="mb-2 rounded-full bg-emerald-50 border border-emerald-200 px-2.5 py-0.5 text-[10px] font-bold text-emerald-700">✓ Email template saved for this job</span>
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
                            <input type="hidden" name="attach_resumes" value="0">
                            <input type="checkbox" name="attach_resumes" value="1" checked class="size-4 rounded border-slate-300 text-emerald-600">
                            <span>Automatically attach selected candidates' resumes</span>
                        </label>
                        <div class="flex flex-wrap items-center gap-2">
                            <label class="font-semibold text-slate-600">Additional Attachment (Optional):</label>
                            <input type="file" name="extra_attachment" x-ref="extra" class="text-[11px]">
                        </div>
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-end gap-3 border-t border-slate-100 pt-3">
                    <div x-show="submittedHere" x-cloak role="status" aria-live="polite" class="flex flex-1 flex-wrap items-center gap-2 rounded-lg px-3 py-2.5 font-medium"
                         :class="busy ? 'bg-indigo-50 text-indigo-900' : liveStatus === 'smtp_accepted' ? 'bg-emerald-50 text-emerald-900' : 'bg-rose-50 text-rose-800'">
                        <span x-show="busy" class="inline-block size-3 animate-spin rounded-full border-2 border-indigo-600 border-t-transparent"></span>
                        <span x-text="liveMessage"></span>
                        <span x-show="liveSentAt" x-text="liveSentAt"></span>
                        <button type="button" x-show="liveStatus === 'unknown'" @click="trackDelivery()" class="font-semibold underline">Check status</button>
                    </div>
                    <button type="submit"
                            :disabled="selectedIds.length === 0 || busy"
                            :aria-busy="busy"
                            class="rounded-lg bg-emerald-600 px-6 py-2.5 text-xs font-bold text-white shadow-sm transition hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50">
                        <span x-show="!busy">Send Email to Client (<span x-text="selectedIds.length"></span>)</span>
                        <span x-show="busy" x-cloak x-text="liveStatus === 'submitting' ? 'Submitting…' : liveStatus === 'queued' ? 'Queued' : 'Checking delivery…'"></span>
                    </button>
                </div>
            </div>
        </div>
    </form>
</div>
@endsection
