@extends('layouts.app')
@section('title', 'Audit log')
@section('page_title', 'Audit log')
@section('page_subtitle', 'Review who changed records and when.')

@section('content')
{{-- Permanent Bulk Import Activity & Undo History (Never Deleted — Always Visible!) --}}
@if(isset($importHistoryLogs))
    <div id="bulk-import-history" class="mb-6 overflow-hidden rounded-xl border border-violet-200 bg-white text-xs shadow-2xs dark:border-slate-800 dark:bg-slate-900">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-violet-100 bg-violet-50/50 px-4 py-3 dark:border-slate-800 dark:bg-slate-800/40">
            <div>
                <h2 class="text-sm font-bold text-slate-900 dark:text-white">
                    📥 Permanent Bulk Import History ({{ $importHistoryLogs->total() }})
                </h2>
                <p class="mt-0.5 text-[11px] text-slate-500">
                    Har import batch humesha yahan record rahega — active ho ya delete/undo kar diya gaya ho. Kabhi bhi kisi active import ko 1-click me Undo kar sakte ho.
                </p>
            </div>
            <form method="GET" action="{{ route('admin.audit-logs') }}" class="flex items-center gap-2">
                <input type="text" name="import_search" value="{{ request('import_search') }}" placeholder="Search file or company..." class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs dark:border-slate-700 dark:bg-slate-900">
                <button type="submit" class="rounded-lg bg-violet-600 px-3 py-1.5 font-semibold text-white hover:bg-violet-700">Search</button>
                @if(request()->filled('import_search'))
                    <a href="{{ route('admin.audit-logs') }}" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 font-semibold text-slate-600">Reset</a>
                @endif
            </form>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-50 text-[10px] uppercase text-slate-500 dark:bg-slate-800/60">
                    <tr>
                        <th class="px-4 py-2.5">Batch &amp; File</th>
                        <th class="px-4 py-2.5">Company &amp; Stage</th>
                        <th class="px-4 py-2.5">Imported Summary</th>
                        <th class="px-4 py-2.5">Imported By</th>
                        <th class="px-4 py-2.5">History Status</th>
                        <th class="px-4 py-2.5 text-right">Undo / Delete</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 tabular-nums dark:divide-slate-800">
                    @forelse($importHistoryLogs as $imp)
                        @php
                            $meta = is_array($imp->rollback_metadata) ? $imp->rollback_metadata : [];
                            $candCnt = count((array) ($meta['created_candidate_ids'] ?? []));
                            $appCnt = count((array) ($meta['created_application_ids'] ?? []));
                            $jobCnt = count((array) ($meta['created_job_ids'] ?? []));
                            $isUndone = $imp->status === 'reverted' || $imp->reverted_at !== null;
                        @endphp
                        <tr class="{{ $isUndone ? 'bg-slate-50/70 text-slate-500' : 'hover:bg-violet-50/30' }}">
                            <td class="px-4 py-3">
                                <div class="font-bold text-slate-900 dark:text-white">
                                    <span class="mr-1 rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[10px] text-slate-600">#{{ $imp->id }}</span>
                                    {{ $imp->file_name }}
                                </div>
                                <div class="mt-0.5 text-[10px] text-slate-400">
                                    Imported: {{ $imp->created_at?->timezone('Asia/Kolkata')->format('d M Y, g:i A') }} IST
                                </div>
                            </td>
                            <td class="px-4 py-3">
                                @if(!empty($meta['client_name']))
                                    <span class="rounded bg-violet-100 px-2 py-0.5 text-[10px] font-bold text-violet-800">{{ $meta['client_name'] }}</span>
                                @else
                                    <span class="text-slate-400">Talent Pool / Single Job</span>
                                @endif
                                @if(!empty($meta['target_stage_label']))
                                    <div class="mt-0.5 text-[10px] font-semibold text-emerald-700">{{ $meta['target_stage_label'] }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <strong>{{ $imp->processed_rows }}</strong> / {{ $imp->total_rows }} rows
                                <div class="text-[10px] text-slate-500">
                                    {{ $candCnt }} candidates · {{ $appCnt }} apps{{ $jobCnt > 0 ? ' · '.$jobCnt.' new jobs' : '' }}
                                    @if($imp->duplicate_rows > 0) · {{ $imp->duplicate_rows }} dup skipped @endif
                                </div>
                            </td>
                            <td class="px-4 py-3">{{ $imp->user?->name ?? 'Admin' }}</td>
                            <td class="px-4 py-3">
                                @if($isUndone)
                                    <span class="inline-flex rounded-full bg-rose-100 px-2 py-0.5 text-[10px] font-bold text-rose-700">✓ Deleted / Undone</span>
                                    <div class="mt-0.5 text-[10px] text-slate-500">
                                        By {{ $imp->revertedBy?->name ?? 'Admin' }} · {{ $imp->reverted_at?->timezone('Asia/Kolkata')->format('d M Y, g:i A') }} IST
                                    </div>
                                @else
                                    <span class="inline-flex rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-800">Active ({{ ucwords(str_replace('_', ' ', (string) $imp->status)) }})</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right">
                                @if($imp->canUndo())
                                    <form method="POST" action="{{ route('candidates.import-undo', $imp) }}"
                                          onsubmit="return confirm('Delete / Undo import batch #{{ $imp->id }} ({{ addslashes($imp->file_name) }})? Saare {{ $appCnt }} applications, {{ $candCnt }} candidates, aur {{ $jobCnt }} auto-created jobs hat jayenge, lekin ye import history record humesha dikhta rahega.');">
                                        @csrf
                                        <button type="submit" class="rounded-lg bg-rose-600 px-3 py-1.5 text-[11px] font-bold text-white hover:bg-rose-700">
                                            ↩ Undo / Delete Import
                                        </button>
                                    </form>
                                @elseif($isUndone)
                                    <span class="text-[10px] font-semibold text-slate-400">Logged in History</span>
                                @else
                                    <span class="text-[10px] text-slate-400">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-4 py-6 text-center text-slate-400">No bulk candidate imports recorded yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($importHistoryLogs->hasPages())
            <div class="border-t border-slate-100 p-3 dark:border-slate-800">{{ $importHistoryLogs->links() }}</div>
        @endif
    </div>
@endif

<form method="GET" action="{{ route('admin.audit-logs') }}" class="mb-5 bg-white dark:bg-slate-900 p-4 rounded-xl border border-slate-200 dark:border-slate-800 flex flex-wrap items-center gap-2.5 text-xs">
    <input type="text" name="action" value="{{ request('action') }}" placeholder="Filter by action (e.g. candidate, import, backup)..." class="px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 bg-transparent w-72">
    <select name="user_id" class="px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900">
        <option value="">All Users</option>
        @foreach($users as $u)
            <option value="{{ $u->id }}" {{ request('user_id') == $u->id ? 'selected' : '' }}>{{ $u->name }}</option>
        @endforeach
    </select>
    <button type="submit" class="px-3.5 py-1.5 rounded-lg bg-[#0B1528] text-white font-semibold">Search Audit Trail</button>
    <a href="{{ route('admin.audit-logs', ['action' => 'candidates.import']) }}" class="rounded-lg border border-violet-200 bg-violet-50 px-3 py-1.5 font-semibold text-violet-700 hover:bg-violet-100">📥 Bulk Imports Only</a>
</form>

<div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden">
    <div class="overflow-x-auto">
        <table class="w-full text-left text-xs">
            <thead class="bg-slate-50 dark:bg-slate-800/60 text-slate-500 uppercase text-[10px]">
                <tr>
                    <th class="px-4 py-3">Timestamp (IST)</th>
                    <th class="px-4 py-3">User & Role</th>
                    <th class="px-4 py-3">Action</th>
                    <th class="px-4 py-3">Record</th>
                    <th class="px-4 py-3">Changes / Reason</th>
                    <th class="px-4 py-3">IP Address</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 dark:divide-slate-800 tabular-nums">
                @forelse($logs as $log)
                    <tr>
                        <td class="px-4 py-3 text-slate-500">{{ $log->created_at?->format('d M Y, H:i:s') }}</td>
                        <td class="px-4 py-3">
                            <div class="font-bold text-slate-900 dark:text-white">{{ $log->user_name }}</div>
                            <div class="text-[10px] uppercase text-slate-400">{{ $log->user_role }}</div>
                        </td>
                        <td class="px-4 py-3 font-mono font-bold text-[#D3003B]">{{ $log->action }}</td>
                        <td class="px-4 py-3">{{ $log->auditable_type }} #{{ $log->auditable_id }}</td>
                        <td class="px-4 py-3 max-w-md truncate font-mono text-[11px] text-slate-600 dark:text-slate-300">
                            @if($log->reason)<div class="font-sans font-semibold text-amber-700">Reason: {{ $log->reason }}</div>@endif
                            {{ json_encode($log->new_values) }}
                        </td>
                        <td class="px-4 py-3 text-slate-400">{{ $log->ip_address }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-8 text-center text-slate-400">No audit entries found.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="p-4 border-t border-slate-100 dark:border-slate-800">{{ $logs->links() }}</div>
</div>
@endsection
