FROM composer:2.11.3 AS composer
FROM php:8.5.13-fpm-bookworm AS toolchain
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_HOME=/tmp/kufang-composer
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libpng-dev libjpeg62-turbo-dev nginx unzip time \
    && /usr/bin/time -f 'pdo-pgsql wall=%e sec max-process-rss=%M KiB' sh -c 'docker-php-ext-configure gd --with-jpeg && docker-php-ext-install pdo_pgsql gd' \
    && if [ -r /sys/fs/cgroup/memory.peak ]; then printf 'toolchain-run cgroup-peak-bytes='; cat /sys/fs/cgroup/memory.peak; fi \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /app

FROM toolchain AS dependencies
COPY composer.json composer.lock ./
RUN /usr/bin/time -f 'composer-install wall=%e sec max-process-rss=%M KiB' composer install --no-interaction --prefer-dist --no-progress \
    && if [ -r /sys/fs/cgroup/memory.peak ]; then printf 'dependencies-run cgroup-peak-bytes='; cat /sys/fs/cgroup/memory.peak; fi
COPY . .
RUN mkdir -p bootstrap/cache storage/framework/views storage/logs /var/lib/kufang/private \
        vendor/pestphp/pest/.temp vendor/pestphp/pest-plugin-mutate/.temp \
    && chown -R www-data:www-data bootstrap/cache storage /var/lib/kufang/private \
        vendor/pestphp/pest/.temp vendor/pestphp/pest-plugin-mutate/.temp

ENTRYPOINT ["docker/start"]

FROM dependencies AS web
RUN apt-get update \
    && apt-get install -y --no-install-recommends libnginx-mod-http-lua \
    && rm -rf /var/lib/apt/lists/* \
    && cp docker/nginx.conf /etc/nginx/nginx.conf \
    && cp docker/fastcgi.conf /etc/nginx/kufang-fastcgi.conf \
    && touch /var/lib/kufang/private/.decode-lock \
    && chown www-data:www-data /var/lib/kufang/private/.decode-lock \
    && cp docker/fpm.ini "$PHP_INI_DIR/conf.d/zz-kufang.ini" \
    && mkdir -p /run/nginx
CMD ["docker/production"]

FROM web AS production
ENV P3B_PROFILE=production
RUN cp docker/fpm-opcache.ini "$PHP_INI_DIR/conf.d/zzz-kufang-opcache.ini"

FROM web AS dev
ENV P3B_PROFILE=dev
