# Especificación: `tenant-isolation`

## 1. Propósito y Servicios Participantes

- **Propósito:** Establecer el modelo normativo de multitenancy con aislamiento lógico estricto y defensa en profundidad para la plataforma de venta y reserva de entradas, garantizando cero fugas de datos, cero colisiones de concurrencia y cero suplantación entre inquilinos (*tenants*) a través de HTTP, PostgreSQL (RLS), Redis, RabbitMQ, workers, schedulers, códigos QR y frontend.
- **Servicios participantes:** Transversal a `api-gateway`, `events-service`, `availability-service`, `bookings-service`, `payments-service`, sus workers/schedulers (`availability-worker`, `bookings-worker`, `events-scheduler`, `availability-scheduler`, `bookings-scheduler`, `payments-scheduler`) y `frontend`.
- **Relación con otras especificaciones:** Complementa `service-communication`, `concurrency-control`, `event-management`, `seat-availability`, `booking-management`, `payment-processing` y `ticket-generation`. Toda regla definida en dichas especificaciones sigue vigente, pero acotada estrictamente al ámbito de un único `tenant_id`.

## 2. Entidades, Modelo de Aislamiento e Invariantes

### Entidad lógica: `Tenant` (Registro centralizado en `api-gateway` / Redis)
- `id` (UUID v4/v5 inmutable, identificador canónico del inquilino)
- `slug` (string único en minúsculas `^[a-z0-9](?:[a-z0-9-]{1,61}[a-z0-9])$`, usado en subdominios, rutas `/t/{slug}` y encabezado `X-Tenant-Slug`)
- `name` (string legible, ej. `Luna Live Entertainment`)
- `status` (`ACTIVE` | `SUSPENDED`)
- `branding` (objeto JSON opcional con `primary_color`, `logo_url`, `tagline` para el frontend)
- `created_at` (timestamp UTC)
- `updated_at` (timestamp UTC)

### Máquina de estados de `Tenant`
- `ACTIVE` <-> `SUSPENDED` (transición administrativa controlada por `SUPER_ADMIN` en `api-gateway`)
- Un tenant en estado `SUSPENDED` NO DEBE aceptar tráfico público ni autenticado hacia los microservicios de negocio (`403 Forbidden`, tipo `tenant_suspended`).

### Modelo de Roles y Ámbito de Autorización
| Rol | Ámbito | Permisos | Restricciones explícitas |
|---|---|---|---|
| `USER` | Un único `tenant_id` | Consultar catálogo y disponibilidad, crear/cancelar sus propias reservas, pagar sus reservas y consultar sus propias entradas dentro de su tenant (`/t/[tenantSlug]/*`). | NO DEBE acceder a `/api/v1/admin/*`, mutaciones `/api/v1/events*` ni `/api/v1/platform/*` (`403 Forbidden`). |
| `ADMIN` | Un único `tenant_id` | Crear, editar y publicar eventos y localidades de su tenant, e inspeccionar todas las reservas y boletos emitidos/anulados de los eventos de su tenant (`/api/v1/admin/bookings`, `/api/v1/admin/events/{eventId}/tickets`, espacio `/t/[tenantSlug]/admin/*`). | NO DEBE comprar, reservar, cancelar compras ni pagar entradas (`403 role-forbidden-purchase` en gateway y microservicios, y bloqueo/redirección en UI). NO DEBE acceder a `/api/v1/platform/*` ni a recursos de otro tenant. |
| `SUPER_ADMIN` | Plataforma (`tenant_id = null`) | Gestionar tenants (`GET/POST/PATCH /api/v1/platform/tenants*`) y monitorear métricas operativas agregadas globales y por tenant (`GET /api/v1/platform/metrics/overview`, `GET /api/v1/platform/tenants/{tenantId}/metrics`, consola `/platform/*`) sin PII y sin debilitar RLS. | NO DEBE comprar, reservar ni pagar entradas (`403 role-forbidden-purchase`), NO DEBE operar rutas de cliente o administración de inquilino ni consultar registros individuales (PII) en bases de negocio. |

### Invariantes de Aislamiento
1. **Ningún registro huérfano de tenant:** Toda fila de negocio y soporte en `events_db`, `availability_db`, `bookings_db` y `payments_db` DEBE poseer una columna `tenant_id UUID NOT NULL`.
2. **Defensa en profundidad en tres capas:** El aislamiento DEBE aplicarse simultáneamente en: (a) frontera de entrada en `api-gateway` (resolución, validación de estado y vinculación de token), (b) capa de aplicación en cada microservicio (`TenantContext` + Eloquent Global Scope + validación explícita), y (c) motor PostgreSQL mediante Row-Level Security (`ENABLE` + `FORCE ROW LEVEL SECURITY`) ejecutado con un rol de base de datos no superusuario (`NOSUPERUSER NOBYPASSRLS`).
3. **Frontera de confianza de encabezados:** `api-gateway` DEBE eliminar cualquier encabezado `X-Tenant-Id` entrante enviado por clientes externos antes de resolver el tenant, del mismo modo que elimina `X-User-Id`, `X-User-Role` y `X-Internal-Service-Token`.
4. **Inexistencia de fuga por existencia (anti-enumeración):** Un recurso perteneciente al tenant B consultado desde un contexto autenticado o público del tenant A DEBE comportarse como inexistente (`404 Not Found`) en los microservicios downstream; un token emitido para el tenant A presentado contra el tenant B DEBE rechazarse en `api-gateway` con `403 Forbidden` (`tenant_mismatch`).
5. **Aislamiento de infraestructura compartida:** Las claves Redis, los bloqueos distribuidos, los `pg_advisory_xact_lock`, los recibos de idempotencia, los sobres RabbitMQ y las firmas HMAC de códigos QR DEBEN incorporar `tenant_id` para impedir colisiones o reuso entre inquilinos.
6. **Separación estricta de roles y prohibición de compra privilegiada:** Solo el rol `USER` PUEDE ejecutar flujos de compra de entradas (`POST /api/v1/bookings`, `POST /api/v1/bookings/{id}/cancel`, `POST /api/v1/payments`), con cumplimiento obligatorio tanto en `api-gateway` como en `bookings-service` y `payments-service`, y respaldado por separación de espacios de trabajo en el frontend. El monitoreo multi-tenant de `SUPER_ADMIN` DEBE producir exclusivamente conteos y sumas agregadas sin PII ni privilegios `BYPASSRLS`.

## 3. Requisitos Normativos

- **REQ-TNT-01 (Registro y resolución determinista de tenant en `api-gateway`):** El `api-gateway` DEBE mantener el registro de tenants en Redis (sembrado de forma reproducible al inicializar el stack) y resolver el inquilino en cada solicitud dirigida a rutas de negocio, administración de tenant y autenticación (`/api/v1/auth/*`, `/api/v1/events*`, `/api/v1/bookings*`, `/api/v1/payments*`, `/api/v1/users*`, `/api/v1/tickets*`, `/api/v1/admin/*`) siguiendo este orden estricto de precedencia:
  1. Encabezado `X-Tenant-Slug` enviado por el cliente o por el frontend.
  2. Subdominio extraído del encabezado `Host` cuando coincida con `{slug}.{base_domain}` (por ejemplo `luna-live.localhost` o `arena-pro.ticketing.local`) y `{slug}` no pertenezca a la lista reservada (`www`, `api`, `admin`, `localhost`).
  Si no se puede resolver un tenant en una ruta que requiere contexto de tenant, el gateway DEBE responder `400 Bad Request` (`tenant_required`). Si el `slug` resuelto no existe en el registro, DEBE responder `404 Not Found` (`tenant_not_found`). Si el tenant existe con `status = SUSPENDED`, DEBE responder `403 Forbidden` (`tenant_suspended`). Las rutas `/api/health`, `/up`, `/api/docs*`, `/api/v1/tenants*` (descubrimiento público de tenants activos) y `/api/v1/platform/*` (autenticación de plataforma, gestión de tenants y métricas globales para `SUPER_ADMIN`) quedan exentas de resolución obligatoria de tenant.
- **REQ-TNT-02 (Saneamiento e inyección de encabezados de tenant):** `ResolveTenantMiddleware` en `api-gateway` DEBE eliminar incondicionalmente cualquier encabezado `X-Tenant-Id` entrante de clientes externos antes de procesar la solicitud. Solo después de validar que el tenant existe y está `ACTIVE`, el gateway DEBE inyectar los encabezados internos confiables `X-Tenant-Id` (UUID canónico) y `X-Tenant-Slug` hacia los microservicios downstream vía `ProxyController`. Si el cliente envía simultáneamente subdominio y `X-Tenant-Slug` con valores distintos, el gateway DEBE responder `400 Bad Request` (`tenant_header_conflict`).
- **REQ-TNT-03 (Vinculación de usuarios y tokens Bearer a un único tenant):** En `api-gateway`, los usuarios y tokens almacenados en Redis DEBEN particionarse por `tenant_id` (`gateway:tenant:{tenant_id}:user:{email}` y `gateway:tenant:{tenant_id}:token:{sha256}`). Un mismo correo electrónico PUEDE existir independientemente en dos tenants distintos sin colisión. El objeto `user` devuelto por `POST /api/v1/auth/login`, `POST /api/v1/auth/register` y `GET /api/v1/auth/me` DEBE incluir `tenant_id` y `tenant_slug`. En toda ruta protegida, `SimulatedBearerAuthMiddleware` DEBE verificar que `token.tenant_id === resolved_tenant.id`; ante cualquier discrepancia, DEBE responder `403 Forbidden` (`tenant_mismatch`) sin reenviar la petición downstream.
- **REQ-TNT-04 (Contexto obligatorio de tenant en microservicios y llamadas internas):** Todo endpoint `/api/v1/*` (público, protegido, administrativo `/api/v1/admin/*` o interno de negocio `/api/v1/internal/*`) de `events-service`, `availability-service`, `bookings-service` y `payments-service` DEBE ejecutar `RequireTenantContextMiddleware` antes de cualquier lógica de dominio. El middleware DEBE exigir un UUID válido en `X-Tenant-Id` (respondiendo `400 Bad Request` si falta o es inválido) e inicializar `TenantContext` en el contenedor de la solicitud. Todas las llamadas internas servicio-a-servicio de negocio (`HttpAvailabilityClient` y `HttpBookingClient`) DEBEN propagar `X-Tenant-Id` junto con `X-Internal-Service-Token` y `X-Correlation-Id`. La única excepción normativa a la exigencia de `X-Tenant-Id` es el endpoint interno de agregación `GET /api/v1/internal/platform/metrics` (protegido obligatoriamente por `ValidateInternalServiceTokenMiddleware`), que DEBE invocar exclusivamente funciones PostgreSQL `SECURITY DEFINER` de solo lectura que retornan conteos y sumas agrupadas por `tenant_id` sin PII (`REQ-TNT-15`).
- **REQ-TNT-05 (Esquema particionado por `tenant_id` y claves únicas compuestas):** Todas las tablas de negocio y soporte de los 4 microservicios (`organizers`, `events`, `sections`, `outbox_messages` en `events_db`; `seats`, `processed_messages` en `availability_db`; `bookings`, `booking_items`, `tickets`, `idempotency_records`, `processed_messages`, `compensation_records`, `outbox_messages` en `bookings_db`; `payment_booking_locks`, `payment_transactions`, `idempotency_records`, `outbox_messages` en `payments_db`) DEBEN incluir `tenant_id UUID NOT NULL`. Todas las restricciones únicas, índices únicos parciales y claves primarias operativas basadas en claves de negocio o idempotencia DEBEN incluir `tenant_id` como columna líder para evitar colisiones entre tenants y habilitar filtrado eficiente por índice.
- **REQ-TNT-06 (PostgreSQL Row-Level Security obligatorio y rol sin privilegios de bypass):** En PostgreSQL, toda tabla con `tenant_id` en las 4 bases de datos DEBE tener activadas las cláusulas `ALTER TABLE <tabla> ENABLE ROW LEVEL SECURITY` y `ALTER TABLE <tabla> FORCE ROW LEVEL SECURITY`, con una política de aislamiento basada en `tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid` tanto para `USING` como para `WITH CHECK`. La conexión en tiempo de ejecución de cada microservicio, worker, scheduler y prueba PostgreSQL DEBE autenticarse con un rol PostgreSQL no superusuario (`NOSUPERUSER NOBYPASSRLS`). Toda transacción de base de datos DEBE ejecutar `SET LOCAL app.current_tenant_id = '<tenant_uuid>'` al inicio; si la variable de sesión no está establecida, toda lectura DEBE retornar 0 filas y toda escritura DEBE fallar por violación de política RLS (`SQLSTATE 42501`).
- **REQ-TNT-07 (Concurrencia e idempotencia aisladas por tenant):** Todas las operaciones de concurrencia definidas en `concurrency-control` DEBEN mantener sus garantías dentro de cada tenant sin interferencia cruzada:
  - En `availability-service`: `SELECT ... FROM seats WHERE tenant_id = :tenantId AND event_id = :eventId AND id IN (:sortedSeatIds) ORDER BY id ASC FOR UPDATE` con `SET LOCAL lock_timeout = '3s'` y `SET LOCAL app.current_tenant_id`.
  - En `bookings-service` y `payments-service`: `IdempotencyKeyMiddleware` DEBE incluir `tenant_id` en el bloqueo consultivo (`pg_advisory_xact_lock(hashtextextended(tenant_id || '|' || key, 0))`), en la clave primaria de `idempotency_records (tenant_id, idempotency_key)`, en la clave de caché Redis y en el cálculo del `request_hash` (`SHA-256`). Dos tenants distintos usando la misma `Idempotency-Key` NO DEBEN colisionar ni recibir replays del otro tenant.
  - En `payments-service`: `payment_booking_locks` DEBE usar clave primaria compuesta `(tenant_id, booking_id)`.
- **REQ-TNT-08 (Aislamiento de claves Redis):** Toda clave en Redis gestionada por `api-gateway` o los 4 microservicios DEBE incorporar `tenant_id` en su espacio de nombres conforme al contrato de la sección 5.3. La invalidación del caché de catálogo en `events-service` (`events:tenant:{tenant_id}:catalog:version`) NO DEBE invalidar ni afectar el caché de ningún otro tenant.
- **REQ-TNT-09 (Propagación y validación estricta de `tenant_id` en RabbitMQ y Outbox):** El sobre canónico de eventos RabbitMQ definido en `REQ-COM-04` DEBE ampliarse para exigir el campo de nivel superior `tenant_id` (UUID válido). Las tablas `outbox_messages` de `events-service`, `bookings-service` y `payments-service` DEBEN almacenar `tenant_id` en columna propia e incluirlo en `toEnvelope()`. `ValidateEventEnvelopeMiddleware` en `availability-worker` y `bookings-worker` DEBE rechazar hacia DLQ (`NACK(requeue=false)`) cualquier mensaje sin `tenant_id` válido. `TenantConsumerContextMiddleware` DEBE establecer `TenantContext` y `SET LOCAL app.current_tenant_id` dentro de la misma transacción que `RabbitMqDeduplicationMiddleware` y el manejador de dominio, limpiando `TenantContext` en un bloque `finally` al finalizar cada mensaje para evitar fugas entre mensajes consecutivos en procesos worker de larga duración.
- **REQ-TNT-10 (Seguridad multitenant en schedulers y jobs en segundo plano):** Los comandos programados (`events:dispatch-outbox`, `events:complete-past`, `bookings:expire`, `bookings:dispatch-outbox`, `bookings:purge-processed-messages`, `availability:purge-processed-messages`, `payments:dispatch-outbox`) NO DEBEN ejecutarse con un rol `BYPASSRLS` ni mezclar registros de distintos tenants en una misma transacción de negocio. Cada comando DEBE descubrir los `tenant_id` con trabajo pendiente mediante una función PostgreSQL acotada `SECURITY DEFINER` de solo lectura (que devuelve únicamente `tenant_id` distintos) y procesar cada tenant en una transacción independiente con `SET LOCAL app.current_tenant_id = '<uuid>'` y `TenantContext` reiniciado en `finally`.
- **REQ-TNT-11 (Vinculación de códigos QR al tenant):** `TicketGeneratorService` en `bookings-service` DEBE incluir `tenant_id` como primer segmento firmado del `qr_payload`: `{tenant_id}|{ticket_code}|{event_id}|{seat_id}|{issued_at}|{hmac_sha256}`. La verificación `verifyQrPayloadSignature(string $qrPayload, string $expectedTenantId)` DEBE comprobar exactamente 6 segmentos, coincidencia en tiempo constante del `tenant_id` esperado y validez de la firma HMAC-SHA256. Una entrada emitida para el tenant A NUNCA DEBE validarse como válida bajo el contexto del tenant B.
- **REQ-TNT-12 (Trazabilidad, observabilidad y middleware obligatorio):** `RequestLoggingMiddleware` en `api-gateway` y todos los servicios, así como los logs de workers y schedulers, DEBEN incluir `tenant_id` (y `tenant_slug` en gateway) en cada entrada estructurada. La matriz de la sección 3.1 es normativa y complementa `service-communication` §3.1.
- **REQ-TNT-13 (Separación estricta de roles y prohibición de compra para `ADMIN` y `SUPER_ADMIN`):** La separación de capacidades entre `USER`, `ADMIN` y `SUPER_ADMIN` DEBE aplicarse con defensa en profundidad tanto en backend (`api-gateway` y microservicios) como en el frontend:
  - Tanto `api-gateway` (`SimulatedBearerAuthMiddleware` / `EnsureCustomerRoleMiddleware`) como `bookings-service` y `payments-service` (`RequireCustomerRoleMiddleware`) DEBEN rechazar `POST /api/v1/bookings`, `POST /api/v1/bookings/{id}/cancel` y `POST /api/v1/payments` con `403 Forbidden` en formato RFC 7807 (`type = "https://ticketing.local/errors/role-forbidden-purchase"`) siempre que el rol autenticado (`X-User-Role`) sea `ADMIN` o `SUPER_ADMIN`. Únicamente el rol `USER` PUEDE ejecutar reservas, cancelaciones de compra y pagos de entradas.
  - Un cliente autenticado con rol `USER` DEBE recibir `403 Forbidden` (`type = "https://ticketing.local/errors/role-forbidden"`) al invocar cualquier ruta `/api/v1/admin/*`, mutaciones `/api/v1/events*` o `/api/v1/platform/*`.
  - Un cliente autenticado con rol `ADMIN` DEBE recibir `403 Forbidden` (`type = "https://ticketing.local/errors/role-forbidden"`) al invocar cualquier ruta `/api/v1/platform/*`.
  - Un cliente autenticado con rol `SUPER_ADMIN` DEBE recibir `403 Forbidden` al intentar ejecutar compras (`role-forbidden-purchase`) o acceder a endpoints administrativos/operativos de un tenant (`role-forbidden` / `tenant-mismatch`).
  - En el frontend (`frontend/`), cada rol DEBE visualizar exclusivamente su espacio de trabajo: `USER` accede a `/t/[tenantSlug]/*`; `ADMIN` accede únicamente a `/t/[tenantSlug]/admin/*` (Eventos y Ventas/Boletos), sin flujos de compra, selección de asientos para checkout ni «Mis reservas» / «Mis entradas», siendo redirigido automáticamente a `/t/[tenantSlug]/admin` si navega a rutas de compra; `SUPER_ADMIN` accede únicamente a `/platform/*`, sin pantallas de compra ni de edición de eventos de tenant, siendo redirigido a `/platform` si navega a rutas de tenant.
- **REQ-TNT-14 (Visibilidad de ventas y boletos emitidos para el `ADMIN` del tenant):** Cada organizador `ADMIN` DEBE poder administrar (crear, editar y publicar) los eventos de su propio tenant de forma independiente y consultar todas las reservas y los boletos emitidos o anulados correspondientes a los eventos de su tenant, estrictamente acotados a su `tenant_id` vía `api-gateway` -> `bookings-service` bajo `TenantContext` + PostgreSQL RLS:
  - `GET /api/v1/admin/bookings` (protegido por `X-Tenant-Id` + rol `ADMIN`): DEBE retornar un listado paginado (`page`, `per_page`) filtrable por `event_id`, `status` y rango de fechas (`from`, `to` sobre `created_at`), incluyendo identificador del comprador (`user_id` y referencia disponible), resumen de evento y asientos (`event_id`, cantidad/etiquetas de asientos), `status`, monto total (`total_amount_cents`, `currency`) y `created_at` exclusivamente del tenant resuelto.
  - `GET /api/v1/admin/events/{eventId}/tickets` (protegido por `X-Tenant-Id` + rol `ADMIN`): DEBE listar los boletos (`ISSUED` y `VOIDED`) emitidos para el evento del tenant incluyendo `ticket_code`, datos del asiento (`seat_id`, sección, fila, número), `booking_id`, estado de la reserva (`booking_status`), identificador del comprador (`user_id`), `issued_at` y `status`. Si `{eventId}` pertenece a otro tenant o no existe dentro del tenant actual, el servicio NO DEBE devolver boletos ajenos ni revelar su existencia (respondiendo `404 Not Found` cuando el evento no pertenece al tenant, o lista vacía sin fugas si el evento del tenant aún no tiene boletos).
  - En el frontend, el panel `/t/[tenantSlug]/admin` DEBE incluir la vista de ventas `/t/[tenantSlug]/admin/ventas` y la pestaña/sección «Boletos vendidos» dentro de `/t/[tenantSlug]/admin/eventos/[id]`.
- **REQ-TNT-15 (Consola de monitoreo global para `SUPER_ADMIN` con agregación segura bajo RLS):** La plataforma DEBE proveer el rol dedicado `SUPER_ADMIN` (sembrado en `api-gateway`, p. ej. `superadmin@platform.local`, autenticado mediante `POST /api/v1/platform/auth/login`) para administrar tenants y monitorear métricas operativas de toda la plataforma sin debilitar PostgreSQL RLS ni exponer PII:
  - Gestión de tenants en `api-gateway`: `GET /api/v1/platform/tenants` (listar), `POST /api/v1/platform/tenants` (crear) y `PATCH /api/v1/platform/tenants/{tenantId}` (activar/suspender o actualizar metadatos).
  - Monitoreo operativo global y por tenant en `api-gateway`: `GET /api/v1/platform/metrics/overview` (resumen global de plataforma + desglose por cada tenant) y `GET /api/v1/platform/tenants/{tenantId}/metrics` (métricas agregadas de un tenant específico, `404 tenant-not-found` si el `tenantId` no existe), consolidando por tenant:
    - `events-service`: conteo de eventos por estado (`DRAFT`, `PUBLISHED`, `COMPLETED`, `CANCELLED`).
    - `availability-service`: conteo de asientos por estado (`AVAILABLE`, `RESERVED`, `SOLD`).
    - `bookings-service`: conteo de reservas por estado (`PENDING`, `CONFIRMED`, `CANCELLED`, `EXPIRED`) y de boletos por estado (`ISSUED`, `VOIDED`).
    - `payments-service`: conteo de transacciones por estado (`APPROVED`, `REJECTED`) e ingresos totales aprobados agrupados por moneda (`currency`).
  - Arquitectura de agregación segura bajo RLS: tras verificar el rol `SUPER_ADMIN`, `api-gateway` DEBE ejecutar un fan-out interno autenticado con `X-Internal-Service-Token` hacia `GET /api/v1/internal/platform/metrics` en cada uno de los 4 microservicios. Cada microservicio DEBE consultar exclusivamente funciones PostgreSQL `SECURITY DEFINER` de solo lectura acotadas (`SET search_path = public, pg_temp`, propiedad del rol DDL con `GRANT EXECUTE TO <service>_app`) que devuelvan únicamente conteos y sumas agrupados por `tenant_id`, sin PII, sin alterar el comportamiento RLS de los endpoints de negocio y sin otorgar `SUPERUSER` ni `BYPASSRLS` al rol de aplicación.
  - En el frontend, la consola exclusiva `/platform` DEBE mostrar tarjetas KPI globales, una tabla en vivo de todos los tenants con su estado y métricas de eventos/reservas/boletos/ingresos, vista de detalle por tenant (`/platform/tenants/[tenantId]`) y controles para crear, suspender y reactivar tenants.

### 3.1. Matriz de Middleware Multitenant Obligatorio

| Middleware | Servicio | Ámbito | Comportamiento exigido |
|---|---|---|---|
| `ResolveTenantMiddleware` | `api-gateway` | Todas las rutas `/api/v1/*` excepto `/api/v1/tenants*` y `/api/v1/platform/*` | Eliminar `X-Tenant-Id` entrante del cliente; resolver tenant por `X-Tenant-Slug` o subdominio `Host`; detectar conflicto si ambos difieren (`400`); validar existencia (`404`) y estado `ACTIVE` (`403`); inyectar `X-Tenant-Id` y `X-Tenant-Slug` confiables y poblar atributos de solicitud. |
| `SimulatedBearerAuthMiddleware` (actualizado) | `api-gateway` | Rutas protegidas `/api/v1/*` | Validar token Bearer en `gateway:tenant:{tenant_id}:token:{sha256}` o sesión `SUPER_ADMIN`; rechazar `403 tenant_mismatch` si `token.tenant_id !== resolved_tenant.id`; restringir `POST /api/v1/bookings`, `POST /api/v1/bookings/{id}/cancel` y `POST /api/v1/payments` exclusivamente a `USER` (`403 role-forbidden-purchase` para `ADMIN` y `SUPER_ADMIN`); restringir `/api/v1/admin/*` y mutaciones `/api/v1/events*` a `ADMIN` del tenant resuelto (`403 role-forbidden` para `USER`/`SUPER_ADMIN`); restringir `/api/v1/platform/*` a `SUPER_ADMIN` (`403 role-forbidden` para `USER`/`ADMIN`). |
| `RequireTenantContextMiddleware` | `events`, `availability`, `bookings`, `payments` | Todas las rutas `/api/v1/*` excepto `GET /api/v1/internal/platform/metrics` | Exigir encabezado `X-Tenant-Id` con UUID válido (`400` si falta o es inválido), inicializar `TenantContext` y registrar listener/wrapper para ejecutar `SET LOCAL app.current_tenant_id` en toda transacción PostgreSQL; limpiar `TenantContext` al finalizar la solicitud. |
| `RequireCustomerRoleMiddleware` | `bookings`, `payments` | `POST /api/v1/bookings`, `POST /api/v1/bookings/{id}/cancel`, `POST /api/v1/payments` | Defensa en profundidad downstream tras `RequireUserContextMiddleware`: exigir `X-User-Role === 'USER'`; rechazar `ADMIN` y `SUPER_ADMIN` con `403 Forbidden` (`https://ticketing.local/errors/role-forbidden-purchase`). |
| `RequireAdminRoleMiddleware` | `events`, `bookings` | `/api/v1/admin/*` y mutaciones `/api/v1/events*` | Defensa en profundidad downstream tras `RequireUserContextMiddleware`: exigir `X-User-Role === 'ADMIN'`; rechazar cualquier otro rol con `403 Forbidden` (`https://ticketing.local/errors/role-forbidden`). |
| `EnsureResourceOwnerMiddleware` (actualizado) | `bookings`, `payments` | Lecturas/cancelaciones de reservas, pagos y entradas | Evaluar propietario (o `ADMIN` en lecturas de soporte permitidas) siempre bajo `TenantContext` + RLS activo; las cancelaciones de compra exigen además `RequireCustomerRoleMiddleware` (`USER` propietario); un `ADMIN` del tenant A recibe `404` sobre recursos del tenant B (nunca `200`). |
| `IdempotencyKeyMiddleware` (actualizado) | `bookings`, `payments` | `POST /api/v1/bookings`, `POST /api/v1/payments` | Incluir `tenant_id` en `SET LOCAL app.current_tenant_id`, en `pg_advisory_xact_lock`, en `idempotency_records (tenant_id, idempotency_key)`, en Redis y en el `request_hash`. |
| `ValidateEventEnvelopeMiddleware` (actualizado) | `availability-worker`, `bookings-worker` | Consumidores RabbitMQ | Exigir campo `tenant_id` (UUID válido) en el sobre raíz; rechazar hacia DLQ (`NACK(requeue=false)`) si falta o es inválido. |
| `TenantConsumerContextMiddleware` | `availability-worker`, `bookings-worker` | Consumidores RabbitMQ | Entre `ValidateEventEnvelopeMiddleware` y `RabbitMqDeduplicationMiddleware`: establecer `TenantContext` con `envelope.tenant_id`, abrir la transacción PostgreSQL con `SET LOCAL app.current_tenant_id`, ejecutar deduplicación + handler y limpiar `TenantContext` en `finally`. |

## 4. Escenarios de Aceptación

### Escenario 1: Aislamiento de catálogo público entre dos tenants
- **Dado** dos tenants activos `luna-live` (con evento `E1`) y `arena-pro` (con evento `E2`)
- **Cuando** un cliente envía `GET /api/v1/events` con `X-Tenant-Slug: luna-live`
- **Entonces** el gateway resuelve `luna-live`, inyecta `X-Tenant-Id` de `luna-live`, `events-service` aplica RLS y devuelve únicamente `[E1]`; además, `GET /api/v1/events/{E2}` con `X-Tenant-Slug: luna-live` responde `404 Not Found`.

### Escenario 2: Rechazo de suplantación de encabezado `X-Tenant-Id` desde cliente externo
- **Dado** un cliente externo que envía `GET /api/v1/events` con `X-Tenant-Slug: luna-live` y un encabezado manipulado `X-Tenant-Id: <uuid-arena-pro>`
- **Cuando** la solicitud atraviesa `ResolveTenantMiddleware` en `api-gateway`
- **Entonces** el gateway elimina el `X-Tenant-Id` enviado por el cliente, inyecta el `X-Tenant-Id` autoritativo de `luna-live` y solo se devuelven eventos de `luna-live`.

### Escenario 3: Rechazo de reuso de token Bearer entre tenants (`tenant_mismatch`)
- **Dado** un usuario autenticado en `luna-live` con token válido `T_LUNA` (incluso con rol `ADMIN`)
- **Cuando** envía `POST /api/v1/bookings` o `POST /api/v1/events` hacia `api-gateway` con `Authorization: Bearer T_LUNA` y `X-Tenant-Slug: arena-pro`
- **Entonces** `api-gateway` rechaza la solicitud con `403 Forbidden` en formato RFC 7807 con `type = "https://ticketing.local/errors/tenant-mismatch"` sin invocar ningún microservicio downstream.

### Escenario 4: Rechazo de tráfico hacia tenant suspendido o inexistente
- **Dado** un tenant `suspended-demo` en estado `SUSPENDED` y un slug inexistente `unknown-org`
- **Cuando** un cliente envía `GET /api/v1/events` con `X-Tenant-Slug: suspended-demo` y luego con `X-Tenant-Slug: unknown-org`
- **Entonces** el gateway responde `403 Forbidden` (`tenant-suspended`) para el primero y `404 Not Found` (`tenant-not-found`) para el segundo, ambos en `application/problem+json`.

### Escenario 5: Defensa en profundidad vía PostgreSQL RLS sin filtro de aplicación
- **Dado** registros persistidos para `luna-live` y `arena-pro` en `bookings_db` y una conexión autenticada con el rol de aplicación `bookings_app` (`NOSUPERUSER NOBYPASSRLS`)
- **Cuando** se ejecuta una consulta SQL directa `SELECT * FROM bookings` tras `SET LOCAL app.current_tenant_id = '<uuid-luna-live>'`
- **Entonces** PostgreSQL retorna exclusivamente filas de `luna-live`; si no se establece `app.current_tenant_id`, retorna `0` filas y cualquier `INSERT` directo falla con `SQLSTATE 42501`.

### Escenario 6: Misma `Idempotency-Key` simultánea en dos tenants distintos
- **Dado** un usuario en `luna-live` y un usuario en `arena-pro` que envían `POST /api/v1/bookings` con el mismo valor `Idempotency-Key: shared-key-001`
- **Cuando** ambas solicitudes se ejecutan concurrentemente en `bookings-service`
- **Entonces** ambas retornan `201 Created` de forma independiente, sin bloqueo mutuo, sin error `409 Conflict` y sin compartir recibos de idempotencia ni respuestas cacheadas.

### Escenario 7: Aislamiento de eventos RabbitMQ y rechazo a DLQ por sobre sin `tenant_id`
- **Dado** un mensaje publicado en `ticketing.events` con routing key `payment.approved` sin campo `tenant_id` (o con UUID malformado)
- **Cuando** `bookings-worker` consume el mensaje
- **Entonces** `ValidateEventEnvelopeMiddleware` falla la validación y enruta el mensaje a `bookings.payments.dlq` mediante `NACK(requeue=false)` sin modificar `bookings_db`.

### Escenario 8: Expiración y outbox en schedulers sin contaminación cruzada
- **Dado** reservas vencidas en `luna-live` y reservas vigentes y vencidas en `arena-pro`
- **Cuando** se ejecuta `php artisan bookings:expire` y luego `php artisan bookings:dispatch-outbox`
- **Entonces** cada reserva vencida genera su propio `outbox_messages` con su `tenant_id` original, `availability-worker` libera únicamente los asientos del tenant correspondiente y el `TenantContext` del proceso queda limpio al finalizar cada lote.

### Escenario 9: Verificación de código QR vinculada al tenant
- **Dado** una entrada emitida para `luna-live` con `qr_payload` firmado con `tenant_id = <uuid-luna-live>`
- **Cuando** se ejecuta `TicketGeneratorService::verifyQrPayloadSignature($qrPayload, <uuid-arena-pro>)`
- **Entonces** la verificación retorna `false`, mientras que con `<uuid-luna-live>` retorna `true`.

### Escenario 10: Visibilidad de ventas y boletos emitidos del `ADMIN` acotada a su tenant
- **Dado** un organizador autenticado como `ADMIN` de `luna-live` (`event E1` con reservas confirmadas y boletos emitidos `T1`, `T2`) y un evento `E2` perteneciente a `arena-pro` con boletos `T3`
- **Cuando** el `ADMIN` de `luna-live` invoca `GET /api/v1/admin/bookings` (con filtros opcionales `event_id`, `status`, `from`, `to`) y `GET /api/v1/admin/events/{E1}/tickets` con `X-Tenant-Slug: luna-live`, y posteriormente intenta consultar `GET /api/v1/admin/events/{E2}/tickets`
- **Entonces** los dos primeros endpoints devuelven `200 OK` únicamente con las reservas y boletos (`ticket_code`, asiento, estado de reserva, comprador, `issued_at`, `status`) de `luna-live`, y la consulta sobre `E2` responde `404 Not Found` (o lista vacía sin exponer ningún dato de `arena-pro`).

### Escenario 11: Prohibición de compra para `ADMIN` y separación de roles en gateway y microservicios
- **Dado** un usuario autenticado con rol `ADMIN` en `luna-live` y otro usuario con rol `USER` en `luna-live`
- **Cuando** el `ADMIN` envía `POST /api/v1/bookings`, `POST /api/v1/bookings/{id}/cancel` o `POST /api/v1/payments` (tanto a través de `api-gateway` como directamente en pruebas de integración contra `bookings-service` y `payments-service`), y el `USER` intenta invocar `GET /api/v1/admin/bookings` o `GET /api/v1/platform/tenants`
- **Entonces** todas las mutaciones de compra del `ADMIN` se rechazan con `403 Forbidden` (`type = "https://ticketing.local/errors/role-forbidden-purchase"`) sin crear reservas ni pagos, y las peticiones privilegiadas del `USER` se rechazan con `403 Forbidden` (`type = "https://ticketing.local/errors/role-forbidden"`).

### Escenario 12: Monitoreo global multi-tenant de `SUPER_ADMIN` y bloqueo de compra
- **Dado** `SUPER_ADMIN` autenticado vía `POST /api/v1/platform/auth/login` (`superadmin@platform.local`) y actividad persistida en `luna-live` y `arena-pro`
- **Cuando** `SUPER_ADMIN` consulta `GET /api/v1/platform/metrics/overview` y `GET /api/v1/platform/tenants/{uuid-luna-live}/metrics`, y luego intenta ejecutar `POST /api/v1/bookings` o `POST /api/v1/payments` con `X-Tenant-Slug: luna-live`
- **Entonces** los endpoints de métricas devuelven `200 OK` con los conteos agregados de eventos, asientos, reservas, boletos, transacciones e ingresos aprobados por moneda para `luna-live` y `arena-pro` obtenidos vía funciones PostgreSQL `SECURITY DEFINER` de solo lectura (sin PII ni privilegios `BYPASSRLS`), mientras que el intento de compra responde `403 Forbidden` (`type = "https://ticketing.local/errors/role-forbidden-purchase"`).

## 5. Contratos de API, Eventos, Redis y Errores

### 5.1. Endpoints de Descubrimiento, Administración de Tenant y Plataforma

| Método | Ruta | Servicio / Visibilidad / Rol | Descripción | Códigos HTTP |
|---|---|---|---|---|
| `GET` | `/api/v1/tenants` | `api-gateway` — Pública (sin `X-Tenant-Slug`) | Listar tenants en estado `ACTIVE` (`id`, `slug`, `name`, `branding`) para el selector del frontend | `200` |
| `GET` | `/api/v1/tenants/{slug}` | `api-gateway` — Pública (sin `X-Tenant-Slug`) | Consultar metadatos públicos de un tenant activo por `slug` | `200`, `403`, `404` |
| `GET` | `/api/v1/admin/bookings` | `api-gateway` -> `bookings-service` — `ADMIN` del tenant (`X-Tenant-Slug`) | Listar reservas paginadas del tenant filtrables por `event_id`, `status`, `from`, `to` (comprador, resumen de evento/asientos, estado, monto total, `created_at`) | `200`, `401`, `403` |
| `GET` | `/api/v1/admin/events/{eventId}/tickets` | `api-gateway` -> `bookings-service` — `ADMIN` del tenant (`X-Tenant-Slug`) | Listar boletos (`ISSUED`/`VOIDED`) de un evento del tenant (`ticket_code`, asiento, `booking_id`, `booking_status`, comprador, `issued_at`, `status`) | `200`, `401`, `403`, `404` |
| `POST` | `/api/v1/platform/auth/login` | `api-gateway` — Pública plataforma (sin `X-Tenant-Slug`) | Autenticar `SUPER_ADMIN` (`superadmin@platform.local`) y emitir token de ámbito plataforma | `200`, `401`, `422` |
| `GET` | `/api/v1/platform/tenants` | `api-gateway` — `SUPER_ADMIN` | Listar todos los tenants (`ACTIVE` y `SUSPENDED`) | `200`, `401`, `403` |
| `POST` | `/api/v1/platform/tenants` | `api-gateway` — `SUPER_ADMIN` | Registrar un nuevo tenant en el registro | `201`, `401`, `403`, `409`, `422` |
| `PATCH` | `/api/v1/platform/tenants/{tenantId}` | `api-gateway` — `SUPER_ADMIN` | Activar o suspender un tenant (`status`: `ACTIVE` / `SUSPENDED`) y actualizar metadatos permitidos | `200`, `401`, `403`, `404`, `422` |
| `GET` | `/api/v1/platform/metrics/overview` | `api-gateway` — `SUPER_ADMIN` | Obtener KPIs globales de plataforma y métricas agregadas por tenant (eventos, asientos, reservas, boletos, pagos e ingresos por moneda) | `200`, `401`, `403`, `503` |
| `GET` | `/api/v1/platform/tenants/{tenantId}/metrics` | `api-gateway` — `SUPER_ADMIN` | Obtener métricas agregadas detalladas de un tenant específico | `200`, `401`, `403`, `404`, `503` |
| `GET` | `/api/v1/internal/platform/metrics` | `events`, `availability`, `bookings`, `payments` — Solo interno (`X-Internal-Service-Token`, opcional `?tenant_id=`) | Retornar conteos/sumas agregados agrupados por `tenant_id` desde funciones PostgreSQL `SECURITY DEFINER` de solo lectura (sin PII) | `200`, `403` |

### 5.2. Encabezados HTTP Multitenant

| Encabezado | Origen permitido | Dirección | Obligatorio |
|---|---|---|---|
| `X-Tenant-Slug` | Cliente / Frontend (alternativa a subdominio `Host`) | Cliente -> `api-gateway` -> Microservicios | Sí (si no hay subdominio) |
| `X-Tenant-Id` | **Solo `api-gateway` o llamadas internas confiables** (siempre eliminado si llega desde cliente externo) | `api-gateway` / Servicio -> Servicio downstream | Sí en todo `/api/v1/*` downstream |

### 5.3. Espacio de Nombres de Claves Redis

| Servicio | Clave anterior (single-tenant) | Clave multitenant normativa | TTL |
|---|---|---|---|
| `api-gateway` | *(nueva)* | `gateway:tenants:slug:{slug}`, `gateway:tenants:id:{tenant_id}`, `gateway:tenants:index` | Persistente |
| `api-gateway` | `gateway:user:{email}` | `gateway:tenant:{tenant_id}:user:{email}` | Persistente / 10 años |
| `api-gateway` | `gateway:token:{sha256}` | `gateway:tenant:{tenant_id}:token:{sha256}` | `3600s` (`gateway.token_ttl`) |
| `events-service` | `events:catalog:version` | `events:tenant:{tenant_id}:catalog:version` | Persistente |
| `events-service` | `events:catalog:v{v}:{sha1}` | `events:tenant:{tenant_id}:catalog:v{v}:{sha1}` | `60s` |
| `availability-service` | `lock:seat:{seat_id}` | `seat:lock:{tenant_id}:{seat_id}` | `5s` |
| `payments-service` | `lock:payment:booking:{booking_id}` | `payment:lock:{tenant_id}:{booking_id}` | `10s` |
| `bookings-service` / `payments-service` | `idempotency:{app}:{key}` | `idempotency:{app}:tenant:{tenant_id}:{key}` | `24h` |

### 5.4. Sobre Canónico de Eventos RabbitMQ (v2)

Todo evento publicado en `ticketing.events` DEBE ajustarse a la siguiente estructura:

```json
{
  "message_id": "uuid",
  "tenant_id": "uuid",
  "event_type": "payment.approved",
  "occurred_at": "2026-12-04T16:00:00Z",
  "correlation_id": "uuid",
  "producer": "payments-service",
  "payload": {
    "payment_id": "uuid",
    "booking_id": "uuid",
    "user_id": "uuid",
    "amount_cents": 18500,
    "provider_reference": "SIM-TXN-...",
    "processed_at": "2026-12-04T16:00:00Z"
  }
}
```

### 5.5. Catálogo de Errores RFC 7807 (`application/problem+json`)

| Código HTTP | `type` | `title` | Condición |
|---|---|---|---|
| `400` | `https://ticketing.local/errors/tenant-required` | `Tenant Required` | Falta `X-Tenant-Slug`/subdominio en gateway o `X-Tenant-Id` válido en microservicio downstream. |
| `400` | `https://ticketing.local/errors/tenant-header-conflict` | `Tenant Header Conflict` | El subdominio del encabezado `Host` y `X-Tenant-Slug` indican tenants distintos. |
| `403` | `https://ticketing.local/errors/tenant-suspended` | `Tenant Suspended` | El tenant resuelto se encuentra en estado `SUSPENDED`. |
| `403` | `https://ticketing.local/errors/tenant-mismatch` | `Tenant Mismatch` | El `tenant_id` del token Bearer no coincide con el tenant resuelto de la solicitud. |
| `403` | `https://ticketing.local/errors/role-forbidden-purchase` | `Role Forbidden Purchase` | Un usuario autenticado con rol `ADMIN` o `SUPER_ADMIN` intenta ejecutar `POST /api/v1/bookings`, `POST /api/v1/bookings/{id}/cancel` o `POST /api/v1/payments`. |
| `403` | `https://ticketing.local/errors/role-forbidden` | `Role Forbidden` | El rol autenticado no tiene permisos para acceder a rutas `/api/v1/admin/*`, mutaciones `/api/v1/events*` o `/api/v1/platform/*`. |
| `404` | `https://ticketing.local/errors/tenant-not-found` | `Tenant Not Found` | El `slug` o `tenant_id` solicitado no existe en el registro de tenants. |

## 6. Criterios de Validación

1. Pruebas PHPUnit en `api-gateway` verifican resolución por `X-Tenant-Slug` y por subdominio `Host`, eliminación de `X-Tenant-Id` manipulado, errores `400`/`403`/`404` RFC 7807 (`tenant-required`, `tenant-header-conflict`, `tenant-suspended`, `tenant-not-found`, `tenant-mismatch`, `role-forbidden-purchase`, `role-forbidden`) y aislamiento de usuarios/tokens por tenant.
2. Pruebas PHPUnit contra PostgreSQL real (`*_test`) con roles no superusuario (`NOSUPERUSER NOBYPASSRLS`) verifican que RLS filtra lecturas y bloquea escrituras cruzadas (`SQLSTATE 42501`) en todas las tablas de `events_db`, `availability_db`, `bookings_db` y `payments_db`.
3. Pruebas de integración cruzada verifican que un `ADMIN` del tenant A puede consultar ventas (`GET /api/v1/admin/bookings`) y boletos (`GET /api/v1/admin/events/{eventId}/tickets`) exclusivamente de su tenant, recibe `404` sobre recursos/eventos del tenant B y recibe `403 role-forbidden-purchase` (tanto en `api-gateway` como directamente en `bookings-service` y `payments-service`) al intentar comprar, cancelar o pagar entradas.
4. Pruebas PHPUnit en `api-gateway` y los 4 microservicios verifican que `SUPER_ADMIN` gestiona tenants, consulta métricas globales y por tenant (`GET /api/v1/platform/metrics/overview` y `GET /api/v1/platform/tenants/{tenantId}/metrics`) mediante funciones PostgreSQL `SECURITY DEFINER` de solo lectura sin PII ni bypass RLS, y recibe `403 role-forbidden-purchase` al intentar comprar entradas.
5. Pruebas de concurrencia verifican que dos tenants usando la misma `Idempotency-Key` no colisionan, y que la contención sobre el mismo asiento dentro de un tenant conserva `1` `201 Created`, `N-1` `409 Conflict` y `0` deadlocks.
6. Pruebas de mensajería RabbitMQ confirman la validación de `tenant_id` en el sobre, el envío a DLQ de sobres sin `tenant_id`, la limpieza de `TenantContext` entre mensajes consecutivos y el aislamiento en `bookings:expire`, `events:complete-past` y `*:dispatch-outbox`.
7. Pruebas de tickets verifican el formato de 6 segmentos en `qr_payload` y el rechazo de firma al verificar con un `tenant_id` distinto.
8. Pruebas frontend (Vitest y Playwright) verifican cambio de tenant (`/t/luna-live` <-> `/t/arena-pro`), aislamiento de sesiones en `localStorage`, separación estricta de vistas por rol (`USER` compra en `/t/[tenantSlug]/*`; `ADMIN` ve solo `/t/[tenantSlug]/admin/*` con Ventas y «Boletos vendidos» y es redirigido desde rutas de compra; `SUPER_ADMIN` opera exclusivamente la consola `/platform/*` con KPIs, métricas multi-tenant y gestión de tenants).
