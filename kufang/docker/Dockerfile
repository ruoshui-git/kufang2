FROM node:24-bookworm-slim@sha256:f3690d9da7fcdea20facb2f14f08cbd0f6e442164d8b4bae44f11e850597b48f AS frontend
WORKDIR /app
ENV COREPACK_ENABLE_DOWNLOAD_PROMPT=0
RUN apt-get update && apt-get install -y --no-install-recommends time && rm -rf /var/lib/apt/lists/* \
    && corepack enable
COPY package.json pnpm-lock.yaml pnpm-workspace.yaml .npmrc ./
RUN /usr/bin/time -f 'pnpm-install wall=%e sec max-process-rss=%M KiB' pnpm install --frozen-lockfile
COPY . .
RUN /usr/bin/time -f 'vite-build wall=%e sec max-process-rss=%M KiB' node docker/build-frontend.mjs

FROM composer:2.11.3@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365 AS composer

FROM php:8.5.13-fpm-bookworm@sha256:b339335d5afbf13a15433bfb93fc3030942c7f922b512fe4dd2341854c825daa AS base
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_HOME=/tmp/kufang-composer
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libpng-dev libzip-dev libjpeg62-turbo-dev libwebp-dev nginx libnginx-mod-http-lua unzip time python3-gi-cairo gir1.2-pango-1.0 fonts-noto-cjk \
    && /usr/bin/time -f 'php-extensions wall=%e sec max-process-rss=%M KiB' sh -c 'docker-php-ext-configure gd --with-jpeg --with-webp && docker-php-ext-install pdo_pgsql gd zip pcntl' \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
COPY docker/fpm.ini /usr/local/etc/php/conf.d/zz-kufang.ini
COPY docker/php-fpm.conf /usr/local/etc/kufang-fpm.conf
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/fastcgi.conf /etc/nginx/kufang-fastcgi.conf
COPY docker/security-headers.conf /etc/nginx/kufang-security-headers.conf
COPY docker/start docker/web docker/operator docker/worker /usr/local/bin/
RUN mkdir -p /var/lib/kufang/private \
    && touch /var/lib/kufang/private/.decode-lock \
    && chown -R www-data:www-data /var/lib/kufang/private
COPY composer.json composer.lock ./
ENTRYPOINT ["/usr/local/bin/start"]

FROM base AS production
ENV P3B_PROFILE=production
RUN /usr/bin/time -f 'composer-install-production wall=%e sec max-process-rss=%M KiB' \
    composer install --no-dev --no-scripts --no-interaction --prefer-dist --no-progress
COPY artisan ./
COPY app/Console app/Console
COPY app/Domain app/Domain
COPY app/Http app/Http
COPY app/Providers app/Providers
COPY bootstrap bootstrap
COPY config config
COPY database database
COPY public public
COPY resources/views resources/views
COPY routes routes
COPY docker/upload-deadline.lua docker/verify-production-files docker/
COPY --from=frontend /app/public/build public/build
COPY --from=frontend /app/frontend-artifacts.sha256 ./
COPY docker/fpm-opcache.ini /usr/local/etc/php/conf.d/zzz-kufang-opcache.ini
RUN mkdir -p bootstrap/cache storage/framework/views storage/framework/cache storage/framework/sessions storage/logs \
    && composer dump-autoload --no-dev --optimize --no-scripts \
    && php artisan package:discover \
    && rm -rf "$COMPOSER_HOME" \
    && chown -R www-data:www-data storage
USER www-data
CMD ["web"]

FROM production AS production-test
ENV P3B_PROFILE=production-test
COPY app/Testing app/Testing
COPY docker/ingress-fixture.conf docker/

FROM base AS dev
ENV P3B_PROFILE=dev
# Fetch PHPStan's large locked dist before Composer's parallel downloads.
# Composer 2.11 uses the SHA-1 of the dist URL as its archive cache key.
RUN set -eu; \
    phpstan_dist=$(php -r 'foreach (json_decode(file_get_contents("composer.lock"), true)["packages-dev"] as $package) { if ($package["name"] === "phpstan/phpstan") { echo $package["dist"]["url"]; exit; } } exit(1);'); \
    phpstan_cache="$(composer config cache-files-dir)/phpstan/phpstan"; \
    phpstan_key=$(printf '%s' "$phpstan_dist" | sha1sum | cut -d ' ' -f 1); \
    mkdir -p "$phpstan_cache"; \
    curl --fail --silent --show-error --location --retry 5 --retry-delay 5 --retry-all-errors --connect-timeout 30 --max-time 900 \
        "$phpstan_dist" --output "$phpstan_cache/$phpstan_key.zip"; \
    /usr/bin/time -f 'composer-install-dev wall=%e sec max-process-rss=%M KiB' \
        composer install --no-scripts --no-interaction --prefer-dist --no-progress
COPY . .
COPY --from=frontend /app/public/build public/build
RUN mkdir -p bootstrap/cache storage/framework/views storage/framework/cache/quality storage/framework/sessions storage/logs \
        vendor/pestphp/pest/.temp vendor/pestphp/pest-plugin-mutate/.temp \
    && composer dump-autoload --optimize --no-scripts \
    && php artisan package:discover \
    && rm -rf "$COMPOSER_HOME" \
    && chown -R www-data:www-data storage vendor/pestphp/pest/.temp vendor/pestphp/pest-plugin-mutate/.temp
USER www-data
CMD ["web"]
