FROM php:8.4-cli

RUN apt-get update && apt-get install -y \
    git \
    unzip \
    libpq-dev \
    && docker-php-ext-install pdo_pgsql \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Configure PHP upload limits for large CSV imports.
# Keep memory_limit at 128M as required by the challenge.
RUN printf "upload_max_filesize=32M\npost_max_size=40M\nmax_execution_time=0\nmemory_limit=128M\n" \
    > /usr/local/etc/php/conf.d/uploads.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

CMD ["php", "-v"]