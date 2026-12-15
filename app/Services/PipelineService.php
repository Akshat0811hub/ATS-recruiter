<?php

namespace App\Services;

use App\Models\AtsNotification;
use App\Models\CallLog;
use App\Models\CandidateApplication;
use App\Models\CandidateNote;
use App\Models\CommunicationRecord;
use App\Models\StatusHistory;
use App\Models\Task;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PipelineService
{
    /**
     * Transition a candidate application to a new pipeline stage within a database transaction.
     * Enforces optimistic locking, failed-round blocks, status history, and automatic follow-up tasks.
     */
    public function transitionStage(
        CandidateApplication $application,
        string $targetStage,
        ?string $reason = null,
        ?int $expectedLockVersion = null,
        bool $allowAuthorisedOverride = false,
        bool $leaveJobStatus = false,
        bool $removeOnReject = true
    ): CandidateApplication {
        $validStages = array_keys(CandidateApplication::allStages());
        if (! in_array($targetStage, $validStages, true)) {
            throw new RuntimeException("Invalid pipeline stage [{$targetStage}].");
        }

        return DB::transaction(function () use ($application, $targetStage, $reason, $expectedLockVersion, $allowAuthorisedOverride, $leaveJobStatus, $removeOnReject) {
            $lockedApp = CandidateApplication::with(['candidate', 'jobRequirement', 'joiningRecord'])->lockForUpdate()->findOrFail($application->id);

            if ($expectedLockVersion !== null && (int) $lockedApp->lock_version !== $expectedLockVersion) {
                throw new RuntimeException('Conflicting update detected: Another user updated this application. Please refresh and review.');
            }

            // Block progression to selected/offer/joining if any interview round has failed without authorised override
            $postInterviewStages = ['selected', 'offer_released', 'offer_accepted', 'joining_pending', 'joined'];
            if (in_array($targetStage, $postInterviewStages, true) && ! $allowAuthorisedOverride) {
                $hasUnoverriddenFailedRound = $lockedApp->interviewRecords()
                    ->where('status', 'failed')
                    ->where('is_overridden', false)
                    ->exists();

                if ($hasUnoverriddenFailedRound) {
                    throw new RuntimeException('Cannot progress candidate past failed interview round without an authorised override and mandatory audit reason.');
                }
            }

            $previousStage = $lockedApp->pipeline_stage;

            if ($removeOnReject && in_array($targetStage, ['rejected', 'internal_rejected', 'client_rejected'], true)) {
                return $this->removeRejectedApplicationFromJob($lockedApp, $previousStage, $reason);
            }
            $inactiveStages = array_keys(CandidateApplication::ALTERNATIVE_STATES);
            $jobStatus = $lockedApp->job_status_details;
            if ($leaveJobStatus && $jobStatus !== null) {
                $jobStatus['in_column'] = false;
            }

            $lockedApp->update([
                'job_status_details' => $jobStatus,
                'pipeline_stage' => $targetStage,
                'stage_updated_at' => now(),
                'is_active' => ! in_array($targetStage, $inactiveStages, true),
                'rejection_reason' => $targetStage === 'rejected' ? ($reason ?? $lockedApp->rejection_reason) : $lockedApp->rejection_reason,
                'dropout_reason' => in_array($targetStage, ['dropped_out', 'did_not_join', 'not_interested'], true) ? ($reason ?? $lockedApp->dropout_reason) : $lockedApp->dropout_reason,
                'stage_remarks' => $reason ?? $lockedApp->stage_remarks,
                'lock_version' => $lockedApp->lock_version + 1,
            ]);

            if ($previousStage === 'joined' && ! in_array($targetStage, ['joined', 'resigned'], true)) {
                $joiningRecord = $lockedApp->joiningRecord;
                if ($joiningRecord && in_array($joiningRecord->status, ['joined', 'placement_completed'], true)) {
                    $joiningRecord->update([
                        'status' => 'joining_pending',
                        'vacancy_counted' => false,
                    ]);
                    $lockedApp->jobRequirement?->recalculateVacancies();
                }
            }

            $highestActiveStage = $this->resolveHighestCandidateStage($lockedApp->candidate_id, $targetStage);
            $lockedApp->candidate()->update([
                'current_stage' => $highestActiveStage,
            ]);

            AuditService::recordStatusTransition(
                $lockedApp,
                $previousStage,
                $targetStage,
                $reason ?? "Pipeline stage moved from {$previousStage} to {$targetStage}"
            );

            AuditService::recordActivity(
                $lockedApp->candidate,
                'stage_changed',
                "Application {$lockedApp->application_code} moved to ".CandidateApplication::allStages()[$targetStage],
                $reason,
                in_array($targetStage, ['submitted', 'client_shortlisted', 'interview_scheduled', 'selected', 'offer_released', 'offer_accepted', 'joined'], true)
            );

            AuditService::log(
                'pipeline.stage_transition',
                $lockedApp,
                $lockedApp->id,
                ['pipeline_stage' => $previousStage],
                ['pipeline_stage' => $targetStage],
                $reason
            );

            $this->generateAutomatedFollowUpTask($lockedApp, $targetStage);

            if ($lockedApp->recruiter_id && $lockedApp->recruiter_id !== Auth::id()) {
                AtsNotification::sendToUser(
                    $lockedApp->recruiter_id,
                    'Candidate Stage Updated',
                    "{$lockedApp->candidate?->full_name} moved to ".CandidateApplication::allStages()[$targetStage]." for {$lockedApp->jobRequirement?->title}.",
                    'pipeline_update',
                    "/candidates/{$lockedApp->candidate_id}"
                );
            }

            return $lockedApp->fresh();
        });
    }

    /**
     * Permanently remove a rejected candidate's data for a specific job while preserving
     * the candidate's ATS Talent Pool profile and all applications on other jobs.
     */
    public function removeRejectedApplicationFromJob(
        CandidateApplication $lockedApp,
        ?string $previousStage = null,
        ?string $reason = null
    ): CandidateApplication {
        $candidate = $lockedApp->candidate;
        $job = $lockedApp->jobRequirement;
        $appId = $lockedApp->id;
        $appCode = $lockedApp->application_code;
        $candidateId = $lockedApp->candidate_id;
        $jobId = $lockedApp->job_requirement_id;
        $recruiterId = $lockedApp->recruiter_id;
        $previousStage ??= $lockedApp->pipeline_stage;
        $hadCountedJoining = $previousStage === 'joined'
            || ($lockedApp->joiningRecord && in_array($lockedApp->joiningRecord->status, ['joined', 'placement_completed'], true));

        // Preserve recruiter ownership on the master ATS candidate record so the candidate stays visible in Talent Pool
        if ($candidate && $candidate->assigned_recruiter_id === null && $recruiterId) {
            $candidate->update(['assigned_recruiter_id' => $recruiterId]);
        }

        // Remove all job-scoped records linked to this candidate application (never touches candidate profile/resumes/other jobs)
        StatusHistory::where('trackable_type', CandidateApplication::class)
            ->where('trackable_id', $appId)
            ->delete();

        CallLog::where('candidate_application_id', $appId)
            ->orWhere(function ($query) use ($candidateId, $jobId): void {
                $query->where('candidate_id', $candidateId)
                    ->where('job_requirement_id', $jobId);
            })
            ->delete();

        Task::where('candidate_application_id', $appId)
            ->orWhere(function ($query) use ($candidateId, $jobId): void {
                $query->where('candidate_id', $candidateId)
                    ->where('job_requirement_id', $jobId);
            })
            ->delete();

        CandidateNote::where('candidate_id', $candidateId)
            ->where('job_requirement_id', $jobId)
            ->delete();

        CommunicationRecord::where('candidate_id', $candidateId)
            ->where('job_requirement_id', $jobId)
            ->delete();

        // Force-delete the application row so FK cascades clean up screening_records, client_submissions,
        // interview_records, offers, joining_records, placements, and scheduled_whatsapp_messages for this job only
        $lockedApp->forceDelete();

        if ($candidate) {
            $highestActiveStage = $this->resolveHighestCandidateStage($candidateId, 'sourced');
            $candidate->update([
                'current_stage' => $highestActiveStage,
            ]);

            $jobLabel = $job ? "{$job->title} ({$job->job_code})" : "Job #{$jobId}";
            AuditService::recordActivity(
                $candidate,
                'rejected_from_job',
                "Rejected and removed from {$jobLabel}",
                $reason ?? "Application {$appCode} rejected and deleted from job while keeping candidate in ATS."
            );
        }

        if ($hadCountedJoining && $job) {
            $job->recalculateVacancies();
        }

        AuditService::log(
            'pipeline.rejected_removed_from_job',
            CandidateApplication::class,
            $appId,
            [
                'application_code' => $appCode,
                'candidate_id' => $candidateId,
                'job_requirement_id' => $jobId,
                'pipeline_stage' => $previousStage,
            ],
            [
                'pipeline_stage' => 'rejected',
                'removed_from_job' => true,
            ],
            $reason
        );

        if ($recruiterId && $recruiterId !== Auth::id() && $candidate) {
            AtsNotification::sendToUser(
                $recruiterId,
                'Candidate Rejected & Removed from Job',
                "{$candidate->full_name} was rejected and removed from {$job?->title}. Profile remains in ATS Talent Pool.",
                'pipeline_update',
                "/candidates/{$candidateId}"
            );
        }

        $lockedApp->pipeline_stage = 'rejected';
        $lockedApp->setAttribute('removed_from_job', true);

        return $lockedApp;
    }

    /**
     * Determine the most advanced active recruitment stage across all jobs for a candidate
     * so rejecting one job application does not mask an active offer/joining on another job.
     */
    private function resolveHighestCandidateStage(int $candidateId, string $fallbackStage): string
    {
        $stageOrder = array_keys(CandidateApplication::MAIN_STAGES);
        $rankMap = array_flip($stageOrder);

        $activeStages = CandidateApplication::where('candidate_id', $candidateId)
            ->where('is_active', true)
            ->pluck('pipeline_stage')
            ->all();

        if (empty($activeStages)) {
            return $fallbackStage;
        }

        $bestStage = $fallbackStage;
        $bestRank = -1;

        foreach ($activeStages as $stage) {
            $rank = $rankMap[$stage] ?? -1;
            if ($rank > $bestRank) {
                $bestRank = $rank;
                $bestStage = $stage;
            }
        }

        return $bestRank >= 0 ? $bestStage : $fallbackStage;
    }

    /**
     * Automatically create relevant follow-up tasks when recruitment stages change,
     * using auto_trigger_key to prevent duplicate automated tasks.
     */
    public function generateAutomatedFollowUpTask(CandidateApplication $app, string $stage): ?Task
    {
        $taskBlueprints = [
            'interested' => [
                'type' => 'screen_candidate',
                'title' => "Complete job screening checklist for {$app->candidate?->full_name}",
                'days' => 1,
                'priority' => 'high',
            ],
            'screened' => [
                'type' => 'submit_profile',
                'title' => "Submit screened profile of {$app->candidate?->full_name} to client",
                'days' => 1,
                'priority' => 'high',
            ],
            'submitted' => [
                'type' => 'request_client_feedback',
                'title' => "Follow up with {$app->client?->company_name} on submitted profile {$app->candidate?->full_name}",
                'days' => 2,
                'priority' => 'medium',
            ],
            'client_shortlisted' => [
                'type' => 'confirm_interview',
                'title' => "Schedule & confirm interview for shortlisted candidate {$app->candidate?->full_name}",
                'days' => 1,
                'priority' => 'high',
            ],
            'interview_scheduled' => [
                'type' => 'collect_interview_results',
                'title' => "Collect interview results & feedback for {$app->candidate?->full_name}",
                'days' => 1,
                'priority' => 'high',
            ],
            'offer_released' => [
                'type' => 'follow_up_on_offer',
                'title' => "Follow up on offer acceptance with {$app->candidate?->full_name}",
                'days' => 2,
                'priority' => 'critical',
            ],
            'offer_accepted' => [
                'type' => 'confirm_joining',
                'title' => "Pre-joining readiness & notice tracking for {$app->candidate?->full_name}",
                'days' => 3,
                'priority' => 'critical',
            ],
            'joined' => [
                'type' => 'post_joining_follow_up',
                'title' => "30-day post-joining retention check-in for {$app->candidate?->full_name}",
                'days' => 30,
                'priority' => 'medium',
            ],
        ];

        if (! isset($taskBlueprints[$stage])) {
            return null;
        }

        $blueprint = $taskBlueprints[$stage];
        $assigneeId = $app->recruiter_id ?? Auth::id();
        if (! $assigneeId) {
            return null;
        }

        $triggerKey = "app_{$app->id}_stage_{$stage}";
        $existingTask = Task::where('auto_trigger_key', $triggerKey)
            ->whereIn('status', ['pending', 'in_progress'])
            ->first();

        if ($existingTask) {
            return $existingTask;
        }

        return Task::create([
            'title' => $blueprint['title'],
            'description' => "Automated workflow task triggered when application {$app->application_code} entered stage [{$stage}].",
            'task_type' => $blueprint['type'],
            'assigned_to' => $assigneeId,
            'created_by' => Auth::id() ?? $assigneeId,
            'candidate_id' => $app->candidate_id,
            'client_id' => $app->client_id,
            'job_requirement_id' => $app->job_requirement_id,
            'candidate_application_id' => $app->id,
            'priority' => $blueprint['priority'],
            'due_date' => now()->addDays($blueprint['days'])->toDateString(),
            'due_time' => '11:00',
            'status' => 'pending',
            'auto_trigger_key' => $triggerKey,
        ]);
    }
}
