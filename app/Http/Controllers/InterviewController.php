<?php

namespace App\Http\Controllers;

use App\Models\AtsNotification;
use App\Models\CandidateApplication;
use App\Models\Client;
use App\Models\EmailLog;
use App\Models\InterviewAttempt;
use App\Models\InterviewFeedback;
use App\Models\InterviewRecord;
use App\Models\InterviewRoundDefinition;
use App\Models\JobRequirement;
use App\Models\ScheduledWhatsAppMessage;
use App\Models\SystemSetting;
use App\Services\AuditService;
use App\Services\EmailService;
use App\Services\PipelineService;
use App\Services\RecruitmentAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class InterviewController extends Controller
{
    public function __construct(
        private readonly PipelineService $pipelineService,
        private readonly EmailService $emailService
    ) {}

    public function index(Request $request)
    {
        $query = RecruitmentAccess::query(InterviewRecord::class)->with([
            'candidate',
            'jobRequirement',
            'client',
            'candidateApplication',
            'attempts',
            'feedbackEntries',
        ]);

        if ($date = $request->query('date')) {
            $query->whereDate('interview_date', $date);
        }
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($clientId = $request->query('client_id')) {
            $query->where('client_id', $clientId);
        }
        if ($jobId = $request->query('job_id')) {
            $query->where('job_requirement_id', $jobId);
        }

        $interviews = $query->orderByDesc('interview_date')->orderBy('round_number')->paginate(25)->withQueryString();
        $clients = RecruitmentAccess::query(Client::class)->orderBy('company_name')->get();
        $jobs = RecruitmentAccess::query(JobRequirement::class)->with('interviewRoundDefinitions')->orderByDesc('id')->get();
        $eligibleApplications = RecruitmentAccess::query(CandidateApplication::class)->with(['candidate', 'jobRequirement.client', 'jobRequirement.interviewRoundDefinitions', 'interviewRecords'])
            ->whereIn('pipeline_stage', ['submitted', 'client_shortlisted', 'interview_scheduled', 'interview_in_progress'])
            ->orderByDesc('id')
            ->get();

        return view('interviews.index', compact('interviews', 'clients', 'jobs', 'eligibleApplications'));
    }

    public function scheduleRound(Request $request, CandidateApplication $application)
    {
        $data = $request->validate([
            'round_number' => ['nullable', 'integer', 'min:1', 'max:50'],
            'round_name' => ['nullable', 'string', 'max:150'],
            'interviewer_name' => ['nullable', 'string', 'max:150'],
            'interviewer_email' => ['nullable', 'email', 'max:180'],
            'interview_date' => ['required', 'date'],
            'interview_time' => ['required', 'string', 'regex:/^\d{1,2}:\d{2}(:\d{2})?$/'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'duration_minutes' => ['nullable', 'integer', 'min:10', 'max:480'],
            'mode' => ['nullable', 'in:telephonic,video,face_to_face,technical_assessment,online_assessment'],
            'meeting_link' => ['nullable', 'string', 'max:500'],
            'physical_location' => ['nullable', 'string', 'max:300'],
            'candidate_availability' => ['nullable', 'string', 'max:255'],
            'client_availability' => ['nullable', 'string', 'max:255'],
            'candidate_confirmed' => ['nullable', 'boolean'],
            'client_confirmed' => ['nullable', 'boolean'],
            'interview_instructions' => ['nullable', 'string'],
            'recruiter_remarks' => ['nullable', 'string'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'reschedule_reason' => ['nullable', 'string', 'max:255'],
            'notify_candidate' => ['nullable', 'boolean'],
            'to_email' => ['nullable', 'string', 'max:300'],
            'cc_emails' => ['nullable', 'string', 'max:500'],
            'email_subject' => ['nullable', 'string', 'max:255'],
            'email_body' => ['nullable', 'string', 'max:10000'],
        ], [
            'interview_date.required' => 'Please select a schedule date from the calendar.',
            'interview_time.required' => 'Please select an interview time slot.',
        ]);

        $roundNumber = (int) ($data['round_number'] ?? max(1, (int) $application->current_interview_round ?: 1));
        $data['interviewer_name'] = trim((string) ($data['interviewer_name'] ?? '')) ?: (Auth::user()?->name ?? 'Hiring Panel');
        $data['duration_minutes'] = (int) ($data['duration_minutes'] ?? 45);
        $data['mode'] = (string) ($data['mode'] ?? 'video');
        $data['recruiter_remarks'] = trim((string) ($data['recruiter_remarks'] ?? $data['comment'] ?? '')) ?: null;

        // Verify candidate has not failed an earlier round without authorised override
        $failedEarlierRound = $application->interviewRecords()
            ->where('round_number', '<', $roundNumber)
            ->where('status', 'failed')
            ->where('is_overridden', false)
            ->first();

        if ($failedEarlierRound) {
            return back()->withErrors([
                'interview_progression' => "Unauthorised progression blocked: Candidate failed Round {$failedEarlierRound->round_number} ({$failedEarlierRound->round_name}). An authorised override with mandatory reason is required before scheduling Round {$roundNumber}.",
            ]);
        }

        $scheduledAt = Carbon::parse($data['interview_date'].' '.$data['interview_time']);
        $newStart = $scheduledAt->copy();
        $newEnd = $scheduledAt->copy()->addMinutes(max(10, (int) $data['duration_minutes']));

        $hasOverlap = static function (InterviewRecord $existing) use ($newStart, $newEnd): bool {
            $exStart = $existing->scheduled_at
                ? $existing->scheduled_at->copy()
                : Carbon::parse($existing->interview_date->toDateString().' '.$existing->interview_time);
            $exEnd = $exStart->copy()->addMinutes(max(10, (int) ($existing->duration_minutes ?: 45)));

            return $exStart->lt($newEnd) && $exEnd->gt($newStart);
        };

        // 1. Overlapping duration conflict check for Candidate across all active scheduled interviews
        $sameDayCandidateInterviews = InterviewRecord::where('candidate_id', $application->candidate_id)
            ->where(function ($q) use ($application, $roundNumber) {
                $q->where('candidate_application_id', '!=', $application->id)
                    ->orWhere('round_number', '!=', $roundNumber);
            })
            ->whereDate('interview_date', $data['interview_date'])
            ->whereIn('status', ['scheduled', 'rescheduled'])
            ->get(['id', 'interview_date', 'interview_time', 'scheduled_at', 'duration_minutes', 'round_name']);

        $candidateConflict = $sameDayCandidateInterviews->first($hasOverlap);
        if ($candidateConflict) {
            return back()->withErrors([
                'conflict' => "Schedule conflict detected: {$application->candidate?->full_name} already has an overlapping interview ({$candidateConflict->round_name}) on {$data['interview_date']} at {$candidateConflict->interview_time}.",
            ]);
        }

        // 2. Overlapping duration conflict check for Interviewer (by interviewer email or explicit interviewer name)
        $interviewerEmail = strtolower(trim((string) ($data['interviewer_email'] ?? '')));
        $interviewerName = trim((string) ($data['interviewer_name'] ?? ''));
        $isGenericInterviewer = in_array(strtolower($interviewerName), ['', 'hiring panel', 'hr', 'panel', 'client'], true);

        if ($interviewerEmail !== '' || ! $isGenericInterviewer) {
            $sameDayInterviewerInterviews = InterviewRecord::query()
                ->where(function ($q) use ($application, $roundNumber) {
                    $q->where('candidate_application_id', '!=', $application->id)
                        ->orWhere('round_number', '!=', $roundNumber);
                })
                ->whereDate('interview_date', $data['interview_date'])
                ->whereIn('status', ['scheduled', 'rescheduled'])
                ->where(function ($q) use ($interviewerEmail, $interviewerName, $isGenericInterviewer) {
                    if ($interviewerEmail !== '') {
                        $q->whereRaw('LOWER(interviewer_email) = ?', [$interviewerEmail]);
                    }
                    if (! $isGenericInterviewer) {
                        $method = $interviewerEmail !== '' ? 'orWhereRaw' : 'whereRaw';
                        $q->{$method}('LOWER(interviewer_name) = ?', [strtolower($interviewerName)]);
                    }
                })
                ->get(['id', 'interview_date', 'interview_time', 'scheduled_at', 'duration_minutes', 'interviewer_name']);

            $interviewerConflict = $sameDayInterviewerInterviews->first($hasOverlap);
            if ($interviewerConflict) {
                return back()->withErrors([
                    'conflict' => "Interviewer conflict detected: {$interviewerConflict->interviewer_name} already has an overlapping interview on {$data['interview_date']} at {$interviewerConflict->interview_time}.",
                ]);
            }
        }

        return DB::transaction(function () use ($request, $application, $data, $roundNumber, $scheduledAt) {
            $roundDef = InterviewRoundDefinition::where('job_requirement_id', $application->job_requirement_id)
                ->where('round_number', $roundNumber)
                ->first();

            $roundName = ($data['round_name'] ?? null) ?: ($roundDef?->round_name ?? "Round {$roundNumber}: Interview");

            $existingRecord = InterviewRecord::where('candidate_application_id', $application->id)
                ->where('round_number', $roundNumber)
                ->lockForUpdate()
                ->first();

            $isReschedule = $existingRecord !== null;
            $attemptCount = $isReschedule ? ($existingRecord->attempts_count + 1) : 1;

            $interview = InterviewRecord::updateOrCreate(
                [
                    'candidate_application_id' => $application->id,
                    'round_number' => $roundNumber,
                ],
                [
                    'job_requirement_id' => $application->job_requirement_id,
                    'client_id' => $application->client_id,
                    'candidate_id' => $application->candidate_id,
                    'interview_round_definition_id' => $roundDef?->id,
                    'round_name' => $roundName,
                    'interviewer_name' => $data['interviewer_name'],
                    'interviewer_email' => $data['interviewer_email'] ?? null,
                    'interview_date' => $data['interview_date'],
                    'interview_time' => $data['interview_time'],
                    'scheduled_at' => $scheduledAt,
                    'timezone' => $data['timezone'] ?? 'Asia/Kolkata',
                    'duration_minutes' => $data['duration_minutes'],
                    'mode' => $data['mode'],
                    'meeting_link' => $data['meeting_link'] ?? null,
                    'physical_location' => $data['physical_location'] ?? null,
                    'candidate_availability' => $data['candidate_availability'] ?? null,
                    'client_availability' => $data['client_availability'] ?? null,
                    'candidate_confirmed' => $request->boolean('candidate_confirmed', true),
                    'client_confirmed' => $request->boolean('client_confirmed', true),
                    'interview_instructions' => $data['interview_instructions'] ?? null,
                    'recruiter_remarks' => $data['recruiter_remarks'] ?? null,
                    'status' => $isReschedule ? 'rescheduled' : 'scheduled',
                    'attempts_count' => $attemptCount,
                    'scheduled_by' => Auth::id(),
                ]
            );

            InterviewAttempt::create([
                'interview_record_id' => $interview->id,
                'attempt_number' => $attemptCount,
                'scheduled_at' => $scheduledAt,
                'timezone' => $interview->timezone,
                'mode' => $interview->mode,
                'interviewer_name' => $interview->interviewer_name,
                'status' => $isReschedule ? 'rescheduled' : 'scheduled',
                'reason' => $data['reschedule_reason'] ?? ($isReschedule ? 'Rescheduled interview slot' : 'Initial interview schedule'),
                'remarks' => $data['recruiter_remarks'] ?? null,
                'recorded_by' => Auth::id(),
            ]);

            $application->update([
                'current_interview_round' => max((int) $application->current_interview_round, $roundNumber),
            ]);

            $targetStage = $roundNumber > 1 ? 'interview_in_progress' : 'interview_scheduled';
            if (! in_array($application->pipeline_stage, ['selected', 'offer_released', 'offer_accepted', 'joining_pending', 'joined'], true)) {
                $this->pipelineService->transitionStage(
                    $application,
                    $targetStage,
                    ($isReschedule ? 'Rescheduled ' : 'Scheduled ').$roundName
                );
            }

            if ($isReschedule) {
                ScheduledWhatsAppMessage::where('candidate_application_id', $application->id)
                    ->where('status', 'scheduled')
                    ->whereNotNull('interview_at')
                    ->update([
                        'status' => 'cancelled',
                        'status_detail' => "Cancelled automatically because {$roundName} was rescheduled to {$data['interview_date']} {$data['interview_time']}.",
                    ]);
            }

            if ($application->jobRequirement?->status === 'sourcing_in_progress') {
                $application->jobRequirement->update(['status' => 'interview_in_progress']);
            }

            $mailNote = '';
            $notifyCandidate = $request->has('email_subject') || $request->has('email_body')
                ? $request->boolean('notify_candidate', true)
                : true;

            if ($notifyCandidate && ($request->filled('email_subject') || $request->filled('email_body'))) {
                $mailNote = $this->sendCustomScheduleEmail($application, $interview, $scheduledAt, $data);
            } elseif ($notifyCandidate && $application->candidate?->email) {
                $this->emailService->sendTemplatedEmail(
                    $isReschedule ? 'interview_rescheduling' : 'interview_invitation',
                    $application->candidate->email,
                    $application->candidate->full_name,
                    [
                        'candidate_name' => $application->candidate->full_name,
                        'round_name' => $roundName,
                        'job_title' => $application->jobRequirement?->title ?? '',
                        'client_name' => $application->client?->company_name ?? '',
                        'interview_date' => $data['interview_date'],
                        'interview_time' => $data['interview_time'],
                        'mode' => InterviewRecord::MODES[$data['mode']] ?? $data['mode'],
                    ],
                    $interview
                );
            }

            AuditService::log(
                $isReschedule ? 'interview.rescheduled' : 'interview.scheduled',
                $interview,
                $interview->id,
                null,
                [
                    'round_number' => $roundNumber,
                    'round_name' => $roundName,
                    'attempt_number' => $attemptCount,
                    'scheduled_at' => $scheduledAt->toIso8601String(),
                ]
            );

            $slotLabel = $scheduledAt->format('d M Y, g:i A');

            return back()->with('success', ($isReschedule ? 'Rescheduled ' : 'Scheduled ')."{$roundName} for {$application->candidate?->full_name} on {$slotLabel}.{$mailNote}");
        });
    }

    /** @param  array<string, mixed>  $data */
    private function sendCustomScheduleEmail(
        CandidateApplication $application,
        InterviewRecord $interview,
        Carbon $scheduledAt,
        array $data
    ): string {
        $parseEmails = fn (?string $raw): array => collect(preg_split('/[\s,;]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY))
            ->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values()
            ->all();

        $toList = $parseEmails($data['to_email'] ?? $application->candidate?->email ?? '');
        if ($toList === []) {
            return ' (No candidate email address found — interview saved without email.)';
        }
        $ccList = $parseEmails($data['cc_emails'] ?? '');

        $scheduleDatetime = $scheduledAt->format('d M Y, g:i A').' IST';
        $replacements = [
            'candidate_name' => (string) ($application->candidate?->full_name ?? 'Candidate'),
            'schedule_datetime' => $scheduleDatetime,
            'job_title' => (string) ($application->jobRequirement?->title ?? ''),
            'client_name' => (string) ($application->client?->company_name ?? ''),
            'round_name' => (string) ($interview->round_name ?? 'Interview'),
            'meeting_link' => (string) ($interview->meeting_link ?? ''),
        ];

        $render = fn (string $tpl): string => (string) preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/',
            fn (array $m): string => $replacements[$m[1]] ?? $m[0],
            $tpl
        );

        $subject = $render((string) ($data['email_subject'] ?: 'Interview Invitation - {{schedule_datetime}}'));
        $bodyText = $render((string) ($data['email_body'] ?: "Dear {{candidate_name}},\n\nInterview Details:\nDate: {{schedule_datetime}}\n\nBest Regards,\nTeam orbitouch outsourcing private limited"));
        if (! empty($interview->meeting_link) && ! str_contains($bodyText, $interview->meeting_link)) {
            $bodyText .= "\n\nMeeting Link: ".$interview->meeting_link;
        }
        $htmlEmail = '<div style="font-family:Arial,sans-serif;font-size:13px;color:#0f172a;line-height:1.6;">'.nl2br(e($bodyText)).'</div>';

        $fixedFromEmail = 'orbitouch.neetu@gmail.com';
        $fromName = (string) (SystemSetting::getValue('smtp_from_name', 'OrbiTouch HR') ?: 'OrbiTouch HR');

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

        if (
            (str_ends_with(strtolower($smtpUser), '@orbitouch-hr.com') || str_ends_with(strtolower($smtpUser), '@gmail.com'))
            && in_array(strtolower($smtpHost), ['', '127.0.0.1', 'localhost', 'smtp.hostinger.com'], true)
        ) {
            $smtpHost = 'smtp.gmail.com';
            $smtpPort = 465;
            $smtpScheme = 'smtps';
        }

        if ($smtpPort === 465) {
            $smtpScheme = 'smtps';
        } elseif ($smtpPort === 587) {
            $smtpScheme = 'smtp';
        }

        $useLiveSmtp = $smtpHost !== ''
            && ! in_array(strtolower($smtpHost), ['127.0.0.1', 'localhost'], true)
            && $smtpUser !== ''
            && $smtpPass !== '';

        $status = 'sent';
        $errorMsg = null;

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
            app('mail.manager')->forgetMailers();
        }

        try {
            $mailer = $useLiveSmtp ? 'smtp' : config('mail.default');
            Mail::mailer($mailer)->html($htmlEmail, function ($message) use ($toList, $ccList, $subject, $fixedFromEmail, $fromName) {
                $message->from($fixedFromEmail, $fromName)
                    ->to($toList)
                    ->subject($subject);
                if (! empty($ccList)) {
                    $message->cc($ccList);
                }
            });
        } catch (\Throwable $e) {
            $status = 'failed';
            $errorMsg = $e->getMessage();
        }

        EmailLog::create([
            'template_slug' => 'interview_invitation',
            'recipient_email' => Str::limit(implode(', ', $toList), 180, ''),
            'recipient_name' => Str::limit((string) ($application->candidate?->full_name ?? ''), 150, ''),
            'subject' => Str::limit($subject, 255, ''),
            'body_preview' => Str::limit(strip_tags($bodyText), 500, ''),
            'delivery_status' => $status,
            'smtp_response' => $errorMsg,
            'related_type' => InterviewRecord::class,
            'related_id' => $interview->id,
            'triggered_by' => Auth::id(),
            'sent_at' => now(),
        ]);

        return $status === 'sent'
            ? ' Interview invite email sent to '.implode(', ', $toList).'.'
            : ' (Interview scheduled, but email delivery failed: '.$errorMsg.')';
    }

    public function recordRoundResult(Request $request, InterviewRecord $interview)
    {
        $user = Auth::user();
        if ($user->isClient() && (int) $interview->client_id !== (int) $user->client_id) {
            abort(403, 'Unauthorised client organisation.');
        }

        $data = $request->validate([
            'status' => ['required', 'in:completed,passed,failed,on_hold,no_show,cancelled'],
            'technical_score' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'communication_score' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'role_fit_score' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'score' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'feedback_summary' => ['required', 'string', 'max:4000'],
            'strengths' => ['nullable', 'string', 'max:2000'],
            'areas_of_concern' => ['nullable', 'string', 'max:2000'],
            'next_action' => ['nullable', 'string', 'max:150'],
        ]);

        return DB::transaction(function () use ($user, $interview, $data) {
            $oldStatus = $interview->status;
            $result = in_array($data['status'], ['passed', 'failed', 'on_hold'], true) ? $data['status'] : 'pending';

            $interview->update([
                'status' => $data['status'],
                'result' => $result,
                'score' => $data['score'] ?? null,
                'feedback_summary' => $data['feedback_summary'],
                'next_action' => $data['next_action'] ?? null,
            ]);

            InterviewFeedback::create([
                'interview_record_id' => $interview->id,
                'submitted_by' => $user->id,
                'evaluator_name' => $interview->interviewer_name ?: $user->name,
                'technical_score' => $data['technical_score'] ?? null,
                'communication_score' => $data['communication_score'] ?? null,
                'role_fit_score' => $data['role_fit_score'] ?? null,
                'overall_score' => $data['score'] ?? null,
                'result' => $result,
                'strengths' => $data['strengths'] ?? null,
                'areas_of_concern' => $data['areas_of_concern'] ?? null,
                'remarks' => $data['feedback_summary'],
            ]);

            $app = $interview->candidateApplication;
            if (in_array($data['status'], ['cancelled', 'no_show', 'failed'], true)) {
                ScheduledWhatsAppMessage::where('candidate_application_id', $interview->candidate_application_id)
                    ->where('status', 'scheduled')
                    ->whereNotNull('interview_at')
                    ->update([
                        'status' => 'cancelled',
                        'status_detail' => "Cancelled automatically because {$interview->round_name} was marked {$data['status']}.",
                    ]);
            }
            if ($app) {
                if ($data['status'] === 'failed') {
                    // Retain all earlier round information; mark application as rejected unless overridden later
                    $this->pipelineService->transitionStage(
                        $app,
                        'rejected',
                        "Failed {$interview->round_name}: {$data['feedback_summary']}",
                        removeOnReject: false
                    );
                } elseif ($data['status'] === 'passed') {
                    $totalConfiguredRounds = (int) ($app->jobRequirement?->interview_rounds_count ?? 1);
                    $passedCount = $app->interviewRecords()->whereIn('status', ['passed', 'skipped_with_authorisation'])->count();

                    if ($interview->round_number >= $totalConfiguredRounds && $passedCount >= $totalConfiguredRounds) {
                        $this->pipelineService->transitionStage(
                            $app,
                            'selected',
                            "Passed final interview round ({$interview->round_name})"
                        );
                    } else {
                        $this->pipelineService->transitionStage(
                            $app,
                            'interview_in_progress',
                            "Passed {$interview->round_name}"
                        );
                    }
                }
            }

            if ($app?->recruiter_id) {
                AtsNotification::sendToUser(
                    $app->recruiter_id,
                    "Interview Result: {$interview->round_name} — ".strtoupper($data['status']),
                    "{$interview->candidate?->full_name} marked as [{$data['status']}] in {$interview->round_name}.",
                    'interview_result',
                    "/interviews?job_id={$interview->job_requirement_id}"
                );
            }

            AuditService::log(
                'interview.result_recorded',
                $interview,
                $interview->id,
                ['status' => $oldStatus],
                ['status' => $data['status'], 'score' => $data['score'] ?? null],
                $data['feedback_summary']
            );

            return back()->with('success', "Recorded result [{$data['status']}] for {$interview->round_name}.");
        });
    }

    /**
     * Allow authorised Super Admin / Manager override of a failed or skipped interview round
     * with mandatory reason and immutable audit history.
     */
    public function overrideRound(Request $request, InterviewRecord $interview)
    {
        $data = $request->validate([
            'override_reason' => ['required', 'string', 'min:10', 'max:1000'],
            'new_status' => ['nullable', 'in:passed,skipped_with_authorisation'],
        ]);

        return DB::transaction(function () use ($interview, $data) {
            $oldStatus = $interview->status;
            $newStatus = $data['new_status'] ?? 'skipped_with_authorisation';

            $interview->update([
                'status' => $newStatus,
                'result' => 'passed',
                'is_overridden' => true,
                'override_by' => Auth::id(),
                'override_reason' => $data['override_reason'],
            ]);

            $app = $interview->candidateApplication;
            if ($app && $app->pipeline_stage === 'rejected') {
                $this->pipelineService->transitionStage(
                    $app,
                    'interview_in_progress',
                    "Authorised override on {$interview->round_name}: {$data['override_reason']}",
                    null,
                    true
                );
            }

            AuditService::log(
                'interview.authorised_override',
                $interview,
                $interview->id,
                ['status' => $oldStatus, 'is_overridden' => false],
                ['status' => $newStatus, 'is_overridden' => true, 'override_reason' => $data['override_reason']],
                $data['override_reason']
            );

            return back()->with('success', "Authorised override applied to {$interview->round_name} with audit history.");
        });
    }
}
