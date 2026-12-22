@extends('layouts.app')
@section('title', 'Notifications')
@section('page_title', 'Notifications')
@section('page_subtitle', 'Your latest recruitment updates and reminders.')

@section('content')
<div class="mb-4 flex flex-wrap items-center justify-between gap-2 text-xs">
    <span class="text-slate-500">Showing latest operational notifications</span>
    <form method="POST" action="{{ route('notifications.read-all') }}">
        @csrf
        <button type="submit" class="shrink-0 rounded-lg bg-[#0B1528] px-3.5 py-1.5 font-semibold text-white">Mark All as Read</button>
    </form>
</div>

<div class="divide-y divide-slate-100 overflow-hidden rounded-xl border border-slate-200 bg-white text-xs">
    @forelse($notifications as $notif)
        @php
            $data = is_array($notif->data) ? $notif->data : [];
            $isUrgent = (bool) ($data['is_urgent'] ?? ($notif->category === 'followup_reminder_urgent'));
            $taskId = isset($data['task_id']) ? (int) $data['task_id'] : null;
        @endphp
        <div class="flex flex-col gap-3 p-4 sm:flex-row sm:items-center sm:justify-between {{ $notif->read_at ? 'opacity-75' : ($isUrgent ? 'bg-rose-50/50' : 'bg-blue-50/40') }}">
            <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-center gap-2">
                    @if(!$notif->read_at)<span class="size-2 shrink-0 rounded-full {{ $isUrgent ? 'bg-rose-600' : 'bg-violet-600' }}"></span>@endif
                    <span class="break-words font-bold text-slate-900">{{ $data['title'] ?? 'System Notification' }}</span>
                    <span class="shrink-0 rounded px-2 py-0.5 text-[10px] font-semibold uppercase {{ $isUrgent ? 'bg-rose-100 text-rose-700' : 'bg-slate-100 text-slate-600' }}">{{ str_replace('_', ' ', $notif->category) }}</span>
                </div>
                <p class="mt-1 break-words text-slate-600">{{ $data['message'] ?? '' }}</p>
                <div class="mt-1 text-[10px] text-slate-400 tabular-nums">{{ $notif->created_at?->timezone('Asia/Kolkata')->format('d M Y, g:i A') }} IST</div>
            </div>
            <div class="flex shrink-0 flex-wrap items-center gap-2">
                @if($taskId && !$notif->read_at && auth()->user()?->hasPermission('tasks.manage'))
                    <form method="POST" action="{{ route('tasks.complete', ['task' => $taskId]) }}">
                        @csrf
                        <button type="submit" class="rounded-lg bg-emerald-600 px-3 py-1.5 font-semibold text-white hover:bg-emerald-700">
                            ✓ Mark Done
                        </button>
                    </form>
                @endif
                <form method="POST" action="{{ route('notifications.read', $notif) }}">
                    @csrf
                    <button type="submit" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 font-semibold text-slate-700 hover:bg-slate-100 sm:w-auto">
                        {{ $notif->action_url ? 'Open Record →' : 'Mark Read' }}
                    </button>
                </form>
            </div>
        </div>
    @empty
        <div class="p-8 text-center text-slate-400">No notifications in your inbox.</div>
    @endforelse
</div>
<div class="mt-4">{{ $notifications->links() }}</div>
@endsection
