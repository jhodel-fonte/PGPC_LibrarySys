#!/bin/sh
set -e

unset DB_MIGRATION_USERNAME DB_MIGRATION_PASSWORD DB_ADMIN_USERNAME DB_ADMIN_PASSWORD

echo "Preparing Laravel upload and storage directories..."
mkdir -p \
    storage/app/private \
    storage/app/private/livewire-tmp \
    storage/app/public \
    storage/app/livewire-tmp \
    storage/framework/cache \
    storage/framework/sessions \
    storage/framework/views \
    bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache
chmod -R u+rwX,g+rwX storage bootstrap/cache

echo "Preparing Nginx temporary upload directories..."

# Create Nginx temporary directories
mkdir -p /var/lib/nginx/tmp/fastcgi /var/lib/nginx/tmp/client_body

# FIX: Allow Nginx workers to traverse the parent directory
chmod 751 /var/lib/nginx

# Assign temporary directories to Nginx's worker user
chown -R www-data:www-data /var/lib/nginx/tmp

# Secure permissions for temporary directories
chmod 770 /var/lib/nginx/tmp
chmod 700 /var/lib/nginx/tmp/fastcgi
chmod 700 /var/lib/nginx/tmp/client_body

# Verify that www-data can traverse and write to the directory
su -s /bin/sh www-data -c 'test -w /var/lib/nginx/tmp/client_body'

case "$1" in
    /usr/bin/supervisord|supervisord)
        # Only the web container initializes the shared application storage/schema.
        php artisan optimize:clear
        php artisan package:discover --ansi
        php artisan storage:link --force
        php artisan route:cache
        php artisan view:cache
        ;;
esac

echo "Verifying upload runtime configuration..."
php -r 'foreach (["upload_max_filesize", "post_max_size", "upload_tmp_dir"] as $key) { echo $key . "=" . (ini_get($key) ?: "(default)") . PHP_EOL; }'
test -w storage/app/private/livewire-tmp
test -w storage/app/public

echo "Caching Laravel configuration..."
php artisan config:cache

exec "$@"
