<?php

namespace App\Providers;

use App\Models\AtsNotification;
use App\Models\SystemSetting;
use App\Models\User;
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
            $view->with('unreadNotificationsCount', Auth::check()
                ? AtsNotification::where('notifiable_type', User::class)
                    ->where('notifiable_id', Auth::id())->whereNull('read_at')->count()
                : 0);
        });
    }
}
