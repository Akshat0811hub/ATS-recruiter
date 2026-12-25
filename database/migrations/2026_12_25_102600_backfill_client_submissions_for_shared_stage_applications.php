<?php

use App\Models\CandidateApplication;
use App\Models\ClientSubmission;
use App\Models\ImportExportLog;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Only bulk-imported candidate applications should be automatically marked as Shared with Client.
        $importedAppIds = ImportExportLog::query()
            ->where('operation_type', 'import')
            ->where('entity_type', 'candidates')
            ->whereNull('reverted_at')
            ->get(['rollback_metadata'])
            ->flatMap(fn (ImportExportLog $log) => array_map('intval', (array) ($log->rollback_metadata['created_application_ids'] ?? [])))
            ->unique()
            ->values()
            ->all();

        CandidateApplication::query()
            ->with(['candidate.primaryResume'])
            ->where(function ($q) use ($importedAppIds): void {
                if ($importedAppIds !== []) {
                    $q->whereIn('id', $importedAppIds)
                        ->orWhereHas('candidate', fn ($cq) => $cq->where('source', 'Bulk Import'));
                } else {
                    $q->whereHas('candidate', fn ($cq) => $cq->where('source', 'Bulk Import'));
                }
            })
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
                        'screening_summary' => 'Auto-shared from bulk candidate import.',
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
