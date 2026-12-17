# Arquitectura del Sistema, Código QR y Contenedores Docker

Documento de referencia para explicar el funcionamiento general de la plataforma de ticketing (backend, frontend, mensajería, código QR y organización de contenedores en Docker).

---

## 1. Arquitectura del Backend

El backend está compuesto por **5 aplicaciones Laravel 12 (PHP 8.2+)** con aislamiento **multitenant (Shared DB + PostgreSQL Row-Level Security)** bajo el patrón **Database-per-Service** (4 instancias aisladas de PostgreSQL 16), apoyadas en **Redis 7** y **RabbitMQ 3.13** con **Transactional Outbox** para garantizar la entrega de eventos entre microservicios:

- **`api-gateway` (`:8000`)**: único punto de entrada público. Resuelve el contexto de inquilino en `ResolveTenantMiddleware` (elimina cualquier `X-Tenant-Id` entrante del cliente) soportando tres modos: explícito (`X-Tenant-Slug` o subdominio `Host`), contextual (auto-resolución por `event_id`, `booking_id`, `payment_id`, `ticket_code` o por el token `ADMIN` en `/api/v1/admin/*` y mutaciones `/api/v1/events*`) y marketplace unificado (`GET /api/v1/events`, `GET /api/v1/users/{userId}/bookings`). Valida tokens Bearer unificados en Redis (`gateway:user:{email}`, `gateway:token:{sha256}`), aplica separación estricta de roles (`USER` global, `ADMIN` vinculado a tenant, `SUPER_ADMIN` de plataforma), bloquea `/internal*`, inyecta `X-Tenant-Id`, `X-Tenant-Slug`, `X-User-Id` y `X-User-Role`, y consolida las métricas globales de plataforma (`/api/v1/platform/*`).
- **`events-service` (`:8001`)**: gestiona eventos, organizadores y secciones aislados por `tenant_id`; cachea el catálogo por tenant en Redis (`events:tenant:{tenant_id}:catalog:version`), expone lecturas internas de marketplace (`/api/v1/internal/marketplace/*` respaldadas por funciones `SECURITY DEFINER`) y publica eventos con sobre v2 (`event.seats.initialized`, `event.cancelled`).
- **`availability-service` (`:8002`)**: administra el inventario real de asientos por `tenant_id`. Utiliza locks distribuidos en Redis (`seat:lock:{tenant_id}:{seat_id}`) junto con `SELECT ... FOR UPDATE` en PostgreSQL y RLS activo para asegurar reservas atómicas sin sobreventa.
- **`bookings-service` (`:8003`)**: controla el ciclo de vida de la reserva (con TTL por defecto de 10 minutos), expiración multi-tenant (`bookings:expire`), cancelaciones, vistas administrativas (`/api/v1/admin/bookings`, `/api/v1/admin/events/{eventId}/tickets`), lecturas internas de marketplace (`/api/v1/internal/marketplace/users/{userId}/bookings`, `bookings/{bookingId}/tenant`, `tickets/{ticketCode}/tenant`) y emisión de entradas con QR vinculado al tenant.
- **`payments-service` (`:8004`)**: consulta la reserva por ruta interna propagando `X-Tenant-Id`, expone resolución interna de tenant por `payment_id` (`/api/v1/internal/marketplace/payments/{paymentId}/tenant`), simula el procesamiento del cobro y publica `payment.approved` o `payment.rejected` con `tenant_id`.

En PostgreSQL, todas las tablas operativas tienen `ENABLE ROW LEVEL SECURITY` y `FORCE ROW LEVEL SECURITY` evaluando `app.current_tenant_id`. En tiempo de ejecución (`pgsql`), los servicios utilizan roles sin privilegios (`*_app`, `NOSUPERUSER NOBYPASSRLS`), reservando `pgsql_admin` (`*_user`) exclusivamente para migraciones DDL. Tanto las métricas globales de `SUPER_ADMIN` (`platform_*_metrics`) como las consultas de marketplace unificado (`marketplace_published_events`, `marketplace_event_sections`, `marketplace_event_tenant`, `marketplace_user_bookings`, `marketplace_booking_owner_tenant`, `marketplace_ticket_owner_tenant`, `marketplace_payment_owner_tenant`) usan funciones PostgreSQL `SECURITY DEFINER` de solo lectura (`SET search_path = public, pg_temp`, `REVOKE ALL FROM PUBLIC`, `GRANT EXECUTE TO *_app`) sin exponer PII ni otorgar `BYPASSRLS`.

### Flujo punta a punta (híbrido síncrono + asíncrono)

1. El administrador publica un evento → `events-service` emite `event.seats.initialized` por Outbox/RabbitMQ → `availability-service` materializa los asientos en su base de datos.
2. El usuario crea una reserva (`POST /api/v1/bookings`) → `bookings-service` invoca **síncronamente** a `availability-service` para bloquear los asientos → la reserva queda en estado `PENDING` con TTL.
3. El usuario ejecuta el pago (`POST /api/v1/payments`) → `payments-service` valida la reserva, simula el cobro y publica `payment.approved` en RabbitMQ.
4. El worker de `bookings-service` consume `payment.approved` → confirma los asientos en `availability-service` (`SOLD`), actualiza la reserva a `CONFIRMED` y genera los tickets.

---

## 2. Qué hace el Código QR

El código QR representa una **entrada firmada criptográficamente**, diseñada para impedir falsificaciones mediante la alteración manual de datos:

- **Cuándo se genera**: cuando `bookings-service` confirma una reserva tras recibir `payment.approved`, `TicketGeneratorService::issueForConfirmedBooking()` crea un `Ticket` en estado `ISSUED` por cada asiento reservado y persiste su `qr_payload` en PostgreSQL.
- **Contenido codificado**: **no es una URL**. Es una cadena de texto de 6 segmentos delimitada por `|` y firmada con **HMAC-SHA256** utilizando la clave `TICKET_SIGNING_SECRET`, vinculada explícitamente al `tenant_id`:
  ```text
  {tenant_id}|{ticket_code}|{event_id}|{seat_id}|{issued_at_iso8601}|{hmac_sha256}
  ```
- **Renderizado**: al consultar `GET /api/v1/bookings/{bookingId}/tickets` o `GET /api/v1/tickets/{ticketCode}`, `TicketResource` genera la imagen SVG al vuelo con `bacon/bacon-qr-code` y la devuelve como Data URI (`data:image/svg+xml;base64,...`). El frontend muestra el QR y permite descargarlo como `.svg` o imprimirlo.
- **Comportamiento al escanearlo**: al tratarse de texto plano firmado y no de una URL, una cámara estándar muestra la cadena de texto sin abrir una página web ni invocar al backend. El método `TicketGeneratorService::verifyQrPayloadSignature(string $qrPayload, string $expectedTenantId)` verifica exactamente 6 segmentos, coincidencia en tiempo constante del `tenant_id` y firma HMAC-SHA256 válida.

---

## 3. Stack del Frontend

El frontend (`frontend/`, proyecto `butaca`) está construido sobre:

- **Framework**: **Next.js 16.5** (App Router, puerto `4200`), encargado del enrutamiento por carpetas (`frontend/src/app/`), Server/Client Components, optimización de recursos y servidor de aplicación.
- **Librería de UI**: **React 19.3** y **TypeScript 5**.
- **Estilos y componentes**: **Tailwind CSS 4** (`@tailwindcss/turbopack`), **Base UI** (`@base-ui/react`), **Lucide React**, `class-variance-authority`, `clsx` y `tailwind-merge`.
- **Organización**: estructura modular por dominio bajo `frontend/src/` (`app/`, `features/`, `components/`, `lib/`, `test/`). Implementa rutas canónicas de marketplace (`/`, `/eventos/[id]`, `/ingresar`, `/registro`, `/mis-reservas`, `/reservas/[id]`, `/admin/*`, `/platform/*`) con sesión unificada `butaca.session.v3`, shells estrictas por rol (`PublicShell`, `AdminShell`, `PlatformShell` sin `TenantSwitcher` ni enlaces cruzados de compra) y redirecciones limpias desde rutas heredadas `/t/{slug}/*`. Consume el backend exclusivamente a través del `api-gateway`.
- **Testing y calidad**: **Vitest** + **Testing Library** (`jsdom`), **Playwright** para pruebas E2E, **ESLint 10** y **Prettier**.

---

## 4. Qué es RabbitMQ y qué rol cumple

**RabbitMQ** es un **message broker** (intermediario de mensajería asíncrona basado en colas) que desacopla los microservicios: en lugar de depender de llamadas HTTP directas para cada notificación, un servicio publica un evento y el servicio interesado lo consume a su ritmo sin perder mensajes si estuvo temporalmente caído.

En este proyecto (`docker/rabbitmq/definitions.json`):
- Utiliza un exchange de tipo `topic` llamado `ticketing.events` para enrutar eventos hacia las colas de `availability-service` y `bookings-service`.
- Configura un Dead Letter Exchange (`ticketing.dlx`) para derivar mensajes fallidos tras reintentos sin bloquear el procesamiento normal.

---

## 5. Organización de Contenedores en Docker (18 contenedores en 4 grupos)

El sistema sigue el principio de **un proceso principal por contenedor** (API HTTP, workers de RabbitMQ y schedulers separados) y **Database-per-Service**. Para facilitar la visualización en Docker Desktop sin modificar `compose.yaml` ni perder datos, los contenedores se agrupan en 4 stacks bajo `docker/stacks/` que comparten las redes segmentadas (`edge-net`, `backend-net`, `data-net`) y los volúmenes `unidad3-caso-practico_*`.

### `01-infra` — Infraestructura y Bases de Datos (6)

| Contenedor | Puerto local | Responsabilidad |
| --- | --- | --- |
| `ticketing-events-db` | `5432` | PostgreSQL 16 exclusiva de `events-service` (eventos, organizadores, secciones). |
| `ticketing-availability-db` | `5433` | PostgreSQL 16 exclusiva de `availability-service` (estado real de cada asiento). |
| `ticketing-bookings-db` | `5434` | PostgreSQL 16 exclusiva de `bookings-service` (reservas, ítems, tickets y QR). |
| `ticketing-payments-db` | `5435` | PostgreSQL 16 exclusiva de `payments-service` (transacciones de pago). |
| `ticketing-redis` | `6379` | Usuarios y tokens del gateway, caché del catálogo de eventos y locks distribuidos (asientos y pagos). |
| `ticketing-rabbitmq` | `5672` / `15672` | Broker de mensajería asíncrona (`ticketing.events` + `ticketing.dlx`) y panel web de administración en `:15672`. |

### `02-microservices` — APIs de negocio en Laravel (4)

| Contenedor | Puerto local | Responsabilidad |
| --- | --- | --- |
| `ticketing-events-service` | `8001` | CRUD de eventos, organizadores y secciones; publica `event.seats.initialized` y `event.cancelled`. |
| `ticketing-availability-service` | `8002` | Consulta de disponibilidad y operaciones internas atómicas (`reserve`, `confirm`, `release`) sin sobreventa. |
| `ticketing-bookings-service` | `8003` | Ciclo de vida de reservas (TTL, cancelación, confirmación) y entrega de tickets con QR SVG. |
| `ticketing-payments-service` | `8004` | Validación interna de reservas y simulación de pagos; publica `payment.approved` o `payment.rejected`. |

### `03-workers-schedulers` — Procesos en segundo plano (6)

| Contenedor | Comando | Responsabilidad |
| --- | --- | --- |
| `ticketing-availability-worker` | `rabbitmq:consume-availability` | Consume eventos de catálogo y reservas para materializar asientos o actualizar su estado. |
| `ticketing-bookings-worker` | `rabbitmq:consume-bookings` | Consume `payment.approved`, `payment.rejected` y `event.cancelled` para confirmar/cancelar reservas y emitir o anular tickets. |
| `ticketing-events-scheduler` | `schedule:work` | Despacha outbox de eventos a RabbitMQ (cada 5s) y marca eventos pasados como `COMPLETED` (cada minuto). |
| `ticketing-availability-scheduler` | `schedule:work` | Purga diariamente los registros antiguos de `processed_messages`. |
| `ticketing-bookings-scheduler` | `schedule:work` | Expira reservas vencidas (cada 30s), despacha outbox (cada 5s) y purga `processed_messages` (diario). |
| `ticketing-payments-scheduler` | `schedule:work` | Despacha outbox de pagos hacia RabbitMQ (cada 5s). |

### `04-entry-frontend` — Punto de entrada y Web (2)

| Contenedor | Puerto | Responsabilidad |
| --- | --- | --- |
| `ticketing-api-gateway` | `8000` | Único punto de entrada HTTP al backend: valida Bearer tokens en Redis, bloquea `/internal*`, inyecta `X-User-Id`/`X-User-Role` y enruta al microservicio correspondiente. |
| `ticketing-frontend` | `4200` | Aplicación web Next.js 16 / React 19 que consume el backend únicamente a través del `api-gateway`. |

### Comandos de gestión de los stacks (PowerShell)

```powershell
# Levantar los 4 grupos en orden respetando healthchecks
.\scripts\docker-stacks.ps1 up

# Ver estado de los 4 grupos y los 18 contenedores
.\scripts\docker-stacks.ps1 status

# Reiniciar los 4 grupos
.\scripts\docker-stacks.ps1 restart

# Bajar los 4 grupos sin borrar volúmenes
.\scripts\docker-stacks.ps1 down
```
