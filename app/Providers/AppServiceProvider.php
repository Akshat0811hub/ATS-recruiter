<?php

namespace App\Providers;

use App\Models\AtsNotification;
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

            $view->with([
                'unreadNotificationsCount' => $unreadCount,
                'onlineUsers' => $onlineUsers,
                'onlineUsersCount' => $onlineUsers->count(),
                'viewAsUser' => $viewAsUser,
                'effectiveUser' => $effectiveUser,
            ]);
        });
    }
}
