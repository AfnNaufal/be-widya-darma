FROM composer:2 AS composer_binary
FROM php:8.4-apache
ARG HTTP_PORT=10000

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpng-dev libjpeg62-turbo-dev libwebp-dev libpq-dev unzip \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install gd pdo_mysql pdo_pgsql \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite \
    && sed -i "s/Listen 80/Listen ${HTTP_PORT}/" /etc/apache2/ports.conf \
    && sed -i "s/\*:80/*:${HTTP_PORT}/; s|DocumentRoot /var/www/html|DocumentRoot /var/www/html/public|" /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/public>\n    AllowOverride All\n</Directory>\n' > /etc/apache2/conf-available/laravel.conf \
    && a2enconf laravel

COPY --from=composer_binary /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY . .
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader \
    && chown -R www-data:www-data storage bootstrap/cache

EXPOSE ${HTTP_PORT}
CMD ["sh", "-ec", "runuser -u www-data -- php artisan migrate --force && exec apache2-foreground"]
