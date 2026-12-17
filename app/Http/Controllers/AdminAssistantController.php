<?php

namespace App\Http\Controllers;

use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\InterviewRecord;
use App\Services\AdminAssistantService;
use App\Services\AtsHealthMonitor;
use App\Services\CandidateDuplicateService;
use App\Services\RecruitmentAccess;
use App\Services\ResumeParserService;
use App\Services\StorageManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AdminAssistantController extends Controller
{
    public function __construct(
        private readonly AdminAssistantService $assistant,
        private readonly ResumeParserService $parser,
        private readonly StorageManagementService $storage,
        private readonly CandidateDuplicateService $duplicates,
        private readonly AtsHealthMonitor $health,
    ) {}

    public function index(Request $request): View
    {
        $this->assistant->authorize($request);

        $embedded = $request->boolean('panel');

        return view($embedded ? 'admin.assistant-workspace' : 'admin.assistant', [
            'embedded' => $embedded,
            'jobs' => $this->assistant->openJobs()->orderByDesc('id')->limit(100)->get(['id', 'job_code', 'title']),
            'stages' => AdminAssistantService::STAGES,
            'health' => $this->health->status(),
            'actions' => $this->assistant->recentActions(),
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $this->assistant->authorize($request);
        $data = $request->validate([
            'message' => ['nullable', 'string', 'max:700'],
            'resume_file' => ['nullable', 'file', 'mimes:pdf,doc,docx,rtf,txt', 'extensions:pdf,doc,docx,rtf,txt', 'max:'.$this->storage->getMaxFileUploadKb()],
            'job_id' => ['nullable', 'integer'],
            'candidate_id' => ['nullable', 'integer'],
            'stage' => ['nullable', Rule::in(array_keys(AdminAssistantService::STAGES))],
            'reviewed' => ['nullable', 'array:full_name,mobile_number,email,current_location,total_experience,skills_csv,alternate_number,preferred_location,current_ctc,expected_ctc,notice_period_days'],
            'reviewed.full_name' => ['nullable', 'string', 'max:180'],
            'reviewed.mobile_number' => ['nullable', 'string', 'max:40'],
            'reviewed.email' => ['nullable', 'email', 'max:180'],
            'reviewed.current_location' => ['nullable', 'string', 'max:150'],
            'reviewed.total_experience' => ['nullable', 'numeric', 'min:0', 'max:60'],
            'reviewed.skills_csv' => ['nullable', 'string', 'max:5000'],
            'reviewed.alternate_number' => ['nullable', 'string', 'max:40'],
            'reviewed.preferred_location' => ['nullable', 'string', 'max:180'],
            'reviewed.current_ctc' => ['nullable', 'numeric', 'min:0'],
            'reviewed.expected_ctc' => ['nullable', 'numeric', 'min:0'],
            'reviewed.notice_period_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);
        $message = trim($data['message'] ?? '');
        $file = $request->file('resume_file');
        preg_match_all('/\bJOB-\d{4}-\d+\b/i', $message, $jobCodes);
        preg_match_all('/\bCND-\d{4}-\d+\b/i', $message, $candidateCodes);
        $jobCodes = array_values(array_unique(array_map('strtoupper', $jobCodes[0])));
        $candidateCodes = array_values(array_unique(array_map('strtoupper', $candidateCodes[0])));
        if (count($jobCodes) > 1 || count($candidateCodes) > 1) {
            return response()->json(['message' => 'Choose one candidate and one job for this action.']);
        }

        $queryOnly = ! $file && empty($data['candidate_id']) && $candidateCodes === [];
        if ($queryOnly && empty($data['job_id']) && $jobCodes === [] && preg_match('/\b(health|incident|error|backup|queue|500|status check|dikkat)\b/i', $message)) {
            return response()->json(['message' => 'Here is the current ATS health report.', 'health' => $this->health->status()]);
        }
        if ($queryOnly && empty($data['job_id']) && $jobCodes === [] && preg_match('/\b(interviews?|calendar)\b/i', $message)) {
            return response()->json($this->todayInterviews());
        }

        $job = null;
        if (! empty($data['job_id'])) {
            $job = $this->assistant->jobForAction($data['job_id']);
        } elseif ($jobCodes !== []) {
            $job = $this->assistant->openJobs()->where('job_code', $jobCodes[0])->first();
            if (! $job) {
                return response()->json(['message' => 'That job code does not belong to an open job.']);
            }
        }

        if ($queryOnly && $job && preg_match('/\bround[\s-]*2\b/i', $message) && preg_match('/\b(show|list|count|kitne|dikhao|kaun)\b/i', $message)) {
            return response()->json($this->roundTwoCandidates($job->id));
        }

        $profile = $file ? $this->parser->parseUploadedFile($file) : null;
        if ($profile && ! empty($data['reviewed'])) {
            $profile = array_replace($profile, $data['reviewed']);
        }
        $checksum = $file ? hash_file('sha256', $file->getRealPath()) : null;
        $duplicateCandidates = $profile ? $this->duplicates->findDuplicates(
            $profile['mobile_number'], $profile['email'], $profile['alternate_number'] ?? null, $checksum,
        ) : collect();

        $candidate = null;
        if (! empty($data['candidate_id'])) {
            $candidate = RecruitmentAccess::query(Candidate::class)->findOrFail($data['candidate_id']);
        } elseif ($candidateCodes !== []) {
            $candidate = RecruitmentAccess::query(Candidate::class)->where('candidate_code', $candidateCodes[0])->first();
            if (! $candidate) {
                return response()->json(['message' => 'The candidate code could not be found.']);
            }
        }
        if ($candidate && $file && ! $duplicateCandidates->contains('id', $candidate->id)) {
            return response()->json(['message' => 'The uploaded résumé does not match the selected candidate. Review the profile and choose the correct candidate.']);
        }

        $stage = $data['stage'] ?? match (true) {
            preg_match('/\b(?:round[\s-]*(?:2|two)|2nd[\s-]+round|second[\s-]+round)\b/i', $message) === 1 => 'interview_in_progress',
            preg_match('/\b(?:round[\s-]*(?:1|one)|1st[\s-]+round|first[\s-]+round)\b/i', $message) === 1 => 'interview_scheduled',
            preg_match('/\binternal screening\b/i', $message) === 1 => 'screened',
            preg_match('/\b(?:client screening|submitted)\b/i', $message) === 1 => 'submitted',
            default => 'sourced',
        };

        $result = [
            'message' => 'Upload a résumé for matching jobs, or enter a candidate code, job code and stage.',
            'stage' => $stage,
        ];
        if ($profile) {
            $result['profile'] = $profile;
            $result['matches'] = $this->assistant->matches($profile);
            $result['message'] = $profile['parse_notice'] ?? ($result['matches'] === []
                ? 'Review the extracted details. There were no open jobs with enough matching information.'
                : 'Review the extracted details and job matches below.');
        }

        if ($candidate || $duplicateCandidates->isNotEmpty()) {
            $result['candidates'] = ($candidate ? collect([$candidate]) : $duplicateCandidates)->map(fn (Candidate $person): array => [
                'id' => $person->id, 'name' => $person->full_name, 'code' => $person->candidate_code,
                'url' => route('candidates.show', $person),
            ])->values();
        }
        if ($job) {
            $result['job'] = $this->assistant->jobCard($job);
            if ($candidate || ($profile && $duplicateCandidates->isEmpty())) {
                $result['draft'] = $this->assistant->draft($request, $job, $stage, $candidate, $checksum);
                $result['message'] = 'Review the candidate, job and pipeline stage before confirming.';
            } elseif ($duplicateCandidates->isNotEmpty()) {
                $result['message'] = 'A matching candidate already exists. Select the existing profile to preview the action.';
            }
        }

        return response()->json($result);
    }

    public function confirm(Request $request): JsonResponse
    {
        $draft = $this->assistant->verifyDraft($request, $request->input('assistant_token'));
        abort_unless($draft['candidate'] !== null, 422, 'Review the résumé and candidate details first.');
        $application = $this->assistant->confirmExisting($draft, $request->user()->id);

        return response()->json([
            'message' => 'Candidate updated in the job tracker.',
            'candidate_url' => route('candidates.show', $application->candidate_id),
            'job_url' => route('jobs.show', $application->job_requirement_id),
        ]);
    }

    private function todayInterviews(): array
    {
        $query = InterviewRecord::query()->whereDate('scheduled_at', now()->toDateString())
            ->whereIn('status', ['scheduled', 'rescheduled']);
        $count = $query->count();

        return [
            'message' => "{$count} interviews on today's schedule.",
            'records' => $query->with(['candidate:id,full_name', 'jobRequirement:id,title'])
                ->oldest('scheduled_at')->limit(10)->get()->map(fn (InterviewRecord $interview): array => [
                    'title' => $interview->candidate?->full_name ?? 'Candidate',
                    'details' => ($interview->jobRequirement?->title ?? 'Interview').' · '.$interview->scheduled_at->format('g:i A'),
                    'url' => $interview->jobRequirement ? route('jobs.show', $interview->job_requirement_id) : route('calendar'),
                ]),
        ];
    }

    private function roundTwoCandidates(int $jobId): array
    {
        $query = CandidateApplication::query()->where('job_requirement_id', $jobId)->where('is_active', true)
            ->whereIn('pipeline_stage', ['interview_in_progress', 'selected', 'offer_released', 'offer_accepted', 'joining_pending'])
            ->where(fn ($query) => $query->whereNull('job_status_details->in_column')->orWhere('job_status_details->in_column', false));
        $count = $query->count();

        return [
            'message' => "{$count} candidates in the Round 2 column.",
            'records' => $query->with('candidate:id,full_name')->latest('id')->limit(10)->get()->map(fn (CandidateApplication $application): array => [
                'title' => $application->candidate?->full_name ?? 'Candidate',
                'details' => $application->stageLabel(),
                'url' => route('candidates.show', $application->candidate_id),
            ]),
        ];
    }
}
