<?php

namespace App\Http\Controllers;

use App\Models\CallLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateNote;
use App\Models\CandidateSkill;
use App\Models\Client;
use App\Models\ImportExportLog;
use App\Models\JobRequirement;
use App\Models\Permission;
use App\Models\ResumeVersion;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\AdminAssistantService;
use App\Services\AuditService;
use App\Services\CandidateDuplicateService;
use App\Services\ExportImportService;
use App\Services\RecruitmentAccess;
use App\Services\ResumeParserService;
use App\Services\StorageManagementService;
use App\Services\WhatsAppSchedulingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class CandidateController extends Controller
{
    public function __construct(
        private readonly CandidateDuplicateService $duplicateService,
        private readonly StorageManagementService $storageService,
        private readonly ExportImportService $exportImportService,
        private readonly ResumeParserService $resumeParserService,
        private readonly WhatsAppSchedulingService $whatsAppSchedulingService
    ) {}

    public function parseResume(Request $request)
    {
        $maxKb = $this->storageService->getMaxFileUploadKb();
        $request->validate([
            'resume_file' => ['required', 'file', 'extensions:pdf,doc,docx,rtf,txt', "max:{$maxKb}"],
        ]);

        $parsed = $this->resumeParserService->parseUploadedFile($request->file('resume_file'));

        return response()->json([
            'ok' => true,
            'data' => $parsed,
        ]);
    }

    private function filteredCandidatesQuery(Request $request): Builder
    {
        $query = RecruitmentAccess::query(Candidate::class);

        if ($search = trim((string) $request->query('search', ''))) {
            $normPhone = Candidate::normalizePhone($search);
            $query->where(function (Builder $q) use ($search, $normPhone) {
                $q->where('full_name', 'like', "%{$search}%")
                    ->orWhere('candidate_code', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('mobile_number', 'like', "%{$search}%")
                    ->orWhere('current_employer', 'like', "%{$search}%")
                    ->orWhere('current_designation', 'like', "%{$search}%")
                    ->orWhereHas('skills', fn ($sq) => $sq->where('skill_name', 'like', "%{$search}%"));
                if ($normPhone && strlen($normPhone) >= 5) {
                    $q->orWhere('normalized_mobile', 'like', "%{$normPhone}%");
                }
            });
        }
        if ($location = trim((string) $request->query('location', ''))) {
            $query->where('current_location', 'like', "%{$location}%");
        }
        if ($recruiterId = $request->query('recruiter_id')) {
            $query->where('assigned_recruiter_id', (int) $recruiterId);
        }
        if ($stage = $request->query('stage')) {
            $query->where('current_stage', $stage);
        }
        if ($request->filled('max_notice_days')) {
            $query->whereNotNull('notice_period_days')
                ->where('notice_period_days', '<=', (int) $request->query('max_notice_days'));
        }

        return $query;
    }

    public function index(Request $request)
    {
        $candidates = $this->filteredCandidatesQuery($request)
            ->with(['assignedRecruiter', 'skills', 'primaryResume.storageRecord', 'applications' => fn ($q) => RecruitmentAccess::scope($q)->with('jobRequirement')])
            ->withCount(['applications', 'callLogs', 'clientSubmissions'])
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        $recruiters = RecruitmentAccess::query(User::class)
            ->whereHas('role', fn ($q) => $q->whereIn('slug', ['recruiter', 'team_leader', 'manager']))
            ->where('is_active', true)
            ->get();
        $activeJobs = RecruitmentAccess::query(JobRequirement::class)
            ->with('client')
            ->whereNotIn('status', ['successfully_closed', 'cancelled'])
            ->orderByDesc('id')
            ->get();
        $clients = Auth::user()->hasRole(['super_admin', 'manager', 'team_leader'])
            ? Client::query()->orderBy('company_name')->get(['id', 'client_code', 'company_name', 'city'])
            : RecruitmentAccess::query(Client::class)->orderBy('company_name')->get(['id', 'client_code', 'company_name', 'city']);
        $recentImportLogs = Auth::user()->hasRole(['super_admin', 'manager', 'team_leader'])
            ? ImportExportLog::with(['user:id,name', 'revertedBy:id,name'])
                ->where('operation_type', 'import')
                ->where('entity_type', 'candidates')
                ->orderByDesc('id')
                ->limit(50)
                ->get()
            : collect();
        $pendingExternalResumesCount = Auth::user()->hasRole(['super_admin', 'manager', 'team_leader'])
            ? $this->exportImportService->countPendingExternalResumes()
            : 0;
        $sources = SystemSetting::getValue('candidate_sources', ['Direct Sourcing', 'Naukri', 'LinkedIn Recruiter', 'Employee Referral']);
        $totalOrganisationCandidates = Auth::user()->isSuperAdmin() ? Candidate::count() : null;

        return view('candidates.index', compact('candidates', 'recruiters', 'activeJobs', 'clients', 'recentImportLogs', 'pendingExternalResumesCount', 'sources', 'totalOrganisationCandidates'));
    }

    public function checkDuplicates(Request $request)
    {
        $duplicates = $this->duplicateService->findDuplicates(
            $request->input('mobile_number'),
            $request->input('email'),
            $request->input('alternate_number'),
            $request->input('resume_checksum'),
            $request->input('exclude_id') ? (int) $request->input('exclude_id') : null
        )->filter(fn (Candidate $candidate) => RecruitmentAccess::query(Candidate::class)->whereKey($candidate->id)->exists())->values();

        return response()->json([
            'has_duplicates' => $duplicates->isNotEmpty(),
            'count' => $duplicates->count(),
            'duplicates' => $duplicates->map(fn (Candidate $c) => [
                'id' => $c->id,
                'candidate_code' => $c->candidate_code,
                'full_name' => $c->full_name,
                'mobile_number' => $c->mobile_number,
                'email' => $c->email,
                'current_employer' => $c->current_employer,
                'recruiter' => $c->assignedRecruiter?->name,
                'reasons' => $c->getAttribute('duplicate_reasons') ?? [],
            ]),
        ]);
    }

    public function store(Request $request, AdminAssistantService $assistant)
    {
        $draft = $request->has('assistant_token') ? $assistant->verifyDraft($request, $request->input('assistant_token')) : null;
        if ($draft) {
            $resume = $request->file('resume_file');
            if ($draft['candidate'] !== null || empty($draft['checksum']) || ! $resume?->isValid()
                || ! hash_equals((string) $draft['checksum'], (string) hash_file('sha256', $resume->getRealPath()))) {
                throw ValidationException::withMessages(['preview' => 'The résumé changed after preview. Review it again.']);
            }
            $assistant->jobForAction($draft['job']);
            $request->merge([
                'job_requirement_id' => $draft['job'],
                'quick_attach_existing' => false,
                'confirm_duplicate_override' => false,
                'whatsapp_messages' => [],
                'whatsapp_opt_in' => false,
            ]);
        }
        // Parse uploaded resume once so both direct submits and reviewed submits capture structured experience/education metadata
        $parsedResume = null;
        if ($request->hasFile('resume_file') && $request->file('resume_file')->isValid()) {
            try {
                $parsedResume = $this->resumeParserService->parseUploadedFile($request->file('resume_file'));
                $fillKeys = $request->boolean('resume_autofilled')
                    ? ['current_employer', 'current_designation', 'qualifications']
                    : ['full_name', 'mobile_number', 'alternate_number', 'email', 'current_employer', 'current_designation', 'qualifications', 'preferred_location', 'current_ctc', 'expected_ctc', 'total_experience', 'relevant_experience', 'notice_period_days', 'current_location', 'skills_csv'];
                if ($request->boolean('resume_autofilled') && is_array($request->input('experiences.0'))) {
                    $fillKeys = array_diff($fillKeys, ['current_employer', 'current_designation']);
                }

                $merge = [];
                foreach ($fillKeys as $key) {
                    if (! $request->filled($key) && isset($parsedResume[$key]) && $parsedResume[$key] !== null && $parsedResume[$key] !== '') {
                        $merge[$key] = $parsedResume[$key];
                    }
                }
                if (! empty($merge)) {
                    $request->merge($merge);
                }
            } catch (\Throwable) {
                // Non-blocking: proceed to normal validation if resume text is unreadable
            }
        }

        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:180'],
            'mobile_number' => ['required', 'string', 'min:7', 'max:40'],
            'alternate_number' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:180'],
            'current_location' => ['nullable', 'string', 'max:150'],
            'preferred_location' => ['nullable', 'string', 'max:180'],
            'linkedin_url' => ['nullable', 'url:http,https', 'max:255'],
            'naukri_url' => ['nullable', 'url:http,https', 'max:255'],
            'portfolio_url' => ['nullable', 'url:http,https', 'max:255'],
            'country' => ['nullable', 'string', 'max:100'],
            'current_employer' => ['nullable', 'string', 'max:180'],
            'current_designation' => ['nullable', 'string', 'max:160'],
            'total_experience' => ['nullable', 'numeric', 'min:0', 'max:60'],
            'relevant_experience' => ['nullable', 'numeric', 'min:0', 'max:60'],
            'qualifications' => ['nullable', 'string', 'max:255'],
            'industry' => ['nullable', 'string', 'max:120'],
            'current_ctc' => ['nullable', 'numeric', 'min:0'],
            'expected_ctc' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'max:10'],
            'notice_period_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'is_serving_notice' => ['nullable', 'boolean'],
            'last_working_date' => ['nullable', 'date'],
            'reason_for_change' => ['nullable', 'string', 'max:255'],
            'employment_preference' => ['nullable', 'string', 'max:40'],
            'work_mode_preference' => ['nullable', 'string', 'max:40'],
            'source' => ['nullable', 'string', 'max:80'],
            'skills_csv' => ['nullable', 'string'],
            'tags_csv' => ['nullable', 'string'],
            'consent_status' => ['nullable', 'in:granted,pending,withdrawn'],
            'next_follow_up_at' => ['nullable', 'date'],
            'availability_status' => ['nullable', 'string', 'max:60'],
            'remarks' => ['nullable', 'string'],
            'resume_file' => ['nullable', 'file', 'mimes:pdf,doc,docx,rtf,txt', 'max:10240'],
            'job_requirement_id' => ['nullable', 'exists:job_requirements,id'],
            'confirm_duplicate_override' => ['nullable', 'boolean'],
            'whatsapp_opt_in' => ['nullable', 'boolean'],
            'whatsapp_interview_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'whatsapp_interview_details' => ['nullable', 'string', 'max:500'],
            'whatsapp_messages' => ['nullable', 'array', 'max:10'],
            'whatsapp_messages.*.template' => ['required_with:whatsapp_messages', 'string', 'in:'.implode(',', array_keys(WhatsAppSchedulingService::TEMPLATES))],
            'whatsapp_messages.*.send_at' => ['required_with:whatsapp_messages', 'date_format:Y-m-d\TH:i'],
            'experiences' => ['nullable', 'array', 'max:10'],
            'experiences.*.company' => ['nullable', 'string', 'max:180'],
            'experiences.*.title' => ['nullable', 'string', 'max:160'],
            'experiences.*.location' => ['nullable', 'string', 'max:150'],
            'experiences.*.from' => ['nullable', 'string', 'max:20'],
            'experiences.*.until' => ['nullable', 'string', 'max:20'],
            'academics' => ['nullable', 'array', 'max:10'],
            'academics.*.education' => ['nullable', 'string', 'max:160'],
            'academics.*.college' => ['nullable', 'string', 'max:200'],
            'academics.*.passing_year' => ['nullable', 'string', 'max:30'],
        ], [
            'full_name.required' => 'Enter the candidate\'s full name.',
            'mobile_number.required' => 'Enter a mobile number so recruiters can reach the candidate.',
            'mobile_number.min' => 'Enter a valid mobile number with at least 7 digits.',
            'email.email' => 'Enter a valid email address (for example, name@company.com).',
            'total_experience.min' => 'Total experience cannot be negative.',
            'relevant_experience.min' => 'Relevant experience cannot be negative.',
            'notice_period_days.min' => 'Notice period days cannot be negative.',
            'current_ctc.min' => 'Current annual CTC cannot be negative.',
            'expected_ctc.min' => 'Expected annual CTC cannot be negative.',
            'resume_file.mimes' => 'Upload the resume as a PDF, DOC, DOCX, RTF, or TXT file.',
            'resume_file.max' => 'The resume file must be 10 MB or smaller.',
            'job_requirement_id.exists' => 'Select an active job requirement from your workspace.',
        ]);

        $resumeChecksum = null;
        if ($request->hasFile('resume_file') && $request->file('resume_file')->isValid()) {
            $realPath = $request->file('resume_file')->getRealPath();
            $resumeChecksum = $realPath && file_exists($realPath)
                ? hash_file('sha256', $realPath)
                : hash('sha256', $request->file('resume_file')->get());
        }

        // Check for duplicate candidates before saving unless explicitly overridden
        $duplicates = $this->duplicateService->findDuplicates(
            $data['mobile_number'],
            $data['email'] ?? null,
            $data['alternate_number'] ?? null,
            $resumeChecksum
        );

        if ($request->boolean('confirm_duplicate_override')) {
            abort_unless(Auth::user()->hasPermission('candidates.merge'), 403, 'Ask an administrator to review duplicate records.');
        }

        if ($draft && $duplicates->isNotEmpty()) {
            throw ValidationException::withMessages(['candidate' => 'A matching candidate already exists. Run the preview again and use the existing profile.']);
        }

        if ($duplicates->isNotEmpty() && ! $request->boolean('confirm_duplicate_override')) {
            $existing = $duplicates->first()->load([
                'applications' => fn ($q) => RecruitmentAccess::scope($q)->with(['jobRequirement', 'recruiter']),
                'assignedRecruiter',
            ]);

            // If quick-adding from a specific Job Applicant Tracker, check whether already on this opening first.
            if ($request->boolean('quick_attach_existing') && ! empty($data['job_requirement_id'])) {
                $job = JobRequirement::find($data['job_requirement_id']);
                if ($existing && $job) {
                    $sameJobApp = CandidateApplication::withTrashed()
                        ->with('recruiter')
                        ->where('candidate_id', $existing->id)
                        ->where('job_requirement_id', $job->id)
                        ->first();

                    if ($sameJobApp && ! $sameJobApp->trashed()) {
                        if (! RecruitmentAccess::query(CandidateApplication::class)->whereKey($sameJobApp->id)->exists()) {
                            return back()->withInput()->with('duplicate_warning', 'A matching candidate already exists in this opening. Ask your manager to review it.');
                        }

                        $ownerName = $sameJobApp->recruiter?->name ?? $existing->assignedRecruiter?->name ?? 'Unassigned';

                        return back()
                            ->withInput()
                            ->with('duplicate_warning', "Already exists in this opening: {$existing->full_name} ({$existing->candidate_code}) is already in [{$job->job_code} — {$job->title}] under stage [{$sameJobApp->stageLabel()}] (Recruiter: {$ownerName}).");
                    }

                    $actor = RecruitmentAccess::effectiveUser() ?? Auth::user();
                    $actorId = $actor?->id ?? Auth::id();
                    DB::transaction(function () use ($request, $sameJobApp, $existing, $job, $actor, $actorId): void {
                        if ($sameJobApp && $sameJobApp->trashed()) {
                            $sameJobApp->restore();
                            $sameJobApp->update([
                                'recruiter_id' => $actorId,
                                'pipeline_stage' => 'sourced',
                                'is_active' => true,
                                'stage_updated_at' => now(),
                            ]);
                            $attachedApp = $sameJobApp;
                        } else {
                            $attachedApp = CandidateApplication::create([
                                'candidate_id' => $existing->id,
                                'job_requirement_id' => $job->id,
                                'client_id' => $job->client_id,
                                'recruiter_id' => $actorId,
                                'pipeline_stage' => 'sourced',
                                'is_active' => true,
                                'stage_updated_at' => now(),
                            ]);
                        }

                        if ($actor) {
                            $this->scheduleWhatsAppMessagesIfRequested($request, $attachedApp, $existing, $actor);
                        }
                    });

                    $otherApps = $existing->applications
                        ->where('job_requirement_id', '!=', $job->id)
                        ->map(fn (CandidateApplication $a) => sprintf(
                            '%s (%s) — Stage: %s',
                            $a->jobRequirement?->job_code ?? 'Job',
                            $a->jobRequirement?->title ?? 'Opening',
                            $a->stageLabel()
                        ))
                        ->values()
                        ->all();

                    $extraNote = $otherApps !== []
                        ? ' Also exists in: '.implode('; ', array_slice($otherApps, 0, 3)).'.'
                        : '';

                    return back()->with('success', "Existing candidate {$existing->full_name} ({$existing->candidate_code}) linked to this job opening.{$extraNote}");
                }
            }

            if (! RecruitmentAccess::query(Candidate::class)->whereKey($existing->id)->exists()) {
                return back()->withInput()->with('duplicate_warning', 'A matching candidate already exists. Ask your manager to review it.');
            }

            $existingSummary = $existing->applications
                ->map(fn (CandidateApplication $a) => sprintf(
                    '%s (%s) — Stage: %s (Recruiter: %s)',
                    $a->jobRequirement?->job_code ?? 'Job',
                    $a->jobRequirement?->title ?? 'Opening',
                    $a->stageLabel(),
                    $a->recruiter?->name ?? 'Unassigned'
                ))
                ->values()
                ->all();

            $whereText = $existingSummary !== []
                ? implode('; ', array_slice($existingSummary, 0, 3))
                : sprintf(
                    'Talent Pool — Stage: %s (Owner: %s)',
                    ucwords(str_replace('_', ' ', (string) ($existing->current_stage ?: 'sourced'))),
                    $existing->assignedRecruiter?->name ?? 'Unassigned'
                );

            return back()
                ->withInput()
                ->with('duplicate_warning', "Candidate already exists: {$existing->full_name} ({$existing->candidate_code}) — currently in {$whereText}.");
        }

        return DB::transaction(function () use ($request, $data, $resumeChecksum, $parsedResume, $draft, $assistant) {
            $assistantJob = null;
            if ($draft) {
                $assistantJob = $assistant->jobForAction($draft['job'], lock: true);
                if ($this->duplicateService->findDuplicates($data['mobile_number'], $data['email'] ?? null, $data['alternate_number'] ?? null, $resumeChecksum)->isNotEmpty()) {
                    throw ValidationException::withMessages(['candidate' => 'A matching candidate already exists. Run the preview again and use the existing profile.']);
                }
            }
            $actor = RecruitmentAccess::effectiveUser() ?? Auth::user();
            $actorId = $actor?->id ?? Auth::id();
            $tags = ! empty($data['tags_csv'])
                ? array_values(array_filter(array_map('trim', explode(',', $data['tags_csv']))))
                : [];

            $consentStatus = $data['consent_status'] ?? 'pending';

            $customFieldsData = [];
            $submittedExperiences = collect($request->input('experiences', []))
                ->map(fn ($e): array => [
                    'company' => trim((string) ($e['company'] ?? '')),
                    'title' => trim((string) ($e['title'] ?? '')),
                    'location' => trim((string) ($e['location'] ?? '')),
                    'from' => trim((string) ($e['from'] ?? '')),
                    'until' => trim((string) ($e['until'] ?? '')),
                ])
                ->filter(fn (array $e): bool => $e['company'] !== '' || $e['title'] !== '')
                ->values()
                ->all();

            $submittedAcademics = collect($request->input('academics', []))
                ->map(fn ($a): array => [
                    'education' => trim((string) ($a['education'] ?? '')),
                    'college' => trim((string) ($a['college'] ?? '')),
                    'passing_year' => trim((string) ($a['passing_year'] ?? '')),
                ])
                ->filter(fn (array $a): bool => $a['education'] !== '' || $a['college'] !== '')
                ->values()
                ->all();

            if ($submittedExperiences !== []) {
                $customFieldsData['experiences'] = $submittedExperiences;
            } elseif (is_array($parsedResume) && ! empty($parsedResume['experiences']) && is_array($parsedResume['experiences'])) {
                $customFieldsData['experiences'] = $parsedResume['experiences'];
            }

            if ($submittedAcademics !== []) {
                $customFieldsData['academics'] = $submittedAcademics;
            } elseif (is_array($parsedResume) && ! empty($parsedResume['academics']) && is_array($parsedResume['academics'])) {
                $customFieldsData['academics'] = $parsedResume['academics'];
            }

            foreach (['linkedin_url', 'naukri_url', 'portfolio_url', 'gender'] as $metaKey) {
                $value = array_key_exists($metaKey, $data) ? $data[$metaKey] : ($parsedResume[$metaKey] ?? null);
                if ($value !== null && $value !== '') {
                    $customFieldsData[$metaKey] = $value;
                }
            }

            $currentEmployer = $data['current_employer'] ?? ($customFieldsData['experiences'][0]['company'] ?? null);
            $currentDesignation = $data['current_designation'] ?? ($customFieldsData['experiences'][0]['title'] ?? null);
            $qualifications = $data['qualifications'] ?? (
                ! empty($customFieldsData['academics'][0]['education'])
                    ? trim($customFieldsData['academics'][0]['education'].(! empty($customFieldsData['academics'][0]['college']) ? ' — '.$customFieldsData['academics'][0]['college'] : ''))
                    : null
            );

            $candidate = Candidate::create([
                'full_name' => $data['full_name'],
                'mobile_number' => $data['mobile_number'],
                'alternate_number' => $data['alternate_number'] ?? null,
                'custom_fields_data' => $customFieldsData !== [] ? $customFieldsData : null,
                'email' => $data['email'] ?? null,
                'current_location' => $data['current_location'] ?? null,
                'preferred_location' => $data['preferred_location'] ?? null,
                'country' => $data['country'] ?? 'India',
                'current_employer' => $currentEmployer ?: null,
                'current_designation' => $currentDesignation ?: null,
                'total_experience' => $data['total_experience'] ?? null,
                'relevant_experience' => $data['relevant_experience'] ?? null,
                'qualifications' => $qualifications ?: null,
                'industry' => $data['industry'] ?? null,
                'current_ctc' => $data['current_ctc'] ?? null,
                'expected_ctc' => $data['expected_ctc'] ?? null,
                'currency' => $data['currency'] ?? 'INR',
                'notice_period_days' => array_key_exists('notice_period_days', $data) && $data['notice_period_days'] !== null ? (int) $data['notice_period_days'] : null,
                'is_serving_notice' => $request->boolean('is_serving_notice'),
                'last_working_date' => $data['last_working_date'] ?? null,
                'reason_for_change' => $data['reason_for_change'] ?? null,
                'employment_preference' => $data['employment_preference'] ?? 'full_time',
                'work_mode_preference' => $data['work_mode_preference'] ?? 'any',
                'source' => $data['source'] ?? 'Direct Sourcing',
                'assigned_recruiter_id' => $actorId,
                'created_by' => $actorId,
                'tags' => $tags,
                'primary_resume_checksum' => $resumeChecksum,
                'consent_status' => $consentStatus,
                'consent_recorded_at' => $consentStatus === 'granted' ? now() : null,
                'next_follow_up_at' => $data['next_follow_up_at'] ?? null,
                'availability_status' => $data['availability_status'] ?? 'Active / Exploring',
                'remarks' => $data['remarks'] ?? null,
            ]);

            if (! empty($data['skills_csv'])) {
                $skills = array_unique(array_filter(array_map('trim', explode(',', $data['skills_csv']))));
                foreach ($skills as $sk) {
                    CandidateSkill::create([
                        'candidate_id' => $candidate->id,
                        'skill_name' => $sk,
                        'experience_years' => $candidate->relevant_experience,
                    ]);
                }
            }

            if ($request->hasFile('resume_file')) {
                $storageRecord = $this->storageService->storePrivateFile(
                    $request->file('resume_file'),
                    'resume',
                    Candidate::class,
                    $candidate->id
                );

                ResumeVersion::create([
                    'candidate_id' => $candidate->id,
                    'version_number' => 1,
                    'storage_record_id' => $storageRecord->id,
                    'original_filename' => $storageRecord->original_name,
                    'mime_type' => $storageRecord->mime_type,
                    'file_size_bytes' => $storageRecord->size_bytes,
                    'sha256_checksum' => $storageRecord->sha256_checksum,
                    'is_primary' => true,
                    'uploaded_by' => $actorId,
                    'notes' => 'Initial resume upload',
                ]);

                $candidate->update(['primary_resume_checksum' => $storageRecord->sha256_checksum]);
            }

            $application = null;
            if (! empty($data['job_requirement_id'])) {
                $job = $assistantJob ?? RecruitmentAccess::query(JobRequirement::class)->findOrFail($data['job_requirement_id']);
                $application = CandidateApplication::firstOrCreate(
                    [
                        'candidate_id' => $candidate->id,
                        'job_requirement_id' => $job->id,
                    ],
                    [
                        'client_id' => $job->client_id,
                        'recruiter_id' => $actorId,
                        'pipeline_stage' => 'sourced',
                        'applied_ctc' => $candidate->current_ctc,
                        'expected_ctc' => $candidate->expected_ctc,
                        'currency' => $candidate->currency,
                        'notice_period_days' => $candidate->notice_period_days,
                    ]
                );
            }

            if ($actor) {
                $this->scheduleWhatsAppMessagesIfRequested($request, $application, $candidate, $actor);
            }

            AuditService::log('candidate.created', $candidate, $candidate->id, null, [
                'candidate_code' => $candidate->candidate_code,
                'full_name' => $candidate->full_name,
            ]);

            AuditService::recordActivity(
                $candidate,
                'candidate_created',
                "Master candidate profile {$candidate->candidate_code} created by ".($actor?->name ?? 'System')
            );

            if ($draft && $application) {
                $assistant->applyStage($application, $draft['stage']);

                return response()->json([
                    'message' => 'Candidate saved and added to the job tracker.',
                    'candidate_url' => route('candidates.show', $candidate),
                    'job_url' => route('jobs.show', $application->job_requirement_id),
                ], 201);
            }

            // When added from Job Applicant Tracker (+ Candidate drawer), return right to the job board (avoids detour / 403)
            if ($request->boolean('quick_attach_existing') && ! empty($data['job_requirement_id'])) {
                return redirect()->route('jobs.show', $data['job_requirement_id'])
                    ->with('success', "Candidate [{$candidate->full_name}] ({$candidate->candidate_code}) added to this job opening.");
            }

            return redirect()->route('candidates.show', $candidate)
                ->with('success', "Candidate [{$candidate->full_name}] ({$candidate->candidate_code}) added to master database.");
        });
    }

    private function scheduleWhatsAppMessagesIfRequested(
        Request $request,
        ?CandidateApplication $application,
        Candidate $candidate,
        User $actor
    ): void {
        $rows = array_values(array_filter(
            (array) $request->input('whatsapp_messages', []),
            fn ($row): bool => is_array($row) && filled($row['template'] ?? null) && filled($row['send_at'] ?? null)
        ));

        if ($rows === []) {
            return;
        }

        if (! $application) {
            throw ValidationException::withMessages([
                'job_requirement_id' => 'Select a job requirement before scheduling WhatsApp messages.',
            ]);
        }

        $confirmedNumber = WhatsAppSchedulingService::phoneNumber(
            (string) $candidate->mobile_number,
            (string) ($candidate->country ?: 'India')
        ) ?? '';

        $this->whatsAppSchedulingService->schedule(
            $application,
            $actor,
            $rows,
            $request->input('whatsapp_interview_at'),
            $request->input('whatsapp_interview_details'),
            $confirmedNumber,
            $request->boolean('whatsapp_opt_in')
        );
    }

    public function show(Candidate $candidate)
    {
        $candidate->load([
            'assignedRecruiter',
            'skills',
            'resumeVersions.storageRecord',
            'resumeVersions.uploader',
            'documents.storageRecord',
            'notes.user',
            'applications' => fn ($q) => RecruitmentAccess::scope($q)->with(['jobRequirement.client', 'recruiter', 'latestScreening']),
            'callLogs' => fn ($q) => RecruitmentAccess::scope($q)->with(['recruiter', 'jobRequirement']),
            'clientSubmissions' => fn ($q) => RecruitmentAccess::scope($q)->with(['jobRequirement', 'client']),
            'interviewRecords' => fn ($q) => RecruitmentAccess::scope($q)->with('jobRequirement'),
            'offers' => fn ($q) => RecruitmentAccess::scope($q)->with('jobRequirement'),
            'joiningRecords' => fn ($q) => RecruitmentAccess::scope($q)->with('jobRequirement'),
            'tasks' => fn ($q) => RecruitmentAccess::scope($q)->with('assignee'),
            'activityLogs.user',
        ]);

        $potentialDuplicates = $this->duplicateService->findDuplicates(
            $candidate->mobile_number,
            $candidate->email,
            $candidate->alternate_number,
            $candidate->primary_resume_checksum,
            $candidate->id
        )->filter(fn (Candidate $duplicate) => RecruitmentAccess::query(Candidate::class)->whereKey($duplicate->id)->exists());

        $activeJobs = RecruitmentAccess::query(JobRequirement::class)->with('client')
            ->whereNotIn('status', ['successfully_closed', 'cancelled'])
            ->orderByDesc('id')
            ->get();

        return view('candidates.show', compact('candidate', 'potentialDuplicates', 'activeJobs'));
    }

    public function preview(Candidate $candidate)
    {
        $candidate->load([
            'assignedRecruiter',
            'skills',
            'primaryResume',
            'applications' => fn ($q) => RecruitmentAccess::scope($q)->with('jobRequirement.client'),
            'callLogs' => fn ($q) => RecruitmentAccess::scope($q)->limit(3),
        ]);

        return response()->json([
            'id' => $candidate->id,
            'profile_url' => route('candidates.show', $candidate),
            'candidate_code' => $candidate->candidate_code,
            'full_name' => $candidate->full_name,
            'mobile_number' => $candidate->mobile_number,
            'email' => $candidate->email,
            'current_location' => $candidate->current_location,
            'current_employer' => $candidate->current_employer,
            'current_designation' => $candidate->current_designation,
            'total_experience' => $candidate->total_experience,
            'relevant_experience' => $candidate->relevant_experience,
            'current_ctc' => $candidate->current_ctc,
            'expected_ctc' => $candidate->expected_ctc,
            'currency' => $candidate->currency,
            'notice_period_days' => $candidate->notice_period_days,
            'current_stage' => $candidate->current_stage,
            'recruiter' => $candidate->assignedRecruiter?->name,
            'skills' => $candidate->skills->pluck('skill_name'),
            'has_resume' => $candidate->primaryResume !== null,
            'resume_download_url' => $candidate->primaryResume ? route('documents.download', $candidate->primaryResume->storage_record_id) : null,
            'applications' => $candidate->applications->map(fn ($app) => [
                'id' => $app->id,
                'job_code' => $app->jobRequirement?->job_code,
                'job_title' => $app->jobRequirement?->title,
                'client_name' => $app->jobRequirement?->client?->company_name,
                'stage' => $app->stageLabel(),
                'recruiter_id' => $app->recruiter_id,
            ]),
            'recent_calls' => $candidate->callLogs->map(fn ($call) => [
                'called_at' => $call->called_at?->format('d M Y, H:i'),
                'outcome' => CallLog::OUTCOMES[$call->outcome] ?? $call->outcome,
                'summary' => $call->discussion_summary,
            ]),
        ]);
    }

    public function update(Request $request, Candidate $candidate)
    {
        $user = Auth::user();
        if ($user->isRecruiter() && $candidate->assigned_recruiter_id && (int) $candidate->assigned_recruiter_id !== (int) $user->id) {
            $worksOnSameCandidate = RecruitmentAccess::query(CandidateApplication::class)
                ->where('candidate_id', $candidate->id)
                ->exists();
            if (! $worksOnSameCandidate) {
                abort(403, 'Unauthorised: This candidate profile is owned by another recruiter.');
            }
        }

        $isEditModal = $request->input('_form') === 'candidate_update';
        $mandatory = $isEditModal ? Candidate::editProfileMandatoryFields() : [];
        $req = fn (string $key): string => ($isEditModal && ! empty($mandatory[$key])) ? 'required' : 'nullable';
        $anyExpRequired = $isEditModal && (
            ! empty($mandatory['exp_company'])
            || ! empty($mandatory['exp_title'])
            || ! empty($mandatory['exp_from'])
            || ! empty($mandatory['exp_until'])
            || ! empty($mandatory['exp_location'])
        );
        $anyAcadRequired = $isEditModal && (
            ! empty($mandatory['acad_education'])
            || ! empty($mandatory['acad_college'])
            || ! empty($mandatory['acad_passing_year'])
        );

        $rules = [
            'full_name' => ['required', 'string', 'max:180'],
            'mobile_number' => ['required', 'string', 'min:7', 'max:40'],
            'alternate_number' => [$req('alternate_number'), 'string', 'max:40'],
            'email' => [$req('email'), 'email', 'max:180'],
            'current_location' => [$req('current_location'), 'string', 'max:150'],
            'preferred_location' => [$req('preferred_location'), 'string', 'max:180'],
            'current_employer' => ['nullable', 'string', 'max:180'],
            'current_designation' => ['nullable', 'string', 'max:160'],
            'total_experience' => [$req('total_experience'), 'numeric', 'min:0', 'max:60'],
            'relevant_experience' => [$req('relevant_experience'), 'numeric', 'min:0', 'max:60'],
            'qualifications' => ['nullable', 'string', 'max:255'],
            'current_ctc' => ['nullable', 'numeric', 'min:0'],
            'expected_ctc' => ['nullable', 'numeric', 'min:0'],
            'current_ctc_lakhs' => [$req('current_ctc_lakhs'), 'numeric', 'min:0'],
            'expected_ctc_lakhs' => [$req('expected_ctc_lakhs'), 'numeric', 'min:0'],
            'hike_percent' => [$req('hike_percent'), 'numeric', 'min:-100', 'max:1000'],
            'resume_display_name' => ['nullable', 'string', 'max:180'],
            'currency' => [$req('currency'), 'string', 'max:20'],
            'pay_duration' => [$req('pay_duration'), 'string', 'max:20'],
            'notice_period_days' => [$req('notice_period_days'), 'integer', 'min:0', 'max:365'],
            'is_serving_notice' => ['nullable', 'boolean'],
            'last_working_date' => [$req('last_working_date'), 'date'],
            'source' => [$req('source'), 'string', 'max:80'],
            'consent_status' => ['nullable', 'in:granted,pending,withdrawn,erasure_requested'],
            'availability_status' => ['nullable', 'string', 'max:60'],
            'remarks' => ['nullable', 'string'],
            'skills_csv' => [$req('skills_csv'), 'string'],
            'may_also_know' => [$req('may_also_know'), 'string', 'max:500'],
            'labels' => [$req('labels'), 'string', 'max:255'],
            'offer_in_hand' => [$req('offer_in_hand'), 'string', 'max:100'],
            'naukri_url' => [$req('naukri_url'), 'string', 'max:255'],
            'linkedin_url' => [$req('linkedin_url'), 'string', 'max:255'],
            'portfolio_url' => [$req('portfolio_url'), 'string', 'max:255'],
            'gender' => [$req('gender'), 'string', 'max:30'],
            'age' => [$req('age'), 'integer', 'min:16', 'max:80'],
            'experiences' => $anyExpRequired ? ['required', 'array', 'min:1'] : ['nullable', 'array'],
            'experiences.*.company' => [$req('exp_company'), 'string', 'max:180'],
            'experiences.*.title' => [$req('exp_title'), 'string', 'max:160'],
            'experiences.*.location' => [$req('exp_location'), 'string', 'max:150'],
            'experiences.*.from' => [$req('exp_from'), 'string', 'max:30'],
            'experiences.*.until' => [$req('exp_until'), 'string', 'max:30'],
            'academics' => $anyAcadRequired ? ['required', 'array', 'min:1'] : ['nullable', 'array'],
            'academics.*.education' => ['nullable', 'string', 'max:160'],
            'academics.*.college' => ['nullable', 'string', 'max:200'],
            'academics.*.passing_year' => ['nullable', 'string', 'max:20'],
            'resume_file' => ['nullable', 'file', 'mimes:pdf,doc,docx,rtf,txt', 'max:10240'],
        ];

        if ($anyAcadRequired) {
            $rules['academics.0.education'] = [$req('acad_education'), 'string', 'max:160'];
            $rules['academics.0.college'] = [$req('acad_college'), 'string', 'max:200'];
            $rules['academics.0.passing_year'] = [$req('acad_passing_year'), 'string', 'max:20'];
        }

        $data = $request->validate($rules, [
            'full_name.required' => 'Enter the candidate\'s full name.',
            'mobile_number.required' => 'Enter a mobile number for the candidate.',
            'email.required' => 'Enter the candidate\'s email address.',
            'email.email' => 'Enter a valid email address.',
            'current_location.required' => 'Enter the candidate\'s current city.',
            'preferred_location.required' => 'Enter the city the candidate is looking for jobs in.',
            'total_experience.required' => 'Enter total experience (in years).',
            'relevant_experience.required' => 'Enter relevant experience (in years).',
            'notice_period_days.required' => 'Enter the notice period (in days).',
            'currency.required' => 'Select a currency.',
            'pay_duration.required' => 'Select a pay duration.',
            'current_ctc_lakhs.required' => 'Enter the current salary.',
            'hike_percent.required' => 'Enter the hike percentage.',
            'expected_ctc_lakhs.required' => 'Enter the expected salary.',
            'experiences.required' => 'Add at least one experience record.',
            'experiences.*.company.required' => 'Enter the company name for every experience.',
            'experiences.*.title.required' => 'Enter the title for every experience.',
            'experiences.*.from.required' => 'Enter the start month/year for every experience.',
            'experiences.*.until.required' => 'Enter the end month/year for every experience.',
            'experiences.*.location.required' => 'Enter the work location for every experience.',
            'academics.required' => 'Add at least one academic detail.',
            'academics.0.education.required' => 'Enter the education degree for the first academic detail.',
            'academics.0.college.required' => 'Enter the college or school name for the first academic detail.',
            'academics.0.passing_year.required' => 'Enter the passing year for the first academic detail.',
        ]);

        $old = $candidate->only(['full_name', 'mobile_number', 'email', 'current_ctc', 'expected_ctc', 'notice_period_days', 'consent_status']);

        $extraKeys = [
            'skills_csv', 'current_ctc_lakhs', 'expected_ctc_lakhs', 'hike_percent', 'pay_duration',
            'may_also_know', 'labels', 'offer_in_hand', 'naukri_url', 'linkedin_url', 'portfolio_url',
            'gender', 'age', 'experiences', 'academics', 'resume_file', 'resume_display_name',
        ];
        $payload = collect($data)->except($extraKeys)->toArray();

        // Support Lakhs-based CTC entry (from IntelloHire Edit Candidate modal)
        if (isset($data['current_ctc_lakhs']) && $data['current_ctc_lakhs'] !== null && $data['current_ctc_lakhs'] !== '') {
            $payload['current_ctc'] = round(((float) $data['current_ctc_lakhs']) * 100000, 2);
        }
        if (isset($data['expected_ctc_lakhs']) && $data['expected_ctc_lakhs'] !== null && $data['expected_ctc_lakhs'] !== '') {
            $payload['expected_ctc'] = round(((float) $data['expected_ctc_lakhs']) * 100000, 2);
        }

        if (array_key_exists('consent_status', $payload) && $payload['consent_status'] === null) {
            $payload['consent_status'] = $candidate->consent_status ?: 'pending';
        }
        if (array_key_exists('availability_status', $payload) && $payload['availability_status'] === null) {
            $payload['availability_status'] = $candidate->availability_status ?: 'Active / Exploring';
        }
        if ($request->has('is_serving_notice')) {
            $payload['is_serving_notice'] = $request->boolean('is_serving_notice');
        }

        // Persist structured IntelloHire Edit Candidate details in custom_fields_data
        $custom = is_array($candidate->custom_fields_data) ? $candidate->custom_fields_data : [];
        foreach (['hike_percent', 'pay_duration', 'may_also_know', 'labels', 'offer_in_hand', 'naukri_url', 'linkedin_url', 'portfolio_url', 'gender', 'age'] as $ck) {
            if ($request->exists($ck)) {
                $custom[$ck] = $data[$ck] ?? null;
            }
        }
        if ($request->exists('experiences')) {
            $cleanExp = collect($data['experiences'] ?? [])
                ->filter(fn ($row) => ! empty(trim((string) ($row['company'] ?? ''))) || ! empty(trim((string) ($row['title'] ?? ''))))
                ->values()
                ->all();
            $custom['experiences'] = $cleanExp;
            if (! empty($cleanExp[0])) {
                $payload['current_employer'] = $cleanExp[0]['company'] ?? $candidate->current_employer;
                $payload['current_designation'] = $cleanExp[0]['title'] ?? $candidate->current_designation;
            }
        }
        if ($request->exists('academics')) {
            $cleanAcad = collect($data['academics'] ?? [])
                ->filter(fn ($row) => ! empty(trim((string) ($row['education'] ?? ''))) || ! empty(trim((string) ($row['college'] ?? ''))))
                ->values()
                ->all();
            $custom['academics'] = $cleanAcad;
            if (! empty($cleanAcad[0])) {
                $payload['qualifications'] = trim(($cleanAcad[0]['education'] ?? '').' — '.($cleanAcad[0]['college'] ?? ''), ' —');
            }
        }
        $payload['custom_fields_data'] = $custom;

        $candidate->update($payload);

        if ($request->hasFile('resume_file') && $request->file('resume_file')->isValid()) {
            $storageRecord = $this->storageService->storePrivateFile(
                $request->file('resume_file'),
                'resume',
                Candidate::class,
                $candidate->id
            );
            ResumeVersion::where('candidate_id', $candidate->id)->update(['is_primary' => false]);
            $nextVer = (int) ResumeVersion::where('candidate_id', $candidate->id)->max('version_number') + 1;
            ResumeVersion::create([
                'candidate_id' => $candidate->id,
                'storage_record_id' => $storageRecord->id,
                'version_number' => $nextVer,
                'original_filename' => $storageRecord->original_name,
                'mime_type' => $storageRecord->mime_type,
                'file_size_bytes' => $storageRecord->size_bytes,
                'sha256_checksum' => $storageRecord->sha256_checksum,
                'is_primary' => true,
                'uploaded_by' => Auth::id(),
                'notes' => 'Uploaded via Edit Candidate',
            ]);
            $candidate->update(['primary_resume_checksum' => $storageRecord->sha256_checksum]);
        }

        // Allow any authorised recruiter to rename the candidate's primary resume filename cleanly
        if (! empty(trim((string) ($data['resume_display_name'] ?? '')))) {
            $primaryResume = $candidate->primaryResume()->with('storageRecord')->first();
            if ($primaryResume) {
                $cleanName = trim((string) preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/', ' ', $data['resume_display_name']));
                $cleanName = trim(preg_replace('/\s+/', ' ', $cleanName) ?? '');
                if ($cleanName !== '') {
                    $origExt = strtolower((string) pathinfo((string) $primaryResume->original_filename, PATHINFO_EXTENSION));
                    $newExt = strtolower((string) pathinfo($cleanName, PATHINFO_EXTENSION));
                    if ($origExt !== '' && $newExt !== $origExt) {
                        $cleanName .= '.'.$origExt;
                    }
                    $primaryResume->update(['original_filename' => $cleanName]);
                    if ($primaryResume->storageRecord) {
                        $primaryResume->storageRecord->update(['original_name' => $cleanName]);
                    }
                }
            }
        }

        if (array_key_exists('skills_csv', $data)) {
            $skills = array_unique(array_filter(array_map('trim', explode(',', (string) $data['skills_csv']))));
            $candidate->skills()->delete();
            foreach ($skills as $sk) {
                CandidateSkill::create([
                    'candidate_id' => $candidate->id,
                    'skill_name' => $sk,
                    'experience_years' => $candidate->relevant_experience,
                ]);
            }
        }

        AuditService::log('candidate.updated', $candidate, $candidate->id, $old, $candidate->only(array_keys($old)));
        AuditService::recordActivity($candidate, 'candidate_updated', 'Candidate master profile updated');

        return back()->with('success', "Candidate profile [{$candidate->candidate_code}] updated.");
    }

    public function destroy(Request $request, Candidate $candidate)
    {
        $user = RecruitmentAccess::effectiveUser() ?? Auth::user();
        abort_unless(
            $user->isSuperAdmin() || $user->hasPermission(Permission::CANDIDATES_DELETE),
            403,
            'Only authorised administrators or managers with delete permission can delete candidates.'
        );

        if (
            $user->isRecruiter()
            && (int) $candidate->assigned_recruiter_id !== (int) $user->id
            && (int) $candidate->created_by !== (int) $user->id
        ) {
            abort(403, 'You can only delete candidates assigned to or added by you.');
        }

        $name = $candidate->full_name;
        $code = $candidate->candidate_code;

        DB::transaction(function () use ($candidate) {
            $candidate->applications()->delete();
            $candidate->delete();
        });

        AuditService::log('candidate.deleted', 'Candidate', $candidate->id, [
            'candidate_code' => $code,
            'full_name' => $name,
        ], ['deleted' => true]);

        if ($redirectTo = $request->input('redirect_to')) {
            return redirect($redirectTo)->with('success', "Candidate {$name} ({$code}) deleted.");
        }

        return redirect()->route('candidates.index')->with('success', "Candidate {$name} ({$code}) deleted.");
    }

    public function uploadResume(Request $request, Candidate $candidate)
    {
        $request->validate([
            'resume_file' => ['required', 'file', 'mimes:pdf,doc,docx,rtf,txt', 'max:10240'],
            'notes' => ['nullable', 'string', 'max:255'],
        ], [
            'resume_file.required' => 'Choose a resume file before uploading.',
            'resume_file.mimes' => 'Upload the resume as a PDF, DOC, DOCX, RTF, or TXT file.',
            'resume_file.max' => 'The resume file must be 10 MB or smaller.',
        ]);

        return DB::transaction(function () use ($request, $candidate) {
            $storageRecord = $this->storageService->storePrivateFile(
                $request->file('resume_file'),
                'resume',
                Candidate::class,
                $candidate->id
            );

            $candidate->resumeVersions()->update(['is_primary' => false]);
            $nextVersion = ((int) $candidate->resumeVersions()->max('version_number')) + 1;

            $version = ResumeVersion::create([
                'candidate_id' => $candidate->id,
                'version_number' => $nextVersion,
                'storage_record_id' => $storageRecord->id,
                'original_filename' => $storageRecord->original_name,
                'mime_type' => $storageRecord->mime_type,
                'file_size_bytes' => $storageRecord->size_bytes,
                'sha256_checksum' => $storageRecord->sha256_checksum,
                'is_primary' => true,
                'uploaded_by' => Auth::id(),
                'notes' => $request->input('notes', "Resume v{$nextVersion}"),
            ]);

            $candidate->update(['primary_resume_checksum' => $storageRecord->sha256_checksum]);

            AuditService::log('candidate.resume_uploaded', $candidate, $candidate->id, null, [
                'version_number' => $nextVersion,
                'sha256_checksum' => $storageRecord->sha256_checksum,
            ]);

            AuditService::recordActivity(
                $candidate,
                'resume_uploaded',
                "Uploaded Resume Version v{$nextVersion} ({$storageRecord->original_name})"
            );

            return back()->with('success', "Resume Version v{$version->version_number} uploaded privately and verified.");
        });
    }

    public function storeNote(Request $request, Candidate $candidate)
    {
        $data = $request->validate([
            'note' => ['required', 'string', 'max:3000'],
            'job_requirement_id' => ['nullable', 'exists:job_requirements,id'],
            'is_client_visible' => ['nullable', 'boolean'],
        ], [
            'note.required' => 'Write a note before saving.',
        ]);

        $isClientVisible = $request->boolean('is_client_visible', false);

        CandidateNote::create([
            'candidate_id' => $candidate->id,
            'job_requirement_id' => $data['job_requirement_id'] ?? null,
            'user_id' => Auth::id(),
            'note' => $data['note'],
            'note_type' => $isClientVisible ? 'client_visible' : 'internal',
            'is_client_visible' => $isClientVisible,
        ]);

        AuditService::recordActivity(
            $candidate,
            'note_added',
            $isClientVisible ? 'Added client-visible candidate note' : 'Added internal recruiter note',
            null,
            $isClientVisible
        );

        return back()->with('success', 'Candidate note saved.');
    }

    public function merge(Request $request, Candidate $candidate)
    {
        $data = $request->validate([
            'duplicate_candidate_id' => ['required', 'exists:candidates,id'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        if ((int) $data['duplicate_candidate_id'] === (int) $candidate->id) {
            return back()->withErrors(['duplicate_candidate_id' => 'Cannot merge a candidate profile into itself.']);
        }

        $duplicate = RecruitmentAccess::query(Candidate::class)->findOrFail($data['duplicate_candidate_id']);
        $this->duplicateService->mergeCandidates(
            $candidate,
            $duplicate,
            $data['reason'] ?? 'Administrator merged duplicate candidate record'
        );

        return redirect()->route('candidates.show', $candidate)
            ->with('success', "Merged duplicate profile [{$duplicate->candidate_code}] into master profile [{$candidate->candidate_code}].");
    }

    public function downloadImportTemplate()
    {
        $headers = [
            'full_name', 'mobile_number', 'email', 'current_location', 'preferred_location',
            'current_employer', 'current_designation', 'total_experience', 'relevant_experience',
            'current_ctc', 'expected_ctc', 'notice_period_days', 'skills', 'source', 'consent_status', 'remarks',
        ];
        $sampleRows = [
            [
                'Karan Malhotra', '9820199001', 'karan.malhotra@example.com', 'Mumbai', 'Mumbai',
                'TechCore India', 'Senior Software Engineer', '6.5', '5.5',
                '1800000', '2400000', '30', 'PHP, Laravel, MySQL, AWS', 'Naukri', 'pending', 'Strong backend developer',
            ],
        ];

        $csv = $this->exportImportService->generateSafeCsv('candidate_template', 'orbitouch_candidate_import_template.csv', $headers, $sampleRows);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="orbitouch_candidate_import_template.csv"',
        ]);
    }

    public function import(Request $request)
    {
        $maxKb = max(10240, $this->storageService->getMaxFileUploadKb());
        $maxMb = round($maxKb / 1024, 1);
        $importMode = $request->input(
            'import_mode',
            ($request->filled('client_id') || $request->filled('new_client_name')) ? 'client_designation' : 'single_job'
        );
        $allowedStages = array_keys(ExportImportService::importStageOptions());

        $request->validate([
            'import_file' => ['required', 'file', 'extensions:csv,txt,xlsx,pdf', "max:{$maxKb}"],
            'import_mode' => ['nullable', 'in:single_job,client_designation'],
            'client_id' => [$importMode === 'client_designation' ? 'required_without:new_client_name' : 'nullable', 'nullable', 'exists:clients,id'],
            'new_client_name' => [$importMode === 'client_designation' ? 'required_without:client_id' : 'nullable', 'nullable', 'string', 'max:180'],
            'job_requirement_id' => ['nullable', 'exists:job_requirements,id'],
            'target_stage' => ['nullable', 'in:'.implode(',', $allowedStages)],
            'auto_create_missing_jobs' => ['nullable', 'boolean'],
        ], [
            'import_file.required' => 'Select a CSV, Excel (.xlsx), TXT, or PDF file before starting the import.',
            'import_file.extensions' => 'Upload a valid .csv, .txt, .xlsx, or .pdf candidate sheet.',
            'import_file.max' => "The import file must be {$maxMb} MB or smaller.",
            'client_id.required_without' => 'Select an existing Client company OR type a new Company Name (e.g. RMES India Private Limited).',
            'new_client_name.required_without' => 'Select an existing Client company OR type a new Company Name (e.g. RMES India Private Limited).',
        ]);

        $file = $request->file('import_file');
        $path = $file->getRealPath();
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'csv');

        $extracted = $this->exportImportService->extractRowsFromImportFile($path, $extension);
        $headers = $extracted['headers'];
        $rows = $extracted['rows'];

        $hasNameColumn = count(array_intersect(['full_name', 'candidate_name', 'candidate', 'name'], $headers)) > 0;
        $hasPhoneColumn = count(array_intersect(['mobile_number', 'mobile', 'phone', 'phone_number', 'contact', 'contact_number'], $headers)) > 0;

        if (! $hasNameColumn || ! $hasPhoneColumn) {
            return back()->withErrors([
                'import_file' => 'The uploaded file must include Candidate / Candidate Name (or full_name) and Mobile Number / Phone columns.',
            ])->withInput();
        }

        if ($importMode === 'client_designation') {
            $hasDesignationColumn = count(array_intersect(['job_designation', 'job_title', 'opening', 'position'], $headers)) > 0;
            if (! $hasDesignationColumn) {
                return back()->withErrors([
                    'import_file' => 'To auto-map jobs by designation under a Client, the sheet must include a "Job Designation" (or job_title) column.',
                ])->withInput();
            }
        }

        if (empty($rows)) {
            return back()->withErrors([
                'import_file' => 'The selected file does not contain any candidate rows to import.',
            ])->withInput();
        }

        $jobId = ($importMode !== 'client_designation' && $request->filled('job_requirement_id'))
            ? (int) $request->input('job_requirement_id')
            : null;
        $newClientName = ($importMode === 'client_designation' && $request->filled('new_client_name'))
            ? trim((string) $request->input('new_client_name'))
            : '';
        $clientId = ($importMode === 'client_designation' && $newClientName === '' && $request->filled('client_id'))
            ? (int) $request->input('client_id')
            : null;
        $targetStage = trim((string) $request->input('target_stage', $importMode === 'client_designation' ? 'submitted' : 'sourced'));

        $log = $this->exportImportService->importCandidatesFromRows(
            $rows,
            $file->getClientOriginalName(),
            $jobId,
            [
                'client_id' => $clientId,
                'new_client_name' => $newClientName !== '' ? $newClientName : null,
                'target_stage' => $targetStage,
                'auto_create_missing_jobs' => $request->boolean('auto_create_missing_jobs', $importMode === 'client_designation'),
            ]
        );

        // Archive the uploaded Excel/CSV/PDF sheet inside the Private File Storage Vault (and track it for 1-click Undo)
        $sheetArchivedInVault = false;
        try {
            $sheetStorage = $this->storageService->storePrivateFile(
                $file,
                'other',
                ImportExportLog::class,
                $log->id
            );
            $freshLog = ImportExportLog::find($log->id);
            if ($freshLog) {
                $meta = is_array($freshLog->rollback_metadata) ? $freshLog->rollback_metadata : [];
                $meta['created_storage_record_ids'] = array_values(array_unique(array_merge(
                    array_map('intval', (array) ($meta['created_storage_record_ids'] ?? [])),
                    [(int) $sheetStorage->id]
                )));
                $freshLog->update(['rollback_metadata' => $meta]);
            }
            $sheetArchivedInVault = true;
        } catch (\Throwable $e) {
            Log::warning('Bulk import sheet archival skipped', [
                'import_log_id' => $log->id,
                'file_name' => $file->getClientOriginalName(),
                'error' => $e->getMessage(),
            ]);
        }

        $resumesLinked = (int) ($log->getAttribute('resumes_linked') ?? 0);
        $appsCreated = (int) ($log->getAttribute('applications_created') ?? 0);
        $jobsCreated = (int) ($log->getAttribute('jobs_created') ?? 0);
        $jobsMatched = (int) ($log->getAttribute('jobs_matched') ?? 0);
        $clientCreated = (bool) ($log->getAttribute('client_created') ?? false);
        $clientName = (string) ($log->getAttribute('client_name') ?? '');
        $stageLabel = ExportImportService::importStageOptions()[$targetStage] ?? 'Candidate Leads';

        session()->flash('import_errors', $log->error_details ?? []);
        session()->flash('last_import_log_id', $log->id);

        $parts = ["{$log->processed_rows} rows processed"];
        if ($clientCreated && $clientName !== '') {
            $parts[] = "new company [{$clientName}] auto-created";
        }
        if ($appsCreated > 0) {
            $parts[] = "{$appsCreated} placed in {$stageLabel} (auto-marked Shared with Client)";
        }
        if ($sheetArchivedInVault) {
            $parts[] = 'import file saved in Storage Vault';
        }
        if ($jobsMatched > 0) {
            $parts[] = "{$jobsMatched} job opening(s) linked".($jobsCreated > 0 ? " ({$jobsCreated} newly created)" : '');
        }
        if ($resumesLinked > 0) {
            $parts[] = "{$resumesLinked} resume link(s) attached";
        }
        if ($log->duplicate_rows > 0) {
            $parts[] = "{$log->duplicate_rows} duplicates skipped";
        }
        if ($log->failed_rows > 0) {
            $parts[] = "{$log->failed_rows} invalid rows";
        }

        return back()->with(
            'success',
            'Import completed: '.implode(', ', $parts).'. You can undo this entire batch anytime using the "Undo This Import" button below.'
        );
    }

    public function undoImport(ImportExportLog $importLog)
    {
        abort_unless(
            $importLog->operation_type === 'import' && $importLog->entity_type === 'candidates',
            404
        );

        $result = $this->exportImportService->undoCandidateImport($importLog);

        if ($result['already_reverted']) {
            return back()->with('status', "Import batch [{$importLog->file_name}] was already undone earlier.");
        }

        $clientRemovedText = ! empty($result['clients_removed'])
            ? ", and {$result['clients_removed']} auto-created company"
            : '';

        return back()->with(
            'success',
            "Import undone for [{$importLog->file_name}]: removed {$result['applications_removed']} job application(s), {$result['candidates_removed']} candidate profile(s), {$result['jobs_removed']} auto-created job opening(s){$clientRemovedText}."
        );
    }

    /**
     * Chunked JSON endpoint: downloads pending imported external resume URLs into the Private File Storage Vault
     * (8 per batch) so large 400+ candidate imports never time out on Hostinger shared hosting.
     */
    public function syncExternalResumes(Request $request)
    {
        $batchSize = max(1, min(15, $request->integer('batch_size', 8)));
        $importLogId = $request->integer('import_log_id') ?: null;

        $result = $this->exportImportService->syncPendingExternalResumes($batchSize, $importLogId);

        return response()->json([
            'status' => 'ok',
            'synced' => $result['synced'],
            'failed' => $result['failed'],
            'remaining' => $result['remaining'],
            'recent_files' => $result['recent_files'],
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    public function export(Request $request)
    {
        $candidates = $this->filteredCandidatesQuery($request)
            ->with(['assignedRecruiter', 'skills'])
            ->orderByDesc('id')
            ->limit(5000)
            ->get();

        $headers = [
            'Candidate ID', 'Full Name', 'Mobile Number', 'Email', 'Current Location',
            'Current Employer', 'Current Designation', 'Total Experience (Yrs)',
            'Current CTC', 'Expected CTC', 'Currency', 'Notice Period (Days)',
            'Skills', 'Source', 'Consent Status', 'Current Stage', 'Assigned Recruiter',
        ];

        $rows = $candidates->map(fn (Candidate $c) => [
            $c->candidate_code,
            $c->full_name,
            $c->mobile_number,
            $c->email,
            $c->current_location,
            $c->current_employer,
            $c->current_designation,
            $c->total_experience,
            $c->current_ctc,
            $c->expected_ctc,
            $c->currency,
            $c->notice_period_days,
            $c->skills->pluck('skill_name')->implode(', '),
            $c->source,
            $c->consent_status,
            $c->current_stage,
            $c->assignedRecruiter?->name,
        ]);

        $filename = 'orbitouch_candidates_'.now()->format('Ymd_His').'.csv';
        $csv = $this->exportImportService->generateSafeCsv('candidates', $filename, $headers, $rows);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /**
     * Super Admin only: configure which Edit Candidate form fields are mandatory for all recruiters.
     */
    public function updateEditFieldRequirements(Request $request)
    {
        abort_unless(Auth::user()?->isSuperAdmin(), 403, 'Only administrators can edit mandatory form fields.');

        $validated = $request->validate([
            'fields' => ['required', 'array'],
        ]);

        $defaults = Candidate::editProfileDefaultMandatoryFields();
        $old = Candidate::editProfileMandatoryFields();
        $normalized = [];

        foreach ($defaults as $key => $defaultVal) {
            if (array_key_exists($key, $validated['fields'])) {
                $normalized[$key] = filter_var($validated['fields'][$key], FILTER_VALIDATE_BOOLEAN);
            } else {
                $normalized[$key] = $old[$key] ?? $defaultVal;
            }
        }

        // Primary database identifiers remain always required.
        $normalized['full_name'] = true;
        $normalized['mobile_number'] = true;

        SystemSetting::setValue(
            Candidate::EDIT_PROFILE_MANDATORY_SETTING_KEY,
            $normalized,
            'candidates',
            'json',
            Auth::id()
        );

        AuditService::log(
            'settings.candidate_edit_fields.updated',
            'settings',
            null,
            $old,
            $normalized,
            'Updated mandatory field settings for Edit Candidate profile form'
        );

        return response()->json([
            'status' => 'ok',
            'fields' => $normalized,
            'message' => 'Mandatory field settings saved for all recruiters.',
        ]);
    }
}
