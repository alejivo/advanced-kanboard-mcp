FROM php:8.3-cli

# Kanboard 1.2.45 matches kanboard/kanboard:v1.2.45 in docker-compose.yml.
# The plugin is not copied in. Mount it at /plugin when running PHPUnit.

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git \
        unzip \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libonig-dev \
        libsqlite3-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" gd mbstring pdo_mysql pdo_sqlite \
    && rm -rf /var/lib/apt/lists/* \
    && echo 'memory_limit=512M' > /usr/local/etc/php/conf.d/memory.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ARG KANBOARD_VERSION=1.2.45
# Git clone, not the release tarball: that archive drops tests/ and composer.json.
RUN git clone --depth 1 --branch "v${KANBOARD_VERSION}" https://github.com/kanboard/kanboard.git /kanboard \
    && rm -rf /kanboard/.git \
    && COMPOSER_ALLOW_SUPERUSER=1 composer install \
        --no-interaction \
        --prefer-dist \
        --no-progress \
        --working-dir=/kanboard \
    && mkdir -p /kanboard/data/files /kanboard/data/cache /kanboard/plugins \
    && useradd --create-home --uid 1000 --shell /usr/sbin/nologin phpunit \
    && chown -R phpunit:phpunit /kanboard/data

WORKDIR /kanboard
ENV KANBOARD_ROOT=/kanboard
USER phpunit

CMD ["php", "vendor/bin/phpunit", "-c", "/plugin/phpunit.xml.dist"]
