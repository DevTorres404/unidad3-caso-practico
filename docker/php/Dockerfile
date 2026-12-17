# Stage 1: Compile PHP extensions
FROM php:8.3-fpm-alpine AS extensions

RUN apk add --no-cache \
    $PHPIZE_DEPS \
    postgresql-dev \
    libzip-dev \
    libpng-dev \
    freetype-dev \
    libjpeg-turbo-dev \
    linux-headers \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        pdo \
        pdo_pgsql \
        pgsql \
        bcmath \
        pcntl \
        sockets \
        zip \
        gd \
        opcache \
    && pecl install redis \
    && docker-php-ext-enable redis

# Stage 2: Install Composer production dependencies and prepare application
FROM extensions AS vendor

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ARG SERVICE_NAME
RUN test -n "${SERVICE_NAME}" || (echo "Build argument SERVICE_NAME is required" >&2 && exit 1)

WORKDIR /var/www/html

COPY services/${SERVICE_NAME}/composer.json services/${SERVICE_NAME}/composer.lock ./
RUN composer install \
    --no-dev \
    --no-interaction \
    --prefer-dist \
    --no-scripts \
    --no-autoloader

COPY services/${SERVICE_NAME}/ ./
RUN composer dump-autoload --no-dev --optimize \
    && mkdir -p \
        storage/app/public \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && find . -maxdepth 1 -name '.env*' ! -name '.env.example' -delete \
    && rm -f bootstrap/cache/*.php

# Stage 3: Minimal rootless runtime image
FROM php:8.3-fpm-alpine AS runtime

RUN apk add --no-cache \
    bash \
    curl \
    nginx \
    supervisor \
    libpq \
    libzip \
    libpng \
    freetype \
    libjpeg-turbo

COPY --from=extensions /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=extensions /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/

COPY docker/php/php.ini /usr/local/etc/php/conf.d/99-ticketing.ini
COPY docker/php/zz-fpm.conf /usr/local/etc/php-fpm.d/zz-ticketing.conf
COPY docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY docker/nginx/default.conf /etc/nginx/http.d/default.conf
COPY docker/php/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/php/entrypoint-web.sh /usr/local/bin/entrypoint-web.sh
COPY docker/php/entrypoint-worker.sh /usr/local/bin/entrypoint-worker.sh

RUN sed -i 's/\r$//' /usr/local/bin/entrypoint-web.sh /usr/local/bin/entrypoint-worker.sh \
    && chmod +x /usr/local/bin/entrypoint-web.sh /usr/local/bin/entrypoint-worker.sh \
    && mkdir -p \
        /tmp/nginx/client_body \
        /tmp/nginx/proxy \
        /tmp/nginx/fastcgi \
        /tmp/nginx/uwsgi \
        /tmp/nginx/scgi \
        /var/log/supervisor \
        /run/nginx \
    && chown -R www-data:www-data /tmp/nginx /var/log/supervisor /run/nginx

COPY --from=vendor --chown=www-data:www-data /var/www/html /var/www/html

WORKDIR /var/www/html

USER www-data

EXPOSE 8000

HEALTHCHECK --interval=10s --timeout=5s --start-period=20s --retries=5 \
    CMD curl -fsS http://127.0.0.1:8000/api/health || exit 1

CMD ["/usr/local/bin/entrypoint-web.sh"]
