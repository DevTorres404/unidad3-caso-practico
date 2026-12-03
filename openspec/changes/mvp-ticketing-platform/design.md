# Diseño Técnico: `mvp-ticketing-platform`

Las especificaciones en `openspec/specs/` son la línea base que este cambio implementa; la carpeta del cambio no necesita duplicar deltas de especificación.

## 1. Estructura del Monorepo

```text
unidad3-caso-practico/
├── context.md
├── docker-compose.yml
├── .env.example
├── openspec/
│   ├── config.yaml
│   ├── specs/
│   │   ├── event-management/spec.md
│   │   ├── seat-availability/spec.md
│   │   ├── booking-management/spec.md
│   │   ├── payment-processing/spec.md
│   │   ├── ticket-generation/spec.md
│   │   ├── concurrency-control/spec.md
│   │   └── service-communication/spec.md
│   └── changes/
│       └── mvp-ticketing-platform/
│           ├── proposal.md
│           ├── design.md
│           ├── tasks.md
│           ├── tasks-backend.md
│           └── tasks-frontend.md
├── services/
│   ├── api-gateway/            # Laravel 11 - Proxy HTTP, auth simulada, Swagger agregado
│   ├── events-service/         # Laravel 11 - Eventos, organizadores y localidades
│   ├── availability-service/   # Laravel 11 - Inventario y bloqueo atómico de asientos
│   ├── bookings-service/       # Laravel 11 - Reservas TTL, worker expiración y tickets QR
│   └── payments-service/       # Laravel 11 - Pagos simulados e idempotencia
├── frontend/                   # React + Next.js + TypeScript - UI demostrativa del flujo de compra
├── docker/
│   ├── php/                    # Dockerfile base PHP 8.3-FPM + pdo_pgsql, redis, amqp, bcmath
│   ├── nginx/                  # Plantillas de virtual host para los servicios Laravel
│   └── rabbitmq/               # definitions.json (exchanges, queues y bindings iniciales)
└── docs/
    └── openapi/                # Especificaciones OpenAPI 3.1 agregadas
```

## 2. Topología Docker Compose

Todos los servicios se conectan a una red bridge interna `ticketing-net`. Cada microservicio accede exclusivamente a su propia instancia PostgreSQL (patrón *database-per-service*). De los servicios backend, solo `api-gateway` publica un puerto accesible desde fuera del host; los puertos `8001` a `8004`, las bases de datos, Redis y RabbitMQ se enlazan exclusivamente a `127.0.0.1`. El frontend DEBE usar `api-gateway:8000`.

| Contenedor | Imagen / Build | Puerto Interno | Puerto Host | Responsabilidad |
|---|---|---|---|---|
| `api-gateway` | `docker/php` + Nginx | `8000` | `8000` | Punto de entrada único (`/api/v1/*`, `/api/docs`) |
| `events-service` | `docker/php` + Nginx | `8000` | `127.0.0.1:8001` | Gestión de eventos y localidades (depuración local) |
| `availability-service` | `docker/php` + Nginx | `8000` | `127.0.0.1:8002` | Estado de asientos y reservas atómicas (depuración local) |
| `availability-worker` | `docker/php` (CLI) | — | — | Consumidor RabbitMQ de `availability-service` |
| `bookings-service` | `docker/php` + Nginx | `8000` | `127.0.0.1:8003` | Reservas temporales y emisión de entradas QR (depuración local) |
| `bookings-worker` | `docker/php` (CLI) | — | — | Consumidor RabbitMQ + scheduler de expiración |
| `payments-service` | `docker/php` + Nginx | `8000` | `127.0.0.1:8004` | Pagos simulados e idempotencia (depuración local) |
| `frontend` | Node 24 / Next.js | `3000` | `4200` | Sitio público y administración en React / Next.js |
| `events-db` | `postgres:16-alpine` | `5432` | `127.0.0.1:5432` | Base de datos `events_db` |
| `availability-db` | `postgres:16-alpine` | `5432` | `127.0.0.1:5433` | Base de datos `availability_db` |
| `bookings-db` | `postgres:16-alpine` | `5432` | `127.0.0.1:5434` | Base de datos `bookings_db` |
| `payments-db` | `postgres:16-alpine` | `5432` | `127.0.0.1:5435` | Base de datos `payments_db` |
| `redis` | `redis:7-alpine` | `6379` | `127.0.0.1:6379` | Bloqueos distribuidos, caché e idempotencia rápida |
| `rabbitmq` | `rabbitmq:3.13-management-alpine` | `5672` / `15672` | `127.0.0.1:5672` / `127.0.0.1:15672` | Broker AMQP y consola de administración |

## 3. Esquemas de Base de Datos por Microservicio

### 3.1. `events_db` (`events-service`)
- **`organizers`**: `id` (UUID PK), `name`, `contact_email` (UNIQUE), `created_at`, `updated_at`.
- **`events`**: `id` (UUID PK), `organizer_id` (UUID FK -> `organizers.id`), `title`, `description`, `category` (`CONCERT`|`SPORTS`|`SHOW`), `venue_name`, `venue_address`, `starts_at` (TIMESTAMPTZ), `ends_at` (TIMESTAMPTZ), `status` (`DRAFT`|`PUBLISHED`|`CANCELLED`|`COMPLETED`), `created_at`, `updated_at`.
  - Check constraint: `ends_at > starts_at`.
  - Índices: `(status, starts_at)`, `(category, status)`.
- **`sections`**: `id` (UUID PK), `event_id` (UUID FK -> `events.id`), `name`, `category` (`VIP`|`GENERAL`|`TRIBUNA`), `price_cents` (INT > 0), `currency` (CHAR(3) DEFAULT `'USD'`), `rows_count` (INT > 0), `seats_per_row` (INT > 0), `capacity` (INT GENERATED ALWAYS AS `rows_count * seats_per_row` STORED), `created_at`, `updated_at`.
  - Restricción única: `UNIQUE (event_id, name)`.
- **`outbox_messages`**: `id` (UUID PK), `message_id` (UUID UNIQUE), `event_type` (VARCHAR), `routing_key` (VARCHAR), `correlation_id` (UUID), `payload` (JSONB), `created_at` (TIMESTAMPTZ), `published_at` (TIMESTAMPTZ NULL), `attempts` (INT DEFAULT 0).

### 3.2. `availability_db` (`availability-service`)
- **`seats`**: `id` (UUID PK), `event_id` (UUID), `section_id` (UUID), `section_name`, `section_category`, `price_cents` (INT), `row_label` (VARCHAR(10)), `seat_number` (INT), `status` (`AVAILABLE`|`RESERVED`|`SOLD`), `current_booking_id` (UUID NULL), `reserved_by_user_id` (UUID NULL), `reserved_until` (TIMESTAMPTZ NULL), `event_cancelled` (BOOLEAN DEFAULT FALSE), `created_at`, `updated_at`.
  - Restricción única: `UNIQUE (event_id, section_id, row_label, seat_number)`.
  - Índices: `(event_id, status)`, `(event_id, section_id, status)`, `(current_booking_id)` WHERE `current_booking_id IS NOT NULL`, `(reserved_until)` WHERE `status = 'RESERVED'`.
- **`processed_messages`**: `message_id` (UUID PK), `event_type`, `processed_at` (TIMESTAMPTZ).
  - El job de purga elimina filas con `processed_at < NOW() - INTERVAL '7 days'`.

### 3.3. `bookings_db` (`bookings-service`)
- **`bookings`**: `id` (UUID PK), `user_id` (UUID), `event_id` (UUID), `status` (`PENDING`|`CONFIRMED`|`CANCELLED`|`EXPIRED`), `total_amount_cents` (INT), `currency` (CHAR(3)), `expires_at` (TIMESTAMPTZ), `confirmed_at` (TIMESTAMPTZ NULL), `cancelled_at` (TIMESTAMPTZ NULL), `cancellation_reason` (VARCHAR(32) NULL), `idempotency_key` (VARCHAR(128) UNIQUE), `created_at`, `updated_at`.
  - Valores permitidos de `cancellation_reason`: `USER_CANCELLED`, `PAYMENT_REJECTED`, `EVENT_CANCELLED`, `SEAT_CONFIRMATION_FAILED`, `EXPIRED`.
  - Índice parcial de expiración: `CREATE INDEX idx_bookings_pending_expires ON bookings (expires_at) WHERE status = 'PENDING';`
  - Índice de usuario: `(user_id, created_at DESC)`.
- **`booking_items`**: `id` (UUID PK), `booking_id` (UUID FK -> `bookings.id`), `seat_id` (UUID), `section_id` (UUID), `section_name`, `row_label`, `seat_number`, `unit_price_cents` (INT), `is_active` (BOOLEAN DEFAULT TRUE).
  - Índice único parcial anti-duplicación: `CREATE UNIQUE INDEX uq_booking_items_active_seat ON booking_items (seat_id) WHERE is_active = TRUE;` (al pasar la reserva a `CANCELLED` o `EXPIRED`, `is_active` se actualiza a `FALSE` dentro de la misma transacción).
- **`tickets`**: `id` (UUID PK), `booking_id` (UUID FK -> `bookings.id`), `booking_item_id` (UUID UNIQUE FK -> `booking_items.id`), `event_id` (UUID), `user_id` (UUID), `seat_id` (UUID), `section_name`, `row_label`, `seat_number`, `ticket_code` (VARCHAR(32) UNIQUE), `qr_payload` (TEXT), `status` (`ISSUED`|`VOIDED`), `issued_at` (TIMESTAMPTZ).
- **`idempotency_records`**: `idempotency_key` (VARCHAR(128) PK), `request_hash` (CHAR(64)), `response_status` (INT), `response_body` (JSONB), `expires_at` (TIMESTAMPTZ).
- **`processed_messages`**: `message_id` (UUID PK), `event_type`, `processed_at` (TIMESTAMPTZ).
  - El job de purga elimina filas con `processed_at < NOW() - INTERVAL '7 days'`.
- **`compensation_records`**: `id` (UUID PK), `booking_id` (UUID), `reason` (VARCHAR(32)), `amount_cents` (INT), `created_at` (TIMESTAMPTZ).
- **`outbox_messages`**: `id` (UUID PK), `message_id` (UUID UNIQUE), `event_type` (VARCHAR), `routing_key` (VARCHAR), `correlation_id` (UUID), `payload` (JSONB), `created_at` (TIMESTAMPTZ), `published_at` (TIMESTAMPTZ NULL), `attempts` (INT DEFAULT 0).

### 3.4. `payments_db` (`payments-service`)
- **`payment_transactions`**: `id` (UUID PK), `booking_id` (UUID), `user_id` (UUID), `amount_cents` (INT), `currency` (CHAR(3)), `payment_method` (VARCHAR(32)), `status` (`PENDING`|`APPROVED`|`REJECTED`), `provider_reference` (VARCHAR(64) UNIQUE), `failure_reason` (VARCHAR(64) NULL), `idempotency_key` (VARCHAR(128) UNIQUE), `processed_at` (TIMESTAMPTZ NULL), `created_at`, `updated_at`.
  - Índice único parcial anti-doble-cobro: `CREATE UNIQUE INDEX uq_payment_approved_per_booking ON payment_transactions (booking_id) WHERE status = 'APPROVED';`
- **`idempotency_records`**: `idempotency_key` (VARCHAR(128) PK), `request_hash` (CHAR(64)), `response_status` (INT), `response_body` (JSONB), `expires_at` (TIMESTAMPTZ).
- **`outbox_messages`**: `id` (UUID PK), `message_id` (UUID UNIQUE), `event_type` (VARCHAR), `routing_key` (VARCHAR), `correlation_id` (UUID), `payload` (JSONB), `created_at` (TIMESTAMPTZ), `published_at` (TIMESTAMPTZ NULL), `attempts` (INT DEFAULT 0).

El relay de `outbox_messages` DEBE usar RabbitMQ publisher confirms y solo DEBE escribir `published_at` después de recibir la confirmación del broker. La publicación se realiza en los procesos de los servicios productores (`events-service`, `bookings-service`, `payments-service`).

## 4. Flujo de Compra y Compensación (Secuencia End-to-End)

```mermaid
sequenceDiagram
    actor User as Usuario (React / Next.js)
    participant GW as api-gateway
    participant EVT as events-service
    participant AVL as availability-service
    participant BKG as bookings-service
    participant PAY as payments-service
    participant RMQ as RabbitMQ (ticketing.events)

    User->>GW: GET /api/v1/events
    GW->>EVT: GET /api/v1/events
    EVT-->>User: 200 OK (catálogo publicado)

    User->>GW: GET /api/v1/events/{id}/seats
    GW->>AVL: GET /api/v1/events/{id}/seats
    AVL-->>User: 200 OK (asientos AVAILABLE/RESERVED/SOLD)

    User->>GW: POST /api/v1/bookings (Idempotency-Key)
    GW->>BKG: POST /api/v1/bookings (X-User-Id, Idempotency-Key)
    BKG->>AVL: POST /api/v1/internal/seats/reserve (SELECT FOR UPDATE)
    alt Asientos disponibles
        AVL-->>BKG: 200 OK (asientos en RESERVED)
        BKG->>RMQ: publish booking.created (outbox)
        BKG-->>User: 201 Created (Booking PENDING + expires_at)
    else Conflicto de concurrencia
        AVL-->>BKG: 409 Conflict
        BKG-->>User: 409 Conflict (RFC 7807)
    end

    User->>GW: POST /api/v1/payments (Idempotency-Key, simulation_mode)
    GW->>PAY: POST /api/v1/payments
    PAY->>BKG: GET internal booking lookup (X-Internal-Service-Token)
    BKG-->>PAY: 200 OK (PENDING, monto, expires_at)
    alt Pago aprobado
        PAY->>RMQ: publish payment.approved (outbox)
        PAY-->>User: 201 Created (status: APPROVED)
        RMQ->>BKG: consume payment.approved
        BKG->>BKG: lock booking row; verify PENDING and expires_at > NOW()
        BKG->>AVL: POST /api/v1/internal/seats/confirm (X-Internal-Service-Token)
        alt Confirmación de asientos 200 OK
            AVL-->>BKG: 200 OK (Seats RESERVED -> SOLD)
            BKG->>BKG: Booking PENDING -> CONFIRMED + emitir Tickets QR
            BKG->>RMQ: publish booking.confirmed & ticket.issued (outbox)
            RMQ->>AVL: consume booking.confirmed (respaldo idempotente)
        else Confirmación de asientos 409 Conflict
            AVL-->>BKG: 409 Conflict (booking_id mismatch)
            BKG->>BKG: Booking CANCELLED (SEAT_CONFIRMATION_FAILED) + compensación simulada
            BKG->>RMQ: publish booking.cancelled (outbox)
            RMQ->>AVL: consume booking.cancelled (Seats RESERVED -> AVAILABLE)
        end
    else Pago rechazado
        PAY->>RMQ: publish payment.rejected (outbox)
        PAY-->>User: 201 Created (status: REJECTED)
        RMQ->>BKG: consume payment.rejected
        BKG->>BKG: Booking PENDING -> CANCELLED (PAYMENT_REJECTED, is_active=false)
        BKG->>RMQ: publish booking.cancelled (outbox)
        RMQ->>AVL: consume booking.cancelled (Seats RESERVED -> AVAILABLE)
    end
```

### 4.1. Expiración y cancelación de evento

`bookings-service` es la única autoridad de expiración: su worker marca reservas `PENDING` vencidas como `EXPIRED` con `cancellation_reason = "EXPIRED"` y publica `booking.expired`. `availability-service` no ejecuta temporizadores de liberación; solo reclama asientos expirados durante una nueva reserva con actualización condicional por `current_booking_id` y `reserved_until`.

Cuando `events-service` publica `event.cancelled`, `bookings-service` cancela las reservas `PENDING` con `cancellation_reason = "EVENT_CANCELLED"` y publica `booking.cancelled`. Las reservas `CONFIRMED` también pasan a `CANCELLED` únicamente por este evento, registran reembolso simulado en `compensation_records`, anulan sus entradas (`ISSUED` -> `VOIDED`) y publican `booking.cancelled`. `availability-service` marca el evento como cancelado, bloquea nuevas reservas, conserva los asientos `SOLD` como `SOLD` y libera los `RESERVED` al consumir los `booking.cancelled` derivados.

## 5. Arquitectura de Concurrencia

1. **Capa 1 — Redis Distributed Lock (coordinación rápida):**
   - Antes de abrir la transacción en `availability-service`, se intentan adquirir locks `lock:seat:{seatId}` en orden ascendente de `seatId` con `SET key token NX EX 5`.
   - En `payments-service`, se adquiere `lock:payment:booking:{bookingId}` con TTL de `10s`.
   - Liberación segura mediante script Lua comparando el `token` propietario. Si Redis falla, se registra advertencia y se delega la protección a PostgreSQL.
2. **Capa 2 — PostgreSQL `SELECT ... FOR UPDATE` (consistencia transaccional):**
   - `SET LOCAL lock_timeout = '3s'`.
   - Consulta ordenada: `SELECT * FROM seats WHERE event_id = ? AND id IN (...) ORDER BY id ASC FOR UPDATE`.
   - Validación de que cada fila tenga `status = 'AVAILABLE'` o (`status = 'RESERVED'` y `reserved_until < NOW()` con `current_booking_id` expirado), y `event_cancelled = FALSE`.
   - El reclamo de un asiento expirado usa actualización condicional que exige el `current_booking_id` observado bajo bloqueo; un lock timeout responde `503 Service Unavailable` con `Retry-After`.
3. **Capa 3 — Restricciones de unicidad e índices parciales:**
   - Garantizan a nivel de motor de base de datos que jamás existan dos `booking_items` activos para el mismo `seat_id` ni dos pagos `APPROVED` para el mismo `booking_id`.
4. **Capa 4 — Idempotencia (`Idempotency-Key`):**
   - `IdempotencyKeyMiddleware` en `bookings-service` y `payments-service` calcula `SHA-256` del payload, consulta `idempotency_records` (y caché Redis) y aplica: `400` si falta la clave, `200` con respuesta persistida si clave y payload coinciden, `409` si la clave coincide con payload distinto.
5. **Capa 5 — Worker de expiración sin contención:**
   - Comando Artisan programado cada 30 segundos en `bookings-worker`: selecciona lotes de hasta 100 reservas con `SELECT id FROM bookings WHERE status = 'PENDING' AND expires_at <= NOW() FOR UPDATE SKIP LOCKED LIMIT 100`, actualiza `status = 'EXPIRED'`, `cancellation_reason = 'EXPIRED'` y `booking_items.is_active = FALSE`, y publica `booking.expired` hacia RabbitMQ mediante outbox. `availability-service` NO tiene worker de expiración.

## 6. Estándares Transversales

### 6.1. Manejo Centralizado de Errores (RFC 7807)
Todos los servicios y el `api-gateway` registran un `ExceptionHandler` uniforme que retorna `Content-Type: application/problem+json`:
```json
{
  "type": "https://ticketing.local/errors/seat-conflict",
  "title": "Asiento ya reservado",
  "status": 409,
  "detail": "Uno o más asientos solicitados ya no están disponibles.",
  "instance": "/api/v1/bookings",
  "correlation_id": "9d8f4b2a-3f5c-4d7c-9f2a-1e2f3a4b5c6d",
  "errors": {
    "unavailable_seat_ids": ["uuid-2"]
  }
}
```

### 6.2. Persistencia con ORM y Validación mediante DTOs
- **ORM:** Todos los microservicios utilizan **Eloquent ORM** (nativo de Laravel) con UUIDs (`HasUuids`), casts tipados y transacciones explícitas (`DB::transaction`).
- **Encapsulamiento:** Los modelos Eloquent no se consultan directamente desde los controladores ni se exponen crudos en las respuestas HTTP; se encapsulan detrás de servicios/repositorios de dominio y se serializan mediante `JsonResource` / DTOs.
- **Concurrencia en ORM:** Los bloqueos pesimistas se expresan explícitamente con `->orderBy('id')->lockForUpdate()` y `->lock('for update skip locked')`, junto con `DB::statement("SET LOCAL lock_timeout = '3s'")`.
- **DTOs:** Cada endpoint utiliza `FormRequest` de Laravel + clases DTO inmutables (`readonly class CreateBookingDto`) para desacoplar la capa HTTP de los casos de uso de dominio.

### 6.3. Documentación Swagger / OpenAPI
- Cada microservicio genera su especificación OpenAPI 3.1 mediante `darkaonline/l5-swagger` (anotaciones OpenAPI en controladores y DTOs).
- El `api-gateway` agrega o enlaza las especificaciones en `/api/docs` para consulta unificada.

### 6.4. Seeders de Datos Simulados
- **`api-gateway`**: 5 usuarios de prueba (`admin@ticketing.test`, `user1@ticketing.test` ... `user4@ticketing.test`) con contraseñas conocidas para pruebas y login en React / Next.js.
- **`events-service`**: 3 organizadores ficticios y 6 eventos iniciales (2 conciertos, 2 eventos deportivos, 2 espectáculos), cada uno con localidades `VIP`, `GENERAL` y `TRIBUNA` (filas `A..E`, asientos `1..10` o `1..20`).
- **`availability-service`**: sincronización automática vía evento `event.seats.initialized` al ejecutar el seeder o comando de bootstrap `php artisan ticketing:bootstrap`.

### 6.5 Pipeline de middleware

La matriz normativa está en `service-communication` §3.1. El orden de ejecución DEBE ser el siguiente:

**Gateway:**
`CorrelationIdMiddleware -> RequestLoggingMiddleware -> ForceJsonResponseMiddleware -> SimulatedBearerAuthMiddleware -> BlockInternalRoutesMiddleware -> proxy`

**Servicios:**
`CorrelationIdMiddleware -> RequestLoggingMiddleware -> ForceJsonResponseMiddleware -> [ValidateInternalServiceTokenMiddleware en rutas internas] -> [RequireUserContextMiddleware en rutas protegidas] -> [IdempotencyKeyMiddleware en rutas mutables] -> [EnsureResourceOwnerMiddleware en rutas de recurso] -> controller -> manejador RFC 7807`

**Consumidores:**
`ValidateEventEnvelopeMiddleware -> RabbitMqDeduplicationMiddleware -> handler -> RetryAndDlqMiddleware`

El gateway NO DEBE reenviar los encabezados `X-User-Id` ni `X-User-Role` proporcionados por el cliente. Los servicios downstream NO DEBEN confiar en esos encabezados desde ninguna fuente distinta del gateway o de la red interna. `ValidateInternalServiceTokenMiddleware` DEBE usar comparación en tiempo constante y las tablas `processed_messages` DEBEN conservar mensajes al menos 7 días con job de purga.

### 6.6 Outbox transaccional

Los servicios productores escriben `outbox_messages` en la misma transacción que el cambio de estado de dominio. El relay consulta filas con `published_at IS NULL`, publica con RabbitMQ publisher confirms, incrementa `attempts` y escribe `published_at` solo tras la confirmación. El broker entrega al menos una vez; los consumidores deduplican por `message_id` en `processed_messages` dentro de la transacción de negocio.

## 7. Estrategia de Pruebas y Documentación API

1. **Pruebas Unitarias, de Integración y Concurrencia (PHPUnit):**
   - Ejecutadas por microservicio contra PostgreSQL de pruebas.
   - Cubren CRUD de eventos, transiciones de estado, atomicidad multi-asiento, expiración, confirmación sincrónica de asientos, compensación por cancelación de evento, idempotencia, firma HMAC de tickets, deduplicación de mensajes, outbox, middleware y escenarios de concurrencia (competencia por asiento, pagos duplicados, carrera de expiración y lock timeout).
2. **Documentación Interactiva (Swagger / OpenAPI 3.1):**
   - Generada con `darkaonline/l5-swagger` en cada microservicio y agregada en `api-gateway` (`/api/docs`) para explorar y probar endpoints directamente desde el navegador.
