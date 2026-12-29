@extends('layouts.app')
@section('title', $candidate->full_name . ' (' . $candidate->candidate_code . ')')
@section('hide_page_header', true)

@section('content')
@php
    $custom = is_array($candidate->custom_fields_data) ? $candidate->custom_fields_data : [];
    $curLacs = $candidate->current_ctc ? round(((float) $candidate->current_ctc) / 100000, 2) : '';
    $expLacs = $candidate->expected_ctc ? round(((float) $candidate->expected_ctc) / 100000, 2) : '';
    $hike = $custom['hike_percent'] ?? (($curLacs > 0 && $expLacs > 0) ? round((($expLacs - $curLacs) / $curLacs) * 100) : '');
    $experiences = ! empty($custom['experiences'])
        ? array_map(fn ($e) => [
            'company' => $e['company'] ?? '',
            'title' => $e['title'] ?? '',
            'location' => $e['location'] ?? '',
            'from' => $e['from'] ?? '',
            'until' => $e['until'] ?? '',
        ], $custom['experiences'])
        : [
            ['company' => $candidate->current_employer ?? '', 'title' => $candidate->current_designation ?? '', 'location' => $candidate->current_location ?? '', 'from' => '', 'until' => ''],
        ];
    $academics = ! empty($custom['academics']) ? $custom['academics'] : [
        ['education' => $candidate->qualifications ?? '', 'college' => '', 'passing_year' => ''],
    ];
    $editPayload = [
        'id' => $candidate->id,
        'full_name' => $candidate->full_name,
        'mobile_number' => $candidate->mobile_number,
        'alternate_number' => $candidate->alternate_number ?? '',
        'email' => $candidate->email ?? '',
        'current_location' => $candidate->current_location ?? '',
        'preferred_location' => $candidate->preferred_location ?? '',
        'total_experience' => $candidate->total_experience ?? '',
        'relevant_experience' => $candidate->relevant_experience ?? '',
        'notice_period_days' => $candidate->notice_period_days ?? '',
        'currency' => $candidate->currency ?: 'INR',
        'pay_duration' => $custom['pay_duration'] ?? 'Yearly',
        'current_ctc_lakhs' => $curLacs,
        'expected_ctc_lakhs' => $expLacs,
        'hike_percent' => $hike,
        'skills_csv' => $candidate->skills->pluck('skill_name')->implode(', '),
        'may_also_know' => $custom['may_also_know'] ?? '',
        'labels' => $custom['labels'] ?? '',
        'experiences' => $experiences,
        'academics' => $academics,
        'offer_in_hand' => $custom['offer_in_hand'] ?? '',
        'naukri_url' => $custom['naukri_url'] ?? '',
        'linkedin_url' => $custom['linkedin_url'] ?? '',
        'portfolio_url' => $custom['portfolio_url'] ?? '',
        'source' => $candidate->source ?: 'By Recruiter',
        'last_working_date' => $candidate->last_working_date?->format('Y-m-d') ?? '',
        'gender' => $custom['gender'] ?? '',
        'age' => $custom['age'] ?? '',
        'resume_url' => $candidate->primaryResume ? route('documents.download', $candidate->primaryResume->storage_record_id) : null,
        'resume_filename' => $candidate->primaryResume?->original_filename,
        'new_resume_name' => '',
    ];
@endphp

<div x-data="{ editCandidate: null, resumeModal: null, showDeleteModal: false }" class="space-y-5 text-xs">
    {{-- Clean Candidate Profile Header --}}
    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-2xs">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="space-y-1.5">
                <div class="flex flex-wrap items-center gap-2">
                    <a href="{{ route('candidates.index') }}" class="font-semibold text-violet-700 hover:underline">← Talent Pool</a>
                    <span class="text-slate-300">|</span>
                    <span class="rounded bg-slate-900 px-2 py-0.5 font-mono font-bold text-white">{{ $candidate->candidate_code }}</span>
                    <span class="rounded bg-violet-100 px-2 py-0.5 text-[10px] font-bold uppercase text-violet-800">{{ str_replace('_', ' ', $candidate->current_stage) }}</span>
                    <span class="rounded bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-600">Source: {{ $candidate->source ?: 'By Recruiter' }}</span>
                </div>
                <h1 class="text-lg font-bold text-slate-900">{{ $candidate->full_name }}</h1>
                <div class="flex flex-wrap items-center gap-4 text-slate-600">
                    <a href="tel:{{ $candidate->mobile_number }}" class="font-bold text-violet-700 hover:underline">📞 {{ $candidate->mobile_number }}</a>
                    @if($candidate->alternate_number)
                        <span>Alt: {{ $candidate->alternate_number }}</span>
                    @endif
                    @if($candidate->email)
                        <a href="mailto:{{ $candidate->email }}" class="hover:underline">✉ {{ $candidate->email }}</a>
                    @endif
                    <span>📍 {{ $candidate->current_location ?: 'Location N/A' }}@if($candidate->preferred_location) · Pref: {{ $candidate->preferred_location }}@endif</span>
                    <span>👤 Sourced by: <strong>{{ $candidate->assignedRecruiter?->name ?? 'Unassigned' }}</strong></span>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <a href="https://wa.me/91{{ substr(preg_replace('/\D+/', '', (string) $candidate->mobile_number), -10) }}" target="_blank"
                   class="rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-2 font-semibold text-emerald-700 hover:bg-emerald-600 hover:text-white">
                    💬 WhatsApp
                </a>
                @if($candidate->primaryResume)
                    <button type="button"
                            @click="resumeModal = {{ Js::from([
                                'title' => $candidate->full_name . ' — Resume (v' . $candidate->primaryResume->version_number . ')',
                                'filename' => $candidate->primaryResume->original_filename,
                                'preview_url' => route('documents.preview', $candidate->primaryResume->storage_record_id),
                                'download_url' => route('documents.download', $candidate->primaryResume->storage_record_id),
                            ]) }}"
                            class="rounded-lg bg-violet-600 px-3.5 py-2 font-semibold text-white shadow-xs transition hover:bg-violet-700">
                        👁 View Resume
                    </button>
                    <a href="{{ route('documents.download', $candidate->primaryResume->storage_record_id) }}"
                       class="rounded-lg border border-slate-300 bg-white px-3 py-2 font-semibold text-slate-700 hover:bg-slate-50">
                        ⬇ Download
                    </a>
                @elseif(!empty($custom['external_resume_url']))
                    <a href="{{ $custom['external_resume_url'] }}" target="_blank" rel="noopener noreferrer"
                       class="rounded-lg bg-violet-600 px-3.5 py-2 font-semibold text-white shadow-xs transition hover:bg-violet-700">
                        👁 View Resume ↗
                    </a>
                @endif
                <button type="button"
                        @click="editCandidate = {{ Js::from($editPayload) }}"
                        class="rounded-lg bg-emerald-600 px-4 py-2 font-bold text-white shadow-xs transition hover:bg-emerald-700">
                    ✎ Edit Profile
                </button>
                @php $candEffUser = \App\Services\RecruitmentAccess::effectiveUser() ?? auth()->user(); @endphp
                @if($candEffUser && ($candEffUser->isSuperAdmin() || $candEffUser->hasPermission(\App\Models\Permission::CANDIDATES_DELETE)))
                    <button type="button"
                            @click="showDeleteModal = true"
                            class="rounded-lg border border-rose-300 bg-rose-50 px-3.5 py-2 font-semibold text-rose-700 transition hover:bg-rose-600 hover:text-white">
                        🗑 Delete Candidate
                    </button>
                @endif
            </div>
        </div>

        {{-- Duplicate Candidate Alert (Admin / Manager Merge) --}}
        @if($potentialDuplicates->isNotEmpty())
            <div class="mt-4 rounded-xl border border-amber-300 bg-amber-50 p-3.5">
                <div class="mb-2 font-bold text-amber-900">⚠️ Potential Duplicate Candidate(s) Detected ({{ $potentialDuplicates->count() }})</div>
                <div class="space-y-2">
                    @foreach($potentialDuplicates as $dup)
                        <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-amber-200 bg-white p-2.5">
                            <div>
                                <a href="{{ route('candidates.show', $dup) }}" class="font-bold text-violet-700 hover:underline">{{ $dup->candidate_code }} — {{ $dup->full_name }}</a>
                                <span class="ml-2 text-slate-500">{{ $dup->mobile_number }} · {{ $dup->email }}</span>
                            </div>
                            @if(auth()->user()->hasRole(['super_admin', 'manager']))
                                <form method="POST" action="{{ route('candidates.merge', $candidate) }}">
                                    @csrf
                                    <input type="hidden" name="duplicate_candidate_id" value="{{ $dup->id }}">
                                    <button type="submit" class="rounded bg-rose-600 px-3 py-1 text-[11px] font-semibold text-white">Merge into {{ $candidate->candidate_code }}</button>
                                </form>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </div>

    {{-- Main Clean 2-Column Layout (NO Call Discussion, NO Recruiter Notes, NO Activity Timeline) --}}
    <div class="grid grid-cols-1 gap-5 lg:grid-cols-12">
        {{-- Left Column: Complete Candidate Profile Details (Matches Edit Profile Fields) --}}
        <div class="space-y-5 lg:col-span-7">
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-2xs space-y-5">
                <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                    <h2 class="text-sm font-bold text-slate-900">Profile Details</h2>
                    <button type="button" @click="editCandidate = {{ Js::from($editPayload) }}" class="font-semibold text-emerald-700 hover:underline">Edit Profile</button>
                </div>

                <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                    <div>
                        <div class="text-[10px] font-semibold uppercase text-slate-400">Experience</div>
                        <div class="mt-0.5 font-bold text-slate-900">{{ $candidate->total_experience !== null ? $candidate->total_experience.' Years' : '—' }}</div>
                    </div>
                    <div>
                        <div class="text-[10px] font-semibold uppercase text-slate-400">Current CTC</div>
                        <div class="mt-0.5 font-bold text-slate-900">{{ $curLacs !== '' ? '₹' . number_format((float) $curLacs, 2) . ' L/Yr' : '—' }}</div>
                    </div>
                    <div>
                        <div class="text-[10px] font-semibold uppercase text-slate-400">Expected CTC</div>
                        <div class="mt-0.5 font-bold text-emerald-700">
                            {{ $expLacs !== '' ? '₹' . number_format((float) $expLacs, 2) . ' L/Yr' : '—' }}
                            @if($hike !== '') <span class="text-[10px] text-slate-500">({{ $hike }}% hike)</span> @endif
                        </div>
                    </div>
                    <div>
                        <div class="text-[10px] font-semibold uppercase text-slate-400">Notice Period</div>
                        <div class="mt-0.5 font-bold text-slate-900">{{ $candidate->notice_period_days !== null ? $candidate->notice_period_days . ' Days' : 'Not provided' }}</div>
                    </div>
                    <div>
                        <div class="text-[10px] font-semibold uppercase text-slate-400">Current City</div>
                        <div class="mt-0.5 font-semibold text-slate-800">{{ $candidate->current_location ?: '—' }}</div>
                    </div>
                    <div>
                        <div class="text-[10px] font-semibold uppercase text-slate-400">Looking for Jobs In</div>
                        <div class="mt-0.5 font-semibold text-slate-800">{{ $candidate->preferred_location ?: '—' }}</div>
                    </div>
                    <div>
                        <div class="text-[10px] font-semibold uppercase text-slate-400">Offer in Hand</div>
                        <div class="mt-0.5 font-semibold text-slate-800">{{ $custom['offer_in_hand'] ?? '—' }}</div>
                    </div>
                    <div>
                        <div class="text-[10px] font-semibold uppercase text-slate-400">Last Working Date</div>
                        <div class="mt-0.5 font-semibold text-slate-800">{{ $candidate->last_working_date?->format('d M Y') ?? '—' }}</div>
                    </div>
                </div>

                {{-- Skills --}}
                @if($candidate->skills->isNotEmpty() || !empty($custom['may_also_know']) || !empty($custom['labels']))
                    <div class="border-t border-slate-100 pt-4 space-y-2">
                        <div class="text-[10px] font-semibold uppercase text-slate-400">Key Skills</div>
                        <div class="flex flex-wrap gap-1.5">
                            @foreach($candidate->skills as $sk)
                                <span class="rounded-md bg-violet-50 px-2.5 py-1 font-semibold text-violet-800">{{ $sk->skill_name }}</span>
                            @endforeach
                            @if(!empty($custom['may_also_know']))
                                <span class="rounded-md bg-slate-100 px-2.5 py-1 text-slate-600">Also knows: {{ $custom['may_also_know'] }}</span>
                            @endif
                            @if(!empty($custom['labels']))
                                <span class="rounded-md bg-emerald-50 px-2.5 py-1 font-semibold text-emerald-700">{{ $custom['labels'] }}</span>
                            @endif
                        </div>
                    </div>
                @endif

                {{-- Experiences --}}
                <div class="border-t border-slate-100 pt-4 space-y-2">
                    <div class="text-xs font-bold text-slate-800">Experiences</div>
                    <div class="space-y-2">
                        @foreach($experiences as $exp)
                            @if(!empty($exp['company']) || !empty($exp['title']))
                                <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-100 bg-slate-50 px-3 py-2">
                                    <div>
                                        <span class="font-bold text-slate-900">{{ $exp['title'] ?: 'Role' }}</span>
                                        <span class="text-slate-500"> @ {{ $exp['company'] ?: 'Company' }}</span>
                                        @if(!empty($exp['location']))
                                            <span class="text-slate-500"> · {{ $exp['location'] }}</span>
                                        @endif
                                    </div>
                                    <span class="text-[11px] text-slate-500">{{ $exp['from'] ?: '—' }} → {{ $exp['until'] ?: 'Present' }}</span>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </div>

                {{-- Academic Details --}}
                <div class="border-t border-slate-100 pt-4 space-y-2">
                    <div class="text-xs font-bold text-slate-800">Academic Details</div>
                    <div class="space-y-2">
                        @foreach($academics as $ac)
                            @if(!empty($ac['education']) || !empty($ac['college']))
                                <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-100 bg-slate-50 px-3 py-2">
                                    <div>
                                        <span class="font-bold text-slate-900">{{ $ac['education'] ?: 'Degree' }}</span>
                                        @if(!empty($ac['college'])) <span class="text-slate-500"> · {{ $ac['college'] }}</span> @endif
                                    </div>
                                    <span class="text-[11px] text-slate-500">{{ $ac['passing_year'] ?: '' }}</span>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </div>

                {{-- Additional Details --}}
                <div class="grid grid-cols-2 gap-3 border-t border-slate-100 pt-4 sm:grid-cols-3">
                    <div><span class="text-[10px] uppercase text-slate-400">Gender / Age</span><div class="font-semibold text-slate-800">{{ ($custom['gender'] ?? 'Not Mentioned') ?: 'Not Mentioned' }} @if(!empty($custom['age'])) · {{ $custom['age'] }} yrs @endif</div></div>
                    <div><span class="text-[10px] uppercase text-slate-400">Naukri Profile</span><div class="truncate font-semibold text-sky-700">{{ $custom['naukri_url'] ?? '—' }}</div></div>
                    <div><span class="text-[10px] uppercase text-slate-400">LinkedIn / Portfolio</span><div class="truncate font-semibold text-sky-700">{{ $custom['linkedin_url'] ?? $custom['portfolio_url'] ?? '—' }}</div></div>
                </div>
            </div>
        </div>

        {{-- Right Column: Job Applications + Resume Vault --}}
        <div class="space-y-5 lg:col-span-5">
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-2xs">
                <h2 class="mb-3 text-sm font-bold text-slate-900">Job Applications ({{ $candidate->applications->count() }})</h2>
                <form method="POST" action="{{ route('applications.store') }}" class="mb-4 flex flex-wrap items-center gap-2 border-b border-slate-100 pb-3">
                    @csrf
                    <input type="hidden" name="candidate_id" value="{{ $candidate->id }}">
                    <select name="job_requirement_id" required class="field flex-1 text-xs">
                        <option value="">-- Assign to Active Job Opening --</option>
                        @foreach($activeJobs as $aj)
                            <option value="{{ $aj->id }}">{{ $aj->job_code }} — {{ $aj->title }} ({{ $aj->client?->company_name }})</option>
                        @endforeach
                    </select>
                    <button type="submit" class="rounded-lg bg-violet-600 px-3.5 py-2 font-semibold text-white hover:bg-violet-700">+ Add to Job</button>
                </form>

                <div class="space-y-3">
                    @forelse($candidate->applications as $app)
                        <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 space-y-2.5">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <a href="{{ route('jobs.show', $app->jobRequirement) }}" class="font-bold text-slate-900 hover:text-violet-700 hover:underline">{{ $app->jobRequirement?->title }}</a>
                                    <div class="text-[11px] text-slate-500">{{ $app->jobRequirement?->client?->company_name }} · {{ $app->application_code }}</div>
                                </div>
                                <span class="rounded-full bg-violet-100 px-2.5 py-0.5 text-[10px] font-bold uppercase text-violet-800">{{ $app->stageLabel() }}</span>
                            </div>

                            <form method="POST" action="{{ route('applications.transition', $app) }}" class="flex items-center gap-1.5">
                                @csrf
                                <input type="hidden" name="lock_version" value="{{ $app->lock_version }}">
                                <select name="target_stage" class="field flex-1 text-xs">
                                    @foreach(\App\Models\CandidateApplication::allStages() as $sKey => $sLabel)
                                        <option value="{{ $sKey }}" @selected($app->pipeline_stage === $sKey)>{{ $sLabel }}</option>
                                    @endforeach
                                </select>
                                <button type="submit" class="rounded-lg bg-slate-900 px-3 py-1.5 font-semibold text-white">Move</button>
                            </form>
                        </div>
                    @empty
                        <div class="py-4 text-center text-slate-400">Not linked to any job opening yet.</div>
                    @endforelse
                </div>
            </div>

            {{-- Compact Resume Version History --}}
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-2xs">
                <h2 class="mb-3 text-sm font-bold text-slate-900">Resumes ({{ $candidate->resumeVersions->count() }})</h2>
                <form method="POST" action="{{ route('candidates.resumes.store', $candidate) }}" enctype="multipart/form-data" class="mb-3 flex items-center gap-2 border-b border-slate-100 pb-3">
                    @csrf
                    <input type="file" name="resume_file" required class="flex-1 text-[11px]">
                    <button type="submit" class="rounded-lg bg-emerald-600 px-3 py-1.5 font-semibold text-white hover:bg-emerald-700">Upload</button>
                </form>
                <div class="space-y-2">
                    @forelse($candidate->resumeVersions as $rv)
                        <div class="flex items-center justify-between rounded-lg border border-slate-100 bg-slate-50 px-3 py-2">
                            <div class="min-w-0">
                                <div class="truncate font-semibold text-slate-800">v{{ $rv->version_number }} — {{ $rv->original_filename }}</div>
                                <div class="text-[10px] text-slate-400">{{ $rv->created_at?->format('d M Y') }}</div>
                            </div>
                            <div class="flex shrink-0 items-center gap-2.5">
                                <button type="button"
                                        @click="resumeModal = {{ Js::from([
                                            'title' => $candidate->full_name . ' — Resume v' . $rv->version_number,
                                            'filename' => $rv->original_filename,
                                            'preview_url' => route('documents.preview', $rv->storage_record_id),
                                            'download_url' => route('documents.download', $rv->storage_record_id),
                                        ]) }}"
                                        class="font-bold text-violet-700 hover:underline">
                                    👁 View
                                </button>
                                <a href="{{ route('documents.download', $rv->storage_record_id) }}" class="font-semibold text-slate-600 hover:underline">⬇ Download</a>
                            </div>
                        </div>
                    @empty
                        <div class="text-slate-400">No resumes uploaded yet.</div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>

    {{-- Confirm Delete Candidate Modal --}}
    <div x-show="showDeleteModal" x-cloak role="dialog" aria-modal="true" @keydown.escape.window="showDeleteModal = false" class="dialog-backdrop">
        <div @click.away="showDeleteModal = false" class="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 text-xs shadow-2xl">
            <h3 class="text-base font-bold text-slate-900">Delete Candidate?</h3>
            <p class="mt-2 text-slate-600">
                Are you sure you want to delete <strong class="text-slate-900">{{ $candidate->full_name }}</strong> ({{ $candidate->candidate_code }})?
                This removes them from active job pipelines and Talent Pool (Super Admin can restore later from Recovery if needed).
            </p>
            <form method="POST" action="{{ route('candidates.destroy', $candidate) }}" class="mt-5 flex justify-end gap-2">
                @csrf
                @method('DELETE')
                <button type="button" @click="showDeleteModal = false" class="btn-secondary text-xs">Cancel</button>
                <button type="submit" class="rounded-lg bg-rose-600 px-4 py-2 text-xs font-semibold text-white hover:bg-rose-700">Yes, Delete Candidate</button>
            </form>
        </div>
    </div>

    {{-- IntelloHire Edit Candidate Modal (Screenshots 3 & 4) --}}
    @include('candidates.partials.edit-modal')

    {{-- Inline Resume Preview Modal (View without downloading!) --}}
    @include('candidates.partials.resume-viewer-modal')
</div>
@endsection
