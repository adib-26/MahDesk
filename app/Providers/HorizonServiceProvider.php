<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        parent::boot();

        // Long queue waits and failed jobs, by email through the app's mailer.
        if ($email = config('horizon.notify_email')) {
            Horizon::routeMailNotificationsTo($email);
        }
    }

    /**
     * The dashboard shows job payloads, which include customer email
     * addresses and ticket subjects. Only platform administrators may open it.
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', fn (?User $user = null) => (bool) $user?->isSuperAdmin());
    }

    /**
     * Horizon's default lets anyone in when APP_ENV=local. The gate applies in
     * every environment here, so a laptop on a shared network is covered too.
     */
    protected function authorization(): void
    {
        $this->gate();

        Horizon::auth(fn ($request) => Gate::check('viewHorizon', [$request->user()]));
    }
}
