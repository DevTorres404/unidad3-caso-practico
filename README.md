# Butaca · Marketplace Multitenant de Reserva y Venta de Entradas

Backend de microservicios Laravel 12 con arquitectura **marketplace unificado multitenant**, aislamiento lógico por inquilino (*tenant*), PostgreSQL 16 por servicio con **Row-Level Security (RLS)**, funciones `SECURITY DEFINER` de solo lectura sin PII, Redis 7 y RabbitMQ 3.13. Frontend React 19 / Next.js 16 / TypeScript con catálogo unificado en `/` y espacios aislados por rol (`USER`, `ADMIN` y `SUPER_ADMIN`) a partir de un único acceso en `/ingresar`.

## Estado

Plataforma **marketplace multitenant completa y verificada en Docker** (4 microservicios Laravel 12 + `api-gateway` + frontend React 19 / Next.js 16 standalone + 4 PostgreSQL 16 aislados con RLS estricto + Redis 7 + RabbitMQ 3.13 + 2 workers + 4 schedulers).

Los checklists verificables están 100% cerrados en [tasks-backend.md](openspec/changes/mvp-ticketing-platform/tasks-backend.md), [tasks-multitenant.md](openspec/changes/multitenant-support/tasks-multitenant.md) y [tasks-marketplace.md](openspec/changes/unified-marketplace-auth/tasks-marketplace.md). Todas las suites PHPUnit en los 5 servicios (ejecutadas bajo roles `*_app` `NOSUPERUSER NOBYPASSRLS` contra `*_test`), la generación OpenAPI/Swagger, Vitest y Playwright E2E contra `http://localhost:4200` fueron ejecutados y aprobados.

## Arquitectura Multitenant y Marketplace Unificado (Shared DB + PostgreSQL RLS)

El aislamiento lógico entre organizaciones (*tenants*) y la experiencia unificada de marketplace se aplican con **defensa en profundidad en tres capas**:

1. **Frontera HTTP en `api-gateway` (`ResolveTenantMiddleware` + `SimulatedBearerAuthMiddleware` + `MarketplaceController`):**
   - Elimina cualquier encabezado `X-Tenant-Id` entrante del cliente.
   - Resuelve el contexto de inquilino en tres modos:
     - **Marketplace unificado:** `GET /api/v1/events` (catálogo consolidado de todos los tenants `ACTIVE`, excluyendo `SUSPENDED`, con filtro opcional `tenant_slug`, `category`, `q`/`search`) y `GET /api/v1/users/{userId}/bookings` (historial consolidado cross-tenant del comprador `USER` enriquecido con `tenant`).
     - **Auto-resolución contextual:** si el cliente omite `X-Tenant-Slug`, `ResolveTenantMiddleware` resuelve el `tenant_id` propietario desde `event_id`, `booking_id`, `payment_id` o `ticket_code` (vía `/api/v1/internal/marketplace/*`), o bien desde el token del `ADMIN` autenticado en `/api/v1/admin/*` y mutaciones `/api/v1/events*`, rechazando tenants suspendidos con `403 tenant-suspended`.
     - **Modo explícito single-tenant:** si el cliente envía `X-Tenant-Slug` o subdominio en `Host` (ej. `luna-live.localhost`, `arena-pro.localhost`), valida conflictos (`400 tenant-header-conflict`), inexistencia (`404 tenant-not-found`) o suspensión (`403 tenant-suspended`).
   - Almacena usuarios y tokens Bearer unificados en Redis (`gateway:user:{email}`, `gateway:token:{sha256}`): `USER` global (`tenant_id = null`), `ADMIN` vinculado a su tenant (`tenant_id` validado `ACTIVE` al autenticar y comparado con `403 tenant-mismatch` ante slugs ajenos) y `SUPER_ADMIN` de plataforma (`tenant_id = null`).
   - Inyecta `X-Tenant-Id` (UUID canónico) y `X-Tenant-Slug` confiables hacia los microservicios downstream y bloquea todo acceso externo a `/internal/*` (`403`).
2. **Capa de aplicación (`TenantContext` + Global Scope):**
   - `RequireTenantContextMiddleware` exige `X-Tenant-Id` válido en todo `/api/v1/*` operativo downstream y ejecuta `SET LOCAL app.current_tenant_id = '<uuid>'` en cada transacción y consulta PostgreSQL.
   - Los endpoints internos de lectura (`/api/v1/internal/marketplace/*` y `/api/v1/internal/platform/metrics`) están protegidos exclusivamente por `internal.token` (`X-Internal-Service-Token`) y exentos de `tenant.context`.
   - Los consumidores RabbitMQ (`ValidateEventEnvelopeMiddleware` + `TenantConsumerContextMiddleware`) validan el sobre v2 con `tenant_id` (enrutando sobres inválidos a DLQ), establecen `TenantContext` dentro de la transacción y lo limpian en `finally`.
   - Los códigos QR firman 6 segmentos con HMAC-SHA256 vinculados al `tenant_id`: `{tenant_id}|{ticket_code}|{event_id}|{seat_id}|{issued_at}|{hmac_sha256}`.
3. **Motor PostgreSQL (Shared DB + RLS estricto y funciones `SECURITY DEFINER`):**
   - Todas las tablas de negocio y soporte incluyen `tenant_id UUID NOT NULL` con claves únicas y llaves foráneas compuestas por `tenant_id`, y tienen habilitado `ENABLE ROW LEVEL SECURITY` y `FORCE ROW LEVEL SECURITY`.
   - **Rol de ejecución (`pgsql` → `events_app`, `availability_app`, `bookings_app`, `payments_app`):** configurado como `NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS`. Sin `app.current_tenant_id`, toda lectura retorna `0` filas y toda escritura falla con `SQLSTATE 42501`.
   - **Rol administrativo DDL (`pgsql_admin` → `events_user`, `availability_user`, `bookings_user`, `payments_user`):** reservado exclusivamente para ejecutar migraciones (`php artisan migrate --database=pgsql_admin --force`).
   - **Funciones `SECURITY DEFINER` de solo lectura:** endurecidas con `SET search_path = public, pg_temp`, `REVOKE ALL FROM PUBLIC` y `GRANT EXECUTE TO *_app` sin exponer PII ni otorgar `BYPASSRLS`:
     - **Plataforma:** `platform_*_metrics` para agregados globales de `SUPER_ADMIN`.
     - **Marketplace:** `marketplace_published_events(uuid[], text, text)`, `marketplace_event_sections(uuid)`, `marketplace_event_tenant(uuid)` en `events-service`; `marketplace_user_bookings(uuid)`, `marketplace_booking_owner_tenant(uuid)`, `marketplace_ticket_owner_tenant(text)` en `bookings-service`; `marketplace_payment_owner_tenant(uuid)` en `payments-service`.

## Preparación y levantamiento con Docker

Requisitos en cualquier máquina limpia: **solo Docker con Docker Compose** (no requiere PHP, Composer ni Node.js en el host; las imágenes son multi-stage inmutables y sin `root`).

### 1. Levantar toda la plataforma lista para usar (1 comando)

```bash
# Construir, levantar los 18 contenedores y ejecutar automáticamente migraciones + datos demo
docker compose up -d --build
```

Opcionalmente, si se desean personalizar variables antes de levantar, se puede copiar `.env.example` a `.env` (`cp .env.example .env`); `docker-compose.yml` incluye valores por defecto funcionales para levantar sin configuración previa.

En PowerShell (Windows), también existe la opción de agrupar los servicios en 4 stacks visuales en Docker Desktop:

```powershell
if (!(Test-Path .env)) { Copy-Item .env.example .env }
.\scripts\docker-stacks.ps1 up -Build
```

> **Arranque automático idempotente (`AUTO_MIGRATE` / `AUTO_SEED`):** en un único comando (`docker compose up -d --build`), los servicios web de dominio ejecutan automáticamente sus migraciones DDL contra `pgsql_admin` y siembran los datos demo idempotentes (eventos, asientos, tenants y usuarios/tokens de `api-gateway` en Redis) antes de exponerse como `healthy`. En entornos productivos con pipelines externos de migración, basta definir `AUTO_MIGRATE=false` y `AUTO_SEED=false` en `.env`.

### 2. Re-siembra manual opcional (ej. tras vaciar Redis)

Si en algún momento se vacía Redis o se requiere volver a ejecutar migraciones y datos demo manualmente sin reiniciar contenedores:

- **En Windows (PowerShell):**
  ```powershell
  .\scripts\seed-demo.ps1
  ```
- **En Linux / macOS (Bash):**
  ```bash
  for svc in events-service availability-service bookings-service payments-service; do
    docker compose exec -T "$svc" php artisan migrate --database=pgsql_admin --force
  done
  for svc in events-service availability-service bookings-service payments-service api-gateway; do
    docker compose exec -T "$svc" php artisan db:seed --force
  done
  ```

> Nota: `docker-compose.yml` y `docker/stacks/*.yml` comparten los mismos nombres de contenedor (`ticketing-*`) y volúmenes persistentes. Usar solo uno a la vez (ejecutar `down` antes de cambiar entre ambos).

### Arquitectura de contenedores endurecida y puertos expuestos

- **Builds multi-stage sin `root`:** los 5 servicios Laravel, workers y schedulers se construyen en 3 etapas (`extensions` → `vendor` con `composer install --no-dev --optimize-autoloader` → `runtime` sin `composer`, `git` ni paquetes `-dev`) ejecutando como `www-data` (UID `82`). El frontend Next.js standalone corre como `node` (UID `1000`). Todos los contenedores aplican `no-new-privileges:true`.
- **Segmentación de redes y puertos cerrados:**
  - `edge-net`: `frontend` y `api-gateway` (únicos servicios con puertos publicados en el host).
  - `backend-net` (`internal: true`): `api-gateway`, microservicios de dominio, workers y schedulers.
  - `data-net` (`internal: true`): 4 instancias PostgreSQL, Redis (con autenticación `--requirepass`) y RabbitMQ.
  - **PostgreSQL, Redis, RabbitMQ y los microservicios internos no exponen puertos al host**; solo son accesibles dentro de las redes internas de Docker.
- **Healthchecks y reinicio automático:** los 18 contenedores tienen `restart: unless-stopped` y `healthcheck` activo (HTTP `/api/health` en APIs, `pg_isready`, `redis-cli ping` autenticado, `rabbitmq-diagnostics`, `pgrep` en workers/schedulers y `fetch` en frontend).

El gateway usa Redis para los usuarios simulados y los tokens opacos con vencimiento de una hora. Después de vaciar Redis, repetir el seeder del gateway. Las bases de negocio no almacenan sesiones del gateway. Los cuatro schedulers ejecutan publicación de outbox, expiración de reservas, finalización de eventos y purga de mensajes según su servicio. El scheduler de disponibilidad solo purga mensajes; no expira asientos.

| Recurso | Dirección |
| --- | --- |
| Frontend (Marketplace / Admin / Platform) | http://localhost:4200 |
| API pública (Gateway) | http://localhost:8000/api/v1 |
| Healthcheck Gateway | http://localhost:8000/api/health |
| Swagger agregado | http://localhost:8000/api/docs |
| OpenAPI agregado | http://localhost:8000/docs |

El frontend usa `/api/v1` y Next.js lo reenvía internamente a `http://api-gateway:8000` sobre `edge-net`. Para desarrollo local del frontend consultar [frontend/README.md](frontend/README.md).

## Tenants demo, autenticación única y shells por rol

El script `.\scripts\seed-demo.ps1` siembra dos organizaciones activas y la cuenta global de plataforma (contraseña para todas las cuentas demo: `password`). Todo el acceso web converge en un único formulario en `/ingresar` (con sesión unificada `butaca.session.v3` y redirección automática según rol; `/platform/ingresar` y `/t/{slug}/*` redirigen limpiamente a las rutas canónicas):

| Ámbito / Tenant | Rol | Correo | Experiencia, rutas y restricciones |
|---|---|---|---|
| **Marketplace Global** | `USER` | `user1@luna-live.test`, `user2@luna-live.test`, `user1@arena-pro.test`, `user2@arena-pro.test` | `tenant_id = null`. Catálogo unificado `/` con badges del organizador, compra en cualquier tenant `ACTIVE` (`/eventos/[id]`, `/reservas/[id]`, QR SVG) e historial consolidado cross-tenant en `/mis-reservas`. Sin acceso a `/admin/*` ni `/platform/*`. |
| **Luna Live Entertainment** (`luna-live`) | `ADMIN` | `admin@luna-live.test` | Redirección automática a `/admin` (`AdminShell` estricto sin `TenantSwitcher` ni enlaces de compra). Gestión de eventos/localidades, `/admin/ventas` y pestaña «Boletos vendidos» exclusivamente de `luna-live`. **No puede comprar ni pagar** (`403 role-forbidden-purchase`). |
| **Arena Pro Deportes & Shows** (`arena-pro`) | `ADMIN` | `admin@arena-pro.test` | Redirección automática a `/admin` (`AdminShell` estricto sin `TenantSwitcher` ni enlaces de compra). Eventos, ventas y boletos emitidos exclusivamente de `arena-pro`. |
| **Consola Global** | `SUPER_ADMIN` | `superadmin@platform.local` | Redirección automática a `/platform` (`PlatformShell` estricto sin `TenantSwitcher` ni enlaces de compra). KPIs globales, métricas por tenant sin PII (`/platform/tenants/{tenantId}`), alta de organizaciones con provisión inicial de credenciales `ADMIN` y organizador por defecto (`POST /api/v1/internal/tenants/bootstrap`), gestión de administradores del tenant (`GET/POST /api/v1/platform/tenants/{tenantId}/admins`) y suspensión/activación. |

### Ejemplos `curl` en modo marketplace y single-tenant

```powershell
# 1. Listar organizaciones activas
curl.exe -s http://localhost:8000/api/v1/tenants

# 2. Catálogo unificado del marketplace (sin X-Tenant-Slug; excluye tenants suspendidos)
curl.exe -s "http://localhost:8000/api/v1/events?page=1&per_page=12"

# 3. Filtrar marketplace por organización o usar modo single-tenant explícito
curl.exe -s "http://localhost:8000/api/v1/events?tenant_slug=arena-pro"
curl.exe -s -H "X-Tenant-Slug: luna-live" http://localhost:8000/api/v1/events

# 4. Login unificado en /api/v1/auth/login (resuelve USER global, ADMIN por tenant o SUPER_ADMIN)
curl.exe -s -X POST http://localhost:8000/api/v1/auth/login `
  -H "Content-Type: application/json" `
  -d '{"email":"user1@luna-live.test","password":"password"}'

# 5. Consultar historial consolidado cross-tenant como USER (sin X-Tenant-Slug)
curl.exe -s -H "Authorization: Bearer <USER_TOKEN>" `
  "http://localhost:8000/api/v1/users/10000000-0000-4000-8000-000000000102/bookings"

# 6. Consultar ventas como ADMIN (auto-resuelve tenant desde el token Bearer)
curl.exe -s -H "Authorization: Bearer <ADMIN_TOKEN>" `
  "http://localhost:8000/api/v1/admin/bookings?page=1&per_page=20"

# 7. Iniciar sesión como SUPER_ADMIN (por /auth/login o alias /platform/auth/login) y consultar métricas globales
curl.exe -s -X POST http://localhost:8000/api/v1/auth/login `
  -H "Content-Type: application/json" `
  -d '{"email":"superadmin@platform.local","password":"password"}'
curl.exe -s -H "Authorization: Bearer <SUPER_ADMIN_TOKEN>" `
  http://localhost:8000/api/v1/platform/metrics/overview
```

1. `POST /api/v1/auth/login` autentica cualquier rol en un solo endpoint y emite un token Bearer en Redis (`USER` global con `tenant_id = null`, `ADMIN` vinculado a un tenant `ACTIVE`, `SUPER_ADMIN` de plataforma). `POST /api/v1/platform/auth/login` se mantiene como alias compatible.
2. `POST /api/v1/bookings` (exclusivo para `USER`) auto-resuelve el tenant por `event_id` cuando se omite `X-Tenant-Slug` y bloquea asientos en `availability-service` bajo `TenantContext` + RLS con TTL de 600 s.
3. `POST /api/v1/payments` (exclusivo para `USER`) auto-resuelve el tenant por `booking_id`, valida la reserva y publica `payment.approved` o `payment.rejected` en RabbitMQ con sobre v2 (`tenant_id`).
4. `bookings-worker` confirma la reserva y emite boletos con código QR de 6 segmentos firmados con `tenant_id`.

Reenviar la misma `Idempotency-Key` y payload dentro del mismo tenant devuelve `200`; cambiar el payload devuelve `409`. Usar la misma `Idempotency-Key` en dos tenants distintos no colisiona (`201` en ambos). Ante `503`, conservar clave y payload al reintentar y respetar `Retry-After`.

El importe siempre se contrasta contra la reserva, la identidad proviene del gateway y el índice parcial de PostgreSQL impide dos pagos aprobados por reserva. Estas garantías deben comprobarse con las pruebas concurrentes pendientes antes de considerar validado el comportamiento bajo carga.

## Documentación OpenAPI

`node scripts/generate-api-contracts.mjs` genera contratos JSON y atributos PHP (`app/OpenApi/ApiSpec.php`) desde una fuente común. Los snapshots están en `docs/openapi/` y en `storage/api-docs/` de cada servicio. Al ejecutar `php artisan l5-swagger:generate` en los cinco contenedores (`ticketing-api-gateway`, `ticketing-events-service`, `ticketing-availability-service`, `ticketing-bookings-service`, `ticketing-payments-service`), Swagger queda disponible en `http://localhost:8000/api/docs` (`200 OK`); el gateway expone los contratos públicos, marketplace y de autenticación unificada, mientras los endpoints `/internal/*` y `/internal/marketplace/*` permanecen únicamente en sus servicios propietarios.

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

1. **Imágenes Linux inmutables con `vendor/` embebido (eliminación total de bind-mounts NTFS/9P):** montar código y `vendor/` desde Windows obliga a PHP, `artisan` y Composer a leer miles de archivos por el puente 9P.
   - **Solución:** cada microservicio Laravel se empaqueta en un build multi-stage (`docker/php/Dockerfile`) con su código y `vendor/` de producción ya compilados dentro del filesystem nativo de la imagen Linux, y el frontend Next.js corre en modo `standalone` dentro de su propia imagen. Esto elimina la latencia 9P y evita ejecutar `composer install` en tiempo de arranque.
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

*(Nota de desarrollo: al utilizar imágenes inmutables con `opcache.validate_timestamps = 0`, tras editar código PHP de un servicio basta reconstruirlo con `docker compose up -d --build <servicio>`.)*

## Validación realizada en Docker

- **PHPUnit multitenant + RLS + Marketplace en los 5 contenedores (PostgreSQL `*_test` con roles `*_app` `NOSUPERUSER NOBYPASSRLS`):** **101 pruebas / 1,017 assertions aprobadas, 0 fallos, 0 omitidas** (`api-gateway` 31/449, `events-service` 19/174, `availability-service` 15/101, `bookings-service` 20/188, `payments-service` 16/105).
- **Concurrencia multitenant real (PostgreSQL + Redis + Gateway):** misma `Idempotency-Key` simultánea en `luna-live` y `arena-pro` (`201` en ambos sin colisión), 10 reservas simultáneas por un mismo asiento (`1` `201 Created`, `9` `409 Conflict`, `1` único registro SQL activo), 8 reservas cruzadas `[S1, S2]` vs `[S2, S1]` (`1` `201`, `7` `409`, `0` deadlocks `40P01`) y `lock_timeout = 3s` (`503 Service Unavailable` + `Retry-After: 2`, `0` reservas huérfanas).
- **Frontend (Vitest + Playwright E2E contra `http://localhost:4200`):** Vitest **20 archivos / 95 pruebas aprobadas** (`0` fallos, `0` omitidas); ESLint, `next typegen && tsc --noEmit` y `npm run build` sin errores; Playwright E2E **5/5 flujos aprobados** (catálogo unificado `/` con `Luna Live` y `Arena Pro` —12 eventos publicados sembrados— excluyendo suspendidos, compra cross-tenant de `USER` con historial consolidado `/mis-reservas`, aislamiento de `ADMIN` en `/admin/*` y `SUPER_ADMIN` en `/platform/*` sin `TenantSwitcher` ni enlaces de compra, onboarding completo de nueva organización con credenciales `ADMIN` + organizador inicial + publicación visible en `/`, y redirecciones limpias desde `/t/luna-live/*`).
