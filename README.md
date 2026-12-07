# zupraHost Panel

Área de clientes y panel administrativo para **zupraHost** — servicios digitales:
hosting, dominios, licencias, mantenimiento web, SEO y **facturación recurrente con
comprobantes electrónicos SUNAT** (vía APISPERU).

Construido con **Laravel 12 + Filament 3**, inspirado en WHMCS / Blesta / WISECP pero
con una interfaz más simple y moderna.

> Producto: **zupraHost** · Desarrollado por **MachaData**.

## Arquitectura

El ecosistema se divide en:

- **Web comercial (WordPress)** — `zuprahost.com` (fuera de este repositorio).
- **Panel administrativo (Laravel/Filament)** — `admin.zuprahost.com` → ruta `/admin`.
- **Portal de clientes (Laravel)** — `clientes.zuprahost.com` → ruta `/panel`
  (el acceso es `/client/login`; las direcciones antiguas `/client/*` redirigen).
- **Catálogo para contratar** — `/contratar`.

Todo comparte la misma base de datos y los mismos modelos.

## Stack

- Laravel 12 · PHP 8.4
- Filament 3 para el panel de administración · Blade + Tailwind para el portal del cliente
- Spatie Laravel Permission (roles y permisos)
- MySQL (8 / MariaDB) por defecto · SQLite opcional
- Laravel Notifications, Queues y Scheduler
- Integración SUNAT vía APISPERU

## Roles

| Rol           | Acceso                                                                 |
|---------------|------------------------------------------------------------------------|
| Administrador | Total                                                                   |
| Soporte       | Tickets + lectura de clientes/servicios                                |
| Ventas        | Crea clientes, servicios y órdenes                                     |
| Facturación   | Facturas, pagos y validación de comprobantes                           |
| Cliente       | Portal: servicios, dominios, facturas, pagos, tickets, licencias       |

Los permisos se siembran en `Database\Seeders\RolePermissionSeeder`.

## Módulos

### Panel de administración (`/admin`)

El menú sigue el trabajo de cada día:

| Grupo | Pantallas |
|-------|-----------|
| Escritorio | Ingreso recurrente (MRR/ARR), cobrado del mes, por cobrar, deuda vencida, trabajo por atender, ingresos de 12 meses y próximos vencimientos |
| Clientes | Ficha del cliente con sus servicios, hosting, dominios, facturas, pagos y tickets |
| Servicios | Servicios contratados · Dominios · Hosting · Licencias |
| Facturación | Facturas · Pagos · Estado de cuenta · Avisos enviados |
| Soporte | Tickets |
| Catálogo | Planes y productos · Métodos de pago |
| Administración | Usuarios y roles · Configuración (Marca, Cobranza, Avisos, Empresa y SUNAT) |

### Portal del cliente (`/panel`)

Inicio · Mis servicios · Dominios · Renovaciones · Pagos y facturas · Licencias ·
Soporte · Avisos · Mi cuenta (contacto, datos de facturación y contraseña).

### Lógica de negocio

- **Planes flexibles**: ciclo mensual, trimestral, semestral, anual, bienal,
  personalizado (cada N meses) o pago único, con precio propio por ciclo
  (`App\Support\BillingCycle`, `App\Models\Product`).
- **Condiciones por cliente** sin tocar la tarifa comercial: planes a medida
  (`products.client_id`), precio pactado por servicio, descuento con motivo y
  fecha de fin, condiciones especiales y fecha de renovación propia
  (`App\Models\Service::effectivePrice`).
- **Un solo camino de cobro y renovación**: cada línea de factura guarda el
  periodo que cubre; al quedar pagada la factura, el servicio o dominio se
  extiende hasta esa fecha, y si el pago se rechaza o la factura se anula, vuelve
  atrás (`App\Observers\InvoiceObserver`, `App\Services\ServiceManager`).
- **Facturas**: subtotal, IGV y total salen de las líneas; el estado sale de los
  cobros registrados y no se teclea (`App\Services\PaymentManager`). El IGV
  puede ir incluido en el precio o sumarse encima (Configuración → Cobranza).
- **Pagos**: el cliente sube su comprobante desde la factura; el equipo lo
  aprueba o rechaza. También se registran cobros manuales.
- **Facturación automática** (`app:generate-period-invoices`): una factura por
  cliente con lo que vence dentro del plazo configurado (servicios con
  «renovación automática» y dominios gestionados). También a demanda desde
  Facturas → «Facturar periodo».
- **Avisos** (`app:process-billing-reminders`): días antes y después del
  vencimiento configurables (por defecto 10, 3 y 0 antes; 3 y 7 después), por
  correo, portal y WhatsApp, sin repetir (`reminder_logs`). Añade `--dry-run`
  para ver qué se enviaría.
- **Indicadores**: todos los números del escritorio salen de
  `App\Support\Metrics`.

## Facturación electrónica (APISPERU / SUNAT)

Cuando el cliente tiene **RUC**, una factura puede emitirse como comprobante
electrónico. En el formulario de la factura selecciona el tipo (`boleta`/`factura`),
serie y número, y usa la acción **"Emitir SUNAT"**.

- Servicio: `App\Services\ApisPeruService` (construye el payload UBL 2.1 y lo envía).
- Configuración: panel **Configuración** (admin) o variables `APISPERU_*` en `.env`.
- Con `APISPERU_ENABLED=false` los envíos se **simulan** (útil en desarrollo).

## Puesta en marcha

### Opción rápida (un comando)

```bash
./setup.sh          # instala, configura .env, migra+siembra y compila assets
php artisan serve   # inicia en http://localhost:8000
```

### Manual

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan storage:link
npm install && npm run build
php artisan serve
```

> Requisitos: PHP 8.2+ con extensión `pdo_mysql`, **MySQL 8** (o MariaDB 10.4+),
> Composer y Node 18+.
> Por defecto usa **MySQL**: ajusta `DB_*` en `.env` y `./setup.sh` crea la base de
> datos automáticamente. Para usar **SQLite** sin servidor, pon `DB_CONNECTION=sqlite`.

### Configuración de MySQL

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=zuprahost
DB_USERNAME=root
DB_PASSWORD=tu_password
```

`./setup.sh` ejecuta `CREATE DATABASE IF NOT EXISTS zuprahost` por ti; solo necesitas
el servidor MySQL corriendo y credenciales válidas.

### Local con Laravel Herd + OrbStack

Con Herd (PHP y servidor) y OrbStack (MySQL en Docker):

```bash
# 1. Levanta MySQL en OrbStack (root sin contraseña, base "zuprahost")
docker compose up -d

# 2. En .env deja los valores por defecto de MySQL
#    DB_HOST=127.0.0.1  DB_PORT=3306  DB_DATABASE=zuprahost  DB_USERNAME=root  DB_PASSWORD=

# 3. Instala, migra, siembra y compila
./setup.sh

# 4. Publica el sitio con Herd (lo sirve en https://zuprahost.test)
herd link zuprahost      # dentro de la carpeta del proyecto

# 5. Assets en vivo mientras desarrollas
npm run dev
```

Ajusta `APP_URL=https://zuprahost.test` en `.env`. Adminer queda en
`http://localhost:8080` para inspeccionar la base (servidor `mysql`, usuario `root`,
sin contraseña).

> **Alternativa sin Docker:** Herd Pro incluye MySQL. Actívalo en Herd, usa
> `DB_HOST=127.0.0.1`, `DB_USERNAME=root`, `DB_PASSWORD=` y omite `docker compose`.

### Credenciales de demostración

| Panel  | Usuario               | Contraseña |
|--------|-----------------------|------------|
| Admin  | `admin@zuprahost.com`    | `password` |
| Cliente| `cliente@zuprahost.com`  | `password` |

> Cambia estas contraseñas antes de cualquier despliegue.

### Programador de tareas

La facturación automática, los avisos y el paso de estados a «vencido» dependen
del programador de Laravel.

- **Docker / Railway**: el contenedor ya lo ejecuta cada minuto. Para apagarlo
  (por ejemplo, si lo corre otro servicio) define `RUN_SCHEDULER=false`.
- **Servidor propio**: agrega el cron de Laravel:

```cron
* * * * * cd /ruta/al/proyecto && php artisan schedule:run >> /dev/null 2>&1
```

Las horas de envío y si se factura sola se cambian en Configuración → Cobranza
y Avisos, sin tocar el servidor.

### Actualizar una instalación existente

```bash
git pull
composer install --no-dev --optimize-autoloader
php artisan migrate --force
npm ci && npm run build
php artisan optimize:clear
```

Las migraciones solo agregan columnas y tablas; los datos registrados se
conservan. El único valor que cambia es «renovación automática», que queda
activada en los servicios recurrentes vigentes para que reciban su factura de
renovación (se puede desactivar por servicio o globalmente en Configuración).

## Pruebas

```bash
php artisan test
```

Cubre ambos paneles, planes y ciclos, descuentos, facturación automática,
renovación por pago, avisos, portal del cliente, indicadores del escritorio y
el payload de APISPERU. Las pruebas usan SQLite en memoria; no tocan tu base.

## Roadmap

- **v2**: pasarelas de pago (Culqi, Niubiz, Mercado Pago), API DirectAdmin,
  suspensión automática por falta de pago, buscador de dominios.
- **v3**: marketplace, revendedores, cupones, afiliados, Cloudflare, monitoreo
  uptime, backups automáticos, escáner de malware.
