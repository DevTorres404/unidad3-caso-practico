# Butaca · Sistema multitenant de reserva y venta de entradas

Backend de microservicios Laravel 12 con arquitectura **multitenant aislada por inquilino (*tenant*)**, PostgreSQL 16 por servicio con **Row-Level Security (RLS)**, Redis 7 y RabbitMQ 3.13. Frontend React 19 / Next.js 16 / TypeScript con espacios separados por rol (`USER`, `ADMIN` y `SUPER_ADMIN`).

## Estado

Plataforma **multitenant completa y verificada en Docker** (4 microservicios Laravel 12 + `api-gateway` + frontend React 19 / Next.js 16 standalone + 4 PostgreSQL 16 aislados con RLS estricto + Redis 7 + RabbitMQ 3.13 + 2 workers + 4 schedulers).

Los checklists verificables están 100% cerrados en [tasks-backend.md](openspec/changes/mvp-ticketing-platform/tasks-backend.md) y [tasks-multitenant.md](openspec/changes/multitenant-support/tasks-multitenant.md). Todas las suites PHPUnit en los 5 servicios (ejecutadas bajo roles `*_app` `NOSUPERUSER NOBYPASSRLS` contra `*_test`), la concurrencia multitenant real, Vitest y Playwright E2E contra `http://localhost:4200` fueron ejecutados y aprobados.

## Arquitectura Multitenant (Shared DB + PostgreSQL RLS)

El aislamiento lógico entre organizaciones (*tenants*) se aplica con **defensa en profundidad en tres capas**:

1. **Frontera HTTP en `api-gateway` (`ResolveTenantMiddleware` + `SimulatedBearerAuthMiddleware`):**
   - Elimina cualquier encabezado `X-Tenant-Id` entrante del cliente.
   - Resuelve el inquilino por `X-Tenant-Slug` o por subdominio del encabezado `Host` (ej. `luna-live.localhost`, `arena-pro.localhost`) rechazando conflictos (`400 tenant-header-conflict`), ausencia (`400 tenant-required`), inexistencia (`404 tenant-not-found`) o estado suspendido (`403 tenant-suspended`).
   - Particiona usuarios y tokens Bearer en Redis (`gateway:tenant:{tenant_id}:user:{email}`, `gateway:tenant:{tenant_id}:token:{sha256}`) y valida `token.tenant_id === resolved_tenant.id` (`403 tenant-mismatch`).
   - Inyecta `X-Tenant-Id` (UUID canónico) y `X-Tenant-Slug` confiables hacia los microservicios downstream.
2. **Capa de aplicación (`TenantContext` + Global Scope):**
   - `RequireTenantContextMiddleware` exige `X-Tenant-Id` válido en todo `/api/v1/*` downstream y ejecuta `SET LOCAL app.current_tenant_id = '<uuid>'` en cada transacción y consulta PostgreSQL.
   - Los consumidores RabbitMQ (`ValidateEventEnvelopeMiddleware` + `TenantConsumerContextMiddleware`) validan el sobre v2 con `tenant_id` (enrutando sobres inválidos a DLQ), establecen `TenantContext` dentro de la transacción y lo limpian en `finally`.
   - Los códigos QR firman 6 segmentos con HMAC-SHA256 vinculados al `tenant_id`: `{tenant_id}|{ticket_code}|{event_id}|{seat_id}|{issued_at}|{hmac_sha256}`.
3. **Motor PostgreSQL (Shared DB + RLS estricto y separación de roles):**
   - Todas las tablas de negocio y soporte incluyen `tenant_id UUID NOT NULL` con claves únicas y llaves foráneas compuestas por `tenant_id`, y tienen habilitado `ENABLE ROW LEVEL SECURITY` y `FORCE ROW LEVEL SECURITY`.
   - **Rol de ejecución (`pgsql` → `events_app`, `availability_app`, `bookings_app`, `payments_app`):** configurado como `NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS`. Sin `app.current_tenant_id`, toda lectura retorna `0` filas y toda escritura falla con `SQLSTATE 42501`.
   - **Rol administrativo DDL (`pgsql_admin` → `events_user`, `availability_user`, `bookings_user`, `payments_user`):** reservado exclusivamente para ejecutar migraciones (`php artisan migrate --database=pgsql_admin --force`).
   - **Agregación de plataforma sin PII:** `GET /api/v1/internal/platform/metrics` consulta funciones PostgreSQL `SECURITY DEFINER` de solo lectura (`platform_*_metrics`) que devuelven únicamente conteos y sumas agrupadas por `tenant_id` sin exponer PII ni otorgar `BYPASSRLS`.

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
    docker compose run --rm --no-deps $backendService php artisan migrate --database=pgsql_admin --force
}
# Sembrado reproducible multitenant (luna-live, arena-pro y superadmin@platform.local)
.\scripts\seed-demo.ps1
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

## Tenants demo, roles y experiencias de usuario

El script `.\scripts\seed-demo.ps1` siembra dos organizaciones activas y la cuenta global de plataforma (contraseña para todas las cuentas demo: `password`):

| Tenant / Ámbito | Slug | Rol | Correo | Experiencia y restricciones |
|---|---|---|---|---|
| **Luna Live Entertainment** | `luna-live` | `USER` | `user1@luna-live.test`, `user2@luna-live.test` | Catálogo `/t/luna-live`, selección de asientos, reservas, pagos y entradas QR. Sin acceso a `/admin/*` ni `/platform/*`. |
| **Luna Live Entertainment** | `luna-live` | `ADMIN` | `admin@luna-live.test` | Panel `/t/luna-live/admin`: gestión de eventos/localidades, `/t/luna-live/admin/ventas` y pestaña «Boletos vendidos». **No puede comprar ni pagar** (`403 role-forbidden-purchase` en backend y redirección automática fuera de rutas de compra). |
| **Arena Pro Deportes & Shows** | `arena-pro` | `USER` | `user1@arena-pro.test`, `user2@arena-pro.test` | Catálogo `/t/arena-pro` y flujo completo de compra aislado de `luna-live`. |
| **Arena Pro Deportes & Shows** | `arena-pro` | `ADMIN` | `admin@arena-pro.test` | Panel `/t/arena-pro/admin` (eventos, ventas y boletos emitidos exclusivamente de `arena-pro`). |
| **Consola Global** | *(plataforma)* | `SUPER_ADMIN` | `superadmin@platform.local` | Consola `/platform/ingresar` → `/platform` y `/platform/tenants/{tenantId}`: KPIs globales, métricas por tenant sin PII y creación/suspensión/activación de tenants. Sin compra ni edición de eventos de tenant. |

### Ejemplos `curl` con `X-Tenant-Slug` y subdominio

```powershell
# 1. Listar organizaciones activas (sin X-Tenant-Slug)
curl.exe -s http://localhost:8000/api/v1/tenants

# 2. Consultar catálogo de luna-live mediante encabezado X-Tenant-Slug
curl.exe -s -H "X-Tenant-Slug: luna-live" http://localhost:8000/api/v1/events

# 3. Consultar catálogo de arena-pro mediante subdominio en Host
curl.exe -s -H "Host: arena-pro.localhost:8000" http://localhost:8000/api/v1/events

# 4. Iniciar sesión como USER en luna-live y crear una reserva
curl.exe -s -X POST http://localhost:8000/api/v1/auth/login `
  -H "Content-Type: application/json" -H "X-Tenant-Slug: luna-live" `
  -d '{"email":"user1@luna-live.test","password":"password"}'

# 5. Consultar ventas como ADMIN en luna-live
curl.exe -s -H "X-Tenant-Slug: luna-live" -H "Authorization: Bearer <ADMIN_TOKEN>" `
  "http://localhost:8000/api/v1/admin/bookings?page=1&per_page=20"

# 6. Iniciar sesión como SUPER_ADMIN y consultar métricas globales de plataforma
curl.exe -s -X POST http://localhost:8000/api/v1/platform/auth/login `
  -H "Content-Type: application/json" `
  -d '{"email":"superadmin@platform.local","password":"password"}'
curl.exe -s -H "Authorization: Bearer <SUPER_ADMIN_TOKEN>" `
  http://localhost:8000/api/v1/platform/metrics/overview
```

1. `POST /api/v1/auth/login` (con `X-Tenant-Slug` o subdominio) emite un token Bearer vinculado al `tenant_id`.
2. `POST /api/v1/bookings` (exclusivo para `USER`) bloquea asientos en `availability-service` bajo `TenantContext` + RLS con TTL de 600 s.
3. `POST /api/v1/payments` (exclusivo para `USER`) valida la reserva y publica `payment.approved` o `payment.rejected` en RabbitMQ con sobre v2 (`tenant_id`).
4. `bookings-worker` confirma la reserva y emite boletos con código QR de 6 segmentos firmados con `tenant_id`.

Reenviar la misma `Idempotency-Key` y payload dentro del mismo tenant devuelve `200`; cambiar el payload devuelve `409`. Usar la misma `Idempotency-Key` en dos tenants distintos no colisiona (`201` en ambos). Ante `503`, conservar clave y payload al reintentar y respetar `Retry-After`.

El importe siempre se contrasta contra la reserva, la identidad proviene del gateway y el índice parcial de PostgreSQL impide dos pagos aprobados por reserva. Estas garantías deben comprobarse con las pruebas concurrentes pendientes antes de considerar validado el comportamiento bajo carga.

## Documentación OpenAPI

`node scripts/generate-api-contracts.mjs` genera contratos JSON y atributos PHP desde una fuente común. Los snapshots están en `docs/openapi/` y se copian a `storage/api-docs/` para Swagger. Cada servicio tiene `l5-swagger` configurado en `/api/docs`; el gateway agrega únicamente los contratos públicos y sus endpoints de autenticación. Los contratos internos aparecen solo en el servicio propietario.

La generación alternativa con `php artisan l5-swagger:generate` requiere acceso de lectura convencional a los archivos PHP. En el entorno restringido de esta sesión, PHP devuelve `is_readable=false` incluso sobre archivos que puede cargar, por lo que esa ruta de generación no pudo validarse. Los snapshots no dependen de esa operación.

## Pruebas

Las configuraciones PHPUnit de los cuatro servicios de negocio apuntan a bases separadas `events_test`, `availability_test`, `bookings_test` y `payments_test`. `TestCase::setUpTraits()` ejecuta `migrate:fresh --database=pgsql_admin` (rol dueño DDL) una sola vez por corrida y ejecuta cada prueba dentro de transacciones bajo el rol restringido `*_app` (`NOSUPERUSER NOBYPASSRLS`) para validar PostgreSQL RLS real.

```powershell
# 1. PHPUnit en los 5 servicios backend (contra PostgreSQL *_test y roles *_app)
foreach ($backendService in @('api-gateway', 'events-service', 'availability-service', 'bookings-service', 'payments-service')) {
    docker exec "ticketing-$backendService" php artisan test --without-tty
}

# 2. Frontend: lint, typecheck, Vitest y Playwright E2E contra http://localhost:4200
Push-Location frontend
npm run lint
npm run typecheck
npm run test
npm run test:e2e
Pop-Location

# 3. Validar docker-compose
docker compose config --quiet
```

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

- **PHPUnit multitenant + RLS en los 5 contenedores (PostgreSQL `*_test` con roles `*_app` `NOSUPERUSER NOBYPASSRLS`):** **89 pruebas / 822 assertions aprobadas, 0 fallos, 0 omitidas** (`api-gateway` 24/317, `events-service` 16/133, `availability-service` 15/101, `bookings-service` 19/173, `payments-service` 15/98).
- **Concurrencia multitenant real (PostgreSQL + Redis + Gateway):** misma `Idempotency-Key` simultánea en `luna-live` y `arena-pro` (`201` en ambos sin colisión), 10 reservas simultáneas por un mismo asiento (`1` `201 Created`, `9` `409 Conflict`, `1` único registro SQL activo), 8 reservas cruzadas `[S1, S2]` vs `[S2, S1]` (`1` `201`, `7` `409`, `0` deadlocks `40P01`) y `lock_timeout = 3s` (`503 Service Unavailable` + `Retry-After: 2`, `0` reservas huérfanas).
- **Frontend (Vitest + Playwright E2E contra `http://localhost:4200`):** Vitest **18 archivos / 87 pruebas aprobadas** (`0` fallos); ESLint y `next typegen && tsc --noEmit` sin errores; Playwright E2E **3/3 flujos aprobados** (`USER` compra en `luna-live` y cambio a `arena-pro` sin fuga de sesión; `ADMIN` redirigido fuera de compra con vistas `/t/luna-live/admin/ventas` y «Boletos vendidos»; `SUPER_ADMIN` en `/platform` con KPIs globales, drill-down por tenant y ciclo crear/suspender/activar).
