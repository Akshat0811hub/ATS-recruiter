<?php

namespace App\Http\Controllers;

use App\Models\AtsNotification;
use App\Models\CandidateApplication;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\ClientSubmission;
use App\Models\EmailLog;
use App\Models\InterviewRoundDefinition;
use App\Models\JobAssignment;
use App\Models\JobRequirement;
use App\Models\JobScreeningQuestion;
use App\Models\SystemSetting;
use App\Models\Team;
use App\Models\User;
use App\Services\AuditService;
use App\Services\EmailService;
use App\Services\JobDuplicateService;
use App\Services\RecruitmentAccess;
use App\Services\StorageManagementService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class JobRequirementController extends Controller
{
    public const ARCHIVED_STATUSES = ['successfully_closed', 'cancelled', 'on_hold'];

    public const REJECTED_STAGES = [
        'rejected',
        'internal_rejected',
        'client_rejected',
        'interview_failed',
    ];

    public const SHARED_STAGES = [
        'submitted',
        'client_shortlisted',
        'interview_scheduled',
        'interview_in_progress',
        'selected',
        'offer_released',
        'offer_accepted',
        'joining_pending',
        'joined',
        'client_rejected',
    ];

    public function __construct(
        private readonly StorageManagementService $storageService,
        private readonly EmailService $emailService,
        private readonly JobDuplicateService $jobDuplicateService
    ) {}

    public function index(Request $request)
    {
        $user = RecruitmentAccess::effectiveUser() ?? Auth::user();
        $showArchived = $request->boolean('archived');

        $baseScope = RecruitmentAccess::query(JobRequirement::class);
        if ($user->isRecruiter()) {
            $baseScope->whereHas('assignments', fn ($q) => $q->where('recruiter_id', $user->id)->where('status', 'active'));
        }

        $activeTotalCount = (clone $baseScope)->whereNotIn('status', self::ARCHIVED_STATUSES)->count();
        $archivedTotalCount = (clone $baseScope)->whereIn('status', self::ARCHIVED_STATUSES)->count();

        $query = (clone $baseScope)
            ->with([
                'client.accountManager',
                'assignedTeam',
                'assignments' => fn ($q) => $q->where('status', 'active')->with('recruiter'),
                'applications' => fn ($q) => RecruitmentAccess::scope($q)
                    ->with(['candidate:id,full_name,mobile_number', 'recruiter:id,name'])
                    ->orderByDesc('stage_updated_at'),
                'submissions' => fn ($q) => RecruitmentAccess::scope($q)
                    ->select(['id', 'job_requirement_id', 'candidate_application_id', 'submitted_at'])
                    ->orderByDesc('submitted_at'),
            ])
            ->withCount([
                'applications' => fn ($q) => RecruitmentAccess::scope($q),
                'submissions' => fn ($q) => RecruitmentAccess::scope($q),
                'interviews' => fn ($q) => RecruitmentAccess::scope($q),
                'offers' => fn ($q) => RecruitmentAccess::scope($q),
                'joinings' => fn ($q) => RecruitmentAccess::scope($q),
                'joinings as visible_joined_count' => fn ($q) => RecruitmentAccess::scope($q)->whereIn('status', ['joined', 'placement_completed']),
                'applications as joined_apps_count' => fn ($q) => RecruitmentAccess::scope($q)->where('pipeline_stage', 'joined'),
                'assignments as active_assignments_count' => fn ($q) => $q->where('status', 'active'),
                'applications as leads_count' => fn ($q) => RecruitmentAccess::scope($q)->whereIn('pipeline_stage', ['sourced', 'called', 'contacted', 'interested']),
                'applications as inprocess_count' => fn ($q) => RecruitmentAccess::scope($q)->whereIn('pipeline_stage', [
                    'screened', 'submitted', 'client_shortlisted', 'interview_scheduled', 'interview_in_progress', 'selected',
                ]),
                'applications as offered_count' => fn ($q) => RecruitmentAccess::scope($q)->whereIn('pipeline_stage', ['offer_released', 'offer_accepted', 'joining_pending']),
            ]);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        } elseif ($request->boolean('active') || $request->boolean('overdue')) {
            $query->whereNotIn('status', array_merge(['draft'], self::ARCHIVED_STATUSES))->where('remaining_count', '>', 0);
        } elseif ($showArchived) {
            $query->whereIn('status', self::ARCHIVED_STATUSES);
        } else {
            $query->whereNotIn('status', self::ARCHIVED_STATUSES);
        }

        if ($request->boolean('overdue')) {
            $query->whereDate('expected_closure_date', '<', today()->toDateString());
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('job_code', 'like', "%{$search}%")
                    ->orWhere('location', 'like', "%{$search}%")
                    ->orWhere('department', 'like', "%{$search}%")
                    ->orWhereHas('client', fn ($cq) => $cq->where('company_name', 'like', "%{$search}%"));
            });
        }

        if ($clientId = $request->query('client_id')) {
            $query->where('client_id', $clientId);
        }

        if ($recruiterId = $request->query('recruiter_id')) {
            $query->whereHas('assignments', fn ($q) => $q->where('recruiter_id', $recruiterId)->where('status', 'active'));
        }

        if ($accountManagerId = $request->query('account_manager_id')) {
            $query->where(function ($q) use ($accountManagerId) {
                $q->where('created_by', $accountManagerId)
                    ->orWhereHas('client', fn ($cq) => $cq->where('account_manager_id', $accountManagerId));
            });
        }

        if ($priority = $request->query('priority')) {
            $query->where('priority', $priority);
        }

        if ($dateRange = $request->query('date_range')) {
            $now = Carbon::now('Asia/Kolkata');
            match ($dateRange) {
                'today' => $query->whereDate('created_at', $now->toDateString()),
                '7d' => $query->where('created_at', '>=', $now->copy()->subDays(7)->startOfDay()),
                'this_month' => $query->whereBetween('created_at', [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()]),
                '30d' => $query->where('created_at', '>=', $now->copy()->subDays(30)->startOfDay()),
                default => null,
            };
        }

        $jobs = $query->orderByDesc('id')->paginate(24)->withQueryString();
        $clients = RecruitmentAccess::query(Client::class)->where('status', 'active')->orderBy('company_name')->get();
        $teams = RecruitmentAccess::query(Team::class)->where('is_active', true)->get();
        $recruiters = User::whereHas('role', fn ($q) => $q->whereIn('slug', ['recruiter', 'team_leader']))
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role_id', 'designation']);
        $accountManagers = User::whereHas('role', fn ($q) => $q->whereIn('slug', ['super_admin', 'manager', 'team_leader']))
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        $duplicateJobGroups = (! $showArchived && ($user->isSuperAdmin() || $user->hasPermission('jobs.create') || $user->hasPermission('jobs.update')))
            ? $this->jobDuplicateService->findActiveDuplicateGroups()
            : collect();

        return response()->view('jobs.index', compact(
            'jobs',
            'clients',
            'teams',
            'recruiters',
            'accountManagers',
            'activeTotalCount',
            'archivedTotalCount',
            'showArchived',
            'duplicateJobGroups'
        ))->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    /**
     * Real-time duplicate job opening tracker endpoint called from the Add/Edit Job wizard.
     */
    public function checkDuplicates(Request $request)
    {
        $clientId = $request->integer('client_id') ?: null;
        $clientName = trim((string) $request->query('client_name', ''));
        $title = trim((string) $request->query('title', ''));
        $location = trim((string) $request->query('location', ''));
        $excludeJobId = $request->integer('exclude_job_id') ?: null;

        $duplicates = $this->jobDuplicateService->findDuplicates(
            $clientId,
            $clientName !== '' ? $clientName : null,
            $title !== '' ? $title : null,
            $location !== '' ? $location : null,
            $excludeJobId
        );

        $existingClient = ($clientId === null && $clientName !== '')
            ? $this->jobDuplicateService->findMatchingClientByName($clientName)
            : null;

        $effectiveClientId = $clientId ?: ($existingClient['id'] ?? null);
        $clientActiveJobs = collect();
        $clientActiveCount = 0;

        if ($effectiveClientId) {
            $activeClientQuery = JobRequirement::query()
                ->with('creator:id,name')
                ->where('client_id', $effectiveClientId)
                ->whereNotIn('status', JobDuplicateService::INACTIVE_STATUSES)
                ->when($excludeJobId, fn ($q) => $q->where('id', '!=', $excludeJobId));

            $clientActiveCount = (clone $activeClientQuery)->count();
            $clientActiveJobs = (clone $activeClientQuery)
                ->orderByDesc('id')
                ->limit(6)
                ->get(['id', 'job_code', 'title', 'location', 'openings_count', 'status', 'created_by', 'created_at'])
                ->map(fn (JobRequirement $j): array => [
                    'id' => $j->id,
                    'job_code' => $j->job_code,
                    'title' => $j->title,
                    'location' => $j->location ?: 'N/A',
                    'openings_count' => (int) $j->openings_count,
                    'created_by_name' => $j->creator?->name ?? 'Team',
                    'created_at_label' => $j->created_at?->timezone('Asia/Kolkata')->format('d M Y') ?? '',
                    'can_open' => RecruitmentAccess::allows($j),
                    'open_url' => RecruitmentAccess::allows($j) ? route('jobs.show', $j) : null,
                ])
                ->values();
        }

        $hasExactActive = $duplicates->contains(
            fn (array $m): bool => ($m['match_level'] ?? '') === 'exact' && (bool) ($m['is_active'] ?? false)
        );

        return response()->json([
            'duplicates' => $duplicates->values()->all(),
            'has_exact_active' => $hasExactActive,
            'existing_client' => $existingClient,
            'client_active_jobs_count' => $clientActiveCount,
            'client_active_jobs' => $clientActiveJobs->all(),
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    public function create(Request $request)
    {
        $clients = RecruitmentAccess::query(Client::class)->where('status', 'active')->orderBy('company_name')->get();
        $teams = RecruitmentAccess::query(Team::class)->where('is_active', true)->orderBy('name')->get();
        $recruiters = User::with('role')
            ->whereHas('role', fn ($q) => $q->whereIn('slug', ['recruiter', 'team_leader']))
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
        $accountManagers = User::whereHas('role', fn ($q) => $q->whereIn('slug', ['super_admin', 'manager', 'team_leader']))
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $selectedClientId = $request->integer('client_id') ?: null;

        return view('jobs.wizard', [
            'mode' => 'create',
            'job' => null,
            'clients' => $clients,
            'teams' => $teams,
            'recruiters' => $recruiters,
            'accountManagers' => $accountManagers,
            'selectedClientId' => $selectedClientId,
        ]);
    }

    public function edit(Request $request, JobRequirement $job)
    {
        $job->load(['client', 'jdStorage', 'screeningQuestions', 'interviewRoundDefinitions', 'activeAssignments']);

        $clients = RecruitmentAccess::query(Client::class)->orderBy('company_name')->get();
        $teams = RecruitmentAccess::query(Team::class)->where('is_active', true)->orderBy('name')->get();
        $recruiters = User::with('role')
            ->whereHas('role', fn ($q) => $q->whereIn('slug', ['recruiter', 'team_leader']))
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
        $accountManagers = User::whereHas('role', fn ($q) => $q->whereIn('slug', ['super_admin', 'manager', 'team_leader']))
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        return view('jobs.wizard', [
            'mode' => 'edit',
            'job' => $job,
            'clients' => $clients,
            'teams' => $teams,
            'recruiters' => $recruiters,
            'accountManagers' => $accountManagers,
            'selectedClientId' => $job->client_id,
            'returnTo' => $request->query('return_to'),
        ]);
    }

    public function store(Request $request)
    {
        $creatingNewClient = $request->input('client_mode') === 'new';

        $data = $request->validate([
            'client_mode' => ['nullable', 'in:existing,new'],
            'client_id' => [$creatingNewClient ? 'nullable' : 'required', 'nullable', 'exists:clients,id'],
            'new_client_name' => [$creatingNewClient ? 'required' : 'nullable', 'nullable', 'string', 'max:180'],
            'new_client_industry' => ['nullable', 'string', 'max:120'],
            'new_client_city' => ['nullable', 'string', 'max:120'],
            'title' => ['required', 'string', 'max:200'],
            'openings_count' => ['nullable', 'integer', 'min:1', 'max:500'],
            'department' => ['nullable', 'string', 'max:120'],
            'industry' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string'],
            'required_education' => ['nullable', 'string', 'max:255'],
            'required_skills_csv' => ['nullable', 'string'],
            'preferred_skills_csv' => ['nullable', 'string'],
            'min_experience' => ['nullable', 'numeric', 'min:0'],
            'max_experience' => ['nullable', 'numeric', 'min:0'],
            'min_salary' => ['nullable', 'numeric', 'min:0'],
            'max_salary' => ['nullable', 'numeric', 'min:0', 'gte:min_salary'],
            'min_ctc_lakhs' => ['nullable', 'numeric', 'min:0'],
            'max_ctc_lakhs' => ['nullable', 'numeric', 'min:0', 'gte:min_ctc_lakhs'],
            'currency' => ['nullable', 'string', 'max:10'],
            'location' => ['nullable', 'string', 'max:180'],
            'country' => ['nullable', 'string', 'max:100'],
            'work_mode' => ['nullable', 'in:onsite,hybrid,remote'],
            'employment_type' => ['nullable', 'in:full_time,contract,part_time,consultant'],
            'notice_period_preference' => ['nullable', 'string', 'max:60'],
            'gender_preference' => ['nullable', 'string', 'max:40'],
            'priority' => ['nullable', 'in:critical,high,medium,low'],
            'expected_closure_date' => ['nullable', 'date'],
            'client_instructions' => ['nullable', 'string'],
            'internal_instructions' => ['nullable', 'string'],
            'status' => ['nullable', 'string'],
            'assigned_team_id' => ['nullable', 'exists:teams,id'],
            'account_manager_id' => ['nullable', 'exists:users,id'],
            'jd_file' => ['nullable', 'file', 'mimes:pdf,doc,docx,rtf,txt,png,jpg,jpeg', 'max:10240'],
            'interview_rounds' => ['nullable', 'array'],
            'interview_rounds.*.name' => ['required_with:interview_rounds', 'string', 'max:150'],
            'interview_rounds.*.mode' => ['nullable', 'string', 'max:40'],
            'interview_rounds.*.duration' => ['nullable', 'integer', 'min:10', 'max:360'],
            'screening_questions' => ['nullable', 'array'],
            'assign_mode' => ['nullable', 'in:all,selected,none'],
            'recruiter_ids' => ['nullable', 'array'],
            'recruiter_ids.*' => ['exists:users,id'],
            'submission_target' => ['nullable', 'integer', 'min:1', 'max:200'],
            'hr_poc_name' => ['nullable', 'string', 'max:150'],
            'hr_poc_email' => ['nullable', 'email', 'max:180'],
            'hr_poc_phone' => ['nullable', 'string', 'max:30'],
            'hr_poc_designation' => ['nullable', 'string', 'max:120'],
            'commercial_type' => ['nullable', 'in:percentage,flat'],
            'placement_fee_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'flat_placement_fee' => ['nullable', 'numeric', 'min:0'],
            'replacement_period_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'commercial_notes' => ['nullable', 'string', 'max:500'],
            'allow_duplicate_confirm' => ['nullable', 'boolean'],
        ]);

        // Server-side Duplicate Job Opening Guard: prevent accidental double-creation unless explicitly confirmed
        $duplicateMatches = $this->jobDuplicateService->findDuplicates(
            $creatingNewClient ? null : (int) ($data['client_id'] ?? 0),
            $creatingNewClient ? trim((string) ($data['new_client_name'] ?? '')) : null,
            trim((string) $data['title']),
            trim((string) ($data['location'] ?? ''))
        );

        $exactActiveDuplicates = $duplicateMatches->filter(
            fn (array $m): bool => ($m['match_level'] ?? '') === 'exact' && (bool) ($m['is_active'] ?? false)
        )->values();

        if ($exactActiveDuplicates->isNotEmpty() && ! $request->boolean('allow_duplicate_confirm')) {
            $first = $exactActiveDuplicates->first();

            return back()
                ->withInput()
                ->with('duplicate_job_matches', $exactActiveDuplicates->all())
                ->withErrors([
                    'title' => "Duplicate Opening Detected! [{$first['job_code']}] {$first['title']} for {$first['client_name']} is already open (created by {$first['created_by_name']}). Dobara mat banao — open the existing job instead, or tick the duplicate confirmation box below if you really need a separate opening.",
                ]);
        }

        return DB::transaction(function () use ($request, $data, $creatingNewClient) {
            if ($creatingNewClient) {
                $client = Client::create([
                    'company_name' => trim((string) $data['new_client_name']),
                    'industry' => $data['new_client_industry'] ?? ($data['industry'] ?? null),
                    'city' => ($data['new_client_city'] ?? null) ?: ($data['location'] ?? 'India'),
                    'country' => $data['country'] ?? 'India',
                    'primary_hr_name' => ($data['hr_poc_name'] ?? null) ?: 'HR Team',
                    'primary_hr_email' => ($data['hr_poc_email'] ?? null) ?: 'hr@'.(Str::slug(trim((string) $data['new_client_name'])) ?: 'client').'.com',
                    'primary_hr_phone' => ($data['hr_poc_phone'] ?? null) ?: '0000000000',
                    'account_manager_id' => $data['account_manager_id'] ?? Auth::id(),
                    'placement_fee_percentage' => $data['placement_fee_percentage'] ?? 8.33,
                    'flat_placement_fee' => $data['flat_placement_fee'] ?? null,
                    'currency' => $data['currency'] ?? 'INR',
                    'replacement_period_days' => $data['replacement_period_days'] ?? 90,
                    'payment_terms_days' => $data['payment_terms_days'] ?? 30,
                    'status' => 'active',
                    'created_by' => Auth::id(),
                ]);
            } else {
                $client = Client::findOrFail($data['client_id']);
            }

            $jdStorageId = null;
            if ($request->hasFile('jd_file')) {
                try {
                    $rec = $this->storageService->storePrivateFile(
                        $request->file('jd_file'),
                        'jd',
                        JobRequirement::class
                    );
                    $jdStorageId = $rec->id;
                } catch (\Throwable $e) {
                    return back()->withInput()->withErrors(['jd_file' => $e->getMessage()]);
                }
            }

            $minSalary = $data['min_salary'] ?? (isset($data['min_ctc_lakhs']) && $data['min_ctc_lakhs'] !== null ? round(((float) $data['min_ctc_lakhs']) * 100000, 2) : null);
            $maxSalary = $data['max_salary'] ?? (isset($data['max_ctc_lakhs']) && $data['max_ctc_lakhs'] !== null ? round(((float) $data['max_ctc_lakhs']) * 100000, 2) : null);

            $reqSkills = ! empty($data['required_skills_csv'])
                ? array_values(array_filter(array_map('trim', explode(',', $data['required_skills_csv']))))
                : [];
            $prefSkills = ! empty($data['preferred_skills_csv'])
                ? array_values(array_filter(array_map('trim', explode(',', $data['preferred_skills_csv']))))
                : [];

            $roundsInput = ! empty($data['interview_rounds']) ? array_values($data['interview_rounds']) : [
                ['name' => 'Round 1: HR Screening', 'mode' => 'telephonic', 'duration' => 30],
                ['name' => 'Round 2: Technical / Functional Interview', 'mode' => 'video', 'duration' => 45],
                ['name' => 'Round 3: Final Management Discussion', 'mode' => 'face_to_face', 'duration' => 45],
            ];

            $customData = [
                'gender_preference' => $data['gender_preference'] ?? 'Any',
                'account_manager_id' => $data['account_manager_id'] ?? $client->account_manager_id,
                'hr_poc' => [
                    'name' => $data['hr_poc_name'] ?? $client->primary_hr_name,
                    'email' => $data['hr_poc_email'] ?? $client->primary_hr_email,
                    'phone' => $data['hr_poc_phone'] ?? $client->primary_hr_phone,
                    'designation' => $data['hr_poc_designation'] ?? 'HR POC',
                ],
                'commercial' => [
                    'type' => $data['commercial_type'] ?? 'percentage',
                    'fee_percentage' => isset($data['placement_fee_percentage']) ? (float) $data['placement_fee_percentage'] : (float) ($client->placement_fee_percentage ?? 8.33),
                    'flat_fee' => isset($data['flat_placement_fee']) ? (float) $data['flat_placement_fee'] : (float) ($client->flat_placement_fee ?? 0),
                    'replacement_days' => (int) ($data['replacement_period_days'] ?? $client->replacement_period_days ?? 90),
                    'payment_terms_days' => (int) ($data['payment_terms_days'] ?? $client->payment_terms_days ?? 30),
                    'notes' => $data['commercial_notes'] ?? null,
                ],
            ];

            if (! empty($data['hr_poc_name']) && ! empty($data['hr_poc_email'])) {
                ClientContact::firstOrCreate(
                    ['client_id' => $client->id, 'email' => strtolower(trim($data['hr_poc_email']))],
                    [
                        'name' => $data['hr_poc_name'],
                        'phone' => $data['hr_poc_phone'] ?? null,
                        'designation' => $data['hr_poc_designation'] ?? 'HR Representative',
                        'is_primary' => false,
                    ]
                );
            }

            if (isset($data['placement_fee_percentage']) || isset($data['flat_placement_fee'])) {
                $client->update([
                    'placement_fee_percentage' => $data['placement_fee_percentage'] ?? $client->placement_fee_percentage,
                    'flat_placement_fee' => $data['flat_placement_fee'] ?? $client->flat_placement_fee,
                    'replacement_period_days' => $data['replacement_period_days'] ?? $client->replacement_period_days,
                    'payment_terms_days' => $data['payment_terms_days'] ?? $client->payment_terms_days,
                ]);
            }

            $openingsCount = max(1, (int) ($data['openings_count'] ?? 1));
            $minExperience = (float) ($data['min_experience'] ?? 0);
            $location = trim((string) ($data['location'] ?? '')) ?: 'India';

            $job = JobRequirement::create([
                'client_id' => $client->id,
                'title' => $data['title'],
                'openings_count' => $openingsCount,
                'joined_count' => 0,
                'remaining_count' => $openingsCount,
                'department' => $data['department'] ?? null,
                'industry' => $data['industry'] ?? $client->industry,
                'description' => $data['description'] ?? null,
                'jd_storage_id' => $jdStorageId,
                'required_education' => $data['required_education'] ?? null,
                'required_skills' => $reqSkills,
                'preferred_skills' => $prefSkills,
                'min_experience' => $minExperience,
                'max_experience' => $data['max_experience'] ?? null,
                'min_salary' => $minSalary,
                'max_salary' => $maxSalary,
                'currency' => $data['currency'] ?? 'INR',
                'location' => $location,
                'country' => $data['country'] ?? 'India',
                'work_mode' => $data['work_mode'] ?? 'onsite',
                'employment_type' => $data['employment_type'] ?? 'full_time',
                'notice_period_preference' => $data['notice_period_preference'] ?? 'Immediate to 30 Days',
                'priority' => $data['priority'] ?? 'high',
                'expected_closure_date' => $data['expected_closure_date'] ?? null,
                'interview_rounds_count' => count($roundsInput),
                'client_instructions' => $data['client_instructions'] ?? null,
                'internal_instructions' => $data['internal_instructions'] ?? null,
                'status' => $data['status'] ?? 'approved',
                'assigned_team_id' => $data['assigned_team_id'] ?? null,
                'custom_fields_data' => $customData,
                'created_by' => Auth::id(),
            ]);

            foreach ($roundsInput as $idx => $r) {
                InterviewRoundDefinition::create([
                    'job_requirement_id' => $job->id,
                    'round_number' => $idx + 1,
                    'round_name' => $r['name'],
                    'interview_mode' => $r['mode'] ?? 'video',
                    'default_duration_minutes' => (int) ($r['duration'] ?? 45),
                    'is_mandatory' => true,
                ]);
            }

            $this->persistScreeningQuestions($job, $data['screening_questions'] ?? []);

            $assignMode = $data['assign_mode'] ?? null;
            if ($assignMode === 'all' || ! empty($data['recruiter_ids'])) {
                $targetRecruiterIds = $assignMode === 'all'
                    ? User::whereHas('role', fn ($q) => $q->whereIn('slug', ['recruiter', 'team_leader']))->where('is_active', true)->pluck('id')->all()
                    : array_map('intval', $data['recruiter_ids'] ?? []);

                $this->applyTeamAssignmentIds(
                    $job,
                    $targetRecruiterIds,
                    (int) ($data['submission_target'] ?? 5),
                    $job->priority
                );
            }

            AuditService::log('job.created', $job, $job->id, null, [
                'job_code' => $job->job_code,
                'title' => $job->title,
                'openings_count' => $job->openings_count,
            ]);

            if ($client->primary_hr_email) {
                $this->emailService->sendTemplatedEmail(
                    'client_requirement_acknowledgement',
                    $client->primary_hr_email,
                    $client->primary_hr_name,
                    [
                        'client_name' => $client->primary_hr_name,
                        'job_title' => $job->title,
                        'job_code' => $job->job_code,
                        'openings_count' => $job->openings_count,
                    ],
                    $job
                );
            }

            if ($request->boolean('redirect_to_index')) {
                return redirect()->route('jobs.index')->with('success', "Job Opening [{$job->title} @ {$client->company_name}] ({$job->job_code}) published.");
            }

            return redirect()->route('jobs.show', $job)->with('success', "Job Requirement [{$job->title}] ({$job->job_code}) created.");
        });
    }

    public function show(JobRequirement $job)
    {
        $user = RecruitmentAccess::effectiveUser() ?? Auth::user();
        if (
            $user->isRecruiter()
            && (int) $job->created_by !== (int) $user->id
            && ! $job->assignments()->where('recruiter_id', $user->id)->where('status', 'active')->exists()
        ) {
            abort(403, 'You are not assigned to this job requirement.');
        }

        $job->load([
            'client',
            'jdStorage',
            'assignedTeam',
            'assignments.recruiter',
            'screeningQuestions',
            'interviewRoundDefinitions',
            'applications' => fn ($q) => RecruitmentAccess::scope($q)->with([
                'candidate.primaryResume',
                'candidate.skills',
                'candidate.assignedRecruiter',
                'recruiter',
                'joiningRecord',
                'offer',
                'statusHistory.changer',
            ]),
            'submissions' => fn ($q) => RecruitmentAccess::scope($q),
            'interviews' => fn ($q) => RecruitmentAccess::scope($q),
            'offers' => fn ($q) => RecruitmentAccess::scope($q),
            'joinings' => fn ($q) => RecruitmentAccess::scope($q),
        ]);

        $recruiters = RecruitmentAccess::query(User::class)->whereHas('role', fn ($q) => $q->whereIn('slug', ['recruiter', 'team_leader']))
            ->where('is_active', true)
            ->withCount('jobAssignments')
            ->get();

        $transferTargets = $user->hasRole(['super_admin', 'team_leader'])
            ? User::with('role')
                ->where('is_active', true)
                ->whereHas('role', fn ($q) => $q->whereIn('slug', ['super_admin', 'manager', 'team_leader', 'recruiter']))
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role_id', 'designation'])
            : collect();

        $historyCutoff = now()->subMonths(12);
        $rejectedHistoryApps = RecruitmentAccess::scope(
            CandidateApplication::onlyTrashed()
                ->where('job_requirement_id', $job->id)
                ->whereIn('pipeline_stage', ['rejected', 'internal_rejected', 'client_rejected'])
                ->where(function ($query) use ($historyCutoff): void {
                    $query->where('deleted_at', '>=', $historyCutoff)
                        ->orWhere('stage_updated_at', '>=', $historyCutoff)
                        ->orWhere('created_at', '>=', $historyCutoff);
                })
        )->with([
            'candidate.primaryResume',
            'candidate.skills',
            'candidate.assignedRecruiter',
            'recruiter',
            'joiningRecord',
            'offer',
            'statusHistory.changer',
        ])->get();

        return response()
            ->view('jobs.show', compact('job', 'recruiters', 'transferTargets', 'rejectedHistoryApps'))
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    public function update(Request $request, JobRequirement $job)
    {
        $data = $request->validate([
            'client_id' => ['nullable', 'exists:clients,id'],
            'title' => ['required', 'string', 'max:200'],
            'openings_count' => ['nullable', 'integer', 'min:1', 'max:500'],
            'department' => ['nullable', 'string', 'max:120'],
            'industry' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string'],
            'required_education' => ['nullable', 'string', 'max:255'],
            'required_skills_csv' => ['nullable', 'string'],
            'preferred_skills_csv' => ['nullable', 'string'],
            'min_experience' => ['nullable', 'numeric', 'min:0'],
            'max_experience' => ['nullable', 'numeric', 'min:0', 'gte:min_experience'],
            'min_salary' => ['nullable', 'numeric', 'min:0'],
            'max_salary' => ['nullable', 'numeric', 'min:0', 'gte:min_salary'],
            'min_ctc_lakhs' => ['nullable', 'numeric', 'min:0'],
            'max_ctc_lakhs' => ['nullable', 'numeric', 'min:0', 'gte:min_ctc_lakhs'],
            'location' => ['nullable', 'string', 'max:180'],
            'country' => ['nullable', 'string', 'max:100'],
            'work_mode' => ['nullable', 'in:onsite,hybrid,remote'],
            'employment_type' => ['nullable', 'in:full_time,contract,part_time,consultant'],
            'notice_period_preference' => ['nullable', 'string', 'max:60'],
            'gender_preference' => ['nullable', 'string', 'max:40'],
            'priority' => ['nullable', 'in:critical,high,medium,low'],
            'expected_closure_date' => ['nullable', 'date'],
            'status' => ['nullable', 'string'],
            'client_instructions' => ['nullable', 'string'],
            'internal_instructions' => ['nullable', 'string'],
            'jd_file' => ['nullable', 'file', 'mimes:pdf,doc,docx,rtf,txt,png,jpg,jpeg', 'max:10240'],
            'interview_rounds' => ['nullable', 'array'],
            'interview_rounds.*.name' => ['required_with:interview_rounds', 'string', 'max:150'],
            'interview_rounds.*.mode' => ['nullable', 'string', 'max:40'],
            'interview_rounds.*.duration' => ['nullable', 'integer', 'min:10', 'max:360'],
            'screening_questions' => ['nullable', 'array'],
            'sync_team_from_wizard' => ['nullable', 'boolean'],
            'assign_mode' => ['nullable', 'in:all,selected,none'],
            'recruiter_ids' => ['nullable', 'array'],
            'recruiter_ids.*' => ['exists:users,id'],
            'submission_target' => ['nullable', 'integer', 'min:1', 'max:200'],
            'hr_poc_name' => ['nullable', 'string', 'max:150'],
            'hr_poc_email' => ['nullable', 'email', 'max:180'],
            'hr_poc_phone' => ['nullable', 'string', 'max:30'],
            'hr_poc_designation' => ['nullable', 'string', 'max:120'],
            'commercial_type' => ['nullable', 'in:percentage,flat'],
            'placement_fee_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'flat_placement_fee' => ['nullable', 'numeric', 'min:0'],
            'replacement_period_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'commercial_notes' => ['nullable', 'string', 'max:500'],
            'return_to' => ['nullable', 'in:show,index'],
        ]);

        return DB::transaction(function () use ($request, $job, $data) {
            if ($request->hasFile('jd_file')) {
                try {
                    $rec = $this->storageService->storePrivateFile(
                        $request->file('jd_file'),
                        'jd',
                        JobRequirement::class,
                        $job->id
                    );
                    $job->jd_storage_id = $rec->id;
                } catch (\Throwable $e) {
                    return back()->withInput()->withErrors(['jd_file' => $e->getMessage()]);
                }
            }

            if (array_key_exists('required_skills_csv', $data)) {
                $job->required_skills = array_values(array_filter(array_map('trim', explode(',', (string) $data['required_skills_csv']))));
            }
            if (array_key_exists('preferred_skills_csv', $data)) {
                $job->preferred_skills = array_values(array_filter(array_map('trim', explode(',', (string) $data['preferred_skills_csv']))));
            }

            $minSalary = $data['min_salary'] ?? (isset($data['min_ctc_lakhs']) && $data['min_ctc_lakhs'] !== null ? round(((float) $data['min_ctc_lakhs']) * 100000, 2) : $job->min_salary);
            $maxSalary = $data['max_salary'] ?? (isset($data['max_ctc_lakhs']) && $data['max_ctc_lakhs'] !== null ? round(((float) $data['max_ctc_lakhs']) * 100000, 2) : $job->max_salary);

            $customData = is_array($job->custom_fields_data) ? $job->custom_fields_data : [];
            if (isset($data['gender_preference'])) {
                $customData['gender_preference'] = $data['gender_preference'];
            }
            if (isset($data['hr_poc_name']) || isset($data['hr_poc_email']) || isset($data['hr_poc_phone'])) {
                $customData['hr_poc'] = [
                    'name' => $data['hr_poc_name'] ?? ($customData['hr_poc']['name'] ?? null),
                    'email' => $data['hr_poc_email'] ?? ($customData['hr_poc']['email'] ?? null),
                    'phone' => $data['hr_poc_phone'] ?? ($customData['hr_poc']['phone'] ?? null),
                    'designation' => $data['hr_poc_designation'] ?? ($customData['hr_poc']['designation'] ?? 'HR POC'),
                ];
            }
            if (isset($data['commercial_type']) || isset($data['placement_fee_percentage']) || isset($data['flat_placement_fee'])) {
                $customData['commercial'] = [
                    'type' => $data['commercial_type'] ?? ($customData['commercial']['type'] ?? 'percentage'),
                    'fee_percentage' => isset($data['placement_fee_percentage']) ? (float) $data['placement_fee_percentage'] : (float) ($customData['commercial']['fee_percentage'] ?? 8.33),
                    'flat_fee' => isset($data['flat_placement_fee']) ? (float) $data['flat_placement_fee'] : (float) ($customData['commercial']['flat_fee'] ?? 0),
                    'replacement_days' => (int) ($data['replacement_period_days'] ?? ($customData['commercial']['replacement_days'] ?? 90)),
                    'payment_terms_days' => (int) ($data['payment_terms_days'] ?? ($customData['commercial']['payment_terms_days'] ?? 30)),
                    'notes' => $data['commercial_notes'] ?? ($customData['commercial']['notes'] ?? null),
                ];
            }

            $oldStatus = $job->status;
            $job->fill([
                'client_id' => $data['client_id'] ?? $job->client_id,
                'title' => $data['title'],
                'openings_count' => (int) ($data['openings_count'] ?? $job->openings_count ?? 1),
                'department' => $data['department'] ?? $job->department,
                'industry' => $data['industry'] ?? $job->industry,
                'description' => array_key_exists('description', $data) ? $data['description'] : $job->description,
                'required_education' => $data['required_education'] ?? $job->required_education,
                'min_experience' => $data['min_experience'] ?? $job->min_experience ?? 0,
                'max_experience' => array_key_exists('max_experience', $data) ? $data['max_experience'] : $job->max_experience,
                'min_salary' => $minSalary,
                'max_salary' => $maxSalary,
                'location' => $data['location'] ?? $job->location ?? 'India',
                'country' => $data['country'] ?? $job->country,
                'work_mode' => $data['work_mode'] ?? $job->work_mode ?? 'onsite',
                'employment_type' => $data['employment_type'] ?? $job->employment_type,
                'notice_period_preference' => $data['notice_period_preference'] ?? $job->notice_period_preference,
                'priority' => $data['priority'] ?? $job->priority ?? 'high',
                'expected_closure_date' => array_key_exists('expected_closure_date', $data) ? $data['expected_closure_date'] : $job->expected_closure_date,
                'status' => $data['status'] ?? $job->status ?? 'approved',
                'client_instructions' => array_key_exists('client_instructions', $data) ? $data['client_instructions'] : $job->client_instructions,
                'internal_instructions' => array_key_exists('internal_instructions', $data) ? $data['internal_instructions'] : $job->internal_instructions,
                'custom_fields_data' => $customData,
            ]);
            $job->remaining_count = max(0, (int) $job->openings_count - (int) $job->joined_count);
            $job->save();
            $job->recalculateVacancies();

            if (array_key_exists('screening_questions', $data)) {
                $job->screeningQuestions()->delete();
                $this->persistScreeningQuestions($job, $data['screening_questions'] ?? []);
            }

            if (! empty($data['interview_rounds'])) {
                $job->interviewRoundDefinitions()->delete();
                foreach (array_values($data['interview_rounds']) as $idx => $r) {
                    InterviewRoundDefinition::create([
                        'job_requirement_id' => $job->id,
                        'round_number' => $idx + 1,
                        'round_name' => $r['name'],
                        'interview_mode' => $r['mode'] ?? 'video',
                        'default_duration_minutes' => (int) ($r['duration'] ?? 45),
                        'is_mandatory' => true,
                    ]);
                }
                $job->update(['interview_rounds_count' => count($data['interview_rounds'])]);
            }

            if ($request->boolean('sync_team_from_wizard')) {
                $assignMode = $data['assign_mode'] ?? 'selected';
                $targetIds = $assignMode === 'all'
                    ? User::whereHas('role', fn ($q) => $q->whereIn('slug', ['recruiter', 'team_leader']))->where('is_active', true)->pluck('id')->all()
                    : ($assignMode === 'none' ? [] : array_map('intval', $data['recruiter_ids'] ?? []));

                $this->applyTeamAssignmentIds($job, $targetIds, (int) ($data['submission_target'] ?? 5), $job->priority);
            }

            if ($oldStatus !== $job->status) {
                AuditService::recordStatusTransition($job, $oldStatus, $job->status, 'Updated job status');
            }
            AuditService::log('job.updated', $job, $job->id, ['status' => $oldStatus], ['status' => $job->status, 'openings_count' => $job->openings_count]);

            if (($data['return_to'] ?? null) === 'show') {
                return redirect()
                    ->route('jobs.show', $job)
                    ->with('success', "Job Opening [{$job->job_code}] updated.")
                    ->with('open_job_info', true);
            }

            if ($request->boolean('redirect_to_index')) {
                return redirect()->route('jobs.index')->with('success', "Job Opening [{$job->job_code}] updated.");
            }

            return back()->with('success', "Job Requirement [{$job->job_code}] updated.");
        });
    }

    public function syncTeamAssignments(Request $request, JobRequirement $job)
    {
        $data = $request->validate([
            'assign_mode' => ['required', 'in:all,selected,clear'],
            'recruiter_ids' => ['nullable', 'array'],
            'recruiter_ids.*' => ['exists:users,id'],
            'primary_recruiter_id' => ['nullable', 'exists:users,id'],
            'submission_target' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $targetRecruiterIds = match ($data['assign_mode']) {
            'all' => User::whereHas('role', fn ($q) => $q->whereIn('slug', ['recruiter', 'team_leader']))
                ->where('is_active', true)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all(),
            'clear' => [],
            default => array_values(array_unique(array_map('intval', $data['recruiter_ids'] ?? []))),
        };

        $primaryId = ! empty($data['primary_recruiter_id'])
            ? (int) $data['primary_recruiter_id']
            : ($targetRecruiterIds[0] ?? null);

        DB::transaction(function () use ($job, $targetRecruiterIds, $primaryId, $data) {
            $this->applyTeamAssignmentIds(
                $job,
                $targetRecruiterIds,
                (int) ($data['submission_target'] ?? 5),
                $job->priority ?: 'high',
                $primaryId
            );
        });

        $count = count($targetRecruiterIds);

        return back()->with('success', "Assigned team updated for {$job->title} ({$count} recruiter".($count === 1 ? '' : 's').' assigned).');
    }

    public function toggleArchive(JobRequirement $job)
    {
        $wasArchived = in_array($job->status, self::ARCHIVED_STATUSES, true);
        $newStatus = $wasArchived
            ? ($job->activeAssignments()->exists() ? 'assigned' : 'approved')
            : 'on_hold';

        $oldStatus = $job->status;
        $job->update(['status' => $newStatus]);

        AuditService::recordStatusTransition($job, $oldStatus, $newStatus, $wasArchived ? 'Restored from archive' : 'Archived job opening');

        return back()->with('success', $wasArchived
            ? "Restored job opening [{$job->job_code}] to Active Jobs."
            : "Archived job opening [{$job->job_code}]."
        );
    }

    public function destroy(JobRequirement $job)
    {
        $code = $job->job_code;
        $title = $job->title;
        $job->delete();

        AuditService::log('job.deleted', 'JobRequirement', $job->id, ['job_code' => $code, 'title' => $title], ['deleted' => true]);

        return redirect()->route('jobs.index')->with('success', "Deleted job opening [{$title}] ({$code}). You can restore it anytime from Recover Records.");
    }

    public function updateCommercial(Request $request, JobRequirement $job)
    {
        $data = $request->validate([
            'commercial_type' => ['required', 'in:percentage,flat'],
            'placement_fee_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'flat_placement_fee' => ['nullable', 'numeric', 'min:0'],
            'replacement_period_days' => ['required', 'integer', 'min:0', 'max:365'],
            'payment_terms_days' => ['required', 'integer', 'min:0', 'max:365'],
            'commercial_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $custom = is_array($job->custom_fields_data) ? $job->custom_fields_data : [];
        $custom['commercial'] = [
            'type' => $data['commercial_type'],
            'fee_percentage' => (float) ($data['placement_fee_percentage'] ?? 0),
            'flat_fee' => (float) ($data['flat_placement_fee'] ?? 0),
            'replacement_days' => (int) $data['replacement_period_days'],
            'payment_terms_days' => (int) $data['payment_terms_days'],
            'notes' => $data['commercial_notes'] ?? null,
        ];
        $job->update(['custom_fields_data' => $custom]);

        if ($job->client) {
            $job->client->update([
                'placement_fee_percentage' => $data['placement_fee_percentage'] ?? $job->client->placement_fee_percentage,
                'flat_placement_fee' => $data['flat_placement_fee'] ?? $job->client->flat_placement_fee,
                'replacement_period_days' => $data['replacement_period_days'],
                'payment_terms_days' => $data['payment_terms_days'],
            ]);
        }

        AuditService::log('job.commercial_updated', $job, $job->id, null, $custom['commercial']);

        return back()->with('success', "Commercial terms saved for {$job->title} ({$job->job_code}).");
    }

    public function assignRecruiters(Request $request, JobRequirement $job)
    {
        $data = $request->validate([
            'primary_recruiter_id' => ['required', 'exists:users,id'],
            'secondary_recruiter_ids' => ['nullable', 'array'],
            'secondary_recruiter_ids.*' => ['exists:users,id'],
            'deadline_date' => ['nullable', 'date'],
            'daily_sourcing_target' => ['required', 'integer', 'min:1'],
            'submission_target' => ['required', 'integer', 'min:1'],
            'priority' => ['required', 'in:critical,high,medium,low'],
            'internal_instructions' => ['nullable', 'string'],
        ]);

        DB::transaction(function () use ($job, $data) {
            $allRecruiterIds = array_unique(array_merge(
                [(int) $data['primary_recruiter_id']],
                array_map('intval', $data['secondary_recruiter_ids'] ?? [])
            ));

            foreach ($allRecruiterIds as $recruiterId) {
                $isPrimary = $recruiterId === (int) $data['primary_recruiter_id'];

                JobAssignment::updateOrCreate(
                    [
                        'job_requirement_id' => $job->id,
                        'recruiter_id' => $recruiterId,
                    ],
                    [
                        'assigned_by' => Auth::id(),
                        'is_primary' => $isPrimary,
                        'assigned_at' => now(),
                        'deadline_date' => $data['deadline_date'] ?? null,
                        'daily_sourcing_target' => $data['daily_sourcing_target'],
                        'submission_target' => $data['submission_target'],
                        'priority' => $data['priority'],
                        'status' => 'active',
                        'internal_instructions' => $data['internal_instructions'] ?? null,
                    ]
                );

                $recruiter = RecruitmentAccess::query(User::class)->find($recruiterId);
                if ($recruiter) {
                    AtsNotification::sendToUser(
                        $recruiter,
                        "New Requirement Assigned: {$job->title}",
                        "You have been assigned to {$job->job_code} ({$job->client?->company_name}). Target: {$data['submission_target']} submissions.",
                        'job_assignment',
                        "/jobs/{$job->id}"
                    );

                    $this->emailService->sendTemplatedEmail(
                        'recruiter_assignment',
                        $recruiter->email,
                        $recruiter->name,
                        [
                            'recruiter_name' => $recruiter->name,
                            'job_title' => $job->title,
                            'job_code' => $job->job_code,
                            'client_name' => $job->client?->company_name ?? '',
                            'submission_target' => $data['submission_target'],
                        ],
                        $job
                    );
                }
            }

            if (in_array($job->status, ['draft', 'new_requirement', 'pending_review', 'approved'], true)) {
                $job->update(['status' => 'assigned']);
            }

            AuditService::log('job.recruiters_assigned', $job, $job->id, null, [
                'assigned_recruiters' => $allRecruiterIds,
                'primary_recruiter_id' => $data['primary_recruiter_id'],
            ]);
        });

        return back()->with('success', 'Recruiters assigned and notified immediately.');
    }

    public function addInterviewRoundDefinition(Request $request, JobRequirement $job)
    {
        $data = $request->validate([
            'round_name' => ['required', 'string', 'max:150'],
            'interview_mode' => ['required', 'in:telephonic,video,face_to_face,technical_assessment,online_assessment'],
            'default_duration_minutes' => ['required', 'integer', 'min:10', 'max:360'],
        ]);

        $nextRoundNumber = ((int) $job->interviewRoundDefinitions()->max('round_number')) + 1;

        $round = InterviewRoundDefinition::create([
            'job_requirement_id' => $job->id,
            'round_number' => $nextRoundNumber,
            'round_name' => $data['round_name'],
            'interview_mode' => $data['interview_mode'],
            'default_duration_minutes' => $data['default_duration_minutes'],
            'is_mandatory' => true,
        ]);

        $job->update(['interview_rounds_count' => $nextRoundNumber]);

        AuditService::log('job.interview_round_added', $job, $job->id, null, $round->toArray());

        return back()->with('success', "Added interview stage [{$round->round_name}] (Round {$nextRoundNumber}).");
    }

    /**
     * Duplicate a previous requirement without duplicating its candidate applications.
     */
    public function duplicate(JobRequirement $job)
    {
        return DB::transaction(function () use ($job) {
            $clone = $job->replicate(['job_code', 'joined_count', 'remaining_count', 'status', 'approved_at', 'closed_at']);
            $clone->job_code = null;
            $clone->joined_count = 0;
            $clone->remaining_count = $job->openings_count;
            $clone->status = 'new_requirement';
            $clone->duplicated_from_id = $job->id;
            $clone->created_by = Auth::id();
            $clone->save();

            foreach ($job->interviewRoundDefinitions as $roundDef) {
                InterviewRoundDefinition::create([
                    'job_requirement_id' => $clone->id,
                    'round_number' => $roundDef->round_number,
                    'round_name' => $roundDef->round_name,
                    'interview_mode' => $roundDef->interview_mode,
                    'default_duration_minutes' => $roundDef->default_duration_minutes,
                    'is_mandatory' => $roundDef->is_mandatory,
                ]);
            }

            foreach ($job->screeningQuestions as $sq) {
                JobScreeningQuestion::create([
                    'job_requirement_id' => $clone->id,
                    'question' => $sq->question,
                    'question_type' => $sq->question_type,
                    'options' => $sq->options,
                    'expected_answer' => $sq->expected_answer,
                    'is_mandatory' => $sq->is_mandatory,
                    'sort_order' => $sq->sort_order,
                ]);
            }

            AuditService::log('job.duplicated', $clone, $clone->id, ['source_job_id' => $job->id], ['new_job_code' => $clone->job_code]);

            return redirect()->route('jobs.show', $clone)->with('success', "Duplicated requirement as [{$clone->job_code}] with 0 candidate applications.");
        });
    }

    /**
     * @param  array<int, mixed>  $questions
     */
    private function persistScreeningQuestions(JobRequirement $job, array $questions): void
    {
        $order = 1;
        foreach ($questions as $item) {
            $text = is_array($item) ? trim((string) ($item['question'] ?? '')) : trim((string) $item);
            if ($text === '') {
                continue;
            }
            $type = is_array($item) ? (string) ($item['type'] ?? 'text') : 'text';
            $mandatory = is_array($item) ? (bool) ($item['mandatory'] ?? true) : true;

            JobScreeningQuestion::create([
                'job_requirement_id' => $job->id,
                'question' => $text,
                'question_type' => in_array($type, ['text', 'boolean', 'number', 'choice'], true) ? $type : 'text',
                'is_mandatory' => $mandatory,
                'sort_order' => $order++,
            ]);
        }
    }

    /**
     * @param  array<int, int>  $recruiterIds
     */
    private function applyTeamAssignmentIds(
        JobRequirement $job,
        array $recruiterIds,
        int $submissionTarget = 5,
        string $priority = 'high',
        ?int $primaryId = null
    ): void {
        $existingActiveIds = $job->assignments()->where('status', 'active')->pluck('recruiter_id')->map(fn ($id) => (int) $id)->all();

        if (empty($recruiterIds)) {
            $job->assignments()->where('status', 'active')->update(['status' => 'paused']);
        } else {
            $job->assignments()
                ->where('status', 'active')
                ->whereNotIn('recruiter_id', $recruiterIds)
                ->update(['status' => 'paused']);
        }

        $effectivePrimary = $primaryId ?? ($recruiterIds[0] ?? null);

        foreach ($recruiterIds as $recruiterId) {
            $wasAlreadyActive = in_array($recruiterId, $existingActiveIds, true);

            JobAssignment::updateOrCreate(
                [
                    'job_requirement_id' => $job->id,
                    'recruiter_id' => $recruiterId,
                ],
                [
                    'assigned_by' => Auth::id(),
                    'is_primary' => $recruiterId === $effectivePrimary,
                    'assigned_at' => now(),
                    'daily_sourcing_target' => 5,
                    'submission_target' => $submissionTarget,
                    'priority' => $priority,
                    'status' => 'active',
                ]
            );

            if (! $wasAlreadyActive) {
                $recruiter = User::find($recruiterId);
                if ($recruiter) {
                    AtsNotification::sendToUser(
                        $recruiter,
                        "New Job Assigned: {$job->title}",
                        "You have been assigned to {$job->job_code} ({$job->client?->company_name}).",
                        'job_assignment',
                        "/jobs/{$job->id}"
                    );
                }
            }
        }

        if (! empty($recruiterIds) && in_array($job->status, ['draft', 'new_requirement', 'pending_review', 'approved'], true)) {
            $job->update(['status' => 'assigned']);
        }

        AuditService::log('job.team_synced', $job, $job->id, ['previous' => $existingActiveIds], ['assigned' => $recruiterIds]);
    }

    /**
     * Default IntelloHire-style candidate table columns.
     *
     * @return array<int, array{name: string, value: string}>
     */
    public static function defaultTableColumns(): array
    {
        return [
            ['name' => 'Profile', 'value' => '{{ designation }}'],
            ['name' => 'Candidate Name', 'value' => '{{ candidate_name }}'],
            ['name' => 'Phone', 'value' => '{{ candidate_phone }}'],
            ['name' => 'Email', 'value' => '{{ candidate_email }}'],
            ['name' => 'Total experience', 'value' => '{{ total_experience }}'],
            ['name' => 'Current ctc', 'value' => '{{ present_ctc }}'],
            ['name' => 'Expected ctc', 'value' => '{{ expected_ctc }}'],
            ['name' => 'Notice period', 'value' => '{{ notice_period }}'],
            ['name' => 'Current location', 'value' => '{{ candidate_city }}'],
            ['name' => 'Last company', 'value' => '{{ last_company }}'],
        ];
    }

    /**
     * Rich catalog of 24 commonly used columns for Customize Table -> Examples.
     *
     * @return array<int, array{name: string, value: string}>
     */
    public static function exampleTableColumns(): array
    {
        return [
            ['name' => 'Serial Number', 'value' => '{{ s_no }}'],
            ['name' => 'Candidate alternate mobile number', 'value' => '{{ candidate_alternate_phone }}'],
            ['name' => 'Profile / Current Designation', 'value' => '{{ designation }}'],
            ['name' => 'Candidate Name', 'value' => '{{ candidate_name }}'],
            ['name' => 'Phone', 'value' => '{{ candidate_phone }}'],
            ['name' => 'Email', 'value' => '{{ candidate_email }}'],
            ['name' => 'Total experience', 'value' => '{{ total_experience }}'],
            ['name' => 'Relevant experience', 'value' => '{{ relevant_experience }}'],
            ['name' => 'Current CTC (Lacs)', 'value' => '{{ present_ctc }}'],
            ['name' => 'Expected CTC (Lacs)', 'value' => '{{ expected_ctc }}'],
            ['name' => 'Hike (%)', 'value' => '{{ hike_percent }}'],
            ['name' => 'Notice period (Days)', 'value' => '{{ notice_period }}'],
            ['name' => 'Current location', 'value' => '{{ candidate_city }}'],
            ['name' => 'Preferred location', 'value' => '{{ preferred_location }}'],
            ['name' => 'Last / Current company', 'value' => '{{ last_company }}'],
            ['name' => 'Key Skills', 'value' => '{{ skills }}'],
            ['name' => 'Highest Qualification', 'value' => '{{ education }}'],
            ['name' => 'Offer in Hand', 'value' => '{{ offer_in_hand }}'],
            ['name' => 'Last Working Date', 'value' => '{{ last_working_date }}'],
            ['name' => 'Source', 'value' => '{{ source }}'],
            ['name' => 'Recruiter Name', 'value' => '{{ recruiter_name }}'],
            ['name' => 'Current Stage / Round', 'value' => '{{ current_stage }}'],
            ['name' => 'Gender', 'value' => '{{ gender }}'],
            ['name' => 'Age (in yrs)', 'value' => '{{ age }}'],
            ['name' => 'LinkedIn Profile', 'value' => '{{ linkedin_url }}'],
        ];
    }

    /**
     * @return array<int, array{name: string, value: string}>
     */
    private function getJobTableColumns(JobRequirement $job): array
    {
        $custom = is_array($job->custom_fields_data) ? $job->custom_fields_data : [];
        $saved = $custom['table_columns'] ?? null;

        if (is_array($saved) && count($saved) > 0) {
            return array_values(array_filter(array_map(fn ($col) => [
                'name' => trim((string) ($col['name'] ?? '')),
                'value' => trim((string) ($col['value'] ?? '')),
            ], $saved), fn ($c) => $c['name'] !== ''));
        }

        return self::defaultTableColumns();
    }

    public static function resolveTableColumnValue(string $template, CandidateApplication $app, int $serialNo): string
    {
        $cand = $app->candidate;
        $custom = is_array($cand?->custom_fields_data) ? $cand->custom_fields_data : [];
        $curLacs = $cand?->current_ctc ? number_format(((float) $cand->current_ctc) / 100000, 2) : '—';
        $expLacs = $cand?->expected_ctc ? number_format(((float) $cand->expected_ctc) / 100000, 2) : '—';
        $hike = $custom['hike_percent'] ?? (($cand?->current_ctc > 0 && $cand?->expected_ctc > 0)
            ? round(((((float) $cand->expected_ctc) - ((float) $cand->current_ctc)) / ((float) $cand->current_ctc)) * 100).'%'
            : '—');

        $map = [
            's_no' => (string) $serialNo,
            'designation' => (string) ($app->jobRequirement?->title ?: $cand?->current_designation ?: '—'),
            'candidate_designation' => (string) ($cand?->current_designation ?: '—'),
            'candidate_name' => (string) ($cand?->full_name ?: '—'),
            'candidate_phone' => (string) ($cand?->mobile_number ?: '—'),
            'candidate_alternate_phone' => (string) ($cand?->alternate_number ?: '—'),
            'candidate_email' => (string) ($cand?->email ?: '—'),
            'total_experience' => $cand?->total_experience !== null ? rtrim(rtrim((string) $cand->total_experience, '0'), '.').'y' : '—',
            'relevant_experience' => $cand?->relevant_experience !== null ? rtrim(rtrim((string) $cand->relevant_experience, '0'), '.').'y' : '—',
            'present_ctc' => $curLacs,
            'expected_ctc' => $expLacs,
            'hike_percent' => (string) $hike,
            'notice_period' => $cand?->notice_period_days !== null ? (string) $cand->notice_period_days : '—',
            'candidate_city' => (string) ($cand?->current_location ?: '—'),
            'preferred_location' => (string) ($cand?->preferred_location ?: '—'),
            'last_company' => (string) ($cand?->current_employer ?: '—'),
            'skills' => $cand?->skills?->pluck('skill_name')->implode(', ') ?: '—',
            'education' => (string) ($cand?->qualifications ?: '—'),
            'offer_in_hand' => (string) ($custom['offer_in_hand'] ?? '—'),
            'last_working_date' => $cand?->last_working_date?->format('d M Y') ?? '—',
            'source' => (string) ($cand?->source ?: 'By Recruiter'),
            'recruiter_name' => (string) ($app->recruiter?->name ?: $cand?->assignedRecruiter?->name ?: 'Unassigned'),
            'current_stage' => $app->stageLabel(),
            'gender' => (string) ($custom['gender'] ?? '—'),
            'age' => (string) ($custom['age'] ?? '—'),
            'linkedin_url' => (string) ($custom['linkedin_url'] ?? '—'),
        ];

        return (string) preg_replace_callback('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', function ($m) use ($map) {
            return $map[$m[1]] ?? '—';
        }, $template);
    }

    private function filteredJobApplications(Request $request, JobRequirement $job, bool $excludeRejectedAlways = false)
    {
        $query = RecruitmentAccess::scope($job->applications())
            ->with(['candidate.primaryResume', 'candidate.skills', 'candidate.assignedRecruiter', 'recruiter', 'jobRequirement'])
            ->orderByDesc('id');

        if ($excludeRejectedAlways) {
            $query->whereNotIn('pipeline_stage', self::REJECTED_STAGES);
        }

        $statusFilter = (string) $request->query('status_filter', 'active');
        if ($statusFilter === 'active') {
            $inactiveStages = array_values(array_unique(array_merge(
                array_keys(CandidateApplication::ALTERNATIVE_STATES),
                self::REJECTED_STAGES,
                ['offer_declined', 'candidate_dropped']
            )));
            $query->whereNotIn('pipeline_stage', $inactiveStages);
        }

        if ($stage = $request->query('stage')) {
            $query->where('pipeline_stage', $stage);
        }
        if ($from = $request->query('from_date')) {
            $query->whereDate('created_at', '>=', $from);
        }
        if ($to = $request->query('to_date')) {
            $query->whereDate('created_at', '<=', $to);
        }
        if ($recId = $request->query('recruiter_id')) {
            $query->where('recruiter_id', (int) $recId);
        }
        if ($loc = trim((string) $request->query('location', ''))) {
            $query->whereHas('candidate', fn ($q) => $q->where('current_location', 'like', "%{$loc}%"));
        }

        return $query->get();
    }

    public function candidatesTable(Request $request, JobRequirement $job)
    {
        $job->load(['client', 'assignments.recruiter', 'interviewRoundDefinitions']);
        $columns = $this->getJobTableColumns($job);
        $applications = $this->filteredJobApplications($request, $job);
        $recruiters = $job->assignments->map->recruiter->filter()->unique('id')->values();
        $locations = RecruitmentAccess::scope($job->applications())->with('candidate:id,current_location')->get()
            ->pluck('candidate.current_location')->filter()->unique()->sort()->values();

        return view('jobs.table', compact('job', 'columns', 'applications', 'recruiters', 'locations'));
    }

    public function exportCandidatesTable(Request $request, JobRequirement $job)
    {
        $columns = $this->getJobTableColumns($job);
        $applications = $this->filteredJobApplications($request, $job);

        $headers = array_map(fn ($c) => $c['name'], $columns);
        $filename = 'Candidates-'.Str::slug($job->job_code.'-'.$job->title).'.csv';

        return response()->streamDownload(function () use ($headers, $columns, $applications) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($out, $headers);
            foreach ($applications as $idx => $app) {
                $row = [];
                foreach ($columns as $col) {
                    $val = self::resolveTableColumnValue($col['value'], $app, $idx + 1);
                    if (preg_match('/^[=+\-@]/', $val)) {
                        $val = "'".$val;
                    }
                    $row[] = $val;
                }
                fputcsv($out, $row);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function customizeTable(JobRequirement $job)
    {
        $job->load([
            'client',
            'applications' => fn ($q) => RecruitmentAccess::scope($q)->with(['candidate.skills', 'recruiter']),
        ]);
        $columns = $this->getJobTableColumns($job);
        $examples = self::exampleTableColumns();
        $otherJobs = RecruitmentAccess::query(JobRequirement::class)
            ->with('client:id,company_name')
            ->where('id', '!=', $job->id)
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'job_code', 'title', 'client_id']);
        $sampleApp = $job->applications->first();
        $sampleValues = [];
        if ($sampleApp) {
            foreach ($examples as $ex) {
                $key = trim(str_replace(['{{', '}}'], '', $ex['value']));
                $sampleValues[$key] = self::resolveTableColumnValue($ex['value'], $sampleApp, 1);
            }
        }

        return view('jobs.table-customize', compact('job', 'columns', 'examples', 'otherJobs', 'sampleValues'));
    }

    public function saveTableCustomization(Request $request, JobRequirement $job)
    {
        if ($copyJobId = $request->integer('copy_from_job_id')) {
            $sourceJob = JobRequirement::findOrFail($copyJobId);
            $copiedCols = $this->getJobTableColumns($sourceJob);
            $custom = is_array($job->custom_fields_data) ? $job->custom_fields_data : [];
            $custom['table_columns'] = $copiedCols;
            $job->update(['custom_fields_data' => $custom]);

            return redirect()->route('jobs.table.customize', $job)
                ->with('success', "Copied table layout from {$sourceJob->title} ({$sourceJob->job_code}).");
        }

        $data = $request->validate([
            'columns' => ['required', 'array', 'min:1'],
            'columns.*.name' => ['required', 'string', 'max:100'],
            'columns.*.value' => ['required', 'string', 'max:150'],
        ]);

        $cleanCols = array_values(array_map(fn ($col) => [
            'name' => trim($col['name']),
            'value' => trim($col['value']),
        ], $data['columns']));

        $custom = is_array($job->custom_fields_data) ? $job->custom_fields_data : [];
        $custom['table_columns'] = $cleanCols;
        $job->update(['custom_fields_data' => $custom]);

        AuditService::log('job.table_customized', $job, $job->id, null, ['columns_count' => count($cleanCols)]);

        return redirect()->route('jobs.table', $job)->with('success', 'Custom table columns saved successfully.');
    }

    public function shareCandidates(Request $request, JobRequirement $job)
    {
        $job->load(['client', 'assignments.recruiter', 'interviewRoundDefinitions']);
        $columns = $this->getJobTableColumns($job);
        $applications = $this->filteredJobApplications($request, $job, true);
        $applications->load('clientSubmission');

        $unsharedApplications = $applications
            ->filter(fn (CandidateApplication $app): bool => $app->clientSubmission === null)
            ->values();
        $sharedApplications = $applications
            ->filter(fn (CandidateApplication $app): bool => $app->clientSubmission !== null)
            ->sortByDesc(fn (CandidateApplication $app): int => $app->clientSubmission?->submitted_at?->timestamp ?? 0)
            ->values();
        $applications = $unsharedApplications->concat($sharedApplications)->values();

        $recruiters = $job->assignments->map->recruiter->filter()->unique('id')->values();
        $locations = RecruitmentAccess::scope($job->applications())->with('candidate:id,current_location')->get()
            ->pluck('candidate.current_location')->filter()->unique()->sort()->values();

        $sender = RecruitmentAccess::effectiveUser() ?? Auth::user();
        $savedTemplate = is_array($job->custom_fields_data['share_email_template'] ?? null)
            ? $job->custom_fields_data['share_email_template']
            : [];
        $hasSavedTemplate = ! empty($savedTemplate);
        $defaultTo = (string) ($savedTemplate['to_emails'] ?? '');
        $defaultCc = (string) ($savedTemplate['cc_emails'] ?? '');
        $defaultBcc = (string) ($savedTemplate['bcc_emails'] ?? '');
        $defaultSubject = (string) ($savedTemplate['subject'] ?? "Profiles || {$job->title} @ {$job->client?->company_name} || orbitouch outsourcing private limited");
        $defaultBody = (string) ($savedTemplate['body'] ?? "Dear Sir/Ma'am,\n\nHope you are doing well!\n\nPlease find the profiles below, and help us with the feedback.\n\n{{candidates_table}}\n\nWarm Regards,\n{{recruiter_name}}\n{{recruiter_designation}}\n{{recruiter_email}} | {{recruiter_phone}}\nOrbitouch Outsourcing Private Limited");
        $latestShareEmailLog = EmailLog::query()
            ->where('related_type', JobRequirement::class)
            ->where('related_id', $job->id)
            ->latest('id')
            ->first();

        return view('jobs.share', compact(
            'job',
            'columns',
            'applications',
            'unsharedApplications',
            'sharedApplications',
            'recruiters',
            'locations',
            'sender',
            'hasSavedTemplate',
            'defaultTo',
            'defaultCc',
            'defaultBcc',
            'defaultSubject',
            'defaultBody',
            'latestShareEmailLog'
        ));
    }

    public function sendShareCandidatesEmail(Request $request, JobRequirement $job)
    {
        $maxKb = $this->storageService->getMaxFileUploadKb();
        $data = $request->validate([
            'application_ids' => ['required', 'array', 'min:1'],
            'application_ids.*' => ['integer', 'exists:candidate_applications,id'],
            'from_email' => ['nullable', 'email', 'max:180'],
            'to_emails' => ['required', 'string', 'max:500'],
            'cc_emails' => ['nullable', 'string', 'max:500'],
            'bcc_emails' => ['nullable', 'string', 'max:500'],
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:10000'],
            'attach_resumes' => ['nullable', 'boolean'],
            'extra_attachment' => ['nullable', 'file', "max:{$maxKb}"],
        ], [
            'application_ids.required' => 'Please select at least one candidate to share with the client.',
            'to_emails.required' => 'Please enter at least one client recipient email address (To).',
        ]);

        $parseEmails = fn (?string $raw): array => collect(preg_split('/[\s,;]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY))
            ->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values()
            ->all();

        $toList = $parseEmails($data['to_emails']);
        if (empty($toList)) {
            return back()->withInput()->withErrors(['to_emails' => 'Please enter a valid recipient email address in To.']);
        }
        $ccList = $parseEmails($data['cc_emails'] ?? '');
        $bccList = $parseEmails($data['bcc_emails'] ?? '');

        // Persist the recruiter's edited email template on this job so they don't have to re-edit every time
        $customFields = is_array($job->custom_fields_data) ? $job->custom_fields_data : [];
        $customFields['share_email_template'] = [
            'to_emails' => trim((string) $data['to_emails']),
            'cc_emails' => trim((string) ($data['cc_emails'] ?? '')),
            'bcc_emails' => trim((string) ($data['bcc_emails'] ?? '')),
            'subject' => (string) $data['subject'],
            'body' => (string) $data['body'],
            'updated_by' => Auth::id(),
            'updated_at' => now()->toIso8601String(),
        ];
        $job->update(['custom_fields_data' => $customFields]);

        $sender = RecruitmentAccess::effectiveUser() ?? Auth::user();
        $columns = $this->getJobTableColumns($job);
        $selectedApps = RecruitmentAccess::scope($job->applications())
            ->with(['candidate.primaryResume.storageRecord', 'candidate.skills', 'recruiter', 'jobRequirement'])
            ->whereIn('id', $data['application_ids'])
            ->whereNotIn('pipeline_stage', self::REJECTED_STAGES)
            ->get();

        if ($selectedApps->isEmpty()) {
            return back()->withInput()->withErrors([
                'application_ids' => 'Rejected candidates cannot be shared with the client. Please select at least one non-rejected candidate.',
            ]);
        }

        $resolvedBody = str_replace(
            ['{{recruiter_name}}', '{{recruiter_email}}', '{{recruiter_phone}}', '{{recruiter_designation}}', '{{logo}}'],
            [$sender->name, $sender->email, $sender->phone ?? '', $sender->designation ?: ($sender->role?->name ?? 'Recruiter'), 'OrbiTouch HR'],
            $data['body']
        );

        // Build clean HTML table of selected candidates using job's customized columns
        $thHtml = implode('', array_map(fn ($c) => '<th style="border:1px solid #cbd5e1;padding:8px 10px;background:#f1f5f9;text-align:left;font-size:12px;">'.e($c['name']).'</th>', $columns));
        $rowsHtml = '';
        foreach ($selectedApps as $idx => $app) {
            $tds = implode('', array_map(fn ($c) => '<td style="border:1px solid #cbd5e1;padding:7px 10px;font-size:12px;">'.e(self::resolveTableColumnValue($c['value'], $app, $idx + 1)).'</td>', $columns));
            $rowsHtml .= "<tr>{$tds}</tr>";
        }

        $tableHtml = '<table style="border-collapse:collapse;width:100%;margin:14px 0;"><thead><tr>'.$thHtml.'</tr></thead><tbody>'.$rowsHtml.'</tbody></table>';

        $escapedBody = nl2br(e($resolvedBody));
        if (str_contains($escapedBody, '{{candidates_table}}')) {
            $bodyWithTable = str_replace('{{candidates_table}}', $tableHtml, $escapedBody);
        } elseif (preg_match('/(<br\s*\/?>\s*)*((?:warm|best|kind|thanks\s*(?:&amp;|&)\s*)?regards\b|sincerely\b|thank\s+you\b)/i', $escapedBody, $m, PREG_OFFSET_CAPTURE)) {
            $pos = $m[0][1];
            $bodyWithTable = substr($escapedBody, 0, $pos).'<br>'.$tableHtml.'<br>'.substr($escapedBody, $pos);
        } elseif (preg_match('/^(dear\b[^\n<]*(?:<br\s*\/?>\s*){1,2})/i', $escapedBody, $dm)) {
            $pos = strlen($dm[0]);
            $bodyWithTable = substr($escapedBody, 0, $pos).$tableHtml.'<br>'.substr($escapedBody, $pos);
        } else {
            $bodyWithTable = $escapedBody.'<br>'.$tableHtml;
        }

        $htmlEmail = '<div style="font-family:Arial,sans-serif;font-size:13px;color:#0f172a;line-height:1.6;">'
            .'<div>'.$bodyWithTable.'</div>'
            .'</div>';

        // Prepare attachment descriptors without reading every PDF into memory up-front.
        // Cap total raw attachments at 18 MB so MIME base64 stays safely under Gmail's 25 MB limit.
        $maxAttachmentBytes = 18 * 1024 * 1024;
        $totalAttachmentBytes = 0;
        $skippedAttachmentCount = 0;
        $attachments = [];
        $tempFilesToCleanup = [];

        if ($request->boolean('attach_resumes', true)) {
            foreach ($selectedApps as $app) {
                $sr = $app->candidate?->primaryResume?->storageRecord;
                if (! $sr || ! Storage::disk($sr->disk)->exists($sr->file_path)) {
                    continue;
                }

                $sizeBytes = (int) ($sr->size_bytes ?: 0);
                if ($sizeBytes <= 0) {
                    try {
                        $sizeBytes = (int) Storage::disk($sr->disk)->size($sr->file_path);
                    } catch (\Throwable) {
                        $sizeBytes = 0;
                    }
                }

                if ($totalAttachmentBytes + $sizeBytes > $maxAttachmentBytes && count($attachments) > 0) {
                    $skippedAttachmentCount++;

                    continue;
                }

                $totalAttachmentBytes += $sizeBytes;
                $isLocalDisk = config("filesystems.disks.{$sr->disk}.driver") === 'local';
                $attachments[] = [
                    'disk' => $sr->disk,
                    'file_path' => $sr->file_path,
                    'local_path' => $isLocalDisk ? Storage::disk($sr->disk)->path($sr->file_path) : null,
                    'name' => $app->candidate?->primaryResume?->original_filename ?: $sr->original_name,
                    'mime' => $sr->mime_type ?: 'application/octet-stream',
                ];
            }
        }

        if ($request->hasFile('extra_attachment') && $request->file('extra_attachment')->isValid()) {
            $extra = $request->file('extra_attachment');
            $extraSize = (int) ($extra->getSize() ?: 0);
            if ($totalAttachmentBytes + $extraSize <= $maxAttachmentBytes || count($attachments) === 0) {
                $tmpDir = storage_path('app/private/tmp_share_mail');
                if (! is_dir($tmpDir)) {
                    @mkdir($tmpDir, 0775, true);
                }
                $tmpCopy = $tmpDir.'/share_'.$job->id.'_'.Str::uuid()->toString().'.bin';
                if (@copy($extra->getRealPath(), $tmpCopy)) {
                    $tempFilesToCleanup[] = $tmpCopy;
                    $attachments[] = [
                        'disk' => null,
                        'file_path' => null,
                        'local_path' => $tmpCopy,
                        'name' => $extra->getClientOriginalName(),
                        'mime' => $extra->getMimeType() ?: 'application/octet-stream',
                    ];
                    $totalAttachmentBytes += $extraSize;
                }
            } else {
                $skippedAttachmentCount++;
            }
        }

        // Always send from fixed official address orbitouch.neetu@gmail.com
        $fixedFromEmail = 'orbitouch.neetu@gmail.com';
        $fromName = (string) (SystemSetting::getValue('smtp_from_name', 'OrbiTouch HR') ?: 'OrbiTouch HR');

        // Resolve SMTP credentials (prefer encrypted UI Settings if saved, else server .env)
        $smtpHost = trim((string) (SystemSetting::getValue('smtp_host') ?: config('mail.mailers.smtp.host') ?: 'smtp.gmail.com'));
        $smtpPort = (int) (SystemSetting::getValue('smtp_port') ?: config('mail.mailers.smtp.port') ?: 465);
        $smtpScheme = trim((string) (SystemSetting::getValue('smtp_scheme') ?: config('mail.mailers.smtp.scheme') ?: 'smtps'));
        $smtpUser = trim((string) (SystemSetting::getValue('smtp_username') ?: config('mail.mailers.smtp.username') ?: $fixedFromEmail));
        $smtpPass = '';

        $smtpEnc = SystemSetting::getValue('smtp_password_enc');
        if (! empty($smtpEnc)) {
            try {
                $smtpPass = (string) preg_replace('/\s+/', '', Crypt::decryptString((string) $smtpEnc));
            } catch (\Throwable) {
                $smtpPass = '';
            }
        }
        if ($smtpPass === '') {
            $smtpPass = (string) preg_replace('/\s+/', '', (string) (config('mail.mailers.smtp.password') ?? ''));
        }

        // orbitouch-hr.com & gmail.com are hosted on Google Workspace -> never dial smtp.hostinger.com
        if (
            (str_ends_with(strtolower($smtpUser), '@orbitouch-hr.com') || str_ends_with(strtolower($smtpUser), '@gmail.com'))
            && in_array(strtolower($smtpHost), ['', '127.0.0.1', 'localhost', 'smtp.hostinger.com'], true)
        ) {
            $smtpHost = 'smtp.gmail.com';
            $smtpPort = 465;
            $smtpScheme = 'smtps';
        }

        // Prevent SSL/STARTTLS mismatch hangs (port 465 = smtps, port 587 = smtp)
        if ($smtpPort === 465) {
            $smtpScheme = 'smtps';
        } elseif ($smtpPort === 587) {
            $smtpScheme = 'smtp';
        }

        $useLiveSmtp = $smtpPass !== '' && $smtpHost !== '' && $smtpUser !== '';

        // Record ClientSubmission entries immediately so candidates appear as Shared right away without blocking on SMTP
        foreach ($selectedApps as $app) {
            ClientSubmission::firstOrCreate(
                [
                    'candidate_application_id' => $app->id,
                    'job_requirement_id' => $job->id,
                ],
                [
                    'candidate_id' => $app->candidate_id,
                    'client_id' => $job->client_id,
                    'recruiter_id' => $sender->id,
                    'resume_version_id' => $app->candidate?->primaryResume?->id,
                    'snapshot_candidate_name' => $app->candidate?->full_name ?? 'Candidate',
                    'screening_summary' => 'Shared via Client Email ('.$data['subject'].')',
                    'submitted_at' => now(),
                ]
            );
        }

        $emailLog = null;
        try {
            $emailLog = EmailLog::create([
                'template_slug' => 'share_candidates_with_client',
                'recipient_email' => Str::limit(implode(', ', $toList), 180, ''),
                'recipient_name' => Str::limit((string) ($job->client?->company_name ?? ''), 150, ''),
                'subject' => Str::limit((string) $data['subject'], 255, ''),
                'body_preview' => Str::limit(strip_tags($resolvedBody), 500, ''),
                'delivery_status' => $useLiveSmtp ? 'queued' : 'simulated_local',
                'smtp_response' => $useLiveSmtp ? 'Queued for immediate post-response SMTP dispatch' : 'Recorded locally (SMTP password not configured)',
                'related_type' => JobRequirement::class,
                'related_id' => $job->id,
                'triggered_by' => $sender->id,
                'sent_at' => $useLiveSmtp ? null : now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to create share EmailLog entry', ['job_id' => $job->id, 'error' => $e->getMessage()]);
        }

        AuditService::log('job.candidates_shared_with_client', $job, $job->id, null, [
            'from' => $fixedFromEmail,
            'to' => $toList,
            'candidates_count' => $selectedApps->count(),
            'attachments_count' => count($attachments),
            'skipped_attachments_count' => $skippedAttachmentCount,
            'smtp_live' => $useLiveSmtp,
        ]);

        $dispatchEmail = function () use (
            $useLiveSmtp,
            $smtpHost,
            $smtpPort,
            $smtpScheme,
            $smtpUser,
            $smtpPass,
            $fixedFromEmail,
            $fromName,
            $htmlEmail,
            $toList,
            $ccList,
            $bccList,
            $data,
            $sender,
            $attachments,
            $tempFilesToCleanup,
            $emailLog,
            $job
        ): void {
            if (function_exists('ignore_user_abort')) {
                @ignore_user_abort(true);
            }
            @set_time_limit(180);

            try {
                if ($useLiveSmtp) {
                    config([
                        'mail.default' => 'smtp',
                        'mail.mailers.smtp.host' => $smtpHost,
                        'mail.mailers.smtp.port' => $smtpPort,
                        'mail.mailers.smtp.scheme' => $smtpScheme,
                        'mail.mailers.smtp.username' => $smtpUser,
                        'mail.mailers.smtp.password' => $smtpPass,
                        'mail.mailers.smtp.timeout' => 20,
                        'mail.from.address' => $fixedFromEmail,
                        'mail.from.name' => $fromName,
                    ]);
                    Mail::purge('smtp');
                }

                $mailer = $useLiveSmtp ? Mail::mailer('smtp') : Mail::mailer();
                $mailer->html($htmlEmail, function ($message) use ($toList, $ccList, $bccList, $data, $sender, $attachments, $fixedFromEmail, $fromName) {
                    $message->from($fixedFromEmail, $fromName);
                    $message->to($toList);
                    if (! empty($ccList)) {
                        $message->cc($ccList);
                    }
                    if (! empty($bccList)) {
                        $message->bcc($bccList);
                    }
                    $message->subject($data['subject']);
                    $message->replyTo($sender->email ?: $fixedFromEmail, $sender->name);
                    foreach ($attachments as $att) {
                        if (! empty($att['local_path']) && is_file($att['local_path'])) {
                            $message->attach($att['local_path'], ['as' => $att['name'], 'mime' => $att['mime']]);
                        } elseif (! empty($att['disk']) && ! empty($att['file_path'])) {
                            $bytes = Storage::disk($att['disk'])->get($att['file_path']);
                            if ($bytes !== null) {
                                $message->attachData($bytes, $att['name'], ['mime' => $att['mime']]);
                            }
                        }
                    }
                });

                if ($emailLog) {
                    $emailLog->update([
                        'delivery_status' => $useLiveSmtp ? 'smtp_accepted' : 'simulated_local',
                        'smtp_response' => $useLiveSmtp
                            ? "Accepted by {$smtpHost}:{$smtpPort} at ".now()->toIso8601String()
                            : 'Dispatched via local mailer',
                        'sent_at' => now(),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('Share candidates email dispatch failed', [
                    'job_id' => $job->id,
                    'host' => $smtpHost,
                    'port' => $smtpPort,
                    'error' => $e->getMessage(),
                ]);

                if ($emailLog) {
                    try {
                        $emailLog->update([
                            'delivery_status' => 'failed',
                            'smtp_response' => Str::limit("SMTP delivery failed ({$smtpHost}:{$smtpPort}): ".$e->getMessage(), 1000, ''),
                        ]);
                    } catch (\Throwable) {
                        // Never throw inside terminating callback
                    }
                }
            } finally {
                foreach ($tempFilesToCleanup as $tmpPath) {
                    @unlink($tmpPath);
                }
            }
        };

        // Run SMTP delivery right after HTTP response flushes (litespeed_finish_request / fastcgi_finish_request)
        // so large resume attachments or slow Gmail SMTP NEVER trigger a 504 Gateway Timeout on Hostinger!
        app()->terminating($dispatchEmail);

        if (! $useLiveSmtp) {
            return redirect()->route('jobs.share', $job)
                ->with('success', "Recorded share of {$selectedApps->count()} candidate(s) to ".implode(', ', $toList).' — Note: Enter your orbitouch.neetu@gmail.com 16-letter Google App Password once in Settings → Email Configuration to deliver live emails to client inboxes.');
        }

        $skippedNote = $skippedAttachmentCount > 0
            ? " ({$skippedAttachmentCount} oversized resume attachment(s) skipped to stay within Gmail's 25 MB limit)"
            : '';

        return redirect()->route('jobs.share', $job)
            ->with('success', "Shared {$selectedApps->count()} candidate(s) from {$fixedFromEmail} to ".implode(', ', $toList).' with '.count($attachments)." attachment(s){$skippedNote}. Email delivery is completing cleanly in the background.");
    }
}
