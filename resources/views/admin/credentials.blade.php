@extends('layouts.app')
@section('title', 'Login credentials')
@section('page_title', 'Login Credentials Vault')
@section('page_subtitle', 'Super-Admin-only encrypted directory of issued login IDs and passwords for Recruiters, Managers, Team Leaders, and Client HR.')

@section('content')
<div class="space-y-5 text-xs">
    <div class="p-4 rounded-xl bg-blue-50 border border-blue-200 text-slate-700 space-y-1">
        <div class="font-bold text-slate-900">Private AES-256 Encrypted Vault (Super Admin Only)</div>
        <p>Whenever you add a <strong>Recruiter, Team Leader, Manager</strong> (in <a href="{{ route('admin.users') }}" class="text-blue-700 font-semibold underline">Users</a>) or a <strong>Client HR Portal login</strong> (in <a href="{{ route('clients.index') }}" class="text-blue-700 font-semibold underline">Clients</a>), its login ID and admin-issued password are encrypted and listed here automatically. Once a user changes their own personal password, it is hidden for privacy—and you can issue a fresh password anytime in one click.</p>
        <p class="text-[11px] text-slate-500">Note: Job applicants in the <strong>Candidates</strong> module (<code>CND-...</code>) do not log into the CRM and do not require passwords; their profiles and resumes are managed by your recruiters.</p>
    </div>

    @if(session('issued_credential_once'))
        @php($ic = session('issued_credential_once'))
        <div class="p-4 rounded-xl bg-emerald-50 border border-emerald-200 space-y-1.5">
            <div class="font-bold text-emerald-900">New Login Password Issued — {{ $ic['name'] }} ({{ $ic['role'] }})</div>
            <div class="flex flex-wrap items-center gap-4 font-mono text-xs bg-white p-2.5 rounded-lg border border-emerald-200 text-slate-900">
                <span><strong>Login URL:</strong> <span class="select-all">{{ route('login') }}</span></span>
                <span><strong>Email:</strong> <span class="select-all">{{ $ic['email'] }}</span></span>
                <span><strong>Password:</strong> <span class="select-all font-bold text-[#D3003B]">{{ $ic['password'] }}</span></span>
            </div>
        </div>
    @endif

    <div class="flex flex-wrap items-center justify-between gap-3 bg-white p-4 rounded-xl border border-slate-200">
        <form method="GET" action="{{ route('admin.credentials') }}" class="flex flex-wrap items-center gap-2.5">
            <input type="text" name="search" value="{{ request('search') }}" placeholder="Search name, email, employee code..." class="px-3 py-1.5 rounded-lg border border-slate-300 bg-white w-64">
            <select name="role_id" class="px-3 py-1.5 rounded-lg border border-slate-300 bg-white">
                <option value="">All Roles</option>
                @foreach($roles as $r)
                    <option value="{{ $r->id }}" {{ request('role_id') == $r->id ? 'selected' : '' }}>{{ $r->name }}</option>
                @endforeach
            </select>
            <button type="submit" class="px-3.5 py-1.5 rounded-lg bg-[#0B1528] text-white font-semibold">Filter</button>
            @if(request()->anyFilled(['search', 'role_id']))
                <a href="{{ route('admin.credentials') }}" class="px-3 py-1.5 rounded-lg border border-slate-300 bg-white text-slate-600 font-semibold hover:bg-slate-50">Reset</a>
            @endif
        </form>
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('admin.credentials.download', ['format' => 'csv']) }}" class="px-3.5 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-semibold">
                ↓ Download Live Credentials (CSV)
            </a>
            <a href="{{ route('admin.credentials.download', ['format' => 'txt']) }}" class="px-3.5 py-2 rounded-lg bg-violet-600 hover:bg-violet-700 text-white font-semibold">
                ↓ Download TXT Table
            </a>
            <a href="{{ route('admin.users', ['create' => 1]) }}" class="px-4 py-2 rounded-lg bg-[#D3003B] text-white font-semibold">+ Add Recruiter / User</a>
        </div>
    </div>

    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-50 text-slate-500 uppercase text-[10px]">
                    <tr>
                        <th class="px-4 py-3">Code & User</th>
                        <th class="px-4 py-3">Role & Workspace</th>
                        <th class="px-4 py-3">Login ID (Email)</th>
                        <th class="px-4 py-3">Issued Password</th>
                        <th class="px-4 py-3">Source / Updated</th>
                        <th class="px-4 py-3 text-right">Set / Regenerate Password</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 tabular-nums">
                    @forelse($users as $u)
                        @php($entry = $vaultMap[(string) $u->id] ?? null)
                        @php($issuedPassword = $entry['password'] ?? null)
                        <tr class="hover:bg-slate-50" x-data="{ reveal: false, copied: false }">
                            <td class="px-4 py-3 whitespace-nowrap">
                                <div class="font-mono font-bold text-[#D3003B]">{{ $u->employee_code }}</div>
                                <div class="font-bold text-slate-900">{{ $u->name }}</div>
                                @if(!$u->is_active)
                                    <span class="inline-block mt-0.5 px-1.5 py-0.5 rounded bg-rose-100 text-rose-700 text-[10px] font-bold">Deactivated</span>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <span class="px-2 py-0.5 rounded bg-blue-100 text-blue-800 text-[10px] font-bold uppercase">{{ $u->role?->name }}</span>
                                <div class="text-[11px] text-slate-500 mt-1">{{ $u->team?->name ?? $u->client?->company_name ?? 'Internal Workspace' }}</div>
                            </td>
                            <td class="px-4 py-3 font-mono text-slate-900 select-all whitespace-nowrap">{{ $u->email }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                @if($issuedPassword)
                                    <div class="inline-flex items-center gap-2">
                                        <code class="px-2.5 py-1 rounded bg-slate-100 border border-slate-200 font-mono font-bold text-slate-900 select-all" x-text="reveal ? {{ Js::from($issuedPassword) }} : '••••••••••••'"></code>
                                        <button type="button" @click="reveal = !reveal" class="px-2 py-1 rounded border border-slate-300 bg-white hover:bg-slate-50 text-[11px] font-semibold" x-text="reveal ? 'Hide' : 'Show'"></button>
                                        <button type="button"
                                                @click="navigator.clipboard.writeText({{ Js::from("OrbiTouch ATS Login\nURL: " . route('login') . "\nEmail: " . $u->email . "\nPassword: " . $issuedPassword) }}); copied = true; setTimeout(() => copied = false, 2000)"
                                                class="px-2 py-1 rounded bg-blue-50 hover:bg-blue-100 text-blue-800 border border-blue-200 text-[11px] font-semibold"
                                                x-text="copied ? 'Copied!' : 'Copy'"></button>
                                    </div>
                                @elseif(($entry['status'] ?? '') === 'changed_by_user')
                                    <span class="px-2 py-1 rounded bg-emerald-50 text-emerald-700 border border-emerald-200 text-[11px] font-medium">Changed personally by user</span>
                                @else
                                    <span class="text-slate-400 text-[11px]">Not recorded yet — generate right →</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-[11px] text-slate-500">
                                <div>{{ $entry['source'] ?? 'Existing Account' }}</div>
                                @if(!empty($entry['updated_at']))
                                    <div class="text-[10px] text-slate-400">{{ $entry['updated_at'] }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                <form method="POST" action="{{ route('admin.credentials.reset', $u) }}" class="inline-flex items-center gap-1.5">
                                    @csrf
                                    <input type="text" name="new_password" placeholder="Custom or blank=auto" class="w-36 px-2.5 py-1 rounded border border-slate-300 bg-white font-mono text-[11px]">
                                    <button type="submit" class="px-2.5 py-1 rounded bg-[#0B1528] hover:bg-slate-800 text-white font-semibold text-[11px]">
                                        Set / Generate
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-4 py-8 text-center text-slate-400">No user accounts match your filter.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
