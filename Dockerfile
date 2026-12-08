FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libcurl4-openssl-dev \
    && docker-php-ext-install curl fileinfo pdo_mysql \
    && rm -rf /var/lib/apt/lists/*

COPY docker/apache-vhost.conf /etc/apache2/sites-available/000-default.conf
COPY . /var/www/html/

RUN mkdir -p /var/www/html/uploads/identifikasi \
    && chown -R www-data:www-data /var/www/html/uploads

ENV PORT=8080

CMD ["sh", "-c", "sed -i \"s/^Listen 80$/Listen ${PORT}/\" /etc/apache2/ports.conf && sed -i \"s#<VirtualHost \\\\*:80>#<VirtualHost *:${PORT}>#\" /etc/apache2/sites-available/000-default.conf && exec apache2-foreground"]
