<?php

namespace App\Services;

use App\Models\CallLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Client;
use App\Models\ClientSubmission;
use App\Models\InterviewRecord;
use App\Models\JobRequirement;
use App\Models\JoiningRecord;
use App\Models\Offer;
use App\Models\Placement;
use App\Models\ReplacementRecord;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Auth;

class RecruitmentAccess
{
    public const MODELS = [Candidate::class, CandidateApplication::class, Client::class, JobRequirement::class, ClientSubmission::class, InterviewRecord::class, Offer::class, JoiningRecord::class, Placement::class, ReplacementRecord::class, Task::class, CallLog::class, Team::class, User::class];

    public static function query(string $model): Builder
    {
        /** @var Builder $scoped */
        $scoped = self::scope($model::query());

        return $scoped;
    }

    public static function effectiveUser(): ?User
    {
        $authUser = Auth::user();
        if (! $authUser) {
            return null;
        }

        if (($authUser->isSuperAdmin() || $authUser->isTeamLeader()) && session()->has('view_as_user_id')) {
            $viewAsId = (int) session('view_as_user_id');
            if ($viewAsId > 0 && $viewAsId !== $authUser->id) {
                $target = User::with('role.permissions')->find($viewAsId);
                if ($target && $authUser->canViewAs($target)) {
                    return $target;
                }
            }
        }

        return $authUser;
    }

    public static function scope(Builder|Relation $query): Builder|Relation
    {
        $builder = $query instanceof Relation ? $query->getQuery() : $query;
        $user = self::effectiveUser();
        if (! $user || $user->isSuperAdmin()) {
            return $query;
        }
        $model = $builder->getModel();
        $table = $model->getTable();
        if ($user->isClient()) {
            if ($model instanceof Client) {
                $builder->whereKey($user->client_id ?? 0);

                return $query;
            }
            if (in_array($model::class, [JobRequirement::class, ClientSubmission::class, InterviewRecord::class, Offer::class, JoiningRecord::class], true)) {
                $builder->where($table.'.client_id', $user->client_id ?? 0);

                return $query;
            }
            $builder->whereRaw('1 = 0');

            return $query;
        }
        if (! $user->hasRole(['manager', 'team_leader', 'recruiter'])) {
            $builder->whereRaw('1 = 0');

            return $query;
        }
        // Team Leaders can view and move all candidates across all job pipelines (while View As still scopes to the impersonated recruiter).
        if ($user->isTeamLeader() && in_array($model::class, [
            JobRequirement::class,
            Client::class,
            Candidate::class,
            CandidateApplication::class,
            ClientSubmission::class,
            InterviewRecord::class,
            Offer::class,
            JoiningRecord::class,
            Placement::class,
            ReplacementRecord::class,
            CallLog::class,
            User::class,
        ], true)) {
            return $query;
        }
        $staffIds = self::staffIds($user);
        if ($model instanceof User) {
            $builder->whereIn('users.id', $staffIds);

            return $query;
        }
        if ($model instanceof Team) {
            $builder->whereIn('teams.id', self::teamIds($user));

            return $query;
        }
        if ($model instanceof JobRequirement) {
            $builder->where(function (Builder $jobs) use ($user, $staffIds): void {
                $jobs->whereHas('activeAssignments', fn (Builder $assignments) => $assignments->whereIn('recruiter_id', $staffIds))
                    ->orWhere('created_by', $user->id);
                if ($user->hasRole(['manager', 'team_leader'])) {
                    $jobs->orWhereIn('assigned_team_id', self::teamIds($user));
                }
            });

            return $query;
        }
        if ($model instanceof Client) {
            // Governed by Roles & Permissions / Access Control: "See Every Client" vs "Individual Clients Only"
            if ($user->hasPermission('clients.view_all')) {
                return $query;
            }
            $builder->where(function (Builder $clients) use ($user): void {
                $clients->whereHas('jobRequirements', fn (Builder $jobs) => self::scope($jobs))
                    ->orWhere('created_by', $user->id);
                if ($user->hasRole(['manager', 'team_leader'])) {
                    $clients->orWhere('account_manager_id', $user->id)->orWhereIn('assigned_team_id', self::teamIds($user));
                }
            });

            return $query;
        }
        if ($model instanceof Candidate) {
            // Strictly isolate Recruiters to their own candidates (Employee A never sees Employee B's candidates)
            if ($user->isRecruiter()) {
                $builder->where(function (Builder $candidates) use ($staffIds): void {
                    $candidates->whereIn('assigned_recruiter_id', $staffIds)
                        ->orWhere(fn (Builder $unassigned) => $unassigned->whereNull('assigned_recruiter_id')->whereIn('created_by', $staffIds))
                        ->orWhereHas('applications', fn (Builder $applications) => self::scope($applications));
                });

                return $query;
            }
            if ($user->hasPermission('candidates.open_talent_pool')) {
                return $query;
            }
            $builder->where(function (Builder $candidates) use ($staffIds): void {
                $candidates->whereIn('assigned_recruiter_id', $staffIds)
                    ->orWhereIn('created_by', $staffIds)
                    ->orWhereHas('applications', fn (Builder $applications) => self::scope($applications));
            });

            return $query;
        }
        if ($model instanceof CandidateApplication) {
            // Each employee only sees applications they own (Recruiter = self; TL/Manager = self + assigned team; Admin = all)
            $builder->whereIn($table.'.recruiter_id', $staffIds);

            return $query;
        }
        if ($model instanceof Task) {
            $builder->whereIn($table.'.assigned_to', $staffIds);
            if ($user->isRecruiter()) {
                $builder->where(fn (Builder $tasks) => $tasks->whereNull('candidate_application_id')
                    ->orWhereHas('candidateApplication', fn (Builder $applications) => self::scope($applications)))
                    ->where(fn (Builder $tasks) => $tasks->whereNull('candidate_id')
                        ->orWhereHas('candidate', fn (Builder $candidates) => self::scope($candidates)));
            }

            return $query;
        }
        if ($model instanceof CallLog) {
            if ($user->isRecruiter()) {
                $builder->whereHas('candidate', fn (Builder $candidates) => self::scope($candidates))
                    ->where(fn (Builder $calls) => $calls->whereNull('candidate_application_id')
                        ->orWhereHas('candidateApplication', fn (Builder $applications) => self::scope($applications)));

                return $query;
            }

            $builder->where(function (Builder $calls) use ($table, $staffIds): void {
                $calls->whereIn($table.'.recruiter_id', $staffIds)
                    ->orWhereHas('candidate', fn (Builder $candidates) => self::scope($candidates));
            });

            return $query;
        }
        if ($model instanceof ReplacementRecord) {
            if ($user->isRecruiter()) {
                $builder->whereHas('joiningRecord', fn (Builder $joinings) => self::scope($joinings))
                    ->where(fn (Builder $replacements) => $replacements->whereNull('replacement_candidate_id')
                        ->orWhereHas('replacementCandidate', fn (Builder $candidates) => self::scope($candidates)));
            } else {
                $builder->whereHas('jobRequirement', fn (Builder $jobs) => self::scope($jobs));
            }

            return $query;
        }
        if (in_array($model::class, [ClientSubmission::class, InterviewRecord::class, Offer::class, JoiningRecord::class, Placement::class], true)) {
            $builder->whereHas('candidateApplication', fn (Builder $applications) => self::scope($applications));

            return $query;
        }
        $builder->whereRaw('1 = 0');

        return $query;
    }

    public static function allows(Model $record): bool
    {
        $query = (method_exists($record, 'trashed') && $record->trashed())
            ? self::scope($record::withTrashed())
            : self::query($record::class);

        return $query->whereKey($record->getKey())->exists();
    }

    public static function authorize(Model $record): void
    {
        if (self::allows($record)) {
            return;
        }

        $authUser = Auth::user();
        $effUser = self::effectiveUser();
        if ($authUser && $effUser && $authUser->id !== $effUser->id) {
            abort(403, "This record is not assigned to {$effUser->name}. Click 'Exit View As' to view it in your own workspace, or assign it to them.");
        }

        abort(403, 'This record is outside your assigned workspace. Please ask your Admin or Team Leader to assign this job to you.');
    }

    private static function teamIds(User $user): Builder
    {
        return Team::query()->select('teams.id')->where(function (Builder $teams) use ($user): void {
            $teams->where('manager_id', $user->id)->orWhere('team_leader_id', $user->id);
            if ($user->team_id) {
                $teams->orWhere('teams.id', $user->team_id);
            }
            $teams->orWhereHas('members', fn (Builder $members) => $members->where('users.id', $user->id)->where('team_members.is_active', true));
        });
    }

    private static function staffIds(User $user): Builder
    {
        return User::query()->select('users.id')->where(function (Builder $staff) use ($user): void {
            $staff->where('users.id', $user->id);
            if ($user->hasRole(['manager', 'team_leader'])) {
                $staff->orWhere('reporting_manager_id', $user->id)
                    ->orWhereIn('team_id', self::teamIds($user))
                    ->orWhereHas('teams', fn (Builder $teams) => $teams->whereIn('teams.id', self::teamIds($user))->where('team_members.is_active', true));
            }
        });
    }
}
