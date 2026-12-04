FROM php:8.3-fpm-alpine

# System dependencies for PostgreSQL, Redis, RabbitMQ (sockets/bcmath), Zip, GD, Nginx & Supervisor
RUN apk add --no-cache \
    bash \
    curl \
    git \
    unzip \
    nginx \
    supervisor \
    postgresql-dev \
    libzip-dev \
    libpng-dev \
    freetype-dev \
    libjpeg-turbo-dev \
    linux-headers \
    $PHPIZE_DEPS

# PHP extensions required by Laravel microservices
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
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
    && docker-php-ext-enable redis \
    && apk del $PHPIZE_DEPS

# Install Composer 2
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Copy PHP, PHP-FPM, Nginx, and Supervisor configuration
COPY docker/php/php.ini /usr/local/etc/php/conf.d/99-ticketing.ini
COPY docker/php/zz-fpm.conf /usr/local/etc/php-fpm.d/zz-ticketing.conf
COPY docker/nginx/default.conf /etc/nginx/http.d/default.conf
COPY docker/php/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/php/ensure-vendor.sh /usr/local/bin/ensure-vendor.sh
COPY docker/php/entrypoint-worker.sh /usr/local/bin/entrypoint-worker.sh
COPY docker/php/entrypoint-web.sh /usr/local/bin/entrypoint-web.sh

RUN sed -i 's/\r$//' /usr/local/bin/ensure-vendor.sh /usr/local/bin/entrypoint-worker.sh /usr/local/bin/entrypoint-web.sh \
    && chmod +x /usr/local/bin/ensure-vendor.sh /usr/local/bin/entrypoint-worker.sh /usr/local/bin/entrypoint-web.sh \
    && mkdir -p /var/www/html /run/nginx /var/log/supervisor

WORKDIR /var/www/html

EXPOSE 8000

CMD ["/usr/local/bin/entrypoint-web.sh"]
