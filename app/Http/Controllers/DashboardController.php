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
use App\Models\Organisation;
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
        if ($user->isRecruiter()) {
            $filters['recruiter_id'] = $user->id;
        }
        $effectivePeriod = $filters['period'] ?? 'this_month';
        $filtersForAnalytics = array_merge($filters, ['period' => $filters['period'] ?? 'all']);

        $analytics = $this->analyticsService->getExecutiveAnalytics($filtersForAnalytics);
        $organisation = Organisation::first();
        $clients = RecruitmentAccess::query(Client::class)->orderBy('company_name')->get(['id', 'company_name', 'client_code']);
        $teams = RecruitmentAccess::query(Team::class)->orderBy('name')->get(['id', 'name', 'code']);
        $recruiters = RecruitmentAccess::query(User::class)->whereHas('role', fn ($q) => $q->whereIn('slug', ['recruiter', 'team_leader']))->orderBy('name')->get(['id', 'name']);
        $jobs = RecruitmentAccess::query(JobRequirement::class)->orderByDesc('id')->limit(50)->get(['id', 'job_code', 'title']);

        [$periodStart, $periodEnd] = $this->analyticsService->resolveDateRange(
            $effectivePeriod,
            $filters['from_date'] ?? null,
            $filters['to_date'] ?? null
        );
        $scopedRecruiterId = ! empty($filters['recruiter_id']) ? (int) $filters['recruiter_id'] : null;
        $viewingAsUser = $scopedRecruiterId ? User::find($scopedRecruiterId) : null;

        // # CVs Sent Timeline (grouped by date)
        $timelineQuery = RecruitmentAccess::query(ClientSubmission::class)
            ->when($scopedRecruiterId, fn ($q) => $q->where('recruiter_id', $scopedRecruiterId))
            ->when($periodStart && $periodEnd, fn ($q) => $q->whereBetween('submitted_at', [$periodStart, $periodEnd]));

        $cvsSentTimeline = (clone $timelineQuery)
            ->select(DB::raw('DATE(submitted_at) as sent_date'), DB::raw('COUNT(*) as cv_count'))
            ->whereNotNull('submitted_at')
            ->groupBy(DB::raw('DATE(submitted_at)'))
            ->orderBy('sent_date')
            ->limit(14)
            ->get()
            ->map(fn ($row) => [
                'date' => $row->sent_date,
                'label' => Carbon::parse($row->sent_date)->format('D, M j, Y'),
                'short_label' => Carbon::parse($row->sent_date)->format('d M'),
                'count' => (int) $row->cv_count,
            ])
            ->values();

        // 6 Home KPI Cards (IntelloHire layout)
        $scopedApps = RecruitmentAccess::query(CandidateApplication::class)
            ->when($scopedRecruiterId, fn ($q) => $q->where('recruiter_id', $scopedRecruiterId))
            ->when($periodStart && $periodEnd, fn ($q) => $q->whereBetween('created_at', [$periodStart, $periodEnd]));

        $openLeadsCount = (clone $scopedApps)->whereIn('pipeline_stage', ['sourced', 'called'])->count();
        $inPipelineCount = (clone $scopedApps)->whereIn('pipeline_stage', [
            'screened', 'submitted', 'client_shortlisted', 'interview_scheduled', 'interview_in_progress', 'selected',
        ])->count();
        $screenedOrBeyondCount = (clone $scopedApps)->whereNotIn('pipeline_stage', ['sourced'])->count();
        $totalActiveApps = (clone $scopedApps)->count();
        $internalScreeningPct = $totalActiveApps > 0 ? round(($screenedOrBeyondCount / $totalActiveApps) * 100) : 0;

        $scopedSubCount = (clone $timelineQuery)->count();
        $scopedAcceptedCount = (clone $timelineQuery)->whereIn('client_decision', ['shortlisted', 'interview_requested'])->count();
        $clientAcceptancePct = $scopedSubCount > 0 ? round(($scopedAcceptedCount / $scopedSubCount) * 100, 1) : 0;

        $scopedOffersCount = RecruitmentAccess::query(Offer::class)
            ->when($scopedRecruiterId, fn ($q) => $q->where('recruiter_id', $scopedRecruiterId))
            ->when($periodStart && $periodEnd, fn ($q) => $q->whereBetween('created_at', [$periodStart, $periodEnd]))
            ->count();

        $scopedJoiningsCount = RecruitmentAccess::query(JoiningRecord::class)
            ->whereIn('status', ['joined', 'placement_completed'])
            ->when($scopedRecruiterId, fn ($q) => $q->where('recruiter_id', $scopedRecruiterId))
            ->when($periodStart && $periodEnd, fn ($q) => $q->whereBetween('actual_joining_date', [$periodStart->toDateString(), $periodEnd->toDateString()]))
            ->count();

        $homeKpis = [
            'open_leads' => $openLeadsCount,
            'in_pipeline' => $inPipelineCount,
            'internal_screening_pct' => $internalScreeningPct,
            'client_acceptance_pct' => $clientAcceptancePct,
            'offered_candidates' => $scopedOffersCount,
            'joinings' => $scopedJoiningsCount,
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
        $activeJobsQuery = RecruitmentAccess::query(JobRequirement::class)
            ->with(['client'])
            ->whereNotIn('status', JobRequirementController::ARCHIVED_STATUSES)
            ->when($scopedRecruiterId, fn ($q) => $q->whereHas('assignments', fn ($aq) => $aq->where('recruiter_id', $scopedRecruiterId)->where('status', 'active')))
            ->withCount([
                'assignments as active_assignments_count' => fn ($q) => $q->where('status', 'active'),
                'applications as leads_count' => fn ($q) => $q->whereIn('pipeline_stage', ['sourced', 'called']),
                'applications as inprocess_count' => fn ($q) => $q->whereIn('pipeline_stage', [
                    'screened', 'submitted', 'client_shortlisted', 'interview_scheduled', 'interview_in_progress', 'selected',
                ]),
                'applications as offered_count' => fn ($q) => $q->whereIn('pipeline_stage', ['offer_released', 'offer_accepted']),
            ])
            ->withSum(['assignments as target_submissions_sum' => fn ($q) => $q->where('status', 'active')], 'submission_target');

        match ($jobSort) {
            'leads' => $activeJobsQuery->orderByDesc('leads_count')->orderByDesc('id'),
            'inprocess' => $activeJobsQuery->orderByDesc('inprocess_count')->orderByDesc('id'),
            default => $activeJobsQuery->orderByDesc('id'),
        };

        $activeJobs = $activeJobsQuery->paginate(10, ['*'], 'jobs_page')->withQueryString();

        // Recently Offered / Joined Candidates Strip
        $recentlyOffered = RecruitmentAccess::query(Offer::class)
            ->with(['candidate', 'jobRequirement', 'client', 'candidateApplication.joiningRecord'])
            ->when($scopedRecruiterId, fn ($q) => $q->where('recruiter_id', $scopedRecruiterId))
            ->latest('id')
            ->limit(6)
            ->get();

        // Actionable Alerts: Active jobs missing commercial fee or salary range
        $missingCommercialJobs = $user->hasRole(['super_admin', 'manager'])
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

        $todaysInterviews = RecruitmentAccess::query(InterviewRecord::class)->with(['candidate', 'jobRequirement', 'client'])
            ->whereDate('interview_date', Carbon::today()->toDateString())
            ->orderBy('interview_time')
            ->limit(10)
            ->get();

        $pendingTasks = RecruitmentAccess::query(Task::class)->with(['candidate', 'jobRequirement', 'assignee'])
            ->whereIn('status', ['pending', 'in_progress'])
            ->when($user->isRecruiter(), fn ($q) => $q->where('assigned_to', $user->id))
            ->orderBy('due_date')
            ->limit(10)
            ->get();

        return view('dashboard.index', compact(
            'analytics',
            'organisation',
            'filters',
            'effectivePeriod',
            'viewingAsUser',
            'cvsSentTimeline',
            'homeKpis',
            'scheduledCalls',
            'activeJobs',
            'recentlyOffered',
            'missingCommercialJobs',
            'clients',
            'teams',
            'recruiters',
            'jobs',
            'todaysInterviews',
            'pendingTasks'
        ));
    }

    public function myWork()
    {
        $user = Auth::user();
        $todayStart = Carbon::today()->startOfDay();
        $todayEnd = Carbon::today()->endOfDay();

        $assignedJobs = JobAssignment::with(['jobRequirement.client'])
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
            ->where('recruiter_id', $user->id)
            ->where('client_decision', 'pending_review')
            ->latest('submitted_at')
            ->limit(10)
            ->get();

        $todaysInterviews = RecruitmentAccess::query(InterviewRecord::class)->with(['candidate', 'jobRequirement', 'client'])
            ->whereDate('interview_date', Carbon::today()->toDateString())
            ->whereHas('candidateApplication', fn ($q) => $q->where('recruiter_id', $user->id))
            ->orderBy('interview_time')
            ->get();

        $todaysFollowUps = RecruitmentAccess::query(Task::class)->with(['candidate', 'jobRequirement'])
            ->where('assigned_to', $user->id)
            ->whereIn('status', ['pending', 'in_progress'])
            ->whereDate('due_date', Carbon::today()->toDateString())
            ->get();

        $overdueTasks = RecruitmentAccess::query(Task::class)->with(['candidate', 'jobRequirement'])
            ->where('assigned_to', $user->id)
            ->whereIn('status', ['pending', 'in_progress'])
            ->whereDate('due_date', '<', Carbon::today()->toDateString())
            ->get();

        $offerFollowUps = RecruitmentAccess::query(Offer::class)->with(['candidate', 'jobRequirement', 'client'])
            ->where('recruiter_id', $user->id)
            ->whereIn('status', ['offer_released', 'under_negotiation'])
            ->get();

        $upcomingJoinings = RecruitmentAccess::query(JoiningRecord::class)->with(['candidate', 'jobRequirement', 'client'])
            ->where('recruiter_id', $user->id)
            ->where('status', 'joining_pending')
            ->orderBy('expected_joining_date')
            ->get();

        $recentCandidates = RecruitmentAccess::query(Candidate::class)->where('assigned_recruiter_id', $user->id)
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

    public function recruiterPerformance()
    {
        $analytics = $this->analyticsService->getExecutiveAnalytics();

        return view('dashboard.recruiter-performance', [
            'recruiters' => $analytics['recruiter_performance'],
            'teams' => $analytics['team_performance'],
        ]);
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
        $interviews = RecruitmentAccess::query(InterviewRecord::class)->with(['candidate', 'jobRequirement', 'client'])->whereDate('interview_date', $date)->orderBy('interview_time')->get();
        $tasks = RecruitmentAccess::query(Task::class)->with(['candidate', 'jobRequirement', 'assignee'])->whereDate('due_date', $date)->whereIn('status', ['pending', 'in_progress'])->orderBy('due_time')->get();
        $joinings = RecruitmentAccess::query(JoiningRecord::class)->with(['candidate', 'jobRequirement', 'client'])->whereDate('expected_joining_date', $date)->where('status', 'joining_pending')->get();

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

        $normPhone = Candidate::normalizePhone($q);
        $candidates = RecruitmentAccess::query(Candidate::class)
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
