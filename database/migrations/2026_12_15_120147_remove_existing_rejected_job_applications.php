<?php

use App\Models\CandidateApplication;
use App\Services\PipelineService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('candidate_applications')) {
            return;
        }

        $pipelineService = app(PipelineService::class);

        $rejectedApps = CandidateApplication::withTrashed()
            ->with(['candidate', 'jobRequirement', 'joiningRecord'])
            ->whereIn('pipeline_stage', ['rejected', 'internal_rejected', 'client_rejected'])
            ->get();

        foreach ($rejectedApps as $application) {
            $pipelineService->removeRejectedApplicationFromJob(
                $application,
                $application->pipeline_stage,
                'Cleanup of rejected candidate data from job while keeping candidate in ATS'
            );
        }
    }

    public function down(): void
    {
        // One-way data cleanup migration.
    }
};
