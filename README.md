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

## Preparación y despliegue limpio con Docker (Fase 5.1)

Requisitos en cualquier máquina limpia: **únicamente Docker con Docker Compose** (no requiere PHP, Composer ni Node.js instalados en el host; todas las imágenes son multi-stage inmutables y se ejecutan sin privilegios `root`).

### 1. Clonar, configurar `.env` y levantar toda la plataforma

```bash
# 1. Clonar el repositorio en un directorio limpio
git clone https://github.com/DevTorres404/unidad3-caso-practico.git
cd unidad3-caso-practico

# 2. Crear el archivo .env a partir de la plantilla documentada (sin secretos reales en Git)
# En Linux / macOS / Git Bash:
cp .env.example .env
# En Windows (PowerShell):
# Copy-Item .env.example .env

# 3. Construir imágenes multi-stage, levantar los 18 contenedores en orden estricto
#    (depends_on: condition: service_healthy) y ejecutar migraciones + datos demo
docker compose up -d --build
```

> **Gestión estricta de secretos (`env_file` obligatorio):** `compose.yaml` no contiene contraseñas, llaves criptográficas (`APP_KEY`) ni tokens internos codificados por defecto (ni `docker/rabbitmq/definitions.json` almacena hashes estáticos). Todos los servicios cargan sus variables mediante `env_file` (`path: .env`, `required: true`) y validan la presencia de credenciales con `${VAR:?...}`. En entornos productivos se deben rotar todos los valores de ejemplo tras copiar `.env.example`.

En PowerShell (Windows), también existe la opción de agrupar los servicios en 4 stacks visuales en Docker Desktop (requiere igualmente `.env`):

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

> Nota: `compose.yaml` y `docker/stacks/*.yml` comparten los mismos nombres de contenedor (`ticketing-*`) y volúmenes persistentes. Usar solo uno a la vez (ejecutar `down` antes de cambiar entre ambos).

## Diagrama de Arquitectura de Redes, Puertos, Usuarios y Volúmenes

```mermaid
flowchart TB
    subgraph HOST["Máquina Anfitriona (Host)"]
        Browser["Cliente Web / Revisor"]
        BlockedPorts["localhost:5432 y localhost:6379 CERRADOS (sin mapeo ports:)"]
    end

    subgraph EDGE["Red edge-net (driver: bridge)"]
        FE["frontend (Next.js standalone) | USER node (UID 1000) | ports: 4200:3000"]
        GW["api-gateway (Laravel 12) | USER appuser (UID 10001) | ports: 8000:8000"]
    end

    subgraph BACKEND["Red backend-net (driver: bridge, internal: true)"]
        ES["events-service | USER appuser (10001) | expose: 8000"]
        AS["availability-service | USER appuser (10001) | expose: 8000"]
        BS["bookings-service | USER appuser (10001) | expose: 8000"]
        PS["payments-service | USER appuser (10001) | expose: 8000"]
        AW["availability-worker | USER appuser (10001) | RabbitMQ consumer"]
        BW["bookings-worker | USER appuser (10001) | RabbitMQ consumer"]
        SCH["4x *-scheduler (events, availability, bookings, payments) | USER appuser (10001)"]
    end

    subgraph DATA["Red data-net (driver: bridge, internal: true)"]
        EDB["events-db (PostgreSQL 16 + RLS) | expose: 5432 | vol: events_db_data"]
        ADB["availability-db (PostgreSQL 16 + RLS) | expose: 5432 | vol: availability_db_data"]
        BDB["bookings-db (PostgreSQL 16 + RLS) | expose: 5432 | vol: bookings_db_data"]
        PDB["payments-db (PostgreSQL 16 + RLS) | expose: 5432 | vol: payments_db_data"]
        REDIS["redis (Redis 7 AOF + --requirepass) | expose: 6379 | vol: redis_data"]
        RMQ["rabbitmq (RabbitMQ 3.13 + DLX) | expose: 5672 | vol: rabbitmq_data"]
    end

    Browser -->|"HTTP :4200"| FE
    Browser -->|"HTTP :8000/api/v1"| GW
    Browser -.->|"Rechazado (Connection refused)"| BlockedPorts
    FE -->|"Proxy interno http://api-gateway:8000"| GW

    GW -->|"DNS interno :8000"| ES
    GW -->|"DNS interno :8000"| AS
    GW -->|"DNS interno :8000"| BS
    GW -->|"DNS interno :8000"| PS
    GW -->|"Sesiones/Tokens :6379"| REDIS

    BS -->|"Reserva síncrona :8000"| AS
    PS -->|"Validación interna :8000"| BS
    BW -->|"Confirmación/Liberación :8000"| AS

    ES -->|"pgsql :5432"| EDB
    AS -->|"pgsql :5432"| ADB
    BS -->|"pgsql :5432"| BDB
    PS -->|"pgsql :5432"| PDB
    AW -->|"pgsql :5432"| ADB
    BW -->|"pgsql :5432"| BDB
    SCH -->|"pgsql / outbox"| DATA

    ES & AS & BS & PS & AW & BW -->|"Caché/Locks :6379"| REDIS
    ES & AS & BS & PS & AW & BW -->|"Eventos AMQP :5672"| RMQ
```

### Arquitectura de contenedores endurecida y resumen Antes vs. Después

El detalle completo del diagnóstico inicial, mediciones de tamaño de imagen, pruebas de permisos y plantilla para el Informe Técnico PDF (Sección 4.2 de la Guía) se encuentra en **[docs/auditoria-endurecimiento-docker.md](docs/auditoria-endurecimiento-docker.md)**.

| Dimensión | Antes (Configuración Vulnerable / Desarrollo) | Después (Arquitectura Endurecida en Producción) |
| --- | --- | --- |
| **Secretos y configuración** | Credenciales por defecto codificadas en `compose.yaml`, `definitions.json` y script SQL de inicialización. | `env_file` obligatorio (`path: .env`, `required: true`), validación `${VAR:?}` sin secretos fallback, hash SHA-256 dinámico en RabbitMQ y `.env.example` documentado. |
| **Construcción de imagen** | Imagen monolítica con `$PHPIZE_DEPS`, `gcc`, cabeceras `-dev` y `composer` en runtime. | Multi-stage de 3 etapas (`extensions` → `vendor --no-dev --optimize-autoloader` → `runtime` Alpine minimalista) + `.dockerignore`. |
| **Usuario y permisos FS** | Ejecución como `root` o árbol completo `/var/www/html` escribible por el proceso web. | Usuario dedicado `appuser:appgroup` (`UID/GID 10001`), código y `vendor/` en solo lectura (`root:root`, `go-w`) y escritura restringida a `storage/` y `bootstrap/cache/`. |
| **Exposición de puertos** | Puertos de bases de datos (`5432`), Redis (`6379`), RabbitMQ (`5672`/`15672`) o microservicios expuestos al host. | Cero `ports:` en datos y microservicios internos (`expose:` únicamente); solo `api-gateway` (`:8000`) y `frontend` (`:4200`) publican puertos al host. |
| **Aislamiento de red y datos** | Red plana compartida o bind mounts del código fuente desde el host. | 3 redes `bridge` segmentadas (`edge-net`, `backend-net` `internal: true`, `data-net` `internal: true`), sin bind mounts de código y 6 volúmenes nombrados (`*_db_data`, `redis_data`, `rabbitmq_data`). |
| **Disponibilidad y orden** | Arranque sin sondas de salud o condiciones débiles de inicio; caída sin recuperación. | `healthcheck` en los 18 contenedores, `depends_on` con `condition: service_healthy`, `restart: unless-stopped` y `no-new-privileges:true`. |

El gateway usa Redis (con persistencia AOF `--appendonly yes` y contraseña `--requirepass`) para los usuarios y tokens Bearer opacos. Los cuatro schedulers ejecutan publicación de outbox, expiración de reservas, finalización de eventos y purga de mensajes según su servicio.

| Recurso | Dirección |
| --- | --- |
| Frontend (Marketplace / Admin / Platform) | http://localhost:4200 |
| API pública (Gateway) | http://localhost:8000/api/v1 |
| Healthcheck Gateway | http://localhost:8000/api/health |
| Swagger agregado | http://localhost:8000/api/docs |
| OpenAPI agregado | http://localhost:8000/docs |

El frontend usa `/api/v1` y Next.js lo reenvía internamente a `http://api-gateway:8000` sobre `edge-net`. Para desarrollo local del frontend consultar [frontend/README.md](frontend/README.md).

## Guía de Verificación y Prueba E2E en Máquina Ajena (Fase 5 — Revisor)

Esta secuencia permite a cualquier revisor validar de principio a fin las **Fases 1 a 5** tras ejecutar `cp .env.example .env` y `docker compose up -d --build`:

### 1. Estado `healthy` de los 18 contenedores y ausencia de puertos de datos en el host

```bash
docker compose ps
```

- **Resultado esperado:** los 18 contenedores en estado `Up ... (healthy)`. Únicamente `ticketing-api-gateway` (`0.0.0.0:8000->8000/tcp`) y `ticketing-frontend` (`0.0.0.0:4200->3000/tcp`) publican puertos al host; los 4 PostgreSQL (`5432/tcp`), Redis (`6379/tcp`), RabbitMQ (`5672/tcp`) y microservicios internos muestran solo puertos internos sin `0.0.0.0:`.

### 2. Diagnóstico de logs de Queue Workers y consumo de recursos

```bash
docker compose logs --tail=50 bookings-worker availability-worker
docker compose stats --no-stream
```

### 3. Verificación de usuario sin privilegios (`appuser`) y permisos mínimos de escritura (Fase 2)

```bash
# Validar identidad UID/GID 10001 (appuser:appgroup) en API y Queue Worker
docker compose exec api-gateway whoami
docker compose exec api-gateway id
docker compose exec events-service id
docker compose exec bookings-worker whoami
docker compose exec bookings-worker id

# Validar que el código fuente (app/) es de solo lectura (debe fallar con Permission denied)
docker compose exec events-service sh -c "touch /var/www/html/app/test.txt"

# Validar que storage/ y bootstrap/cache/ permiten escritura mínima requerida por Laravel
docker compose exec events-service sh -c "touch /var/www/html/storage/logs/probe.tmp && rm /var/www/html/storage/logs/probe.tmp && echo OK_WRITABLE_STORAGE"
```

### 4. Prueba de cierre de puertos `5432` y `6379` desde el host (Fase 3)

```bash
# Confirmar en Docker que no existe mapeo de puertos al host en PostgreSQL ni Redis
docker compose port events-db 5432
docker compose port redis 6379

# En Linux / macOS (debe rechazar la conexión en localhost:5432 y localhost:6379):
nc -zv 127.0.0.1 5432
nc -zv 127.0.0.1 6379
```

```powershell
# En Windows PowerShell (TcpTestSucceeded debe ser False cuando ningún otro software local usa el puerto):
Test-NetConnection -ComputerName 127.0.0.1 -Port 5432 -WarningAction SilentlyContinue | Select-Object RemotePort, TcpTestSucceeded
Test-NetConnection -ComputerName 127.0.0.1 -Port 6379 -WarningAction SilentlyContinue | Select-Object RemotePort, TcpTestSucceeded
```

### 5. Prueba de resiliencia y reinicio automático ante caída abrupta (Fase 4)

> **Nota técnica importante sobre `restart: unless-stopped` e `init: true`:** en Docker, ejecutar `docker stop <contenedor>` se registra como una parada administrativa deliberada, por lo que el demonio **no** reinicia el contenedor. Asimismo, el kernel de Linux ignora señales `SIGKILL` enviadas desde dentro del mismo *PID namespace* directamente contra `PID 1`. Gracias a que todos los servicios declaran `init: true` (`/sbin/docker-init` como `PID 1`), el proceso real del worker corre como hijo y terminar abruptamente dicho proceso (`pkill -9 -f "artisan rabbitmq:consume"`) provoca salida `137`, incrementa `RestartCount` y dispara la recuperación automática de Docker hasta volver a `healthy`.

```bash
# Simular caída abrupta (SIGKILL) del proceso consumidor en bookings-worker
docker compose exec -T bookings-worker sh -c "pkill -9 -f 'artisan rabbitmq:consume'"

# Esperar ~10 segundos y verificar RestartCount >= 1 y retorno automático a (healthy)
sleep 10
docker inspect -f "Status={{.State.Status}} Health={{.State.Health.Status}} RestartCount={{.RestartCount}}" ticketing-bookings-worker
docker compose ps bookings-worker
```

### 6. Prueba funcional End-to-End (Autenticación + Contexto Tenant + Reserva + Pago + Worker QR + Persistencia)

#### En Windows (PowerShell):

```powershell
# 1) Autenticarse como comprador USER y obtener Bearer token
$login = Invoke-RestMethod -Method Post -Uri "http://localhost:8000/api/v1/auth/login" `
  -ContentType "application/json" `
  -Body '{"email":"user1@luna-live.test","password":"password"}'
$token = $login.token
$headers = @{ Authorization = "Bearer $token"; "X-Tenant-Slug" = "luna-live" }

# 2) Obtener un evento publicado de luna-live y un asiento AVAILABLE
$events = Invoke-RestMethod -Uri "http://localhost:8000/api/v1/events?tenant_slug=luna-live"
$eventId = $events.data[0].id
$seats = Invoke-RestMethod -Headers @{ "X-Tenant-Slug" = "luna-live" } `
  -Uri "http://localhost:8000/api/v1/events/$eventId/seats?status=AVAILABLE"
$seatId = $seats.data[0].id

# 3) Crear reserva (POST /api/v1/bookings con token Bearer, X-Tenant-Slug e Idempotency-Key)
$bookingHeaders = $headers + @{ "Idempotency-Key" = "e2e-booking-$([guid]::NewGuid())" }
$booking = Invoke-RestMethod -Method Post -Uri "http://localhost:8000/api/v1/bookings" `
  -Headers $bookingHeaders -ContentType "application/json" `
  -Body (@{ event_id = $eventId; seat_ids = @($seatId) } | ConvertTo-Json)
$bookingId = $booking.data.id
$amountCents = $booking.data.total_amount_cents
Write-Host "Reserva creada: $bookingId (estado inicial: $($booking.data.status), monto: $amountCents USD cents)"

# 4) Procesar pago (POST /api/v1/payments) -> dispara evento RabbitMQ -> bookings-worker confirma y emite QR
$paymentHeaders = $headers + @{ "Idempotency-Key" = "e2e-payment-$([guid]::NewGuid())" }
$payment = Invoke-RestMethod -Method Post -Uri "http://localhost:8000/api/v1/payments" `
  -Headers $paymentHeaders -ContentType "application/json" `
  -Body (@{
    booking_id      = $bookingId
    amount_cents    = $amountCents
    currency        = "USD"
    payment_method  = "SIMULATED_CARD"
    simulation_mode = "APPROVE"
  } | ConvertTo-Json)
Start-Sleep -Seconds 2
$confirmed = Invoke-RestMethod -Headers $headers -Uri "http://localhost:8000/api/v1/bookings/$bookingId"
$tickets = Invoke-RestMethod -Headers $headers -Uri "http://localhost:8000/api/v1/bookings/$bookingId/tickets"
Write-Host "Estado tras worker: $($confirmed.data.status) | Boleto QR emitido: $($tickets.tickets[0].ticket_code)"

# 5) Verificar persistencia real tras destruir y recrear contenedores (sin -v)
docker compose down
docker compose up -d --wait
$persisted = Invoke-RestMethod -Headers $headers -Uri "http://localhost:8000/api/v1/bookings/$bookingId"
$persistedTickets = Invoke-RestMethod -Headers $headers -Uri "http://localhost:8000/api/v1/bookings/$bookingId/tickets"
Write-Host "Persistencia verificada tras down/up: $($persisted.data.id) -> $($persisted.data.status) | QR: $($persistedTickets.tickets[0].ticket_code)"
```

#### En Linux / macOS (Bash + `curl` + `python3`):

```bash
# 1) Login Bearer token
TOKEN=$(curl -fsS -X POST http://localhost:8000/api/v1/auth/login \
  -H "Content-Type: application/json" \
  -d '{"email":"user1@luna-live.test","password":"password"}' \
  | python3 -c "import sys,json; print(json.load(sys.stdin)['token'])")

# 2) Seleccionar evento y asiento libre en el tenant luna-live
EVENT_ID=$(curl -fsS "http://localhost:8000/api/v1/events?tenant_slug=luna-live" \
  | python3 -c "import sys,json; print(json.load(sys.stdin)['data'][0]['id'])")
SEAT_ID=$(curl -fsS -H "X-Tenant-Slug: luna-live" "http://localhost:8000/api/v1/events/$EVENT_ID/seats?status=AVAILABLE" \
  | python3 -c "import sys,json; print(json.load(sys.stdin)['data'][0]['id'])")

# 3) Crear reserva y obtener ID + monto en centavos
BOOKING_JSON=$(curl -fsS -X POST http://localhost:8000/api/v1/bookings \
  -H "Authorization: Bearer $TOKEN" -H "X-Tenant-Slug: luna-live" \
  -H "Idempotency-Key: e2e-bk-$(date +%s)" -H "Content-Type: application/json" \
  -d "{\"event_id\":\"$EVENT_ID\",\"seat_ids\":[\"$SEAT_ID\"]}")
BOOKING_ID=$(printf '%s' "$BOOKING_JSON" | python3 -c "import sys,json; print(json.load(sys.stdin)['data']['id'])")
AMOUNT_CENTS=$(printf '%s' "$BOOKING_JSON" | python3 -c "import sys,json; print(json.load(sys.stdin)['data']['total_amount_cents'])")

# 4) Procesar pago aprobado y verificar confirmación asíncrona + boleto QR
curl -fsS -X POST http://localhost:8000/api/v1/payments \
  -H "Authorization: Bearer $TOKEN" -H "X-Tenant-Slug: luna-live" \
  -H "Idempotency-Key: e2e-pay-$(date +%s)" -H "Content-Type: application/json" \
  -d "{\"booking_id\":\"$BOOKING_ID\",\"amount_cents\":$AMOUNT_CENTS,\"currency\":\"USD\",\"payment_method\":\"SIMULATED_CARD\",\"simulation_mode\":\"APPROVE\"}" && echo ""

sleep 2
curl -fsS -H "Authorization: Bearer $TOKEN" -H "X-Tenant-Slug: luna-live" \
  "http://localhost:8000/api/v1/bookings/$BOOKING_ID/tickets" && echo ""

# 5) Destruir y recrear contenedores verificando persistencia en volúmenes PostgreSQL y Redis AOF
docker compose down
docker compose up -d --wait
curl -fsS -H "Authorization: Bearer $TOKEN" -H "X-Tenant-Slug: luna-live" \
  "http://localhost:8000/api/v1/bookings/$BOOKING_ID/tickets" && echo ""
```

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

# 3. Validar compose.yaml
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
