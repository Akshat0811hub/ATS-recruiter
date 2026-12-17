<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\InterviewRecord;
use App\Models\JobRequirement;
use App\Models\ScheduledWhatsAppMessage;
use App\Models\Task;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class AssistantQueries
{
    public const TIMEZONE = 'Asia/Kolkata';

    public function __construct(
        private readonly AdminAssistantService $assistant,
        private readonly AtsHealthMonitor $health,
    ) {}

    public function answer(string $message, ?string $jobCode, ?string $candidateCode, ?int $jobId, array $context): ?array
    {
        $text = Str::lower(Str::ascii($message));
        $placement = preg_match('/\b(add|move|place|attach|assign|upload|analyse|analyze|match|update|change|shift|transfer|dalo|daalo|daal|diyo|kar\s*do|kr\s*de|laga\s*do)\b/', $text);
        $asksToShow = preg_match('/\b(show|list|count|kitne|kitni|kitna|dikhao|dikha|batao|bta|bata|kaun|who|how many|what|which)\b/', $text);
        $topic = match (true) {
            preg_match('/\b(?:what can you|how can you|help|kya.*(?:kar|kr)\s*(?:sakt[aei]|skt[aei]|sakte|skte)|(?:tum|tu|aap).*kya.*(?:karte|krte))\b/i', $text) === 1 => 'help',
            preg_match('/\b(?:hi|hello|hey|namaste|thanks|thank you|shukriya)\b/i', $text) === 1 && str_word_count($text) < 4 => 'greeting',
            (bool) $placement => null,
            preg_match('/\b(?:kya\s+(?:hua|happened)|recent activity|last 24 hours|while i was away|meri absence)\b/', $text) === 1 => 'activity',
            preg_match('/\b(?:brief|briefing|priority|priorities|absence|offline|catch me up|overview|summary|needs attention|dhyan dena|kya hua)\b/', $text) === 1 => 'brief',
            preg_match('/\b(?:whatsapp|wa messages?)\b/', $text) === 1 => 'whatsapp',
            preg_match('/\b(?:health|incidents?|errors?|backup|queue|500|status check|dikkat|server down)\b/', $text) === 1 => 'health',
            preg_match('/\b(?:follow[\s-]*ups?|tasks?|overdue|pending kaam)\b/', $text) === 1 => 'tasks',
            preg_match('/\b(?:round[\s-]*(?:2|two)|2nd[\s-]+round|second[\s-]+round)\b/', $text) === 1
                && ($asksToShow || preg_match('/\b(?:candidates?|status|pipeline|mein|me|mai)\b/', $text)) => 'round_two',
            preg_match('/\b(?:interviews?|calendar)\b/', $text) === 1 => 'interviews',
            $candidateCode && preg_match('/\b(?:status|stage|pipeline|applications?)\b/', $text) => 'candidate',
            preg_match('/\b(?:open|active|live|vacancy|vacancies|khuli)\b.*\bjobs?\b|\bjobs?\b.*\b(?:open|active|live|vacancy|vacancies|khuli)\b/', $text) === 1 => 'jobs',
            ($context['topic'] ?? null) === 'interviews' && preg_match('/^(?:(?:and|aur)\s+)?(?:kal|aaj|parso|yesterday|tomorrow|today|this week|next week|\d{4}-\d{2}-\d{2})\s*[?.!]*$/', $text) === 1 => 'interviews',
            ($context['topic'] ?? null) === 'round_two' && preg_match('/^(?:and|aur)\s+(?:is|iss|this|same)\s+job\b/', $text) === 1 => 'round_two',
            ($context['topic'] ?? null) === 'round_two' && $jobCode && preg_match('/^job-\d{4}-\d+\s*[?.!]*$/i', $text) => 'round_two',
            default => null,
        };

        return match ($topic) {
            'help', 'greeting' => $this->help($topic === 'greeting', $text),
            'activity' => $this->activity(),
            'brief' => $this->brief(),
            'health' => $this->healthReply(),
            'tasks' => $this->tasks($text),
            'interviews' => $this->interviews($text, $jobCode, $jobId, $context),
            'round_two' => $this->roundTwo($this->resolveJob($jobCode, $jobId, $context)),
            'jobs' => $this->jobs(),
            'candidate' => $this->candidate($candidateCode),
            'whatsapp' => $this->whatsapp(),
            default => null,
        };
    }

    public function help(bool $greeting = false, string $text = ''): array
    {
        $hinglish = preg_match('/\b(?:kya|kaam|kar|kr|bhai|namaste|sakta|skta)\b/', $text);
        $message = $hinglish
            ? 'Main ATS records se interviews, pending follow-ups, open jobs aur system health bata sakta hoon. Résumé attach karo toh details nikaal ke matching jobs dikhaunga. Job aur stage select karke candidate placement review kar sakte ho.'
            : 'I can check interviews, follow-ups, open jobs, WhatsApp status and system health. Attach a résumé to extract candidate details and find matching jobs. Select a job and stage to review a placement.';

        return $this->reply(($greeting ? 'Hi! ' : '').$message, ['suggestions' => ['What needs attention?', 'Aaj ke interviews', 'Overdue follow-ups', 'Show open jobs']]);
    }

    public function briefMetrics(Carbon $day): array
    {
        $whatsapp = $this->whatsappMetrics();

        return [
            ['label' => 'Interviews today', 'value' => $this->interviewQuery($day, $day)->count(), 'url' => route('interviews.index', ['date' => $day->toDateString()], false)],
            ['label' => 'Overdue follow-ups', 'value' => $this->overdue($day)->count(), 'url' => route('tasks.index', ['filter' => 'overdue'], false)],
            ['label' => 'Open jobs', 'value' => $this->assistant->openJobs()->count(), 'url' => route('jobs.index', absolute: false)],
            ['label' => 'WhatsApp needs review', 'value' => $whatsapp['failed'] + $whatsapp['due'], 'url' => route('whatsapp.scheduled.index', absolute: false)],
        ];
    }

    private function brief(): array
    {
        $today = Carbon::today(self::TIMEZONE);
        $metrics = $this->briefMetrics($today);

        return $this->reply('Here’s what needs your attention on '.$today->format('j M Y').'.', [
            'metrics' => $metrics,
            'suggestions' => ['Aaj ke interviews', 'Overdue follow-ups', 'WhatsApp status', 'System health'],
        ]);
    }

    private function activity(): array
    {
        $groups = [
            'New candidates' => ['candidate.created'],
            'Pipeline moves' => ['pipeline.stage_transition'],
            'Interviews scheduled or moved' => ['interview.scheduled', 'interview.rescheduled'],
            'New system incidents' => ['assistant.health.incident'],
        ];
        $counts = AuditLog::query()->where('created_at', '>=', now()->subDay())
            ->whereIn('action', array_merge(...array_values($groups)))
            ->selectRaw('action, COUNT(*) AS total')->groupBy('action')->pluck('total', 'action');
        $url = route('admin.audit-logs', absolute: false);
        $metrics = [];
        foreach ($groups as $label => $actions) {
            $metrics[] = ['label' => $label, 'value' => (int) $counts->only($actions)->sum(), 'url' => $url];
        }

        return $this->reply('Here’s what the ATS recorded in the last 24 hours.', [
            'metrics' => $metrics,
            'link' => ['label' => 'Open audit trail', 'url' => $url],
            'suggestions' => ['What needs attention?', 'Aaj ke interviews', 'System health'],
        ]);
    }

    private function healthReply(): array
    {
        $health = $this->health->status();
        $issues = count($health['issues']);

        return $this->reply($issues ? "I found {$issues} health checks that need review. Details are below." : 'The queue, storage and backup checks look clear.', [
            'health' => $health,
            'suggestions' => ['What needs attention?', 'WhatsApp status'],
        ]);
    }

    private function interviews(string $text, ?string $code, ?int $id, array $context): array
    {
        $days = $this->interviewDays($text);
        if ($days === null) {
            return $this->reply('Which day should I check? Try tomorrow, next week or a date like 2026-12-17.', [
                'context' => ['topic' => 'interviews', 'job_code' => $code],
            ]);
        }
        [$from, $until] = $days;

        $followUp = preg_match('/^(?:(?:and|aur)\s+)?(?:kal|aaj|parso|yesterday|tomorrow|today|this week|next week|\d{4}-\d{2}-\d{2})\s*[?.!]*$|\b(?:this|same|is|iss) job\b/', $text);
        $job = $this->resolveJob($code, $id, $followUp && ($context['topic'] ?? null) === 'interviews' ? $context : []);
        if (($code || $id) && ! $job) {
            return $this->reply('I couldn’t find that job. Check the job code and try again.');
        }
        $query = $this->interviewQuery($from, $until)->when($job, fn (Builder $query) => $query->where('job_requirement_id', $job->id));
        $count = $query->count();
        $when = $from->isSameDay($until) ? $from->format('j M Y') : $from->format('j M').' to '.$until->format('j M Y');
        $scope = $job ? ' for '.$job->title : '';

        return $this->reply(($count ? "{$count} scheduled ".Str::plural('interview', $count) : 'No scheduled interviews')."{$scope} on {$when} (IST).".$this->limitNote($count), [
            'context' => ['topic' => 'interviews', 'job_code' => $job?->job_code],
            'records' => $query->with(['candidate:id,full_name', 'jobRequirement:id,title'])
                ->orderBy('interview_date')->orderBy('interview_time')->orderBy('scheduled_at')->limit(10)->get()->map(function (InterviewRecord $interview): array {
                    $time = $interview->interview_time ?: $interview->scheduled_at?->format('H:i');
                    $date = $interview->interview_date ?? $interview->scheduled_at;

                    return [
                        'title' => $interview->candidate?->full_name ?? 'Candidate',
                        'details' => implode(' · ', array_filter([
                            $interview->jobRequirement?->title,
                            $date?->format('j M'),
                            $time ? Carbon::parse($time, self::TIMEZONE)->format('g:i A') : null,
                        ])),
                        'url' => $interview->jobRequirement ? route('jobs.show', $interview->job_requirement_id, false) : route('interviews.index', absolute: false),
                    ];
                }),
            'suggestions' => ['Aur kal?', 'Next week interviews', 'What needs attention?'],
            'link' => ['label' => 'Open interview schedule', 'url' => route('interviews.index', $from->isSameDay($until) ? ['date' => $from->toDateString()] : [], false)],
        ]);
    }

    private function interviewDays(string $text): ?array
    {
        $day = Carbon::today(self::TIMEZONE);
        if (preg_match('/\b(\d{4})-(\d{2})-(\d{2})\b/', $text, $date)) {
            if (! checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
                return null;
            }
            $day = Carbon::parse($date[0], self::TIMEZONE);
        } elseif (preg_match('/\b(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})\b/', $text, $date)) {
            if (! checkdate((int) $date[2], (int) $date[1], (int) $date[3])) {
                return null;
            }
            $day = Carbon::create((int) $date[3], (int) $date[2], (int) $date[1], 0, 0, 0, self::TIMEZONE);
        } elseif (preg_match('/\b(this|next)\s+week\b/', $text, $week)) {
            $start = $day->startOfWeek(Carbon::MONDAY)->addWeeks($week[1] === 'next' ? 1 : 0);

            return [$start, $start->copy()->addDays(6)];
        } elseif (preg_match('/\b(?:yesterday|beete kal|guzre kal)\b|\bkal\b.*\b(?:tha|thi|the|hua|hue)\b/', $text)) {
            $day->subDay();
        } elseif (preg_match('/\b(?:tomorrow|kal)\b/', $text)) {
            $day->addDay();
        } elseif (preg_match('/\b(?:parso|parson)\b/', $text)) {
            $day->addDays(2);
        } elseif (preg_match('/\b(?:monday|tuesday|wednesday|thursday|friday|saturday|sunday|next month|last week)\b/', $text)) {
            return null;
        }

        return [$day, $day];
    }

    private function interviewQuery(Carbon $from, Carbon $until): Builder
    {
        return InterviewRecord::query()->whereIn('status', ['scheduled', 'rescheduled'])
            ->where(fn (Builder $query) => $query
                ->where('interview_date', '>=', $from->toDateString())
                ->where('interview_date', '<', $until->copy()->addDay()->toDateString())
                ->orWhere(fn (Builder $legacy) => $legacy->whereNull('interview_date')
                    ->whereBetween('scheduled_at', [$from->toDateTimeString(), $until->copy()->endOfDay()->toDateTimeString()])));
    }

    private function overdue(Carbon $day): Builder
    {
        return Task::query()->whereDate('due_date', '<', $day->toDateString())->whereIn('status', ['pending', 'in_progress']);
    }

    private function tasks(string $text): array
    {
        $day = Carbon::today(self::TIMEZONE);
        $filter = match (true) {
            preg_match('/\b(?:today|aaj)\b/', $text) === 1 => 'today',
            preg_match('/\b(?:upcoming|future)\b/', $text) === 1 => 'upcoming',
            preg_match('/\b(?:pending|all)\b/', $text) === 1 && ! str_contains($text, 'overdue') => 'pending',
            default => 'overdue',
        };
        $query = match ($filter) {
            'today' => Task::query()->whereDate('due_date', $day->toDateString())->whereIn('status', ['pending', 'in_progress']),
            'upcoming' => Task::query()->whereDate('due_date', '>', $day->toDateString())->whereIn('status', ['pending', 'in_progress']),
            'pending' => Task::query()->whereIn('status', ['pending', 'in_progress']),
            default => $this->overdue($day),
        };
        $period = $filter === 'today' ? 'due today' : $filter;
        $count = $query->count();
        $url = route('tasks.index', ['filter' => $filter], false);
        $label = $filter === 'today' ? 'follow-ups due today' : "{$period} follow-ups";

        return $this->reply($count ? "I found {$count} {$label}.".$this->limitNote($count) : "There are no {$label}.", [
            'records' => $query->with('assignee:id,name')->orderBy('due_date')->orderBy('due_time')->limit(10)->get()->map(fn (Task $task): array => [
                'title' => $task->title,
                'details' => 'Due '.$task->due_date->format('j M').' · '.($task->assignee?->name ?? 'Unassigned'),
                'url' => $url,
            ]),
            'link' => ['label' => 'Open follow-ups', 'url' => $url],
        ]);
    }

    private function whatsappMetrics(): array
    {
        return [
            'scheduled' => ScheduledWhatsAppMessage::query()->where('status', 'scheduled')->count(),
            'due' => ScheduledWhatsAppMessage::query()->where('status', 'scheduled')->where('send_at', '<=', now())->count(),
            'failed' => ScheduledWhatsAppMessage::query()->whereIn('status', ['failed', 'unknown'])->count(),
        ];
    }

    private function whatsapp(): array
    {
        $counts = $this->whatsappMetrics();
        $url = route('whatsapp.scheduled.index', absolute: false);

        return $this->reply('Here’s the current WhatsApp sending queue.', [
            'metrics' => [
                ['label' => 'Scheduled', 'value' => $counts['scheduled'], 'url' => $url],
                ['label' => 'Due, awaiting send', 'value' => $counts['due'], 'url' => $url],
                ['label' => 'Failed or unconfirmed', 'value' => $counts['failed'], 'url' => $url],
            ],
            'link' => ['label' => 'Open scheduled WhatsApp', 'url' => $url],
        ]);
    }

    private function jobs(): array
    {
        $query = $this->assistant->openJobs();
        $count = $query->count();

        return $this->reply($count ? "{$count} open ".Str::plural('job', $count).' with vacancies.'.$this->limitNote($count, 'most recent') : 'There are no open jobs with vacancies.', [
            'records' => $query->latest('id')->limit(10)->get()->map(fn (JobRequirement $job): array => [
                'title' => $job->title,
                'details' => $job->job_code.' · '.($job->location ?: 'Location pending'),
                'url' => route('jobs.show', $job, false),
            ]),
            'link' => ['label' => 'Open job list', 'url' => route('jobs.index', absolute: false)],
            'suggestions' => ['Who is in Round 2?', 'What needs attention?'],
        ]);
    }

    private function resolveJob(?string $code, ?int $id, array $context): ?JobRequirement
    {
        $jobs = RecruitmentAccess::query(JobRequirement::class);
        if ($code !== null) {
            return $jobs->where('job_code', $code)->first();
        }

        return $id ? $jobs->find($id) : (isset($context['job_code']) ? $jobs->where('job_code', $context['job_code'])->first() : null);
    }

    private function roundTwo(?JobRequirement $job): array
    {
        if (! $job) {
            return $this->reply('Which job should I check? Send the job code or open the job list.', ['context' => ['topic' => 'round_two'], 'suggestions' => ['Show open jobs']]);
        }
        $query = CandidateApplication::query()->where('job_requirement_id', $job->id)->where('is_active', true)
            ->whereIn('pipeline_stage', ['interview_in_progress', 'selected', 'offer_released', 'offer_accepted', 'joining_pending'])
            ->where(fn (Builder $query) => $query->whereNull('job_status_details->in_column')->orWhere('job_status_details->in_column', false));
        $count = $query->count();

        return $this->reply("{$count} ".Str::plural('candidate', $count)." in Round 2 for {$job->title}.".$this->limitNote($count, 'most recent'), [
            'context' => ['topic' => 'round_two', 'job_code' => $job->job_code],
            'records' => $query->with('candidate:id,full_name')->latest('id')->limit(10)->get()->map(fn (CandidateApplication $application): array => [
                'title' => $application->candidate?->full_name ?? 'Candidate',
                'details' => $application->stageLabel(),
                'url' => route('candidates.show', $application->candidate_id, false),
            ]),
            'link' => ['label' => 'Open job tracker', 'url' => route('jobs.show', $job, false)],
            'suggestions' => ['Interviews for '.$job->job_code],
        ]);
    }

    private function candidate(string $code): array
    {
        $person = RecruitmentAccess::query(Candidate::class)->where('candidate_code', $code)->first();
        if (! $person) {
            return $this->reply('I couldn’t find that candidate code. Check the code and try again.');
        }
        $query = CandidateApplication::query()->where('candidate_id', $person->id)->where('is_active', true);
        $count = $query->count();

        return $this->reply("{$person->full_name} has {$count} active ".Str::plural('application', $count).'.'.$this->limitNote($count, 'most recent'), [
            'records' => $query->with('jobRequirement:id,title,job_code')->latest('id')->limit(10)->get()->map(fn (CandidateApplication $application): array => [
                'title' => $application->jobRequirement?->title ?? 'Job application',
                'details' => $application->stageLabel(),
                'url' => route('jobs.show', $application->job_requirement_id, false),
            ]),
            'link' => ['label' => 'Open candidate profile', 'url' => route('candidates.show', $person, false)],
        ]);
    }

    private function limitNote(int $count, string $order = 'first'): string
    {
        return $count > 10 ? " Showing the {$order} 10." : '';
    }

    private function reply(string $message, array $details = []): array
    {
        return ['message' => $message, 'read_only' => true, ...$details];
    }
}
