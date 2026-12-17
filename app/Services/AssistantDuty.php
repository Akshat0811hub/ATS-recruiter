<?php

namespace App\Services;

use App\Models\AtsNotification;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AssistantDuty
{
    private const LAST_BRIEF = 'ats_assistant_daily_brief';

    public function __construct(
        private readonly AtsHealthMonitor $health,
        private readonly AssistantQueries $queries,
    ) {}

    public function run(): void
    {
        Cache::store('database')->lock('ats-assistant-duty', 240)->get(function (): void {
            $this->health->check();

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
                        $admin, 'ATS daily brief · '.$now->format('j M'), $message, 'assistant_brief',
                        route('admin.assistant.index', ['brief' => 1], false),
                    );
                }
                SystemSetting::setValue(self::LAST_BRIEF, $date, 'system');
            });
        });
    }
}
