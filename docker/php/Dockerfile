# Debian, not Alpine: PhpStorm's dev container backend doesn't run on Alpine (see .devcontainer/).
FROM php:8.4-fpm-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libpq-dev \
    && docker-php-ext-install pdo pdo_pgsql opcache sockets pcntl \
    && pecl install xdebug redis \
    && docker-php-ext-enable xdebug redis \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# RoadRunner, the server Laravel Octane runs on (version 3)
COPY --from=ghcr.io/roadrunner-server/roadrunner:latest /usr/bin/rr /usr/local/bin/rr

# Node for Vite (src/package.json)
COPY --from=node:22-bookworm-slim /usr/local/bin/node /usr/local/bin/node
COPY --from=node:22-bookworm-slim /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

RUN { \
    echo 'opcache.enable=1'; \
    echo 'opcache.memory_consumption=128'; \
    echo 'opcache.interned_strings_buffer=16'; \
    echo 'opcache.max_accelerated_files=10000'; \
    echo 'opcache.validate_timestamps=1'; \
} > /usr/local/etc/php/conf.d/opcache.ini

# Xdebug is off unless XDEBUG_MODE says otherwise (docker-compose.yml), so it doesn't slow down load tests.
# PhpStorm runs inside this container, so it listens on localhost.
RUN { \
    echo 'xdebug.mode="off"'; \
    echo 'xdebug.start_with_request=trigger'; \
    echo 'xdebug.client_host=localhost'; \
} > /usr/local/etc/php/conf.d/xdebug.ini

# The user from docker-compose.yml (1000:1000), with a home folder so PhpStorm can install its backend.
RUN groupadd --gid 1000 dev && useradd --uid 1000 --gid 1000 --create-home --shell /bin/bash dev

WORKDIR /var/www/html
