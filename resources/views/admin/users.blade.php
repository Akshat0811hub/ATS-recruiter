@extends('layouts.app')
@section('title', 'Manage Team')
@section('hide_page_header', true)

@section('content')
<div x-data="{
    showCreateUser: {{ request()->boolean('create') || ($errors->any() && old('_form') === 'create_user') ? 'true' : 'false' }},
    editUser: null,
    deleteTarget: null,
    assignTlTarget: null,
    assignRecruiterIds: [],
    revealedPasswords: {}
}" class="space-y-5">

    <!-- IntelloHire Style Header -->
    <div class="flex flex-wrap items-center justify-between gap-3 border-b-2 border-violet-600 pb-3">
        <div class="flex items-center gap-3">
            <h1 class="text-lg font-bold text-slate-900 sm:text-xl">
                Manage Team : ({{ $users->total() }})
            </h1>
            <span class="hidden rounded-full bg-violet-100 px-2.5 py-0.5 text-xs font-semibold text-violet-800 sm:inline-flex">
                Admins · Managers · Team Leaders · Recruiters
            </span>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <a href="{{ route('admin.credentials.download', ['format' => 'csv']) }}" class="btn-secondary text-xs">
                <x-icon name="download" class="size-4 text-emerald-600" />
                Credentials File (CSV)
            </a>
            <a href="{{ route('admin.credentials.download', ['format' => 'txt']) }}" class="btn-secondary text-xs">
                <x-icon name="document" class="size-4 text-violet-600" />
                Credentials TXT
            </a>
            <a href="{{ route('admin.credentials') }}" class="btn-secondary text-xs">
                <x-icon name="shield" class="size-4 text-violet-600" />
                Password Vault
            </a>
            <button type="button" @click="showCreateUser = true" class="btn-emerald text-xs">
                <x-icon name="plus" class="size-4" />
                Add Employee
            </button>
        </div>
    </div>

    @if(session('issued_credential_once'))
        @php
            $ic = session('issued_credential_once');
        @endphp
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-xs shadow-2xs">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="font-bold text-emerald-900">Employee Login Ready — {{ $ic['name'] }} ({{ $ic['role'] }})</div>
                <a href="{{ route('admin.credentials') }}" class="font-semibold text-emerald-800 underline">View All Saved Passwords →</a>
            </div>
            <div class="mt-2 flex flex-wrap items-center gap-5 rounded-lg border border-emerald-200 bg-white p-2.5 font-mono text-xs text-slate-900">
                <span><strong>Email:</strong> <span class="select-all">{{ $ic['email'] }}</span></span>
                <span><strong>Password:</strong> <span class="select-all font-bold text-violet-700">{{ $ic['password'] }}</span></span>
            </div>
        </div>
    @endif

    @if(session('invitation_link_once'))
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-xs">
            <div class="font-bold text-amber-900">One-Time Account Invitation Link Generated</div>
            <div class="mt-1.5 rounded-lg border border-amber-200 bg-white p-2 font-mono text-[11px] break-all select-all text-slate-900">{{ session('invitation_link_once') }}</div>
        </div>
    @endif

    <!-- Search & Role Filter Bar -->
    <div class="panel p-4">
        <form method="GET" action="{{ route('admin.users') }}" class="grid grid-cols-1 gap-3 sm:grid-cols-12">
            <div class="sm:col-span-6">
                <label class="mb-1 block text-xs font-semibold text-slate-600">Search Employee</label>
                <input type="text" name="search" value="{{ request('search') }}" placeholder="Search by name, email, phone number or employee code..." class="field text-xs">
            </div>
            <div class="sm:col-span-4">
                <label class="mb-1 block text-xs font-semibold text-slate-600">Filter By Role</label>
                <select name="role_id" class="field text-xs">
                    <option value="">All Roles (Admin, Team Leader, Recruiter...)</option>
                    @foreach($roles as $r)
                        <option value="{{ $r->id }}" @selected(request('role_id') == $r->id)>{{ $r->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex items-end gap-2 sm:col-span-2">
                <button type="submit" class="h-10 flex-1 rounded-lg border border-emerald-500 bg-emerald-50 px-4 text-xs font-semibold text-emerald-700 transition hover:bg-emerald-600 hover:text-white">
                    Filter
                </button>
                @if(request()->anyFilled(['search', 'role_id']))
                    <a href="{{ route('admin.users') }}" class="btn-secondary h-10 px-3 text-xs">Reset</a>
                @endif
            </div>
        </form>
    </div>

    <!-- Team Members Table -->
    <div class="panel overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="border-b border-slate-200 bg-slate-50/90 text-[11px] font-bold text-slate-600 uppercase">
                    <tr>
                        <th class="px-4 py-3">Employee</th>
                        <th class="px-4 py-3">Email & Phone</th>
                        <th class="px-4 py-3">Role & Team</th>
                        <th class="px-4 py-3 text-center">Assigned Jobs</th>
                        <th class="px-4 py-3">Password</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 tabular-nums">
                    @forelse($users as $u)
                        @php
                            $vaultEntry = $vaultMap[$u->id] ?? null;
                            $savedPwd = $vaultEntry['password'] ?? null;
                            $roleSlug = $u->role?->slug ?? 'recruiter';
                            $roleBadgeClass = match ($roleSlug) {
                                'super_admin' => 'bg-violet-100 text-violet-800 border-violet-200',
                                'manager' => 'bg-indigo-100 text-indigo-800 border-indigo-200',
                                'team_leader' => 'bg-sky-100 text-sky-800 border-sky-200',
                                'client' => 'bg-amber-100 text-amber-800 border-amber-200',
                                default => 'bg-emerald-100 text-emerald-800 border-emerald-200',
                            };
                        @endphp
                        <tr class="transition hover:bg-violet-50/30">
                            <td class="px-4 py-3.5">
                                <div class="flex items-center gap-3">
                                    <span class="flex size-9 shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-violet-600 to-indigo-600 text-xs font-bold text-white">
                                        {{ strtoupper(mb_substr($u->name, 0, 1)) }}
                                    </span>
                                    <div>
                                        <div class="font-bold text-slate-900">{{ $u->name }}</div>
                                        <div class="text-[11px] text-slate-500">
                                            <span class="font-mono font-semibold text-violet-700">{{ $u->employee_code }}</span>
                                            @if($u->designation) · {{ $u->designation }} @endif
                                        </div>
                                    </div>
                                </div>
                            </td>

                            <td class="px-4 py-3.5">
                                <div class="font-semibold text-slate-800">{{ $u->email }}</div>
                                <div class="mt-0.5 text-[11px] text-slate-500">
                                    {{ $u->phone ?: 'No phone added' }}
                                </div>
                            </td>

                            <td class="px-4 py-3.5">
                                <span class="inline-flex rounded-md border px-2 py-0.5 text-[10px] font-bold uppercase {{ $roleBadgeClass }}">
                                    {{ $u->role?->name ?? 'Recruiter' }}
                                </span>
                                @if($roleSlug === 'recruiter')
                                    <div class="mt-1 text-[11px]">
                                        @if($u->teamLeader)
                                            <span class="inline-flex items-center gap-1 rounded bg-sky-50 px-1.5 py-0.5 font-semibold text-sky-800 border border-sky-200">
                                                Under TL: {{ $u->teamLeader->name }}
                                            </span>
                                        @else
                                            <span class="text-slate-400">No TL assigned</span>
                                        @endif
                                    </div>
                                @elseif($roleSlug === 'team_leader')
                                    <div class="mt-1.5 flex flex-wrap items-center gap-1.5 text-[11px]">
                                        <span class="inline-flex rounded bg-emerald-50 px-1.5 py-0.5 font-semibold text-emerald-800 border border-emerald-200">
                                            {{ $u->managed_recruiters_count ?? 0 }} Recruiters
                                        </span>
                                        <button type="button"
                                                @click="assignTlTarget = {{ Js::from(['id' => $u->id, 'name' => $u->name]) }}; assignRecruiterIds = {{ Js::from($u->managedRecruiters->pluck('id')->map(fn ($id) => (int) $id)->values()->all()) }}"
                                                class="rounded border border-violet-300 bg-violet-50 px-2 py-0.5 text-[10px] font-bold text-violet-700 hover:bg-violet-600 hover:text-white">
                                            Assign Recruiters
                                        </button>
                                    </div>
                                @else
                                    <div class="mt-1 text-[11px] text-slate-500">
                                        {{ $u->team?->name ?? $u->client?->company_name ?? 'All General Pool' }}
                                    </div>
                                @endif
                            </td>

                            <td class="px-4 py-3.5 text-center">
                                <a href="{{ route('jobs.index', ['recruiter_id' => $u->id]) }}" class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-bold text-slate-700 hover:bg-violet-100 hover:text-violet-800">
                                    {{ $u->active_jobs_count ?? 0 }} Jobs
                                </a>
                            </td>

                            <td class="px-4 py-3.5 whitespace-nowrap">
                                @if($savedPwd)
                                    <div class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-2 py-1 font-mono text-[11px]">
                                        <span x-show="!revealedPasswords[{{ $u->id }}]" class="text-slate-400">••••••••</span>
                                        <span x-show="revealedPasswords[{{ $u->id }}]" x-cloak class="select-all font-bold text-violet-800">{{ $savedPwd }}</span>
                                        <button type="button" @click="revealedPasswords[{{ $u->id }}] = !revealedPasswords[{{ $u->id }}]" class="text-slate-500 hover:text-violet-700" title="Show or hide password">
                                            <x-icon name="eye" class="size-3.5" />
                                        </button>
                                    </div>
                                @else
                                    <span class="text-[11px] text-slate-400">Set personally · Use Edit to reset</span>
                                @endif
                            </td>

                            <td class="px-4 py-3.5 whitespace-nowrap">
                                <span class="rounded-full px-2.5 py-0.5 text-[10px] font-bold uppercase {{ $u->is_active ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800' }}">
                                    {{ $u->is_active ? 'Active' : 'Deactivated' }}
                                </span>
                            </td>

                            <td class="px-4 py-3.5 text-right whitespace-nowrap">
                                <div class="inline-flex items-center gap-1.5">
                                    <button type="button"
                                            @click="editUser = {{ Js::from([
                                                'id' => $u->id,
                                                'name' => $u->name,
                                                'email' => $u->email,
                                                'phone' => $u->phone ?? '',
                                                'designation' => $u->designation ?? '',
                                                'role_id' => $u->role_id,
                                                'team_id' => $u->team_id ?? '',
                                                'reporting_manager_id' => $u->reporting_manager_id ?? '',
                                                'client_id' => $u->client_id ?? '',
                                                'daily_sourcing_target' => $u->daily_sourcing_target,
                                                'daily_call_target' => $u->daily_call_target,
                                                'daily_submission_target' => $u->daily_submission_target,
                                            ]) }}"
                                            class="inline-flex items-center gap-1 rounded-lg border border-violet-200 bg-violet-50 px-2.5 py-1.5 text-[11px] font-semibold text-violet-800 transition hover:bg-violet-600 hover:text-white">
                                        <x-icon name="edit" class="size-3.5" />
                                        Edit
                                    </button>

                                    @if($u->id !== auth()->id())
                                        <form method="POST" action="{{ route('admin.users.toggle-status', $u) }}" class="inline">
                                            @csrf
                                            <button type="submit" class="rounded-lg px-2.5 py-1.5 text-[11px] font-semibold {{ $u->is_active ? 'bg-amber-100 text-amber-800 hover:bg-amber-200' : 'bg-emerald-100 text-emerald-800 hover:bg-emerald-200' }}">
                                                {{ $u->is_active ? 'Pause' : 'Activate' }}
                                            </button>
                                        </form>

                                        <button type="button"
                                                @click="deleteTarget = {{ Js::from(['id' => $u->id, 'name' => $u->name, 'email' => $u->email]) }}"
                                                class="inline-flex items-center rounded-lg bg-rose-50 px-2 py-1.5 text-[11px] font-semibold text-rose-700 transition hover:bg-rose-600 hover:text-white"
                                                title="Delete employee">
                                            <x-icon name="trash" class="size-3.5" />
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-4 py-10 text-center text-slate-400">No employees match your filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($users->hasPages())
            <div class="border-t border-slate-100 p-4">{{ $users->links() }}</div>
        @endif
    </div>

    <!-- Add Employee Modal -->
    <div x-show="showCreateUser" x-cloak role="dialog" aria-modal="true" aria-label="Add employee" @keydown.escape.window="showCreateUser = false" class="dialog-backdrop">
        <div @click.away="showCreateUser = false" class="w-full max-w-2xl rounded-2xl border border-slate-200 bg-white p-6 text-xs shadow-2xl">
            <div class="flex items-center justify-between border-b border-slate-200 pb-3">
                <div>
                    <h3 class="text-base font-bold text-slate-900">Add New Employee / Team Member</h3>
                    <p class="text-xs text-slate-500">Set their email, phone, password, and role (Recruiter, Team Leader, Manager, or Admin).</p>
                </div>
                <button type="button" @click="showCreateUser = false" class="icon-button">✕</button>
            </div>

            <form method="POST" action="{{ route('admin.users.store') }}" class="mt-4 space-y-4">
                @csrf
                <input type="hidden" name="_form" value="create_user">
                <div class="grid grid-cols-1 gap-3.5 sm:grid-cols-2">
                    <div>
                        <label class="mb-1 block font-semibold text-slate-700">Employee Full Name *</label>
                        <input type="text" name="name" value="{{ old('name') }}" required placeholder="e.g. Sakshi Kaur" class="field text-xs">
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold text-slate-700">Work Email Address *</label>
                        <input type="email" name="email" value="{{ old('email') }}" required placeholder="sakshi@orbitouch-hr.com" class="field text-xs">
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold text-slate-700">Phone / Mobile Number</label>
                        <input type="text" name="phone" value="{{ old('phone') }}" placeholder="+91 98XXXXXXXX" class="field text-xs">
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold text-slate-700">Role (Recruiter / TL / Admin) *</label>
                        @php
                            $defaultRoleId = old('role_id', $roles->firstWhere('slug', 'recruiter')?->id);
                        @endphp
                        <select name="role_id" required class="field text-xs font-semibold">
                            @foreach($roles as $r)
                                <option value="{{ $r->id }}" {{ $defaultRoleId == $r->id ? 'selected' : '' }}>
                                    {{ $r->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold text-slate-700">Login Password *</label>
                        <input type="text" name="password" autocomplete="new-password" placeholder="Enter password (or leave blank to auto-generate)" class="field font-mono text-xs">
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold text-slate-700">Designation</label>
                        <input type="text" name="designation" value="{{ old('designation', 'Talent Acquisition Executive') }}" class="field text-xs">
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold text-slate-700">Assign Under Team Leader (For Recruiters)</label>
                        <select name="reporting_manager_id" class="field text-xs">
                            <option value="">-- No Team Leader Assigned --</option>
                            @foreach($teamLeaders ?? [] as $tl)
                                <option value="{{ $tl->id }}" @selected(old('reporting_manager_id') == $tl->id)>{{ $tl->name }} (TL)</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold text-slate-700">Team (Optional)</label>
                        <select name="team_id" class="field text-xs">
                            <option value="">-- General Recruitment Pool --</option>
                            @foreach($teams as $tm)
                                <option value="{{ $tm->id }}" @selected(old('team_id') == $tm->id)>{{ $tm->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold text-slate-700">Client Org (Only if Role = Client HR)</label>
                        <select name="client_id" class="field text-xs">
                            <option value="">-- Internal OrbiTouch Employee --</option>
                            @foreach($clients as $cl)
                                <option value="{{ $cl->id }}" @selected(old('client_id') == $cl->id)>{{ $cl->company_name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 pt-3.5">
                    <label class="inline-flex items-center gap-2 text-slate-600">
                        <input type="checkbox" name="send_invitation" value="1">
                        <span>Also generate one-time invitation link</span>
                    </label>
                    <div class="flex gap-2">
                        <button type="button" @click="showCreateUser = false" class="btn-secondary text-xs">Cancel</button>
                        <button type="submit" class="btn-emerald text-xs">Save & Create Employee</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit Employee (Email, Password, Phone, Role, Targets) Modal -->
    <div x-show="editUser !== null" x-cloak role="dialog" aria-modal="true" aria-label="Edit employee" @keydown.escape.window="editUser = null" class="dialog-backdrop">
        <template x-if="editUser">
            <div @click.away="editUser = null" class="w-full max-w-2xl rounded-2xl border border-slate-200 bg-white p-6 text-xs shadow-2xl">
                <div class="flex items-center justify-between border-b border-slate-200 pb-3">
                    <div>
                        <h3 class="text-base font-bold text-slate-900">Edit Employee Details, Email, Role & Password</h3>
                        <p class="text-xs text-slate-500" x-text="'Updating ' + editUser.name"></p>
                    </div>
                    <button type="button" @click="editUser = null" class="icon-button">✕</button>
                </div>

                <form method="POST" :action="'{{ url('/admin/users') }}/' + editUser.id" class="mt-4 space-y-4">
                    @csrf
                    @method('PUT')
                    <div class="grid grid-cols-1 gap-3.5 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Full Name *</label>
                            <input type="text" name="name" x-model="editUser.name" required class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Email Address *</label>
                            <input type="email" name="email" x-model="editUser.email" required class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Phone Number</label>
                            <input type="text" name="phone" x-model="editUser.phone" placeholder="+91 98XXXXXXXX" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Role (Recruiter / Team Leader / Admin) *</label>
                            <select name="role_id" x-model="editUser.role_id" required class="field text-xs font-semibold">
                                @foreach($roles as $r)
                                    <option value="{{ $r->id }}">{{ $r->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">New Password (Optional)</label>
                            <input type="text" name="password" autocomplete="new-password" placeholder="Type new password to change, or leave blank" class="field font-mono text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Designation</label>
                            <input type="text" name="designation" x-model="editUser.designation" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Assign Under Team Leader (For Recruiters)</label>
                            <select name="reporting_manager_id" x-model="editUser.reporting_manager_id" class="field text-xs">
                                <option value="">-- No Team Leader Assigned --</option>
                                @foreach($teamLeaders ?? [] as $tl)
                                    <option value="{{ $tl->id }}">{{ $tl->name }} (TL)</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Team</label>
                            <select name="team_id" x-model="editUser.team_id" class="field text-xs">
                                <option value="">-- General Pool --</option>
                                @foreach($teams as $tm)
                                    <option value="{{ $tm->id }}">{{ $tm->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Client Organisation (if Client HR)</label>
                            <select name="client_id" x-model="editUser.client_id" class="field text-xs">
                                <option value="">-- Internal Staff --</option>
                                @foreach($clients as $cl)
                                    <option value="{{ $cl->id }}">{{ $cl->company_name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Daily Sourcing Target</label>
                            <input type="number" min="0" name="daily_sourcing_target" x-model="editUser.daily_sourcing_target" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Daily Submission Target</label>
                            <input type="number" min="0" name="daily_submission_target" x-model="editUser.daily_submission_target" class="field text-xs">
                        </div>
                    </div>

                    <div class="flex justify-end gap-2 border-t border-slate-200 pt-3.5">
                        <button type="button" @click="editUser = null" class="btn-secondary text-xs">Cancel</button>
                        <button type="submit" class="btn-primary text-xs">Save Employee Changes</button>
                    </div>
                </form>
            </div>
        </template>
    </div>

    <!-- Assign Recruiters Under Team Leader Modal -->
    <div x-show="assignTlTarget !== null" x-cloak role="dialog" aria-modal="true" aria-label="Assign recruiters under team leader" @keydown.escape.window="assignTlTarget = null" class="dialog-backdrop">
        <template x-if="assignTlTarget">
            <div @click.away="assignTlTarget = null" class="w-full max-w-lg rounded-2xl border border-slate-200 bg-white p-6 text-xs shadow-2xl">
                <div class="flex items-center justify-between border-b border-slate-200 pb-3">
                    <div>
                        <h3 class="text-base font-bold text-slate-900">Assign Recruiters Under Team Leader</h3>
                        <p class="text-xs text-slate-500">
                            Team Leader: <strong class="text-violet-700" x-text="assignTlTarget.name"></strong> — selected recruiters will appear in this TL's dashboard & View As list.
                        </p>
                    </div>
                    <button type="button" @click="assignTlTarget = null" class="icon-button">✕</button>
                </div>

                <form method="POST" :action="'{{ url('/admin/users') }}/' + assignTlTarget.id + '/assign-recruiters'" class="mt-4 space-y-4">
                    @csrf
                    <div class="flex items-center justify-between">
                        <span class="font-semibold text-slate-700">Select Recruiters (<span x-text="assignRecruiterIds.length"></span> selected)</span>
                        <div class="flex gap-2">
                            <button type="button"
                                    @click="assignRecruiterIds = {{ Js::from(($allRecruiters ?? collect())->pluck('id')->map(fn ($id) => (int) $id)->values()->all()) }}"
                                    class="rounded border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-700 hover:bg-emerald-600 hover:text-white">
                                Select All
                            </button>
                            <button type="button"
                                    @click="assignRecruiterIds = []"
                                    class="rounded border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-slate-600 hover:bg-slate-100">
                                Clear
                            </button>
                        </div>
                    </div>

                    <div class="max-h-72 divide-y divide-slate-100 overflow-y-auto rounded-xl border border-slate-200">
                        @forelse($allRecruiters ?? [] as $rec)
                            <label class="flex cursor-pointer items-center justify-between gap-3 px-3.5 py-2.5 hover:bg-violet-50/50">
                                <span class="flex items-center gap-2.5">
                                    <input type="checkbox"
                                           name="recruiter_ids[]"
                                           value="{{ $rec->id }}"
                                           :checked="assignRecruiterIds.includes({{ $rec->id }})"
                                           @change="if ($event.target.checked) { if (!assignRecruiterIds.includes({{ $rec->id }})) assignRecruiterIds.push({{ $rec->id }}); } else { assignRecruiterIds = assignRecruiterIds.filter(i => i !== {{ $rec->id }}); }"
                                           class="size-4 rounded border-slate-300 text-violet-600 focus:ring-violet-500">
                                    <span>
                                        <span class="block font-semibold text-slate-900">{{ $rec->name }}</span>
                                        <span class="block text-[11px] text-slate-500">{{ $rec->email }}</span>
                                    </span>
                                </span>
                                @if($rec->teamLeader)
                                    <span class="rounded bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-600">
                                        Current TL: {{ $rec->teamLeader->name }}
                                    </span>
                                @else
                                    <span class="text-[10px] text-slate-400">Unassigned</span>
                                @endif
                            </label>
                        @empty
                            <div class="px-4 py-6 text-center text-slate-400">No active recruiters found.</div>
                        @endforelse
                    </div>

                    <div class="flex justify-end gap-2 border-t border-slate-200 pt-3.5">
                        <button type="button" @click="assignTlTarget = null" class="btn-secondary text-xs">Cancel</button>
                        <button type="submit" class="btn-emerald text-xs">Save TL Assignment</button>
                    </div>
                </form>
            </div>
        </template>
    </div>

    <!-- Confirm Delete Employee Modal -->
    <div x-show="deleteTarget !== null" x-cloak role="dialog" aria-modal="true" @keydown.escape.window="deleteTarget = null" class="dialog-backdrop">
        <template x-if="deleteTarget">
            <div @click.away="deleteTarget = null" class="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 text-xs shadow-2xl">
                <h3 class="text-base font-bold text-slate-900">Remove Employee from Team?</h3>
                <p class="mt-2 text-slate-600">
                    Are you sure you want to delete <strong class="text-slate-900" x-text="deleteTarget.name"></strong> (<span x-text="deleteTarget.email"></span>)?
                    Their historical candidates and submissions will remain safely preserved in the CRM.
                </p>
                <form method="POST" :action="'{{ url('/admin/users') }}/' + deleteTarget.id" class="mt-5 flex justify-end gap-2">
                    @csrf
                    @method('DELETE')
                    <button type="button" @click="deleteTarget = null" class="btn-secondary text-xs">Cancel</button>
                    <button type="submit" class="rounded-lg bg-rose-600 px-4 py-2 text-xs font-semibold text-white hover:bg-rose-700">
                        Yes, Delete Employee
                    </button>
                </form>
            </div>
        </template>
    </div>
</div>
@endsection
