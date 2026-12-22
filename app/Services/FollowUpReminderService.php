<?php

namespace App\Services;

use App\Models\AtsNotification;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class FollowUpReminderService
{
    public const TIMEZONE = 'Asia/Kolkata';

    /**
     * Preset reminder lead-time options (in minutes) shown in Follow-up forms.
     *
     * @return array<int, string>
     */
    public static function firstReminderOptions(): array
    {
        return [
            5 => '5 minutes before',
            10 => '10 minutes before',
            15 => '15 minutes before (Default)',
            20 => '20 minutes before',
            30 => '30 minutes before',
            45 => '45 minutes before',
            60 => '1 hour before',
            120 => '2 hours before',
            0 => 'No 1st reminder',
        ];
    }

    /**
     * Preset second/escalation reminder lead-time options (in minutes).
     *
     * @return array<int, string>
     */
    public static function secondReminderOptions(): array
    {
        return [
            0 => 'Off (no 2nd reminder)',
            2 => '2 minutes before',
            5 => '5 minutes before (Default)',
            10 => '10 minutes before',
            15 => '15 minutes before',
            30 => '30 minutes before',
        ];
    }

    /**
     * Check all pending/in-progress follow-up tasks and dispatch due 1st (default 15m)
     * and 2nd (default 5m, only if still not completed) reminders to both the assigned
     * recruiter and all active Super Admins.
     */
    public function dispatchDueReminders(?Carbon $now = null): int
    {
        $nowIst = ($now ? $now->copy() : Carbon::now(self::TIMEZONE))->timezone(self::TIMEZONE);
        $minDate = $nowIst->copy()->subDay()->toDateString();
        $maxDate = $nowIst->copy()->addDays(2)->toDateString();

        $candidateTaskIds = Task::whereIn('status', ['pending', 'in_progress'])
            ->whereBetween('due_date', [$minDate, $maxDate])
            ->where(function ($q): void {
                $q->whereNull('first_reminder_sent_at')
                    ->orWhereNull('second_reminder_sent_at');
            })
            ->limit(150)
            ->pluck('id');

        if ($candidateTaskIds->isEmpty()) {
            return 0;
        }

        $superAdminIds = User::where('is_active', true)
            ->whereHas('role', fn ($q) => $q->where('slug', 'super_admin'))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $dispatchedCount = 0;

        foreach ($candidateTaskIds as $taskId) {
            $sentForTask = DB::transaction(function () use ($taskId, $nowIst, $superAdminIds): int {
                $task = Task::lockForUpdate()
                    ->with(['assignee:id,name', 'candidate:id,full_name,mobile_number', 'jobRequirement:id,title,job_code'])
                    ->find($taskId);

                if (! $task || ! in_array($task->status, ['pending', 'in_progress'], true) || ! $task->due_date) {
                    return 0;
                }

                $dueAt = $this->resolveDueAt($task);
                if (! $dueAt) {
                    return 0;
                }

                // Skip tasks that expired more than 60 minutes ago (handled by daily overdue summary)
                $minutesUntilDue = (int) floor($nowIst->diffInSeconds($dueAt, false) / 60);
                if ($minutesUntilDue < -60) {
                    return 0;
                }

                $firstLead = max(0, (int) ($task->reminder_before_minutes ?? 15));
                $secondLead = max(0, (int) ($task->second_reminder_before_minutes ?? 5));

                // If second reminder >= first reminder when both enabled, avoid double-firing at the exact same minute
                if ($firstLead > 0 && $secondLead >= $firstLead) {
                    $secondLead = 0;
                }

                $firstDue = $firstLead > 0
                    && $task->first_reminder_sent_at === null
                    && $nowIst->greaterThanOrEqualTo($dueAt->copy()->subMinutes($firstLead));

                $secondDue = $secondLead > 0
                    && $task->second_reminder_sent_at === null
                    && $nowIst->greaterThanOrEqualTo($dueAt->copy()->subMinutes($secondLead));

                if (! $firstDue && ! $secondDue) {
                    return 0;
                }

                // If we are ALREADY inside the urgent 2nd-reminder window when neither was sent yet
                // (e.g., task created 4 min before due time), send the urgent 2nd reminder once instead of spamming both!
                if ($secondDue) {
                    $task->update([
                        'first_reminder_sent_at' => $task->first_reminder_sent_at ?? now(),
                        'second_reminder_sent_at' => now(),
                    ]);

                    return $this->notifyRecipients($task, $dueAt, $minutesUntilDue, true, $secondLead, $superAdminIds);
                }

                $task->update([
                    'first_reminder_sent_at' => now(),
                ]);

                return $this->notifyRecipients($task, $dueAt, $minutesUntilDue, false, $firstLead, $superAdminIds);
            });

            $dispatchedCount += $sentForTask;
        }

        return $dispatchedCount;
    }

    public function resolveDueAt(Task $task): ?Carbon
    {
        if (! $task->due_date) {
            return null;
        }

        $time = trim((string) ($task->due_time ?: '11:00'));
        if (! preg_match('/^\d{1,2}:\d{2}(?::\d{2})?$/', $time)) {
            $time = '11:00';
        }

        try {
            return Carbon::parse($task->due_date->toDateString().' '.$time, self::TIMEZONE);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Send reminder notifications to the assigned recruiter AND every active Super Admin.
     *
     * @param  list<int>  $superAdminIds
     */
    private function notifyRecipients(
        Task $task,
        Carbon $dueAt,
        int $minutesUntilDue,
        bool $isSecondUrgent,
        int $configuredLeadMinutes,
        array $superAdminIds
    ): int {
        $assigneeId = $task->assigned_to ? (int) $task->assigned_to : null;
        $assigneeName = $task->assignee?->name ?? 'Recruiter';
        $dueLabel = $dueAt->format('d M Y, g:i A');
        $typeLabel = Task::TYPES[$task->task_type] ?? 'Follow-up';

        $contextParts = [];
        if ($task->candidate) {
            $contextParts[] = 'Candidate: '.$task->candidate->full_name
                .($task->candidate->mobile_number ? ' ('.$task->candidate->mobile_number.')' : '');
        }
        if ($task->jobRequirement) {
            $contextParts[] = 'Job: '.$task->jobRequirement->title;
        }
        $contextText = $contextParts !== [] ? implode(' · ', $contextParts).' · ' : '';

        $remainingLabel = $minutesUntilDue > 0
            ? $this->formatMinutesLabel($minutesUntilDue)
            : 'Due Now';

        $category = $isSecondUrgent ? 'followup_reminder_urgent' : 'followup_reminder';
        $actionUrl = $task->job_requirement_id
            ? route('jobs.show', ['job' => $task->job_requirement_id], false)
            : ($task->candidate_id ? route('candidates.show', ['candidate' => $task->candidate_id], false) : '/tasks?filter=today');

        $sent = 0;
        $recipients = [];
        if ($assigneeId) {
            $recipients[$assigneeId] = false; // false = assignee (own task)
        }
        foreach ($superAdminIds as $adminId) {
            if (! array_key_exists($adminId, $recipients)) {
                $recipients[$adminId] = true; // true = super admin monitoring another recruiter's task
            }
        }

        foreach ($recipients as $userId => $isAdminCopy) {
            $ownerPrefix = $isAdminCopy ? "[{$assigneeName}] " : '';

            if ($isSecondUrgent) {
                $title = $minutesUntilDue > 0
                    ? "🔔 Urgent ({$remainingLabel} left) {$ownerPrefix}{$task->title}"
                    : "🔔 Follow-up Due Now! {$ownerPrefix}{$task->title}";
                $message = ($isAdminCopy ? "Pending for {$assigneeName} · " : 'Still pending! ')
                    ."{$typeLabel} · {$contextText}Due at {$dueLabel}. Mark complete once finished.";
            } else {
                $leadText = $minutesUntilDue > 0 ? "in {$remainingLabel}" : 'Due Now';
                $title = "⏰ Follow-up {$leadText}: {$ownerPrefix}{$task->title}";
                $message = ($isAdminCopy ? "Assigned to {$assigneeName} · " : '')
                    ."{$typeLabel} · {$contextText}Scheduled for {$dueLabel}.";
            }

            AtsNotification::create([
                'type' => 'App\\Notifications\\AtsSystemNotification',
                'notifiable_type' => User::class,
                'notifiable_id' => $userId,
                'data' => [
                    'title' => $title,
                    'message' => $message,
                    'category' => $category,
                    'action_url' => $actionUrl,
                    'task_id' => $task->id,
                    'assignee_name' => $assigneeName,
                    'due_at' => $dueLabel,
                    'lead_minutes' => $configuredLeadMinutes,
                    'is_urgent' => $isSecondUrgent,
                ],
                'category' => $category,
                'action_url' => $actionUrl,
            ]);

            $sent++;
        }

        return $sent;
    }

    private function formatMinutesLabel(int $minutes): string
    {
        if ($minutes >= 60 && $minutes % 60 === 0) {
            $hrs = intdiv($minutes, 60);

            return $hrs === 1 ? '1 hr' : "{$hrs} hrs";
        }

        return "{$minutes} min";
    }
}
