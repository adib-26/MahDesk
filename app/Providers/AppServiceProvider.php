<?php

namespace App\Providers;

use App\Authorization\RolePermissions;
use App\Enums\Permission;
use App\Hashing\UpgradingArgon2IdHasher;
use App\Models\Contact;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Workspace;
use App\Policies\ContactPolicy;
use App\Policies\TicketPolicy;
use App\Policies\WorkspacePolicy;
use App\Realtime\Realtime;
use App\Realtime\TicketActivityRecorder;
use App\Services\CustomerAccountLinker;
use App\Support\Like;
use App\Support\PasswordRules;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\PersonalAccessToken;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One recorder per request or queued job; see TicketActivityRecorder.
        $this->app->scoped(TicketActivityRecorder::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Reverb chosen but its keys are missing (a fresh .env): broadcast
        // nowhere rather than queue jobs that can only fail.
        // `php artisan reverb:install` writes the keys.
        if (config('broadcasting.default') === 'reverb' && ! Realtime::enabled()) {
            config(['broadcasting.default' => 'null']);
        }

        // Argon2id that also verifies (and upgrades) older bcrypt hashes. See config/hashing.php.
        Hash::extend('argon2id', fn ($app) => new UpgradingArgon2IdHasher($app['config']['hashing.argon'] ?? []));

        // Rules for every new password: registration, reset, change and invitation sign-up.
        Password::defaults(fn () => PasswordRules::make());

        Like::registerMacros();

        $appUrl = config('app.url');
        if (is_string($appUrl) && $appUrl !== '') {
            URL::forceRootUrl($appUrl);
            $scheme = parse_url($appUrl, PHP_URL_SCHEME);
            if (is_string($scheme) && $scheme !== '') {
                URL::forceScheme($scheme);
            }
        }

        // Link contacts only after the address is verified. Registration and
        // email changes leave email_verified_at null, so they do not claim
        // someone else's tickets.
        User::updated(function (User $user) {
            if ($user->wasChanged('email_verified_at') && $user->hasVerifiedEmail()) {
                app(CustomerAccountLinker::class)->linkVerifiedUser($user);
            }
        });

        RateLimiter::for('invitations', function (Request $request) {
            return Limit::perMinute(6)->by($request->user()?->id ?: $request->ip());
        });

        // Sign-in, registration, password confirmation and reset submissions, per IP.
        // Login additionally locks an email address after 5 failures (LoginRequest).
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(10)->by('auth:'.$request->ip()));

        // "Forgot password" sends email, so limit both per address and per IP
        // to stop mailbox flooding and account enumeration.
        RateLimiter::for('password-email', fn (Request $request) => [
            Limit::perMinutes(15, 3)->by('reset-email:'.Str::lower((string) $request->input('email'))),
            Limit::perMinute(10)->by('reset-ip:'.$request->ip()),
        ]);

        // Creating tickets and posting replies or notes. Uploads get a tighter
        // limit because each request can carry several files.
        RateLimiter::for('ticket-writes', function (Request $request) {
            $key = $request->user()?->id ?: $request->ip();
            $limits = [Limit::perMinute(30)->by('writes:'.$key)];

            if ($request->allFiles() !== []) {
                $limits[] = Limit::perMinute(10)->by('uploads:'.$key);
                $limits[] = Limit::perHour(100)->by('uploads-hourly:'.$key);
            }

            return $limits;
        });

        RateLimiter::for('downloads', fn (Request $request) => Limit::perMinute(60)->by('downloads:'.($request->user()?->id ?: $request->ip())));

        // WebSocket channel subscriptions. A desk page joins a handful of
        // channels, so this only stops scripted probing of channel names.
        RateLimiter::for('broadcasting', fn (Request $request) => Limit::perMinute(240)->by('broadcasting:'.($request->user()?->id ?: $request->ip())));

        // Public, unauthenticated help center (and its search).
        RateLimiter::for('help-center', fn (Request $request) => Limit::perMinute(60)->by('help:'.$request->ip()));

        // Authenticated API calls: per token (or per user for cookie sessions).
        RateLimiter::for('api', function (Request $request) {
            $user = $request->user();
            $token = $user?->currentAccessToken();
            $key = $token instanceof PersonalAccessToken
                ? 'token:'.$token->id
                : 'user:'.($user?->id ?? $request->ip());

            return Limit::perMinute((int) config('services.api.rate_limit', 120))->by($key);
        });

        // Credential exchange: slow down password guessing per account and per IP.
        RateLimiter::for('api-auth', function (Request $request) {
            return [
                Limit::perMinute(5)->by('email:'.Str::lower((string) $request->input('email')).'|'.$request->ip()),
                Limit::perMinute(20)->by('ip:'.$request->ip()),
            ];
        });

        Gate::policy(Ticket::class, TicketPolicy::class);
        Gate::policy(Workspace::class, WorkspacePolicy::class);
        Gate::policy(Contact::class, ContactPolicy::class);

        Gate::before(fn (User $user) => $user->isSuperAdmin() ? true : null);

        // One Gate per permission, e.g. Gate::allows('teams.manage', $workspace).
        // The role -> permission matrix lives in App\Authorization\RolePermissions.
        foreach (Permission::cases() as $permission) {
            Gate::define($permission->value, fn (User $user, Workspace $workspace) => match ($permission) {
                // Managers only get reports when they belong to a team (reports are team-scoped).
                Permission::ViewAnalytics => app(WorkspacePolicy::class)->viewAnalytics($user, $workspace),
                default => RolePermissions::allows($workspace->roleOf($user), $permission),
            });
        }

        // Gate names used before the permission list existed; kept as aliases.
        foreach ([
            'manageWorkspace' => Permission::ManageWorkspace,
            'manageMembers' => Permission::ManageMembers,
            'manageTeams' => Permission::ManageTeams,
            'viewAnalytics' => Permission::ViewAnalytics,
            'manageKnowledgeBase' => Permission::ManageKnowledgeBase,
            'viewKnowledgeBase' => Permission::ViewKnowledgeBase,
            'manageContacts' => Permission::ManageContacts,
            'manageTags' => Permission::ManageTags,
        ] as $alias => $permission) {
            Gate::define($alias, fn (User $user, Workspace $workspace) => Gate::forUser($user)->allows($permission->value, $workspace));
        }
    }
}
