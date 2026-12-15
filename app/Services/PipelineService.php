<?php

namespace App\Services;

use App\Models\AtsNotification;
use App\Models\CandidateApplication;
use App\Models\ScheduledWhatsAppMessage;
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
     * Soft-remove a rejected candidate from a specific job while preserving:
     * - the candidate's ATS Talent Pool profile and all applications on other jobs, and
     * - the soft-deleted application record so it can be viewed in job date filters or restored/re-added cleanly.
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

        // Cancel any pending scheduled WhatsApp messages for this rejected job application
        ScheduledWhatsAppMessage::where('candidate_application_id', $appId)
            ->where('status', 'pending')
            ->update(['status' => 'cancelled']);

        // Cancel/uncount joining if previously counted towards vacancies
        if ($hadCountedJoining && $lockedApp->joiningRecord) {
            $lockedApp->joiningRecord->update([
                'status' => 'joining_pending',
                'vacancy_counted' => false,
            ]);
        }

        $jobStatus = $lockedApp->job_status_details;
        if (is_array($jobStatus)) {
            $jobStatus['in_column'] = false;
        }

        $lockedApp->update([
            'job_status_details' => $jobStatus,
            'pipeline_stage' => 'rejected',
            'stage_updated_at' => now(),
            'is_active' => false,
            'rejection_reason' => $reason ?? $lockedApp->rejection_reason,
            'stage_remarks' => $reason ?? $lockedApp->stage_remarks,
            'lock_version' => $lockedApp->lock_version + 1,
        ]);

        AuditService::recordStatusTransition(
            $lockedApp,
            $previousStage,
            'rejected',
            $reason ?? "Rejected from job (previous stage: {$previousStage})"
        );

        // Soft-delete so it disappears from normal job board/table/share/counts, while remaining
        // viewable in Job Date History Filters (7d / 14d / 1m / 12m) and restorable/re-addable anytime.
        if (! $lockedApp->trashed()) {
            $lockedApp->delete();
        }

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
                $reason ?? "Application {$appCode} rejected and archived from job while keeping candidate in ATS."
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
                'soft_deleted' => true,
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

        $lockedApp->setAttribute('removed_from_job', true);

        return $lockedApp;
    }

    /**
     * Restore a previously rejected (soft-deleted) candidate application back into the job pipeline.
     */
    public function restoreRejectedApplication(
        CandidateApplication $application,
        ?string $targetStage = null,
        ?string $reason = null
    ): CandidateApplication {
        return DB::transaction(function () use ($application, $targetStage, $reason): CandidateApplication {
            $lockedApp = CandidateApplication::withTrashed()
                ->with(['candidate', 'jobRequirement', 'statusHistory'])
                ->lockForUpdate()
                ->findOrFail($application->id);

            $inactiveStages = array_merge(array_keys(CandidateApplication::ALTERNATIVE_STATES), [
                'internal_rejected', 'client_rejected', 'interview_failed', 'offer_declined', 'candidate_dropped',
            ]);

            $restoreStage = $targetStage;
            if (! $restoreStage || ! array_key_exists($restoreStage, CandidateApplication::MAIN_STAGES)) {
                $lastActive = $lockedApp->statusHistory
                    ->first(fn ($sh) => $sh->from_status && ! in_array($sh->from_status, $inactiveStages, true));
                $restoreStage = $lastActive?->from_status;
                if (! $restoreStage || ! array_key_exists($restoreStage, CandidateApplication::MAIN_STAGES)) {
                    $restoreStage = 'sourced';
                }
            }

            if ($lockedApp->trashed()) {
                $lockedApp->restore();
            }

            $previousStage = $lockedApp->pipeline_stage;
            $lockedApp->update([
                'pipeline_stage' => $restoreStage,
                'stage_updated_at' => now(),
                'is_active' => true,
                'stage_remarks' => $reason ?? 'Restored to job from rejected history',
                'lock_version' => $lockedApp->lock_version + 1,
            ]);

            if ($lockedApp->candidate) {
                $highestActiveStage = $this->resolveHighestCandidateStage($lockedApp->candidate_id, $restoreStage);
                $lockedApp->candidate->update([
                    'current_stage' => $highestActiveStage,
                ]);
            }

            AuditService::recordStatusTransition(
                $lockedApp,
                $previousStage,
                $restoreStage,
                $reason ?? 'Restored to job from rejected history'
            );

            if ($lockedApp->candidate) {
                $jobLabel = $lockedApp->jobRequirement
                    ? "{$lockedApp->jobRequirement->title} ({$lockedApp->jobRequirement->job_code})"
                    : "Job #{$lockedApp->job_requirement_id}";
                AuditService::recordActivity(
                    $lockedApp->candidate,
                    'candidate_restored',
                    "Restored to {$jobLabel} (".CandidateApplication::allStages()[$restoreStage].')',
                    $reason ?? 'Restored to job from rejected history'
                );
            }

            AuditService::log(
                'pipeline.application_restored',
                $lockedApp,
                $lockedApp->id,
                ['pipeline_stage' => $previousStage, 'trashed' => true],
                ['pipeline_stage' => $restoreStage, 'trashed' => false],
                $reason
            );

            return $lockedApp->fresh();
        });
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
