# syntax=docker/dockerfile:1.7
# One image, several roles. The command picks the role:
#   web       (default)  nginx + php-fpm on 8080, runs migrations + caches on boot
#   reverb    php artisan reverb:start --host=0.0.0.0 --port=6001
#   horizon   php artisan horizon (queues `default` and `messaging`)
#   scheduler php artisan schedule:work
# See docker-compose.prod.yml for the production wiring.

FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json yarn.lock ./
RUN yarn install --frozen-lockfile --non-interactive
COPY vite.config.js ./
COPY resources ./resources
COPY public ./public
RUN yarn build

FROM serversideup/php:8.4-fpm-nginx AS base
USER root
RUN install-php-extensions gd intl bcmath exif
WORKDIR /var/www/html

# Local development: the source tree is bind-mounted over /var/www/html.
FROM base AS dev
ARG USER_ID=33
ARG GROUP_ID=33
# On Linux hosts the bind mount keeps the host owner; match www-data to it so
# artisan can write storage/ and bootstrap/cache.
RUN if [ "$USER_ID" != "33" ] || [ "$GROUP_ID" != "33" ]; then \
      docker-php-serversideup-set-id www-data "$USER_ID:$GROUP_ID" \
      && docker-php-serversideup-set-file-permissions --owner "$USER_ID:$GROUP_ID" --service nginx; \
    fi
USER www-data

FROM base AS production
# TLS is terminated by the proxy in front of the container; tell PHP the
# request is https so URL generation and secure cookies stay correct.
RUN sed -i 's/^fastcgi_param[[:space:]]*HTTPS.*/fastcgi_param  HTTPS              on;/' /etc/nginx/fastcgi_params \
 && (grep -q 'HTTPS[[:space:]]*on;' /etc/nginx/fastcgi_params || echo 'fastcgi_param  HTTPS              on;' >> /etc/nginx/fastcgi_params)
USER www-data
COPY --chown=www-data:www-data composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress --prefer-dist
COPY --chown=www-data:www-data . .
COPY --from=assets --chown=www-data:www-data /app/public/build ./public/build
RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
             storage/logs storage/app/public storage/app/private bootstrap/cache \
 && composer dump-autoload --optimize --no-dev --no-interaction

ENV AUTORUN_ENABLED=true \
    TRUSTED_PROXY=local \
    PHP_OPCACHE_ENABLE=1 \
    NGINX_CLIENT_MAX_BODY_SIZE=50M
EXPOSE 8080 6001
