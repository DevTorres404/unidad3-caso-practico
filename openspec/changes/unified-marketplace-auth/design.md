# Diseño Técnico: `unified-marketplace-auth`

Este documento detalla la arquitectura técnica lista para implementación de `unified-marketplace-auth`, cumpliendo normativamente con `openspec/specs/tenant-isolation/spec.md` (`REQ-TNT-01` a `REQ-TNT-17`) y preservando la base multitenant con PostgreSQL RLS de `multitenant-support`.

---

## 1. Visión General y Preservación del Aislamiento

La evolución mantiene intactos los 4 microservicios (`events-service`, `availability-service`, `bookings-service`, `payments-service`), sus bases PostgreSQL independientes con RLS forzado bajo roles `*_app` (`NOSUPERUSER NOBYPASSRLS`), Redis 7, RabbitMQ 3.13 y el límite de exposición Docker (`api-gateway:8000` y `frontend:4200`).

El cambio introduce:
1. **Identidad unificada en `api-gateway`** (`AuthService`, `gateway:user:{email}`, `gateway:token:{sha256}`).
2. **Auto-resolución contextual de `tenant_id` en `api-gateway`** para que el comprador `USER` y el organizador `ADMIN` no dependan de enviar `X-Tenant-Slug` manualmente en cada operación.
3. **Lecturas transversales seguras bajo RLS** mediante 5 funciones PostgreSQL `SECURITY DEFINER` de solo lectura y sin PII, expuestas solo por `/api/v1/internal/marketplace/*` y agregadas por `MarketplaceController`.
4. **Frontend Next.js 16 unificado** con catálogo marketplace en `/`, login único `/ingresar`, rutas canónicas de primer nivel y aislamiento estricto de shells para `/admin/*` y `/platform/*`.

---

## 2. `AuthService` Unificado y Preservación de UUIDs Sembrados

### 2.1. Modelo de Usuarios y Claves Redis
Ubicación: `services/api-gateway/app/Services/AuthService.php` y `services/api-gateway/config/gateway.php`.

- **Claves Redis canónicas:**
  - Usuario: `gateway:user:{email}` (persistente, TTL 10 años para registros nuevos o `Cache::forever` para sembrados).
  - Token Bearer: `gateway:token:{sha256}` (TTL `config('gateway.token_ttl', 3600)`).
- **Estructura del registro de usuario:**
  ```json
  {
    "id": "uuid",
    "name": "string",
    "email": "string",
    "role": "USER | ADMIN | SUPER_ADMIN",
    "tenant_id": "uuid | null",
    "tenant_slug": "string | null",
    "password_hash": "bcrypt"
  }
  ```
- **Reglas por rol:**
  - `USER`: `tenant_id = null`, `tenant_slug = null`. El registro (`POST /api/v1/auth/register`) crea usuarios con `role = 'USER'`, `tenant_id = null`, `tenant_slug = null` usando `Cache::add("gateway:user:{$email}", ...)` (`409 email-already-registered` si existe).
  - `ADMIN`: `tenant_id` y `tenant_slug` fijos al tenant propietario. Al hacer login (`POST /api/v1/auth/login`), `AuthService` verifica en `TenantRegistryService::findById($record['tenant_id'])` que el tenant exista y tenga `status === 'ACTIVE'`; si está `SUSPENDED`, lanza `DomainException(403, 'https://ticketing.local/errors/tenant-suspended', 'Tenant Suspended')`.
  - `SUPER_ADMIN`: `tenant_id = null`, `tenant_slug = null`. Autentica en `POST /api/v1/auth/login` y mantiene `POST /api/v1/platform/auth/login` delegando a `AuthService::loginPlatform()` / `loginUnified()` (rechazando si el usuario encontrado no tiene rol `SUPER_ADMIN`).

### 2.2. Tabla de Usuarios Sembrados y UUIDs Deterministas Preservados
Es **crítico** conservar exactamente los UUIDs existentes de `services/api-gateway/config/gateway.php` para que las reservas, pagos y boletos sembrados en `bookings_db` y `payments_db` continúen coincidiendo con sus propietarios al iniciar sesión:

| Cuenta (email) | Rol | UUID determinista preservado | `tenant_id` | `tenant_slug` |
|---|---|---|---|---|
| `admin@luna-live.test` | `ADMIN` | `10000000-0000-4000-8000-000000000101` | `10000000-0000-4000-8000-000000000001` | `luna-live` |
| `user1@luna-live.test` | `USER` | `10000000-0000-4000-8000-000000000102` | `null` | `null` |
| `user2@luna-live.test` | `USER` | `10000000-0000-4000-8000-000000000103` | `null` | `null` |
| `admin@arena-pro.test` | `ADMIN` | `20000000-0000-4000-8000-000000000201` | `20000000-0000-4000-8000-000000000002` | `arena-pro` |
| `user1@arena-pro.test` | `USER` | `20000000-0000-4000-8000-000000000202` | `null` | `null` |
| `user2@arena-pro.test` | `USER` | `20000000-0000-4000-8000-000000000203` | `null` | `null` |
| `superadmin@platform.local` | `SUPER_ADMIN` | `90000000-0000-4000-8000-000000000001` | `null` | `null` |

*(Nota: la contraseña demo para todas las cuentas sembradas sigue siendo `password` conforme a la política de datos simulados).*

---

## 3. Pipeline de `ResolveTenantMiddleware` + `SimulatedBearerAuthMiddleware`

### 3.1. Orden del Pipeline en `api-gateway` (`routes/api.php`)
Para soportar que un `ADMIN` acceda a `/api/v1/admin/*` sin enviar `X-Tenant-Slug` (resolviendo su tenant desde el token) y al mismo tiempo mantener validación temprana de seguridad:

```text
CorrelationIdMiddleware
  -> RequestLoggingMiddleware
  -> ForceJsonResponseMiddleware
  -> BlockInternalRoutesMiddleware (block.internal)
  -> ResolveTenantMiddleware (tenant.resolve — lee token opcional vía AuthService cuando falta header/host)
  -> SimulatedBearerAuthMiddleware (simulated.auth)
  -> [EnsureCustomerRoleMiddleware (role.customer) en POST /bookings, POST /bookings/{id}/cancel, POST /payments]
  -> Controller (AuthController | TenantController | PlatformTenantController | PlatformMetricsController | MarketplaceController | ProxyController)
```

*Detalle clave:* `ResolveTenantMiddleware` inyecta `AuthService` (además de `TenantRegistryService`) únicamente para inspeccionar el Bearer token de forma no bloqueante (`resolveOptionalToken`) cuando no hay `X-Tenant-Slug` ni subdominio en rutas `/api/v1/admin/*` o mutaciones `/api/v1/events*`. Toda falla de token ausente/inválido sigue siendo responsabilidad de `SimulatedBearerAuthMiddleware` (`401 Unauthorized`).

### 3.2. Matriz de Resolución Opcional y Auto-Resolución

| Grupo de rutas | ¿Exige `X-Tenant-Slug` o subdominio? | Mecanismo de resolución cuando falta header/subdominio | Comportamiento si el cliente SÍ envía `X-Tenant-Slug` / subdominio | Errores posibles |
|---|---|---|---|---|
| `/api/health`, `/up`, `/api/docs*`, `/api/v1/tenants*`, `/api/v1/platform/*` | No | Exento (sin contexto de tenant) | Exento (`tenant-header-conflict` no aplica; plataforma ignora tenant) | `401`, `403 role-forbidden` (`platform/*`) |
| `POST /api/v1/auth/login`, `POST /api/v1/auth/register`, `GET /api/v1/auth/me` | No | Exento de tenant obligatorio; `login` valida estado `ACTIVE` si el usuario es `ADMIN` | Si se envía, se valida conflicto header vs host; no restringe `USER`/`SUPER_ADMIN` | `401`, `403 tenant-suspended`, `409`, `422` |
| `GET /api/v1/events` | No | **Modo Marketplace** (`MarketplaceController@events`): agrega eventos `PUBLISHED` de todos los tenants `ACTIVE` | Si envía `X-Tenant-Slug` / subdominio: valida tenant `ACTIVE` y reenvía a `events-service` bajo RLS | `400`, `403 tenant-suspended`, `404 tenant-not-found` |
| `GET /api/v1/users/{userId}/bookings` | No | **Modo Cross-Tenant** (`MarketplaceController@userBookings`): exige `USER` propietario y agrega reservas cross-tenant | Si envía `X-Tenant-Slug` / subdominio: reenvía a `bookings-service` acotado a ese tenant | `401`, `403`, `404` |
| `GET /api/v1/events/{eventId}` y `.../sections`, `.../seats`, `.../availability/summary` | No | **Auto-resolución por `event_id`**: consulta `GET /api/v1/internal/marketplace/events/{eventId}/tenant` en `events-service`; valida tenant `ACTIVE` e inyecta `X-Tenant-Id` | Valida tenant del header; `events-service` / `availability-service` bajo RLS devuelve `404` si el evento pertenece a otro tenant | `403 tenant-suspended`, `404` |
| `POST /api/v1/bookings` | No | **Auto-resolución por `body.event_id`**: consulta `events/{eventId}/tenant`; valida tenant `ACTIVE` e inyecta `X-Tenant-Id` | Valida tenant del header; si `event_id` no pertenece al tenant, `bookings-service` / `availability-service` falla (`404`/`422`) | `401`, `403 role-forbidden-purchase`, `403 tenant-suspended`, `404`, `422` |
| `GET /api/v1/bookings/{bookingId}*`, `POST /api/v1/bookings/{bookingId}/cancel`, `GET /api/v1/bookings/{bookingId}/payments` | No | **Auto-resolución por `booking_id`**: consulta `GET /api/v1/internal/marketplace/bookings/{bookingId}/tenant` en `bookings-service`; valida tenant `ACTIVE` e inyecta `X-Tenant-Id` | Valida tenant del header; `bookings-service` bajo RLS responde `404` si el booking no pertenece al tenant | `401`, `403`, `404` |
| `POST /api/v1/payments` | No | **Auto-resolución por `body.booking_id`**: consulta `bookings/{bookingId}/tenant`; valida tenant `ACTIVE` e inyecta `X-Tenant-Id` | Valida tenant del header; si el booking no existe en ese tenant, `404` | `401`, `403 role-forbidden-purchase`, `403 tenant-suspended`, `404`, `422` |
| `GET /api/v1/payments/{paymentId}`, `GET /api/v1/tickets/{ticketCode}` | No | **Auto-resolución por recurso** (`payments/{id}/tenant` o `tickets/{code}/tenant` en el servicio propietario) | Valida tenant del header; RLS retorna `404` si no pertenece | `401`, `403`, `404` |
| `/api/v1/admin/*` y mutaciones `POST`/`PUT`/`DELETE /api/v1/events*` | No (si el `ADMIN` tiene token válido) | **Auto-resolución desde token `ADMIN`**: usa `auth_user.tenant_id` y valida que el tenant siga `ACTIVE`; si no hay token válido pasa a `simulated.auth` (`401`) | Si el cliente envía `X-Tenant-Slug` distinto a `auth_user.tenant_slug` -> `403 tenant-mismatch` | `401`, `403 role-forbidden`, `403 tenant-mismatch`, `403 tenant-suspended` |

### 3.3. Reglas de `SimulatedBearerAuthMiddleware` por Rol
- **`USER` (`tenant_id === null`):**
  - Permitido en rutas públicas y protegidas de compra/consulta (`bookings`, `payments`, `tickets`, `users/{id}/bookings`, `auth/me`).
  - Nunca dispara `tenant_mismatch` por tener `tenant_id = null`.
  - Bloqueado con `403 role-forbidden` en `/api/v1/admin/*`, mutaciones `/api/v1/events*` y `/api/v1/platform/*`.
- **`ADMIN` (`tenant_id !== null`):**
  - Bloqueado con `403 role-forbidden-purchase` en `POST /api/v1/bookings`, `POST /api/v1/bookings/{id}/cancel`, `POST /api/v1/payments`.
  - Bloqueado con `403 role-forbidden` en `/api/v1/platform/*`.
  - Si `resolved_tenant_id !== user.tenant_id` (en cualquier ruta con tenant resuelto): responde `403 tenant-mismatch`.
- **`SUPER_ADMIN` (`tenant_id === null`):**
  - Permitido únicamente en `/api/v1/platform/*` y `GET /api/v1/auth/me`.
  - Bloqueado con `403 role-forbidden-purchase` en rutas de compra.
  - Bloqueado con `403 role-forbidden` en `/api/v1/admin/*` y mutaciones `/api/v1/events*`.
  - Bloqueado con `403 tenant-mismatch` en rutas operativas de un tenant (`GET /bookings/*`, `GET /users/*`, etc.).

---

## 4. Funciones PostgreSQL `SECURITY DEFINER` y Fallbacks SQLite

Cada función se crea mediante una nueva migración incremental en `events-service` y `bookings-service` (condicionada a `DB::connection()->getDriverName() === 'pgsql'`), propiedad del rol DDL (`events_user` / `bookings_user`), con `SET search_path = public, pg_temp`, `REVOKE ALL ... FROM PUBLIC` y `GRANT EXECUTE TO <service>_app` (`NOSUPERUSER NOBYPASSRLS`).

### 4.1. Funciones en `events_db` (`events-service`)

```sql
CREATE OR REPLACE FUNCTION public.marketplace_published_events(
    p_tenant_ids uuid[] DEFAULT NULL,
    p_category text DEFAULT NULL,
    p_search text DEFAULT NULL
)
RETURNS TABLE(
    id uuid,
    tenant_id uuid,
    organizer_id uuid,
    organizer_name text,
    title text,
    description text,
    image_url text,
    category text,
    venue_name text,
    venue_address text,
    starts_at timestamptz,
    ends_at timestamptz,
    status text,
    total_capacity bigint,
    created_at timestamptz,
    updated_at timestamptz
)
LANGUAGE sql
STABLE
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
    SELECT
        e.id,
        e.tenant_id,
        e.organizer_id,
        o.name::text AS organizer_name,
        e.title::text,
        e.description::text,
        e.image_url::text,
        e.category::text,
        e.venue_name::text,
        e.venue_address::text,
        e.starts_at,
        e.ends_at,
        e.status::text,
        COALESCE(SUM(s.rows_count * s.seats_per_row), 0)::bigint AS total_capacity,
        e.created_at,
        e.updated_at
    FROM public.events e
    INNER JOIN public.organizers o
        ON o.tenant_id = e.tenant_id AND o.id = e.organizer_id
    LEFT JOIN public.sections s
        ON s.tenant_id = e.tenant_id AND s.event_id = e.id
    WHERE e.status = 'PUBLISHED'
      AND (p_tenant_ids IS NULL OR e.tenant_id = ANY(p_tenant_ids))
      AND (p_category IS NULL OR LOWER(e.category) = LOWER(p_category))
      AND (
          p_search IS NULL
          OR e.title ILIKE '%' || p_search || '%'
          OR e.venue_name ILIKE '%' || p_search || '%'
          OR o.name ILIKE '%' || p_search || '%'
      )
    GROUP BY
        e.id, e.tenant_id, e.organizer_id, o.name, e.title, e.description,
        e.image_url, e.category, e.venue_name, e.venue_address,
        e.starts_at, e.ends_at, e.status, e.created_at, e.updated_at
    ORDER BY e.starts_at ASC, e.id ASC;
$$;
```

*Nota de privacidad (sin PII):* `marketplace_published_events` expone `organizer_name` para mostrar el nombre del organizador en catálogo, pero **omite deliberadamente** `organizers.contact_email`.

```sql
CREATE OR REPLACE FUNCTION public.marketplace_event_sections(p_event_id uuid)
RETURNS TABLE(
    id uuid,
    tenant_id uuid,
    event_id uuid,
    name text,
    category text,
    price_cents integer,
    currency text,
    rows_count integer,
    seats_per_row integer,
    capacity integer,
    created_at timestamptz,
    updated_at timestamptz
)
LANGUAGE sql
STABLE
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
    SELECT
        s.id,
        s.tenant_id,
        s.event_id,
        s.name::text,
        s.category::text,
        s.price_cents::integer,
        s.currency::text,
        s.rows_count::integer,
        s.seats_per_row::integer,
        (s.rows_count * s.seats_per_row)::integer AS capacity,
        s.created_at,
        s.updated_at
    FROM public.sections s
    INNER JOIN public.events e
        ON e.tenant_id = s.tenant_id AND e.id = s.event_id
    WHERE s.event_id = p_event_id
      AND e.status = 'PUBLISHED'
    ORDER BY s.price_cents DESC, s.name ASC;
$$;

CREATE OR REPLACE FUNCTION public.marketplace_event_tenant(p_event_id uuid)
RETURNS TABLE(
    event_id uuid,
    tenant_id uuid,
    status text
)
LANGUAGE sql
STABLE
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
    SELECT e.id AS event_id, e.tenant_id, e.status::text
    FROM public.events e
    WHERE e.id = p_event_id
    LIMIT 1;
$$;
```

### 4.2. Funciones en `bookings_db` (`bookings-service`)

```sql
CREATE OR REPLACE FUNCTION public.marketplace_user_bookings(p_user_id uuid)
RETURNS TABLE(
    id uuid,
    tenant_id uuid,
    user_id uuid,
    event_id uuid,
    status text,
    total_amount_cents integer,
    currency text,
    expires_at timestamptz,
    confirmed_at timestamptz,
    cancelled_at timestamptz,
    cancellation_reason text,
    items_json jsonb,
    created_at timestamptz,
    updated_at timestamptz
)
LANGUAGE sql
STABLE
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
    SELECT
        b.id,
        b.tenant_id,
        b.user_id,
        b.event_id,
        b.status::text,
        b.total_amount_cents::integer,
        b.currency::text,
        b.expires_at,
        b.confirmed_at,
        b.cancelled_at,
        b.cancellation_reason::text,
        COALESCE(
            (
                SELECT jsonb_agg(
                    jsonb_build_object(
                        'id', bi.id,
                        'seat_id', bi.seat_id,
                        'section_id', bi.section_id,
                        'section_name', bi.section_name,
                        'row_label', bi.row_label,
                        'seat_number', bi.seat_number,
                        'unit_price_cents', bi.unit_price_cents,
                        'is_active', bi.is_active
                    )
                    ORDER BY bi.row_label ASC, bi.seat_number ASC
                )
                FROM public.booking_items bi
                WHERE bi.tenant_id = b.tenant_id
                  AND bi.booking_id = b.id
            ),
            '[]'::jsonb
        ) AS items_json,
        b.created_at,
        b.updated_at
    FROM public.bookings b
    WHERE b.user_id = p_user_id
    ORDER BY b.created_at DESC, b.id DESC;
$$;

CREATE OR REPLACE FUNCTION public.marketplace_booking_owner_tenant(p_booking_id uuid)
RETURNS TABLE(
    booking_id uuid,
    tenant_id uuid,
    user_id uuid,
    status text
)
LANGUAGE sql
STABLE
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
    SELECT b.id AS booking_id, b.tenant_id, b.user_id, b.status::text
    FROM public.bookings b
    WHERE b.id = p_booking_id
    LIMIT 1;
$$;
```

*(Complementariamente, para soportar auto-resolución de `GET /api/v1/payments/{paymentId}` y `GET /api/v1/tickets/{ticketCode}` sin `X-Tenant-Slug`, `payments-service` y `bookings-service` pueden exponer funciones equivalentes acotadas `marketplace_payment_owner_tenant(uuid)` y `marketplace_ticket_owner_tenant(text)` devolviendo únicamente `(resource_id, tenant_id, user_id)` bajo el mismo patrón `SECURITY DEFINER` + `X-Internal-Service-Token`).*

### 4.3. Compatibilidad SQLite en Pruebas Unitarias
En `InternalMarketplaceController` (de `events-service` y `bookings-service`), cuando `DB::connection()->getDriverName() !== 'pgsql'` (pruebas unitarias rápidas en SQLite en memoria), el controlador ejecuta consultas equivalentes con `DB::table(...)` sin global scope `TenantScope` (preservando la misma forma de salida). En las pruebas contra PostgreSQL real (`*_test` con roles `*_app` `NOSUPERUSER NOBYPASSRLS`), se invocan obligatoriamente las funciones `SECURITY DEFINER` anteriores.

---

## 5. Contratos de Controladores Internos y Gateway (`MarketplaceController`)

### 5.1. `InternalMarketplaceController` en `events-service`
Rutas en `services/events-service/routes/api.php` (bajo middleware `internal.token`, exentas de `tenant.context`):

1. **`GET /api/v1/internal/marketplace/events`**
   - **Query params:** `tenant_ids[]` (UUIDs de tenants `ACTIVE`), `category` (opcional), `search` (opcional), `page` (defecto `1`), `per_page` (defecto `12`, máx `100`).
   - **Respuesta `200 OK`:**
     ```json
     {
       "data": [
         {
           "id": "uuid",
           "tenant_id": "uuid",
           "organizer_id": "uuid",
           "organizer": { "id": "uuid", "name": "Luna Live Concerts" },
           "title": "Noche Sinfónica",
           "description": "...",
           "image_url": "/images/events/...",
           "category": "CONCERT",
           "venue_name": "Teatro Central",
           "venue_address": "...",
           "starts_at": "2026-12-20T20:00:00Z",
           "ends_at": "2026-12-20T23:00:00Z",
           "status": "PUBLISHED",
           "total_capacity": 200,
           "created_at": "...",
           "updated_at": "..."
         }
       ],
       "meta": { "current_page": 1, "per_page": 12, "total": 4, "last_page": 1 }
     }
     ```
2. **`GET /api/v1/internal/marketplace/events/{eventId}/tenant`**
   - **Respuesta `200 OK`:** `{ "event_id": "uuid", "tenant_id": "uuid", "status": "PUBLISHED" }`.
   - **Respuesta `404 Not Found`:** RFC 7807 `event-not-found` si no existe.
3. **`GET /api/v1/internal/marketplace/events/{eventId}/sections`**
   - **Respuesta `200 OK`:** `{ "data": [ ...secciones del evento PUBLISHED... ] }` (`404` si no existe o no está publicado).

### 5.2. `InternalMarketplaceController` en `bookings-service`
Rutas en `services/bookings-service/routes/api.php` (bajo middleware `internal.token`, exentas de `tenant.context`):

1. **`GET /api/v1/internal/marketplace/users/{userId}/bookings`**
   - **Query params opcionales:** `tenant_ids[]` (si se desea filtrar por tenants activos; por defecto devuelve el historial completo del comprador para preservar comprobantes históricos aunque un organizador haya sido suspendido posteriormente, marcando su `tenant.status`).
   - **Respuesta `200 OK`:**
     ```json
     {
       "data": [
         {
           "id": "uuid",
           "tenant_id": "uuid",
           "user_id": "uuid",
           "event_id": "uuid",
           "status": "CONFIRMED",
           "total_amount_cents": 18500,
           "currency": "USD",
           "expires_at": "2026-12-04T16:25:00Z",
           "confirmed_at": "2026-12-04T16:11:00Z",
           "cancelled_at": null,
           "cancellation_reason": null,
           "items": [
             {
               "id": "uuid",
               "seat_id": "uuid",
               "section_id": "uuid",
               "section_name": "VIP",
               "row_label": "A",
               "seat_number": 1,
               "unit_price_cents": 18500,
               "is_active": true
             }
           ],
           "created_at": "2026-12-04T16:10:00Z",
           "updated_at": "2026-12-04T16:11:00Z"
         }
       ]
     }
     ```
2. **`GET /api/v1/internal/marketplace/bookings/{bookingId}/tenant`**
   - **Respuesta `200 OK`:** `{ "booking_id": "uuid", "tenant_id": "uuid", "user_id": "uuid", "status": "PENDING" }`.
   - **Respuesta `404 Not Found`:** RFC 7807 `booking-not-found` si no existe.

### 5.3. `MarketplaceController` en `api-gateway`
Ubicación: `services/api-gateway/app/Http/Controllers/MarketplaceController.php`.

1. **`events(Request $request)` (`GET /api/v1/events`):**
   - Si `$request->attributes->has('resolved_tenant_id')` (el cliente envió `X-Tenant-Slug` o subdominio): delega en `ProxyController` (`events-service` con `X-Tenant-Id` + RLS) y opcionalmente adjunta `tenant` desde `resolved_tenant`.
   - En **modo marketplace** (sin tenant explícito):
     - Lee tenants `ACTIVE` desde `TenantRegistryService::listActive()`.
     - Si viene `?tenant_slug=`, valida que exista y esté `ACTIVE` (`404 tenant-not-found` / `403 tenant-suspended`) y restringe `tenant_ids[]` a ese único UUID; si no hay tenants activos devuelve `data: [], meta: ...`.
     - Llama a `events-service` `GET /api/v1/internal/marketplace/events` con `X-Internal-Service-Token`, `X-Correlation-Id` y los filtros `tenant_ids[]`, `category`, `search`/`q`, `page`, `per_page`.
     - En cada evento devuelto adjunta:
       ```json
       "tenant": {
         "id": "10000000-0000-4000-8000-000000000001",
         "slug": "luna-live",
         "name": "Luna Live Entertainment",
         "branding": { "primary_color": "#6366f1", "logo_url": null, "tagline": "Concerts and live shows" }
       }
       ```
2. **`userBookings(Request $request, string $userId)` (`GET /api/v1/users/{userId}/bookings`):**
   - Verifica `auth_user_role === 'USER'` y `auth_user_id === $userId` (de lo contrario `403 role-forbidden` / `403 forbidden`).
   - Si viene `resolved_tenant_id` explícito: delega a `ProxyController` (acotado al tenant).
   - En **modo cross-tenant**: consulta `GET /api/v1/internal/marketplace/users/{userId}/bookings` en `bookings-service` con `X-Internal-Service-Token`, enriquece cada reserva con `tenant` desde `TenantRegistryService::findById($booking['tenant_id'])` (y opcionalmente `event` con título/fecha consultado en paralelo si está disponible, con degradación segura si `events-service` no responde para no romper `/mis-reservas`).

---

## 6. Diagramas de Secuencia

### 6.1. Login Unificado y Auto-Redirección por Rol

```mermaid
sequenceDiagram
    actor User as Usuario (/ingresar)
    participant FE as Frontend Next.js
    participant GW as api-gateway (AuthService)
    participant RED as Redis (gateway:user / token)
    participant REG as TenantRegistryService

    User->>FE: Ingresa email + password (sin selector de tenant)
    FE->>GW: POST /api/v1/auth/login { email, password }
    GW->>RED: GET gateway:user:{email}
    RED-->>GW: Registro de usuario (role, tenant_id, tenant_slug, hash)
    GW->>GW: Hash::check(password)

    alt role === ADMIN
        GW->>REG: findById(user.tenant_id)
        alt tenant.status === SUSPENDED
            GW-->>FE: 403 Forbidden (tenant-suspended)
        else tenant.status === ACTIVE
            GW->>RED: SET gateway:token:{sha256} (TTL 3600)
            GW-->>FE: 200 OK { token, user: { role: ADMIN, tenant_id, tenant_slug } }
            FE->>FE: Guarda butaca.session.v3 y redirige a /admin
        end
    else role === SUPER_ADMIN
        GW->>RED: SET gateway:token:{sha256}
        GW-->>FE: 200 OK { token, user: { role: SUPER_ADMIN, tenant_id: null } }
        FE->>FE: Guarda butaca.session.v3 y redirige a /platform
    else role === USER
        GW->>RED: SET gateway:token:{sha256}
        GW-->>FE: 200 OK { token, user: { role: USER, tenant_id: null } }
        FE->>FE: Guarda butaca.session.v3 y redirige a /
    end
```

### 6.2. Catálogo Marketplace Unificado y Compra con Auto-Resolución de Tenant

```mermaid
sequenceDiagram
    actor Buyer as Comprador (USER, sin X-Tenant-Slug)
    participant GW as api-gateway
    participant EVT as events-service (events_db + RLS)
    participant AVL as availability-service (RLS)
    participant BKG as bookings-service (RLS)
    participant PAY as payments-service (RLS)

    Note over Buyer,EVT: 1. Catálogo unificado (excluye tenants SUSPENDED)
    Buyer->>GW: GET /api/v1/events
    GW->>GW: TenantRegistryService::listActive() -> [T_LUNA, T_ARENA]
    GW->>EVT: GET /api/v1/internal/marketplace/events?tenant_ids[]=... (X-Internal-Service-Token)
    EVT->>EVT: SELECT * FROM marketplace_published_events(...) SECURITY DEFINER
    EVT-->>GW: Eventos PUBLISHED sin PII
    GW-->>Buyer: 200 OK (eventos enriquecidos con tenant: { id, slug, name, branding })

    Note over Buyer,BKG: 2. Reserva auto-resuelta en arena-pro
    Buyer->>GW: POST /api/v1/bookings { event_id: E_ARENA, seat_ids: [...] } (Bearer USER_TOKEN)
    GW->>EVT: GET /api/v1/internal/marketplace/events/{E_ARENA}/tenant
    EVT-->>GW: { tenant_id: T_ARENA }
    GW->>GW: Valida T_ARENA ACTIVE, verifica role === USER, inyecta X-Tenant-Id: T_ARENA
    GW->>BKG: POST /api/v1/bookings (X-Tenant-Id: T_ARENA, X-User-Id, Idempotency-Key)
    BKG->>AVL: POST /api/v1/internal/seats/reserve (X-Tenant-Id: T_ARENA)
    AVL-->>BKG: 200 OK (RLS T_ARENA)
    BKG-->>Buyer: 201 Created (booking B_ARENA)

    Note over Buyer,PAY: 3. Pago auto-resuelto
    Buyer->>GW: POST /api/v1/payments { booking_id: B_ARENA, ... } (Bearer USER_TOKEN)
    GW->>BKG: GET /api/v1/internal/marketplace/bookings/{B_ARENA}/tenant
    BKG-->>GW: { tenant_id: T_ARENA }
    GW->>PAY: POST /api/v1/payments (X-Tenant-Id: T_ARENA, X-User-Id, Idempotency-Key)
    PAY-->>Buyer: 201 Created (APPROVED)
```

### 6.3. Consulta Cross-Tenant `GET /api/v1/users/{userId}/bookings`

```mermaid
sequenceDiagram
    actor Buyer as Comprador (USER)
    participant GW as api-gateway (MarketplaceController)
    participant BKG as bookings-service (bookings_db)
    participant REG as TenantRegistryService (Redis)

    Buyer->>GW: GET /api/v1/users/{U1}/bookings (Bearer USER_TOKEN, sin X-Tenant-Slug)
    GW->>GW: SimulatedBearerAuthMiddleware verifica role === USER y auth_user_id === U1
    GW->>BKG: GET /api/v1/internal/marketplace/users/{U1}/bookings (X-Internal-Service-Token)
    BKG->>BKG: SELECT * FROM marketplace_user_bookings(U1) SECURITY DEFINER
    BKG-->>GW: Reservas de U1 en luna-live y arena-pro (con booking_items)
    GW->>REG: findById(tenant_id) por cada reserva
    GW-->>Buyer: 200 OK (historial unificado ordenado por fecha con objeto tenant por reserva)
```

---

## 7. Arquitectura Frontend (`frontend/` — Next.js 16 App Router)

### 7.1. Sesión Unificada y Estado Cliente
- **`frontend/src/lib/session.ts` (`butaca.session.v3`):**
  - Reemplaza `butaca.session.v2.<tenantSlug>` y `butaca.platform.session.v2` por una única clave `butaca.session.v3`.
  - API unificada: `readSession()`, `saveSession(session | null)`, `subscribeSession(listener)`, `syncSession(event)`, `checkSessionExpiry()`.
  - Valida `{ token, expiresAt, user: { id, name, email, role, tenant_id, tenant_slug } }`:
    - Si `role === "ADMIN"`, exige `typeof tenant_slug === "string"` y `typeof tenant_id === "string"`.
    - Si `role === "USER"` o `"SUPER_ADMIN"`, acepta `tenant_id === null` y `tenant_slug === null`.
- **`frontend/src/lib/api.ts`:**
  - Elimina la inyección automática obligatoria de `X-Tenant-Slug` desde la URL. Solo envía `X-Tenant-Slug` cuando el llamador pasa explícitamente `options.tenantSlug`.
  - Toma el token Bearer único desde `readSession()`.
  - Mantiene mapeo amigable RFC 7807 (`tenant-suspended`, `tenant-mismatch`, `role-forbidden-purchase`, `role-forbidden`, `email-already-registered`).
- **`frontend/src/lib/intents.ts`:**
  - Usa claves por recurso sin requerir `tenantSlug` en la ruta: `butaca.booking:${userId}:${eventId}` y `butaca.payment:${bookingId}`.
- **`frontend/src/lib/models.ts`:**
  - Extiende `EventItem` y `Booking` con `tenant?: Tenant | null` (o `TenantSummary`), manteniendo `User.tenant_id: string | null` y `User.tenant_slug: string | null`.

### 7.2. Mapa de Rutas Canónicas y Redirecciones

| Ruta | Audiencia / Rol | Propósito |
|---|---|---|
| `/` | Público y `USER` | Catálogo marketplace unificado (`GET /api/v1/events`) con tarjetas con badge del organizador y filtro por organización (`GET /api/v1/tenants`). Redirige `ADMIN` -> `/admin` y `SUPER_ADMIN` -> `/platform`. |
| `/eventos` | Público y `USER` | Alias o vista del catálogo marketplace unificado (redirige o renderiza el catálogo). |
| `/eventos/[id]` | Público y `USER` | Detalle del evento + mapa de asientos + reserva temporal (muestra badge del organizador). Redirige `ADMIN` -> `/admin` y `SUPER_ADMIN` -> `/platform`. |
| `/ingresar` | No autenticados | Formulario único de inicio de sesión (`POST /api/v1/auth/login`) sin selector de tenant; botones demo rápidos para `USER` (`user1@luna-live.test`), `ADMIN` (`admin@luna-live.test`, `admin@arena-pro.test`) y `SUPER_ADMIN` (`superadmin@platform.local`); redirige según rol (`USER` -> `/`, `ADMIN` -> `/admin`, `SUPER_ADMIN` -> `/platform`). |
| `/registro` | No autenticados | Registro de comprador global `USER` (`POST /api/v1/auth/register`). |
| `/mis-reservas` | `USER` | Historial consolidado cross-tenant (`GET /api/v1/users/{id}/bookings`) mostrando badge del organizador en cada reserva. Redirige `ADMIN` -> `/admin` y `SUPER_ADMIN` -> `/platform`. |
| `/reservas/[id]` y `/reservas/[id]/entradas` | `USER` | Checkout / pago simulado y visualización/descarga de entradas QR. Redirige `ADMIN` -> `/admin` y `SUPER_ADMIN` -> `/platform`. |
| `/admin`, `/admin/eventos`, `/admin/eventos/nuevo`, `/admin/eventos/[id]`, `/admin/ventas` | Exclusivo `ADMIN` | Panel organizador acotado a su organización (`user.tenant_slug`): CRUD de eventos/localidades, pestaña «Boletos vendidos» y vista «Ventas». Cero enlaces de compra/tienda y cero `TenantSwitcher`. Redirige no autenticados -> `/ingresar`, `USER` -> `/`, `SUPER_ADMIN` -> `/platform`. |
| `/platform`, `/platform/tenants/[tenantId]` | Exclusivo `SUPER_ADMIN` | Consola global de métricas y gestión de tenants. Cero enlaces de compra/tienda, cero `TenantSwitcher` y cero edición de eventos. Redirige no autenticados -> `/ingresar`, `USER` -> `/`, `ADMIN` -> `/admin`. |
| `/platform/ingresar` | Compatibilidad | Redirige limpiamente a `/ingresar`. |
| `/t/[tenantSlug]/*` | Compatibilidad legacy | Redirecciones limpias (`307`/App Router `redirect`): `/t/[slug]` y `/t/[slug]/eventos` -> `/?tenant=[slug]`; `/t/[slug]/eventos/[id]` -> `/eventos/[id]`; `/t/[slug]/ingresar` -> `/ingresar`; `/t/[slug]/registro` -> `/registro`; `/t/[slug]/mis-reservas` -> `/mis-reservas`; `/t/[slug]/reservas/[id]*` -> `/reservas/[id]*`; `/t/[slug]/admin*` -> `/admin*`. |

### 7.3. Reglas Estrictas de Shells y Guardas (`PublicShell`, `AdminShell`, `PlatformShell`)
- **`PublicShell` (`src/components/public-shell.tsx`) + `CustomerRouteGuard`:**
  - Si `session?.user.role === "ADMIN"` -> `router.replace("/admin")` inmediato (sin renderizar UI de compra).
  - Si `session?.user.role === "SUPER_ADMIN"` -> `router.replace("/platform")` inmediato.
  - Barra superior exclusiva para compradores/visitantes: logo «Butaca», «Eventos» (`/`), «Mis reservas» (`/mis-reservas` si `USER`), «Ingresar» / «Registrarse» o nombre + «Cerrar sesión». **Sin `TenantSwitcher`.**
- **`AdminShell` (`src/features/admin/shell.tsx`) + `AdminRouteGuard`:**
  - Exige `session?.user.role === "ADMIN"`. Si no hay sesión -> `/ingresar`; si `USER` -> `/`; si `SUPER_ADMIN` -> `/platform`.
  - Navegación exclusiva: badge no interactivo con el nombre del organizador (`user.tenant_slug`), «Resumen» (`/admin`), «Eventos» (`/admin/eventos`), «Ventas» (`/admin/ventas`) y «Cerrar sesión». **Cero `TenantSwitcher`, cero enlace a `/`, cero UI de compra.**
- **`PlatformShell` (`src/features/platform/shell.tsx`) + `PlatformRouteGuard`:**
  - Exige `session?.user.role === "SUPER_ADMIN"`. Si no hay sesión -> `/ingresar`; si `USER` -> `/`; si `ADMIN` -> `/admin`.
  - Navegación exclusiva: «Monitoreo Global» (`/platform`) y «Cerrar sesión». **Cero `TenantSwitcher`, cero enlace a `/` o `/admin`.**
- **`frontend/src/proxy.ts`:**
  - Se retira el rewrite implícito hacia `/t/{slug}...` por subdominio; las solicitudes mantienen sus rutas canónicas `/`, `/eventos/[id]`, `/admin/*`, `/platform/*` (opcionalmente si el host tiene un subdominio de tenant `{slug}.localhost`, se puede redirigir `/` a `/?tenant={slug}` sin romper rutas `/admin` o `/platform`).

---

## 8. Onboarding de Organizaciones con Credenciales `ADMIN` y Organizador Inicial (`REQ-TNT-17`)

### 8.1. Flujo de `PlatformTenantController` y Bootstrap en `events-service`
Ubicación: `services/api-gateway/app/Http/Controllers/PlatformTenantController.php`, `services/api-gateway/app/Services/AuthService.php` y `services/events-service/app/Http/Controllers/Api/V1/InternalTenantBootstrapController.php`.

1. **Creación de tenant (`POST /api/v1/platform/tenants`, solo `SUPER_ADMIN`):**
   - Acepta opcionalmente `admin: { name, email, password }` en el cuerpo JSON.
   - **Pre-validación de unicidad global:** si `admin` está presente, el controlador valida en Redis (`AuthService::emailExists($email)` sobre `gateway:user:{email}`) **antes** de crear el tenant; si ya existe, aborta inmediatamente con `409 Conflict` (`email-already-registered`) evitando tenants huérfanos.
   - Crea el tenant mediante `TenantRegistryService::create(...)` (`ACTIVE` por defecto).
   - Si se envió `admin`, invoca `AuthService::createTenantAdmin($tenant, $admin)` para persistir el usuario `ADMIN` en `gateway:user:{email}` (vinculado a `tenant_id` y `tenant_slug`) y registrar su correo/resumen en el índice `gateway:tenants:admins:{tenantId}` (sembrando también las cuentas `ADMIN` existentes en `DatabaseSeeder` / `TenantRegistryService`).
   - Invoca de forma resiliente `POST /api/v1/internal/tenants/bootstrap` en `events-service` con `X-Internal-Service-Token`, `X-Tenant-Id: {tenant.id}`, `X-Tenant-Slug: {tenant.slug}` y `X-Correlation-Id`. `events-service` (protegido por `internal.token` + `tenant.context`) crea idempotentemente (`firstOrCreate` por `tenant_id` bajo PostgreSQL RLS) un `Organizer` por defecto con el nombre del tenant (ej. `name: tenant.name`, `contact_email` del admin o derivado del slug).
   - Devuelve `201 Created` con `{ "data": tenant, "admin": adminSummary }` (u omitiendo/`null` `admin` si no se envió), excluyendo siempre `password_hash`.
2. **Administradores por tenant (`GET` y `POST /api/v1/platform/tenants/{tenantId}/admins`, solo `SUPER_ADMIN`):**
   - `GET`: verifica que el tenant exista (`404 tenant-not-found`), lee `gateway:tenants:admins:{tenantId}` junto con `gateway:user:{email}` y retorna `{ "data": [ adminSummary, ... ] }` sin `password_hash`.
   - `POST`: valida `404 tenant-not-found`, verifica unicidad global de correo (`409 email-already-registered`), crea la cuenta `ADMIN` vinculada a `tenant_id`/`tenant_slug`, la indexa en `gateway:tenants:admins:{tenantId}` y retorna `201 Created` con `{ "data": adminSummary }`.
   - Ambos endpoints rechazan `USER` y `ADMIN` con `403 role-forbidden`.
3. **Listado de organizadores del tenant (`GET /api/v1/organizers`):**
   - En `events-service`: ruta protegida por `tenant.context` (sin `internal.token`), consulta `Organizer::query()->orderBy('name')->get()` filtrada automáticamente por `TenantScope` + PostgreSQL RLS.
   - En `api-gateway`: protegida por `simulated.auth` + rol `ADMIN` (auto-resolución de tenant desde el token `ADMIN`), delega vía `ProxyController` hacia `events-service`.

### 8.2. Integración en Frontend (`/platform`, `/platform/tenants/[tenantId]` y `EventEditor`)
- **`/platform` (`frontend/src/features/platform/dashboard.tsx`):** el formulario de alta de organización incluye campos opcionales (o activables) para credenciales del administrador inicial (`admin.name`, `admin.email`, `admin.password`), muestra errores `409 email-already-registered` en línea y actualiza el listado de tenants.
- **`/platform/tenants/[tenantId]` (`frontend/src/features/platform/tenant-detail.tsx`):** incorpora una sección «Administradores de la organización» que consume `GET /api/v1/platform/tenants/{tenantId}/admins` y permite registrar administradores adicionales mediante `POST /api/v1/platform/tenants/{tenantId}/admins`.
- **`EventEditor` (`frontend/src/features/admin/event-editor.tsx`):** al crear un nuevo evento en `/admin/eventos/nuevo`, consulta `GET /api/v1/organizers` para precargar y seleccionar el organizador bootstrappeado del tenant activo sin depender de eventos previos existentes.
