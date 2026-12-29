<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\BackupLog;
use App\Models\Candidate;
use App\Models\Client;
use App\Models\CustomField;
use App\Models\EmailTemplate;
use App\Models\ImportExportLog;
use App\Models\JobRequirement;
use App\Models\Organisation;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StorageRecord;
use App\Models\SystemSetting;
use App\Models\Team;
use App\Models\User;
use App\Services\AuditService;
use App\Services\BackupService;
use App\Services\CodeGeneratorService;
use App\Services\CredentialVaultService;
use App\Services\ExportImportService;
use App\Services\StorageManagementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdministrationController extends Controller
{
    public function __construct(
        private readonly StorageManagementService $storageService,
        private readonly BackupService $backupService,
        private readonly CredentialVaultService $credentialVaultService
    ) {}

    public function users(Request $request)
    {
        $query = User::with(['role', 'team', 'client', 'teamLeader', 'managedRecruiters'])
            ->withCount([
                'jobAssignments as active_jobs_count' => fn ($q) => $q->where('status', 'active'),
                'managedRecruiters as managed_recruiters_count',
            ]);

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('employee_code', 'like', "%{$search}%");
            });
        }
        if ($roleId = $request->query('role_id')) {
            $query->where('role_id', $roleId);
        }

        $users = $query->orderBy('id')->paginate(25)->withQueryString();
        $roles = Role::orderBy('id')->get();
        $teams = Team::orderBy('name')->get();
        $clients = Client::orderBy('company_name')->get();
        $teamLeaders = User::whereHas('role', fn ($q) => $q->where('slug', 'team_leader'))
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'email']);
        $allRecruiters = User::with('teamLeader:id,name')
            ->whereHas('role', fn ($q) => $q->where('slug', 'recruiter'))
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'reporting_manager_id']);
        $vaultMap = $this->credentialVaultService->getVaultMap();

        return view('admin.users', compact('users', 'roles', 'teams', 'clients', 'teamLeaders', 'allRecruiters', 'vaultMap'));
    }

    public function storeUser(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:180', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:30'],
            'designation' => ['nullable', 'string', 'max:100'],
            'role_id' => ['required', 'exists:roles,id'],
            'team_id' => ['nullable', 'exists:teams,id'],
            'reporting_manager_id' => ['nullable', 'exists:users,id'],
            'client_id' => ['nullable', 'exists:clients,id'],
            'password' => ['nullable', 'string', 'min:8'],
            'daily_sourcing_target' => ['nullable', 'integer', 'min:0'],
            'daily_call_target' => ['nullable', 'integer', 'min:0'],
            'daily_submission_target' => ['nullable', 'integer', 'min:0'],
            'send_invitation' => ['nullable', 'boolean'],
        ]);

        $role = Role::findOrFail($data['role_id']);
        if ($role->slug === 'client' && empty($data['client_id'])) {
            return back()->withInput()->withErrors([
                'client_id' => 'Please select a Client Organisation when creating a Client HR portal account.',
            ]);
        }

        $org = Organisation::first();
        $inviteToken = $request->boolean('send_invitation') ? Str::random(40) : null;
        $rawPassword = $data['password'] ?: $this->credentialVaultService->generateStrongPassword();
        $empCode = CodeGeneratorService::next(User::class, 'employee_code', 'ORB-USR-', 3);

        $user = User::create([
            'employee_code' => $empCode,
            'organisation_id' => $org?->id,
            'role_id' => $role->id,
            'team_id' => $role->slug === 'client' ? null : ($data['team_id'] ?? null),
            'reporting_manager_id' => $role->slug === 'recruiter' ? ($data['reporting_manager_id'] ?? null) : null,
            'client_id' => $role->slug === 'client' ? ($data['client_id'] ?? null) : null,
            'name' => $data['name'],
            'email' => strtolower(trim($data['email'])),
            'phone' => $data['phone'] ?? null,
            'designation' => $data['designation'] ?? null,
            'password' => Hash::make($rawPassword),
            'email_verified_at' => $inviteToken ? null : now(),
            'is_active' => true,
            'invited_by' => Auth::id(),
            'invitation_token' => $inviteToken,
            'daily_sourcing_target' => $data['daily_sourcing_target'] ?? 10,
            'daily_call_target' => $data['daily_call_target'] ?? 35,
            'daily_submission_target' => $data['daily_submission_target'] ?? 5,
        ]);

        if ($role->slug !== 'client' && ! empty($data['team_id'])) {
            $user->teams()->syncWithoutDetaching([
                $data['team_id'] => ['team_role' => $user->roleSlug(), 'is_active' => true],
            ]);
        }

        $this->credentialVaultService->recordIssuedPassword(
            $user,
            $rawPassword,
            'Created via Admin Users ('.$role->name.')'
        );

        AuditService::log('user.created', $user, $user->id, null, [
            'email' => $user->email,
            'role_id' => $user->role_id,
            'team_id' => $user->team_id,
        ]);

        $request->session()->flash('issued_credential_once', [
            'name' => $user->name,
            'email' => $user->email,
            'role' => $role->name,
            'password' => $rawPassword,
        ]);

        if ($inviteToken) {
            $request->session()->flash('invitation_link_once', route('invite.show', $inviteToken));
        }

        return back()->with('success', "Account created for {$user->name} ({$user->employee_code}). Login password saved to Credentials Vault.");
    }

    public function updateUser(Request $request, User $user)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['sometimes', 'required', 'email', 'max:180', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:30'],
            'designation' => ['nullable', 'string', 'max:100'],
            'role_id' => ['required', 'exists:roles,id'],
            'team_id' => ['nullable', 'exists:teams,id'],
            'reporting_manager_id' => ['nullable', 'exists:users,id'],
            'client_id' => ['nullable', 'exists:clients,id'],
            'password' => ['nullable', 'string', 'min:8'],
            'daily_sourcing_target' => ['nullable', 'integer', 'min:0'],
            'daily_call_target' => ['nullable', 'integer', 'min:0'],
            'daily_submission_target' => ['nullable', 'integer', 'min:0'],
        ]);

        $role = Role::findOrFail($data['role_id']);
        if ($role->slug === 'client' && empty($data['client_id'])) {
            return back()->withInput()->withErrors([
                'client_id' => 'Please select a Client Organisation when assigning the Client HR role.',
            ]);
        }

        $oldValues = $user->only(['name', 'email', 'phone', 'role_id', 'team_id', 'client_id', 'designation']);

        $payload = [
            'name' => $data['name'],
            'email' => isset($data['email']) ? strtolower(trim($data['email'])) : $user->email,
            'phone' => $data['phone'] ?? null,
            'designation' => $data['designation'] ?? null,
            'role_id' => $role->id,
            'team_id' => $role->slug === 'client' ? null : ($data['team_id'] ?? null),
            'reporting_manager_id' => $role->slug === 'recruiter' ? ($data['reporting_manager_id'] ?? null) : null,
            'client_id' => $role->slug === 'client' ? ($data['client_id'] ?? null) : null,
            'daily_sourcing_target' => $data['daily_sourcing_target'] ?? $user->daily_sourcing_target,
            'daily_call_target' => $data['daily_call_target'] ?? $user->daily_call_target,
            'daily_submission_target' => $data['daily_submission_target'] ?? $user->daily_submission_target,
        ];

        if (! empty($data['password'])) {
            $payload['password'] = Hash::make($data['password']);
            $payload['failed_login_attempts'] = 0;
            $payload['locked_until'] = null;
        }

        $user->update($payload);

        if (! empty($data['password'])) {
            $this->credentialVaultService->recordIssuedPassword(
                $user,
                $data['password'],
                'Updated via Manage Team'
            );
            $request->session()->flash('issued_credential_once', [
                'name' => $user->name,
                'email' => $user->email,
                'role' => $role->name,
                'password' => $data['password'],
            ]);
        } else {
            $this->credentialVaultService->syncCredentialsFiles();
        }

        if ($role->slug !== 'client' && ! empty($data['team_id'])) {
            $user->teams()->syncWithoutDetaching([
                $data['team_id'] => ['team_role' => $role->slug, 'is_active' => true],
            ]);
        }

        AuditService::log('user.updated', $user, $user->id, $oldValues, collect($payload)->except('password')->all());

        return back()->with('success', "Updated employee details for {$user->name}.");
    }

    public function assignRecruitersToTeamLeader(Request $request, User $user)
    {
        if (! $user->isTeamLeader()) {
            return back()->withErrors(['team_leader' => 'Recruiters can only be assigned under a Team Leader account.']);
        }

        $data = $request->validate([
            'recruiter_ids' => ['nullable', 'array'],
            'recruiter_ids.*' => ['integer', 'exists:users,id'],
        ]);

        $selectedIds = collect($data['recruiter_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $validRecruiterIds = User::whereIn('id', $selectedIds)
            ->whereHas('role', fn ($q) => $q->where('slug', 'recruiter'))
            ->pluck('id')
            ->all();

        DB::transaction(function () use ($user, $validRecruiterIds) {
            User::where('reporting_manager_id', $user->id)
                ->whereNotIn('id', $validRecruiterIds)
                ->update(['reporting_manager_id' => null]);

            if (! empty($validRecruiterIds)) {
                User::whereIn('id', $validRecruiterIds)
                    ->update(['reporting_manager_id' => $user->id]);
            }
        });

        AuditService::log('team_leader.recruiters_assigned', $user, $user->id, null, [
            'recruiter_ids' => $validRecruiterIds,
            'count' => count($validRecruiterIds),
        ]);

        return back()->with('success', 'Assigned '.count($validRecruiterIds)." recruiter(s) under Team Leader {$user->name}.");
    }

    public function destroyUser(User $user)
    {
        if ($user->id === Auth::id()) {
            return back()->withErrors(['user' => 'You cannot delete your own active Super Admin account.']);
        }

        $deletedName = $user->name;
        $deletedEmail = $user->email;

        DB::transaction(function () use ($user) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->jobAssignments()->where('status', 'active')->update(['status' => 'paused']);
            $user->update(['is_active' => false]);
            $user->delete();
        });

        $this->credentialVaultService->syncCredentialsFiles();

        AuditService::log('user.deleted', 'User', $user->id, ['name' => $deletedName, 'email' => $deletedEmail], ['deleted' => true]);

        return back()->with('success', "Removed employee {$deletedName} ({$deletedEmail}) from team.");
    }

    public function toggleUserStatus(User $user)
    {
        if ($user->id === Auth::id()) {
            return back()->withErrors(['user' => 'You cannot deactivate your own active Super Admin session.']);
        }

        $user->update([
            'is_active' => ! $user->is_active,
            'locked_until' => null,
            'failed_login_attempts' => 0,
        ]);

        if (! $user->is_active) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        $this->credentialVaultService->syncCredentialsFiles();

        AuditService::log(
            $user->is_active ? 'user.activated' : 'user.deactivated',
            $user,
            $user->id,
            null,
            ['is_active' => $user->is_active]
        );

        return back()->with('success', "User {$user->name} is now ".($user->is_active ? 'Active' : 'Deactivated').'.');
    }

    public function credentials(Request $request)
    {
        $query = User::with(['role', 'team', 'client']);

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('employee_code', 'like', "%{$search}%");
            });
        }

        if ($roleId = $request->query('role_id')) {
            $query->where('role_id', $roleId);
        }

        $users = $query->orderBy('role_id')->orderBy('id')->get();
        $roles = Role::orderBy('id')->get();
        $vaultMap = $this->credentialVaultService->getVaultMap();

        AuditService::log('admin.credentials_vault_viewed', 'CredentialVault', null);

        return view('admin.credentials', compact('users', 'roles', 'vaultMap'));
    }

    public function issueUserPassword(Request $request, User $user)
    {
        $data = $request->validate([
            'new_password' => ['nullable', 'string', 'min:8', 'max:64'],
        ], [
            'new_password.min' => 'Custom password must be at least 8 characters (or leave blank to auto-generate).',
        ]);

        $plainPassword = ! empty($data['new_password'])
            ? $data['new_password']
            : $this->credentialVaultService->generateStrongPassword();

        $user->update([
            'password' => Hash::make($plainPassword),
            'failed_login_attempts' => 0,
            'locked_until' => null,
        ]);

        $this->credentialVaultService->recordIssuedPassword(
            $user,
            $plainPassword,
            'Issued via Admin Credentials Vault'
        );

        AuditService::log('user.password_issued_by_admin', $user, $user->id);

        $request->session()->flash('issued_credential_once', [
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role?->name ?? 'Account',
            'password' => $plainPassword,
        ]);

        return back()->with('success', "Updated login password for {$user->name} ({$user->email}).");
    }

    public function downloadCredentialsFile(string $format = 'csv')
    {
        $format = in_array(strtolower($format), ['csv', 'txt'], true) ? strtolower($format) : 'csv';
        $path = $this->credentialVaultService->getLiveCredentialsFilePath($format);
        $downloadName = $format === 'txt'
            ? 'OrbiTouch-Team-Login-Credentials.txt'
            : 'OrbiTouch-Team-Login-Credentials.csv';
        $contentType = $format === 'txt' ? 'text/plain; charset=UTF-8' : 'text/csv; charset=UTF-8';

        AuditService::log('admin.credentials_file_downloaded', 'CredentialVault', null, null, ['format' => $format]);

        return response()->download($path, $downloadName, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
        ]);
    }

    public function roles()
    {
        Permission::firstOrCreate(
            ['slug' => 'clients.view_all'],
            ['name' => 'See Every Client (Unchecked = See Individual Clients Only)', 'module' => 'clients']
        );
        Permission::ensurePipelineMovePermission();

        $roles = Role::with('permissions')->orderBy('id')->get();
        $permissions = Permission::orderBy('module')->orderBy('slug')->get()->groupBy('module');

        return view('admin.roles', compact('roles', 'permissions'));
    }

    public function updateRolePermissions(Request $request, Role $role)
    {
        if ($role->slug === 'super_admin') {
            return back()->withErrors(['role' => 'Super Admin retains all system permissions by design.']);
        }

        $data = $request->validate([
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['exists:permissions,id'],
        ]);

        $oldPerms = $role->permissions()->pluck('slug')->all();
        $role->permissions()->sync($data['permissions'] ?? []);
        $newPerms = $role->permissions()->pluck('slug')->all();

        AuditService::log('role.permissions_updated', $role, $role->id, ['permissions' => $oldPerms], ['permissions' => $newPerms]);

        return back()->with('success', "Permissions updated for {$role->name}.");
    }

    public function teams()
    {
        $teams = Team::with(['manager', 'teamLeader', 'members'])->withCount('jobRequirements')->get();
        $managers = User::whereHas('role', fn ($q) => $q->whereIn('slug', ['super_admin', 'manager']))->get();
        $teamLeaders = User::whereHas('role', fn ($q) => $q->whereIn('slug', ['team_leader', 'manager']))->get();
        $recruiters = User::whereHas('role', fn ($q) => $q->whereIn('slug', ['recruiter', 'team_leader']))->get();

        return view('admin.teams', compact('teams', 'managers', 'teamLeaders', 'recruiters'));
    }

    public function storeTeam(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'specialization' => ['nullable', 'string', 'max:120'],
            'manager_id' => ['nullable', 'exists:users,id'],
            'team_leader_id' => ['nullable', 'exists:users,id'],
            'daily_sourcing_target' => ['required', 'integer', 'min:1'],
            'daily_call_target' => ['required', 'integer', 'min:1'],
            'daily_submission_target' => ['required', 'integer', 'min:1'],
            'member_ids' => ['nullable', 'array'],
            'member_ids.*' => ['exists:users,id'],
        ]);

        $team = Team::create([
            'code' => CodeGeneratorService::next(Team::class, 'code', 'TM-', 3),
            'name' => $data['name'],
            'specialization' => $data['specialization'] ?? null,
            'manager_id' => $data['manager_id'] ?? null,
            'team_leader_id' => $data['team_leader_id'] ?? null,
            'daily_sourcing_target' => $data['daily_sourcing_target'],
            'daily_call_target' => $data['daily_call_target'],
            'daily_submission_target' => $data['daily_submission_target'],
            'is_active' => true,
        ]);

        if (! empty($data['member_ids'])) {
            foreach ($data['member_ids'] as $uid) {
                $team->members()->syncWithoutDetaching([$uid => ['team_role' => 'recruiter', 'is_active' => true]]);
                User::where('id', $uid)->update(['team_id' => $team->id]);
            }
        }

        AuditService::log('team.created', $team, $team->id, null, $team->toArray());

        return back()->with('success', "Recruitment team {$team->name} ({$team->code}) created.");
    }

    /**
     * Exact 13-row IntelloHire Access Control Matrix mapped to live RBAC permissions.
     *
     * @var array<int, array{label: string, slug: string, module: string, inverted?: bool}>
     */
    public const ACCESS_CONTROL_MATRIX = [
        ['label' => 'Home Dashboard & My Daily Work', 'slug' => 'dashboard.recruiter', 'module' => 'dashboard', 'explicit' => true],
        ['label' => 'View Assigned Jobs', 'slug' => 'jobs.view', 'module' => 'jobs', 'explicit' => true],
        ['label' => 'View Candidates & Applications', 'slug' => 'candidates.view', 'module' => 'candidates', 'explicit' => true],
        ['label' => 'View Visual Pipeline', 'slug' => Permission::PIPELINE_VIEW, 'module' => 'operations', 'explicit' => true],
        ['label' => 'View & Schedule Calls and Interviews', 'slug' => 'interviews.schedule', 'module' => 'interviews', 'explicit' => true],
        ['label' => 'View & Manage Offers', 'slug' => 'offers.manage', 'module' => 'offers', 'explicit' => true],
        ['label' => 'View & Manage Joinings', 'slug' => 'joinings.manage', 'module' => 'joinings', 'explicit' => true],
        ['label' => 'View & Manage Tasks and Follow-ups', 'slug' => 'tasks.manage', 'module' => 'productivity', 'explicit' => true],
        ['label' => 'View Recruitment Reports', 'slug' => 'reports.view', 'module' => 'reports', 'explicit' => true],
        ['label' => 'Edit Job', 'slug' => 'jobs.update', 'module' => 'jobs'],
        ['label' => 'Add Job', 'slug' => 'jobs.create', 'module' => 'jobs'],
        ['label' => 'Add Client', 'slug' => 'clients.create', 'module' => 'clients'],
        ['label' => 'Edit Client', 'slug' => 'clients.manage', 'module' => 'clients'],
        ['label' => 'See Every Client (Unchecked = Individual Clients Only)', 'slug' => 'clients.view_all', 'module' => 'clients'],
        ['label' => 'Restrict Talent Pool', 'slug' => 'candidates.open_talent_pool', 'module' => 'candidates', 'inverted' => true],
        ['label' => 'Internal ATS Movement', 'slug' => 'screening.perform', 'module' => 'operations'],
        ['label' => 'Move Candidates Across Pipeline Stages (Drag & Drop)', 'slug' => 'pipeline.move', 'module' => 'operations'],
        ['label' => 'Client Submissions & Client Pipeline Movement', 'slug' => 'submissions.create', 'module' => 'operations'],
        ['label' => 'Configure Table View', 'slug' => 'workspace.configure_tables', 'module' => 'workspace'],
        ['label' => 'Share Candidates Via Email', 'slug' => 'candidates.share_email', 'module' => 'operations'],
        ['label' => 'Add Finance Details', 'slug' => 'jobs.commercial', 'module' => 'finance'],
        ['label' => 'Assign JD to any member', 'slug' => 'jobs.assign', 'module' => 'jobs'],
        ['label' => 'Compulsory Scheduling for ATS Movement', 'slug' => 'interviews.compulsory_schedule', 'module' => 'interviews'],
        ['label' => 'Restrict Talent Pool Download', 'slug' => 'candidates.export', 'module' => 'candidates', 'inverted' => true],
    ];

    public function storeRole(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        $slug = Str::snake(Str::slug($data['name'], '_'));
        if (Role::where('slug', $slug)->exists()) {
            return back()->withErrors(['name' => "A role named [{$data['name']}] already exists."]);
        }

        $role = Role::create([
            'slug' => $slug,
            'name' => trim($data['name']),
            'description' => $data['description'] ?? 'Custom workspace role',
            'is_system' => false,
        ]);

        // Give basic view permissions so new custom roles can enter the workspace cleanly
        $basePermIds = Permission::whereIn('slug', [
            'dashboard.recruiter', 'jobs.view', 'candidates.view', 'clients.view', 'calls.record', 'tasks.manage',
        ])->pluck('id')->all();
        $role->permissions()->syncWithoutDetaching($basePermIds);

        AuditService::log('role.created', $role, $role->id, null, $role->toArray());

        return redirect()->route('admin.settings', ['tab' => 'access_control'])
            ->with('success', "Created new role [{$role->name}]. Configure its Access Control checkboxes below.");
    }

    public function updateAccessControl(Request $request)
    {
        $matrixInput = (array) $request->input('matrix', []);
        $roles = Role::with('permissions')
            ->whereNotIn('slug', ['super_admin', 'client'])
            ->orderBy('id')
            ->get();

        // Ensure every matrix permission slug exists in the permissions table
        $permBySlug = [];
        foreach (self::ACCESS_CONTROL_MATRIX as $row) {
            $permBySlug[$row['slug']] = Permission::firstOrCreate(
                ['slug' => $row['slug']],
                ['name' => $row['label'], 'module' => $row['module']]
            );
        }

        foreach ($roles as $role) {
            $roleSelections = (array) ($matrixInput[$role->id] ?? []);
            $attachIds = [];
            $detachIds = [];

            foreach (self::ACCESS_CONTROL_MATRIX as $row) {
                $slug = $row['slug'];
                if (($row['explicit'] ?? false) && ! array_key_exists($slug, $roleSelections)) {
                    continue;
                }
                $permId = $permBySlug[$slug]->id;
                $isChecked = ! empty($roleSelections[$slug]);
                $inverted = (bool) ($row['inverted'] ?? false);

                // For "Restrict ..." rows: checked = restrict (detach open/export permission), unchecked = allow (attach)
                $shouldGrantPermission = $inverted ? ! $isChecked : $isChecked;

                if ($shouldGrantPermission) {
                    $attachIds[] = $permId;
                } else {
                    $detachIds[] = $permId;
                }
            }

            if (! empty($attachIds)) {
                $role->permissions()->syncWithoutDetaching($attachIds);
            }
            if (! empty($detachIds)) {
                $role->permissions()->detach($detachIds);
            }
        }

        AuditService::log('access_control.updated', 'Role', null, null, ['roles_updated' => $roles->pluck('slug')->all()]);

        return redirect()->route('admin.settings', ['tab' => 'access_control'])
            ->with('success', 'Access Control permissions saved and applied live across all roles.');
    }

    public function settings(Request $request)
    {
        $activeTab = (string) $request->query('tab', 'access_control');
        $organisation = Organisation::first();
        $settings = SystemSetting::orderBy('group')->orderBy('id')->get()->groupBy('group');

        // Ensure matrix permission slugs exist
        Permission::ensurePipelineMovePermission();
        foreach (self::ACCESS_CONTROL_MATRIX as $row) {
            Permission::firstOrCreate(
                ['slug' => $row['slug']],
                ['name' => $row['label'], 'module' => $row['module']]
            );
        }

        $accessRoles = Role::with('permissions')
            ->whereNotIn('slug', ['super_admin', 'client'])
            ->orderByRaw("CASE slug WHEN 'team_leader' THEN 1 WHEN 'recruiter' THEN 2 WHEN 'manager' THEN 3 ELSE 4 END")
            ->orderBy('id')
            ->get();

        $accessMatrix = self::ACCESS_CONTROL_MATRIX;
        $emailTemplates = EmailTemplate::orderBy('id')->get();
        $customFields = CustomField::orderBy('entity_type')->orderBy('sort_order')->get();
        $storageMetrics = $this->storageService->getStorageMetrics();
        $whatsappRecruiters = $activeTab === 'whatsapp'
            ? User::with('role.permissions')->where('is_active', true)
                ->whereHas('role', fn ($query) => $query->whereIn('slug', ['recruiter', 'team_leader', 'manager', 'super_admin']))
                ->orderBy('name')->get()->filter(fn (User $user): bool => $user->hasPermission('candidates.create'))
            : collect();
        $moduleSettings = [
            'whatsapp_enabled' => SystemSetting::getValue('whatsapp_enabled', '1'),
            'whatsapp_greeting' => SystemSetting::getValue('whatsapp_greeting', 'Hello {{candidate_name}}, this is from OrbiTouch HR regarding the {{job_title}} opening.'),
            'interview_reminder_hours' => SystemSetting::getValue('interview_reminder_hours', '2'),
            'interview_daily_digest_time' => SystemSetting::getValue('interview_daily_digest_time', '09:45'),
            'finance_default_fee_pct' => SystemSetting::getValue('finance_default_fee_pct', '8.33'),
            'finance_gst_pct' => SystemSetting::getValue('finance_gst_pct', '18'),
            'finance_payment_terms_days' => SystemSetting::getValue('finance_payment_terms_days', '30'),
            'publish_default_status' => SystemSetting::getValue('publish_default_status', 'approved'),
            'publish_notify_recruiters' => SystemSetting::getValue('publish_notify_recruiters', '1'),
            'resume_auto_parse_enabled' => SystemSetting::getValue('resume_auto_parse_enabled', '1'),
            'smtp_host' => ($h = SystemSetting::getValue('smtp_host', config('mail.mailers.smtp.host') ?: 'smtp.gmail.com')) === 'smtp.hostinger.com' ? 'smtp.gmail.com' : $h,
            'smtp_port' => SystemSetting::getValue('smtp_port', (string) (config('mail.mailers.smtp.port') ?: '465')),
            'smtp_scheme' => SystemSetting::getValue('smtp_scheme', config('mail.mailers.smtp.scheme') ?: 'smtps'),
            'smtp_username' => SystemSetting::getValue('smtp_username', config('mail.mailers.smtp.username') ?: 'orbitouch.neetu@gmail.com'),
            'smtp_from_name' => SystemSetting::getValue('smtp_from_name', 'OrbiTouch HR'),
            'smtp_password_set' => ! empty(SystemSetting::getValue('smtp_password_enc')) || ! empty(config('mail.mailers.smtp.password')),
        ];

        return view('admin.settings', compact(
            'activeTab',
            'organisation',
            'settings',
            'accessRoles',
            'accessMatrix',
            'emailTemplates',
            'customFields',
            'storageMetrics',
            'whatsappRecruiters',
            'moduleSettings'
        ));
    }

    public function updateModuleSettings(Request $request)
    {
        $tab = (string) $request->input('tab', 'company');
        $allowedKeys = [
            'whatsapp_enabled' => ['whatsapp', 'boolean'],
            'whatsapp_greeting' => ['whatsapp', 'string'],
            'interview_reminder_hours' => ['interviews', 'integer'],
            'interview_daily_digest_time' => ['interviews', 'string'],
            'finance_default_fee_pct' => ['finance', 'string'],
            'finance_gst_pct' => ['finance', 'string'],
            'finance_payment_terms_days' => ['finance', 'integer'],
            'publish_default_status' => ['jobs', 'string'],
            'publish_notify_recruiters' => ['jobs', 'boolean'],
            'resume_auto_parse_enabled' => ['candidates', 'boolean'],
            'smtp_host' => ['email', 'string'],
            'smtp_port' => ['email', 'integer'],
            'smtp_scheme' => ['email', 'string'],
            'smtp_username' => ['email', 'string'],
            'smtp_from_name' => ['email', 'string'],
        ];

        foreach ($allowedKeys as $key => [$group, $type]) {
            if ($request->has($key)) {
                SystemSetting::setValue($key, (string) $request->input($key), $group, $type, Auth::id());
            }
        }

        if ($request->filled('smtp_password')) {
            SystemSetting::setValue(
                'smtp_password_enc',
                Crypt::encryptString((string) $request->input('smtp_password')),
                'email',
                'string',
                Auth::id()
            );
        }

        AuditService::log('settings.module_updated', 'SystemSetting', null, null, ['tab' => $tab]);

        return redirect()->route('admin.settings', ['tab' => $tab])
            ->with('success', 'Configuration updated successfully.');
    }

    public function updateSettings(Request $request)
    {
        $data = $request->validate([
            'company_name' => ['required', 'string', 'max:180'],
            'legal_name' => ['required', 'string', 'max:180'],
            'default_timezone' => ['required', 'string', 'max:64'],
            'default_currency' => ['required', 'string', 'max:10'],
            'work_start_time' => ['required', 'string', 'max:10'],
            'work_end_time' => ['required', 'string', 'max:10'],
            'default_replacement_days' => ['required', 'integer', 'min:0', 'max:365'],
            'dpdp_retention_months' => ['required', 'integer', 'min:1', 'max:120'],
            'candidate_sources' => ['nullable', 'string'],
            'rejection_reasons' => ['nullable', 'string'],
        ]);

        $org = Organisation::first();
        if ($org) {
            $org->update([
                'name' => $data['company_name'],
                'legal_name' => $data['legal_name'],
                'default_timezone' => $data['default_timezone'],
                'default_currency' => $data['default_currency'],
                'work_start_time' => $data['work_start_time'],
                'work_end_time' => $data['work_end_time'],
                'default_replacement_days' => $data['default_replacement_days'],
            ]);
        }

        SystemSetting::setValue('company_name', $data['company_name'], 'company', 'string', Auth::id());
        SystemSetting::setValue('legal_company_name', $data['legal_name'], 'company', 'string', Auth::id());
        SystemSetting::setValue('default_timezone', $data['default_timezone'], 'company', 'string', Auth::id());
        SystemSetting::setValue('default_currency', $data['default_currency'], 'company', 'string', Auth::id());
        SystemSetting::setValue('work_hours_start', $data['work_start_time'], 'schedule', 'string', Auth::id());
        SystemSetting::setValue('work_hours_end', $data['work_end_time'], 'schedule', 'string', Auth::id());
        SystemSetting::setValue('default_replacement_days', $data['default_replacement_days'], 'recruitment', 'integer', Auth::id());
        SystemSetting::setValue('dpdp_retention_months', $data['dpdp_retention_months'], 'privacy', 'integer', Auth::id());

        if (! empty($data['candidate_sources'])) {
            $sources = array_values(array_filter(array_map('trim', explode(',', $data['candidate_sources']))));
            SystemSetting::setValue('candidate_sources', $sources, 'recruitment', 'json', Auth::id());
        }

        if (! empty($data['rejection_reasons'])) {
            $reasons = array_values(array_filter(array_map('trim', explode(',', $data['rejection_reasons']))));
            SystemSetting::setValue('rejection_reasons', $reasons, 'recruitment', 'json', Auth::id());
        }

        AuditService::log('settings.updated', 'SystemSetting', null, null, $data);

        return back()->with('success', 'Business and recruitment settings updated.');
    }

    public function emailTemplates()
    {
        $templates = EmailTemplate::orderBy('id')->get();

        return view('admin.email-templates', compact('templates'));
    }

    public function updateEmailTemplate(Request $request, EmailTemplate $emailTemplate)
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'body_html' => ['required', 'string'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $emailTemplate->update([
            'subject' => $data['subject'],
            'body_html' => $data['body_html'],
            'is_active' => $request->boolean('is_active', true),
            'updated_by' => Auth::id(),
        ]);

        AuditService::log('email_template.updated', $emailTemplate, $emailTemplate->id);

        return back()->with('success', "Email template [{$emailTemplate->name}] updated.");
    }

    public function customFields()
    {
        $customFields = CustomField::orderBy('entity_type')->orderBy('sort_order')->get();

        return view('admin.custom-fields', compact('customFields'));
    }

    public function storeCustomField(Request $request)
    {
        $data = $request->validate([
            'entity_type' => ['required', 'in:candidate,job_requirement,client'],
            'field_label' => ['required', 'string', 'max:150'],
            'field_type' => ['required', 'in:text,number,date,select,boolean'],
            'options_csv' => ['nullable', 'string'],
            'is_required' => ['nullable', 'boolean'],
        ]);

        $fieldKey = Str::snake($data['field_label']);
        $options = ! empty($data['options_csv'])
            ? array_values(array_filter(array_map('trim', explode(',', $data['options_csv']))))
            : null;

        $field = CustomField::updateOrCreate(
            ['entity_type' => $data['entity_type'], 'field_key' => $fieldKey],
            [
                'field_label' => $data['field_label'],
                'field_type' => $data['field_type'],
                'options' => $options,
                'is_required' => $request->boolean('is_required'),
                'is_active' => true,
            ]
        );

        AuditService::log('custom_field.saved', $field, $field->id, null, $field->toArray());

        return back()->with('success', "Custom field [{$field->field_label}] saved.");
    }

    public function auditLogs(Request $request)
    {
        $query = AuditLog::query()->orderByDesc('created_at');

        if ($action = $request->query('action')) {
            $query->where('action', 'like', "%{$action}%");
        }
        if ($userId = $request->query('user_id')) {
            $query->where('user_id', $userId);
        }

        $logs = $query->paginate(50)->withQueryString();
        $users = User::orderBy('name')->get(['id', 'name']);

        $importHistoryQuery = ImportExportLog::with(['user:id,name', 'revertedBy:id,name'])
            ->where('operation_type', 'import')
            ->where('entity_type', 'candidates')
            ->orderByDesc('id');

        if ($impSearch = trim((string) $request->query('import_search', ''))) {
            $importHistoryQuery->where(function ($q) use ($impSearch): void {
                $q->where('file_name', 'like', "%{$impSearch}%")
                    ->orWhere('rollback_metadata', 'like', "%{$impSearch}%");
            });
        }

        $importHistoryLogs = $importHistoryQuery->paginate(15, ['*'], 'imports_page')->withQueryString();

        return view('admin.audit-logs', compact('logs', 'users', 'importHistoryLogs'));
    }

    public function storage()
    {
        $metrics = $this->storageService->getStorageMetrics();
        $recentFiles = StorageRecord::with('uploader')->latest()->paginate(25);

        $savedOverflowMeta = ['endpoint' => '', 'bucket' => '', 'region' => 'auto'];
        try {
            $enc = SystemSetting::getValue('overflow_s3_credentials');
            if (! empty($enc)) {
                $dec = json_decode(Crypt::decryptString((string) $enc), true);
                if (is_array($dec)) {
                    $savedOverflowMeta = [
                        'endpoint' => (string) ($dec['endpoint'] ?? ''),
                        'bucket' => (string) ($dec['bucket'] ?? ''),
                        'region' => (string) ($dec['region'] ?? 'auto'),
                    ];
                }
            }
        } catch (\Throwable) {
            // Ignore undecryptable legacy setting
        }

        $pendingExternalResumesCount = app(ExportImportService::class)->countPendingExternalResumes();
        $recentImportLogs = ImportExportLog::with(['user:id,name', 'revertedBy:id,name'])
            ->where('operation_type', 'import')
            ->where('entity_type', 'candidates')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $vaultBackupParts = $this->backupService->getLocalVaultBackupParts();

        return view('admin.storage', compact('metrics', 'recentFiles', 'savedOverflowMeta', 'pendingExternalResumesCount', 'recentImportLogs', 'vaultBackupParts'));
    }

    public function updateOverflowStorage(Request $request)
    {
        $data = $request->validate([
            'overflow_switch_percent' => ['required', 'numeric', 'min:10', 'max:99'],
            'endpoint' => ['nullable', 'url', 'max:255'],
            'bucket' => ['required', 'string', 'max:150'],
            'region' => ['required', 'string', 'max:60'],
            'key' => ['required', 'string', 'max:200'],
            'secret' => ['required', 'string', 'max:255'],
        ]);

        $credentials = [
            'endpoint' => $data['endpoint'] ?? '',
            'bucket' => trim($data['bucket']),
            'region' => trim($data['region']),
            'key' => trim($data['key']),
            'secret' => trim($data['secret']),
            'use_path_style_endpoint' => true,
        ];

        SystemSetting::setValue('overflow_switch_percent', (string) $data['overflow_switch_percent'], 'storage', 'string', Auth::id());
        SystemSetting::setValue('overflow_storage_enabled', '1', 'storage', 'boolean', Auth::id());
        SystemSetting::setValue(
            'overflow_s3_credentials',
            Crypt::encryptString((string) json_encode($credentials)),
            'storage',
            'string',
            Auth::id()
        );
        Storage::forgetDisk($this->storageService->getOverflowDiskName());

        AuditService::log('storage.overflow_configured', 'SystemSetting', null, null, [
            'bucket' => $credentials['bucket'],
            'endpoint' => $credentials['endpoint'],
            'switch_percent' => $data['overflow_switch_percent'],
        ]);

        return back()->with('success', "Storage #2 Auto-Overflow connected (Bucket: {$credentials['bucket']}, Auto-Switch at {$data['overflow_switch_percent']}%).");
    }

    public function updateStorageLimits(Request $request)
    {
        $data = $request->validate([
            'max_file_upload_mb' => ['required', 'numeric', 'min:0.5', 'max:50'],
            'primary_quota_gb' => ['required', 'numeric', 'min:1', 'max:500'],
            'overflow_quota_gb' => ['required', 'numeric', 'min:0', 'max:10000'],
        ]);

        $maxKb = (int) round(((float) $data['max_file_upload_mb']) * 1024);
        $primaryBytes = (int) round(((float) $data['primary_quota_gb']) * 1073741824);
        $overflowBytes = (int) round(((float) $data['overflow_quota_gb']) * 1073741824);

        SystemSetting::setValue('max_file_upload_kb', (string) $maxKb, 'storage', 'integer', Auth::id());
        SystemSetting::setValue('storage_quota_bytes', (string) $primaryBytes, 'storage', 'integer', Auth::id());
        SystemSetting::setValue('overflow_quota_bytes', (string) $overflowBytes, 'storage', 'integer', Auth::id());

        $org = Organisation::first();
        if ($org) {
            $org->update(['storage_quota_bytes' => $primaryBytes]);
        }

        AuditService::log('storage.limits_updated', 'SystemSetting', null, null, [
            'max_file_upload_mb' => (float) $data['max_file_upload_mb'],
            'primary_quota_gb' => (float) $data['primary_quota_gb'],
            'overflow_quota_gb' => (float) $data['overflow_quota_gb'],
        ]);

        return back()->with('success', "Upload & Storage Guardrails saved: Max File Size = {$data['max_file_upload_mb']} MB, Storage #1 = {$data['primary_quota_gb']} GB.");
    }

    public function downloadLocalBackup(Request $request)
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(300);

        $scope = (string) $request->input('scope', 'database');

        try {
            if ($scope === 'vault_part') {
                $part = max(1, (int) $request->input('part', 1));
                $bundle = $this->backupService->createVaultPartZip($part);
            } else {
                $includeVaultFiles = $scope === 'full';
                $bundle = $this->backupService->createLocalEmergencyZip($includeVaultFiles);
            }
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'Backup download failed: '.$e->getMessage());
        }

        return response()
            ->download($bundle['path'], $bundle['filename'], [
                'Content-Type' => 'application/zip',
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            ])
            ->deleteFileAfterSend(true);
    }

    public function initCompleteBackup()
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(120);

        try {
            $result = $this->backupService->initCompleteBackupBuild();

            return response()->json(['ok' => true, ...$result]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['ok' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function appendCompleteBackupChunk(Request $request)
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(120);

        $data = $request->validate([
            'token' => ['required', 'string', 'min:12', 'max:64'],
            'batch_size' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);

        try {
            $result = $this->backupService->appendCompleteBackupChunk(
                (string) $data['token'],
                (int) ($data['batch_size'] ?? 55)
            );

            return response()->json(['ok' => true, ...$result]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['ok' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function finalizeCompleteBackup(Request $request)
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(120);

        $data = $request->validate([
            'token' => ['required', 'string', 'min:12', 'max:64'],
        ]);

        try {
            $ready = $this->backupService->finalizeCompleteBackupBuild((string) $data['token']);
            $ready['download_url'] = route('admin.storage.backup-builder.download', ['token' => $ready['token']]);
            $ready['delete_url'] = route('admin.storage.backup-builder.delete', ['token' => $ready['token']]);

            return response()->json(['ok' => true, ...$ready]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['ok' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function downloadCompleteBackup(string $token)
    {
        @set_time_limit(0);

        $bundle = $this->backupService->resolveReadyBackupZip($token);
        if (! $bundle) {
            return redirect()->route('admin.storage')->with('error', 'Backup ZIP expired or not found. Click "Build & Download Complete ATS Backup" to create a fresh one.');
        }

        return response()->download($bundle['path'], $bundle['filename'], [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Accept-Ranges' => 'bytes',
        ]);
    }

    public function deleteCompleteBackup(string $token)
    {
        $this->backupService->deleteReadyBackupZip($token);

        return response()->json(['ok' => true]);
    }

    public function backups()
    {
        $backups = BackupLog::with('triggerer')->latest()->paginate(20);
        $externalConfigured = $this->backupService->isExternalDestinationConfigured();

        return view('admin.backups', compact('backups', 'externalConfigured'));
    }

    public function runBackup(Request $request)
    {
        $log = $this->backupService->createEncryptedBackup($request->input('backup_type', 'full'));

        return back()->with('success', "Encrypted backup [{$log->backup_code}] created and verified (SHA-256: ".substr($log->sha256_checksum, 0, 16).'...).');
    }

    public function restoreBackup(BackupLog $backupLog)
    {
        $summary = $this->backupService->verifyAndRestoreBackup($backupLog);

        return back()->with(
            'success',
            "Backup [{$summary['backup_code']}] verified and restored ({$summary['restored_records']} records, {$summary['restored_files']} files recovered)."
        );
    }

    public function recovery()
    {
        $deletedCandidates = Candidate::onlyTrashed()->latest('deleted_at')->get();
        $deletedJobs = JobRequirement::onlyTrashed()->with('client')->latest('deleted_at')->get();
        $deletedClients = Client::onlyTrashed()->latest('deleted_at')->get();

        return view('admin.recovery', compact('deletedCandidates', 'deletedJobs', 'deletedClients'));
    }

    public function restoreDeletedRecord(Request $request)
    {
        $data = $request->validate([
            'type' => ['required', 'in:candidate,job,client'],
            'id' => ['required', 'integer'],
        ]);

        $model = match ($data['type']) {
            'candidate' => Candidate::onlyTrashed()->findOrFail($data['id']),
            'job' => JobRequirement::onlyTrashed()->findOrFail($data['id']),
            'client' => Client::onlyTrashed()->findOrFail($data['id']),
        };

        $model->restore();
        AuditService::log('record.restored', $model, $model->id, ['deleted_at' => 'trashed'], ['deleted_at' => null]);

        return back()->with('success', ucfirst($data['type']).' record restored successfully.');
    }

    public function systemHealth()
    {
        $dbConnected = false;
        try {
            DB::connection()->getPdo();
            $dbConnected = true;
        } catch (\Throwable) {
            $dbConnected = false;
        }

        $storageMetrics = $this->storageService->getStorageMetrics();
        $lastBackup = BackupLog::where('status', 'completed')->orWhere('status', 'restored')->latest('completed_at')->first();
        $failedBackupsCount = BackupLog::where('status', 'failed')->count();
        $failedJobsCount = DB::table('failed_jobs')->count();
        $pendingQueueCount = DB::table('jobs')->count();
        $externalBackupReady = $this->backupService->isExternalDestinationConfigured();

        $health = [
            'app_version' => '1.1.0-enterprise',
            'php_version' => PHP_VERSION,
            'laravel_version' => app()->version(),
            'environment' => app()->environment(),
            'timezone' => config('app.timezone'),
            'db_connected' => $dbConnected,
            'db_driver' => DB::connection()->getDriverName(),
            'storage_metrics' => $storageMetrics,
            'last_backup' => $lastBackup,
            'failed_backups_count' => $failedBackupsCount,
            'failed_jobs_count' => $failedJobsCount,
            'pending_queue_count' => $pendingQueueCount,
            'mail_mailer' => config('mail.default'),
            'external_backup_ready' => $externalBackupReady,
        ];

        return view('admin.system-health', compact('health'));
    }
}
