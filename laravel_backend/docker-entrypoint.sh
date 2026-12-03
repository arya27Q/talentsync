#!/usr/bin/env bash
set -euo pipefail

PORT="${PORT:-8080}"

# Render Nginx site config for Railway's assigned PORT
sed "s/__PORT__/${PORT}/g" /etc/nginx/sites-available/laravel.template > /etc/nginx/sites-enabled/laravel.conf
nginx -t

# Ensure storage & volume directories exist and are writable by www-data
mkdir -p \
  /var/www/html/storage/app/public \
  /var/www/html/storage/framework/cache/data \
  /var/www/html/storage/framework/sessions \
  /var/www/html/storage/framework/views \
  /var/www/html/storage/logs \
  /var/www/html/bootstrap/cache

chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

# Connect public/storage symlink cleanly
rm -rf /var/www/html/public/storage
ln -s /var/www/html/storage/app/public /var/www/html/public/storage

# Wait for MySQL to accept connections (up to 30s)
if [ "${DB_CONNECTION:-mysql}" = "mysql" ] && [ -n "${DB_HOST:-}" ]; then
  echo "[entrypoint] Waiting for MySQL at ${DB_HOST}:${DB_PORT:-3306}..."
  php -r '
    $host = getenv("DB_HOST");
    $port = getenv("DB_PORT") ?: 3306;
    $db   = getenv("DB_DATABASE") ?: "";
    $user = getenv("DB_USERNAME") ?: "root";
    $pass = getenv("DB_PASSWORD") ?: "";
    for ($i = 1; $i <= 30; $i++) {
      try {
        new PDO("mysql:host={$host};port={$port};dbname={$db}", $user, $pass, [PDO::ATTR_TIMEOUT => 2]);
        fwrite(STDOUT, "[entrypoint] MySQL is ready.\n");
        exit(0);
      } catch (Throwable $e) {
        fwrite(STDOUT, "[entrypoint] Attempt {$i}/30: waiting for MySQL...\n");
        sleep(1);
      }
    }
    fwrite(STDERR, "[entrypoint] Warning: MySQL not ready after 30s, continuing anyway.\n");
  '
fi

echo "[entrypoint] Running database migrations..."
php artisan migrate --force

# Opt-in one-shot fresh database reset (preserves roles + admin@talentsync.id)
if [ "${RUN_FRESH_RESET_ON_BOOT:-false}" = "true" ]; then
  echo "[entrypoint] RUN_FRESH_RESET_ON_BOOT=true -> resetting operational tables..."
  php artisan talentsync:reset-fresh --force
fi

# Optionally seed initial demo data once when database is empty
if [ "${SEED_DEMO_ON_BOOT:-false}" = "true" ]; then
  USER_COUNT="$(php -r '
    require "/var/www/html/vendor/autoload.php";
    $app = require "/var/www/html/bootstrap/app.php";
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    echo App\Models\User::count();
  ' 2>/dev/null || echo "1")"

  if [ "${USER_COUNT}" = "0" ]; then
    echo "[entrypoint] Empty users table detected. Seeding initial TalentSync data..."
    php artisan db:seed --force
  else
    echo "[entrypoint] Database already has ${USER_COUNT} user(s); skipping demo seed."
  fi
fi

echo "[entrypoint] Caching Laravel configuration and routes..."
php artisan config:clear
php artisan config:cache
php artisan route:cache

echo "[entrypoint] Starting PHP-FPM & Nginx on port ${PORT}..."
php-fpm -D
exec nginx -g "daemon off;"
