<?php

namespace App\Services;

use App\Models\CandidateApplication;
use App\Models\InterviewRecord;
use App\Models\ScheduledWhatsAppMessage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class WhatsAppSchedulingService
{
    private const TIMEZONE = 'Asia/Kolkata';

    public const TEMPLATES = [
        'interview_invite' => 'Interview invitation',
        'interview_reminder' => 'Interview reminder',
        'follow_up' => 'Application follow-up',
    ];

    /** @return array<string, string> */
    public function templateOptions(User $sender): array
    {
        if (blank($sender->aisensy_key_fingerprint)) {
            return [];
        }

        return array_filter(self::TEMPLATES, fn (string $key): bool => filled($sender->aisensy_campaigns[$key] ?? null), ARRAY_FILTER_USE_KEY);
    }

    /** @param list<array{template: string, send_at: string}> $rows */
    public function schedule(CandidateApplication $application, User $sender, array $rows, ?string $interviewTime, ?string $interviewDetails, string $confirmedNumber, bool $recordOptIn): void
    {
        $application->loadMissing(['candidate', 'jobRequirement']);
        $candidate = $application->candidate;
        $number = self::phoneNumber($candidate->mobile_number, $candidate->country ?: 'India');
        $hasOptIn = $candidate->whatsapp_opted_in_at && $candidate->whatsapp_opted_in_number === $number;
        if ($number === null || $number !== $confirmedNumber || $candidate->consent_status === 'withdrawn' || (! $hasOptIn && ! $recordOptIn)) {
            throw ValidationException::withMessages(['whatsapp_opt_in' => 'Record the candidate’s WhatsApp permission for this mobile number before scheduling.']);
        }
        if (! $sender->is_active || $application->recruiter_id !== $sender->id || ! $sender->aisensy_key_fingerprint || ! $sender->whatsapp_sender_number) {
            throw ValidationException::withMessages(['whatsapp_messages' => 'Ask your admin to link your WhatsApp Business number and AiSensy project.']);
        }

        $interviewAt = $interviewTime ? $this->parseLocalTime($interviewTime) : null;
        $availableTemplates = $this->templateOptions($sender);
        $deduplicate = [];
        foreach ($rows as $index => $row) {
            $key = $row['template'];
            $sendAt = $this->parseLocalTime($row['send_at']);
            if (! $sendAt->isFuture()) {
                throw ValidationException::withMessages(["whatsapp_messages.$index.send_at" => 'Choose a future send time in IST.']);
            }
            if (! isset($availableTemplates[$key])) {
                throw ValidationException::withMessages(["whatsapp_messages.$index.template" => 'Choose a configured WhatsApp template.']);
            }
            $parameters = [$candidate->full_name, $application->jobRequirement->title];
            $isInterview = $key !== 'follow_up';
            if ($isInterview) {
                if ($interviewAt === null || $sendAt->greaterThanOrEqualTo($interviewAt) || blank($interviewDetails)) {
                    throw ValidationException::withMessages(['whatsapp_interview_at' => 'Enter the interview slot and location or meeting link. Schedule the message before the interview.']);
                }
                $parameters[] = $interviewAt->setTimezone(self::TIMEZONE)->format('d M Y, g:i A').' IST';
                $parameters[] = $interviewDetails;
            }

            $slot = $key.'|'.$sendAt->toIso8601String();
            if (isset($deduplicate[$slot])) {
                throw ValidationException::withMessages(["whatsapp_messages.$index.send_at" => 'This template is already scheduled at this time.']);
            }
            $deduplicate[$slot] = true;

            ScheduledWhatsAppMessage::create([
                'candidate_application_id' => $application->id,
                'recruiter_id' => $sender->id,
                'sender_key_fingerprint' => $sender->aisensy_key_fingerprint,
                'sender_number' => $sender->whatsapp_sender_number,
                'recipient_number' => $number,
                'template_key' => $key,
                'campaign_name' => $sender->aisensy_campaigns[$key],
                'parameters' => array_map(fn (string $text): string => preg_replace('/\s+/u', ' ', trim($text)), $parameters),
                'send_at' => $sendAt,
                'interview_at' => $isInterview ? $interviewAt : null,
            ]);
        }

        if (! $hasOptIn) {
            $candidate->update([
                'whatsapp_opted_in_at' => now(),
                'whatsapp_opted_in_number' => $number,
            ]);
        }
    }

    public static function phoneNumber(string $number, string $country): ?string
    {
        $number = trim($number);
        if (preg_match('/[^0-9+(). -]/', $number)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $number);
        if (str_starts_with($number, '+')) {
            return preg_match('/^[1-9]\d{7,14}$/', $digits) ? '+'.$digits : null;
        }
        if (strcasecmp($country, 'India') === 0 && preg_match('/^(?:(?:91|0))?([6-9]\d{9})$/', $digits, $match)) {
            return '+91'.$match[1];
        }

        return null;
    }

    private function parseLocalTime(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $value, self::TIMEZONE)->utc();
    }

    public function dispatchDue(): void
    {
        ScheduledWhatsAppMessage::where('status', 'sending')
            ->where('updated_at', '<', now()->subMinutes(10))
            ->update(['status' => 'unknown', 'status_detail' => 'Delivery could not be confirmed. Check the WhatsApp chat.']);

        $deadline = hrtime(true) + 40_000_000_000;
        $due = ScheduledWhatsAppMessage::where('status', 'scheduled')->where('send_at', '<=', now())
            ->with(['application.candidate', 'application.jobRequirement', 'recruiter'])
            ->orderBy('send_at')->orderBy('id')->limit(40)->get();

        foreach ($due as $message) {
            if (hrtime(true) >= $deadline) {
                break;
            }

            $claimed = ScheduledWhatsAppMessage::whereKey($message->id)->where('status', 'scheduled')
                ->update(['status' => 'sending']);

            if ($claimed) {
                $this->send($message);
            }
        }
    }

    private function send(ScheduledWhatsAppMessage $message): void
    {
        $application = $message->application;
        $candidate = $application?->candidate;
        $sender = $message->recruiter;
        if (! $candidate || ! $sender?->is_active || $application->recruiter_id !== $message->recruiter_id
            || $sender->aisensy_key_fingerprint !== $message->sender_key_fingerprint
            || ($sender->aisensy_campaigns[$message->template_key] ?? null) !== $message->campaign_name
            || $sender->whatsapp_sender_number !== $message->sender_number
            || ! $application->is_active || ! $application->jobRequirement
            || in_array($application->jobRequirement->status, ['cancelled', 'successfully_closed'], true)) {
            $this->finish($message, 'cancelled', 'The sender or active job assignment changed.');

            return;
        }

        if (! $candidate->whatsapp_opted_in_at || $candidate->consent_status === 'withdrawn'
            || $candidate->whatsapp_opted_in_number !== $message->recipient_number
            || self::phoneNumber($candidate->mobile_number, $candidate->country ?: 'India') !== $message->recipient_number) {
            $this->finish($message, 'cancelled', 'Candidate permission or mobile number changed.');

            return;
        }

        if ($message->interview_at?->isPast()) {
            $this->finish($message, 'cancelled', 'The interview time has already passed.');

            return;
        }

        if ($message->interview_at !== null) {
            $hasAnyInterview = InterviewRecord::where('candidate_application_id', $application->id)->exists();
            if ($hasAnyInterview) {
                $targetLocal = $message->interview_at->copy()->timezone(self::TIMEZONE);
                $matchingActive = InterviewRecord::where('candidate_application_id', $application->id)
                    ->whereIn('status', ['scheduled', 'rescheduled'])
                    ->get(['scheduled_at', 'interview_date', 'interview_time'])
                    ->contains(function (InterviewRecord $rec) use ($targetLocal): bool {
                        $slot = $rec->scheduled_at
                            ? $rec->scheduled_at->copy()->timezone(self::TIMEZONE)
                            : Carbon::parse($rec->interview_date->toDateString().' '.$rec->interview_time, self::TIMEZONE);

                        return abs($slot->diffInMinutes($targetLocal, false)) <= 5;
                    });

                if (! $matchingActive) {
                    $this->finish($message, 'cancelled', 'The interview slot was rescheduled or cancelled.');

                    return;
                }
            }
        }

        $parameters = $message->parameters;
        try {
            $response = Http::asJson()->acceptJson()
                ->connectTimeout(3)->timeout(6)->withoutRedirecting()
                ->post('https://backend.aisensy.com/campaign/t1/api/v2', [
                    'apiKey' => $sender->aisensy_api_key,
                    'campaignName' => $message->campaign_name,
                    'destination' => $message->recipient_number,
                    'userName' => $parameters[0],
                    'templateParams' => $parameters,
                ]);
        } catch (ConnectionException) {
            $this->finish($message, 'unknown', 'Submission could not be confirmed. Check the AiSensy campaign before resending.');

            return;
        }

        if ($response->ok() && $response->json('success') !== false) {
            $this->finish($message, 'submitted', 'Accepted by AiSensy. Check the campaign for delivery status.');
        } elseif ($response->serverError()) {
            $this->finish($message, 'unknown', 'Submission could not be confirmed. Check the AiSensy campaign before resending.');
        } else {
            $this->finish($message, 'failed', 'AiSensy rejected the request. Check the project key and live API campaign.');
        }
    }

    private function finish(ScheduledWhatsAppMessage $message, string $status, string $detail): void
    {
        ScheduledWhatsAppMessage::whereKey($message->id)->where('status', 'sending')->update([
            'status' => $status,
            'status_detail' => $detail,
        ]);
    }
}
