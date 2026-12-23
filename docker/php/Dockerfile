FROM php:8.2-fpm-alpine

# Install system dependencies for zip extension and healthcheck
RUN apk add --no-cache \
    libzip-dev \
    zip \
    unzip \
    fcgi \
    && docker-php-ext-install -j$(nproc) \
    pdo \
    pdo_mysql \
    zip \
    opcache

COPY docker/php/php.ini /usr/local/etc/php/conf.d/99-uploader.ini
COPY docker/php/www.conf /usr/local/etc/php-fpm.d/zz-uploader.conf

WORKDIR /var/www/html

# Create persistent storage mount points outside public web root
RUN mkdir -p /var/storage/tmp /var/storage/completed \
    && chown -R www-data:www-data /var/storage

COPY backend /var/www/html

RUN chown -R www-data:www-data /var/www/html

USER www-data

EXPOSE 9000

HEALTHCHECK --interval=10s --timeout=3s --retries=5 \
    CMD php -v > /dev/null 2>&1 || exit 1

CMD ["php-fpm", "-F"]
