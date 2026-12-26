<?php

namespace App\Providers;

use App\Models\ActivityLog;
use App\Models\AtsNotification;
use App\Models\Candidate;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\RecruitmentAccess;
use App\Services\S3CompatibleFlysystemAdapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use League\Flysystem\Filesystem;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->environment('production') && str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        Storage::extend('s3_compatible', function ($app, array $config) {
            if (empty($config['bucket'])) {
                try {
                    $encryptedJson = SystemSetting::getValue('overflow_s3_credentials');
                    if (! empty($encryptedJson)) {
                        $saved = json_decode(Crypt::decryptString((string) $encryptedJson), true);
                        if (is_array($saved)) {
                            $config = array_merge($config, array_filter($saved, fn ($v) => $v !== null && $v !== ''));
                        }
                    }
                } catch (\Throwable) {
                    // Safe fallback prior to migrations
                }
            }

            $adapter = new S3CompatibleFlysystemAdapter($config);

            return new FilesystemAdapter(new Filesystem($adapter, $config), $adapter, $config);
        });

        View::composer('layouts.app', function ($view): void {
            $authUser = Auth::user();
            $effectiveUser = RecruitmentAccess::effectiveUser();
            $viewAsUser = ($authUser && $effectiveUser && $effectiveUser->id !== $authUser->id) ? $effectiveUser : null;

            $unreadCount = $authUser
                ? AtsNotification::where('notifiable_type', User::class)
                    ->where('notifiable_id', $effectiveUser?->id ?? $authUser->id)
                    ->whereNull('read_at')
                    ->count()
                : 0;

            $onlineUsers = collect();
            if ($authUser && ($authUser->isSuperAdmin() || $authUser->isTeamLeader())) {
                try {
                    $onlineQuery = User::with('role')
                        ->where('is_active', true)
                        ->whereHas('role', fn ($q) => $q->where('slug', '!=', 'client'))
                        ->where(function ($q) use ($authUser) {
                            $q->where('last_seen_at', '>=', now()->subMinutes(10))
                                ->orWhere('id', $authUser->id);
                        });

                    if ($authUser->isTeamLeader()) {
                        $onlineQuery->where(function ($q) use ($authUser) {
                            $q->where('id', $authUser->id)
                                ->orWhere('reporting_manager_id', $authUser->id);
                        });
                    }

                    $onlineUsers = $onlineQuery
                        ->orderByDesc('last_seen_at')
                        ->limit(30)
                        ->get(['id', 'name', 'email', 'role_id', 'reporting_manager_id', 'last_seen_at']);
                } catch (\Throwable) {
                    $onlineUsers = collect();
                }
            }

            $adminRecentHistory = collect();
            if ($authUser && $authUser->isSuperAdmin()) {
                try {
                    $recentLogs = ActivityLog::with('user:id,name')
                        ->where('created_at', '>=', now()->subDays(2))
                        ->orderByDesc('created_at')
                        ->limit(40)
                        ->get();

                    $candidateIds = $recentLogs
                        ->where('subject_type', Candidate::class)
                        ->pluck('subject_id')
                        ->filter()
                        ->unique()
                        ->values();

                    $candidateMap = $candidateIds->isNotEmpty()
                        ? Candidate::withTrashed()
                            ->whereIn('id', $candidateIds)
                            ->get(['id', 'full_name', 'deleted_at'])
                            ->keyBy('id')
                        : collect();

                    $adminRecentHistory = $recentLogs->map(function (ActivityLog $log) use ($candidateMap): array {
                        $candidate = $log->subject_type === Candidate::class
                            ? $candidateMap->get($log->subject_id)
                            : null;

                        $category = match ($log->event) {
                            'rejected_from_job' => 'rejected',
                            'candidate_transferred' => 'transfers',
                            'stage_changed', 'candidate_restored' => 'stages',
                            'bulk_import_created', 'bulk_import_reverted' => 'imports',
                            default => 'other',
                        };

                        $badgeLabel = match ($log->event) {
                            'rejected_from_job' => 'Rejected',
                            'candidate_transferred' => 'Transferred',
                            'candidate_restored' => 'Restored',
                            'stage_changed' => 'Stage',
                            'candidate_created' => 'Added',
                            'candidate_updated' => 'Updated',
                            'bulk_import_created' => 'Imported',
                            'bulk_import_reverted' => 'Import Undone',
                            default => ucfirst(str_replace('_', ' ', (string) $log->event)),
                        };

                        return [
                            'id' => $log->id,
                            'event' => $log->event,
                            'category' => $category,
                            'badge' => $badgeLabel,
                            'actor' => $log->user?->name ?? 'System',
                            'candidate_name' => $candidate?->full_name,
                            'candidate_url' => ($candidate && ! $candidate->trashed()) ? route('candidates.show', $candidate->id) : null,
                            'title' => $log->title,
                            'description' => $log->description,
                            'time_ago' => $log->created_at?->diffForHumans() ?? '',
                            'time_exact' => $log->created_at?->timezone('Asia/Kolkata')->format('j M, g:i A') ?? '',
                        ];
                    })->values();
                } catch (\Throwable) {
                    $adminRecentHistory = collect();
                }
            }

            $view->with([
                'unreadNotificationsCount' => $unreadCount,
                'onlineUsers' => $onlineUsers,
                'onlineUsersCount' => $onlineUsers->count(),
                'adminRecentHistory' => $adminRecentHistory,
                'adminRecentHistoryCount' => $adminRecentHistory->count(),
                'viewAsUser' => $viewAsUser,
                'effectiveUser' => $effectiveUser,
            ]);
        });
    }
}
