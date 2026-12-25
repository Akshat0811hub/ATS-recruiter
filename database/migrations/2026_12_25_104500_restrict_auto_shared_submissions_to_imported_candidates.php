<?php

use App\Models\CandidateApplication;
use App\Models\ClientSubmission;
use App\Models\ImportExportLog;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $importedAppIds = ImportExportLog::query()
            ->where('operation_type', 'import')
            ->where('entity_type', 'candidates')
            ->whereNull('reverted_at')
            ->get(['rollback_metadata'])
            ->flatMap(fn (ImportExportLog $log) => array_map('intval', (array) ($log->rollback_metadata['created_application_ids'] ?? [])))
            ->unique()
            ->values()
            ->all();

        // 1. Remove any non-imported ClientSubmissions accidentally backfilled by the earlier broad migration
        ClientSubmission::query()
            ->where('screening_summary', 'Shared with client (synced from Screening / Client pipeline stage).')
            ->with('candidate:id,source')
            ->chunkById(100, function ($submissions) use ($importedAppIds): void {
                foreach ($submissions as $sub) {
                    $isImported = in_array((int) $sub->candidate_application_id, $importedAppIds, true)
                        || ($sub->candidate?->source === 'Bulk Import');
                    if (! $isImported) {
                        $sub->delete();
                    } else {
                        $sub->update(['screening_summary' => 'Auto-shared from bulk candidate import.']);
                    }
                }
            });

        // 2. Ensure ALL bulk-imported applications (past & present) have a ClientSubmission so they show under Shared with Client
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
        // Data reconciliation migration — intentionally non-destructive on rollback.
    }
};
