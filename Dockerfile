FROM node:24-bookworm-slim AS frontend
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY resources ./resources
COPY vite.config.ts tsconfig.json ./
RUN npm run typecheck && npm run build

FROM php:8.3-cli-bookworm AS runtime
RUN set -eux; apt-get update; apt-get install -y --no-install-recommends libonig-dev libxml2-dev libzip-dev libsqlite3-dev unzip git; \
    missing=''; for ext in pdo_mysql pdo_sqlite mbstring dom pcntl posix zip; do \
        php -r "exit(extension_loaded('$ext') ? 0 : 1);" || missing="$missing $ext"; \
    done; if [ -n "$missing" ]; then docker-php-ext-install -j2 $missing; fi; \
    pecl install redis-6.2.0; docker-php-ext-enable redis; \
    rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY . .
COPY --from=frontend /app/public/build ./public/build
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader \
    && chown -R www-data:www-data storage bootstrap/cache
USER www-data
EXPOSE 8000
CMD ["php","artisan","serve","--host=0.0.0.0","--port=8000"]
