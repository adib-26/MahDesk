#!/bin/sh
set -eu

# One image, several roles. compose.yaml starts each in its own container:
#   web        migrations, optional demo seed, then the HTTP server
#   horizon    queue workers for Redis (config/horizon.php)
#   reverb     the WebSocket server for live updates
#   scheduler  runs routes/console.php every minute
#   worker     plain queue worker, for QUEUE_CONNECTION=database
# Anything else runs as a command, e.g. `docker compose run app php artisan tinker`.
role="${1:-web}"

cd /var/www/html
mkdir -p /data

# Every role must share one APP_KEY: workers decrypt payloads and sessions the
# web container encrypted. The web container creates it on first start.
if [ -z "${APP_KEY:-}" ]; then
    if [ "${role}" = "web" ] && [ ! -s /data/.app_key ]; then
        php artisan key:generate --show > /data/.app_key
    fi

    waited=0
    while [ ! -s /data/.app_key ]; do
        if [ "${waited}" -ge 120 ]; then
            echo "No application key in /data/.app_key. Start the web container first." >&2
            exit 1
        fi
        sleep 1
        waited=$((waited + 1))
    done

    APP_KEY="$(cat /data/.app_key)"
    export APP_KEY
fi

case "${role}" in
    web)
        touch "${DB_DATABASE:-/data/database.sqlite}"
        php artisan migrate --force

        user_count="$(php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo Illuminate\Support\Facades\DB::table("users")->count();')"

        # Demo accounts use the password "password", including a super admin.
        # Seed only when SEED_DEMO=true. Compose sets that for local use.
        # A production boot with an empty database must not create those accounts.
        if [ "${user_count}" = "0" ] && [ "${SEED_DEMO:-false}" = "true" ]; then
            php artisan db:seed --force
        fi

        # --no-reload lets PHP_CLI_SERVER_WORKERS fork several worker processes
        # and avoids the development server watching files on every request.
        exec php artisan serve --host=0.0.0.0 --port=8000 --no-reload
        ;;
    horizon)
        exec php artisan horizon
        ;;
    reverb)
        exec php artisan reverb:start --host=0.0.0.0 --port="${REVERB_SERVER_PORT:-8080}"
        ;;
    scheduler)
        exec php artisan schedule:work
        ;;
    worker)
        exec php artisan queue:work --queue=realtime,notifications,inbound,automations,default --sleep=1 --tries=3 --backoff=10 --timeout=90
        ;;
    *)
        exec "$@"
        ;;
esac
