# ASAP — imagem de produção (Railway).
# FrankenPHP (PHP 8.3) serve o Laravel; o worker da fila roda no mesmo
# container porque o banco SQLite e as fotos ficam num único volume (/data),
# e um volume do Railway só pode ser montado em um serviço.
FROM dunglas/frankenphp:1-php8.3-bookworm

RUN install-php-extensions pdo_sqlite gd zip intl opcache pcntl exif \
 && apt-get update && apt-get install -y --no-install-recommends sqlite3 unzip \
 && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Dependências primeiro (camada reaproveitada enquanto o composer.lock não mudar).
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist

COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative \
 && cp docker/php.ini "$PHP_INI_DIR/conf.d/zz-asap.ini" \
 && sed -i 's/\r$//' docker/iniciar.sh && chmod +x docker/iniciar.sh \
 && rm -rf storage/logs/* storage/framework/sessions/* storage/framework/views/* storage/framework/cache/data/*

ENV APP_ENV=production \
    APP_DEBUG=false \
    DB_CONNECTION=sqlite \
    DB_DATABASE=/data/database.sqlite \
    LOG_CHANNEL=stderr

CMD ["/app/docker/iniciar.sh"]
