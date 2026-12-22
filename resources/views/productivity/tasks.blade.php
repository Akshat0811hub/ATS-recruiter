@extends('layouts.app')
@section('title', 'Tasks & follow-ups')
@section('page_title', 'Tasks & follow-ups')
@section('page_subtitle', 'Schedule follow-ups with custom reminder alerts (default: 15 min & 5 min before due time).')

@section('content')
@php
    $defaultTimeIst = now('Asia/Kolkata')->addMinutes(30)->format('H:i');
    $firstReminderOptions = \App\Services\FollowUpReminderService::firstReminderOptions();
    $secondReminderOptions = \App\Services\FollowUpReminderService::secondReminderOptions();
    $effUser = \App\Services\RecruitmentAccess::effectiveUser() ?? auth()->user();
@endphp
<div x-data="{ showCreateTask: {{ request()->boolean('create') || $errors->any() ? 'true' : 'false' }} }">
    <div class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4 text-xs dark:border-slate-800 dark:bg-slate-900">
        <div class="flex flex-wrap items-center gap-2">
            @foreach(['today' => "Today's Tasks", 'pending' => 'Pending', 'upcoming' => 'Upcoming', 'overdue' => 'Overdue', 'completed' => 'Completed', 'all' => 'All Tasks'] as $fKey => $fLabel)
                <a href="{{ route('tasks.index', ['filter' => $fKey]) }}"
                   class="rounded-lg px-3.5 py-1.5 font-semibold {{ $filter === $fKey ? 'bg-[#0B1528] text-white' : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300' }}">
                    {{ $fLabel }}
                </a>
            @endforeach
        </div>
        <button type="button" @click="showCreateTask = true" class="rounded-lg bg-[#D3003B] px-4 py-2 font-semibold text-white shadow-xs transition hover:bg-rose-700">+ Create Follow-up Task</button>
    </div>

    <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
        <table class="w-full text-left text-xs">
            <thead class="bg-slate-50 text-[10px] uppercase text-slate-500 dark:bg-slate-800/60">
                <tr>
                    <th class="px-4 py-3">Task &amp; Type</th>
                    <th class="px-4 py-3">Candidate / Job / Client</th>
                    <th class="px-4 py-3">Assigned To</th>
                    <th class="px-4 py-3">Due Date, Time &amp; Alerts</th>
                    <th class="px-4 py-3">Status</th>
                    <th class="px-4 py-3 text-right">Action</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 tabular-nums dark:divide-slate-800">
                @forelse($tasks as $task)
                    <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                        <td class="px-4 py-3">
                            <div class="font-bold text-slate-900 dark:text-white">{{ $task->title }}</div>
                            <div class="text-[11px] text-slate-500">{{ \App\Models\Task::TYPES[$task->task_type] ?? $task->task_type }} @if($task->is_recurring) • ↻ Recurring ({{ $task->recurrence_pattern }}) @endif</div>
                            @if($task->description)
                                <div class="mt-0.5 line-clamp-1 text-[11px] text-slate-400">{{ $task->description }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            @if($task->candidate)
                                <a href="{{ route('candidates.show', $task->candidate) }}" class="font-semibold text-[#1E40AF] hover:underline">{{ $task->candidate->full_name }}</a>
                            @endif
                            @if($task->jobRequirement)
                                <div class="text-[11px] text-slate-500">{{ $task->jobRequirement->job_code }} — {{ $task->jobRequirement->title }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-3">{{ $task->assignee?->name }}</td>
                        <td class="px-4 py-3">
                            <div class="font-semibold text-slate-900 dark:text-white">
                                {{ $task->due_date?->format('d M Y') }}
                                <span class="text-violet-700">{{ $task->due_time ? \Illuminate\Support\Carbon::parse($task->due_time)->format('g:i A') : '11:00 AM' }}</span>
                            </div>
                            <div class="mt-1 flex flex-wrap items-center gap-1.5">
                                <span class="rounded px-2 py-0.5 text-[10px] font-bold uppercase {{ $task->priority === 'critical' ? 'bg-rose-100 text-rose-800' : 'bg-amber-100 text-amber-800' }}">{{ $task->priority }}</span>
                                @php
                                    $r1 = (int) ($task->reminder_before_minutes ?? 15);
                                    $r2 = (int) ($task->second_reminder_before_minutes ?? 5);
                                @endphp
                                @if($r1 > 0 || $r2 > 0)
                                    <span class="inline-flex items-center gap-1 rounded-full bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-indigo-700 ring-1 ring-indigo-200">
                                        🔔 {{ $r1 > 0 ? $r1.'m' : '' }}{{ ($r1 > 0 && $r2 > 0) ? ' & ' : '' }}{{ $r2 > 0 ? $r2.'m' : '' }} before
                                    </span>
                                @endif
                                @if($task->first_reminder_sent_at && $task->status !== 'completed')
                                    <span class="rounded-full bg-emerald-50 px-1.5 py-0.5 text-[9px] font-bold text-emerald-700">1st Sent</span>
                                @endif
                                @if($task->second_reminder_sent_at && $task->status !== 'completed')
                                    <span class="rounded-full bg-rose-50 px-1.5 py-0.5 text-[9px] font-bold text-rose-700">2nd Sent</span>
                                @endif
                            </div>
                        </td>
                        <td class="px-4 py-3 text-[10px] font-bold uppercase {{ $task->status === 'completed' ? 'text-emerald-600' : 'text-amber-600' }}">{{ $task->status }}</td>
                        <td class="px-4 py-3 text-right">
                            @if($task->status !== 'completed')
                                <form method="POST" action="{{ route('tasks.complete', $task) }}">
                                    @csrf
                                    <button type="submit" class="rounded bg-emerald-600 px-3 py-1 text-[11px] font-semibold text-white transition hover:bg-emerald-700">✓ Mark Complete</button>
                                </form>
                            @else
                                <span class="text-slate-400">Done {{ $task->completed_at?->timezone('Asia/Kolkata')->format('d M, g:i A') }}</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-8 text-center text-slate-400">No tasks found for this filter.</td></tr>
                @endforelse
            </tbody>
        </table>
        <div class="border-t border-slate-100 p-4 dark:border-slate-800">{{ $tasks->links() }}</div>
    </div>

    <!-- Create Follow-up Task Modal (With Custom Reminder Lead Times) -->
    <div x-show="showCreateTask" x-cloak role="dialog" aria-modal="true" aria-label="Create Follow-up Task" @keydown.escape.window="showCreateTask = false" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/60 p-4">
        <div @click.away="showCreateTask = false" class="max-h-[92vh] w-full max-w-xl overflow-y-auto rounded-2xl border border-slate-200 bg-white p-6 text-xs shadow-2xl dark:border-slate-800 dark:bg-slate-900">
            <div class="flex items-center justify-between border-b border-slate-200 pb-3">
                <div>
                    <h3 class="text-sm font-bold text-slate-900 dark:text-white">Create Recruitment Follow-up Task</h3>
                    <p class="mt-0.5 text-[11px] text-slate-500">Alerts ring automatically before due time (and again if not marked done). Admins receive all team alerts.</p>
                </div>
                <button type="button" @click="showCreateTask = false" class="text-slate-400 hover:text-slate-700">✕</button>
            </div>
            <form method="POST" action="{{ route('tasks.store') }}" class="mt-4 space-y-3.5"
                  x-data="{
                      recurring: false,
                      firstPreset: '{{ old('reminder_before_minutes', 15) }}',
                      customMinutes: '{{ old('reminder_before_minutes', 15) }}',
                      secondPreset: '{{ old('second_reminder_before_minutes', 5) }}',
                      isCustomFirst() {
                          return this.firstPreset === 'custom';
                      }
                  }">
                @csrf
                @if($errors->any())
                    <div class="rounded-lg border border-rose-200 bg-rose-50 p-3 text-rose-800">
                        <ul class="list-inside list-disc">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                    </div>
                @endif
                <div>
                    <label class="mb-1 block font-semibold">Follow-up Title *</label>
                    <input type="text" name="title" value="{{ old('title') }}" required placeholder="e.g. Call Rahul Sharma for Round 2 confirmation" class="w-full rounded-lg border border-slate-300 bg-transparent px-3 py-2 dark:border-slate-700">
                </div>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label class="mb-1 block font-semibold">Task Type *</label>
                        <select name="task_type" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900">
                            @foreach(\App\Models\Task::TYPES as $tk => $tl)
                                <option value="{{ $tk }}" @selected(old('task_type') === $tk)>{{ $tl }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold">Assigned User *</label>
                        @if($effUser->isRecruiter())
                            <input type="hidden" name="assigned_to" value="{{ $effUser->id }}">
                            <input type="text" value="{{ $effUser->name }}" disabled class="w-full rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-slate-600">
                        @else
                            <select name="assigned_to" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900">
                                @foreach($users as $u)
                                    <option value="{{ $u->id }}" {{ old('assigned_to', auth()->id()) == $u->id ? 'selected' : '' }}>{{ $u->name }}</option>
                                @endforeach
                            </select>
                        @endif
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold">Due Date *</label>
                        <input type="date" name="due_date" value="{{ old('due_date', now('Asia/Kolkata')->toDateString()) }}" required class="w-full rounded-lg border border-slate-300 bg-transparent px-3 py-2 dark:border-slate-700">
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold">Due Time (IST) *</label>
                        <input type="time" name="due_time" value="{{ old('due_time', $defaultTimeIst) }}" required class="w-full rounded-lg border border-slate-300 bg-transparent px-3 py-2 dark:border-slate-700">
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold">Candidate <span class="font-normal text-slate-400">(optional)</span></label>
                        <select name="candidate_id" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900">
                            <option value="">None</option>
                            @foreach($candidates as $cand)
                                <option value="{{ $cand->id }}" @selected(old('candidate_id') == $cand->id)>{{ $cand->full_name }} ({{ $cand->candidate_code }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold">Job Opening <span class="font-normal text-slate-400">(optional)</span></label>
                        <select name="job_requirement_id" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900">
                            <option value="">None</option>
                            @foreach($jobs as $jb)
                                <option value="{{ $jb->id }}" @selected(old('job_requirement_id') == $jb->id)>{{ $jb->title }} ({{ $jb->job_code }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold">Priority</label>
                        <select name="priority" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900">
                            <option value="critical">Critical</option>
                            <option value="high" selected>High</option>
                            <option value="medium">Medium</option>
                            <option value="low">Low</option>
                        </select>
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold">Notes <span class="font-normal text-slate-400">(optional)</span></label>
                        <input type="text" name="description" value="{{ old('description') }}" placeholder="Quick reminder note..." class="w-full rounded-lg border border-slate-300 bg-transparent px-3 py-2 dark:border-slate-700">
                    </div>
                </div>

                {{-- Customizable Reminder Timing Box --}}
                <div class="space-y-2.5 rounded-xl border border-indigo-200 bg-indigo-50/60 p-3.5">
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-bold text-indigo-950">🔔 Notification Alert Timing</span>
                        <span class="text-[10px] font-semibold text-indigo-700">Auto-stops if marked completed</span>
                    </div>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-[11px] font-semibold text-indigo-900">1st Reminder (Before Due Time)</label>
                            <select x-model="firstPreset" :name="isCustomFirst() ? '' : 'reminder_before_minutes'" class="w-full rounded-lg border border-indigo-200 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-800">
                                @foreach($firstReminderOptions as $mins => $label)
                                    <option value="{{ $mins }}">{{ $label }}</option>
                                @endforeach
                                <option value="custom">Custom minutes…</option>
                            </select>
                            <div x-show="isCustomFirst()" x-cloak class="mt-1.5 flex items-center gap-1.5">
                                <input type="number" min="1" max="1440" x-model="customMinutes" :name="isCustomFirst() ? 'reminder_before_minutes' : ''" class="w-24 rounded-lg border border-indigo-300 bg-white px-2 py-1 text-xs" placeholder="e.g. 25">
                                <span class="text-[11px] text-indigo-800">minutes before</span>
                            </div>
                        </div>
                        <div>
                            <label class="mb-1 block text-[11px] font-semibold text-indigo-900">2nd Reminder (If Still Not Done)</label>
                            <select name="second_reminder_before_minutes" x-model="secondPreset" class="w-full rounded-lg border border-indigo-200 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-800">
                                @foreach($secondReminderOptions as $mins => $label)
                                    <option value="{{ $mins }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-slate-200 bg-slate-50 p-3">
                    <label class="inline-flex items-center gap-2 font-semibold text-slate-700">
                        <input type="checkbox" name="is_recurring" value="1" x-model="recurring">
                        <span>Repeat automatically after completion</span>
                    </label>
                    <select x-show="recurring" name="recurrence_pattern" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5">
                        <option value="daily">Daily</option>
                        <option value="weekly" selected>Weekly</option>
                        <option value="monthly">Monthly</option>
                    </select>
                </div>
                <div class="flex justify-end gap-2 border-t border-slate-200 pt-3">
                    <button type="button" @click="showCreateTask = false" class="rounded-lg border border-slate-300 px-3.5 py-2">Cancel</button>
                    <button type="submit" class="rounded-lg bg-[#D3003B] px-4 py-2 font-semibold text-white">Save Follow-up</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection
