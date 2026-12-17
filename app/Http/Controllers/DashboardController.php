<?php

namespace App\Http\Controllers;

use App\Models\CallLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Client;
use App\Models\ClientSubmission;
use App\Models\InterviewRecord;
use App\Models\JobAssignment;
use App\Models\JobRequirement;
use App\Models\JoiningRecord;
use App\Models\Offer;
use App\Models\Placement;
use App\Models\ReplacementRecord;
use App\Models\ScreeningRecord;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use App\Services\DashboardAnalyticsService;
use App\Services\RecruitmentAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function __construct(private readonly DashboardAnalyticsService $analyticsService) {}

    public function index(Request $request)
    {
        $user = Auth::user();
        if ($user->isClient()) {
            return redirect()->route('portal.dashboard');
        }

        $filters = $request->validate([
            'period' => ['nullable', 'in:all,today,yesterday,this_week,this_month,custom'],
            'from_date' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'recruiter_id' => ['nullable', 'integer'], 'team_id' => ['nullable', 'integer'],
            'client_id' => ['nullable', 'integer'], 'job_id' => ['nullable', 'integer'],
            'call_recruiter_id' => ['nullable', 'integer'],
            'call_client_id' => ['nullable', 'integer'],
            'call_date' => ['nullable', 'date_format:Y-m-d'],
            'call_type' => ['nullable', 'string', 'max:40'],
            'job_sort' => ['nullable', 'in:recent,leads,inprocess'],
        ]);
        $effective = RecruitmentAccess::effectiveUser() ?? $user;
        if ($effective->isRecruiter() || ($effective->id !== $user->id && empty($filters['recruiter_id']))) {
            $filters['recruiter_id'] = $effective->id;
        }
        $effectivePeriod = $filters['period'] ?? 'this_month';
        $clients = RecruitmentAccess::query(Client::class)->orderBy('company_name')->get(['id', 'company_name', 'client_code']);
        $recruiters = RecruitmentAccess::query(User::class)->whereHas('role', fn ($q) => $q->whereIn('slug', ['recruiter', 'team_leader']))->orderBy('name')->get(['id', 'name']);

        [$periodStart, $periodEnd] = $this->analyticsService->resolveDateRange(
            $effectivePeriod,
            $filters['from_date'] ?? null,
            $filters['to_date'] ?? null
        );
        $scopedRecruiterId = ! empty($filters['recruiter_id']) ? (int) $filters['recruiter_id'] : null;
        $viewingAsUser = $scopedRecruiterId ? RecruitmentAccess::query(User::class)->find($scopedRecruiterId) : null;
        $activityRecruiterId = $effective->isRecruiter() ? null : $scopedRecruiterId;

        // # CVs Sent Timeline (grouped by IST date — includes both explicit ClientSubmissions and Kanban Screening/Submitted+ moves, deduplicated per application)
        $timelineQuery = RecruitmentAccess::query(ClientSubmission::class)
            ->when($activityRecruiterId, fn ($q) => $q->where('recruiter_id', $activityRecruiterId))
            ->when($periodStart && $periodEnd, fn ($q) => $q->whereBetween('submitted_at', [$periodStart, $periodEnd]));

        $submissionEntries = (clone $timelineQuery)
            ->whereNotNull('submitted_at')
            ->get(['candidate_application_id', 'submitted_at']);

        $sentByAppId = [];
        foreach ($submissionEntries as $sub) {
            $sentByAppId[(int) $sub->candidate_application_id] = Carbon::parse($sub->submitted_at)
                ->timezone('Asia/Kolkata')
                ->toDateString();
        }

        $clientStageApps = RecruitmentAccess::query(CandidateApplication::class)
            ->when($scopedRecruiterId, fn ($q) => $q->where('recruiter_id', $scopedRecruiterId))
            ->whereIn('pipeline_stage', [
                'submitted', 'client_shortlisted', 'interview_scheduled', 'interview_in_progress',
                'selected', 'offer_released', 'offer_accepted', 'joining_pending', 'joined',
            ])
            ->when($periodStart && $periodEnd, function ($q) use ($periodStart, $periodEnd) {
                $q->where(function ($dq) use ($periodStart, $periodEnd) {
                    $dq->whereBetween('stage_updated_at', [$periodStart, $periodEnd])
                        ->orWhere(function ($fallback) use ($periodStart, $periodEnd) {
                            $fallback->whereNull('stage_updated_at')
                                ->whereBetween('created_at', [$periodStart, $periodEnd]);
                        });
                });
            })
            ->get(['id', 'stage_updated_at', 'created_at']);

        foreach ($clientStageApps as $app) {
            if (! isset($sentByAppId[(int) $app->id])) {
                $ts = $app->stage_updated_at ?? $app->created_at;
                if ($ts) {
                    $sentByAppId[(int) $app->id] = Carbon::parse($ts)
                        ->timezone('Asia/Kolkata')
                        ->toDateString();
                }
            }
        }

        $dateCounts = [];
        foreach ($sentByAppId as $dateKey) {
            $dateCounts[$dateKey] = ($dateCounts[$dateKey] ?? 0) + 1;
        }
        ksort($dateCounts);
        if (count($dateCounts) > 14) {
            $dateCounts = array_slice($dateCounts, -14, 14, true);
        }

        $cvsSentTimeline = collect($dateCounts)
            ->map(fn (int $count, string $dateKey) => [
                'date' => $dateKey,
                'label' => Carbon::parse($dateKey)->format('D, M j, Y'),
                'short_label' => Carbon::parse($dateKey)->format('d M'),
                'count' => $count,
            ])
            ->values();

        // 6 Home KPI Cards (IntelloHire layout — live, consistent across Kanban + Offers + Joinings)
        $leadStages = ['sourced', 'called', 'contacted', 'interested'];
        $inPipelineStages = [
            'screened', 'submitted', 'client_shortlisted', 'interview_scheduled', 'interview_in_progress', 'selected',
        ];
        $offeredStages = ['offer_released', 'offer_accepted', 'joining_pending'];
        $acceptedStages = [
            'client_shortlisted', 'interview_scheduled', 'interview_in_progress', 'selected',
            'offer_released', 'offer_accepted', 'joining_pending', 'joined',
        ];

        $scopedApps = RecruitmentAccess::query(CandidateApplication::class)
            ->when($scopedRecruiterId, fn ($q) => $q->where('recruiter_id', $scopedRecruiterId))
            ->when($periodStart && $periodEnd, function ($q) use ($periodStart, $periodEnd) {
                $q->where(function ($dq) use ($periodStart, $periodEnd) {
                    $dq->whereBetween('created_at', [$periodStart, $periodEnd])
                        ->orWhereBetween('stage_updated_at', [$periodStart, $periodEnd]);
                });
            });

        $openLeadsCount = (clone $scopedApps)->whereIn('pipeline_stage', $leadStages)->count();
        $inPipelineCount = (clone $scopedApps)->whereIn('pipeline_stage', $inPipelineStages)->count();
        $screenedOrBeyondCount = (clone $scopedApps)->whereNotIn('pipeline_stage', $leadStages)->count();
        $totalActiveApps = (clone $scopedApps)->count();
        $internalScreeningPct = $totalActiveApps > 0 ? round(($screenedOrBeyondCount / $totalActiveApps) * 100) : 0;

        $acceptedAppIds = (clone $timelineQuery)
            ->whereIn('client_decision', ['shortlisted', 'interview_requested'])
            ->pluck('candidate_application_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $kanbanAcceptedIds = (clone $scopedApps)
            ->whereIn('pipeline_stage', $acceptedStages)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $uniqueAcceptedIds = array_unique(array_merge($acceptedAppIds, $kanbanAcceptedIds));
        $scopedSubCount = count($sentByAppId);
        $clientAcceptancePct = $scopedSubCount > 0
            ? min(100.0, round((count($uniqueAcceptedIds) / $scopedSubCount) * 100, 1))
            : 0;

        $offerRecordAppIds = RecruitmentAccess::query(Offer::class)
            ->when($activityRecruiterId, fn ($q) => $q->where('recruiter_id', $activityRecruiterId))
            ->when($periodStart && $periodEnd, fn ($q) => $q->whereBetween('created_at', [$periodStart, $periodEnd]))
            ->pluck('candidate_application_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $offeredStageAppIds = (clone $scopedApps)
            ->whereIn('pipeline_stage', $offeredStages)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $uniqueOfferedAppIds = array_values(array_unique(array_merge($offerRecordAppIds, $offeredStageAppIds)));
        $scopedOffersCount = count($uniqueOfferedAppIds);

        $joiningRecordAppIds = RecruitmentAccess::query(JoiningRecord::class)
            ->whereIn('status', ['joined', 'placement_completed'])
            ->when($activityRecruiterId, fn ($q) => $q->where('recruiter_id', $activityRecruiterId))
            ->when($periodStart && $periodEnd, fn ($q) => $q->whereBetween('actual_joining_date', [$periodStart->toDateString(), $periodEnd->toDateString()]))
            ->pluck('candidate_application_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $joinedStageAppIds = (clone $scopedApps)
            ->where('pipeline_stage', 'joined')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $uniqueJoinedAppIds = array_values(array_unique(array_merge($joiningRecordAppIds, $joinedStageAppIds)));
        $scopedJoiningsCount = count($uniqueJoinedAppIds);

        $homeKpis = [
            'open_leads' => $openLeadsCount,
            'in_pipeline' => $inPipelineCount,
            'internal_screening_pct' => $internalScreeningPct,
            'client_acceptance_pct' => $clientAcceptancePct,
            'offered_candidates' => $scopedOffersCount,
            'joinings' => $scopedJoiningsCount,
        ];

        // Drilldown candidate lists for clickable KPI cards (strictly scoped via RecruitmentAccess)
        $formatKpiApp = fn (CandidateApplication $app): array => [
            'app_id' => $app->id,
            'candidate_name' => $app->candidate?->full_name ?? 'Candidate',
            'phone' => $app->candidate?->mobile_number ?? '',
            'job_title' => $app->jobRequirement?->title ?? 'Job',
            'job_code' => $app->jobRequirement?->job_code ?? '',
            'client_name' => $app->client?->company_name ?? '',
            'stage_label' => $app->stageLabel(),
            'recruiter_name' => $app->recruiter?->name ?? 'Unassigned',
            'updated_label' => ($app->stage_updated_at ?? $app->created_at)?->timezone('Asia/Kolkata')->format('d M, g:i A') ?? '',
            'job_url' => $app->job_requirement_id ? route('jobs.show', $app->job_requirement_id) : '#',
        ];

        $kpiWith = ['candidate:id,full_name,mobile_number', 'jobRequirement:id,title,job_code', 'client:id,company_name', 'recruiter:id,name'];
        $kpiCandidates = [
            'open_leads' => (clone $scopedApps)->with($kpiWith)->whereIn('pipeline_stage', $leadStages)->orderByDesc('stage_updated_at')->limit(50)->get()->map($formatKpiApp)->values()->all(),
            'in_pipeline' => (clone $scopedApps)->with($kpiWith)->whereIn('pipeline_stage', $inPipelineStages)->orderByDesc('stage_updated_at')->limit(50)->get()->map($formatKpiApp)->values()->all(),
            'internal_screening' => (clone $scopedApps)->with($kpiWith)->whereNotIn('pipeline_stage', $leadStages)->orderByDesc('stage_updated_at')->limit(50)->get()->map($formatKpiApp)->values()->all(),
            'offered' => $uniqueOfferedAppIds === [] ? [] : RecruitmentAccess::query(CandidateApplication::class)->with($kpiWith)->whereIn('id', $uniqueOfferedAppIds)->orderByDesc('stage_updated_at')->limit(50)->get()->map($formatKpiApp)->values()->all(),
            'joinings' => $uniqueJoinedAppIds === [] ? [] : RecruitmentAccess::query(CandidateApplication::class)->with($kpiWith)->whereIn('id', $uniqueJoinedAppIds)->orderByDesc('stage_updated_at')->limit(50)->get()->map($formatKpiApp)->values()->all(),
        ];

        // Scheduled Calls / Interviews Table (with inline filters)
        $callTypeFilter = $filters['call_type'] ?? null;
        $scheduledCalls = RecruitmentAccess::query(InterviewRecord::class)
            ->with(['candidate', 'jobRequirement', 'client', 'candidateApplication.recruiter'])
            ->when($scopedRecruiterId, fn ($q) => $q->whereHas('candidateApplication', fn ($aq) => $aq->where('recruiter_id', $scopedRecruiterId)))
            ->when(! empty($filters['call_recruiter_id']), fn ($q) => $q->whereHas('candidateApplication', fn ($aq) => $aq->where('recruiter_id', (int) $filters['call_recruiter_id'])))
            ->when(! empty($filters['call_client_id']), fn ($q) => $q->where('client_id', (int) $filters['call_client_id']))
            ->when(! empty($filters['call_date']), fn ($q) => $q->whereDate('interview_date', $filters['call_date']))
            ->when($callTypeFilter, function ($q) use ($callTypeFilter) {
                match (strtolower($callTypeFilter)) {
                    'f2f', 'face_to_face' => $q->where('mode', 'face_to_face'),
                    'virtual', 'video' => $q->whereIn('mode', ['video', 'online_assessment', 'technical_assessment']),
                    'telephonic' => $q->where('mode', 'telephonic'),
                    default => null,
                };
            })
            ->orderByDesc('interview_date')
            ->orderBy('interview_time')
            ->limit(20)
            ->get();

        // Active Jobs Pipeline Table (paginated)
        $jobSort = $filters['job_sort'] ?? 'recent';
        $activeAssignments = fn ($q) => $q->where('status', 'active')
            ->when($scopedRecruiterId, fn ($assignments) => $assignments->where('recruiter_id', $scopedRecruiterId));
        $activeJobsQuery = RecruitmentAccess::query(JobRequirement::class)
            ->with(['client'])
            ->whereNotIn('status', JobRequirementController::ARCHIVED_STATUSES)
            ->when($activityRecruiterId, fn ($q) => $q->whereHas('assignments', $activeAssignments))
            ->withCount([
                'assignments as active_assignments_count' => $activeAssignments,
                'joinings as visible_joined_count' => fn ($q) => RecruitmentAccess::scope($q)->whereIn('status', ['joined', 'placement_completed']),
                'applications as joined_apps_count' => fn ($q) => RecruitmentAccess::scope($q)->where('pipeline_stage', 'joined'),
                'applications as leads_count' => fn ($q) => RecruitmentAccess::scope($q)->whereIn('pipeline_stage', ['sourced', 'called', 'contacted', 'interested']),
                'applications as inprocess_count' => fn ($q) => RecruitmentAccess::scope($q)->whereIn('pipeline_stage', [
                    'screened', 'submitted', 'client_shortlisted', 'interview_scheduled', 'interview_in_progress', 'selected',
                ]),
                'applications as offered_count' => fn ($q) => RecruitmentAccess::scope($q)->whereIn('pipeline_stage', ['offer_released', 'offer_accepted', 'joining_pending']),
            ])
            ->withSum(['assignments as target_submissions_sum' => $activeAssignments], 'submission_target');

        match ($jobSort) {
            'leads' => $activeJobsQuery->orderByDesc('leads_count')->orderByDesc('id'),
            'inprocess' => $activeJobsQuery->orderByDesc('inprocess_count')->orderByDesc('id'),
            default => $activeJobsQuery->orderByDesc('id'),
        };

        $activeJobs = $activeJobsQuery->paginate(10, ['*'], 'jobs_page')->withQueryString();

        // Recently Offered / Joined Candidates Strip
        $recentlyOffered = RecruitmentAccess::query(Offer::class)
            ->with(['candidate', 'jobRequirement', 'client', 'candidateApplication.joiningRecord'])
            ->when($activityRecruiterId, fn ($q) => $q->where('recruiter_id', $activityRecruiterId))
            ->latest('id')
            ->limit(6)
            ->get();

        // Actionable Alerts: Active jobs missing commercial fee or salary range
        $missingCommercialJobs = $effective->hasRole(['super_admin', 'manager'])
            ? RecruitmentAccess::query(JobRequirement::class)
                ->with('client')
                ->whereNotIn('status', JobRequirementController::ARCHIVED_STATUSES)
                ->where(function ($q) {
                    $q->whereNull('max_salary')
                        ->orWhereHas('client', fn ($cq) => $cq->where(fn ($sq) => $sq->whereNull('placement_fee_percentage')->orWhere('placement_fee_percentage', '<=', 0)));
                })
                ->latest('id')
                ->limit(2)
                ->get()
            : collect();

        $authUser = Auth::user();
        $viewAsCandidates = collect();
        if ($authUser?->isSuperAdmin()) {
            $viewAsCandidates = User::with('role')
                ->where('is_active', true)
                ->where('id', '!=', $authUser->id)
                ->whereHas('role', fn ($q) => $q->where('slug', '!=', 'client'))
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role_id', 'reporting_manager_id']);
        } elseif ($authUser?->isTeamLeader()) {
            $viewAsCandidates = User::with('role')
                ->where('is_active', true)
                ->where('reporting_manager_id', $authUser->id)
                ->whereHas('role', fn ($q) => $q->where('slug', 'recruiter'))
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role_id', 'reporting_manager_id']);
        }

        $canOpenAssistant = $user->isSuperAdmin() && $effective->isSuperAdmin();

        return response()->view('dashboard.index', compact(
            'canOpenAssistant',
            'filters',
            'effectivePeriod',
            'viewingAsUser',
            'viewAsCandidates',
            'cvsSentTimeline',
            'homeKpis',
            'kpiCandidates',
            'scheduledCalls',
            'activeJobs',
            'recentlyOffered',
            'missingCommercialJobs',
            'clients',
            'recruiters'
        ))->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    public function myWork()
    {
        $user = RecruitmentAccess::effectiveUser() ?? Auth::user();
        $isRecruiter = $user->isRecruiter();
        $todayStart = Carbon::today()->startOfDay();
        $todayEnd = Carbon::today()->endOfDay();

        $assignedJobs = JobAssignment::with(['jobRequirement.client'])
            ->when(! $user->hasPermission('jobs.view'), fn ($q) => $q->whereRaw('1 = 0'))
            ->where('recruiter_id', $user->id)
            ->where('status', 'active')
            ->orderByDesc('is_primary')
            ->get();

        $sourcedToday = RecruitmentAccess::query(Candidate::class)->where('assigned_recruiter_id', $user->id)
            ->whereBetween('created_at', [$todayStart, $todayEnd])
            ->count();

        $callsToday = RecruitmentAccess::query(CallLog::class)->where('recruiter_id', $user->id)
            ->whereBetween('called_at', [$todayStart, $todayEnd])
            ->count();

        $submittedToday = RecruitmentAccess::query(ClientSubmission::class)->where('recruiter_id', $user->id)
            ->whereBetween('submitted_at', [$todayStart, $todayEnd])
            ->count();

        $pendingClientFeedback = RecruitmentAccess::query(ClientSubmission::class)->with(['candidate', 'jobRequirement', 'client'])
            ->when(! $isRecruiter, fn ($q) => $q->where('recruiter_id', $user->id))
            ->where('client_decision', 'pending_review')
            ->latest('submitted_at')
            ->limit(10)
            ->get();

        $todaysInterviews = RecruitmentAccess::query(InterviewRecord::class)->with(['candidate', 'jobRequirement', 'client'])
            ->when(! $user->hasPermission('interviews.schedule'), fn ($q) => $q->whereRaw('1 = 0'))
            ->whereDate('interview_date', Carbon::today()->toDateString())
            ->whereHas('candidateApplication', fn ($q) => $q->where('recruiter_id', $user->id))
            ->orderBy('interview_time')
            ->get();

        $todaysFollowUps = RecruitmentAccess::query(Task::class)->with(['candidate', 'jobRequirement'])
            ->when(! $user->hasPermission('tasks.manage'), fn ($q) => $q->whereRaw('1 = 0'))
            ->where('assigned_to', $user->id)
            ->whereIn('status', ['pending', 'in_progress'])
            ->whereDate('due_date', Carbon::today()->toDateString())
            ->get();

        $overdueTasks = RecruitmentAccess::query(Task::class)->with(['candidate', 'jobRequirement'])
            ->when(! $user->hasPermission('tasks.manage'), fn ($q) => $q->whereRaw('1 = 0'))
            ->where('assigned_to', $user->id)
            ->whereIn('status', ['pending', 'in_progress'])
            ->whereDate('due_date', '<', Carbon::today()->toDateString())
            ->get();

        $offerFollowUps = RecruitmentAccess::query(Offer::class)->with(['candidate', 'jobRequirement', 'client'])
            ->when(! $user->hasPermission('offers.manage'), fn ($q) => $q->whereRaw('1 = 0'))
            ->when(! $isRecruiter, fn ($q) => $q->where('recruiter_id', $user->id))
            ->whereIn('status', ['offer_released', 'under_negotiation'])
            ->get();

        $upcomingJoinings = RecruitmentAccess::query(JoiningRecord::class)->with(['candidate', 'jobRequirement', 'client'])
            ->when(! $user->hasPermission('joinings.manage'), fn ($q) => $q->whereRaw('1 = 0'))
            ->when(! $isRecruiter, fn ($q) => $q->where('recruiter_id', $user->id))
            ->where('status', 'joining_pending')
            ->orderBy('expected_joining_date')
            ->get();

        $recentCandidates = RecruitmentAccess::query(Candidate::class)
            ->when(! $isRecruiter, fn ($q) => $q->where('assigned_recruiter_id', $user->id))
            ->latest()
            ->limit(15)
            ->get();

        return view('dashboard.my-work', compact(
            'user',
            'assignedJobs',
            'sourcedToday',
            'callsToday',
            'submittedToday',
            'pendingClientFeedback',
            'todaysInterviews',
            'todaysFollowUps',
            'overdueTasks',
            'offerFollowUps',
            'upcomingJoinings',
            'recentCandidates'
        ));
    }

    public function recruiterPerformance(Request $request)
    {
        $effectiveUser = RecruitmentAccess::effectiveUser() ?? Auth::user();
        $isSelfRecruiter = $effectiveUser->isRecruiter();

        $filters = $request->validate([
            'tab' => ['nullable', 'in:recruiter,interview,revenue,funnel'],
            'period' => ['nullable', 'in:all,today,yesterday,this_week,this_month,last_30_days'],
            'team_lead_id' => ['nullable', 'integer'],
            'recruiter_id' => ['nullable', 'integer'],
            'job_id' => ['nullable', 'integer'],
            'client_id' => ['nullable', 'integer'],
        ]);

        $activeTab = $filters['tab'] ?? 'recruiter';
        if ($isSelfRecruiter && $activeTab === 'revenue') {
            $activeTab = 'recruiter';
        }
        $period = $filters['period'] ?? ($isSelfRecruiter ? 'all' : 'this_week');

        $now = Carbon::now('Asia/Kolkata');
        [$startDate, $endDate] = match ($period) {
            'today' => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
            'yesterday' => [$now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay()],
            'this_week' => [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()],
            'this_month' => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
            'last_30_days' => [$now->copy()->subDays(30)->startOfDay(), $now->copy()->endOfDay()],
            default => [null, null],
        };

        $recruiterId = $isSelfRecruiter
            ? (int) $effectiveUser->id
            : (! empty($filters['recruiter_id']) ? (int) $filters['recruiter_id'] : null);
        $teamLeadId = $isSelfRecruiter
            ? null
            : (! empty($filters['team_lead_id']) ? (int) $filters['team_lead_id'] : null);
        $jobId = ! empty($filters['job_id']) ? (int) $filters['job_id'] : null;
        $clientId = ! empty($filters['client_id']) ? (int) $filters['client_id'] : null;

        if ($isSelfRecruiter) {
            $filters['recruiter_id'] = $recruiterId;
            unset($filters['team_lead_id']);
        }

        $teamLeadMemberIds = null;
        if ($teamLeadId) {
            $leadTeams = Team::where('team_leader_id', $teamLeadId)->pluck('id');
            $teamLeadMemberIds = User::where('id', $teamLeadId)
                ->orWhereIn('team_id', $leadTeams)
                ->pluck('id')
                ->all();
        }

        $applyRecruiterScope = function ($query, string $col = 'recruiter_id') use ($recruiterId, $teamLeadMemberIds): void {
            if ($recruiterId) {
                $query->where($col, $recruiterId);
            } elseif ($teamLeadMemberIds !== null) {
                $query->whereIn($col, $teamLeadMemberIds);
            }
        };

        // Submissions in scope
        $subsQuery = RecruitmentAccess::query(ClientSubmission::class)
            ->when($jobId, fn ($q) => $q->where('job_requirement_id', $jobId))
            ->when($clientId, fn ($q) => $q->where('client_id', $clientId))
            ->when($startDate && $endDate, fn ($q) => $q->whereBetween('submitted_at', [$startDate, $endDate]));
        $applyRecruiterScope($subsQuery, 'recruiter_id');

        $totalClientSubmissions = (clone $subsQuery)->count();
        $pendingClientReview = (clone $subsQuery)->where('client_decision', 'pending_review')->count();
        $clientShortlisted = (clone $subsQuery)->whereIn('client_decision', ['shortlisted', 'interview_requested'])->count();

        // # CVs sent to client by Recruiter (for interactive Donut Chart + dark hover table)
        $palette = [
            '#3B82F6', '#2563EB', '#84CC16', '#65A30D', '#A78BFA', '#8B5CF6',
            '#F87171', '#EF4444', '#FBBF24', '#F59E0B', '#FB923C', '#EA580C',
            '#2DD4BF', '#14B8A6', '#06B6D4', '#6366F1', '#EC4899', '#10B981',
        ];
        $cvByRecruiterRows = (clone $subsQuery)
            ->select('recruiter_id', DB::raw('COUNT(*) as cv_count'))
            ->whereNotNull('recruiter_id')
            ->groupBy('recruiter_id')
            ->orderByDesc('cv_count')
            ->get();

        $recruiterNames = User::whereIn('id', $cvByRecruiterRows->pluck('recruiter_id'))->pluck('name', 'id');
        $cvTotalForDonut = max(0, (int) $cvByRecruiterRows->sum('cv_count'));
        $cvByRecruiter = $cvByRecruiterRows->values()->map(function ($row, $idx) use ($recruiterNames, $cvTotalForDonut, $palette) {
            $count = (int) $row->cv_count;

            return [
                'recruiter_id' => $row->recruiter_id,
                'name' => $recruiterNames[$row->recruiter_id] ?? 'Recruiter #'.$row->recruiter_id,
                'count' => $count,
                'percent' => $cvTotalForDonut > 0 ? round(($count / $cvTotalForDonut) * 100, 2) : 0.0,
                'color' => $palette[$idx % count($palette)],
            ];
        });

        // Applications in scope
        $appsQuery = RecruitmentAccess::query(CandidateApplication::class)
            ->when($jobId, fn ($q) => $q->where('job_requirement_id', $jobId))
            ->when($clientId, fn ($q) => $q->where('client_id', $clientId))
            ->when($startDate && $endDate, fn ($q) => $q->whereBetween('created_at', [$startDate, $endDate]));
        $applyRecruiterScope($appsQuery, 'recruiter_id');

        $pendingInternalScreening = (clone $appsQuery)->whereIn('pipeline_stage', ['sourced', 'called'])->count();
        $sentToInternalScreening = (clone $appsQuery)->whereNotIn('pipeline_stage', ['sourced'])->count();
        $closedRejectedLeads = (clone $appsQuery)->whereIn('pipeline_stage', ['rejected', 'withdrawn', 'did_not_join'])->count();

        // Candidates sourced & source breakdown (for Candidates Source Pie Chart)
        $candsQuery = RecruitmentAccess::query(Candidate::class)
            ->when($startDate && $endDate, fn ($q) => $q->whereBetween('created_at', [$startDate, $endDate]));
        $applyRecruiterScope($candsQuery, 'assigned_recruiter_id');
        if ($jobId) {
            $candsQuery->whereHas('applications', fn ($q) => $q->where('job_requirement_id', $jobId));
        }
        if ($clientId) {
            $candsQuery->whereHas('applications', fn ($q) => $q->where('client_id', $clientId));
        }

        $candidatesSourced = (clone $candsQuery)->count();
        $sourceRows = (clone $candsQuery)
            ->select('source', DB::raw('COUNT(*) as total'))
            ->groupBy('source')
            ->orderByDesc('total')
            ->get();
        $sourceTotal = max(0, (int) $sourceRows->sum('total'));
        $sourceColors = ['#7DD3C0', '#4A9BE8', '#F2A663', '#8B8F99', '#A78BFA', '#34D399', '#F472B6'];
        $sourceBreakdown = $sourceRows->values()->map(function ($row, $idx) use ($sourceTotal, $sourceColors) {
            $label = $row->source ?: 'By Recruiter';
            if (strtolower($label) === 'direct sourcing') {
                $label = 'By Recruiter';
            }
            $cnt = (int) $row->total;

            return [
                'label' => $label,
                'count' => $cnt,
                'percent' => $sourceTotal > 0 ? round(($cnt / $sourceTotal) * 100, 2) : 0.0,
                'color' => $sourceColors[$idx % count($sourceColors)],
            ];
        });

        // Calls, Screenings, Interviews, Offers, Joinings, Drops
        $callsQuery = RecruitmentAccess::query(CallLog::class)
            ->when($jobId, fn ($q) => $q->where('job_requirement_id', $jobId))
            ->when($startDate && $endDate, fn ($q) => $q->whereBetween('called_at', [$startDate, $endDate]));
        $applyRecruiterScope($callsQuery, 'recruiter_id');
        $candidateCallsCount = $callsQuery->count();

        $screeningsQuery = ScreeningRecord::query()
            ->when($jobId, fn ($q) => $q->where('job_requirement_id', $jobId))
            ->when($startDate && $endDate, fn ($q) => $q->whereBetween('screened_at', [$startDate, $endDate]));
        $applyRecruiterScope($screeningsQuery, 'recruiter_id');
        $screeningEvaluationsCount = $screeningsQuery->count();

        $offersQuery = RecruitmentAccess::query(Offer::class)
            ->when($jobId, fn ($q) => $q->where('job_requirement_id', $jobId))
            ->when($clientId, fn ($q) => $q->where('client_id', $clientId))
            ->when($startDate && $endDate, fn ($q) => $q->whereBetween('created_at', [$startDate, $endDate]));
        $applyRecruiterScope($offersQuery, 'recruiter_id');
        $offeredCount = (clone $offersQuery)->count();
        $offerRejectedCount = (clone $offersQuery)->whereIn('status', ['offer_declined', 'declined', 'rejected', 'withdrawn'])->count();

        $joiningsQuery = RecruitmentAccess::query(JoiningRecord::class)
            ->when($jobId, fn ($q) => $q->where('job_requirement_id', $jobId))
            ->when($clientId, fn ($q) => $q->where('client_id', $clientId))
            ->when($startDate && $endDate, fn ($q) => $q->whereBetween('created_at', [$startDate, $endDate]));
        $applyRecruiterScope($joiningsQuery, 'recruiter_id');
        $joiningsCount = (clone $joiningsQuery)->whereIn('status', ['joined', 'placement_completed'])->count();
        $dropsCount = (clone $joiningsQuery)->where('status', 'did_not_join')->count()
            + ReplacementRecord::when($jobId, fn ($q) => $q->where('job_requirement_id', $jobId))
                ->when($clientId, fn ($q) => $q->where('client_id', $clientId))
                ->when($recruiterId, fn ($q) => $q->whereHas('joiningRecord', fn ($jq) => $jq->where('recruiter_id', $recruiterId)))
                ->when(! $recruiterId && $teamLeadMemberIds !== null, fn ($q) => $q->whereHas('joiningRecord', fn ($jq) => $jq->whereIn('recruiter_id', $teamLeadMemberIds)))
                ->when($startDate && $endDate, fn ($q) => $q->whereBetween('created_at', [$startDate, $endDate]))
                ->count();

        // Detailed Worked-On / Shared vs Not-Shared / In-Process / Job-Wise Breakdown (includes active + soft-deleted rejected)
        $sharedStages = [
            'submitted', 'client_shortlisted', 'interview_scheduled', 'interview_in_progress',
            'selected', 'offer_released', 'offer_accepted', 'joining_pending', 'joined', 'client_rejected',
        ];
        $inProcessStages = [
            'screened', 'submitted', 'client_shortlisted', 'interview_scheduled', 'interview_in_progress', 'selected',
        ];
        $offeredStages = ['offer_released', 'offer_accepted', 'joining_pending'];
        $rejectedStages = ['rejected', 'internal_rejected', 'client_rejected', 'withdrawn', 'did_not_join', 'offer_declined'];

        $workedAppsQuery = RecruitmentAccess::scope(CandidateApplication::withTrashed())
            ->with(['candidate:id,full_name,mobile_number,email,candidate_code', 'jobRequirement:id,job_code,title,client_id', 'client:id,company_name', 'recruiter:id,name'])
            ->when($jobId, fn ($q) => $q->where('job_requirement_id', $jobId))
            ->when($clientId, fn ($q) => $q->where('client_id', $clientId))
            ->when($startDate && $endDate, function ($q) use ($startDate, $endDate) {
                $q->where(function ($dq) use ($startDate, $endDate) {
                    $dq->whereBetween('created_at', [$startDate, $endDate])
                        ->orWhereBetween('stage_updated_at', [$startDate, $endDate]);
                });
            });
        $applyRecruiterScope($workedAppsQuery, 'recruiter_id');
        $workedApps = $workedAppsQuery->orderByDesc('stage_updated_at')->orderByDesc('id')->get();

        $appIdsForSubmissions = $workedApps->pluck('id')->all();
        $submissionMap = $appIdsForSubmissions !== []
            ? ClientSubmission::whereIn('candidate_application_id', $appIdsForSubmissions)
                ->orderByDesc('submitted_at')
                ->get(['candidate_application_id', 'submitted_at', 'client_decision'])
                ->keyBy('candidate_application_id')
            : collect();

        $workSummary = [
            'total_worked' => 0,
            'shared_with_client' => 0,
            'not_shared' => 0,
            'in_process' => 0,
            'offered' => 0,
            'joined' => 0,
            'rejected' => 0,
        ];
        $jobBreakdownMap = [];
        $workedCandidates = [];

        foreach ($workedApps as $app) {
            $stage = (string) $app->pipeline_stage;
            $subRecord = $submissionMap->get($app->id);
            $isRejected = $app->trashed() || in_array($stage, $rejectedStages, true);
            $isJoined = ! $app->trashed() && $stage === 'joined';
            $isOffered = ! $app->trashed() && in_array($stage, $offeredStages, true);
            $isInProcess = ! $isRejected && in_array($stage, $inProcessStages, true);
            $isShared = $subRecord !== null || in_array($stage, $sharedStages, true);
            $isNotShared = ! $isShared && ! $isRejected;

            $workSummary['total_worked']++;
            if ($isShared) {
                $workSummary['shared_with_client']++;
            }
            if ($isNotShared) {
                $workSummary['not_shared']++;
            }
            if ($isInProcess) {
                $workSummary['in_process']++;
            }
            if ($isOffered) {
                $workSummary['offered']++;
            }
            if ($isJoined) {
                $workSummary['joined']++;
            }
            if ($isRejected) {
                $workSummary['rejected']++;
            }

            $jId = (int) $app->job_requirement_id;
            if (! isset($jobBreakdownMap[$jId])) {
                $jobBreakdownMap[$jId] = [
                    'job_id' => $jId,
                    'job_code' => $app->jobRequirement?->job_code ?? 'JOB',
                    'job_title' => $app->jobRequirement?->title ?? 'Job Opening',
                    'client_name' => $app->client?->company_name ?? 'Client',
                    'job_url' => $app->jobRequirement ? route('jobs.show', $app->jobRequirement) : '#',
                    'worked_on' => 0,
                    'shared' => 0,
                    'not_shared' => 0,
                    'in_process' => 0,
                    'offered' => 0,
                    'joined' => 0,
                    'rejected' => 0,
                ];
            }
            $jobBreakdownMap[$jId]['worked_on']++;
            if ($isShared) {
                $jobBreakdownMap[$jId]['shared']++;
            }
            if ($isNotShared) {
                $jobBreakdownMap[$jId]['not_shared']++;
            }
            if ($isInProcess) {
                $jobBreakdownMap[$jId]['in_process']++;
            }
            if ($isOffered) {
                $jobBreakdownMap[$jId]['offered']++;
            }
            if ($isJoined) {
                $jobBreakdownMap[$jId]['joined']++;
            }
            if ($isRejected) {
                $jobBreakdownMap[$jId]['rejected']++;
            }

            $sharedAt = $subRecord?->submitted_at
                ? Carbon::parse($subRecord->submitted_at)->timezone('Asia/Kolkata')->format('d M Y')
                : ($isShared && $app->stage_updated_at ? Carbon::parse($app->stage_updated_at)->timezone('Asia/Kolkata')->format('d M Y') : '');

            $workedCandidates[] = [
                'app_id' => $app->id,
                'candidate_name' => $app->candidate?->full_name ?? 'Candidate',
                'candidate_code' => $app->candidate?->candidate_code ?? '',
                'phone' => $app->candidate?->mobile_number ?? '',
                'email' => $app->candidate?->email ?? '',
                'job_id' => $jId,
                'job_title' => $app->jobRequirement?->title ?? 'Job Opening',
                'job_code' => $app->jobRequirement?->job_code ?? '',
                'job_url' => $app->jobRequirement ? route('jobs.show', $app->jobRequirement) : '#',
                'client_name' => $app->client?->company_name ?? 'Client',
                'recruiter_name' => $app->recruiter?->name ?? 'Unassigned',
                'stage_label' => $isRejected ? 'Rejected / Dropped' : $app->stageLabel(),
                'is_shared' => $isShared,
                'is_not_shared' => $isNotShared,
                'is_in_process' => $isInProcess,
                'is_offered' => $isOffered,
                'is_joined' => $isJoined,
                'is_rejected' => $isRejected,
                'shared_at' => $sharedAt,
                'updated_at' => ($app->stage_updated_at ?? $app->created_at)?->timezone('Asia/Kolkata')->format('d M Y') ?? '',
            ];
        }

        $jobShareSummary = collect(array_values($jobBreakdownMap))
            ->sortByDesc('worked_on')
            ->values();

        $interviewsQuery = RecruitmentAccess::query(InterviewRecord::class)
            ->with(['candidate', 'jobRequirement', 'client', 'candidateApplication.recruiter'])
            ->when($jobId, fn ($q) => $q->where('job_requirement_id', $jobId))
            ->when($clientId, fn ($q) => $q->where('client_id', $clientId))
            ->when($startDate && $endDate, fn ($q) => $q->whereBetween('interview_date', [$startDate->toDateString(), $endDate->toDateString()]));
        if ($recruiterId) {
            $interviewsQuery->whereHas('candidateApplication', fn ($q) => $q->where('recruiter_id', $recruiterId));
        } elseif ($teamLeadMemberIds !== null) {
            $interviewsQuery->whereHas('candidateApplication', fn ($q) => $q->whereIn('recruiter_id', $teamLeadMemberIds));
        }
        $interviewsList = (clone $interviewsQuery)->orderByDesc('interview_date')->limit(50)->get();
        $feedbackPendingCount = (clone $interviewsQuery)->whereIn('status', ['scheduled', 'rescheduled'])->count();

        // Revenue tab metrics
        $placements = $isSelfRecruiter
            ? collect()
            : RecruitmentAccess::query(Placement::class)
                ->with(['client', 'candidate', 'jobRequirement', 'recruiter'])
                ->when($jobId, fn ($q) => $q->where('job_requirement_id', $jobId))
                ->when($clientId, fn ($q) => $q->where('client_id', $clientId))
                ->when($recruiterId, fn ($q) => $q->where('recruiter_id', $recruiterId))
                ->when($startDate && $endDate, fn ($q) => $q->whereBetween('joined_date', [$startDate->toDateString(), $endDate->toDateString()]))
                ->latest('joined_date')
                ->get();

        $reportKpis = [
            'pending_internal_screening' => $pendingInternalScreening,
            'pending_client_review' => $pendingClientReview,
            'offered_candidates' => $offeredCount,
            'sent_to_internal_screening' => $sentToInternalScreening,
            'client_submissions' => $totalClientSubmissions,
            'joinings' => $joiningsCount,
            'candidates_sourced' => $candidatesSourced,
            'candidate_calls' => $candidateCallsCount,
            'drops_after_joining' => $dropsCount,
            'offer_rejected' => $offerRejectedCount,
            'lead_closed_total' => $closedRejectedLeads,
            'feedback_pending' => $feedbackPendingCount,
            'screening_evaluations' => $screeningEvaluationsCount,
            'client_shortlisted' => $clientShortlisted,
            'interviews_total' => $interviewsList->count(),
            'total_billable_revenue' => (float) $placements->sum('billable_fee'),
        ];

        $analytics = $this->analyticsService->getExecutiveAnalytics();
        $scopedLeaderboard = $isSelfRecruiter
            ? collect($analytics['recruiter_performance'])
                ->filter(fn ($row) => (int) ($row['id'] ?? $row['recruiter_id'] ?? 0) === (int) $effectiveUser->id)
                ->values()
                ->all()
            : $analytics['recruiter_performance'];

        $teamLeads = $isSelfRecruiter
            ? collect()
            : User::whereHas('role', fn ($q) => $q->where('slug', 'team_leader'))->where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $allRecruiters = $isSelfRecruiter
            ? collect([$effectiveUser])
            : User::whereHas('role', fn ($q) => $q->whereIn('slug', ['recruiter', 'team_leader']))->where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $allJobs = RecruitmentAccess::query(JobRequirement::class)
            ->when($isSelfRecruiter, fn ($q) => $q->whereHas('assignments', fn ($aq) => $aq->where('recruiter_id', $effectiveUser->id)->where('status', 'active')))
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'job_code', 'title']);
        $allClients = RecruitmentAccess::query(Client::class)
            ->when($isSelfRecruiter, fn ($q) => $q->whereIn('id', $allJobs->pluck('id')->isNotEmpty()
                ? JobRequirement::whereIn('id', $allJobs->pluck('id'))->pluck('client_id')
                : [0]))
            ->orderBy('company_name')
            ->get(['id', 'company_name']);

        return response()->view('dashboard.recruiter-performance', [
            'isSelfRecruiter' => $isSelfRecruiter,
            'reportOwnerName' => $effectiveUser->name,
            'activeTab' => $activeTab,
            'period' => $period,
            'filters' => $filters,
            'reportKpis' => $reportKpis,
            'workSummary' => $workSummary,
            'jobShareSummary' => $jobShareSummary,
            'workedCandidates' => $workedCandidates,
            'cvByRecruiter' => $cvByRecruiter,
            'cvTotalForDonut' => $cvTotalForDonut,
            'sourceBreakdown' => $sourceBreakdown,
            'sourceTotal' => $sourceTotal,
            'interviewsList' => $interviewsList,
            'placements' => $placements,
            'teamLeads' => $teamLeads,
            'allRecruiters' => $allRecruiters,
            'allJobs' => $allJobs,
            'allClients' => $allClients,
            'recruiters' => $scopedLeaderboard,
            'teams' => $isSelfRecruiter ? [] : $analytics['team_performance'],
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    public function clientPerformance()
    {
        $analytics = $this->analyticsService->getExecutiveAnalytics();

        return view('dashboard.client-performance', [
            'clients' => $analytics['client_performance'],
        ]);
    }

    public function calendar(Request $request)
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = $request->query('date', today()->toDateString());
        $user = RecruitmentAccess::effectiveUser() ?? Auth::user();
        $interviews = RecruitmentAccess::query(InterviewRecord::class)->with(['candidate', 'jobRequirement', 'client'])->whereDate('interview_date', $date)->orderBy('interview_time')->get();
        $tasks = $user->hasPermission('tasks.manage')
            ? RecruitmentAccess::query(Task::class)->with(['candidate', 'jobRequirement', 'assignee'])->whereDate('due_date', $date)->whereIn('status', ['pending', 'in_progress'])->orderBy('due_time')->get()
            : collect();
        $joinings = $user->hasPermission('joinings.manage')
            ? RecruitmentAccess::query(JoiningRecord::class)->with(['candidate', 'jobRequirement', 'client'])->whereDate('expected_joining_date', $date)->where('status', 'joining_pending')->get()
            : collect();

        return view('dashboard.calendar', compact('date', 'interviews', 'tasks', 'joinings'));
    }

    public function globalSearch(Request $request)
    {
        $request->validate(['q' => ['nullable', 'string', 'max:150']]);
        $q = trim((string) $request->query('q', ''));
        if (strlen($q) < 2) {
            return response()->json(['results' => []]);
        }

        $user = Auth::user();
        if ($user->isClient()) {
            $clientResults = collect();

            $jobs = RecruitmentAccess::query(JobRequirement::class)->where('client_id', $user->client_id)
                ->where(fn ($sub) => $sub->where('title', 'like', "%{$q}%")->orWhere('job_code', 'like', "%{$q}%"))
                ->limit(6)
                ->get();

            foreach ($jobs as $j) {
                $clientResults->push([
                    'type' => 'Job Requirement',
                    'code' => $j->job_code,
                    'title' => $j->title,
                    'subtitle' => $j->location,
                    'url' => route('portal.dashboard', ['job_id' => $j->id]),
                ]);
            }

            $submissions = RecruitmentAccess::query(ClientSubmission::class)
                ->with('jobRequirement')
                ->where('client_id', $user->client_id)
                ->where(fn ($sub) => $sub->where('snapshot_candidate_name', 'like', "%{$q}%")->orWhere('submission_code', 'like', "%{$q}%"))
                ->limit(6)
                ->get();

            foreach ($submissions as $sub) {
                $clientResults->push([
                    'type' => 'Submitted Profile',
                    'code' => $sub->submission_code,
                    'title' => $sub->snapshot_candidate_name,
                    'subtitle' => $sub->jobRequirement?->title ?? 'Submitted Candidate',
                    'url' => route('portal.dashboard', ['job_id' => $sub->job_requirement_id]),
                ]);
            }

            return response()->json(['results' => $clientResults->values()]);
        }

        $results = collect();

        $effective = RecruitmentAccess::effectiveUser() ?? $user;
        $normPhone = Candidate::normalizePhone($q);
        $candidates = RecruitmentAccess::query(Candidate::class)
            ->when(! $effective->hasPermission('candidates.view'), fn ($query) => $query->whereRaw('1 = 0'))
            ->where(function ($sub) use ($q, $normPhone) {
                $sub->where('full_name', 'like', "%{$q}%")
                    ->orWhere('candidate_code', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%")
                    ->orWhere('mobile_number', 'like', "%{$q}%")
                    ->orWhere('current_employer', 'like', "%{$q}%")
                    ->orWhereHas('skills', fn ($sq) => $sq->where('skill_name', 'like', "%{$q}%"));
                if ($normPhone && strlen($normPhone) >= 4) {
                    $sub->orWhere('normalized_mobile', 'like', "%{$normPhone}%");
                }
            })
            ->limit(6)
            ->get();

        foreach ($candidates as $cand) {
            $results->push([
                'type' => 'Candidate',
                'code' => $cand->candidate_code,
                'title' => $cand->full_name,
                'subtitle' => "{$cand->current_designation} • {$cand->mobile_number}",
                'url' => route('candidates.show', $cand),
            ]);
        }

        $jobs = RecruitmentAccess::query(JobRequirement::class)->with('client')
            ->where(fn ($sub) => $sub->where('title', 'like', "%{$q}%")->orWhere('job_code', 'like', "%{$q}%"))
            ->limit(5)
            ->get();

        foreach ($jobs as $job) {
            $results->push([
                'type' => 'Job Requirement',
                'code' => $job->job_code,
                'title' => $job->title,
                'subtitle' => ($job->client?->company_name ?? '')." • {$job->remaining_count} open",
                'url' => route('jobs.show', $job),
            ]);
        }

        $clients = RecruitmentAccess::query(Client::class)->where(fn ($sub) => $sub->where('company_name', 'like', "%{$q}%")->orWhere('client_code', 'like', "%{$q}%"))
            ->limit(4)
            ->get();

        foreach ($clients as $client) {
            $results->push([
                'type' => 'Client',
                'code' => $client->client_code,
                'title' => $client->company_name,
                'subtitle' => "{$client->industry} • {$client->city}",
                'url' => route('clients.show', $client),
            ]);
        }

        $interviews = RecruitmentAccess::query(InterviewRecord::class)->with(['candidate', 'jobRequirement'])
            ->when(! $effective->hasPermission('interviews.schedule'), fn ($query) => $query->whereRaw('1 = 0'))
            ->where(fn ($search) => $search->where('interview_code', 'like', "%{$q}%")->orWhere('interviewer_name', 'like', "%{$q}%"))
            ->limit(3)
            ->get();

        foreach ($interviews as $int) {
            $results->push([
                'type' => 'Interview',
                'code' => $int->interview_code,
                'title' => "{$int->round_name} — {$int->candidate?->full_name}",
                'subtitle' => $int->jobRequirement?->title ?? '',
                'url' => route('interviews.index', ['job_id' => $int->job_requirement_id]),
            ]);
        }

        return response()->json(['results' => $results->values()]);
    }
}
