<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\JobRequirement;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminAssistantService
{
    public const STAGES = [
        'sourced' => 'Candidate Leads',
        'screened' => 'Internal Screening',
        'submitted' => 'Client Screening',
        'interview_scheduled' => 'Round 1',
        'interview_in_progress' => 'Round 2',
    ];

    private const OPEN_STATUSES = [
        'active', 'open', 'approved', 'assigned', 'sourcing_in_progress',
        'interview_in_progress', 'offer_in_progress', 'partially_filled',
    ];

    public function __construct(private readonly PipelineService $pipeline) {}

    public function authorize(Request $request): void
    {
        abort_unless($request->user()?->isSuperAdmin() && RecruitmentAccess::effectiveUser()?->isSuperAdmin(), 403);
    }

    public function openJobs(): Builder
    {
        return RecruitmentAccess::query(JobRequirement::class)
            ->whereIn('status', self::OPEN_STATUSES)
            ->where('remaining_count', '>', 0)
            ->whereNull('closed_at');
    }

    public function jobForAction(int $jobId, bool $lock = false): JobRequirement
    {
        $job = $this->openJobs()->when($lock, fn (Builder $query) => $query->lockForUpdate())->find($jobId);
        if (! $job) {
            throw ValidationException::withMessages(['job' => 'This job is no longer open. Choose another job.']);
        }

        return $job;
    }

    /** @return array{token:string,job:string,stage:string,candidate_id:?int,candidate:?string,previous_stage:?string} */
    public function draft(Request $request, JobRequirement $job, string $stage, ?Candidate $candidate, ?string $checksum): array
    {
        $application = $candidate ? $this->findApplication($candidate->id, $job->id) : null;
        if ($application) {
            $this->validateApplication($application, $stage);
        }

        return [
            'token' => Crypt::encryptString(json_encode([
                'user' => $request->user()->id,
                'session' => hash('sha256', $request->session()->getId()),
                'expires' => now()->addMinutes(20)->timestamp,
                'job' => $job->id,
                'stage' => $stage,
                'candidate' => $candidate?->id,
                'application' => $application?->id,
                'version' => $application?->lock_version,
                'checksum' => $candidate ? null : $checksum,
            ], JSON_THROW_ON_ERROR)),
            'job' => "{$job->job_code} · {$job->title}",
            'stage' => self::STAGES[$stage],
            'candidate_id' => $candidate?->id,
            'candidate' => $candidate?->full_name,
            'previous_stage' => $application?->stageLabel(),
        ];
    }

    /** @return array{user:int,session:string,expires:int,job:int,stage:string,candidate:?int,application:?int,version:?int,checksum:?string} */
    public function verifyDraft(Request $request, mixed $token): array
    {
        $this->authorize($request);
        $draft = [];
        if (is_string($token) && strlen($token) <= 3000) {
            try {
                $draft = json_decode(Crypt::decryptString($token), true) ?? [];
            } catch (DecryptException) {
                // Invalid or expired previews are re-created from the workspace.
            }
        }
        if (($draft['user'] ?? null) !== $request->user()->id
            || ($draft['session'] ?? null) !== hash('sha256', $request->session()->getId())
            || ($draft['expires'] ?? 0) < now()->timestamp
            || ! isset(self::STAGES[$draft['stage'] ?? ''])) {
            throw ValidationException::withMessages(['preview' => 'This preview is no longer valid. Review the action again.']);
        }

        return $draft;
    }

    /** @param array{job:int,stage:string,candidate:?int,application:?int,version:?int} $draft */
    public function confirmExisting(array $draft, int $actorId): CandidateApplication
    {
        return DB::transaction(function () use ($draft, $actorId): CandidateApplication {
            $job = $this->jobForAction($draft['job'], lock: true);
            $candidate = RecruitmentAccess::query(Candidate::class)->lockForUpdate()->findOrFail($draft['candidate']);
            $application = $this->findApplication($candidate->id, $job->id, lock: true);
            if ($application?->id !== $draft['application'] || $application?->lock_version !== $draft['version']) {
                throw ValidationException::withMessages(['preview' => 'The application changed after preview. Review it again.']);
            }

            if ($application) {
                $this->validateApplication($application, $draft['stage']);
                if ($application->pipeline_stage === $draft['stage'] && ! data_get($application->job_status_details, 'in_column')) {
                    return $application;
                }
            } else {
                $application = CandidateApplication::create([
                    'candidate_id' => $candidate->id,
                    'job_requirement_id' => $job->id,
                    'client_id' => $job->client_id,
                    'recruiter_id' => $candidate->assigned_recruiter_id ?? $actorId,
                    'pipeline_stage' => 'sourced',
                    'applied_ctc' => $candidate->current_ctc,
                    'expected_ctc' => $candidate->expected_ctc,
                    'currency' => $candidate->currency ?? 'INR',
                    'notice_period_days' => $candidate->notice_period_days,
                ]);
                AuditService::recordActivity($candidate, 'associated_with_job', "Associated with {$job->job_code} via the ATS Assistant.");
            }

            return $this->applyStage($application, $draft['stage']);
        });
    }

    public function applyStage(CandidateApplication $application, string $stage): CandidateApplication
    {
        if ($application->pipeline_stage !== $stage || data_get($application->job_status_details, 'in_column')) {
            $application = $this->pipeline->transitionStage($application, $stage, 'Confirmed in ATS Assistant.', $application->lock_version, leaveJobStatus: true);
        }

        AuditService::log('assistant.application_confirmed', $application, $application->id, null, [
            'job_requirement_id' => $application->job_requirement_id,
            'candidate_id' => $application->candidate_id,
            'pipeline_stage' => $application->pipeline_stage,
        ]);

        return $application;
    }

    private function findApplication(int $candidateId, int $jobId, bool $lock = false): ?CandidateApplication
    {
        return CandidateApplication::withTrashed()
            ->where('candidate_id', $candidateId)
            ->where('job_requirement_id', $jobId)
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->first();
    }

    private function validateApplication(CandidateApplication $application, string $stage): void
    {
        if ($application->trashed() || ! $application->is_active
            || in_array($application->pipeline_stage, ['selected', 'offer_released', 'offer_accepted', 'joining_pending', 'joined', ...array_keys(CandidateApplication::ALTERNATIVE_STATES)], true)) {
            throw ValidationException::withMessages(['candidate' => 'Review this application directly in the job tracker before moving it.']);
        }
        if ($stage === 'interview_in_progress' && $application->interviewRecords()
            ->where('status', 'failed')->where('is_overridden', false)->exists()) {
            throw ValidationException::withMessages(['candidate' => 'Review the failed interview round in the job tracker first.']);
        }
    }

    /** @param array<string,mixed> $profile */
    public function matches(array $profile): array
    {
        $skills = array_filter(array_map($this->normalize(...), explode(',', $profile['skills_csv'] ?? '')));
        $title = $this->normalize($profile['current_designation'] ?? '');
        $cities = array_filter(array_map($this->normalize(...), explode(',', ($profile['current_location'] ?? '').','.($profile['preferred_location'] ?? ''))));
        $experience = $profile['total_experience'] ?? null;
        $matches = [];

        foreach ($this->openJobs()->with('client:id,company_name')->lazyById(150) as $job) {
            $required = collect($job->required_skills ?? [])->filter(fn ($skill): bool => is_string($skill))->mapWithKeys(fn (string $skill): array => [$this->normalize($skill) => $skill])->filter();
            $hit = $required->only($skills);
            $gaps = [];
            $evidence = [];
            $score = 0;
            if ($hit->isNotEmpty()) {
                $evidence[] = 'Required skills found: '.$hit->implode(', ');
                $score += (int) round(60 * $hit->count() / $required->count());
            }
            if ($required->count() > $hit->count()) {
                $gaps[] = 'Skills to verify: '.$required->except($skills)->implode(', ');
            }
            $preferred = collect($job->preferred_skills ?? [])->filter(fn ($skill): bool => is_string($skill))
                ->filter(fn (string $skill): bool => in_array($this->normalize($skill), $skills, true));
            if ($preferred->isNotEmpty()) {
                $evidence[] = 'Preferred skills found: '.$preferred->implode(', ');
                $score += 10;
            }
            $jobTitle = $this->normalize($job->title);
            if ($title !== '' && ($title === $jobTitle || str_contains(' '.$jobTitle.' ', ' '.$title.' ') || str_contains(' '.$title.' ', ' '.$jobTitle.' '))) {
                $evidence[] = 'Related designation: '.$profile['current_designation'];
                $score += 25;
            }
            $city = $this->normalize($job->location ?? '');
            if ($city !== '' && in_array($city, $cities, true)) {
                $evidence[] = "Location matches: {$job->location}";
                $score += 10;
            }
            if ($score === 0) {
                continue;
            }
            if ($job->min_experience !== null) {
                if ($experience === null || (float) $experience < (float) $job->min_experience) {
                    $gaps[] = "Verify minimum experience: {$job->min_experience} years required.";
                    $score -= 15;
                } else {
                    $evidence[] = "Meets minimum experience: {$job->min_experience} years.";
                    $score += 15;
                }
            }
            $matches[] = $this->jobCard($job) + ['score' => $score, 'evidence' => $evidence, 'gaps' => $gaps];
            usort($matches, fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($a['id'] <=> $b['id']));
            $matches = array_slice($matches, 0, 5);
        }

        return $matches;
    }

    public function jobCard(JobRequirement $job): array
    {
        return [
            'id' => $job->id, 'code' => $job->job_code, 'title' => $job->title,
            'client' => $job->client?->company_name, 'location' => $job->location,
            'url' => route('jobs.show', $job),
        ];
    }

    public function recentActions(): array
    {
        return AuditLog::query()->whereIn('action', [
            'assistant.application_confirmed',
            'assistant.health.incident',
            'assistant.health.recovered',
            'assistant.scheduled_check',
            'assistant.full_check.manual',
        ])->latest('id')->limit(10)->get()->map(fn (AuditLog $log): array => [
            'action' => $log->action,
            'description' => $log->reason ?? 'Candidate placement confirmed by '.$log->user_name.'.',
            'time' => $log->created_at?->timezone(AssistantQueries::TIMEZONE)->format('d M Y, g:i A').' IST',
        ])->all();
    }

    private function normalize(string $value): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}+#.]+/u', ' ', Str::lower($value)) ?? '');
    }
}
