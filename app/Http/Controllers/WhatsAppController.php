<?php

namespace App\Http\Controllers;

use App\Models\ScheduledWhatsAppMessage;
use App\Models\User;
use App\Services\WhatsAppSchedulingService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class WhatsAppController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user->hasPermission('candidates.view'), 403);

        $messages = ScheduledWhatsAppMessage::query()
            ->when(! $user->isSuperAdmin(), fn ($query) => $query->where('recruiter_id', $user->id))
            ->with(['application.candidate', 'application.jobRequirement', 'recruiter'])
            ->orderByDesc('send_at')->orderByDesc('id')->paginate(25);

        return view('candidates.whatsapp-scheduled', compact('messages'));
    }

    public function cancel(Request $request, ScheduledWhatsAppMessage $message): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->hasPermission('candidates.update'), 403);
        abort_unless($user->isSuperAdmin() || $message->recruiter_id === $user->id, 404);
        $cancelled = ScheduledWhatsAppMessage::whereKey($message->id)->where('status', 'scheduled')
            ->update(['status' => 'cancelled', 'status_detail' => 'Cancelled in the ATS.']);

        return back()->with($cancelled ? 'success' : 'warning', $cancelled ? 'WhatsApp message cancelled.' : 'This message can no longer be cancelled.');
    }

    public function updateSender(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->is_active && $user->hasPermission('candidates.create'), 404);

        if ($request->boolean('disconnect')) {
            $user->update([
                'whatsapp_sender_number' => null,
                'aisensy_api_key' => null,
                'aisensy_key_fingerprint' => null,
                'aisensy_campaigns' => null,
            ]);

            return back()->with('success', 'Recruiter WhatsApp sender removed.');
        }

        $data = $request->validate([
            'whatsapp_sender_number' => ['required', 'string', 'max:40'],
            'aisensy_api_key' => ['nullable', 'string', 'max:512'],
            'aisensy_campaigns' => ['required', 'array:interview_invite,interview_reminder,follow_up'],
            'aisensy_campaigns.*' => ['nullable', 'string', 'max:120'],
        ]);

        $number = WhatsAppSchedulingService::phoneNumber($data['whatsapp_sender_number'], 'India');
        if ($number === null) {
            throw ValidationException::withMessages(['whatsapp_sender_number' => 'Enter a valid WhatsApp business number, including its country code.']);
        }

        $key = $data['aisensy_api_key'] ?? null;
        if ($key === null && (! $user->aisensy_key_fingerprint || $number !== $user->whatsapp_sender_number)) {
            throw ValidationException::withMessages(['aisensy_api_key' => 'Enter the API Campaign key for this number’s AiSensy project.']);
        }

        $campaigns = array_filter($data['aisensy_campaigns'], fn (?string $name): bool => filled($name));
        if ($campaigns === []) {
            throw ValidationException::withMessages(['aisensy_campaigns' => 'Enter at least one live AiSensy API campaign name.']);
        }

        $fingerprint = $key === null ? $user->aisensy_key_fingerprint : hash('sha256', $key);
        if (User::withTrashed()->whereKeyNot($user->id)->where('whatsapp_sender_number', $number)->exists()) {
            throw ValidationException::withMessages(['whatsapp_sender_number' => 'This WhatsApp number is already mapped to another user.']);
        }
        if (User::withTrashed()->whereKeyNot($user->id)->where('aisensy_key_fingerprint', $fingerprint)->exists()) {
            throw ValidationException::withMessages(['aisensy_api_key' => 'This AiSensy project key is already mapped to another user.']);
        }

        $user->fill([
            'whatsapp_sender_number' => $number,
            'aisensy_key_fingerprint' => $fingerprint,
            'aisensy_campaigns' => $campaigns,
        ]);
        if ($key !== null) {
            $user->aisensy_api_key = $key;
        }
        $user->save();

        return back()->with('success', 'AiSensy sender mapping saved.');
    }
}
