# Production performance deployment

## Runtime and upload limits

PHP 8.3+ with fileinfo, mbstring, pdo_mysql, OpenSSL, GD and WebP support is required. Imagick is preferred and automatically used with bounded resources; GD is the guarded fallback. Redis, Brotli and AVIF are optional. AVIF is deliberately not generated until reliable encoder support is verified; WebP is required.

```ini
upload_max_filesize=50M
post_max_size=128M
memory_limit=256M
max_execution_time=120
max_file_uploads=20
```

For Nginx also set client_max_body_size to 128m. On Apache/cPanel set the PHP values in MultiPHP INI Editor and ensure LimitRequestBody is at least 134217728. The request allowance does not mean PHP loads every upload into memory.

## Exact deployment

For any multi-country version, first complete the [release gates and verified backup/restore rehearsal](multi-country-release-gates.md). The commands below are not authorization to modify production or enable private preview features.

```bash
composer install --no-dev --optimize-autoloader
npm ci
npm run build
php artisan migrate --force
php artisan storage:link
php artisan optimize
php artisan images --dry-run --batch=100
php artisan images --batch=100
```

Set APP_ENV=production and APP_DEBUG=false. Ensure the web user can write storage and bootstrap/cache. Add the scheduler:

```cron
* * * * * cd /var/www/store-ecom && php artisan schedule:run >> /dev/null 2>&1
```

Prefer CACHE_STORE=redis, SESSION_DRIVER=redis and QUEUE_CONNECTION=redis when Redis is available. Shared hosting can keep the database fallbacks; the repository includes cache, session and jobs migrations.

## Queue worker

Notification jobs use the mail queue, retry four times, and back off for 30, 120 and 600 seconds. Order creation and stock updates remain synchronous and transactional.

```ini
[program:store-worker]
command=/usr/bin/php /var/www/store-ecom/artisan queue:work --queue=mail,default --sleep=2 --tries=4 --timeout=120 --max-time=3600
directory=/var/www/store-ecom
user=www-data
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
redirect_stderr=true
stdout_logfile=/var/www/store-ecom/storage/logs/worker.log
```

Run php artisan queue:restart after deployments. On cPanel without persistent workers, schedule php artisan queue:work --queue=mail,default --stop-when-empty --tries=4 once per minute.

## Nginx example

```nginx
server {
    listen 443 ssl http2;
    server_name example.com;
    root /var/www/store-ecom/public;
    index index.php;
    client_max_body_size 128m;
    gzip on;
    gzip_vary on;
    gzip_types text/plain text/css application/json application/javascript image/svg+xml;
    # Optional when the module exists:
    # brotli on; brotli_comp_level 5;

    location ^~ /build/ {
        try_files $uri =404;
        access_log off;
        expires 1y;
        add_header Cache-Control "public, max-age=31536000, immutable";
    }
    location ~ ^/storage/(products|variants|categories|banners|branding)/.+-(160|480|640|800|1000|1200|1920)\.webp$ {
        try_files $uri =404;
        access_log off;
        expires 1y;
        add_header Cache-Control "public, max-age=31536000, immutable";
    }
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }
    location ~ /\. { deny all; }
    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options SAMEORIGIN always;
    add_header Referrer-Policy strict-origin-when-cross-origin always;
}
```

The shipped public/.htaccess supplies MIME types, compression, immutable static caching, and conservative security headers for Apache. Configure HTTPS redirection at the virtual-host or hosting-panel layer so proxy/CDN TLS termination is handled correctly.

Enable OPcache with opcache.enable=1, opcache.memory_consumption=128, opcache.max_accelerated_files=20000 and opcache.validate_timestamps=0, then restart PHP-FPM after deployment. A CDN may cache build assets and versioned derivative paths, but dynamic HTML, cart and checkout must bypass shared caching.
