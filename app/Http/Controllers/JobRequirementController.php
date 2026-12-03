<?php

namespace App\Http\Controllers;

use App\Models\AtsNotification;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\InterviewRoundDefinition;
use App\Models\JobAssignment;
use App\Models\JobRequirement;
use App\Models\JobScreeningQuestion;
use App\Models\Team;
use App\Models\User;
use App\Services\AuditService;
use App\Services\EmailService;
use App\Services\RecruitmentAccess;
use App\Services\StorageManagementService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class JobRequirementController extends Controller
{
    public const ARCHIVED_STATUSES = ['successfully_closed', 'cancelled', 'on_hold'];

    public function __construct(
        private readonly StorageManagementService $storageService,
        private readonly EmailService $emailService
    ) {}

    public function index(Request $request)
    {
        $user = Auth::user();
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
            ])
            ->withCount([
                'applications',
                'submissions',
                'interviews',
                'offers',
                'joinings',
                'assignments as active_assignments_count' => fn ($q) => $q->where('status', 'active'),
                'applications as leads_count' => fn ($q) => $q->whereIn('pipeline_stage', ['sourced', 'called']),
                'applications as inprocess_count' => fn ($q) => $q->whereIn('pipeline_stage', [
                    'screened', 'submitted', 'client_shortlisted', 'interview_scheduled', 'interview_in_progress', 'selected',
                ]),
                'applications as offered_count' => fn ($q) => $q->whereIn('pipeline_stage', ['offer_released', 'offer_accepted']),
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

        return view('jobs.index', compact(
            'jobs',
            'clients',
            'teams',
            'recruiters',
            'accountManagers',
            'activeTotalCount',
            'archivedTotalCount',
            'showArchived'
        ));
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

    public function edit(JobRequirement $job)
    {
        $job->load(['client', 'screeningQuestions', 'interviewRoundDefinitions', 'activeAssignments']);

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
            'jd_file' => ['nullable', 'file', 'max:10240'],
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
        ]);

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
                $rec = $this->storageService->storePrivateFile(
                    $request->file('jd_file'),
                    'jd',
                    JobRequirement::class
                );
                $jdStorageId = $rec->id;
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
            'applications.candidate.primaryResume',
            'applications.candidate.skills',
            'applications.candidate.assignedRecruiter',
            'applications.recruiter',
            'submissions',
            'interviews',
            'offers',
            'joinings',
        ]);

        $recruiters = RecruitmentAccess::query(User::class)->whereHas('role', fn ($q) => $q->whereIn('slug', ['recruiter', 'team_leader']))
            ->where('is_active', true)
            ->withCount('jobAssignments')
            ->get();

        return view('jobs.show', compact('job', 'recruiters'));
    }

    public function update(Request $request, JobRequirement $job)
    {
        $data = $request->validate([
            'client_id' => ['nullable', 'exists:clients,id'],
            'title' => ['required', 'string', 'max:200'],
            'openings_count' => ['required', 'integer', 'min:1', 'max:500'],
            'department' => ['nullable', 'string', 'max:120'],
            'industry' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string'],
            'required_education' => ['nullable', 'string', 'max:255'],
            'required_skills_csv' => ['nullable', 'string'],
            'preferred_skills_csv' => ['nullable', 'string'],
            'min_experience' => ['required', 'numeric', 'min:0'],
            'max_experience' => ['nullable', 'numeric', 'min:0', 'gte:min_experience'],
            'min_salary' => ['nullable', 'numeric', 'min:0'],
            'max_salary' => ['nullable', 'numeric', 'min:0', 'gte:min_salary'],
            'min_ctc_lakhs' => ['nullable', 'numeric', 'min:0'],
            'max_ctc_lakhs' => ['nullable', 'numeric', 'min:0', 'gte:min_ctc_lakhs'],
            'location' => ['required', 'string', 'max:180'],
            'country' => ['nullable', 'string', 'max:100'],
            'work_mode' => ['required', 'in:onsite,hybrid,remote'],
            'employment_type' => ['nullable', 'in:full_time,contract,part_time,consultant'],
            'notice_period_preference' => ['nullable', 'string', 'max:60'],
            'gender_preference' => ['nullable', 'string', 'max:40'],
            'priority' => ['required', 'in:critical,high,medium,low'],
            'expected_closure_date' => ['nullable', 'date'],
            'status' => ['required', 'string'],
            'client_instructions' => ['nullable', 'string'],
            'internal_instructions' => ['nullable', 'string'],
            'jd_file' => ['nullable', 'file', 'max:10240'],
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
        ]);

        return DB::transaction(function () use ($request, $job, $data) {
            if ($request->hasFile('jd_file')) {
                $rec = $this->storageService->storePrivateFile(
                    $request->file('jd_file'),
                    'jd',
                    JobRequirement::class,
                    $job->id
                );
                $job->jd_storage_id = $rec->id;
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
                'openings_count' => (int) $data['openings_count'],
                'department' => $data['department'] ?? $job->department,
                'industry' => $data['industry'] ?? $job->industry,
                'description' => $data['description'] ?? $job->description,
                'required_education' => $data['required_education'] ?? $job->required_education,
                'min_experience' => $data['min_experience'],
                'max_experience' => $data['max_experience'] ?? null,
                'min_salary' => $minSalary,
                'max_salary' => $maxSalary,
                'location' => $data['location'],
                'country' => $data['country'] ?? $job->country,
                'work_mode' => $data['work_mode'],
                'employment_type' => $data['employment_type'] ?? $job->employment_type,
                'notice_period_preference' => $data['notice_period_preference'] ?? $job->notice_period_preference,
                'priority' => $data['priority'],
                'expected_closure_date' => $data['expected_closure_date'] ?? null,
                'status' => $data['status'],
                'client_instructions' => $data['client_instructions'] ?? $job->client_instructions,
                'internal_instructions' => $data['internal_instructions'] ?? $job->internal_instructions,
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
}
