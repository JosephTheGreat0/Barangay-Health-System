FROM php:8.2-apache

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Install system libraries and tools required by PHP extensions and Composer.
RUN apt-get update && apt-get install -y --no-install-recommends \
    libcurl4-openssl-dev \
    libzip-dev \
    pkg-config \
    unzip \
    && docker-php-ext-install pdo pdo_mysql mysqli curl zip \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

RUN a2enmod rewrite

# Only public/ is exposed by Apache; application code remains outside the web root.
COPY . /var/www/app

RUN cd /var/www/app && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

RUN mkdir -p /var/www/app/storage/financial_receipts \
    && chown -R www-data:www-data /var/www/app/storage \
    && chmod 750 /var/www/app/storage /var/www/app/storage/financial_receipts \
    && rm -rf /var/www/html \
    && ln -s /var/www/app/public /var/www/html \
    && chown -R www-data:www-data /var/www/app

EXPOSE 80
