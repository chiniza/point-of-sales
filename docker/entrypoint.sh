#!/bin/sh
# Arranque Dikasir TMHC: espera MySQL, migra, siembra lo mínimo la primera
# vez, enlaza storage y cachea config/vistas. Idempotente en cada reinicio.
set -e
cd /var/www/html

if [ -z "$APP_KEY" ] || [ "$APP_KEY" = "CAMBIAR_GENERAR_UNA" ]; then
    echo "ERROR: falta APP_KEY. Genera una y ponla en el entorno de Dokploy:" >&2
    echo '  echo "base64:$(openssl rand -base64 32)"' >&2
    echo "No la cambies después: cifra sesiones y secretos guardados." >&2
    exit 1
fi

# nginx corre como www-data (docker/nginx.conf) pero el paquete Alpine crea
# /var/lib/nginx/tmp del usuario nginx: sin esto, subir archivos (importar
# CSV) truena con "open() /var/lib/nginx/tmp/client_body failed (13:
# Permission denied)". Se asegura en cada arranque, sobrevive redeploys.
mkdir -p /run/nginx /var/log/nginx \
    /var/lib/nginx/tmp/client_body /var/lib/nginx/tmp/proxy \
    /var/lib/nginx/tmp/fastcgi /var/lib/nginx/tmp/uwsgi \
    /var/lib/nginx/tmp/scgi
chown -R www-data:www-data /run/nginx /var/log/nginx /var/lib/nginx

# Estructura de storage (el volumen puede venir vacío la primera vez).
mkdir -p storage/app/public/products storage/app/public/store storage/framework/cache storage/framework/sessions \
    storage/framework/views storage/logs bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache

echo "Esperando MySQL en ${DB_HOST:-mysql}:${DB_PORT:-3306}..."
php -r '
$deadline = time() + 120;
while (true) {
    try {
        new PDO(
            "mysql:host=".getenv("DB_HOST").";port=".(getenv("DB_PORT") ?: 3306),
            getenv("DB_USERNAME"), getenv("DB_PASSWORD"),
            [PDO::ATTR_TIMEOUT => 3]
        );
        break;
    } catch (Throwable $e) {
        if (time() > $deadline) { fwrite(STDERR, "MySQL no respondió: ".$e->getMessage()."\n"); exit(1); }
        sleep(2);
    }
}
echo "MySQL listo.\n";'

php artisan package:discover --ansi
php artisan migrate --force --no-interaction

# Seeders mínimos (DatabaseSeeder: permisos, roles, payment settings con
# Midtrans/Xendit APAGADOS, dine-in, regiones) solo en instalación nueva:
# si ya hay settings, no se re-siembra en cada arranque.
ROLES=$(php artisan tinker --execute="echo \Spatie\Permission\Models\Role::count();" 2>/dev/null | tail -n 1 | tr -dc '0-9')
if [ "${ROLES:-0}" = "0" ]; then
    echo "Instalación nueva: corriendo seeders mínimos..."
    php artisan db:seed --force --no-interaction
fi

# Cliente Venta a Público (SAT): idempotente, corre en cada arranque.
php artisan db:seed --class=VentaPublicoSeeder --force --no-interaction || true

php artisan storage:link --force || true
# OJO: no route:cache — hay rutas con closures en routes/web.php y fallaría.
# OJO: no config:cache — config/scramble.php trae objetos no serializables
# (HttpSecurityScheme) y config:cache truena el arranque en producción.
php artisan config:clear
php artisan view:cache
php artisan event:cache || true
chown -R www-data:www-data storage bootstrap/cache

echo "Listo. Primera vez: abre APP_URL y el asistente /setup crea el admin."
exec "$@"
