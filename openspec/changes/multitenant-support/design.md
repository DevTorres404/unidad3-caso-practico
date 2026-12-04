# Diseño Técnico: `multitenant-support`

Este documento detalla la arquitectura técnica lista para implementación de `multitenant-support`, cumpliendo normativamente con `openspec/specs/tenant-isolation/spec.md` (`REQ-TNT-01` a `REQ-TNT-15`) y preservando intactos los contratos e invariantes de las 7 especificaciones existentes en `openspec/specs/`.

---

## 1. Arquitectura General de Aislamiento y Topología

### 1.1. Estrategia de Aislamiento
Se adopta el patrón **Base de Datos Compartida por Microservicio + Discriminador `tenant_id` (UUID) + PostgreSQL Row-Level Security (RLS)** como defensa en profundidad sobre los 4 microservicios Laravel 12 (`events-service`, `availability-service`, `bookings-service`, `payments-service`), coordinados por `api-gateway`, Redis 7, RabbitMQ 3.13 y el frontend Next.js 16 (`frontend/`).

Capas activas simultáneamente en cada operación:
1. **Capa de frontera (`api-gateway`):** Resuelve el tenant (`X-Tenant-Slug` o subdominio `Host`), elimina cualquier `X-Tenant-Id` entrante del cliente, valida que el tenant exista y esté `ACTIVE`, comprueba correspondencia `token.tenant_id === resolved_tenant.id` e inyecta `X-Tenant-Id` y `X-Tenant-Slug` confiables.
2. **Capa de aplicación (4 microservicios + workers + schedulers):** `RequireTenantContextMiddleware` (HTTP) o `TenantConsumerContextMiddleware` (RabbitMQ) fija `TenantContext`; los modelos Eloquent aplican `BelongsToTenant` (`TenantScope`) asignando automáticamente `tenant_id` en lecturas y escrituras.
3. **Capa de motor de base de datos (PostgreSQL 16 RLS):** Todas las tablas de negocio y soporte aplican `ENABLE ROW LEVEL SECURITY` + `FORCE ROW LEVEL SECURITY` con `SET LOCAL app.current_tenant_id = '<uuid>'` al inicio de cada transacción, ejecutando la aplicación bajo roles PostgreSQL no superusuario (`NOSUPERUSER NOBYPASSRLS`).

### 1.2. Preservación del Límite de Exposición y Topología Docker Compose
Se conserva exactamente la topología definida en `docker-compose.yml` y el límite de exposición normativa (`REQ-COM-01`):
- **Único servicio backend expuesto externamente:** `api-gateway` (`${GATEWAY_PORT:-8000}:8000`).
- **Frontend expuesto:** `frontend` (`${FRONTEND_PORT:-4200}:3000`), enrutando `/api/v1/*` exclusivamente hacia `http://api-gateway:8000`.
- **Enlazados estrictamente a `127.0.0.1`:** `events-service` (`8001`), `availability-service` (`8002`), `bookings-service` (`8003`), `payments-service` (`8004`), las 4 instancias PostgreSQL (`5432`–`5435`), `redis` (`6379`) y `rabbitmq` (`5672`, `15672`).
- **Workers y schedulers sin puertos expuestos:** `availability-worker`, `bookings-worker`, `events-scheduler`, `availability-scheduler`, `bookings-scheduler`, `payments-scheduler`.

### 1.3. Roles PostgreSQL para Cumplimiento Real de RLS
En contenedores `postgres:16-alpine`, `POSTGRES_USER` (`events_user`, `availability_user`, `bookings_user`, `payments_user`) se crea como `SUPERUSER`, lo que omite RLS incluso con `FORCE ROW LEVEL SECURITY`. Para garantizar aislamiento real en motor:
- Se añaden scripts de inicialización SQL en `docker/postgres/init-rls-roles.sql` (o migración administrativa ejecutada con conexión `pgsql_admin`) que crean un rol de aplicación dedicado por base de datos con `NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS`:
  - `events_db` -> propietario/migraciones: `events_user`, runtime/pruebas: `events_app`
  - `availability_db` -> propietario/migraciones: `availability_user`, runtime/pruebas: `availability_app`
  - `bookings_db` -> propietario/migraciones: `bookings_user`, runtime/pruebas: `bookings_app`
  - `payments_db` -> propietario/migraciones: `payments_user`, runtime/pruebas: `payments_app`
- Cada servicio define en `config/database.php`:
  - Conexión por defecto `pgsql`: usa `DB_APP_USERNAME` / `DB_APP_PASSWORD` (`*_app`, sin privilegios de bypass).
  - Conexión `pgsql_admin` (opcional para `artisan migrate` y bootstrap): usa `DB_USERNAME` / `DB_PASSWORD` (propietario DDL).
- En `.env.example` y `docker-compose.yml` se incorporan las variables `*_DB_APP_USERNAME`, `*_DB_APP_PASSWORD` y `TENANT_BASE_DOMAINS=localhost,ticketing.local`.

---

## 2. Registro de Tenants, Resolución y Autenticación en `api-gateway`

### 2.1. Tenants Sembrados Deterministas
Consistente con los UUID deterministas de `services/api-gateway/config/gateway.php` y `DemoDataset.php`:

| `slug` | `id` (UUID determinista) | `name` | `status` | Branding demo |
|---|---|---|---|---|
| `luna-live` | `10000000-0000-4000-8000-000000000001` | `Luna Live Entertainment` | `ACTIVE` | `primary_color: "#6366f1"`, conciertos y espectáculos |
| `arena-pro` | `20000000-0000-4000-8000-000000000002` | `Arena Pro Deportes & Shows` | `ACTIVE` | `primary_color: "#0ea5e9"`, eventos deportivos y festivales |

Además, las suites de prueba crean un fixture `suspended-demo` (`30000000-0000-4000-8000-000000000003`, `status = SUSPENDED`) para verificar `403 tenant-suspended`.

### 2.2. Estructura del Registro en Redis (`TenantRegistryService`)
Ubicación: `services/api-gateway/app/Services/TenantRegistryService.php`.
Claves almacenadas en Redis vía `Cache` / `Redis`:
- `gateway:tenants:slug:{slug}` -> JSON `{ id, slug, name, status, branding, created_at, updated_at }`
- `gateway:tenants:id:{tenant_id}` -> mismo objeto JSON
- `gateway:tenants:index` -> arreglo/conjunto de `tenant_id` registrados para listado determinista en `GET /api/v1/tenants` y `GET /api/v1/platform/tenants`

### 2.3. Flujo de Resolución en `ResolveTenantMiddleware`
Ubicación: `services/api-gateway/app/Http/Middleware/ResolveTenantMiddleware.php` (alias `tenant.resolve`).
Orden de ejecución en cada petición a `/api/v1/*`:
1. Eliminar incondicionalmente `X-Tenant-Id` del request entrante (`$request->headers->remove('X-Tenant-Id')`).
2. Comprobar si la ruta es de ámbito plataforma/exenta:
   - `GET /api/v1/tenants`, `GET /api/v1/tenants/{slug}`, `POST /api/v1/platform/auth/login`, `GET/POST/PATCH /api/v1/platform/tenants*`, `GET /api/v1/platform/metrics/*`, `OPTIONS *`, `/api/health`, `/up`, `/api/docs*`.
   - En `/api/v1/internal/*`: permitir pasar hacia `BlockInternalRoutesMiddleware` para que responda `403 Forbidden` según `REQ-COM-01` (o mantener `block.internal` antes de `tenant.resolve` — ver §4.1).
3. Extraer `slugFromHeader = strtolower(trim((string) $request->header('X-Tenant-Slug', '')))`.
4. Extraer `slugFromHost` parseando el `Host` (sin puerto) contra `config('gateway.tenant_base_domains')`: si el host tiene formato `{slug}.{baseDomain}` y `{slug}` no está en `['www', 'api', 'admin', 'localhost']`, asignarlo a `slugFromHost`.
5. Si ambos están presentes y `slugFromHeader !== slugFromHost` -> lanzar `DomainException` `400 Bad Request` (`https://ticketing.local/errors/tenant-header-conflict`).
6. Resolver `slug = $slugFromHeader ?: $slugFromHost`. Si está vacío -> lanzar `DomainException` `400 Bad Request` (`https://ticketing.local/errors/tenant-required`).
7. Consultar `TenantRegistryService::findBySlug($slug)`:
   - Si no existe -> `404 Not Found` (`https://ticketing.local/errors/tenant-not-found`).
   - Si `status !== 'ACTIVE'` -> `403 Forbidden` (`https://ticketing.local/errors/tenant-suspended`).
8. Fijar atributos de solicitud (`resolved_tenant`, `resolved_tenant_id`, `resolved_tenant_slug`) e inyectar encabezados confiables:
   - `$request->headers->set('X-Tenant-Id', $tenant['id']);`
   - `$request->headers->set('X-Tenant-Slug', $tenant['slug']);`

### 2.4. Autenticación Particionada por Tenant (`AuthService`, `SimulatedBearerAuthMiddleware` y Guardas de Rol)
- **Usuarios en Redis:** `gateway:tenant:{tenant_id}:user:{email}` (para `USER` y `ADMIN` del tenant) y `gateway:platform:user:{email}` (para `SUPER_ADMIN`, sembrado como `superadmin@platform.local`).
- **Tokens en Redis:**
  - `gateway:tenant:{tenant_id}:token:{sha256}` para tokens de tenant (con payload `{ id, name, email, role, tenant_id, tenant_slug }`).
  - `gateway:platform:token:{sha256}` para tokens de `SUPER_ADMIN` (con payload `{ id, name, email, role: "SUPER_ADMIN", tenant_id: null, tenant_slug: null }`).
  - Índice ligero de verificación cruzada `gateway:token-owner:{sha256}` -> `{ tenant_id, role, scope: 'tenant'|'platform' }` con el mismo TTL (`gateway.token_ttl = 3600`). Esto permite distinguir de forma exacta entre:
    - Token inexistente o vencido -> `401 Unauthorized`.
    - Token válido perteneciente a `ADMIN` o `SUPER_ADMIN` intentando una ruta de compra (`POST /api/v1/bookings`, `POST /api/v1/bookings/{id}/cancel`, `POST /api/v1/payments`) -> `403 Forbidden` (`https://ticketing.local/errors/role-forbidden-purchase`).
    - Token válido perteneciente a otro tenant (`owner.tenant_id !== resolved_tenant_id`) en rutas tenant-scoped -> `403 Forbidden` (`https://ticketing.local/errors/tenant-mismatch`).
- **Autorización estricta por rol en `SimulatedBearerAuthMiddleware` y `EnsureCustomerRoleMiddleware` (`api-gateway`):**
  - **Rutas de compra de entradas (`POST /api/v1/bookings`, `POST /api/v1/bookings/{id}/cancel`, `POST /api/v1/payments`):** exigen `role === 'USER'` y `user.tenant_id === resolved_tenant_id`. Si el rol es `ADMIN` o `SUPER_ADMIN`, responder inmediatamente `403 Forbidden` (`https://ticketing.local/errors/role-forbidden-purchase`) antes de reenviar downstream.
  - **Rutas administrativas de tenant (`GET /api/v1/admin/bookings`, `GET /api/v1/admin/events/{eventId}/tickets` y mutaciones `POST`/`PUT`/`DELETE` en `/api/v1/events*`):** exigen `role === 'ADMIN'` y `user.tenant_id === resolved_tenant_id`; si el rol es `USER` o `SUPER_ADMIN`, responder `403 Forbidden` (`https://ticketing.local/errors/role-forbidden`).
  - **Rutas de plataforma (`/api/v1/platform/tenants*`, `/api/v1/platform/metrics/*`):** exigen `role === 'SUPER_ADMIN'` (login dedicado en `POST /api/v1/platform/auth/login` para mantener `POST /api/v1/auth/login` estrictamente acotado al tenant resuelto); si el rol es `USER` o `ADMIN`, responder `403 Forbidden` (`https://ticketing.local/errors/role-forbidden`).
- **`ProxyController` (`services/api-gateway/app/Http/Controllers/ProxyController.php`):**
  - Ampliar la lista de encabezados reenviados al servicio downstream para incluir `X-Tenant-Id` y `X-Tenant-Slug` junto a `Content-Type`, `X-User-Id`, `X-User-Role`, `Idempotency-Key` y `X-Correlation-Id`.
  - Enrutar `/api/v1/admin/bookings` y `/api/v1/admin/events/{eventId}/tickets` hacia `bookings-service`.

### 2.5. Endpoints de Ventas y Boletos para el `ADMIN` del Tenant (`bookings-service` + `api-gateway`)
Ubicación en `bookings-service`: `services/bookings-service/app/Http/Controllers/AdminBookingController.php` y `services/bookings-service/app/Services/AdminSalesQueryService.php`.
Todas las consultas se ejecutan bajo `RequireTenantContextMiddleware` (`tenant.context`) + `RequireUserContextMiddleware` (`user.context`) + `RequireAdminRoleMiddleware` (`role.admin`) + PostgreSQL RLS activo, garantizando que jamás se devuelvan registros de otro tenant.

1. **`GET /api/v1/admin/bookings`**
   - **Parámetros de consulta:** `page` (entero >= 1, defecto `1`), `per_page` (entero `1..100`, defecto `20`), `event_id` (UUID opcional), `status` (`PENDING|CONFIRMED|CANCELLED|EXPIRED`, opcional), `from` (fecha/timestamp ISO-8601 UTC opcional sobre `created_at >= from`), `to` (fecha/timestamp ISO-8601 UTC opcional sobre `created_at <= to`).
   - **Respuesta `200 OK`:**
     ```json
     {
       "data": [
         {
           "id": "uuid",
           "tenant_id": "uuid",
           "event_id": "uuid",
           "buyer": {
             "user_id": "uuid",
             "identifier": "user1@luna-live.test"
           },
           "seats_summary": {
             "count": 2,
             "seat_ids": ["uuid-1", "uuid-2"],
             "labels": ["VIP A-1", "VIP A-2"]
           },
           "status": "CONFIRMED",
           "total_amount_cents": 18500,
           "currency": "USD",
           "expires_at": "2026-12-04T16:25:00Z",
           "created_at": "2026-12-04T16:10:00Z"
         }
       ],
       "meta": {
         "current_page": 1,
         "per_page": 20,
         "total": 42,
         "last_page": 3
       }
     }
     ```
   - *Nota de identificador de comprador:* `bookings` expone `user_id` (obligatorio) y opcionalmente un campo informativo `buyer_email` / `buyer_identifier` propagado desde el gateway o snapshot de reserva, acotado siempre al tenant actual.

2. **`GET /api/v1/admin/events/{eventId}/tickets`**
   - **Parámetros de consulta:** `page` (defecto `1`), `per_page` (`1..200`, defecto `50`), `status` (`ISSUED|VOIDED`, opcional).
   - **Aislamiento y anti-enumeración:** consulta `tickets` unidos a `booking_items` y `bookings` exclusivamente bajo `TenantContext` + RLS (`tenant_id = app.current_tenant_id`). Si no existen boletos/reservas locales para `{eventId}`, valida la pertenencia del evento al tenant mediante consulta interna a `events-service` con `X-Tenant-Id` (o verificación de propiedad del tenant): si el evento pertenece a otro tenant o no existe en el tenant actual, responde `404 Not Found`; si el evento existe en el tenant pero aún no tiene ventas, responde `200 OK` con `data: []`.
   - **Respuesta `200 OK`:**
     ```json
     {
       "event_id": "uuid",
       "tenant_id": "uuid",
       "data": [
         {
           "id": "uuid",
           "ticket_code": "TKT-9F3A2C1B",
           "status": "ISSUED",
           "issued_at": "2026-12-04T16:11:05Z",
           "seat": {
             "seat_id": "uuid",
             "section_name": "Platea VIP",
             "row_label": "A",
             "seat_number": 1
           },
           "booking": {
             "id": "uuid",
             "status": "CONFIRMED",
             "buyer_user_id": "uuid",
             "buyer_identifier": "user1@luna-live.test"
           }
         }
       ],
       "meta": {
         "current_page": 1,
         "per_page": 50,
         "total": 2,
         "last_page": 1
       }
     }
     ```

### 2.6. Gestión de Tenants y Consola de Métricas `SUPER_ADMIN` (`PlatformTenantController` y `PlatformMetricsController`)
- **`PlatformTenantController` (`services/api-gateway/app/Http/Controllers/PlatformTenantController.php`):**
  - `GET /api/v1/platform/tenants`: lista todos los tenants (`ACTIVE` y `SUSPENDED`) desde `TenantRegistryService`.
  - `POST /api/v1/platform/tenants`: valida `slug`, `name`, `branding` opcional, crea el tenant (`409` si el `slug` ya existe) y lo persiste en Redis.
  - `PATCH /api/v1/platform/tenants/{tenantId}`: actualiza `status` (`ACTIVE` | `SUSPENDED`) y metadatos permitidos (`name`, `branding`), devolviendo `404 tenant-not-found` si no existe.
- **`PlatformMetricsController` (`services/api-gateway/app/Http/Controllers/PlatformMetricsController.php`):**
  - `GET /api/v1/platform/metrics/overview` y `GET /api/v1/platform/tenants/{tenantId}/metrics` (protegidos por `SUPER_ADMIN`).
  - Ejecuta un fan-out concurrente (`Http::pool`, timeout `3s`) enviando únicamente `X-Internal-Service-Token` y `X-Correlation-Id` (sin `X-Tenant-Id`, con query opcional `?tenant_id={tenantId}`) hacia `GET /api/v1/internal/platform/metrics` en:
    1. `events-service` -> conteos de eventos por estado (`DRAFT`, `PUBLISHED`, `COMPLETED`, `CANCELLED`).
    2. `availability-service` -> conteos de asientos por estado (`AVAILABLE`, `RESERVED`, `SOLD`).
    3. `bookings-service` -> conteos de reservas (`PENDING`, `CONFIRMED`, `CANCELLED`, `EXPIRED`) y boletos (`ISSUED`, `VOIDED`).
    4. `payments-service` -> conteos de transacciones (`APPROVED`, `REJECTED`) e ingresos totales aprobados agrupados por moneda (`revenue_by_currency: { "USD": 185000 }`).
  - Inicializa en cero los contadores de todos los tenants registrados en `TenantRegistryService` (garantizando que tenants recién creados o sin actividad aparezcan con valores `0`), fusiona los agregados por `tenant_id` y calcula los totales globales en `summary`.
  - Ante falla de conectividad de cualquier microservicio interno, responde `503 Service Unavailable` en formato RFC 7807 sin filtrar trazas internas ni PII.
  - **Contrato de respuesta `GET /api/v1/platform/metrics/overview` (`200 OK`):**
    ```json
    {
      "generated_at": "2026-12-04T16:30:00Z",
      "summary": {
        "tenants": { "total": 2, "active": 2, "suspended": 0 },
        "events": { "DRAFT": 1, "PUBLISHED": 4, "COMPLETED": 1, "CANCELLED": 0, "total": 6 },
        "seats": { "AVAILABLE": 320, "RESERVED": 12, "SOLD": 68, "total": 400 },
        "bookings": { "PENDING": 4, "CONFIRMED": 30, "CANCELLED": 3, "EXPIRED": 5, "total": 42 },
        "tickets": { "ISSUED": 65, "VOIDED": 3, "total": 68 },
        "payments": { "APPROVED": 30, "REJECTED": 4, "total": 34, "revenue_by_currency": { "USD": 542000 } }
      },
      "tenants": [
        {
          "tenant": { "id": "10000000-0000-4000-8000-000000000001", "slug": "luna-live", "name": "Luna Live Entertainment", "status": "ACTIVE" },
          "events": { "DRAFT": 1, "PUBLISHED": 2, "COMPLETED": 0, "CANCELLED": 0, "total": 3 },
          "seats": { "AVAILABLE": 160, "RESERVED": 6, "SOLD": 34, "total": 200 },
          "bookings": { "PENDING": 2, "CONFIRMED": 15, "CANCELLED": 1, "EXPIRED": 2, "total": 20 },
          "tickets": { "ISSUED": 33, "VOIDED": 1, "total": 34 },
          "payments": { "APPROVED": 15, "REJECTED": 2, "total": 17, "revenue_by_currency": { "USD": 275000 } }
        }
      ]
    }
    ```

---

## 3. Esquemas de Base de Datos y PostgreSQL RLS por Microservicio

Todas las migraciones nuevas se añaden como migraciones incrementales en `services/*/database/migrations/` (preservando la compatibilidad con el historial existente de `2026_12_03_*`). En instalaciones con datos previos, se rellenan los registros existentes con un tenant por defecto antes de aplicar `NOT NULL`; en instalaciones limpias/pruebas, las tablas quedan directamente con `tenant_id UUID NOT NULL`.

### 3.1. Cambios de Esquema en `events_db` (`events-service`)
- **`organizers`**:
  - Añadir `tenant_id UUID NOT NULL`.
  - Eliminar índice único global `organizers_contact_email_unique`.
  - Añadir `UNIQUE (tenant_id, contact_email)` (`uq_organizers_tenant_email`) y `UNIQUE (tenant_id, id)` (`uq_organizers_tenant_id`) para FKs compuestas.
- **`events`** (incluye `image_url` existente):
  - Añadir `tenant_id UUID NOT NULL`.
  - Añadir `UNIQUE (tenant_id, id)` (`uq_events_tenant_id`) y FK compuesta `FOREIGN KEY (tenant_id, organizer_id) REFERENCES organizers (tenant_id, id) ON DELETE RESTRICT` (impide enlazar un evento de tenant A con un organizador de tenant B a nivel SQL).
  - Reemplazar índices por `(tenant_id, status, starts_at)` (`idx_events_tenant_status_starts_at`) y `(tenant_id, category, status)` (`idx_events_tenant_category_status`).
- **`sections`**:
  - Añadir `tenant_id UUID NOT NULL`.
  - Reemplazar `uq_sections_event_name` por `UNIQUE (tenant_id, event_id, name)` (`uq_sections_tenant_event_name`).
  - Añadir FK compuesta `FOREIGN KEY (tenant_id, event_id) REFERENCES events (tenant_id, id) ON DELETE CASCADE`.
- **`outbox_messages`**:
  - Añadir `tenant_id UUID NOT NULL`.
  - Añadir índice parcial `CREATE INDEX idx_outbox_messages_tenant_unpublished ON outbox_messages (tenant_id, created_at) WHERE published_at IS NULL`.

### 3.2. Cambios de Esquema en `availability_db` (`availability-service`)
- **`seats`**:
  - Añadir `tenant_id UUID NOT NULL`.
  - Reemplazar `uq_seats_coordinates` por `UNIQUE (tenant_id, event_id, section_id, row_label, seat_number)` (`uq_seats_tenant_coordinates`).
  - Reemplazar índices por:
    - `(tenant_id, event_id, status)` (`idx_seats_tenant_event_status`)
    - `(tenant_id, event_id, section_id, status)` (`idx_seats_tenant_event_section_status`)
    - Parcial `(tenant_id, current_booking_id) WHERE current_booking_id IS NOT NULL` (`idx_seats_tenant_current_booking`)
    - Parcial `(tenant_id, reserved_until) WHERE status = 'RESERVED'` (`idx_seats_tenant_reserved_until`)
- **`processed_messages`**:
  - Añadir `tenant_id UUID NOT NULL`.
  - Cambiar PK de `(message_id)` a PK compuesta `(tenant_id, message_id)` e índice `(tenant_id, processed_at)`.

### 3.3. Cambios de Esquema en `bookings_db` (`bookings-service`)
- **`bookings`**:
  - Añadir `tenant_id UUID NOT NULL`.
  - Eliminar `bookings_idempotency_key_unique` global y crear `UNIQUE (tenant_id, idempotency_key)` (`uq_bookings_tenant_idempotency_key`).
  - Añadir `UNIQUE (tenant_id, id)` (`uq_bookings_tenant_id`).
  - Reemplazar índices por `(tenant_id, user_id, created_at)` (`idx_bookings_tenant_user_created`), `(tenant_id, event_id, status)` (`idx_bookings_tenant_event_status`), `(tenant_id, created_at)` (`idx_bookings_tenant_created_at`, soporte eficiente para `GET /api/v1/admin/bookings` con filtro por rango de fechas) y parcial `(tenant_id, expires_at) WHERE status = 'PENDING'` (`idx_bookings_tenant_pending_expires`).
- **`booking_items`**:
  - Añadir `tenant_id UUID NOT NULL`.
  - Añadir `UNIQUE (tenant_id, id)` (`uq_booking_items_tenant_id`) y FK compuesta `(tenant_id, booking_id) -> bookings(tenant_id, id) ON DELETE CASCADE`.
  - Reemplazar `uq_booking_items_active_seat` por `CREATE UNIQUE INDEX uq_booking_items_tenant_active_seat ON booking_items (tenant_id, seat_id) WHERE is_active = TRUE`.
- **`tickets`**:
  - Añadir `tenant_id UUID NOT NULL`.
  - Reemplazar unicidades globales por `UNIQUE (tenant_id, booking_item_id)` (`uq_tickets_tenant_booking_item`) y `UNIQUE (tenant_id, ticket_code)` (`uq_tickets_tenant_code`).
  - Añadir FKs compuestas `(tenant_id, booking_id) -> bookings(tenant_id, id)` y `(tenant_id, booking_item_id) -> booking_items(tenant_id, id)`.
  - Reemplazar índice por `(tenant_id, event_id, status)` (`idx_tickets_tenant_event_status`).
- **`idempotency_records`**:
  - Añadir `tenant_id UUID NOT NULL`.
  - Cambiar PK de `(idempotency_key)` a PK compuesta `(tenant_id, idempotency_key)`.
- **`processed_messages`**:
  - Añadir `tenant_id UUID NOT NULL`.
  - Cambiar PK de `(message_id)` a PK compuesta `(tenant_id, message_id)`.
- **`compensation_records`**:
  - Añadir `tenant_id UUID NOT NULL`.
  - Reemplazar índice por `(tenant_id, booking_id)` (`idx_compensation_tenant_booking_id`).
- **`outbox_messages`**:
  - Añadir `tenant_id UUID NOT NULL`.
  - Añadir índice parcial `(tenant_id, created_at) WHERE published_at IS NULL`.

### 3.4. Cambios de Esquema en `payments_db` (`payments-service`)
- **`payment_booking_locks`**:
  - Añadir `tenant_id UUID NOT NULL`.
  - Cambiar PK de `(booking_id)` a PK compuesta `(tenant_id, booking_id)`.
- **`payment_transactions`**:
  - Añadir `tenant_id UUID NOT NULL`.
  - Reemplazar `payment_transactions_idempotency_key_unique` por `UNIQUE (tenant_id, idempotency_key)` (`uq_payment_tenant_idempotency_key`).
  - Reemplazar `payment_transactions_provider_reference_unique` por `UNIQUE (tenant_id, provider_reference)` (`uq_payment_tenant_provider_ref`).
  - Reemplazar `uq_payment_approved_per_booking` por `CREATE UNIQUE INDEX uq_payment_tenant_approved_per_booking ON payment_transactions (tenant_id, booking_id) WHERE status = 'APPROVED'`.
  - Añadir índices `(tenant_id, booking_id)` y `(tenant_id, user_id)`.
- **`idempotency_records`**:
  - Añadir `tenant_id UUID NOT NULL`.
  - Cambiar PK de `(idempotency_key)` a PK compuesta `(tenant_id, idempotency_key)`.
- **`outbox_messages`**:
  - Añadir `tenant_id UUID NOT NULL`.
  - Añadir índice `(tenant_id, published_at, created_at)` (`idx_payments_outbox_tenant_unpublished`).

### 3.5. Plantilla Normativa SQL de PostgreSQL RLS
Aplicada mediante migración en cada base PostgreSQL (`if (DB::connection()->getDriverName() === 'pgsql')`) sobre **todas** las tablas listadas en §3.1–§3.4:

```sql
ALTER TABLE <table_name> ENABLE ROW LEVEL SECURITY;
ALTER TABLE <table_name> FORCE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS tenant_isolation_policy ON <table_name>;
CREATE POLICY tenant_isolation_policy ON <table_name>
    AS PERMISSIVE
    FOR ALL
    TO PUBLIC
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)
    WITH CHECK (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);
```

Comportamiento verificado de esta política:
- Si `app.current_tenant_id` no fue establecido o está vacío: `NULLIF(..., '')` devuelve `NULL`, la comparación `tenant_id = NULL` evalúa a `UNKNOWN` (falso): **0 filas retornadas en `SELECT`/`UPDATE`/`DELETE`** y **error `SQLSTATE 42501` en `INSERT`/`UPDATE`**.
- Al usar `SET LOCAL app.current_tenant_id = '<uuid>'` dentro de transacciones explícitas (`DB::transaction`), PostgreSQL restablece automáticamente la variable al concluir `COMMIT` o `ROLLBACK`, eliminando cualquier posibilidad de fuga entre conexiones reutilizadas en pool.

### 3.6. `TenantContext`, Eloquent Global Scope y Enlace con Transacciones
En los 4 microservicios (`events-service`, `availability-service`, `bookings-service`, `payments-service`), se crea el soporte en `app/Tenancy/`:
- `TenantContext`: servicio scoped por contenedor que almacena `?string $tenantId`, `?string $tenantSlug`, con métodos `set(string $tenantId, ?string $tenantSlug = null)`, `id(): string` (lanza `DomainException` 400 si no existe), `idOrNull(): ?string`, `slug(): ?string`, `clear(): void`, y `runAs(string $tenantId, callable $callback): mixed` (ejecuta dentro de `DB::transaction` aplicando `SET LOCAL app.current_tenant_id` y restaura el contexto anterior en `finally`).
- `BelongsToTenant` (trait aplicado a todos los modelos de negocio/soporte):
  - Registra global scope `TenantScope` añadiendo `where($model->qualifyColumn('tenant_id'), $context->id())` (garantiza aislamiento también cuando las pruebas unitarias corren sobre SQLite en memoria).
  - En evento `creating`: inyecta automáticamente `$model->tenant_id = $context->id()` si no fue provisto, o lanza `DomainException` si difiere del `TenantContext` activo.
- **Vinculación automática de `SET LOCAL` en PostgreSQL:**
  - En `AppServiceProvider::boot()`, registrar listener para `Illuminate\Database\Events\TransactionBeginning`: cuando el driver es `pgsql` y `TenantContext::idOrNull()` está definido, ejecutar `SELECT set_config('app.current_tenant_id', ?, true)` usando parámetros enlazados (evitando inyección SQL).
  - Para consultas HTTP de solo lectura fuera de una transacción explícita (`GET /api/v1/events`, `GET /api/v1/events/{id}/seats`, etc.), `RequireTenantContextMiddleware` envuelve la solicitud en una transacción ligera o ejecuta `DB::transaction(...)` para lecturas/escrituras, garantizando que `SET LOCAL app.current_tenant_id` esté siempre activo durante todo el ciclo de vida de la consulta en PostgreSQL.

### 3.7. Funciones `SECURITY DEFINER` Acotadas para Schedulers y Métricas de Plataforma
Para evitar otorgar `BYPASSRLS` al rol de aplicación (`*_app`), cada migración RLS crea únicamente las funciones de solo lectura estrictamente necesarias, propiedad del rol propietario (`*_user`), con `SET search_path = public, pg_temp` y `GRANT EXECUTE TO <service>_app`:

#### A. Funciones de descubrimiento para Schedulers (`REQ-TNT-10`)
- `events_db`:
  - `public.list_pending_outbox_tenants() RETURNS TABLE(tenant_id uuid)` -> `SELECT DISTINCT o.tenant_id FROM public.outbox_messages o WHERE o.published_at IS NULL;`
  - `public.list_completable_event_tenants() RETURNS TABLE(tenant_id uuid)` -> `SELECT DISTINCT e.tenant_id FROM public.events e WHERE e.status = 'PUBLISHED' AND e.ends_at < NOW();`
- `availability_db`:
  - `public.list_purgeable_message_tenants(p_cutoff timestamptz) RETURNS TABLE(tenant_id uuid)` -> `SELECT DISTINCT pm.tenant_id FROM public.processed_messages pm WHERE pm.processed_at < p_cutoff;`
- `bookings_db`:
  - `public.list_expirable_booking_tenants() RETURNS TABLE(tenant_id uuid)` -> `SELECT DISTINCT b.tenant_id FROM public.bookings b WHERE b.status = 'PENDING' AND b.expires_at <= NOW();`
  - `public.list_pending_outbox_tenants() RETURNS TABLE(tenant_id uuid)`
  - `public.list_purgeable_message_tenants(p_cutoff timestamptz) RETURNS TABLE(tenant_id uuid)`
- `payments_db`:
  - `public.list_pending_outbox_tenants() RETURNS TABLE(tenant_id uuid)`

Cada scheduler obtiene la lista de `tenant_id` y luego invoca `$tenantContext->runAs($tenantId, fn () => ...)` en una transacción independiente donde RLS se aplica estrictamente.

#### B. Funciones de agregación de métricas para `SUPER_ADMIN` (`REQ-TNT-15`)
Invocadas exclusivamente por `GET /api/v1/internal/platform/metrics` (protegido por `X-Internal-Service-Token`). Devuelven **exclusivamente conteos y sumas agrupados por `tenant_id`**, sin exponer identificadores de usuario, correos, códigos de boleto, referencias de pago ni filas individuales (cero PII):
- `events_db`:
  - `public.platform_events_metrics(p_tenant_id uuid DEFAULT NULL) RETURNS TABLE(tenant_id uuid, status text, total bigint)`
    -> `SELECT e.tenant_id, e.status::text, COUNT(*)::bigint FROM public.events e WHERE (p_tenant_id IS NULL OR e.tenant_id = p_tenant_id) GROUP BY e.tenant_id, e.status;`
- `availability_db`:
  - `public.platform_seats_metrics(p_tenant_id uuid DEFAULT NULL) RETURNS TABLE(tenant_id uuid, status text, total bigint)`
    -> `SELECT s.tenant_id, s.status::text, COUNT(*)::bigint FROM public.seats s WHERE (p_tenant_id IS NULL OR s.tenant_id = p_tenant_id) GROUP BY s.tenant_id, s.status;`
- `bookings_db`:
  - `public.platform_bookings_metrics(p_tenant_id uuid DEFAULT NULL) RETURNS TABLE(tenant_id uuid, status text, total bigint)`
    -> `SELECT b.tenant_id, b.status::text, COUNT(*)::bigint FROM public.bookings b WHERE (p_tenant_id IS NULL OR b.tenant_id = p_tenant_id) GROUP BY b.tenant_id, b.status;`
  - `public.platform_tickets_metrics(p_tenant_id uuid DEFAULT NULL) RETURNS TABLE(tenant_id uuid, status text, total bigint)`
    -> `SELECT t.tenant_id, t.status::text, COUNT(*)::bigint FROM public.tickets t WHERE (p_tenant_id IS NULL OR t.tenant_id = p_tenant_id) GROUP BY t.tenant_id, t.status;`
- `payments_db`:
  - `public.platform_payments_metrics(p_tenant_id uuid DEFAULT NULL) RETURNS TABLE(tenant_id uuid, status text, currency text, total_count bigint, approved_amount_cents bigint)`
    -> `SELECT p.tenant_id, p.status::text, p.currency::text, COUNT(*)::bigint, COALESCE(SUM(CASE WHEN p.status = 'APPROVED' THEN p.amount_cents ELSE 0 END), 0)::bigint FROM public.payment_transactions p WHERE (p_tenant_id IS NULL OR p.tenant_id = p_tenant_id) GROUP BY p.tenant_id, p.status, p.currency;`

*Nota de compatibilidad SQLite (pruebas unitarias rápidas):* cuando el driver es `sqlite`, `InternalPlatformMetricsController` ejecuta las mismas consultas `GROUP BY` de solo lectura sin global scope `TenantScope`; en PostgreSQL (`pgsql`), se invocan obligatoriamente las funciones `SECURITY DEFINER` bajo el rol `*_app` (`NOSUPERUSER NOBYPASSRLS`), verificando que las tablas base permanecen protegidas por RLS.

---

## 4. Pipeline de Middleware Exacto

### 4.1. `api-gateway` (`services/api-gateway/bootstrap/app.php` y `routes/api.php`)
Orden de ejecución en rutas `/api/v1/*`:
```text
CorrelationIdMiddleware
  -> RequestLoggingMiddleware (actualizado con tenant_id / tenant_slug)
  -> ForceJsonResponseMiddleware
  -> BlockInternalRoutesMiddleware (alias: block.internal)
  -> ResolveTenantMiddleware (alias: tenant.resolve)
  -> SimulatedBearerAuthMiddleware (alias: simulated.auth)
  -> [EnsureCustomerRoleMiddleware (alias: role.customer) en POST /bookings, POST /bookings/{id}/cancel, POST /payments]
  -> Controller (AuthController | TenantController | PlatformTenantController | PlatformMetricsController | ProxyController)
```
*Nota de orden:* `BlockInternalRoutesMiddleware` se ejecuta antes de `ResolveTenantMiddleware` para que cualquier acceso externo a `/api/v1/internal/*` responda siempre `403 Forbidden` incluso sin encabezado `X-Tenant-Slug` (`REQ-COM-01`). Asimismo, `EnsureCustomerRoleMiddleware` (o la guarda integrada en `SimulatedBearerAuthMiddleware`) rechaza con `403 role-forbidden-purchase` cualquier intento de compra de `ADMIN` o `SUPER_ADMIN` antes de invocar a `ProxyController`.

### 4.2. Microservicios Downstream (`events`, `availability`, `bookings`, `payments`)
Aliases registrados en `bootstrap/app.php`:
- `'tenant.context' => RequireTenantContextMiddleware::class` (en los 4 servicios)
- `'role.customer' => RequireCustomerRoleMiddleware::class` (en `bookings-service` y `payments-service`)
- `'role.admin' => RequireAdminRoleMiddleware::class` (en `events-service` y `bookings-service`)

Orden de ejecución en rutas de negocio e internas de tenant (`/api/v1/*` excepto `/api/v1/internal/platform/metrics`):
```text
CorrelationIdMiddleware
  -> RequestLoggingMiddleware (incluye tenant_id)
  -> ForceJsonResponseMiddleware
  -> [ValidateInternalServiceTokenMiddleware ('internal.token') en /api/v1/internal/*]
  -> RequireTenantContextMiddleware ('tenant.context') en TODO /api/v1/* de negocio/tenant
  -> [RequireUserContextMiddleware ('user.context') en rutas protegidas]
  -> [RequireCustomerRoleMiddleware ('role.customer') en POST /bookings, POST /bookings/{id}/cancel, POST /payments]
  -> [RequireAdminRoleMiddleware ('role.admin') en /api/v1/admin/* y mutaciones /api/v1/events*]
  -> [IdempotencyKeyMiddleware ('idempotency') en POST /bookings y POST /payments]
  -> [EnsureResourceOwnerMiddleware ('resource.owner') en lecturas/cancelaciones de recurso]
  -> Controller -> ProblemDetailsRenderer (RFC 7807)
```

Orden de ejecución exclusivo para el endpoint de agregación de plataforma (`GET /api/v1/internal/platform/metrics`):
```text
CorrelationIdMiddleware
  -> RequestLoggingMiddleware
  -> ForceJsonResponseMiddleware
  -> ValidateInternalServiceTokenMiddleware ('internal.token')
  -> InternalPlatformMetricsController (invoca únicamente funciones SECURITY DEFINER de §3.7.B)
```
*Nota de seguridad:* En rutas internas (`/api/v1/internal/*`), `internal.token` se evalúa siempre primero para rechazar llamadas no autenticadas con `403 Forbidden`. En mutaciones de compra, `role.customer` se ejecuta antes de `idempotency` y `resource.owner` para garantizar que un `ADMIN` o `SUPER_ADMIN` jamás adquiera locks de idempotencia ni ejecute consultas de dominio (`403 role-forbidden-purchase`).

### 4.3. Consumidores RabbitMQ (`availability-worker` y `bookings-worker`)
Pipeline en `AvailabilityMessageHandler` y `BookingsMessageHandler`:
```text
RetryAndDlqMiddleware (envuelve todo el procesamiento)
  -> ValidateEventEnvelopeMiddleware (valida message_id, tenant_id, event_type, occurred_at, correlation_id, producer, payload)
  -> TenantConsumerContextMiddleware (setea TenantContext, abre DB::transaction con SET LOCAL app.current_tenant_id, limpia en finally)
  -> RabbitMqDeduplicationMiddleware (inserta (tenant_id, message_id) en processed_messages dentro de la misma transacción)
  -> Domain Handler (SeatAvailabilityService / BookingService)
```

---

## 5. Concurrencia, Idempotencia y Migración de Claves Redis

### 5.1. Tabla de Migración de Claves Redis

| Componente y archivo real | Clave actual | Clave multitenant | TTL |
|---|---|---|---|
| `api-gateway`: `TenantRegistryService` *(nuevo)* | — | `gateway:tenants:slug:{slug}`, `gateway:tenants:id:{tenant_id}`, `gateway:tenants:index` | Persistente |
| `api-gateway`: `AuthService.php` & `DatabaseSeeder.php` | `gateway:user:{email}` | `gateway:tenant:{tenant_id}:user:{email}` | Persistente / 10 años |
| `api-gateway`: `AuthService.php` | `gateway:token:{sha256}` | `gateway:tenant:{tenant_id}:token:{sha256}` + `gateway:token-owner:{sha256}` | `3600s` |
| `events-service`: `EventService.php` | `events:catalog:version` | `events:tenant:{tenant_id}:catalog:version` | Persistente |
| `events-service`: `EventService.php` | `events:catalog:v{v}:{sha1}` | `events:tenant:{tenant_id}:catalog:v{v}:{sha1}` | `60s` |
| `availability-service`: `RedisSeatLockManager.php` | `lock:seat:{seatId}` | `seat:lock:{tenant_id}:{seat_id}` | `5s` |
| `payments-service`: `PaymentService.php` | `lock:payment:booking:{bookingId}` | `payment:lock:{tenant_id}:{booking_id}` | `10s` (normalizado según `REQ-CON-03`) |
| `bookings-service` y `payments-service`: `IdempotencyKeyMiddleware.php` | `idempotency:{app.name}:{key}` | `idempotency:{app.name}:tenant:{tenant_id}:{key}` | `24h` |

### 5.2. Cambios Específicos de Concurrencia
1. **`availability-service/app/Concurrency/RedisSeatLockManager.php`:**
   - Firma `acquire(string $tenantId, array $sortedSeatIds): array` usando `$key = "seat:lock:{$tenantId}:{$seatId}"`. Se conserva el script Lua atómico de liberación y la degradación segura a PostgreSQL si Redis no responde.
2. **`availability-service/app/Services/SeatAvailabilityService.php`:**
   - En `runWithLockTimeout`: dentro de `DB::transaction`, fijar `SELECT set_config('app.current_tenant_id', ?, true)` y `SET LOCAL lock_timeout = '3s'`.
   - En `reserve`, `confirm`, `release`, `initializeSeatsFromEvent`, `markEventCancelled`, `releaseReservedForBookingAsync`, `confirmReservedForBookingAsync`: incluir `tenant_id` explícitamente en los predicados `WHERE` e `INSERT` (`insertOrIgnore` en `initializeSeatsFromEvent` debe poblar `'tenant_id' => $tenantId`).
3. **`bookings-service` y `payments-service` (`IdempotencyKeyMiddleware.php`):**
   - Leer `$tenantId = app(TenantContext::class)->id()`.
   - Calcular `$hash = hash('sha256', $tenantId.'|'.$userId.'|'.$method.'|'.$path.'|'.json_encode($canonical(...)))`.
   - En PostgreSQL: `SELECT set_config('app.current_tenant_id', ?, true)`, `SET LOCAL lock_timeout = '3s'` y `SELECT pg_advisory_xact_lock(hashtextextended(?, 0))` pasando `[$tenantId.'|'.$key]`.
   - Consultar y persistir en `IdempotencyRecord` con `['tenant_id' => $tenantId, 'idempotency_key' => $key]`.
4. **`payments-service/app/Services/PaymentService.php`:**
   - Lock Redis: `Cache::lock("payment:lock:{$tenantId}:{$bookingId}", 10)`.
   - Lock de fila PostgreSQL: `DB::table('payment_booking_locks')->insertOrIgnore(['tenant_id' => $tenantId, 'booking_id' => $bookingId])` seguido de `->where('tenant_id', $tenantId)->where('booking_id', $bookingId)->lockForUpdate()->first()`.
   - Propaga `$tenantId` hacia `HttpBookingClient::find($bookingId, $tenantId, $correlationId)`.
5. **`bookings-service/app/Clients/HttpAvailabilityClient.php` y `payments-service/app/Clients/HttpBookingClient.php`:**
   - Inyectar `X-Tenant-Id` en `internalHeaders(...)` (tomándolo del `TenantContext` activo o parámetro explícito) junto con `X-Internal-Service-Token` y `X-Correlation-Id`.

---

## 6. Mensajería RabbitMQ (Sobre v2), Outbox, Workers, Schedulers y Firma QR

### 6.1. Sobre Canónico de Eventos RabbitMQ v2
Se actualiza `OutboxMessage::toEnvelope()` en `events-service`, `bookings-service` y `payments-service`:
```json
{
  "message_id": "uuid",
  "tenant_id": "uuid",
  "event_type": "booking.confirmed",
  "occurred_at": "2026-12-04T16:10:00Z",
  "correlation_id": "uuid",
  "producer": "bookings-service",
  "payload": {
    "booking_id": "uuid",
    "event_id": "uuid",
    "user_id": "uuid",
    "seat_ids": ["uuid"],
    "confirmed_at": "2026-12-04T16:10:00Z"
  }
}
```
La topología de `docker/rabbitmq/definitions.json` (`ticketing.events`, `ticketing.dlx`, colas `availability.events.q`, `availability.bookings.q`, `bookings.payments.q`, `bookings.events.q` y sus `*.dlq`) permanece sin cambios: los mensajes de todos los tenants fluyen por las colas compartidas portando su `tenant_id` validado y aislado en cada transacción consumidora.

### 6.2. `OutboxRelayService` y Schedulers
- **`OutboxRelayService::dispatchPending(int $limit = 100)`** (en `events-service`, `bookings-service`, `payments-service`):
  - Si `TenantContext` está activo (dispatch eager post-HTTP): despacha solo filas `published_at IS NULL` del tenant actual.
  - Si se invoca desde scheduler CLI sin tenant activo (`*:dispatch-outbox`): llama a `public.list_pending_outbox_tenants()` (o `SELECT DISTINCT tenant_id` en SQLite) e itera cada `tenant_id` con `$tenantContext->runAs($tenantId, ...)` manteniendo `publisher confirms` y actualizando `published_at` únicamente tras confirmación del broker.
- **`events:complete-past`**: descubre tenants vía `public.list_completable_event_tenants()`, ejecuta `EventService::completePastEvents()` dentro de `runAs($tenantId, ...)` e invalida únicamente `events:tenant:{tenant_id}:catalog:version`.
- **`bookings:expire`**: descubre tenants vía `public.list_expirable_booking_tenants()`, ejecuta `BookingService::expireOverdueBookings(100)` dentro de `runAs($tenantId, ...)` manteniendo `FOR UPDATE SKIP LOCKED LIMIT 100`, marcando `EXPIRED` y registrando `outbox_messages` con ese `tenant_id`.
- **`availability:purge-processed-messages` y `bookings:purge-processed-messages`**: descubren tenants vía `public.list_purgeable_message_tenants($cutoff)` y purgan filas mayores a 7 días por tenant dentro de `runAs($tenantId, ...)`.

### 6.3. Firma HMAC-SHA256 de Código QR Vinculada al Tenant
En `services/bookings-service/app/Services/TicketGeneratorService.php` (y en `DemoDataset::ticketRow()`):
- Formato de `qr_payload` (6 segmentos separados por `|`):
  ```text
  {tenant_id}|{ticket_code}|{event_id}|{seat_id}|{issued_at}|{hmac_sha256}
  ```
- Construcción:
  ```php
  $rawData = implode('|', [$booking->tenant_id, $code, $booking->event_id, $item->seat_id, $issuedAt->toIso8601String()]);
  $hmac = hash_hmac('sha256', $rawData, $secret);
  $qrPayload = "{$rawData}|{$hmac}";
  ```
- Verificación:
  ```php
  public static function verifyQrPayloadSignature(string $qrPayload, string $expectedTenantId): bool
  ```
  Valida `count($parts) === 6`, compara en tiempo constante `hash_equals($expectedTenantId, $parts[0])` y verifica `hash_equals($expectedHmac, $hmac)`.

---

## 7. Diagramas de Secuencia

### 7.1. Resolución de Tenant, Autenticación y Prevención de `tenant_mismatch`

```mermaid
sequenceDiagram
    actor Client as Cliente / Frontend
    participant GW as api-gateway
    participant RED as Redis (Tenants & Auth)
    participant EVT as events-service
    participant PG as PostgreSQL (events_db / RLS)

    Client->>GW: POST /api/v1/auth/login (X-Tenant-Slug: luna-live)
    GW->>GW: ResolveTenantMiddleware elimina X-Tenant-Id entrante
    GW->>RED: GET gateway:tenants:slug:luna-live
    RED-->>GW: Tenant ACTIVE (id=T_LUNA)
    GW->>RED: GET gateway:tenant:T_LUNA:user:admin@luna-live.test
    RED-->>GW: User record + hash
    GW->>RED: SET gateway:tenant:T_LUNA:token:{sha256} + token-owner
    GW-->>Client: 200 OK (token T_LUNA_TOKEN, user con tenant_id y tenant_slug)

    Note over Client,GW: Intento cruzado con token de luna-live hacia arena-pro
    Client->>GW: POST /api/v1/events (X-Tenant-Slug: arena-pro, Bearer T_LUNA_TOKEN)
    GW->>RED: GET gateway:tenants:slug:arena-pro -> T_ARENA (ACTIVE)
    GW->>RED: GET gateway:token-owner:{sha256} -> tenant_id=T_LUNA
    GW-->>Client: 403 Forbidden (RFC 7807: tenant-mismatch)

    Note over Client,PG: Consulta legítima dentro de luna-live
    Client->>GW: GET /api/v1/events (X-Tenant-Slug: luna-live)
    GW->>EVT: GET /api/v1/events (X-Tenant-Id: T_LUNA, X-Tenant-Slug: luna-live)
    EVT->>EVT: RequireTenantContextMiddleware fija TenantContext(T_LUNA)
    EVT->>PG: BEGIN; SET LOCAL app.current_tenant_id = 'T_LUNA'; SELECT * FROM events...
    PG-->>EVT: Solo eventos de T_LUNA (RLS aplicado)
    EVT-->>Client: 200 OK
```

### 7.2. Flujo de Reserva, Pago Simulado, Confirmación Asíncrona y QR bajo Multitenancy

```mermaid
sequenceDiagram
    actor User as Usuario (luna-live)
    participant GW as api-gateway
    participant BKG as bookings-service
    participant AVL as availability-service
    participant PAY as payments-service
    participant RMQ as RabbitMQ (ticketing.events)

    User->>GW: POST /api/v1/bookings (X-Tenant-Slug: luna-live, Idempotency-Key)
    GW->>BKG: POST /api/v1/bookings (X-Tenant-Id: T_LUNA, X-User-Id, Idempotency-Key)
    BKG->>BKG: IdempotencyKeyMiddleware (SET LOCAL tenant + advisory lock T_LUNA|key)
    BKG->>AVL: POST /api/v1/internal/seats/reserve (X-Internal-Service-Token, X-Tenant-Id: T_LUNA)
    AVL->>AVL: Redis lock seat:lock:T_LUNA:{seat_id} + SET LOCAL tenant + SELECT FOR UPDATE
    AVL-->>BKG: 200 OK (asientos RESERVED en T_LUNA)
    BKG->>BKG: Persistir booking/items/outbox(tenant_id=T_LUNA)
    BKG-->>User: 201 Created

    User->>GW: POST /api/v1/payments (X-Tenant-Slug: luna-live, Idempotency-Key)
    GW->>PAY: POST /api/v1/payments (X-Tenant-Id: T_LUNA, X-User-Id, Idempotency-Key)
    PAY->>PAY: Redis lock payment:lock:T_LUNA:{booking_id} + payment_booking_locks(T_LUNA, booking_id)
    PAY->>BKG: GET /api/v1/internal/bookings/{id} (X-Internal-Service-Token, X-Tenant-Id: T_LUNA)
    BKG-->>PAY: 200 OK (reserva de T_LUNA)
    PAY->>RMQ: publish payment.approved (sobre v2 con tenant_id=T_LUNA)
    PAY-->>User: 201 Created (APPROVED)

    RMQ->>BKG: consume payment.approved (ValidateEnvelope -> TenantConsumerContext(T_LUNA) -> Dedup)
    BKG->>AVL: POST /api/v1/internal/seats/confirm (X-Internal-Service-Token, X-Tenant-Id: T_LUNA)
    AVL-->>BKG: 200 OK (SOLD)
    BKG->>BKG: Booking CONFIRMED + Ticket QR firmado con T_LUNA|code|event|seat|ts|hmac
    BKG->>RMQ: publish booking.confirmed & ticket.issued (tenant_id=T_LUNA)
    BKG->>BKG: finally -> TenantContext::clear()
```

### 7.3. Monitoreo Global `SUPER_ADMIN` (Fan-Out RLS-Safe) y Bloqueo de Compra por Rol

```mermaid
sequenceDiagram
    actor SA as SUPER_ADMIN
    actor ADM as ADMIN (luna-live)
    participant GW as api-gateway
    participant EVT as events-service
    participant AVL as availability-service
    participant BKG as bookings-service
    participant PAY as payments-service

    Note over SA,PAY: Monitoreo global sin PII ni bypass RLS
    SA->>GW: GET /api/v1/platform/metrics/overview (Bearer SA_TOKEN)
    GW->>GW: SimulatedBearerAuthMiddleware verifica role === SUPER_ADMIN
    par Fan-out interno con X-Internal-Service-Token
        GW->>EVT: GET /api/v1/internal/platform/metrics
        EVT-->>GW: platform_events_metrics() (GROUP BY tenant_id, status)
    and
        GW->>AVL: GET /api/v1/internal/platform/metrics
        AVL-->>GW: platform_seats_metrics() (GROUP BY tenant_id, status)
    and
        GW->>BKG: GET /api/v1/internal/platform/metrics
        BKG-->>GW: platform_bookings_metrics() + platform_tickets_metrics()
    and
        GW->>PAY: GET /api/v1/internal/platform/metrics
        PAY-->>GW: platform_payments_metrics() (counts + approved revenue/currency)
    end
    GW-->>SA: 200 OK (summary global + desglose por tenant sin PII)

    Note over ADM,BKG: Prohibición de compra con defensa en profundidad
    ADM->>GW: POST /api/v1/bookings (X-Tenant-Slug: luna-live, Bearer ADMIN_TOKEN)
    GW->>GW: EnsureCustomerRoleMiddleware detecta role=ADMIN !== USER
    GW-->>ADM: 403 Forbidden (RFC 7807: role-forbidden-purchase)
    Note over BKG: Si llegara directo al servicio, RequireCustomerRoleMiddleware también responde 403 role-forbidden-purchase
```

---

## 8. Manejo Centralizado de Errores (RFC 7807)

Todos los errores multitenant utilizan `ProblemDetailsRenderer` (`Content-Type: application/problem+json`) con `correlation_id`:

| Código HTTP | `type` | `title` | Ejemplo de `detail` |
|---|---|---|---|
| `400` | `https://ticketing.local/errors/tenant-required` | `Tenant Required` | `Se requiere especificar un inquilino válido mediante X-Tenant-Slug o subdominio.` |
| `400` | `https://ticketing.local/errors/tenant-header-conflict` | `Tenant Header Conflict` | `El subdominio del host y el encabezado X-Tenant-Slug no coinciden.` |
| `403` | `https://ticketing.local/errors/tenant-suspended` | `Tenant Suspended` | `El inquilino solicitado se encuentra suspendido.` |
| `403` | `https://ticketing.local/errors/tenant-mismatch` | `Tenant Mismatch` | `El token de autenticación no pertenece al inquilino solicitado.` |
| `403` | `https://ticketing.local/errors/role-forbidden-purchase` | `Role Forbidden Purchase` | `Las cuentas con rol ADMIN o SUPER_ADMIN no tienen permiso para comprar, reservar ni pagar entradas.` |
| `403` | `https://ticketing.local/errors/role-forbidden` | `Role Forbidden` | `El rol autenticado no tiene permiso para acceder a este recurso administrativo o de plataforma.` |
| `404` | `https://ticketing.local/errors/tenant-not-found` | `Tenant Not Found` | `El inquilino solicitado no existe.` |

Ejemplo de respuesta `403 Forbidden`:
```json
{
  "type": "https://ticketing.local/errors/tenant-mismatch",
  "title": "Tenant Mismatch",
  "status": 403,
  "detail": "El token de autenticación no pertenece al inquilino solicitado.",
  "instance": "/api/v1/bookings",
  "correlation_id": "7f3a1c2d-9b4e-4d1a-8f5b-2c3d4e5f6a7b"
}
```

---

## 9. Integración Frontend (`frontend/` — Next.js 16 App Router)

### 9.1. Arquitectura de Rutas, Resolución de Tenant y Separación Estricta por Rol
Se adapta la estructura actual de `frontend/src/app/` separando tres espacios de trabajo exclusivos según rol:
- **`/` (`src/app/(public)/page.tsx` o `src/app/page.tsx`)**: Selector inicial de tenants activos consumiendo `GET /api/v1/tenants` (tarjetas para `Luna Live Entertainment` -> `/t/luna-live` y `Arena Pro Deportes & Shows` -> `/t/arena-pro`) más acceso discreto a la consola de plataforma (`/platform/ingresar`).
- **`/t/[tenantSlug]/...`** (Espacio cliente `USER` + acceso público):
  - `/t/[tenantSlug]` (portada del tenant)
  - `/t/[tenantSlug]/eventos` y `/t/[tenantSlug]/eventos/[id]` (mapa de asientos y reserva — bloqueado/redirigido para `ADMIN` y `SUPER_ADMIN`)
  - `/t/[tenantSlug]/ingresar` y `/t/[tenantSlug]/registro`
  - `/t/[tenantSlug]/mis-reservas`, `/t/[tenantSlug]/reservas/[id]` y `/t/[tenantSlug]/reservas/[id]/entradas` (exclusivos de `USER`)
- **`/t/[tenantSlug]/admin/...`** (Espacio organizador `ADMIN`, exclusivamente para `role === "ADMIN"` del tenant activo):
  - `/t/[tenantSlug]/admin` (resumen del panel de gestión)
  - `/t/[tenantSlug]/admin/eventos`, `/t/[tenantSlug]/admin/eventos/nuevo`
  - `/t/[tenantSlug]/admin/eventos/[id]` (edición/publicación + pestaña/sección **«Boletos vendidos»** consumiendo `GET /api/v1/admin/events/{eventId}/tickets` con `ticket_code`, asiento, estado de reserva, comprador, `issued_at` y `status`)
  - `/t/[tenantSlug]/admin/ventas` (tabla paginada y filtrable por evento, estado y rango de fechas consumiendo `GET /api/v1/admin/bookings` con comprador, resumen de evento/asientos, estado, monto total y fecha)
- **`/platform/...`** (Consola de monitoreo global `SUPER_ADMIN`, exclusivamente para `role === "SUPER_ADMIN"`):
  - `/platform/ingresar` (autenticación vía `POST /api/v1/platform/auth/login`)
  - `/platform` (tarjetas KPI globales, tabla en vivo de todos los tenants con estado/eventos/reservas/boletos/ingresos desde `GET /api/v1/platform/metrics/overview` y acciones para crear, suspender y reactivar tenants vía `POST/PATCH /api/v1/platform/tenants*`)
  - `/platform/tenants/[tenantId]` (vista de detalle por tenant desde `GET /api/v1/platform/tenants/{tenantId}/metrics` con desglose completo por estado de eventos, asientos, reservas, boletos y pagos/ingresos por moneda, además del control activar/suspender)
- **Guardas de ruta y layouts por rol (Frontend):**
  - `CustomerRouteGuard` / `PublicShell`: si el usuario autenticado en el tenant tiene `role === "ADMIN"`, ocultar botones de compra, carrito/selección de asientos y «Mis reservas»/«Mis entradas», y redirigir automáticamente a `/t/[tenantSlug]/admin` al navegar a rutas de compra (`/eventos/[id]`, `/mis-reservas`, `/reservas/*`). Si existe sesión activa de `SUPER_ADMIN`, redirigir a `/platform`.
  - `AdminRouteGuard` / `AdminShell` (`src/features/admin/shell.tsx`): permite únicamente `role === "ADMIN"` con `user.tenant_slug === tenantSlug`; expone navegación exclusivamente hacia «Eventos» y «Ventas» (sin enlaces a checkout ni compra). Redirige `USER` a `/t/[tenantSlug]/eventos` y `SUPER_ADMIN` a `/platform`.
  - `PlatformRouteGuard` / `PlatformShell` (`src/features/platform/shell.tsx`): permite únicamente `role === "SUPER_ADMIN"` autenticado en sesión de plataforma; no contiene vistas de compra ni edición de eventos de tenant. Redirige a `/platform/ingresar` si no está autenticado.
- **Resolución opcional por subdominio (`frontend/src/proxy.ts` o `middleware.ts`):** Si la solicitud llega por `{slug}.localhost:4200`, reescribe internamente la ruta hacia `/t/{slug}{pathname}` (excluyendo `/platform*`) para demostrar soporte tanto por prefijo de ruta como por subdominio.
- **`frontend/next.config.ts`:** Conserva el rewrite `/api/v1/:path*` -> `${API_GATEWAY_URL}/api/v1/:path*` preservando los encabezados `X-Tenant-Slug`, `Authorization`, `Idempotency-Key` y `X-Correlation-Id`.

### 9.2. Estado Cliente, Sesiones e Idempotencia Aislada
- **`src/lib/models.ts`:**
  - Añadir interfaces `Tenant`, `AdminBookingSummary`, `AdminEventTicket`, `PlatformMetricsOverview` y `TenantMetricsDetail`.
  - Extender `User` con `tenant_id: string | null`, `tenant_slug: string | null` y `role: "USER" | "ADMIN" | "SUPER_ADMIN"`.
- **`src/lib/tenant.ts` y `src/components/tenant-provider.tsx`:**
  - Almacena y expone el `tenantSlug` activo (resuelto desde parámetro de ruta `[tenantSlug]`) y metadatos del tenant (`GET /api/v1/tenants/{slug}`).
  - Al cambiar de tenant, navega hacia `/t/{newSlug}` y recarga estado sin arrastrar caché ni sesión del tenant previo.
- **`src/lib/session.ts`:**
  - Migrar clave de almacenamiento de tenant de `butaca.session.v1` a `butaca.session.v2.${tenantSlug}` parametrizada por tenant (`readSession(tenantSlug)`, `saveSession(tenantSlug, session)`), validando `saved.user.tenant_slug === tenantSlug` y `saved.user.role !== "SUPER_ADMIN"`.
  - Añadir almacenamiento independiente de plataforma `butaca.platform.session.v2` (`readPlatformSession()`, `savePlatformSession(session)`) reservado exclusivamente para `role === "SUPER_ADMIN"`, evitando mezclar credenciales de plataforma con sesiones de tenant.
- **`src/lib/api.ts`:**
  - Ampliar `ApiOptions` con `tenantSlug?: string | null` y `scope?: "tenant" | "platform"` (por defecto `"tenant"` usando `getActiveTenantSlug()`).
  - Inyectar automáticamente `X-Tenant-Slug` en toda petición tenant-scoped; omitirlo en rutas globales (`/tenants*`) y de plataforma (`/platform/*`).
  - Ante `403` con `problem?.type?.endsWith('/tenant-mismatch')`, limpiar la sesión del tenant actual y mostrar notificación clara invitando a iniciar sesión en el tenant activo; ante `role-forbidden-purchase`, mostrar mensaje explícito de restricción de rol.
- **`src/lib/intents.ts`:**
  - Particionar claves de intención por tenant: `butaca.booking:${tenantSlug}:${userId}:${eventId}` y `butaca.payment:${tenantSlug}:${bookingId}`.
- **Componentes UI:**
  - `src/components/public-shell.tsx` y `src/features/admin/shell.tsx`: mostrar badge/nombre del tenant activo y un **Tenant Switcher** compacto para alternar entre `luna-live` y `arena-pro`.
  - `src/features/auth/login.tsx`: mostrar credenciales rápidas de demostración correspondientes únicamente al tenant activo (`admin@luna-live.test`, `user1@luna-live.test` en `luna-live`; `admin@arena-pro.test`, `user1@arena-pro.test` en `arena-pro`); al autenticar un `ADMIN`, redirigir directamente a `/t/${tenantSlug}/admin`, y al autenticar un `USER`, a `/t/${tenantSlug}/eventos`.
  - `src/features/admin/sales-page.tsx` y pestaña `EventSoldTicketsTab` en `src/features/admin/event-detail.tsx`: implementar filtros (`event_id`, `status`, `from`, `to`), paginación y tabla de boletos vendidos del tenant.
  - `src/features/platform/dashboard.tsx` y `src/features/platform/tenant-detail.tsx`: implementar tarjetas KPI globales, tabla multi-tenant en vivo, vista de detalle por tenant y modal/acciones de crear, suspender y activar tenants.

---

## 10. Estrategia de Seeders, OpenAPI/Swagger y Plan de Verificación

### 10.1. Seeders Reproducibles Multitenant
Se extiende el mecanismo existente de fixtures sincronizados (`scripts/sync-demo-seed-data.mjs` + `database/seeders/data/ticketing-demo.json` + `database/seeders/Support/DemoDataset.php` + `scripts/seed-demo.ps1`):
- **`api-gateway/config/gateway.php` y `DatabaseSeeder.php`:**
  - Siembra los 2 tenants activos (`luna-live`, `arena-pro`), sus usuarios dedicados (`admin@luna-live.test`, `user1@luna-live.test`, `user2@luna-live.test`, `admin@arena-pro.test`, `user1@arena-pro.test`, `user2@arena-pro.test`) y `superadmin@platform.local` (`SUPER_ADMIN`).
- **`ticketing-demo.json` y `DemoDataset.php`:**
  - Añade sección `tenants` y propiedad `tenant_key` (`luna-live` | `arena-pro`) a cada organizador, evento, reserva, pago, ticket, recibo de idempotencia y mensaje outbox.
  - Cada seeder (`EventsDemoSeeder`, `AvailabilityDemoSeeder`, `BookingsDemoSeeder`, `PaymentsDemoSeeder`) inserta datos iterando por tenant dentro de `TenantContext::runAs($tenantId, ...)` para validar el cumplimiento de RLS incluso durante el seeding.
  - `DemoDataset::ticketRow()` genera el `qr_payload` de 6 segmentos con `tenant_id` y `DemoDataset::receipt()` incluye `tenant_id` en el `request_hash`.

### 10.2. Documentación OpenAPI / Swagger
- Actualizar `app/OpenApi/ApiSpec.php` en los 5 servicios y `scripts/generate-api-contracts.mjs` para:
  - Declarar el parámetro de encabezado `X-Tenant-Slug` en todos los endpoints de negocio, administración de tenant y autenticación.
  - Documentar `/api/v1/tenants`, `/api/v1/tenants/{slug}`, `/api/v1/admin/bookings`, `/api/v1/admin/events/{eventId}/tickets`, `/api/v1/platform/auth/login`, `/api/v1/platform/tenants`, `/api/v1/platform/tenants/{tenantId}`, `/api/v1/platform/metrics/overview` y `/api/v1/platform/tenants/{tenantId}/metrics`.
  - Documentar los campos `tenant_id` y `tenant_slug` en los esquemas de respuesta `AuthUser`, `Event`, `Booking`, `Payment`, `Ticket` y los errores RFC 7807 multitenant y de roles (`role-forbidden-purchase`, `role-forbidden`).

### 10.3. Plan de Verificación Automatizada
1. **Pruebas PHPUnit por microservicio (PostgreSQL real `*_test` con rol `*_app` `NOSUPERUSER NOBYPASSRLS`):**
   - `api-gateway`: resolución por `X-Tenant-Slug` y subdominio, stripping de `X-Tenant-Id` malicioso, `400`/`403`/`404`, `tenant-mismatch`, rechazo `403 role-forbidden-purchase` para `ADMIN` y `SUPER_ADMIN` en `POST /bookings`, `POST /bookings/{id}/cancel` y `POST /payments`, rechazo `403 role-forbidden` para `USER` en `/admin/*` y `/platform/*` y para `ADMIN` en `/platform/*`, gestión de tenants y fan-out de `GET /api/v1/platform/metrics/overview` y `GET /api/v1/platform/tenants/{tenantId}/metrics`.
   - `events-service`: aislamiento CRUD y caché Redis (`events:tenant:{id}:catalog:version`), invalidación sin impacto cruzado, `events:complete-past` y `events:dispatch-outbox` por tenant, `GET /api/v1/internal/platform/metrics` con `platform_events_metrics()` sin PII, `RequireAdminRoleMiddleware` y prueba directa de RLS.
   - `availability-service`: aislamiento de `seats` y `summary`, reserva/confirmación/liberación interna con `X-Tenant-Id`, lock Redis `seat:lock:{tenant_id}:{seat_id}`, consumidor RabbitMQ (sobre v2, DLQ sin `tenant_id`, limpieza de `TenantContext` entre mensajes consecutivos), `GET /api/v1/internal/platform/metrics` con `platform_seats_metrics()` y prueba directa de RLS.
   - `bookings-service`: aislamiento de reservas/entradas, `GET /api/v1/admin/bookings` (filtros `event_id`, `status`, `from`, `to` y paginación) y `GET /api/v1/admin/events/{eventId}/tickets` (y `404` sobre evento de otro tenant), `RequireCustomerRoleMiddleware` rechazando `ADMIN`/`SUPER_ADMIN` con `403 role-forbidden-purchase`, `RequireAdminRoleMiddleware` rechazando `USER`, misma `Idempotency-Key` simultánea en 2 tenants sin colisión, `bookings:expire` multi-tenant, `TicketGeneratorService::verifyQrPayloadSignature` rechazando `tenant_id` ajeno, `GET /api/v1/internal/platform/metrics` (`platform_bookings_metrics()` + `platform_tickets_metrics()`), consumidor RabbitMQ y prueba directa de RLS.
   - `payments-service`: aislamiento de transacciones, `RequireCustomerRoleMiddleware` rechazando `ADMIN`/`SUPER_ADMIN` con `403 role-forbidden-purchase`, `payment_booking_locks (tenant_id, booking_id)`, lock Redis `payment:lock:{tenant_id}:{booking_id}`, `HttpBookingClient` propagando `X-Tenant-Id`, misma `Idempotency-Key` entre tenants, `GET /api/v1/internal/platform/metrics` (`platform_payments_metrics()` con ingresos por moneda) y prueba directa de RLS.
2. **Pruebas de Concurrencia Real en Docker:**
   - Reejecutar contención de asiento único, reservas cruzadas multi-asiento (0 deadlocks), pagos concurrentes y lock timeout (`503` + `Retry-After`) con RLS activo y tráfico simultáneo en 2 tenants.
3. **Pruebas Frontend (Vitest y Playwright):**
   - Vitest: `api.test.ts` (inyección `X-Tenant-Slug`, omisión en `/platform/*`, manejo de `tenant-mismatch` y `role-forbidden-purchase`), `session.test.ts` (aislamiento `butaca.session.v2.<slug>` y `butaca.platform.session.v2`), `intents.test.ts`, `login.test.tsx`, guardas de rol (`ADMIN` redirigido fuera de rutas de compra, `SUPER_ADMIN` acotado a `/platform`), tabla de ventas/boletos de `ADMIN` y dashboard de `SUPER_ADMIN`.
   - Playwright (`frontend/e2e/flows.spec.ts`): recorrido E2E con `USER` comprando en `luna-live` y cambiando a `arena-pro` sin fuga de sesión; inicio de sesión como `ADMIN` de `luna-live` verificando redirección desde rutas de compra, visualización de `/t/luna-live/admin/ventas` y pestaña «Boletos vendidos» sin acceso a `arena-pro`; inicio de sesión como `SUPER_ADMIN` en `/platform` verificando KPIs globales, métricas de `luna-live` y `arena-pro`, drill-down de tenant y creación/suspensión/reactivación de un tenant.
