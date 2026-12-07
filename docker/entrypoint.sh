#!/bin/sh
set -e

# Railway inyecta PORT y monta el volumen justo antes de este script, así que
# todo lo que dependa del entorno o del disco montado se resuelve aquí y no
# en el Dockerfile.
PORT="${PORT:-8080}"

# El volumen se monta encima de storage/app/public y llega vacío, tapando lo
# que se creó durante el build. Hay que rehacer la estructura y los permisos
# después del montaje o Laravel no puede escribir sesiones, vistas ni subidas.
echo "==> Preparando almacenamiento"
mkdir -p storage/framework/sessions \
         storage/framework/views \
         storage/framework/cache/data \
         storage/logs \
         storage/app/public \
         bootstrap/cache
chmod -R ug+rwx storage bootstrap/cache 2>/dev/null || true

# public/storage viene versionado como enlace relativo; se rehace por si el
# montaje lo dejó apuntando a un directorio que ya no existe.
php artisan storage:link --force >/dev/null 2>&1 || true

# La red privada de Railway tarda unos segundos en ser enrutable después de
# arrancar el contenedor. Sin esperarla, la primera conexión falla, el script
# aborta y el servicio entra en un bucle de reinicios que parece un problema
# de credenciales. Se comprueba con PDO directo para no arrancar el framework
# en cada intento.
# Se imprime el destino real: si aquí sale 127.0.0.1 el problema es que la
# variable no llegó, no la red. Distinguirlo ahorra media hora de sospechas.
echo "==> Esperando a la base de datos en ${DB_HOST:-127.0.0.1}:${DB_PORT:-3306}/${DB_DATABASE:-(sin nombre)} como ${DB_USERNAME:-(sin usuario)}"
db_ready() {
    php -r '
        try {
            new PDO(
                sprintf("mysql:host=%s;port=%s;dbname=%s",
                    getenv("DB_HOST") ?: "127.0.0.1",
                    getenv("DB_PORT") ?: "3306",
                    getenv("DB_DATABASE")),
                getenv("DB_USERNAME"),
                getenv("DB_PASSWORD"),
                [PDO::ATTR_TIMEOUT => 3],
            );
        } catch (Throwable $e) {
            fwrite(STDERR, "    ".$e->getMessage().PHP_EOL);
            exit(1);
        }
    '
}

attempt=1
until db_ready 2>/dev/null; do
    if [ "$attempt" -ge 20 ]; then
        echo "!!! La base de datos no respondió tras 40 segundos. Último error:"
        db_ready || true
        exit 1
    fi
    attempt=$((attempt + 1))
    sleep 2
done
echo "    conectado"

echo "==> Migrando base de datos"
php artisan migrate --force

# Roles y permisos son estructura, no datos de ejemplo: sin ellos nadie puede
# entrar al panel. El seeder usa findOrCreate, así que repetirlo en cada
# despliegue es inocuo y además incorpora los permisos que se añadan después.
echo "==> Sincronizando roles y permisos"
php artisan db:seed --class=RolePermissionSeeder --force

# Las cachés se generan ahora, con las variables ya presentes. Hacerlo en el
# build las congelaría vacías.
echo "==> Preparando cachés"
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Programador de tareas. Sin esto no se emite ninguna factura de renovación,
# no sale ningún recordatorio y los estados no avanzan (una factura no pasa a
# vencida, un servicio no caduca): todo eso lo hace `schedule:run` una vez por
# minuto. Va en un bucle y no como `schedule:work` para que un fallo puntual
# no deje el programador muerto hasta el siguiente despliegue.
# Se apaga con RUN_SCHEDULER=false si las tareas corren en otro servicio.
if [ "${RUN_SCHEDULER:-true}" = "true" ]; then
    echo "==> Arrancando el programador de tareas"
    (
        while true; do
            php artisan schedule:run --no-interaction 2>&1 | sed 's/^/[programador] /' || true
            sleep 60
        done
    ) &
fi

# FrankenPHP toma la dirección de SERVER_NAME; si quedara el valor del build
# escucharía en un puerto que Railway no está observando.
export SERVER_NAME=":${PORT}"

echo "==> Sirviendo en el puerto ${PORT}"
exec frankenphp php-server \
    --root /app/public \
    --listen ":${PORT}" \
    --access-log
