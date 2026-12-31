<?php

namespace App\Http\Middleware;

use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Client;
use App\Models\JobRequirement;
use App\Models\Permission;
use App\Models\Team;
use App\Models\User;
use App\Services\RecruitmentAccess;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthorizeRecruitmentAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $name = $request->route()->getName();
        $permission = match (true) {
            in_array($name, ['dashboard', 'my-work'], true) => 'dashboard.recruiter',
            $name === 'calendar' => 'interviews.schedule',
            $name === 'pipeline.index' => Permission::PIPELINE_VIEW,
            str_starts_with($name, 'clients.') => in_array($name, ['clients.index', 'clients.show'], true) ? 'clients.view' : 'clients.manage',
            $name === 'jobs.store', $name === 'jobs.duplicate' => 'jobs.create',
            $name === 'jobs.assign', $name === 'jobs.assign-team' => 'jobs.assign',
            $name === 'jobs.table.customize.save' => 'jobs.view',
            $name === 'jobs.share.send' => 'submissions.create',
            str_starts_with($name, 'jobs.') => $request->isMethod('GET') ? 'jobs.view' : 'jobs.update',
            $name === 'candidates.calls.store' => 'calls.record',
            $name === 'candidates.store' => 'candidates.create',
            $name === 'candidates.export' => 'candidates.export',
            $name === 'candidates.import', $name === 'candidates.import-template', $name === 'candidates.import-undo', $name === 'candidates.import-sync-resumes' => 'candidates.import',
            $name === 'candidates.merge' => 'candidates.merge',
            $name === 'candidates.destroy' => Permission::CANDIDATES_DELETE,
            str_starts_with($name, 'candidates.') => $request->isMethod('GET') ? 'candidates.view' : 'candidates.update',
            str_starts_with($name, 'tasks.') => 'tasks.manage',
            $name === 'applications.screening.store' => 'screening.perform',
            in_array($name, ['applications.transition', 'applications.job-status.update', 'applications.restore'], true) => Permission::PIPELINE_MOVE,
            $name === 'applications.submit', str_starts_with($name, 'submissions.') => $name === 'submissions.decision' ? 'submissions.decide' : 'submissions.create',
            $name === 'applications.interviews.schedule', $name === 'interviews.index' => 'interviews.schedule',
            $name === 'interviews.result' => 'interviews.feedback',
            $name === 'interviews.override' => 'interviews.override',
            $name === 'applications.offer.store', $name === 'offers.index' => 'offers.manage',
            $name === 'joinings.replacement' => 'replacements.reopen',
            str_starts_with($name, 'joinings.') => 'joinings.manage',
            str_starts_with($name, 'applications.') => 'candidates.view',
            $name === 'reports.export' => 'reports.export',
            $name === 'management.recruiter-performance' => 'dashboard.recruiter',
            $name === 'reports.index', str_starts_with($name, 'management.') => 'reports.view',
            default => null,
        };
        $actor = RecruitmentAccess::effectiveUser() ?? $request->user();

        if (str_starts_with($name, 'management.') && $name !== 'management.recruiter-performance') {
            abort_unless($actor->hasRole(['super_admin', 'manager', 'team_leader']), 403);
        }

        if ($name === 'dashboard' && ! $actor->hasPermission('dashboard.recruiter')) {
            if ($actor->hasPermission('jobs.view')) {
                return redirect()->route('jobs.index');
            }
            if ($actor->hasPermission('candidates.view')) {
                return redirect()->route('candidates.index');
            }
        }
        if ($name === 'pipeline.index') {
            abort_unless($actor->isTeamLeader() || ($actor->hasPermission(Permission::PIPELINE_VIEW) && $actor->hasPermission('candidates.view')), 403, 'Your role does not allow viewing the Visual Pipeline.');
        } elseif ($permission === Permission::PIPELINE_MOVE) {
            abort_unless($actor->canMovePipelineStages(), 403, 'Your role does not allow moving candidates across pipeline stages.');
        } elseif (in_array($name, ['candidates.show', 'candidates.preview'], true)) {
            abort_unless($actor->hasPermission('candidates.view') || $actor->hasPermission('candidates.create'), 403, 'Your role does not allow viewing candidates.');
        } elseif ($name === 'management.recruiter-performance') {
            abort_unless($actor->hasPermission('reports.view') || $actor->hasPermission('dashboard.recruiter'), 403, 'Your role does not allow viewing the Recruiter Report.');
        } elseif ($permission) {
            abort_unless($actor->hasPermission($permission), 403, 'Your role does not allow this action.');
        }
        foreach ($request->route()->parameters() as $record) {
            if ($record instanceof Model && in_array($record::class, RecruitmentAccess::MODELS, true)) {
                RecruitmentAccess::authorize($record);
            }
        }
        if (! $request->isMethod('GET')) {
            $canAssignAnyMember = $request->user()?->isSuperAdmin()
                || $request->user()?->hasPermission('jobs.assign')
                || in_array($name, ['jobs.store', 'jobs.update', 'jobs.assign'], true);

            foreach ([
                'duplicate_candidate_id' => Candidate::class, 'primary_recruiter_id' => User::class,
                'candidate_id' => Candidate::class, 'source_candidate_id' => Candidate::class,
                'target_candidate_id' => Candidate::class, 'job_requirement_id' => JobRequirement::class,
                'client_id' => Client::class, 'assigned_to' => User::class, 'recruiter_id' => User::class,
                'assigned_team_id' => Team::class, 'candidate_application_id' => CandidateApplication::class,
            ] as $field => $model) {
                if ($canAssignAnyMember && $model === User::class && in_array($field, ['primary_recruiter_id', 'recruiter_id'], true)) {
                    continue;
                }
                $id = $request->input($field);
                if (is_scalar($id) && ctype_digit((string) $id) && (int) $id > 0) {
                    $record = $model::find($id);
                    if ($record) {
                        RecruitmentAccess::authorize($record);
                    }
                }
            }
            foreach (['application_ids' => CandidateApplication::class, 'recruiter_ids' => User::class, 'secondary_recruiter_ids' => User::class] as $field => $model) {
                if ($canAssignAnyMember && $model === User::class) {
                    continue;
                }
                $ids = $request->input($field, []);
                if (is_array($ids)) {
                    if ($name === 'jobs.share.send' && $field === 'application_ids') {
                        $applicationIds = collect($ids)
                            ->filter(fn (mixed $id): bool => is_scalar($id) && ctype_digit((string) $id))
                            ->unique()->values()->all();
                        if (RecruitmentAccess::query(CandidateApplication::class)->whereKey($applicationIds)->count() === count($applicationIds)) {
                            continue;
                        }
                    }

                    foreach ($ids as $id) {
                        if (is_scalar($id) && ctype_digit((string) $id) && ($record = $model::find($id))) {
                            RecruitmentAccess::authorize($record);
                        }
                    }
                }
            }
        }

        return $next($request);
    }
}
