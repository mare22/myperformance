# php-fpm image for the app, queue and scheduler containers and the `composer` tools service.
# Runs as UID:GID, the user that owns the checkout (compose passes MP_UID and MP_GID from
# mp.env), so the bind-mounted api/ stays theirs.
FROM php:8.4-fpm-alpine

ARG UID=1000
ARG GID=1000

RUN set -eux; \
    apk add --no-cache icu-libs libzip libpq fcgi git unzip; \
    apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libzip-dev postgresql-dev linux-headers; \
    docker-php-ext-install -j"$(nproc)" pdo_pgsql pgsql intl bcmath zip pcntl opcache; \
    pecl install redis; \
    docker-php-ext-enable redis; \
    rm -rf /tmp/pear ~/.pearrc; \
    apk del --no-network .build-deps; \
    php -m | grep -qi -E '^redis$'

# GD for photos (App\Domain\Photos\PhotoImages): the diary's thumbnails and the size the AI
# model reads, made from a stored JPEG, PNG or WebP. Its own layer, so the one above stays cached.
# Without it (an image built before this layer) the original is served and sent instead.
RUN set -eux; \
    apk add --no-cache libjpeg-turbo libpng libwebp; \
    apk add --no-cache --virtual .gd-build-deps $PHPIZE_DEPS libjpeg-turbo-dev libpng-dev libwebp-dev zlib-dev; \
    docker-php-ext-configure gd --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" gd; \
    apk del --no-network .gd-build-deps; \
    php -r 'exit(function_exists("imagecreatefromwebp") && function_exists("imagecreatefrompng") && function_exists("imagejpeg") ? 0 : 1);'

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# The user "mp" with exactly those ids. An id the base image already uses is taken over rather
# than refused: a group with that gid is reused as it is (macOS's gid 20 is Alpine's "dialout"),
# and so is a user with that uid.
RUN set -eux; \
    getent group "${GID}" >/dev/null || addgroup -g "${GID}" mp; \
    getent passwd "${UID}" >/dev/null || adduser -D -u "${UID}" -G "$(getent group "${GID}" | cut -d: -f1)" -h /home/mp -s /bin/sh mp; \
    # fpm runs as the container user; the pool's user/group lines only apply to a root master
    sed -i -E '/^(user|group) = /d' /usr/local/etc/php-fpm.d/www.conf; \
    mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY php.ini /usr/local/etc/php/conf.d/zz-mp.ini
COPY fpm.conf /usr/local/etc/php-fpm.d/zz-mp.conf
COPY --chmod=755 mp-entrypoint.sh /usr/local/bin/mp-entrypoint

ENV COMPOSER_HOME=/tmp/composer \
    COMPOSER_CACHE_DIR=/tmp/composer/cache

# owned by that user so an empty named cache volume mounted here is writable
RUN mkdir -p /tmp/composer/cache && chown -R "${UID}:${GID}" /tmp/composer

WORKDIR /var/www/api
USER ${UID}:${GID}

EXPOSE 9000
# umask 027, then docker-php-entrypoint. `docker compose exec` skips the entrypoint, so ./mp sets
# the same umask for the commands it runs that way.
ENTRYPOINT ["mp-entrypoint"]
CMD ["php-fpm"]
