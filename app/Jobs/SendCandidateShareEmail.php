<?php

namespace App\Jobs;

use App\Models\ClientSubmission;
use App\Models\EmailLog;
use App\Models\SystemSetting;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Throwable;

class SendCandidateShareEmail implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public const FROM_EMAIL = 'orbitouch.neetu@gmail.com';

    public const TEMPLATE = 'share_candidates_with_client';

    public const MAX_ATTACHMENT_BYTES = 18 * 1024 * 1024;

    public const SIZE_ERROR = 'Attachments exceed 18 MB. Select fewer candidates or remove the additional file.';

    private const STALE_SECONDS = 120;

    private const UNCONFIRMED = 'SMTP acceptance could not be confirmed. Check the sender’s Sent folder before resending.';

    public int $tries = 1;

    public int $timeout = 50;

    public bool $failOnTimeout = true;

    /**
     * @param  array{to:list<string>, cc:list<string>, bcc:list<string>, subject:string, html:string, reply_email:string, reply_name:string, attachments:list<array{disk:?string, file_path:?string, local_path:?string, is_temp:bool, name:string, mime:string}>}  $message
     * @param  list<array<string, mixed>>  $submissions
     */
    public function __construct(
        public int $emailLogId,
        public array $message,
        public array $submissions,
    ) {}

    public static function expireIfStale(EmailLog $log): void
    {
        if (! in_array($log->delivery_status, ['queued', 'sending'], true)) {
            return;
        }

        $queued = $log->delivery_status === 'queued';
        $timestamp = $queued ? 'created_at' : 'updated_at';
        $cutoff = now()->subSeconds(self::STALE_SECONDS);
        if ($log->{$timestamp}->gte($cutoff)) {
            return;
        }

        EmailLog::whereKey($log->id)->where('delivery_status', $log->delivery_status)
            ->where($timestamp, '<', $cutoff)->update([
                'delivery_status' => 'failed',
                'smtp_response' => $queued ? 'The email did not start sending. Please try again.' : self::UNCONFIRMED,
            ]);
        $log->refresh();
    }

    public static function hasSmtpCredentials(): bool
    {
        return filled(config('mail.mailers.smtp.password')) || filled(SystemSetting::getValue('smtp_password_enc'));
    }

    /** @return array{transport:string, host:string, port:int, scheme:string, username:string, password:string, timeout:int, source_ip:string, require_tls:bool}|null */
    public static function smtpConfiguration(): ?array
    {
        $settings = SystemSetting::whereIn('key', ['smtp_host', 'smtp_port', 'smtp_scheme', 'smtp_username', 'smtp_password_enc'])
            ->pluck('value', 'key');
        $host = trim((string) ($settings->get('smtp_host') ?: config('mail.mailers.smtp.host') ?: 'smtp.gmail.com'));
        $port = (int) ($settings->get('smtp_port') ?: config('mail.mailers.smtp.port') ?: 465);
        $scheme = trim((string) ($settings->get('smtp_scheme') ?: config('mail.mailers.smtp.scheme') ?: 'smtps'));
        $user = trim((string) ($settings->get('smtp_username') ?: config('mail.mailers.smtp.username') ?: self::FROM_EMAIL));
        $password = '';
        $encrypted = $settings->get('smtp_password_enc');
        if ($encrypted) {
            try {
                $password = Crypt::decryptString((string) $encrypted);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        $password = (string) preg_replace('/\s+/', '', $password ?: (string) config('mail.mailers.smtp.password'));
        if ($password === '' || $host === '' || $user === '') {
            return null;
        }

        if ((str_ends_with(strtolower($user), '@orbitouch-hr.com') || str_ends_with(strtolower($user), '@gmail.com'))
            && in_array(strtolower($host), ['127.0.0.1', 'localhost', 'smtp.hostinger.com'], true)) {
            $host = 'smtp.gmail.com';
            $port = 465;
        }

        // Reuse the fastest verified Gmail port from cache so we never wait on a blocked port twice.
        if (strtolower($host) === 'smtp.gmail.com' && in_array($port, [465, 587], true)) {
            $cachedPort = Cache::get('ats_gmail_working_port');
            if (in_array($cachedPort, [465, 587], true)) {
                $port = (int) $cachedPort;
            }
        }

        return [
            'transport' => 'smtp',
            'host' => $host,
            'port' => $port,
            'scheme' => match ($port) {
                465 => 'smtps', 587 => 'smtp', default => $scheme
            },
            'username' => $user,
            'password' => $password,
            'timeout' => 6,
            'source_ip' => '0.0.0.0',
            'require_tls' => $port !== 465,
        ];
    }

    public function handle(): void
    {
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }
        @set_time_limit(120);

        $claimed = EmailLog::whereKey($this->emailLogId)
            ->where('delivery_status', 'queued')
            ->where('created_at', '>=', now()->subSeconds(self::STALE_SECONDS))
            ->update([
                'delivery_status' => 'sending',
                'smtp_response' => 'Preparing attachments…',
            ]);

        if (! $claimed) {
            $log = EmailLog::find($this->emailLogId);
            if ($log) {
                self::expireIfStale($log);
            }
            if (! $log || $log->delivery_status === 'failed') {
                $this->removeTemporaryFiles();
            }

            return;
        }

        $accepted = false;
        $transmitting = false;
        try {
            $smtp = self::smtpConfiguration() ?? throw new RuntimeException('SMTP credentials are unavailable.');
            $attachments = $this->prepareAttachments();
            if (! EmailLog::whereKey($this->emailLogId)->where('delivery_status', 'sending')
                ->update(['smtp_response' => 'Connecting to the mail server…'])) {
                return;
            }
            $mailer = $this->connect($smtp);
            $fromName = (string) (SystemSetting::getValue('smtp_from_name', 'OrbiTouch HR') ?: 'OrbiTouch HR');

            $transmitting = true;
            $sent = $mailer->html($this->message['html'], function (Message $message) use ($fromName, $attachments): void {
                $message->from(self::FROM_EMAIL, $fromName)->to($this->message['to']);
                if ($this->message['cc'] !== []) {
                    $message->cc($this->message['cc']);
                }
                if ($this->message['bcc'] !== []) {
                    $message->bcc($this->message['bcc']);
                }
                $message->subject($this->message['subject'])->replyTo($this->message['reply_email'], $this->message['reply_name']);

                foreach ($attachments as $attachment) {
                    if ($attachment['local_path']) {
                        $message->attach($attachment['local_path'], ['as' => $attachment['name'], 'mime' => $attachment['mime']]);
                    } else {
                        $message->attachData($attachment['data'], $attachment['name'], ['mime' => $attachment['mime']]);
                    }
                }
            });
            if ($sent === null) {
                throw new RuntimeException('No SMTP confirmation.');
            }

            $accepted = true;
            DB::transaction(function (): void {
                self::recordSubmissions($this->submissions);
                $this->markAccepted('Email accepted by the mail server for '.count($this->submissions).' candidate(s).');
            }, 3);
        } catch (Throwable $exception) {
            if ($accepted) {
                $this->markAccepted('Email accepted, but the candidate list could not be updated. Contact an administrator before resending.');
                report($exception);
            } else {
                $this->recordFailure($exception, $transmitting);
            }
        } finally {
            $this->removeTemporaryFiles();
        }
    }

    private function markAccepted(string $message): void
    {
        EmailLog::whereKey($this->emailLogId)->update([
            'delivery_status' => 'smtp_accepted',
            'smtp_response' => $message,
            'sent_at' => now(),
        ]);
    }

    /** @return list<array{local_path:?string, name:string, mime:string, data?:string}> */
    private function prepareAttachments(): array
    {
        $attachments = [];
        $totalBytes = 0;
        foreach ($this->message['attachments'] as $attachment) {
            if ($attachment['local_path']) {
                if (! is_file($attachment['local_path']) || ! is_readable($attachment['local_path'])) {
                    throw new RuntimeException('Attachment unavailable.');
                }
                $totalBytes += filesize($attachment['local_path']);
            } else {
                try {
                    $bytes = Storage::disk($attachment['disk'])->get($attachment['file_path']);
                } catch (Throwable $exception) {
                    throw new RuntimeException('Attachment unavailable.', previous: $exception);
                }
                if ($bytes === null) {
                    throw new RuntimeException('Attachment unavailable.');
                }
                $totalBytes += strlen($bytes);
                $attachment['data'] = $bytes;
            }

            if ($totalBytes > self::MAX_ATTACHMENT_BYTES) {
                throw new RuntimeException(self::SIZE_ERROR);
            }
            $attachments[] = $attachment;
        }

        return $attachments;
    }

    public static function connectMailer(array $smtp): Mailer
    {
        $mailer = Mail::build($smtp);
        $transport = $mailer->getSymfonyTransport();
        if (! $transport instanceof SmtpTransport) {
            return $mailer;
        }

        try {
            $transport->start();
            if (strtolower($smtp['host']) === 'smtp.gmail.com' && in_array($smtp['port'], [465, 587], true)) {
                Cache::put('ats_gmail_working_port', $smtp['port'], now()->addHours(24));
            }
        } catch (TransportExceptionInterface $exception) {
            if (strtolower($smtp['host']) !== 'smtp.gmail.com'
                || ! in_array($smtp['port'], [465, 587], true)
                || ! preg_match('/timed?\s*out|could not be established|connection refused/i', $exception->getMessage())) {
                throw $exception;
            }

            // Switch ports only before transmitting the message, so an ambiguous delivery is never retried.
            $smtp['port'] = $smtp['port'] === 465 ? 587 : 465;
            $smtp['scheme'] = $smtp['port'] === 465 ? 'smtps' : 'smtp';
            $smtp['require_tls'] = $smtp['port'] !== 465;
            $mailer = Mail::build($smtp);
            $transport = $mailer->getSymfonyTransport();
            $transport->start();
            Cache::put('ats_gmail_working_port', $smtp['port'], now()->addHours(24));
        }

        // After the fast 6s connect succeeds, raise the stream timeout to 25s so large PDF uploads & Gmail scanning never time out.
        if (in_array(get_class($transport), [EsmtpTransport::class, SmtpTransport::class], true)) {
            $stream = $transport->getStream();
            if ($stream instanceof SocketStream) {
                $stream->setTimeout(25);
            }
        }

        return $mailer;
    }

    private function connect(array $smtp): Mailer
    {
        return self::connectMailer($smtp);
    }

    /** @param  list<array<string, mixed>>  $submissions */
    public static function recordSubmissions(array $submissions): void
    {
        foreach ($submissions as $submission) {
            ClientSubmission::firstOrCreate(
                [
                    'candidate_application_id' => $submission['candidate_application_id'],
                    'job_requirement_id' => $submission['job_requirement_id'],
                ],
                $submission + ['submitted_at' => now()],
            );
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->recordFailure($exception, true);
        $this->removeTemporaryFiles();
    }

    private function recordFailure(?Throwable $exception, bool $transmitting): void
    {
        $message = $exception?->getMessage() ?? '';
        $reason = match (true) {
            $message === 'Attachment unavailable.' => 'An attachment could not be read. Check the selected résumés and additional file.',
            $message === 'SMTP credentials are unavailable.', (bool) preg_match('/535|auth|username and password not accepted|invalid login/i', $message) => 'Mail sign-in failed. Check the SMTP username and app password in Settings.',
            $message === self::SIZE_ERROR, (bool) preg_match('/message size|too large|exceeds/i', $message) => self::SIZE_ERROR,
            ! $transmitting && (bool) preg_match('/timed?\s*out|could not be established|connection refused/i', $message) => 'Could not connect to the mail server. Please try again.',
            default => self::UNCONFIRMED,
        };

        EmailLog::whereKey($this->emailLogId)->whereIn('delivery_status', ['queued', 'sending'])->update([
            'delivery_status' => 'failed',
            'smtp_response' => $reason,
        ]);

        Log::warning('Candidate share email job could not complete', [
            'email_log_id' => $this->emailLogId,
            'exception_type' => $exception ? get_class($exception) : null,
            'reason' => $reason,
        ]);
    }

    private function removeTemporaryFiles(): void
    {
        $tmpRoot = realpath(storage_path('app/private/tmp_share_mail'));
        if ($tmpRoot === false) {
            return;
        }

        foreach ($this->message['attachments'] as $attachment) {
            if (empty($attachment['is_temp']) || empty($attachment['local_path'])) {
                continue;
            }

            $realFile = realpath((string) $attachment['local_path']);
            if ($realFile !== false && str_starts_with($realFile, $tmpRoot) && is_file($realFile)) {
                @unlink($realFile);
            }
        }
    }
}
