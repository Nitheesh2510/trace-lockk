FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
    libcurl4-openssl-dev \
    libzip-dev \
    && docker-php-ext-install pdo_mysql curl zip \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

# Copy application files (keep tests/ and README.md out of web root)
COPY TraceLock_PHP/index.php TraceLock_PHP/logout.php TraceLock_PHP/test-db.php ./
COPY TraceLock_PHP/config.example.php ./config.php
COPY TraceLock_PHP/api ./api
COPY TraceLock_PHP/lib ./lib

RUN chown -R www-data:www-data /var/www/html

ENV TRACELOCK_CONTAINER_FILE=1

EXPOSE 80

# Support dynamic $PORT on Render / Railway / Fly.io
CMD ["sh", "-c", "PORT=${PORT:-80}; sed -i \"s/Listen 80/Listen ${PORT}/\" /etc/apache2/ports.conf; sed -i \"s/:80/:${PORT}/\" /etc/apache2/sites-available/000-default.conf; exec apache2-foreground"]
