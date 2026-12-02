#!/usr/bin/env bash
# Início do container do ASAP no Railway.
#  - /data é o volume persistente: banco SQLite (/data/database.sqlite) e
#    storage do Laravel (/data/storage: fotos privadas, sessões, logs).
#  - Roda as migrações (php artisan migrate --force) com o volume montado,
#    ANTES de subir o worker e o servidor, que dependem das colunas novas.
#    Se a migração falhar, a inicialização é interrompida e o servidor não
#    sobe. Faça backup do banco antes de publicar.
#    ASAP_MIGRAR_AO_INICIAR=0 desliga (só para emergências).
#  - Sobe o worker da fila (laço que o reinicia) e o FrankenPHP.
set -euo pipefail
cd /app

DADOS=/data
mkdir -p "$DADOS"/storage/app/private "$DADOS"/storage/app/public \
         "$DADOS"/storage/framework/cache/data "$DADOS"/storage/framework/sessions \
         "$DADOS"/storage/framework/views "$DADOS"/storage/framework/testing "$DADOS"/storage/logs
if [ ! -L /app/storage ]; then
    rm -rf /app/storage
    ln -s "$DADOS"/storage /app/storage
fi

if [ -f "$DADOS/database.sqlite" ]; then
    if [ "${ASAP_MIGRAR_AO_INICIAR:-1}" != "0" ]; then
        echo "ASAP: aplicando migrações em $DADOS/database.sqlite..."
        if ! php artisan migrate --force --no-interaction; then
            echo "ERRO: a migração falhou — inicialização interrompida; servidor e worker não foram iniciados." >&2
            exit 1
        fi
        echo "ASAP: migrações aplicadas."
    fi
else
    echo "AVISO: $DADOS/database.sqlite não existe — importe o banco antes de usar o ASAP." >&2
fi

php artisan config:cache
php artisan route:cache
php artisan view:cache

# Worker da fila (edição de fotos, geração de descrição). Reinicia a cada hora
# ou se cair; retry_after do banco (DB_QUEUE_RETRY_AFTER=210) > --timeout.
(
    while true; do
        if [ -f "$DADOS/database.sqlite" ]; then
            php artisan queue:work database --sleep=3 --tries=3 --timeout=180 --max-time=3600 || true
        fi
        sleep 5
    done
) &

exec frankenphp php-server --root /app/public --listen ":${PORT:-8080}"
