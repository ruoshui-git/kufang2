FROM composer:2.11.3 AS composer
FROM php:8.5.13-cli-bookworm AS toolchain
ENV COMPOSER_ALLOW_SUPERUSER=1
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev unzip time \
    && /usr/bin/time -f 'pdo-pgsql wall=%e sec max-process-rss=%M KiB' docker-php-ext-install pdo_pgsql \
    && if [ -r /sys/fs/cgroup/memory.peak ]; then printf 'toolchain-run cgroup-peak-bytes='; cat /sys/fs/cgroup/memory.peak; fi \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /app

FROM toolchain AS app
COPY composer.json composer.lock ./
RUN /usr/bin/time -f 'composer-install wall=%e sec max-process-rss=%M KiB' composer install --no-interaction --prefer-dist --no-progress \
    && if [ -r /sys/fs/cgroup/memory.peak ]; then printf 'dependencies-run cgroup-peak-bytes='; cat /sys/fs/cgroup/memory.peak; fi
COPY . .
RUN mkdir -p bootstrap/cache storage/framework/views storage/logs
ENV PHP_CLI_SERVER_WORKERS=4
CMD ["php", "-d", "display_errors=0", "-d", "log_errors=1", "-d", "post_max_size=17M", "-S", "0.0.0.0:8310", "-t", "public", "public/index.php"]
