@extends('layouts.app')
@section('title', $mode === 'edit' ? 'Edit Job Opening' : 'Add New Job')
@section('hide_page_header', true)

@section('content')
@php
    $isEdit = $mode === 'edit' && $job !== null;
    $custom = is_array($job?->custom_fields_data) ? $job->custom_fields_data : [];
    $hrPoc = $custom['hr_poc'] ?? [];
    $comm = $custom['commercial'] ?? [];

    $clientsMap = $clients->mapWithKeys(fn ($c) => [
        $c->id => [
            'id' => $c->id,
            'name' => $c->company_name,
            'industry' => $c->industry ?? '',
            'city' => $c->city ?? '',
            'hr_name' => $c->primary_hr_name ?? '',
            'hr_email' => $c->primary_hr_email ?? '',
            'hr_phone' => $c->primary_hr_phone ?? '',
            'fee_pct' => (float) ($c->placement_fee_percentage ?? 8.33),
            'flat_fee' => (float) ($c->flat_placement_fee ?? 0),
            'replacement_days' => (int) ($c->replacement_period_days ?? 90),
            'payment_days' => (int) ($c->payment_terms_days ?? 30),
        ],
    ]);

    $initialQuestions = $isEdit && $job->screeningQuestions->isNotEmpty()
        ? $job->screeningQuestions->map(fn ($q) => [
            'question' => $q->question,
            'type' => $q->question_type ?: 'text',
            'mandatory' => (bool) $q->is_mandatory,
        ])->values()->all()
        : [
            ['question' => 'What is your current CTC and expected CTC (in LPA)?', 'type' => 'text', 'mandatory' => true],
            ['question' => 'What is your official notice period (and is it negotiable)?', 'type' => 'text', 'mandatory' => true],
        ];

    $initialRounds = $isEdit && $job->interviewRoundDefinitions->isNotEmpty()
        ? $job->interviewRoundDefinitions->map(fn ($r) => [
            'name' => $r->round_name,
            'mode' => $r->interview_mode ?: 'video',
            'duration' => (int) ($r->default_duration_minutes ?: 45),
        ])->values()->all()
        : [
            ['name' => 'Round 1: HR Screening', 'mode' => 'telephonic', 'duration' => 30],
            ['name' => 'Round 2: Technical / Functional Round', 'mode' => 'video', 'duration' => 45],
            ['name' => 'Round 3: Final Management & Offer Discussion', 'mode' => 'face_to_face', 'duration' => 45],
        ];

    $allRecruiterIds = $recruiters->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    $initialAssignedIds = $isEdit
        ? $job->activeAssignments->pluck('recruiter_id')->map(fn ($id) => (int) $id)->values()->all()
        : [];
@endphp

<div x-data="{
    step: {{ $errors->any() ? 2 : ($isEdit ? 2 : 1) }},
    steps: [
        { num: 1, label: 'Select Client' },
        { num: 2, label: 'Create Job' },
        { num: 3, label: 'Additional Info' },
        { num: 4, label: 'Screening Questions' },
        { num: 5, label: 'Interview Rounds' },
        { num: 6, label: 'Assign Team' },
        { num: 7, label: 'HR POC Details' },
        { num: 8, label: 'Set Commercial' },
        { num: 9, label: 'Publish Job' }
    ],
    clientsData: @js($clientsMap),
    clientMode: @js(old('client_mode', 'existing')),
    clientId: @js((string) old('client_id', $selectedClientId ?? '')),
    newClientName: @js(old('new_client_name', '')),
    newClientIndustry: @js(old('new_client_industry', '')),
    newClientCity: @js(old('new_client_city', '')),

    title: @js(old('title', $job?->title ?? '')),
    openingsCount: @js(old('openings_count', $job?->openings_count ?? 2)),
    location: @js(old('location', $job?->location ?? 'Mumbai')),
    country: @js(old('country', $job?->country ?? 'India')),
    workMode: @js(old('work_mode', $job?->work_mode ?? 'onsite')),
    employmentType: @js(old('employment_type', $job?->employment_type ?? 'full_time')),
    minExp: @js(old('min_experience', $job?->min_experience ?? 2)),
    maxExp: @js(old('max_experience', $job?->max_experience ?? 6)),
    minLakhs: @js(old('min_ctc_lakhs', $job?->min_salary ? round(((float) $job->min_salary) / 100000, 2) : 4.0)),
    maxLakhs: @js(old('max_ctc_lakhs', $job?->max_salary ? round(((float) $job->max_salary) / 100000, 2) : 8.0)),

    industry: @js(old('industry', $job?->industry ?? '')),
    department: @js(old('department', $job?->department ?? '')),
    education: @js(old('required_education', $job?->required_education ?? 'Graduate / Post-Graduate')),
    skillsCsv: @js(old('required_skills_csv', is_array($job?->required_skills) ? implode(', ', $job->required_skills) : '')),
    noticePref: @js(old('notice_period_preference', $job?->notice_period_preference ?? 'Immediate to 30 Days')),
    genderPref: @js(old('gender_preference', $custom['gender_preference'] ?? 'Any')),
    priority: @js(old('priority', $job?->priority ?? 'high')),

    questions: @js($initialQuestions),
    rounds: @js($initialRounds),

    allRecruiterIds: @js($allRecruiterIds),
    selectedRecruiters: @js($initialAssignedIds),
    assignMode: @js($isEdit ? (count($initialAssignedIds) === count($allRecruiterIds) && count($allRecruiterIds) > 0 ? 'all' : (count($initialAssignedIds) > 0 ? 'selected' : 'none')) : 'all'),
    recruiterSearch: '',
    submissionTarget: 5,

    hrName: @js(old('hr_poc_name', $hrPoc['name'] ?? ($job?->client?->primary_hr_name ?? ''))),
    hrEmail: @js(old('hr_poc_email', $hrPoc['email'] ?? ($job?->client?->primary_hr_email ?? ''))),
    hrPhone: @js(old('hr_poc_phone', $hrPoc['phone'] ?? ($job?->client?->primary_hr_phone ?? ''))),
    hrDesignation: @js(old('hr_poc_designation', $hrPoc['designation'] ?? 'HR Manager')),

    commercialType: @js(old('commercial_type', $comm['type'] ?? 'percentage')),
    feePct: @js(old('placement_fee_percentage', $comm['fee_percentage'] ?? ($job?->client?->placement_fee_percentage ?? 8.33))),
    flatFee: @js(old('flat_placement_fee', $comm['flat_fee'] ?? ($job?->client?->flat_placement_fee ?? 0))),
    replacementDays: @js(old('replacement_period_days', $comm['replacement_days'] ?? ($job?->client?->replacement_period_days ?? 90))),
    paymentDays: @js(old('payment_terms_days', $comm['payment_days'] ?? ($job?->client?->payment_terms_days ?? 30))),
    publishStatus: @js($job?->status ?? 'approved'),
    stepAlert: '',

    // Live Duplicate Job Opening Tracker state
    duplicateMatches: @js(session('duplicate_job_matches', [])),
    hasExactActiveDuplicate: @js(collect(session('duplicate_job_matches', []))->contains(fn ($m) => ($m['match_level'] ?? '') === 'exact' && ! empty($m['is_active']))),
    existingClientMatch: null,
    clientActiveJobsCount: 0,
    clientActiveJobs: [],
    checkingDuplicates: false,
    allowDuplicateConfirm: @js((bool) old('allow_duplicate_confirm', false)),
    dupTimer: null,
    dupCheckUrl: @js(route('jobs.check-duplicates')),
    excludeJobId: @js($isEdit ? $job->id : null),

    init() {
        if (!{{ $isEdit ? 'true' : 'false' }} && this.assignMode === 'all') {
            this.selectedRecruiters = [...this.allRecruiterIds];
        }
        if (this.clientId && this.clientsData[this.clientId] && !this.hrName) {
            this.applyClientDefaults(this.clientId);
        }
        this.$watch('title', () => {
            this.allowDuplicateConfirm = false;
            this.scheduleDuplicateCheck();
        });
        this.$watch('location', () => this.scheduleDuplicateCheck());
        this.$watch('clientId', () => {
            this.allowDuplicateConfirm = false;
            this.scheduleDuplicateCheck(120);
        });
        this.$watch('newClientName', () => {
            this.allowDuplicateConfirm = false;
            this.scheduleDuplicateCheck(250);
        });
        this.$watch('clientMode', () => {
            this.allowDuplicateConfirm = false;
            this.scheduleDuplicateCheck(120);
        });
        if (this.clientId || this.newClientName.trim() || this.title.trim()) {
            this.runDuplicateCheck();
        }
    },
    scheduleDuplicateCheck(delay = 280) {
        if (this.dupTimer) clearTimeout(this.dupTimer);
        this.dupTimer = setTimeout(() => this.runDuplicateCheck(), delay);
    },
    async runDuplicateCheck() {
        const cid = this.clientMode === 'existing' ? this.clientId : '';
        const cname = this.clientMode === 'new' ? this.newClientName.trim() : '';
        const t = this.title.trim();
        const loc = (this.location || '').trim();

        if (!cid && !cname) {
            this.duplicateMatches = [];
            this.hasExactActiveDuplicate = false;
            this.existingClientMatch = null;
            this.clientActiveJobsCount = 0;
            this.clientActiveJobs = [];
            return;
        }

        const params = new URLSearchParams();
        if (cid) params.set('client_id', cid);
        if (cname) params.set('client_name', cname);
        if (t) params.set('title', t);
        if (loc) params.set('location', loc);
        if (this.excludeJobId) params.set('exclude_job_id', String(this.excludeJobId));

        this.checkingDuplicates = true;
        try {
            const res = await fetch(this.dupCheckUrl + '?' + params.toString(), {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                cache: 'no-store'
            });
            if (!res.ok) return;
            const data = await res.json();
            this.duplicateMatches = Array.isArray(data.duplicates) ? data.duplicates : [];
            this.hasExactActiveDuplicate = Boolean(data.has_exact_active);
            this.existingClientMatch = data.existing_client || null;
            this.clientActiveJobsCount = Number(data.client_active_jobs_count || 0);
            this.clientActiveJobs = Array.isArray(data.client_active_jobs) ? data.client_active_jobs : [];
        } catch (e) {
            // Silent fail on transient network error; server-side store() guard still protects!
        } finally {
            this.checkingDuplicates = false;
        }
    },
    useExistingClientMatch() {
        if (!this.existingClientMatch) return;
        this.clientMode = 'existing';
        this.clientId = String(this.existingClientMatch.id);
        this.newClientName = '';
        this.applyClientDefaults(this.clientId);
        this.runDuplicateCheck();
    },
    applyClientDefaults(cid) {
        const info = this.clientsData[cid];
        if (!info) return;
        if (info.industry && !this.industry) this.industry = info.industry;
        if (info.city && (!this.location || this.location === 'Mumbai')) this.location = info.city;
        this.hrName = info.hr_name || this.hrName;
        this.hrEmail = info.hr_email || this.hrEmail;
        this.hrPhone = info.hr_phone || this.hrPhone;
        this.feePct = info.fee_pct || 8.33;
        this.replacementDays = info.replacement_days || 90;
        this.paymentDays = info.payment_days || 30;
    },
    confirmClientStep() {
        if (this.clientMode === 'existing') {
            if (!this.clientId) {
                this.stepAlert = 'Please select a client company from the dropdown or click + Add New Client.';
                return;
            }
            this.applyClientDefaults(this.clientId);
        } else {
            if (!this.newClientName.trim()) {
                this.stepAlert = 'Please enter the new Client Company Name.';
                return;
            }
            if (this.newClientCity.trim()) this.location = this.newClientCity.trim();
            if (this.newClientIndustry.trim()) this.industry = this.newClientIndustry.trim();
        }
        this.stepAlert = '';
        this.step = 2;
    },
    goNext() {
        if (this.step === 1) {
            this.confirmClientStep();
            return;
        }
        if (this.step === 2 && !this.title.trim()) {
            this.stepAlert = 'Please enter the Job Title / Role before continuing.';
            return;
        }
        this.stepAlert = '';
        if (this.step < 9) this.step++;
    },
    skipStep() {
        this.stepAlert = '';
        if (this.step < 9) this.step++;
    },
    quickPublish(formEl) {
        if (this.clientMode === 'existing' && !this.clientId) {
            this.step = 1;
            this.stepAlert = 'Please select a client company first (Step 1).';
            return;
        }
        if (this.clientMode === 'new' && !this.newClientName.trim()) {
            this.step = 1;
            this.stepAlert = 'Please enter the new Client Company Name first (Step 1).';
            return;
        }
        if (!this.title.trim()) {
            this.step = 2;
            this.stepAlert = 'Please enter the Job Title / Role first (Step 2).';
            return;
        }
        if (!{{ $isEdit ? 'true' : 'false' }} && this.hasExactActiveDuplicate && !this.allowDuplicateConfirm) {
            this.step = 2;
            this.stepAlert = 'Ye job opening pehle se active hai! Existing opening use karo, ya neeche duplicate confirmation checkbox tick karo agar phir bhi nayi opening banani hai.';
            return;
        }
        this.stepAlert = '';
        this.publishStatus = (this.selectedRecruiters.length > 0 ? 'assigned' : 'approved');
        this.$nextTick(() => formEl.submit());
    },
    handleFormSubmit(event) {
        if (!{{ $isEdit ? 'true' : 'false' }} && this.hasExactActiveDuplicate && !this.allowDuplicateConfirm) {
            event.preventDefault();
            this.stepAlert = 'Ye job opening pehle se bani hui hai! Existing opening open karo, ya duplicate confirmation checkbox tick karo.';
            return false;
        }
        return true;
    },
    selectAllTeam() {
        this.assignMode = 'all';
        this.selectedRecruiters = [...this.allRecruiterIds];
    },
    toggleRecruiter(id) {
        const idx = this.selectedRecruiters.indexOf(id);
        if (idx > -1) this.selectedRecruiters.splice(idx, 1);
        else this.selectedRecruiters.push(id);
        this.assignMode = (this.allRecruiterIds.length > 0 && this.selectedRecruiters.length === this.allRecruiterIds.length)
            ? 'all'
            : (this.selectedRecruiters.length === 0 ? 'none' : 'selected');
    },
    selectedClientDisplayName() {
        if (this.clientMode === 'new') return this.newClientName || 'New Client';
        return this.clientsData[this.clientId]?.name || 'Not selected yet';
    }
}">

    <!-- Top Breadcrumb Bar -->
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-2 text-xs">
            <a href="{{ route('jobs.index') }}" class="inline-flex items-center gap-1 font-semibold text-violet-700 hover:underline">
                ← Back to Manage Job Openings
            </a>
            <span class="text-slate-300">|</span>
            <span class="font-bold text-slate-800">{{ $isEdit ? "Edit Job Opening ({$job->job_code})" : 'Add New Job Opening' }}</span>
        </div>
        <span class="rounded-full bg-violet-100 px-3 py-1 text-xs font-semibold text-violet-800" x-text="'Step ' + step + ' of 9 — ' + steps[step - 1].label"></span>
    </div>

    <form x-ref="jobWizardForm"
          method="POST"
          action="{{ $isEdit ? route('jobs.update', $job) : route('jobs.store') }}"
          enctype="multipart/form-data"
          @submit="handleFormSubmit($event)"
          class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        @csrf
        @if($isEdit)
            @method('PUT')
            <input type="hidden" name="sync_team_from_wizard" value="1">
        @endif
        <input type="hidden" name="redirect_to_index" value="1">
        <input type="hidden" name="return_to" value="{{ old('return_to', $returnTo ?? request()->query('return_to', '')) }}">
        <input type="hidden" name="client_mode" :value="clientMode">
        <input type="hidden" name="assign_mode" :value="assignMode">
        <input type="hidden" name="status" :value="publishStatus">
        <input type="hidden" name="allow_duplicate_confirm" :value="allowDuplicateConfirm ? 1 : 0">

        <div class="grid min-h-[620px] grid-cols-1 lg:grid-cols-12">
            <!-- Left Vertical 9-Step Stepper Sidebar (Exact Screenshot 5 Layout) -->
            <aside class="border-b border-slate-200 bg-[#F8F9FC] p-5 lg:col-span-3 lg:border-r lg:border-b-0">
                <div class="space-y-2">
                    <template x-for="item in steps" :key="item.num">
                        <button type="button"
                                @click="if (item.num === 1 || clientMode === 'new' ? (newClientName || item.num === 1) : (clientId || item.num === 1)) { stepAlert = ''; step = item.num; } else { stepAlert = 'Please select or create a client in Step 1 first.'; }"
                                class="flex w-full items-center gap-3.5 rounded-xl px-3 py-2.5 text-left transition"
                                :class="step === item.num ? 'bg-white shadow-xs ring-1 ring-emerald-500/30' : 'hover:bg-white/70'">
                            <span class="flex size-7 shrink-0 items-center justify-center rounded-full text-xs font-bold transition"
                                  :class="step === item.num
                                      ? 'bg-emerald-500 text-white shadow-xs'
                                      : (step > item.num ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-400/80 text-white')">
                                <span x-show="step <= item.num" x-text="item.num"></span>
                                <span x-show="step > item.num">✓</span>
                            </span>
                            <span class="text-xs font-bold transition"
                                  :class="step === item.num ? 'text-slate-950' : (step > item.num ? 'text-slate-800' : 'text-slate-600')"
                                  x-text="item.label"></span>
                        </button>
                    </template>
                </div>
            </aside>

            <!-- Right Wizard Canvas -->
            <div class="flex flex-col justify-between p-6 sm:p-8 lg:col-span-9">
                <div>
                    @if($errors->any())
                        <div role="alert" class="mb-5 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-800">
                            <div class="font-bold">Please fix the following before saving:</div>
                            <ul class="mt-1 list-disc pl-4 space-y-0.5">
                                @foreach($errors->all() as $err)
                                    <li>{{ $err }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    <div x-show="stepAlert" x-cloak class="mb-5 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs font-semibold text-amber-900" x-text="stepAlert"></div>

                    <!-- STEP 1: SELECT / CREATE CLIENT (Exact Screenshot 5) -->
                    <div x-show="step === 1" class="mx-auto max-w-xl py-10">
                        <h2 class="text-center text-xl font-bold text-slate-900">Select / Create Client</h2>
                        <p class="mt-1 text-center text-xs text-slate-500">Choose which company asked you to hire for this vacancy, or add a new client right here.</p>

                        <div x-show="clientMode === 'existing'" class="mt-7 space-y-6">
                            <div class="flex flex-col items-center justify-center gap-3 sm:flex-row">
                                <select name="client_id" x-model="clientId" @change="applyClientDefaults(clientId)" class="field h-11 max-w-xs text-xs font-medium">
                                    <option value="">Select Client</option>
                                    @foreach($clients as $cl)
                                        <option value="{{ $cl->id }}">{{ $cl->company_name }} ({{ $cl->client_code }})</option>
                                    @endforeach
                                </select>
                                <button type="button" @click="confirmClientStep()" class="h-11 rounded-lg bg-emerald-600 px-6 text-xs font-bold text-white shadow-xs transition hover:bg-emerald-700">
                                    Select
                                </button>
                            </div>

                            <!-- Existing Active Openings Preview for Selected Client (Instant Duplicate Awareness) -->
                            <div x-show="clientId && clientActiveJobsCount > 0" x-cloak class="rounded-xl border border-amber-200 bg-amber-50/70 p-4 text-left text-xs">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-bold text-amber-900">
                                        📋 Already Active Openings for <span x-text="selectedClientDisplayName()"></span> (<span x-text="clientActiveJobsCount"></span>)
                                    </span>
                                    <span class="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-800">Check before creating</span>
                                </div>
                                <p class="mt-1 text-[11px] text-amber-800">Agar aapki required opening neeche pehle se bani hui hai, to dobara mat banao — seedha wahi open karo:</p>
                                <div class="mt-2.5 max-h-40 space-y-1.5 overflow-y-auto pr-1">
                                    <template x-for="aj in clientActiveJobs" :key="aj.id">
                                        <div class="flex items-center justify-between gap-2 rounded-lg border border-amber-200/80 bg-white px-3 py-1.5">
                                            <div class="min-w-0">
                                                <div class="truncate font-bold text-slate-900">
                                                    <span class="font-mono text-[10px] text-violet-700" x-text="aj.job_code"></span>
                                                    <span x-text="' — ' + aj.title"></span>
                                                </div>
                                                <div class="truncate text-[10px] text-slate-500" x-text="aj.location + ' · ' + aj.openings_count + ' opening(s) · Created by ' + aj.created_by_name + (aj.created_at_label ? ' (' + aj.created_at_label + ')' : '')"></div>
                                            </div>
                                            <template x-if="aj.can_open && aj.open_url">
                                                <a :href="aj.open_url" target="_blank" class="shrink-0 rounded-md bg-violet-600 px-2.5 py-1 text-[10px] font-bold text-white hover:bg-violet-700">Open →</a>
                                            </template>
                                            <template x-if="!aj.can_open">
                                                <span class="shrink-0 rounded-md bg-slate-100 px-2 py-1 text-[10px] font-semibold text-slate-600">Active</span>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                            </div>

                            <div class="relative flex items-center py-2">
                                <div class="grow border-t border-slate-200"></div>
                                <span class="mx-4 shrink-0 text-xs font-bold text-slate-500 uppercase">OR</span>
                                <div class="grow border-t border-slate-200"></div>
                            </div>

                            <div class="text-center">
                                <button type="button" @click="clientMode = 'new'; stepAlert = ''" class="inline-flex h-11 items-center gap-2 rounded-lg bg-emerald-600 px-6 text-xs font-bold text-white shadow-xs transition hover:bg-emerald-700">
                                    <x-icon name="plus" class="size-4" />
                                    Add New Client
                                </button>
                            </div>
                        </div>

                        <!-- Inline New Client Mini-Form -->
                        <div x-show="clientMode === 'new'" x-cloak class="mt-6 rounded-2xl border border-emerald-200 bg-emerald-50/40 p-6 text-xs">
                            <div class="mb-4 flex items-center justify-between">
                                <span class="font-bold text-emerald-900">Create New Client Company</span>
                                <button type="button" @click="clientMode = 'existing'" class="font-semibold text-violet-700 hover:underline">← Choose Existing Client Instead</button>
                            </div>
                            <div class="grid grid-cols-1 gap-3.5 sm:grid-cols-2">
                                <div class="sm:col-span-2">
                                    <label class="mb-1 block font-semibold text-slate-700">Client Company Name *</label>
                                    <input type="text" name="new_client_name" x-model="newClientName" placeholder="e.g. Millennium Energy Global Pvt Ltd" class="field text-xs">
                                    <div x-show="existingClientMatch !== null" x-cloak class="mt-2 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-[11px] text-amber-900">
                                        <span>
                                            ⚠️ Client <strong x-text="existingClientMatch?.company_name"></strong> (<span x-text="existingClientMatch?.client_code"></span>) already exists!
                                        </span>
                                        <button type="button" @click="useExistingClientMatch()" class="rounded-md bg-amber-600 px-2.5 py-1 text-[10px] font-bold text-white hover:bg-amber-700">
                                            Use Existing Client →
                                        </button>
                                    </div>
                                </div>
                                <div>
                                    <label class="mb-1 block font-semibold text-slate-700">Industry</label>
                                    <input type="text" name="new_client_industry" x-model="newClientIndustry" placeholder="e.g. IT Services / Manufacturing" class="field text-xs">
                                </div>
                                <div>
                                    <label class="mb-1 block font-semibold text-slate-700">Headquarters / City</label>
                                    <input type="text" name="new_client_city" x-model="newClientCity" placeholder="e.g. Mumbai / Noida" class="field text-xs">
                                </div>
                            </div>
                            <div class="mt-4 flex justify-end">
                                <button type="button" @click="confirmClientStep()" class="btn-emerald text-xs">
                                    Use This New Client & Continue →
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- STEP 2: CREATE JOB (Core Role, CTC in Lakhs, Location, JD) -->
                    <div x-show="step === 2" x-cloak class="space-y-5">
                        <div class="border-b border-slate-100 pb-3">
                            <span class="text-[11px] font-bold tracking-wider text-violet-600 uppercase" x-text="'Client: ' + selectedClientDisplayName()"></span>
                            <h2 class="mt-0.5 text-lg font-bold text-slate-900">2. Create Job Role & Compensation</h2>
                        </div>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3 text-xs">
                            <div class="sm:col-span-2">
                                <div class="mb-1 flex items-center justify-between gap-2">
                                    <label class="block font-semibold text-slate-700">Job Title / Designation *</label>
                                    <span x-show="checkingDuplicates" x-cloak class="text-[10px] font-semibold text-violet-600">Checking existing openings...</span>
                                    <span x-show="!checkingDuplicates && title.trim().length >= 3 && duplicateMatches.length === 0 && (clientId || newClientName.trim())" x-cloak class="text-[10px] font-semibold text-emerald-600">✓ Unique opening for this client</span>
                                </div>
                                <input type="text" name="title" x-model="title" required placeholder="e.g. Sales Engineer & Business Development" class="field text-xs"
                                       :class="hasExactActiveDuplicate ? 'border-rose-400 bg-rose-50/40 ring-1 ring-rose-300' : (duplicateMatches.length > 0 ? 'border-amber-400 bg-amber-50/30' : '')">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">No. of Vacancies / Openings *</label>
                                <input type="number" name="openings_count" x-model="openingsCount" min="1" max="500" required class="field text-xs">
                            </div>

                            <!-- LIVE DUPLICATE JOB OPENING TRACKER BANNER -->
                            <div x-show="duplicateMatches.length > 0" x-cloak class="sm:col-span-3 rounded-xl border p-4 shadow-xs"
                                 :class="hasExactActiveDuplicate ? 'border-rose-300 bg-rose-50/90' : 'border-amber-300 bg-amber-50/90'">
                                <div class="flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                        <div class="text-xs font-extrabold"
                                             :class="hasExactActiveDuplicate ? 'text-rose-900' : 'text-amber-900'"
                                             x-text="hasExactActiveDuplicate ? '🚫 Duplicate Job Opening Already Bani Hui Hai! Dobara Mat Banao' : '⚠️ Similar Job Opening Already Exists for This Client'"></div>
                                        <p class="mt-0.5 text-[11px]"
                                           :class="hasExactActiveDuplicate ? 'text-rose-800' : 'text-amber-800'"
                                           x-text="hasExactActiveDuplicate ? 'Ye opening pehle se active hai. Duplicate banane se team ka data split ho jayega — neeche di gayi existing opening ko open karo:' : 'Neeche milti-julti opening pehle se maujood hai. Check kar lo ki kahin aap same role dobara to nahi bana rahe:'"></p>
                                    </div>
                                    <span class="shrink-0 rounded-full px-2.5 py-0.5 text-[10px] font-bold uppercase"
                                          :class="hasExactActiveDuplicate ? 'bg-rose-600 text-white' : 'bg-amber-500 text-white'"
                                          x-text="duplicateMatches.length + ' Match' + (duplicateMatches.length > 1 ? 'es' : '')"></span>
                                </div>

                                <div class="mt-3 space-y-2">
                                    <template x-for="dup in duplicateMatches" :key="dup.id">
                                        <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border bg-white p-3"
                                             :class="dup.match_level === 'exact' && dup.is_active ? 'border-rose-200' : 'border-amber-200'">
                                            <div class="min-w-0 flex-1 space-y-1">
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    <span class="rounded bg-violet-100 px-1.5 py-0.5 font-mono text-[10px] font-bold text-violet-800" x-text="dup.job_code"></span>
                                                    <span class="font-bold text-slate-900" x-text="dup.title"></span>
                                                    <span class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                                                          :class="dup.is_active ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-600'"
                                                          x-text="dup.is_active ? ('Active · ' + dup.status_label) : ('Closed · ' + dup.status_label)"></span>
                                                </div>
                                                <div class="text-[11px] font-semibold"
                                                     :class="dup.match_level === 'exact' ? 'text-rose-700' : 'text-amber-700'"
                                                     x-text="dup.match_reason"></div>
                                                <div class="flex flex-wrap items-center gap-x-3 gap-y-0.5 text-[10px] text-slate-500">
                                                    <span x-text="'🏢 ' + dup.client_name"></span>
                                                    <span x-text="'📍 ' + dup.location + ' (' + dup.work_mode + ')'"></span>
                                                    <span x-text="'👥 ' + dup.openings_count + ' Opening(s) (' + dup.remaining_count + ' left)'"></span>
                                                    <span x-text="'✍️ Created by ' + dup.created_by_name + (dup.created_at_label ? ' on ' + dup.created_at_label : '')"></span>
                                                </div>
                                                <div x-show="dup.assigned_recruiters && dup.assigned_recruiters.length > 0" class="text-[10px] text-slate-500">
                                                    <span class="font-semibold text-slate-600">Assigned to:</span>
                                                    <span x-text="dup.assigned_recruiters.join(', ')"></span>
                                                </div>
                                            </div>
                                            <div class="flex shrink-0 items-center gap-2">
                                                <template x-if="dup.can_open && dup.open_url">
                                                    <a :href="dup.open_url" target="_blank" class="rounded-lg bg-violet-600 px-3 py-1.5 text-[11px] font-bold text-white shadow-2xs hover:bg-violet-700">
                                                        Open Existing Job →
                                                    </a>
                                                </template>
                                                <template x-if="!dup.can_open">
                                                    <span class="rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1.5 text-[10px] font-semibold text-slate-600">
                                                        Already Created · Ask Admin/TL to Assign
                                                    </span>
                                                </template>
                                            </div>
                                        </div>
                                    </template>
                                </div>

                                @if(!$isEdit)
                                    <label x-show="hasExactActiveDuplicate" class="mt-3 flex cursor-pointer items-start gap-2 rounded-lg border border-rose-200 bg-white/90 px-3 py-2 text-[11px] font-semibold text-rose-900">
                                        <input type="checkbox" x-model="allowDuplicateConfirm" class="mt-0.5 size-4 rounded border-rose-400 text-rose-600 focus:ring-rose-500">
                                        <span>Maine upar wali existing job opening check kar li hai, phir bhi mujhe ek alag new opening create karni hai.</span>
                                    </label>
                                @endif
                            </div>

                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Job Location / City *</label>
                                <x-india-location-input name="location" model="location" :required="true" placeholder="Type city or state (e.g. Delhi, Dehradun, Mumbai)..." />
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Work Mode</label>
                                <select name="work_mode" x-model="workMode" class="field text-xs">
                                    <option value="onsite">Onsite (Office)</option>
                                    <option value="hybrid">Hybrid</option>
                                    <option value="remote">Remote (WFH)</option>
                                </select>
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Employment Type</label>
                                <select name="employment_type" x-model="employmentType" class="field text-xs">
                                    <option value="full_time">Full Time</option>
                                    <option value="contract">Contract</option>
                                    <option value="consultant">Consultant</option>
                                    <option value="part_time">Part Time</option>
                                </select>
                            </div>

                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Min Experience (Years) *</label>
                                <input type="number" step="0.5" min="0" name="min_experience" x-model="minExp" required class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Max Experience (Years)</label>
                                <input type="number" step="0.5" min="0" name="max_experience" x-model="maxExp" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Country</label>
                                <input type="text" name="country" x-model="country" class="field text-xs">
                            </div>

                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">CTC Min (In Lakhs LPA)</label>
                                <input type="number" step="0.1" min="0" name="min_ctc_lakhs" x-model="minLakhs" placeholder="e.g. 4.5" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">CTC Max (In Lakhs LPA)</label>
                                <input type="number" step="0.1" min="0" name="max_ctc_lakhs" x-model="maxLakhs" placeholder="e.g. 8.0" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Attach JD File (PDF / DOCX)</label>
                                <input type="file" name="jd_file" accept=".pdf,.doc,.docx,application/pdf" class="field py-1.5 text-xs">
                                @if($isEdit && $job->jdStorage)
                                    <div class="mt-1.5 flex flex-wrap items-center gap-2 rounded-lg border border-violet-200 bg-violet-50/70 px-2.5 py-1.5 text-[11px]">
                                        <span class="truncate font-semibold text-violet-900" title="{{ $job->jdStorage->original_name }}">📄 {{ $job->jdStorage->original_name }}</span>
                                        <a href="{{ route('documents.preview', $job->jdStorage->id) }}" target="_blank" class="font-bold text-violet-700 hover:underline">View</a>
                                        <span class="text-slate-300">·</span>
                                        <a href="{{ route('documents.download', $job->jdStorage->id) }}" class="font-bold text-emerald-700 hover:underline">Download</a>
                                    </div>
                                @endif
                            </div>
                        </div>

                        <div class="text-xs">
                            <label class="mb-1 block font-semibold text-slate-700">Job Description & Key Responsibilities</label>
                            <textarea name="description" rows="4" placeholder="Paste complete job description, day-to-day responsibilities, and must-have criteria..." class="field text-xs">{{ old('description', $job?->description ?? '') }}</textarea>
                        </div>
                    </div>

                    <!-- STEP 3: ADDITIONAL INFO -->
                    <div x-show="step === 3" x-cloak class="space-y-5 text-xs">
                        <div class="border-b border-slate-100 pb-3">
                            <h2 class="text-lg font-bold text-slate-900">3. Additional Info & Candidate Criteria</h2>
                            <p class="text-xs text-slate-500">Define skills, qualification, notice period, and priority so recruiters source exact-fit profiles.</p>
                        </div>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div class="sm:col-span-2">
                                <label class="mb-1 block font-semibold text-slate-700">Must-Have Skills (Comma separated)</label>
                                <input type="text" name="required_skills_csv" x-model="skillsCsv" placeholder="e.g. B2B Sales, AutoCAD, Tally ERP, Team Handling" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Required Qualification</label>
                                <input type="text" name="required_education" x-model="education" placeholder="e.g. B.Tech / MBA / Any Graduate" class="field text-xs">
                            </div>

                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Department</label>
                                <input type="text" name="department" x-model="department" placeholder="e.g. Engineering / Sales / Finance" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Industry</label>
                                <input type="text" name="industry" x-model="industry" placeholder="e.g. Manufacturing / IT / BFSI" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Notice Period Preference</label>
                                <select name="notice_period_preference" x-model="noticePref" class="field text-xs">
                                    <option value="Immediate Joiner">Immediate Joiner</option>
                                    <option value="Up to 15 Days">Up to 15 Days</option>
                                    <option value="Immediate to 30 Days">Immediate to 30 Days</option>
                                    <option value="Up to 60 Days">Up to 60 Days</option>
                                    <option value="Up to 90 Days">Up to 90 Days</option>
                                </select>
                            </div>

                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Gender Preference</label>
                                <select name="gender_preference" x-model="genderPref" class="field text-xs">
                                    <option value="Any">Any / Open to All</option>
                                    <option value="Male">Male Preferred</option>
                                    <option value="Female">Female / Diversity Preferred</option>
                                </select>
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Hiring Priority</label>
                                <select name="priority" x-model="priority" class="field text-xs">
                                    <option value="critical">Critical (Urgent)</option>
                                    <option value="high">High</option>
                                    <option value="medium">Medium</option>
                                    <option value="low">Low</option>
                                </select>
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Target Closure Date</label>
                                <input type="date" name="expected_closure_date" value="{{ old('expected_closure_date', $job?->expected_closure_date?->format('Y-m-d') ?? now()->addDays(21)->toDateString()) }}" class="field text-xs">
                            </div>
                        </div>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Preferred / Nice-to-Have Skills</label>
                                <input type="text" name="preferred_skills_csv" value="{{ old('preferred_skills_csv', is_array($job?->preferred_skills) ? implode(', ', $job->preferred_skills) : '') }}" placeholder="Optional bonus skills" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Internal Sourcing Instructions for Recruiters</label>
                                <input type="text" name="internal_instructions" value="{{ old('internal_instructions', $job?->internal_instructions ?? '') }}" placeholder="e.g. Target candidates from competitor companies in Pune" class="field text-xs">
                            </div>
                        </div>
                    </div>

                    <!-- STEP 4: SCREENING QUESTIONS -->
                    <div x-show="step === 4" x-cloak class="space-y-5 text-xs">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-3">
                            <div>
                                <h2 class="text-lg font-bold text-slate-900">4. Recruiter Screening Questions</h2>
                                <p class="text-xs text-slate-500">Questions recruiters will ask candidates before submitting their CV to the client.</p>
                            </div>
                            <button type="button" @click="questions.push({ question: '', type: 'text', mandatory: true })" class="btn-emerald text-xs">
                                + Add Question
                            </button>
                        </div>

                        <!-- 1-Click Preset Chips -->
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-[11px] font-semibold text-slate-500">Quick add:</span>
                            @foreach([
                                'Are you comfortable with the work location and 6-day working schedule?',
                                'How many years of relevant hands-on experience do you have?',
                                'Reason for job change from current organisation?',
                                'Do you hold any counter-offers in hand right now?',
                            ] as $presetQ)
                                <button type="button"
                                        @click="questions.push({ question: @js($presetQ), type: 'text', mandatory: true })"
                                        class="rounded-full border border-violet-200 bg-violet-50 px-3 py-1 text-[11px] font-medium text-violet-800 hover:bg-violet-100">
                                    + {{ Str::limit($presetQ, 42) }}
                                </button>
                            @endforeach
                        </div>

                        <div class="space-y-2.5">
                            <template x-for="(qItem, qIdx) in questions" :key="qIdx">
                                <div class="flex flex-wrap items-center gap-2.5 rounded-xl border border-slate-200 bg-slate-50/60 p-3 sm:flex-nowrap">
                                    <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-violet-100 font-mono text-[11px] font-bold text-violet-800" x-text="'Q' + (qIdx + 1)"></span>
                                    <input type="text" :name="'screening_questions[' + qIdx + '][question]'" x-model="qItem.question" placeholder="Enter screening question..." class="field flex-1 text-xs">
                                    <select :name="'screening_questions[' + qIdx + '][type]'" x-model="qItem.type" class="field w-32 text-xs">
                                        <option value="text">Text Answer</option>
                                        <option value="boolean">Yes / No</option>
                                        <option value="number">Numeric</option>
                                    </select>
                                    <input type="hidden" :name="'screening_questions[' + qIdx + '][mandatory]'" :value="qItem.mandatory ? 1 : 0">
                                    <button type="button" @click="questions.splice(qIdx, 1)" class="rounded-lg p-2 text-rose-600 hover:bg-rose-50" title="Remove question">✕</button>
                                </div>
                            </template>
                            <p x-show="questions.length === 0" class="py-6 text-center text-slate-400">No screening questions added (optional). Click <strong>+ Add Question</strong> above if needed.</p>
                        </div>
                    </div>

                    <!-- STEP 5: INTERVIEW ROUNDS -->
                    <div x-show="step === 5" x-cloak class="space-y-5 text-xs">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-3">
                            <div>
                                <h2 class="text-lg font-bold text-slate-900">5. Interview Rounds Process</h2>
                                <p class="text-xs text-slate-500">Define each interview stage (Telephonic, Virtual, or F2F) requested by the client.</p>
                            </div>
                            <button type="button" @click="rounds.push({ name: 'Round ' + (rounds.length + 1) + ': Client Interview', mode: 'video', duration: 45 })" class="btn-emerald text-xs">
                                + Add Round
                            </button>
                        </div>

                        <div class="space-y-2.5">
                            <template x-for="(rnd, rIdx) in rounds" :key="rIdx">
                                <div class="flex flex-wrap items-center gap-2.5 rounded-xl border border-slate-200 bg-slate-50/60 p-3 sm:flex-nowrap">
                                    <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-indigo-100 font-mono text-[11px] font-bold text-indigo-800" x-text="rIdx + 1"></span>
                                    <input type="text" :name="'interview_rounds[' + rIdx + '][name]'" x-model="rnd.name" class="field flex-1 text-xs">
                                    <select :name="'interview_rounds[' + rIdx + '][mode]'" x-model="rnd.mode" class="field w-44 text-xs">
                                        <option value="telephonic">Telephonic</option>
                                        <option value="video">Virtual / Video</option>
                                        <option value="face_to_face">F2F (In-Person)</option>
                                        <option value="technical_assessment">Technical Test</option>
                                        <option value="online_assessment">Online Assessment</option>
                                    </select>
                                    <input type="number" :name="'interview_rounds[' + rIdx + '][duration]'" x-model="rnd.duration" min="10" max="360" class="field w-24 text-xs" title="Duration (mins)">
                                    <button type="button" @click="rounds.length > 1 && rounds.splice(rIdx, 1)" class="rounded-lg p-2 text-rose-600 hover:bg-rose-50" title="Remove round">✕</button>
                                </div>
                            </template>
                        </div>
                    </div>

                    <!-- STEP 6: ASSIGN TEAM -->
                    <div x-show="step === 6" x-cloak class="space-y-5 text-xs">
                        <div class="border-b border-slate-100 pb-3">
                            <h2 class="text-lg font-bold text-slate-900">6. Assign Team & Account Manager</h2>
                            <p class="text-xs text-slate-500">Select all recruiters in one click or pick only the specific recruiters who should work on this job.</p>
                        </div>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Account Manager</label>
                                <select name="account_manager_id" class="field text-xs">
                                    @foreach($accountManagers as $am)
                                        <option value="{{ $am->id }}" @selected(auth()->id() == $am->id)>{{ $am->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">CV Submission Target (Per Recruiter)</label>
                                <input type="number" name="submission_target" x-model="submissionTarget" min="1" max="200" class="field text-xs">
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3">
                            <div class="flex flex-wrap gap-2">
                                <button type="button"
                                        @click="selectAllTeam()"
                                        :class="assignMode === 'all' ? 'bg-emerald-600 text-white' : 'bg-white text-slate-700 border border-slate-300'"
                                        class="rounded-lg px-3.5 py-1.5 font-semibold transition">
                                    ✓ Select All Recruiters ({{ $recruiters->count() }})
                                </button>
                                <button type="button"
                                        @click="assignMode = 'selected'"
                                        :class="assignMode === 'selected' ? 'bg-violet-600 text-white' : 'bg-white text-slate-700 border border-slate-300'"
                                        class="rounded-lg px-3.5 py-1.5 font-semibold transition">
                                    Only Selected Recruiters
                                </button>
                                <button type="button"
                                        @click="assignMode = 'none'; selectedRecruiters = []"
                                        :class="assignMode === 'none' ? 'bg-slate-800 text-white' : 'bg-white text-slate-600 border border-slate-300'"
                                        class="rounded-lg px-3.5 py-1.5 font-semibold transition">
                                    Assign Later
                                </button>
                            </div>
                            <span class="font-bold text-emerald-700" x-text="selectedRecruiters.length + ' Recruiter(s) Selected'"></span>
                        </div>

                        <input type="search" x-model="recruiterSearch" placeholder="Filter recruiters by name..." class="field h-9 text-xs">

                        <div class="grid max-h-60 grid-cols-1 gap-2 overflow-y-auto rounded-xl border border-slate-200 p-3 sm:grid-cols-2">
                            @foreach($recruiters as $rec)
                                <label x-show="!recruiterSearch || @js(strtolower($rec->name . ' ' . $rec->email)).includes(recruiterSearch.toLowerCase())"
                                       class="flex cursor-pointer items-center gap-2.5 rounded-lg border p-2.5 transition"
                                       :class="selectedRecruiters.includes({{ $rec->id }}) ? 'border-emerald-300 bg-emerald-50/70' : 'border-slate-200 hover:bg-slate-50'">
                                    <input type="checkbox"
                                           name="recruiter_ids[]"
                                           value="{{ $rec->id }}"
                                           :checked="selectedRecruiters.includes({{ $rec->id }})"
                                           @change="toggleRecruiter({{ $rec->id }})"
                                           class="size-4 rounded border-slate-300 text-emerald-600">
                                    <div class="min-w-0">
                                        <div class="truncate font-bold text-slate-900">{{ $rec->name }}</div>
                                        <div class="truncate text-[11px] text-slate-500">{{ $rec->role?->name ?? 'Recruiter' }} · {{ $rec->email }}</div>
                                    </div>
                                </label>
                            @endforeach
                        </div>
                    </div>

                    <!-- STEP 7: HR POC DETAILS -->
                    <div x-show="step === 7" x-cloak class="space-y-5 text-xs">
                        <div class="border-b border-slate-100 pb-3">
                            <h2 class="text-lg font-bold text-slate-900">7. Client HR POC Details</h2>
                            <p class="text-xs text-slate-500">Point of contact at the client company who receives candidate submissions and coordinates interviews.</p>
                        </div>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">HR / SPOC Name</label>
                                <input type="text" name="hr_poc_name" x-model="hrName" placeholder="e.g. Priya Nair" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">HR Email Address</label>
                                <input type="email" name="hr_poc_email" x-model="hrEmail" placeholder="hr@clientcompany.com" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">HR Phone / WhatsApp Number</label>
                                <input type="text" name="hr_poc_phone" x-model="hrPhone" placeholder="+91 98XXXXXXXX" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">HR Designation</label>
                                <input type="text" name="hr_poc_designation" x-model="hrDesignation" placeholder="HR Manager / Talent Head" class="field text-xs">
                            </div>
                        </div>
                    </div>

                    <!-- STEP 8: SET COMMERCIAL -->
                    <div x-show="step === 8" x-cloak class="space-y-5 text-xs">
                        <div class="border-b border-slate-100 pb-3">
                            <h2 class="text-lg font-bold text-slate-900">8. Set Commercial & Billing Terms</h2>
                            <p class="text-xs text-slate-500">Define agreed placement fee, free replacement warranty days, and invoice payment terms.</p>
                        </div>

                        <div class="flex gap-3">
                            <label class="flex cursor-pointer items-center gap-2 rounded-xl border px-4 py-2.5 font-semibold"
                                   :class="commercialType === 'percentage' ? 'border-violet-500 bg-violet-50 text-violet-900' : 'border-slate-200'">
                                <input type="radio" name="commercial_type" value="percentage" x-model="commercialType">
                                <span>% of Annual CTC</span>
                            </label>
                            <label class="flex cursor-pointer items-center gap-2 rounded-xl border px-4 py-2.5 font-semibold"
                                   :class="commercialType === 'flat' ? 'border-violet-500 bg-violet-50 text-violet-900' : 'border-slate-200'">
                                <input type="radio" name="commercial_type" value="flat" x-model="commercialType">
                                <span>Fixed Flat Fee (₹)</span>
                            </label>
                        </div>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div x-show="commercialType === 'percentage'">
                                <label class="mb-1 block font-semibold text-slate-700">Placement Fee (%)</label>
                                <input type="number" step="0.01" min="0" max="100" name="placement_fee_percentage" x-model="feePct" class="field text-xs">
                            </div>
                            <div x-show="commercialType === 'flat'" x-cloak>
                                <label class="mb-1 block font-semibold text-slate-700">Flat Fee per Joining (₹ INR)</label>
                                <input type="number" min="0" name="flat_placement_fee" x-model="flatFee" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Replacement Guarantee (Days)</label>
                                <input type="number" min="0" max="365" name="replacement_period_days" x-model="replacementDays" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Invoice Payment Terms (Days)</label>
                                <input type="number" min="0" max="365" name="payment_terms_days" x-model="paymentDays" class="field text-xs">
                            </div>
                        </div>

                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Commercial Remarks / Clauses</label>
                            <input type="text" name="commercial_notes" value="{{ old('commercial_notes', $comm['notes'] ?? '') }}" placeholder="e.g. 8.33% of Annual CTC + 18% GST, billable on date of joining" class="field text-xs">
                        </div>
                    </div>

                    <!-- STEP 9: PUBLISH JOB REVIEW -->
                    <div x-show="step === 9" x-cloak class="space-y-5 text-xs">
                        <div class="border-b border-slate-100 pb-3">
                            <h2 class="text-lg font-bold text-slate-900">9. Review & Publish Job Opening</h2>
                            <p class="text-xs text-slate-500">Verify all details below and publish immediately to your assigned recruitment team.</p>
                        </div>

                        <div class="grid grid-cols-1 gap-4 rounded-2xl border border-violet-200/80 bg-gradient-to-br from-violet-50/60 via-white to-emerald-50/40 p-5 sm:grid-cols-2">
                            <div>
                                <div class="text-[11px] font-semibold text-slate-400 uppercase">Client Organisation</div>
                                <div class="mt-0.5 text-sm font-bold text-slate-900" x-text="selectedClientDisplayName()"></div>
                            </div>
                            <div>
                                <div class="text-[11px] font-semibold text-slate-400 uppercase">Role & Openings</div>
                                <div class="mt-0.5 text-sm font-bold text-violet-800" x-text="(title || 'Untitled Role') + ' (' + openingsCount + ' Openings)'"></div>
                            </div>
                            <div>
                                <div class="text-[11px] font-semibold text-slate-400 uppercase">Location & Experience</div>
                                <div class="mt-0.5 font-semibold text-slate-800" x-text="location + ' · ' + minExp + '–' + (maxExp || '+') + ' Yrs (' + workMode + ')'"></div>
                            </div>
                            <div>
                                <div class="text-[11px] font-semibold text-slate-400 uppercase">CTC Range</div>
                                <div class="mt-0.5 font-semibold text-emerald-700" x-text="'₹' + (minLakhs || 0) + ' – ₹' + (maxLakhs || 0) + ' Lakhs / Year'"></div>
                            </div>
                            <div>
                                <div class="text-[11px] font-semibold text-slate-400 uppercase">Workflow & Screening</div>
                                <div class="mt-0.5 font-semibold text-slate-800" x-text="questions.length + ' Screening Question(s) · ' + rounds.length + ' Interview Round(s)'"></div>
                            </div>
                            <div>
                                <div class="text-[11px] font-semibold text-slate-400 uppercase">Assigned Recruiters & Commercial</div>
                                <div class="mt-0.5 font-semibold text-slate-800" x-text="selectedRecruiters.length + ' Recruiter(s) · ' + (commercialType === 'percentage' ? feePct + '% Fee' : '₹' + flatFee + ' Flat')"></div>
                            </div>
                        </div>

                        @if(!$isEdit)
                            <div x-show="hasExactActiveDuplicate" x-cloak class="rounded-xl border border-rose-300 bg-rose-50 p-4 text-xs">
                                <div class="font-extrabold text-rose-900">🚫 Duplicate Active Opening Warning</div>
                                <p class="mt-1 text-[11px] text-rose-800">
                                    Is client ke liye same job title pehle se active hai (<span class="font-bold" x-text="duplicateMatches[0]?.job_code + ' — ' + duplicateMatches[0]?.title"></span>, created by <span class="font-bold" x-text="duplicateMatches[0]?.created_by_name"></span>).
                                    <template x-if="duplicateMatches[0]?.can_open && duplicateMatches[0]?.open_url">
                                        <a :href="duplicateMatches[0].open_url" target="_blank" class="ml-1 font-bold text-violet-700 underline">Open Existing Job →</a>
                                    </template>
                                </p>
                                <label class="mt-2.5 flex cursor-pointer items-center gap-2 font-semibold text-rose-900">
                                    <input type="checkbox" x-model="allowDuplicateConfirm" class="size-4 rounded border-rose-400 text-rose-600">
                                    <span>Confirm: I still want to publish a separate opening</span>
                                </label>
                            </div>
                        @endif
                    </div>
                </div>

                <!-- Wizard Footer Navigation -->
                <div class="mt-8 flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 pt-4">
                    <div>
                        <button type="button" x-show="step > 1" @click="step--" class="btn-secondary text-xs">
                            ← Previous Step
                        </button>
                    </div>

                    <div class="flex flex-wrap items-center gap-2.5">
                        <template x-if="step >= 3 && step < 9">
                            <button type="button" @click="skipStep()" class="btn-secondary text-xs">
                                Skip Step →
                            </button>
                        </template>

                        <template x-if="step >= 2 && step < 9">
                            <button type="button" @click="quickPublish($refs.jobWizardForm)" class="rounded-lg border border-violet-300 bg-violet-50 px-3.5 py-2 text-xs font-semibold text-violet-800 transition hover:bg-violet-600 hover:text-white">
                                {{ $isEdit ? 'Skip & Save Now' : '🚀 Skip Rest & Publish Now' }}
                            </button>
                        </template>

                        <template x-if="step < 9">
                            <button type="button" @click="goNext()" class="btn-emerald text-xs">
                                Save & Continue →
                            </button>
                        </template>

                        <template x-if="step === 9">
                            <div class="flex flex-wrap gap-2.5">
                                <button type="submit" @click="publishStatus = 'draft'" class="btn-secondary text-xs">
                                    Save as Draft
                                </button>
                                <button type="submit" @click="publishStatus = (selectedRecruiters.length > 0 ? 'assigned' : 'approved')" class="btn-emerald px-6 text-xs">
                                    {{ $isEdit ? 'Save & Update Job Opening' : '🚀 Publish Job Opening' }}
                                </button>
                            </div>
                        </template>
                    </div>
                </div>
            </div>
        </div>
    </form>
</div>
@endsection
