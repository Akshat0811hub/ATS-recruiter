@extends('layouts.app')
@section('title', 'Candidates - ' . $job->title . ' @ ' . ($job->client?->company_name ?? ''))
@section('hide_page_header', true)

@section('content')
<div x-data="{ resumeModal: null }" class="space-y-4 text-xs">
    {{-- Header Bar --}}
    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-2xs">
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('jobs.show', $job) }}" class="font-semibold text-violet-700 hover:underline">← Kanban Tracker</a>
            <span class="text-slate-300">|</span>
            <h1 class="text-sm font-bold text-slate-900 sm:text-base">
                Candidates - {{ $job->title }} @ {{ $job->client?->company_name }} ({{ $job->job_code }})
            </h1>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('jobs.table.customize', $job) }}" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-slate-100 px-3.5 py-2 font-semibold text-slate-700 transition hover:bg-slate-200">
                ⚙ Customize Table
            </a>
            <a href="{{ route('jobs.share', $job) }}" class="inline-flex items-center gap-1.5 rounded-lg bg-violet-600 px-3.5 py-2 font-semibold text-white shadow-2xs transition hover:bg-violet-700">
                ➤ Share with Client
            </a>
            <a href="{{ route('jobs.table.export', array_merge(['job' => $job->id], request()->query())) }}" class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3.5 py-2 font-semibold text-white shadow-2xs transition hover:bg-emerald-700">
                ⬇ Export
            </a>
        </div>
    </div>

    {{-- Filter Bar (Exact Screenshot 3) --}}
    <form method="GET" action="{{ route('jobs.table', $job) }}" class="grid grid-cols-1 gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-2xs sm:grid-cols-2 lg:grid-cols-7">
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
                    <option value="{{ $sKey }}" @selected(request('stage') === $sKey)>{{ $sLabel }}</option>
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
        <div class="flex items-end gap-2">
            <button type="submit" class="h-9 flex-1 rounded-lg bg-emerald-600 px-4 font-bold text-white shadow-2xs transition hover:bg-emerald-700">Filter</button>
            @if(request()->anyFilled(['stage', 'from_date', 'to_date', 'recruiter_id', 'location']) || request('status_filter') === 'all')
                <a href="{{ route('jobs.table', $job) }}" class="inline-flex h-9 items-center rounded-lg border border-slate-300 px-3 font-semibold text-slate-600 hover:bg-slate-50">Reset</a>
            @endif
        </div>
    </form>

    {{-- Customizable Candidates Table --}}
    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-2xs">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="border-b border-slate-200 bg-slate-50 font-bold text-slate-700">
                    <tr>
                        <th class="whitespace-nowrap px-4 py-3">Resume</th>
                        @foreach($columns as $col)
                            <th class="whitespace-nowrap px-4 py-3">{{ $col['name'] }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($applications as $idx => $app)
                        @php $cand = $app->candidate; @endphp
                        <tr class="hover:bg-violet-50/30">
                            <td class="whitespace-nowrap px-4 py-3">
                                <div class="inline-flex items-center gap-1.5">
                                    @if($cand)
                                        <a href="{{ route('candidates.show', $cand) }}" class="flex size-7 items-center justify-center rounded border border-sky-300 bg-sky-50 font-bold text-sky-700 hover:bg-sky-600 hover:text-white" title="Full Profile">ℹ</a>
                                    @endif
                                    @if($cand?->primaryResume)
                                        <button type="button"
                                                @click="resumeModal = {{ Js::from([
                                                    'title' => $cand->full_name . ' — Resume',
                                                    'filename' => $cand->primaryResume->original_filename,
                                                    'preview_url' => route('documents.preview', $cand->primaryResume->storage_record_id),
                                                    'download_url' => route('documents.download', $cand->primaryResume->storage_record_id),
                                                ]) }}"
                                                class="flex size-7 items-center justify-center rounded border border-emerald-300 bg-emerald-50 font-bold text-emerald-700 hover:bg-emerald-600 hover:text-white"
                                                title="View Resume Inline">👁</button>
                                    @else
                                        <span class="flex size-7 items-center justify-center rounded border border-slate-200 bg-slate-50 text-slate-300" title="No resume">—</span>
                                    @endif
                                    @if($cand)
                                        <a href="{{ route('candidates.show', $cand) }}" class="flex size-7 items-center justify-center rounded border border-amber-300 bg-amber-50 font-bold text-amber-700 hover:bg-amber-500 hover:text-white" title="Edit Candidate">✎</a>
                                    @endif
                                </div>
                            </td>
                            @foreach($columns as $col)
                                <td class="whitespace-nowrap px-4 py-3 text-slate-700">
                                    {{ \App\Http\Controllers\JobRequirementController::resolveTableColumnValue($col['value'], $app, $idx + 1) }}
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ count($columns) + 1 }}" class="px-4 py-12 text-center text-slate-400">
                                No candidates match your current filter.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @include('candidates.partials.resume-viewer-modal')
</div>
@endsection
