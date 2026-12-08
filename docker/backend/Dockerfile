# API Laravel (PHP 8.3) – image de développement.
# Alpine figée : la 3.25 ne fournit plus postgresql16-client.
FROM php:8.3-cli-alpine3.24

RUN apk add --no-cache icu-libs libpq libzip postgresql16-client bash \
 && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev postgresql16-dev libzip-dev linux-headers \
 && docker-php-ext-install -j"$(nproc)" intl pdo_pgsql pgsql pcntl zip opcache \
 && pecl install redis \
 && docker-php-ext-enable redis \
 && apk del .build-deps \
 && rm -rf /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/backend/entrypoint.sh /usr/local/bin/sigls-entrypoint
RUN chmod +x /usr/local/bin/sigls-entrypoint

WORKDIR /app
EXPOSE 8000
ENTRYPOINT ["sigls-entrypoint"]
# --no-reload : sans lui, `artisan serve` retire au serveur PHP les variables
# déjà présentes dans .env (DB_HOST, REDIS_HOST…), qui retombent sur 127.0.0.1.
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000", "--no-reload"]
