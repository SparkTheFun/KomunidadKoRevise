FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev tesseract-ocr poppler-utils \
    && docker-php-ext-install pdo_pgsql \
    && docker-php-ext-enable pdo_pgsql \
    && php -m | grep -E '^(PDO|pdo_pgsql)$' \
    && tesseract --version \
    && pdftoppm -v \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite headers

COPY docker/apache-vhost.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/komunidadko.ini
COPY . /var/www/html/

RUN mkdir -p /var/www/html/storage/private \
    && chown -R www-data:www-data /var/www/html/storage

ENV PORT=10000
EXPOSE 10000

CMD ["sh", "-c", "sed -i \"s/Listen 80/Listen ${PORT}/g\" /etc/apache2/ports.conf && sed -i \"s/__PORT__/${PORT}/g\" /etc/apache2/sites-available/000-default.conf && php /var/www/html/database/scripts/migrate.php && apache2-foreground"]
