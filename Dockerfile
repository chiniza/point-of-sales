# Dikasir TMHC — imagen de producción (Dokploy, sin dominio: IP:puerto)
# Multi-stage: assets Vite -> vendor Composer -> php-fpm + nginx + supervisord
# (nginx + php-fpm + queue worker + scheduler en un solo contenedor app).

# ---------- 1) Assets frontend (solo cliente; SSR Inertia desactivado) ----------
FROM node:22-alpine AS assets
WORKDIR /app
ENV PUPPETEER_SKIP_DOWNLOAD=true
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
RUN npm run build:client

# ---------- 2) Dependencias PHP ----------
FROM php:8.3-fpm-alpine AS vendor
RUN apk add --no-cache git unzip libzip-dev icu-dev oniguruma-dev \
        freetype-dev libjpeg-turbo-dev libpng-dev libwebp-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql mbstring bcmath gd zip intl exif pcntl
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
# Sin scripts: package:discover corre en el entrypoint ya con la app completa.
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist \
        --optimize-autoloader --no-scripts

# ---------- 3) Runtime ----------
FROM php:8.3-fpm-alpine AS app
RUN apk add --no-cache nginx supervisor curl libzip icu-libs oniguruma \
        freetype libjpeg-turbo libpng libwebp \
    && apk add --no-cache --virtual .build-deps libzip-dev icu-dev oniguruma-dev \
        freetype-dev libjpeg-turbo-dev libpng-dev libwebp-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql mbstring bcmath gd zip intl exif pcntl opcache \
    && apk del .build-deps \
    && mkdir -p /run/nginx /var/log/supervisor /var/log/nginx \
        /var/lib/nginx/tmp/client_body /var/lib/nginx/tmp/proxy \
        /var/lib/nginx/tmp/fastcgi /var/lib/nginx/tmp/uwsgi \
        /var/lib/nginx/tmp/scgi \
    && chown -R www-data:www-data /run/nginx /var/log/nginx /var/lib/nginx
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-tmhc.ini
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/supervisord.conf /etc/supervisord.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

WORKDIR /var/www/html
COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=assets /app/public/build ./public/build
RUN mkdir -p storage/app/public storage/framework/cache storage/framework/sessions \
        storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R ug+rwX storage bootstrap/cache

EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 \
    CMD curl -fsS http://127.0.0.1/up || exit 1
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["supervisord", "-c", "/etc/supervisord.conf"]
