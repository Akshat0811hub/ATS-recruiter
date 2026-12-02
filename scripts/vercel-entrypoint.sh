#!/bin/sh
set -e

LISTEN_PORT="${PORT:-80}"

export APP_ENV="${APP_ENV:-production}"
export APP_DEBUG="${APP_DEBUG:-false}"
export APP_TIMEZONE="${APP_TIMEZONE:-Asia/Kolkata}"
export APP_CURRENCY="${APP_CURRENCY:-INR}"
export APP_STORAGE_PATH="${APP_STORAGE_PATH:-/tmp/storage}"
export FILESYSTEM_LOCAL_ROOT="${FILESYSTEM_LOCAL_ROOT:-/tmp/storage/app/private}"
export VIEW_COMPILED_PATH="/tmp/storage/framework/views"
export APP_SERVICES_CACHE="/tmp/bootstrap-cache/services.php"
export APP_PACKAGES_CACHE="/tmp/bootstrap-cache/packages.php"
export APP_CONFIG_CACHE="/tmp/bootstrap-cache/config.php"
export APP_ROUTES_CACHE="/tmp/bootstrap-cache/routes.php"
export APP_EVENTS_CACHE="/tmp/bootstrap-cache/events.php"
export SESSION_DRIVER="${SESSION_DRIVER:-cookie}"
export LOG_CHANNEL="${LOG_CHANNEL:-stderr}"
export CACHE_STORE="${CACHE_STORE:-database}"
export QUEUE_CONNECTION="${QUEUE_CONNECTION:-sync}"

mkdir -p \
    /tmp/db \
    /tmp/bootstrap-cache \
    /tmp/storage/app/private \
    /tmp/storage/app/public \
    /tmp/storage/app/backups \
    /tmp/storage/framework/cache/data \
    /tmp/storage/framework/sessions \
    /tmp/storage/framework/views \
    /tmp/storage/logs \
    /run/nginx

if [ -z "${APP_KEY:-}" ]; then
    export APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"
fi

if [ -n "${DATABASE_URL:-}" ] || [ -n "${POSTGRES_URL:-}" ]; then
    export DB_CONNECTION="${DB_CONNECTION:-pgsql}"
    export DB_URL="${DB_URL:-${DATABASE_URL:-$POSTGRES_URL}}"
    php /var/www/html/artisan migrate --force --no-interaction
    php /var/www/html/artisan ats:ensure-foundation --no-interaction || true
elif [ -n "${DB_HOST:-}" ] && [ "${DB_CONNECTION:-}" = "mysql" ]; then
    php /var/www/html/artisan migrate --force --no-interaction
    php /var/www/html/artisan ats:ensure-foundation --no-interaction || true
else
    export DB_CONNECTION="sqlite"
    export DB_DATABASE="/tmp/db/database.sqlite"
    if [ ! -f /tmp/db/database.sqlite ]; then
        cp /opt/ats-seed/database.sqlite /tmp/db/database.sqlite
        ADMIN_PASS="${ATS_INITIAL_ADMIN_PASSWORD:-${SUPER_ADMIN_PASSWORD:-}}"
        if [ -n "${ADMIN_PASS}" ]; then
            php /var/www/html/artisan ats:reset-admin "jinendra@orbitouch-hr.com" "${ADMIN_PASS}" --no-interaction >/dev/null 2>&1 || true
        fi
    fi
fi

cp -f /var/www/html/bootstrap/cache/packages.php /tmp/bootstrap-cache/packages.php 2>/dev/null || true
cp -f /var/www/html/bootstrap/cache/services.php /tmp/bootstrap-cache/services.php 2>/dev/null || true

php /var/www/html/artisan config:cache --no-interaction >/dev/null 2>&1 || true
php /var/www/html/artisan route:cache --no-interaction >/dev/null 2>&1 || true

chown -R www-data:www-data /tmp/db /tmp/storage /tmp/bootstrap-cache
chmod -R 775 /tmp/db /tmp/storage /tmp/bootstrap-cache

cat > /tmp/nginx.conf <<EOF
worker_processes auto;
pid /tmp/nginx.pid;
error_log /dev/stderr warn;

events {
    worker_connections 1024;
}

http {
    include /etc/nginx/mime.types;
    default_type application/octet-stream;
    access_log /dev/stdout;

    client_body_temp_path /tmp/nginx_body;
    proxy_temp_path /tmp/nginx_proxy;
    fastcgi_temp_path /tmp/nginx_fastcgi;
    uwsgi_temp_path /tmp/nginx_uwsgi;
    scgi_temp_path /tmp/nginx_scgi;

    sendfile on;
    tcp_nopush on;
    keepalive_timeout 65;
    client_max_body_size 25M;
    gzip on;
    gzip_types text/plain text/css application/json application/javascript text/xml application/xml image/svg+xml;

    server {
        listen 0.0.0.0:${LISTEN_PORT};
        server_name _;
        root /var/www/html/public;
        index index.php;
        charset utf-8;

        location /build/ {
            expires 1y;
            add_header Cache-Control "public, immutable";
            try_files \$uri =404;
        }

        location / {
            try_files \$uri \$uri/ /index.php?\$query_string;
        }

        location = /favicon.ico { access_log off; log_not_found off; }
        location = /robots.txt  { access_log off; log_not_found off; }

        location ~ \.php\$ {
            fastcgi_pass 127.0.0.1:9000;
            fastcgi_index index.php;
            fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
            include /etc/nginx/fastcgi_params;
            fastcgi_param HTTPS on;
            fastcgi_param HTTP_X_FORWARDED_PROTO https;
            fastcgi_buffers 16 16k;
            fastcgi_buffer_size 32k;
            fastcgi_read_timeout 120s;
        }
    }
}
EOF

php-fpm -D
exec nginx -c /tmp/nginx.conf -g "daemon off;"
