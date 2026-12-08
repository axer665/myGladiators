FROM php:8.4-fpm-alpine

RUN apk add --no-cache libpq git unzip \
    && apk add --no-cache --virtual .build-deps libpq-dev \
    && docker-php-ext-install pdo_pgsql \
    && apk del .build-deps

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY fpm.conf /usr/local/etc/php-fpm.d/zz-app.conf
COPY entrypoint.sh /usr/local/bin/app-entrypoint

RUN chmod +x /usr/local/bin/app-entrypoint \
    && mkdir -p /var/lib/php/sessions \
    && chown www-data:www-data /var/lib/php/sessions \
    && chmod 0700 /var/lib/php/sessions

WORKDIR /var/www/backend

ENTRYPOINT ["app-entrypoint"]
CMD ["php-fpm"]
