#!/bin/sh
set -eu

cd /var/www/html
mkdir -p /data

if [ -z "${APP_KEY:-}" ]; then
    if [ ! -s /data/.app_key ]; then
        php artisan key:generate --show > /data/.app_key
    fi
    APP_KEY="$(cat /data/.app_key)"
    export APP_KEY
fi

touch "${DB_DATABASE:-/data/database.sqlite}"

php artisan migrate --force

user_count="$(php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo Illuminate\Support\Facades\DB::table("users")->count();')"

# Demo accounts use the password "password", including a super admin.
# Seed only when SEED_DEMO=true. Compose sets that for local use.
# A production boot with an empty database must not create those accounts.
if [ "${user_count}" = "0" ] && [ "${SEED_DEMO:-false}" = "true" ]; then
    php artisan db:seed --force
fi

php artisan queue:work --sleep=1 --tries=1 --timeout=90 >/proc/1/fd/1 2>/proc/1/fd/2 &
php artisan schedule:work >/proc/1/fd/1 2>/proc/1/fd/2 &

exec php artisan serve --host=0.0.0.0 --port=8000
