<?php

use App\Models\CandidateApplication;
use App\Models\ClientSubmission;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $sharedStages = [
            'submitted',
            'client_shortlisted',
            'interview_scheduled',
            'interview_in_progress',
            'selected',
            'offer_released',
            'offer_accepted',
            'joining_pending',
            'joined',
        ];

        CandidateApplication::query()
            ->with(['candidate.primaryResume'])
            ->whereIn('pipeline_stage', $sharedStages)
            ->whereDoesntHave('clientSubmission')
            ->chunkById(100, function ($applications): void {
                foreach ($applications as $app) {
                    $cand = $app->candidate;
                    if (! $cand) {
                        continue;
                    }

                    ClientSubmission::create([
                        'candidate_application_id' => $app->id,
                        'job_requirement_id' => $app->job_requirement_id,
                        'client_id' => $app->client_id,
                        'candidate_id' => $app->candidate_id,
                        'recruiter_id' => $app->recruiter_id,
                        'resume_version_id' => $cand->primaryResume?->id,
                        'snapshot_candidate_name' => $cand->full_name,
                        'snapshot_designation' => $cand->current_designation,
                        'snapshot_employer' => $cand->current_employer,
                        'snapshot_relevant_experience' => (float) ($cand->relevant_experience ?? 0),
                        'snapshot_total_experience' => (float) ($cand->total_experience ?? 0),
                        'snapshot_current_ctc' => $cand->current_ctc,
                        'snapshot_expected_ctc' => $cand->expected_ctc,
                        'snapshot_currency' => $cand->currency ?: 'INR',
                        'snapshot_notice_period_days' => (int) ($cand->notice_period_days ?? 30),
                        'snapshot_location' => $cand->current_location,
                        'screening_summary' => 'Shared with client (synced from Screening / Client pipeline stage).',
                        'client_decision' => 'pending_review',
                        'submitted_at' => $app->stage_updated_at ?? $app->created_at ?? now(),
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Data backfill migration — intentionally left non-destructive on rollback.
    }
};
