FROM php:8.2-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
    libpq-dev \
    libcurl4-openssl-dev \
    && docker-php-ext-install pdo_pgsql curl \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!$\{APACHE_DOCUMENT_ROOT\}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri 's!/var/www/!$\{APACHE_DOCUMENT_ROOT\}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

COPY . /var/www/html
RUN chown -R www-data:www-data /var/www/html

EXPOSE 80
