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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Throwable;

class SendCandidateShareEmail implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public const FROM_EMAIL = 'orbitouch.neetu@gmail.com';

    public int $tries = 1;

    public int $timeout = 50;

    public bool $failOnTimeout = true;

    /**
     * @param  array{to:list<string>, cc:list<string>, bcc:list<string>, subject:string, html:string, reply_email:string, reply_name:string, attachments:list<array{disk:?string, file_path:?string, local_path:?string, name:string, mime:string}>}  $message
     * @param  list<array<string, mixed>>  $submissions
     */
    public function __construct(
        public int $emailLogId,
        public array $message,
        public array $submissions,
    ) {}

    /** @return array{transport:string, host:string, port:int, scheme:string, username:string, password:string, timeout:int, require_tls:bool}|null */
    public static function smtpConfiguration(): ?array
    {
        $host = trim((string) (SystemSetting::getValue('smtp_host') ?: config('mail.mailers.smtp.host') ?: 'smtp.gmail.com'));
        $port = (int) (SystemSetting::getValue('smtp_port') ?: config('mail.mailers.smtp.port') ?: 465);
        $scheme = trim((string) (SystemSetting::getValue('smtp_scheme') ?: config('mail.mailers.smtp.scheme') ?: 'smtps'));
        $user = trim((string) (SystemSetting::getValue('smtp_username') ?: config('mail.mailers.smtp.username') ?: self::FROM_EMAIL));
        $password = '';
        $encrypted = SystemSetting::getValue('smtp_password_enc');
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
            'require_tls' => $port !== 465,
        ];
    }

    public function handle(): void
    {
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }
        @set_time_limit(120);

        if (! EmailLog::whereKey($this->emailLogId)->where('delivery_status', 'queued')->update([
            'delivery_status' => 'sending',
            'smtp_response' => 'Connecting to the SMTP provider',
        ])) {
            return;
        }

        try {
            $smtp = self::smtpConfiguration() ?? throw new RuntimeException('SMTP credentials are unavailable.');
            $mailer = $this->connect($smtp);
            $fromName = (string) (SystemSetting::getValue('smtp_from_name', 'OrbiTouch HR') ?: 'OrbiTouch HR');

            $mailer->html($this->message['html'], function (Message $message) use ($fromName): void {
                $message->from(self::FROM_EMAIL, $fromName)->to($this->message['to']);
                if ($this->message['cc'] !== []) {
                    $message->cc($this->message['cc']);
                }
                if ($this->message['bcc'] !== []) {
                    $message->bcc($this->message['bcc']);
                }
                $message->subject($this->message['subject'])->replyTo($this->message['reply_email'], $this->message['reply_name']);

                foreach ($this->message['attachments'] as $attachment) {
                    if ($attachment['local_path'] && is_file($attachment['local_path'])) {
                        $message->attach($attachment['local_path'], ['as' => $attachment['name'], 'mime' => $attachment['mime']]);

                        continue;
                    }

                    $bytes = Storage::disk($attachment['disk'])->get($attachment['file_path']);
                    if ($bytes === null) {
                        throw new RuntimeException('A selected résumé is no longer available.');
                    }
                    $message->attachData($bytes, $attachment['name'], ['mime' => $attachment['mime']]);
                }
            });

            EmailLog::whereKey($this->emailLogId)->update([
                'delivery_status' => 'smtp_accepted',
                'smtp_response' => 'Accepted by the configured SMTP provider',
                'sent_at' => now(),
            ]);

            self::recordSubmissions($this->submissions);
        } catch (Throwable $exception) {
            $this->failed($exception);
        } finally {
            $this->removeTemporaryFiles();
        }
    }

    private function connect(array $smtp): Mailer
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
            $mailer->getSymfonyTransport()->start();
            Cache::put('ats_gmail_working_port', $smtp['port'], now()->addHours(24));
        }

        return $mailer;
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
        $this->removeTemporaryFiles();

        $reason = 'SMTP acceptance could not be confirmed. Check the sender inbox before resending.';
        if ($exception) {
            $msg = $exception->getMessage();
            if (preg_match('/535|auth|username and password not accepted|invalid login/i', $msg)) {
                $reason = 'Gmail SMTP authentication failed — please verify the 16-letter Google App Password in Settings → Email Configuration.';
            } elseif (preg_match('/timed?\s*out|could not be established|connection refused/i', $msg)) {
                $reason = 'Could not reach Gmail SMTP server in time — please retry in a moment.';
            } elseif (preg_match('/message size|too large|exceeds/i', $msg)) {
                $reason = 'Total resume attachment size exceeded Gmail limits — try sharing fewer resumes per email.';
            }
        }

        EmailLog::whereKey($this->emailLogId)->whereIn('delivery_status', ['queued', 'sending'])->update([
            'delivery_status' => 'failed',
            'smtp_response' => $reason,
        ]);

        Log::warning('Candidate share email job could not complete', [
            'email_log_id' => $this->emailLogId,
            'exception_type' => $exception ? get_class($exception) : null,
            'message' => $exception?->getMessage(),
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
