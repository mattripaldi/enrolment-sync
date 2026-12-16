FROM php:8.4-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
EXPOSE 8080

CMD ["php", "-d", "memory_limit=128M", "-d", "upload_max_filesize=64M", "-d", "post_max_size=64M", "-d", "max_execution_time=0", "-S", "0.0.0.0:8080", "-t", "public", "public/index.php"]
