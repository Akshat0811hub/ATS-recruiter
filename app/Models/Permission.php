<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Permission extends Model
{
    public const PIPELINE_VIEW = 'pipeline.view';

    public const PIPELINE_MOVE = 'pipeline.move';

    protected $guarded = ['id'];

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_permission')->withTimestamps();
    }

    /**
     * Ensure the pipeline stage movement / drag-and-drop permission exists and is granted
     * by default to Super Admin, Manager, Team Leader, and Recruiter roles on first creation.
     */
    public static function ensurePipelineMovePermission(): self
    {
        $permission = self::firstOrCreate(
            ['slug' => self::PIPELINE_MOVE],
            [
                'name' => 'Move Candidates Across Pipeline Stages (Internal Screening & Drag-and-Drop)',
                'module' => 'operations',
            ]
        );

        if ($permission->wasRecentlyCreated) {
            Role::whereIn('slug', ['super_admin', 'manager', 'team_leader', 'recruiter'])
                ->each(fn (Role $role) => $role->permissions()->syncWithoutDetaching([$permission->id]));
        }

        return $permission;
    }
}
