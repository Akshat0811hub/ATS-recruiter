<?php

namespace App\Services;

use App\Models\AtsNotification;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AssistantDuty
{
    private const LAST_BRIEF = 'ats_assistant_daily_brief';

    /**
     * Twice-daily non-disruptive full ATS diagnostic check schedule (Asia/Kolkata).
     *
     * @var array<string, array{time: string, key: string, label: string}>
     */
    public const SCHEDULED_SLOTS = [
        'morning_10am' => [
            'time' => '10:00',
            'end' => '11:30',
            'key' => AtsHealthMonitor::SLOT_MORNING_KEY,
            'label' => '10:00 AM Morning ATS Check',
        ],
        'midday_2pm' => [
            'time' => '14:00',
            'end' => '15:30',
            'key' => AtsHealthMonitor::SLOT_MIDDAY_KEY,
            'label' => '2:00 PM Mid-Day ATS Check',
        ],
    ];

    public function __construct(
        private readonly AtsHealthMonitor $health,
        private readonly AssistantQueries $queries,
    ) {}

    public function run(): void
    {
        Cache::store('database')->lock('ats-assistant-duty', 240)->get(function (): void {
            $this->health->check();
            $this->dispatchDailyBriefIfDue();
            $this->runScheduledSlotsIfDue();
        });
    }

    /**
     * Trigger the 10:00 AM IST and/or 2:00 PM IST full ATS self-checks once per day
     * without blocking or stopping any ATS service. Safe to invoke from cron AND live poll.
     *
     * @return list<string> Slot names executed during this invocation
     */
    public function runScheduledSlotsIfDue(?Carbon $now = null): array
    {
        $nowIst = ($now ?? now())->copy()->timezone(AssistantQueries::TIMEZONE);
        $date = $nowIst->toDateString();
        $hhmm = $nowIst->format('H:i');

        $dueSlots = [];
        foreach (self::SCHEDULED_SLOTS as $slotId => $slot) {
            if ($hhmm >= $slot['time'] && $hhmm <= $slot['end'] && SystemSetting::getValue($slot['key']) !== $date) {
                $dueSlots[$slotId] = $slot;
            }
        }

        if ($dueSlots === []) {
            return [];
        }

        $executed = [];
        foreach ($dueSlots as $slotId => $slot) {
            $ran = Cache::store('database')->lock('ats-assistant-slot-'.$slotId, 120)->get(function () use ($slotId, $slot, $date, $nowIst): bool {
                if (SystemSetting::getValue($slot['key']) === $date) {
                    return false;
                }

                $report = $this->health->runFullDiagnostics(recordSnapshot: true);
                $this->notifyAdminsOfFullCheck($report, $slot['label'], $slotId, $nowIst);

                SystemSetting::setValue($slot['key'], $date, 'system');
                SystemSetting::setValue($slot['key'].'_at', $nowIst->toIso8601String(), 'system');

                return true;
            });

            if ($ran === true) {
                $executed[] = $slotId;
            }
        }

        return $executed;
    }

    /**
     * Run a full 10-point live ATS self-check on demand from the Assistant UI or CLI.
     *
     * @return array<string, mixed>
     */
    public function runManualFullCheck(?User $triggeredBy = null, bool $notifyAdmins = false): array
    {
        $nowIst = now(AssistantQueries::TIMEZONE);
        $report = $this->health->runFullDiagnostics(recordSnapshot: true);

        AuditService::log(
            'assistant.full_check.manual',
            SystemSetting::class,
            newValues: [
                'passed' => $report['passed_count'],
                'total' => $report['total_checks'],
                'attention' => $report['attention_count'],
                'triggered_by' => $triggeredBy?->name ?? 'CLI',
            ],
            reason: sprintf(
                'Manual full ATS check: %d/%d checks passed (%d attention)',
                $report['passed_count'],
                $report['total_checks'],
                $report['attention_count']
            )
        );

        if ($notifyAdmins) {
            $this->notifyAdminsOfFullCheck($report, 'On-Demand ATS Check', 'manual', $nowIst);
        }

        return $report;
    }

    private function dispatchDailyBriefIfDue(): void
    {
        $now = now(AssistantQueries::TIMEZONE);
        $date = $now->toDateString();
        if ($now->format('H:i') < '09:15' || SystemSetting::getValue(self::LAST_BRIEF) === $date) {
            return;
        }

        $metrics = $this->queries->briefMetrics($now->copy()->startOfDay());
        $healthIssues = count($this->health->status()['issues']);
        $message = collect($metrics)->map(fn (array $metric): string => "{$metric['label']}: {$metric['value']}")
            ->push("System checks requiring review: {$healthIssues}")->implode(' · ');

        DB::transaction(function () use ($date, $message, $now): void {
            $admins = User::query()->where('is_active', true)->whereHas('role', fn ($query) => $query->where('slug', 'super_admin'));
            foreach ($admins->cursor() as $admin) {
                AtsNotification::sendToUser(
                    $admin,
                    'ATS daily brief · '.$now->format('j M'),
                    $message,
                    'assistant_brief',
                    route('admin.assistant.index', ['brief' => 1], false),
                );
            }
            SystemSetting::setValue(self::LAST_BRIEF, $date, 'system');
        });
    }

    /**
     * Send the 10:00 AM / 2:00 PM IST full system check summary notification to all active Super Admins.
     *
     * @param  array<string, mixed>  $report
     */
    private function notifyAdminsOfFullCheck(array $report, string $slotLabel, string $slotId, Carbon $nowIst): void
    {
        $passed = (int) ($report['passed_count'] ?? 0);
        $total = (int) ($report['total_checks'] ?? 10);
        $attention = (int) ($report['attention_count'] ?? 0);
        $hasIssues = $attention > 0;

        $flaggedChecks = collect($report['checks'] ?? [])
            ->filter(fn (array $check): bool => ($check['status'] ?? 'pass') !== 'pass')
            ->values();

        if (! $hasIssues) {
            $title = "✅ {$slotLabel} · All {$passed}/{$total} Healthy";
            $message = sprintf(
                'Poora ATS check clear hai (%s)! Storage %s%% (%s), 0 duplicates, 0 runtime errors.',
                $nowIst->format('d M, g:i A').' IST',
                $report['storage_percent'] ?? 0,
                $report['storage_used'] ?? '0 B'
            );
        } else {
            $title = "⚠️ {$slotLabel} · {$attention} check(s) need attention";
            $highlights = $flaggedChecks
                ->take(4)
                ->map(fn (array $check): string => "{$check['label']}: {$check['summary']}")
                ->implode(' · ');
            if ($flaggedChecks->count() > 4) {
                $highlights .= ' · +'.($flaggedChecks->count() - 4).' more';
            }
            $message = "ATS reminder ({$passed}/{$total} passed): {$highlights}. Open Assistant to review.";
        }

        $actionUrl = route('admin.assistant.index', ['check' => 1], false);

        DB::transaction(function () use ($title, $message, $actionUrl, $hasIssues, $slotId, $passed, $total, $attention): void {
            $admins = User::query()
                ->where('is_active', true)
                ->whereHas('role', fn ($query) => $query->where('slug', 'super_admin'));

            foreach ($admins->cursor() as $admin) {
                AtsNotification::sendToUser(
                    $admin,
                    $title,
                    $message,
                    'assistant_scheduled_check',
                    $actionUrl,
                    [
                        'is_urgent' => $hasIssues,
                        'slot' => $slotId,
                        'passed_count' => $passed,
                        'total_checks' => $total,
                        'attention_count' => $attention,
                    ]
                );
            }

            AuditService::log(
                'assistant.scheduled_check',
                SystemSetting::class,
                newValues: [
                    'slot' => $slotId,
                    'passed' => $passed,
                    'total' => $total,
                    'attention' => $attention,
                ],
                reason: $title
            );
        });
    }
}
