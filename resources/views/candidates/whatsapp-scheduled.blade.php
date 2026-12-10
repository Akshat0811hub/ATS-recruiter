@extends('layouts.app')

@section('content')
<div class="panel p-5">
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-lg font-bold text-slate-900">Scheduled WhatsApp messages</h1>
        <a href="{{ route('candidates.index') }}" class="btn-secondary">Candidates</a>
    </div>

    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="border-b border-slate-200 text-slate-600">
                <tr>
                    <th scope="col" class="p-3">Candidate & job</th>
                    <th scope="col" class="p-3">Sender</th>
                    <th scope="col" class="p-3">Send time (IST)</th>
                    <th scope="col" class="p-3">Message & status</th>
                    <th scope="col" class="p-3"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($messages as $message)
                    <tr>
                        <td class="p-3">{{ $message->application?->candidate?->full_name ?? 'Unavailable' }}
                            <span class="block text-xs text-slate-500">{{ $message->application?->jobRequirement?->title }}</span>
                        </td>
                        <td class="p-3">{{ $message->recruiter?->name }} <span class="block text-xs">{{ $message->sender_number }}</span></td>
                        <td class="p-3">{{ $message->send_at->setTimezone('Asia/Kolkata')->format('d M Y, g:i A') }}</td>
                        <td class="p-3">
                            {{ ucwords(str_replace('_', ' ', $message->template_key)) }}
                            <span class="block text-xs font-medium">{{ ucfirst($message->status) }}</span>
                            @if($message->status_detail)
                                <span class="block text-xs text-slate-500">{{ $message->status_detail }}</span>
                            @endif
                        </td>
                        <td class="p-3">
                            @if($message->status === 'scheduled')
                                <form method="POST" action="{{ route('whatsapp.scheduled.cancel', $message) }}">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="text-sm font-medium text-rose-700">Cancel message</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="p-4 text-slate-600">You have no scheduled WhatsApp messages.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $messages->links() }}</div>
</div>
@endsection