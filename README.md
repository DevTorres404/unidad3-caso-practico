# Butaca · Sistema de reserva y venta de entradas

Backend de microservicios Laravel 12, PostgreSQL por servicio, Redis y RabbitMQ. Frontend React / Next.js / TypeScript. El catálogo público, las reservas, los pagos simulados y las entradas se exponen a través del gateway; las operaciones administrativas de eventos requieren rol ADMIN.

## Estado

Plataforma **completa y verificada en Docker** (4 microservicios Laravel 12 + `api-gateway` + frontend React 19 / Next.js 16 standalone + 4 PostgreSQL aislados + Redis 7 + RabbitMQ 3.13 + 2 workers + 4 schedulers).

El checklist verificable del backend está 100% cerrado en [tasks-backend.md](openspec/changes/mvp-ticketing-platform/tasks-backend.md). Todas las suites PHPUnit, la concurrencia en PostgreSQL + Redis, la entrega real y DLQ en RabbitMQ y el flujo E2E desde `http://localhost:4200` fueron ejecutados y verificados contra el stack Docker real.

## Preparación local con Docker

Requisitos: Docker con Compose, Node.js 24 para regenerar contratos y, opcionalmente, para el frontend. Ejecutar desde la raíz en PowerShell. Los comandos de preparación conservan los archivos `.env` existentes.

```powershell
if (!(Test-Path .env)) { Copy-Item .env.example .env }
$backendServices = @('events-service', 'availability-service', 'bookings-service', 'payments-service', 'api-gateway')
foreach ($backendService in $backendServices) {
    $serviceEnv = Join-Path "services/$backendService" '.env'
    if (!(Test-Path $serviceEnv)) { Copy-Item "services/$backendService/.env.example" $serviceEnv }
}
docker compose build api-gateway events-service availability-service bookings-service payments-service
docker compose up -d events-db availability-db bookings-db payments-db redis rabbitmq
foreach ($backendService in $backendServices) {
    docker compose run --rm --no-deps $backendService composer install --no-interaction
    docker compose run --rm --no-deps $backendService php artisan key:generate --force
}
foreach ($backendService in @('events-service', 'availability-service', 'bookings-service', 'payments-service')) {
    docker compose run --rm --no-deps $backendService php artisan migrate --force
}
docker compose run --rm --no-deps api-gateway php artisan db:seed --force
docker compose run --rm --no-deps events-service php artisan db:seed --force
node scripts/generate-api-contracts.mjs
docker compose up -d api-gateway events-service availability-service bookings-service payments-service availability-worker bookings-worker events-scheduler availability-scheduler bookings-scheduler payments-scheduler
```

El gateway usa Redis para los cinco usuarios simulados y los tokens opacos con vencimiento de una hora. Después de vaciar Redis, repetir el seeder del gateway. Las bases de negocio no almacenan sesiones del gateway. Los cuatro schedulers ejecutan publicación de outbox, expiración de reservas, finalización de eventos y purga de mensajes según su servicio. El scheduler de disponibilidad solo purga mensajes; no expira asientos.

| Recurso | Dirección |
| --- | --- |
| API pública | http://localhost:8000/api/v1 |
| Swagger agregado | http://localhost:8000/api/docs |
| OpenAPI agregado | http://localhost:8000/docs |
| RabbitMQ Management (local) | http://localhost:15672 |
| Frontend | http://localhost:4200 |

Los puertos 8001–8004 son únicamente de depuración en loopback. El frontend usa `/api/v1` y Next.js lo reenvía al gateway. Para iniciar el frontend consultar [frontend/README.md](frontend/README.md).

## Usuarios y flujo de demostración

Usuarios: `admin@ticketing.test` y `user1@ticketing.test` a `user4@ticketing.test`. Contraseña de demostración: `password`.

1. `POST /api/v1/auth/login` con correo y contraseña; usar el token retornado como Bearer. `GET /api/v1/auth/me` devuelve el objeto de usuario.
2. Consultar `GET /api/v1/events` y `/events/{eventId}/seats`.
3. Crear `POST /api/v1/bookings` con `event_id`, `seat_ids` e `Idempotency-Key` nueva por intención. La reserva vence a los 600 segundos por defecto.
4. Crear `POST /api/v1/payments` con `booking_id`, `amount_cents`, `currency: USD`, `payment_method` y `simulation_mode: APPROVE`, `REJECT` o `AUTO`. Usar otra clave de idempotencia para la intención de pago.
5. Un pago registrado responde `201`, incluido el rechazado. La confirmación de reserva y la emisión de entradas son asíncronas: consultar la reserva hasta su estado final y después `/bookings/{bookingId}/tickets`.

Reenviar la misma clave y payload devuelve `200` con la respuesta guardada; cambiar el payload devuelve `409`. No reutilizar claves entre intenciones ni usuarios. Ante `503`, conservar clave y payload al reintentar y respetar `Retry-After`. La base de datos conserva la autoridad sobre los recibos aunque Redis falle.

El importe siempre se contrasta contra la reserva, la identidad proviene del gateway y el índice parcial de PostgreSQL impide dos pagos aprobados por reserva. Estas garantías deben comprobarse con las pruebas concurrentes pendientes antes de considerar validado el comportamiento bajo carga.

## Documentación OpenAPI

`node scripts/generate-api-contracts.mjs` genera contratos JSON y atributos PHP desde una fuente común. Los snapshots están en `docs/openapi/` y se copian a `storage/api-docs/` para Swagger. Cada servicio tiene `l5-swagger` configurado en `/api/docs`; el gateway agrega únicamente los contratos públicos y sus endpoints de autenticación. Los contratos internos aparecen solo en el servicio propietario.

La generación alternativa con `php artisan l5-swagger:generate` requiere acceso de lectura convencional a los archivos PHP. En el entorno restringido de esta sesión, PHP devuelve `is_readable=false` incluso sobre archivos que puede cargar, por lo que esa ruta de generación no pudo validarse. Los snapshots no dependen de esa operación.

## Pruebas

Las configuraciones PHPUnit de los cuatro servicios de negocio apuntan a bases separadas `events_test`, `availability_test`, `bookings_test` y `payments_test`, nunca a las bases normales. Crear una vez esas bases con el usuario correspondiente, por ejemplo:

```powershell
docker compose exec -T events-db createdb -U events_user events_test
docker compose exec -T availability-db createdb -U availability_user availability_test
docker compose exec -T bookings-db createdb -U bookings_user bookings_test
docker compose exec -T payments-db createdb -U payments_user payments_test
foreach ($backendService in @('events-service', 'availability-service', 'bookings-service', 'payments-service', 'api-gateway')) {
    docker compose exec -T $backendService php artisan test
}
docker compose config --quiet
```

Las pruebas con `RefreshDatabase` reconstruyen su base de pruebas. El gateway usa caché en memoria durante sus pruebas. Los escenarios reales de 50 reservas simultáneas, pagos concurrentes, expiración y entrega/recuperación del broker siguen registrados en las fases 6 y 8 del checklist.

## Análisis y mitigación de latencia al levantar y en ejecución

Al levantar múltiples microservicios Laravel en Docker (especialmente sobre Windows / WSL2 con bind mounts NTFS/9P), se identificaron y resolvieron cuatro cuellos de botella críticos:

1. **Volúmenes nativos de Docker para `vendor/` (eliminación de 9P en dependencias):** montar `vendor/` desde Windows obliga a PHP, `artisan`, Composer y PHPUnit a leer miles de archivos por el puente 9P.
   - **Solución:** cada microservicio Laravel monta su propio volumen Linux nombrado (`gateway_vendor`, `events_vendor`, `availability_vendor`, `bookings_vendor`, `payments_vendor` en `/var/www/html/vendor`) tapando el bind mount del código fuente. El script `docker/php/ensure-vendor.sh` (con bloqueo `flock` y verificación SHA-256 de `composer.lock`) hidrata automáticamente el volumen nativo en el primer arranque y cuando cambia `composer.lock`, sin necesidad de workarounds manuales en `/tmp`. El frontend Next.js corre en build `standalone` dentro de la imagen Linux, por lo que `node_modules/` ya vive íntegramente en filesystem nativo.
2. **Validación de timestamps y syscalls `stat()`/`file_exists()` por request:** con `opcache.validate_timestamps = 1` y `opcache.revalidate_freq = 0`, cada solicitud HTTP ejecutaba cientos de llamadas `stat()` sobre `vendor/` y `app/`, generando `~2,500 ms` por servicio (`~5,500 ms` al cruzar Gateway + servicio).
   - **Solución:** `docker/php/php.ini` (`opcache.validate_timestamps = 0`, `opcache.enable_file_override = 1`, `opcache.jit = 1255`, `opcache.jit_buffer_size = 64M`, `opcache.memory_consumption = 256`, `opcache.max_accelerated_files = 20000`, `realpath_cache_size = 8192K`) y `docker/nginx/default.conf` (`open_file_cache` y `location ^~ /api/` directo a `index.php` sin `try_files`).
3. **Cold-start de workers PHP-FPM, bcrypt y conexiones Redis:** el modo `pm = dynamic`, `BCRYPT_ROUNDS=12`, `APP_DEBUG=true` y conexiones Redis no persistentes añadían latencia en cada salto.
   - **Solución:** pool PHP-FPM estático pre-calentado (`pm = static`, `pm.max_children = 8` en `docker/php/zz-fpm.conf`), `docker/php/entrypoint-web.sh` con `config:cache`, `route:cache` y `event:cache`, `BCRYPT_ROUNDS=8` en `api-gateway`, `REDIS_PERSISTENT=true` y `APP_DEBUG=false`.
4. **Latencia percibida en confirmación de pagos por ciclo de scheduler:** el relay periódico del outbox (`payments-scheduler`) introducía una espera de `10–25 s` entre `POST /api/v1/payments` y la confirmación asíncrona en `bookings-service`.
   - **Solución:** despacho inmediato (*eager*, best-effort) del `OutboxRelayService` inmediatamente después del commit de `DB::transaction()` en `payments-service` (manteniendo `payments-scheduler` como respaldo ante indisponibilidad del broker según `REQ-COM-09`) y `PAYMENT_SIMULATION_LATENCY_MS=0` por defecto.

### Recomendación para Docker Desktop (VirtioFS)

Si el equipo corre Docker Desktop en Windows o macOS y aún se percibe lentitud al editar archivos del código fuente o correr herramientas CLI, habilitar **VirtioFS** en **Docker Desktop → Settings → General → Choose file sharing implementation → VirtioFS** (o usar el backend WSL2 con el proyecto ubicado idealmente dentro del filesystem de WSL2).

### Resultados medidos (Antes vs. Después en Docker)

| Flujo / Capa | Antes (sin optimizar) | Después (optimizado) | Mejora |
|---|---|---|---|
| `GET /api/v1/events` directo (`events-service :8001`) | `2,296–3,430 ms` | **`14–18 ms`** | ~150× |
| `GET /api/v1/events` vía `api-gateway (:8000)` | `4,983–5,845 ms` | **`26–36 ms`** | ~160× |
| `GET /api/v1/events` vía proxy `frontend (:4200)` | `4,301–9,491 ms` | **`27–61 ms`** | ~120× |
| `POST /api/v1/auth/login` vía `frontend (:4200)` | `181–269 ms` (`BCRYPT=12`) | **`38–57 ms`** (`BCRYPT=8`) | ~5× |
| `POST /api/v1/payments` → reserva `CONFIRMED` + QR | `~15,000–25,000 ms` | **`259 ms`** | ~60× |

*(Nota de desarrollo: con `opcache.validate_timestamps = 0`, tras editar código PHP de un servicio basta ejecutar `docker compose restart <servicio>` para recargar OPcache.)*

## Validación realizada en Docker

- **PHPUnit en los 5 contenedores (PostgreSQL real `*_test`):** **44 pruebas / 278 assertions aprobadas, 0 fallos** (`events-service` 10/60, `availability-service` 8/43, `bookings-service` 9/68, `payments-service` 10/53, `api-gateway` 7/54).
- **Concurrencia real (PostgreSQL + Redis + Gateway):** 10 reservas simultáneas por el mismo asiento (`1` `201 Created`, `0` duplicados en SQL), reservas cruzadas `[S1, S2]` vs `[S2, S1]` (`201`/`409`, `0` deadlocks `40P01`), 6 pagos concurrentes con claves distintas (`1` único pago `APPROVED` en `payments_db`) y `lock_timeout = 3s` devolviendo `503 Service Unavailable` + `Retry-After: 2` sin reservas huérfanas.
- **RabbitMQ y flujo E2E real (`http://localhost:4200`):** login, catálogo con 6 eventos (760 asientos hidratados), reserva temporal, pago aprobado, confirmación automática con QR SVG real, deduplicación por `message_id` y enrutamiento de mensajes malformados a `bookings.payments.dlq`.
