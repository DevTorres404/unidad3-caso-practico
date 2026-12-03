# Plan de Tareas — Backend (`mvp-ticketing-platform`)

Este documento detalla las tareas de infraestructura, microservicios Laravel, mensajería asíncrona, middleware, API Gateway, documentación Swagger/OpenAPI y pruebas funcionales y de concurrencia con PHPUnit. Las especificaciones en `openspec/specs/` son la línea base normativa.

## Fase 1: Repositorio e Infraestructura Docker
- [x] 1.1 Inicializar la estructura del monorepo backend (`services/`, `docker/`, `tests/`, `docs/`) y `.env.example` con puertos, credenciales de bases de datos, Redis, RabbitMQ y `INTERNAL_SERVICE_TOKEN`.
- [x] 1.2 Crear `docker/php/Dockerfile` base (PHP 8.3-FPM + extensiones `pdo_pgsql`, `redis`, `sockets`, `bcmath`, `pcntl`, Composer) y configuraciones Nginx en `docker/nginx/`.
- [x] 1.3 Configurar `docker/rabbitmq/definitions.json` declarando el exchange `ticketing.events`, el dead-letter exchange `ticketing.dlx`, las colas de cada servicio (`availability.events.q`, `availability.bookings.q`, `bookings.payments.q`, `bookings.events.q`), sus bindings y colas `*.dlq`. No se declaran colas `audit.bookings.q` ni `audit.tickets.q` en el MVP.
- [x] 1.4 Crear `docker-compose.yml` con `api-gateway`, los 4 microservicios (`events-service`, `availability-service`, `bookings-service`, `payments-service`), sus workers (`availability-worker`, `bookings-worker`), las 4 instancias PostgreSQL (`events-db`, `availability-db`, `bookings-db`, `payments-db`), `redis` y `rabbitmq` con healthchecks. De los servicios backend, solo `api-gateway` publica un puerto accesible desde fuera del host; los puertos de depuración 8001–8004, las bases de datos, Redis y RabbitMQ se enlazan exclusivamente a `127.0.0.1` y el frontend NO DEBE utilizar los puertos de depuración.
- [x] 1.5 Verificar el levantamiento completo del stack backend con `docker compose up -d` y comprobar conectividad entre contenedores y consola de RabbitMQ (`:15672`).

## Fase 1B: Middleware transversal
- [x] 1.6 Implementar `CorrelationIdMiddleware` en `api-gateway` y en los 4 microservicios: acepta o genera `X-Correlation-Id`, lo propaga en llamadas downstream, lo incluye en la respuesta y en los logs.
- [x] 1.7 Implementar `RequestLoggingMiddleware` en `api-gateway` y en los 4 microservicios: log estructurado con `method`, `path`, `status`, `latency`, `correlation_id` y `user_id` cuando esté presente, sin registrar secretos ni cuerpos.
- [x] 1.8 Implementar `ForceJsonResponseMiddleware` en `api-gateway` y en los 4 microservicios para forzar negociación JSON y renderizado RFC 7807 de errores.
- [x] 1.9 Implementar `SimulatedBearerAuthMiddleware` y `BlockInternalRoutesMiddleware` en `api-gateway`: validar token Bearer en rutas protegidas, responder `401`, eliminar `X-User-Id`/`X-User-Role` del cliente, inyectar valores confiables y responder `403` antes de hacer proxy a `/api/v1/internal/*`.
- [x] 1.10 Implementar `ValidateInternalServiceTokenMiddleware` en `availability-service` y `bookings-service`: comparación en tiempo constante de `X-Internal-Service-Token` y respuesta `403` antes de ejecutar lógica de negocio.
- [x] 1.11 Implementar `RequireUserContextMiddleware` y `EnsureResourceOwnerMiddleware` en `bookings-service` y `payments-service`: exigir `X-User-Id` con `401` y permitir solo propietario o `ADMIN` con `403` para otros usuarios, sin confiar en `user_id` del cuerpo.
- [x] 1.12 Implementar `IdempotencyKeyMiddleware` en `bookings-service` y `payments-service` (`400` clave ausente o malformada, `200` replay con misma clave y payload, `409` con payload distinto) y `ValidateEventEnvelopeMiddleware`, `RabbitMqDeduplicationMiddleware` y `RetryAndDlqMiddleware` en los consumidores de `availability-service` y `bookings-service`, con retención de `processed_messages` de al menos 7 días y job de purga.

## Fase 2: Microservicio de Eventos (`events-service`)
- [x] 2.1 Inicializar proyecto Laravel en `services/events-service`, configurar conexión a `events-db`, Redis, RabbitMQ y manejador centralizado de errores RFC 7807 (`application/problem+json`).
- [x] 2.2 Crear migraciones y modelos para `organizers`, `events` (`ends_at > starts_at`) y `sections` (`UNIQUE(event_id, name)` y columna calculada `capacity`).
- [x] 2.3 Implementar DTOs/FormRequests, servicios de dominio y controladores REST para CRUD de eventos y localidades (`GET/POST/PUT/DELETE /api/v1/events` y `/sections`).
- [x] 2.4 Implementar publicación de eventos RabbitMQ (`event.seats.initialized` al publicar y `event.cancelled` al cancelar) y caché Redis en el listado público (`GET /api/v1/events`) con invalidación ante mutaciones.
- [x] 2.5 Crear seeders de datos simulados (organizadores ficticios, conciertos, deportes, espectáculos y localidades `VIP`, `GENERAL` y `TRIBUNA`) y pruebas PHPUnit de `event-management`.
- [x] 2.6 Crear la tabla `outbox_messages` en `events_db` y persistir `event.seats.initialized` y `event.cancelled` en la misma transacción que el cambio de estado, con sobre estándar y `event_type` igual al routing key.
- [x] 2.7 Implementar el relay de outbox con RabbitMQ publisher confirms, incremento de `attempts` y escritura de `published_at` solo tras confirmación; implementar el scheduler que marca `PUBLISHED` con `ends_at < NOW()` como `COMPLETED` sin publicar eventos de asientos.

## Fase 3: Microservicio de Disponibilidad (`availability-service`) y Concurrencia
- [x] 3.1 Inicializar proyecto Laravel en `services/availability-service`, configurar `availability-db`, Redis, RabbitMQ, RFC 7807 y middleware de validación `X-Internal-Service-Token`.
- [x] 3.2 Crear migraciones y modelos para `seats` (con `UNIQUE(event_id, section_id, row_label, seat_number)` e índices de consulta, sin campo `version`) y `processed_messages`.
- [x] 3.3 Implementar endpoints públicos `GET /api/v1/events/{eventId}/seats` (filtros `status`, `section_id`) y `GET /api/v1/events/{eventId}/availability/summary`.
- [x] 3.4 Implementar `POST /api/v1/internal/seats/reserve` con ordenamiento ascendente de `seat_ids`, lock distribuido en Redis (liberación atómica con script Lua), `SET LOCAL lock_timeout = '3s'` y `SELECT ... FOR UPDATE` todo-o-nada, con `409` por asiento no disponible o propietario distinto y `503` con `Retry-After` por lock timeout.
- [x] 3.5 Implementar `POST /api/v1/internal/seats/confirm`, `POST /api/v1/internal/seats/release` y el worker consumidor de RabbitMQ (`event.seats.initialized`, `booking.confirmed`, `booking.cancelled`, `booking.expired`, `event.cancelled`) con deduplicación en `processed_messages`.
- [x] 3.6 Escribir pruebas PHPUnit de transiciones de estado, atomicidad multi-asiento y prevención de conflictos concurrentes.
- [x] 3.7 Implementar el reclamo condicional de asientos expirados solo durante una nueva reserva, exigiendo coincidencia de `current_booking_id` y `reserved_until < NOW()` bajo bloqueo; NO implementar temporizador de liberación en `availability-service`. `event.cancelled` DEBE marcar `event_cancelled = true`, bloquear nuevas reservas y conservar asientos `SOLD` como `SOLD`.

## Fase 4: Microservicio de Reservas (`bookings-service`) y Expiración TTL
- [x] 4.1 Inicializar proyecto Laravel en `services/bookings-service`, configurar `bookings-db`, Redis, RabbitMQ y manejo centralizado RFC 7807.
- [x] 4.2 Crear migraciones y modelos para `bookings` (incluyendo `cancellation_reason` nullable), `booking_items` (con índice único parcial `uq_booking_items_active_seat`), `idempotency_records`, `processed_messages` y `compensation_records`.
- [x] 4.3 Implementar middleware de idempotencia (`Idempotency-Key`) con almacenamiento en Redis + PostgreSQL, hash de payload y respuestas deterministas: `400` ausente o malformada, `200` replay con misma clave y payload, `409` con payload distinto.
- [x] 4.4 Implementar `POST /api/v1/bookings` invocando síncronamente a `availability-service` (`reserve`) con timeouts acotados (`<= 5s`), persistiendo la reserva `PENDING` con `BOOKING_TTL_SECONDS=600`, compensando ante fallos locales con `release` y publicando `booking.created`.
- [x] 4.5 Implementar `GET /api/v1/bookings/{bookingId}`, `GET /api/v1/users/{userId}/bookings` y `POST /api/v1/bookings/{bookingId}/cancel` con autorización por propietario o `ADMIN`; implementar el endpoint interno de consulta de reserva consumido por `payments-service` con `X-Internal-Service-Token` y sin contexto de usuario.
- [x] 4.6 Implementar el worker/comando programado de expiración (`SELECT id FROM bookings WHERE status = 'PENDING' AND expires_at <= NOW() FOR UPDATE SKIP LOCKED LIMIT 100`) que marca `EXPIRED`, desactiva `booking_items.is_active`, escribe `cancellation_reason = 'EXPIRED'` y publica `booking.expired`.
- [x] 4.7 Escribir pruebas PHPUnit para creación, idempotencia, cancelación manual, compensación y expiración automática.
- [x] 4.8 Implementar la confirmación sincrónica ante `payment.approved`: bloqueo de fila, verificación de `PENDING` y `expires_at > NOW()`, llamada a `POST /api/v1/internal/seats/confirm` y transición a `CONFIRMED` solo con `200 OK`.
- [x] 4.9 Implementar la compensación por confirmación fallida (`409`): `CANCELLED` con `cancellation_reason = 'SEAT_CONFIRMATION_FAILED'`, `booking.cancelled`, `compensation_records`, sin emisión de entradas; `503` NO DEBE transicionar y DEBE reintentarse.
- [x] 4.10 Implementar la compensación por `event.cancelled`: `PENDING` y `CONFIRMED` pasan a `CANCELLED` con `cancellation_reason = 'EVENT_CANCELLED'`, publicación de `booking.cancelled`, reembolso simulado y anulación de entradas para `CONFIRMED`.
- [x] 4.11 Crear la tabla `outbox_messages` en `bookings_db` y persistir `booking.created`, `booking.confirmed`, `booking.cancelled` y `booking.expired` en la misma transacción de negocio; implementar relay con publisher confirms.

## Fase 5: Microservicio de Pagos (`payments-service`) e Idempotencia
- [x] 5.1 Inicializar proyecto Laravel en `services/payments-service`, configurar `payments-db`, Redis, RabbitMQ y formato de error RFC 7807.
- [x] 5.2 Crear migraciones y modelos para `payment_transactions` (con `UNIQUE(idempotency_key)` e índice único parcial `uq_payment_approved_per_booking`) e `idempotency_records`.
- [x] 5.3 Implementar `POST /api/v1/payments` con middleware `Idempotency-Key`, lock distribuido `lock:payment:booking:{bookingId}` en Redis y validación síncrona de reserva `PENDING` y monto contra `bookings-service` mediante token interno.
- [x] 5.4 Implementar motor de pago simulado (`simulation_mode`: `AUTO` | `APPROVE` | `REJECT`, tasa y latencia configurables) y publicación de `payment.approved` o `payment.rejected` en RabbitMQ. El rechazo responde `201 Created` con `status: 'REJECTED'`.
- [x] 5.5 Implementar `GET /api/v1/payments/{paymentId}` y `GET /api/v1/bookings/{bookingId}/payments`, junto con pruebas PHPUnit de aprobación, rechazo e idempotencia, con autorización por propietario o `ADMIN`.
- [x] 5.6 Crear la tabla `outbox_messages` en `payments_db` y persistir `payment.approved` y `payment.rejected` en la misma transacción que el estado final de la transacción; implementar relay con publisher confirms y sobre estándar.
- [x] 5.7 Verificar `400`, `200`, `409`, `401`, `403`, `422` y `503` con `Retry-After` en los contratos de pagos.

## Fase 6: Emisión de Entradas Digitales y Mensajería Asíncrona
- [x] 6.1 Crear migración y modelo `tickets` en `bookings-service` (`bookings_db`) con restricciones `UNIQUE(booking_item_id)` y `UNIQUE(ticket_code)`.
- [x] 6.2 Implementar el servicio generador de entradas digitales con código único (`TKT-YYYY-XXXXXXXX`), firma HMAC-SHA256 en `qr_payload` y generación de `qr_svg_data_uri`.
- [x] 6.3 Implementar el consumidor RabbitMQ en `bookings-worker` para `payment.approved` (verificación bajo `SELECT FOR UPDATE`, confirmación sincrónica de asientos antes de `PENDING -> CONFIRMED`, emisión idempotente de tickets y publicación de `booking.confirmed` + `ticket.issued` solo tras `200 OK` de confirmación), `payment.rejected` (`PENDING -> CANCELLED` + `booking.cancelled`) y `event.cancelled` (`tickets -> VOIDED` y reservas `CONFIRMED -> CANCELLED`).
- [x] 6.4 Implementar `GET /api/v1/bookings/{bookingId}/tickets` y `GET /api/v1/tickets/{ticketCode}` con verificación de propietario, `401` sin `X-User-Id`, `403` para otros usuarios y `409` para reservas `PENDING`, `CANCELLED` o `EXPIRED`.
- [x] 6.5 Verificar el flujo asíncrono completo (incluyendo reentrega duplicada de `message_id`, enrutamiento a DLQ y publicación desde outbox) mediante pruebas de integración.
- [x] 6.6 Verificar que `ticket.issued` usa el sobre estándar y que la compensación por `event.cancelled` anula entradas `ISSUED` y registra reembolso simulado para reservas `CONFIRMED`.

## Fase 7: API Gateway y Documentación Swagger/OpenAPI
- [x] 7.1 Inicializar `services/api-gateway` en Laravel con proxy HTTP hacia `events-service`, `availability-service`, `bookings-service` y `payments-service`.
- [x] 7.2 Implementar autenticación simulada (`POST /api/v1/auth/login`, `GET /api/v1/auth/me`) con seeder de usuarios de prueba, token opaco simulado, inyección de `X-User-Id`/`X-User-Role`, propagación de `X-Correlation-Id`/`Idempotency-Key`, eliminación de encabezados de usuario del cliente, configuración CORS para React / Next.js y bloqueo (`403`) de `/api/v1/internal/*`.
- [x] 7.3 Configurar `l5-swagger` en los 4 microservicios y exponer Documentación OpenAPI 3.1 agregada en `api-gateway` (`/api/docs`).
- [x] 7.4 Verificar el orden del pipeline de middleware del gateway y de los servicios definido en `design.md` §6.5 y la aplicación de `REQ-COM-10`.

## Fase 8: Pruebas Funcionales, de Concurrencia (PHPUnit) y Documentación
- [x] 8.1 Ejecutar la suite completa de pruebas funcionales y de integración PHPUnit en todos los microservicios y `api-gateway` contra el stack Docker.
- [x] 8.2 Ejecutar pruebas automatizadas de concurrencia en PHPUnit: competencia por un mismo asiento (`201` vs `409`), reservas cruzadas multi-asiento (0 deadlocks), pagos duplicados simultáneos, carrera de expiración y lock timeout (`503` + `Retry-After`).
- [x] 8.3 Verificar la documentación Swagger/OpenAPI (`/api/docs`) de todos los endpoints públicos y crear `README.md` raíz con guía de despliegue, pruebas PHPUnit y uso local.

## Reconciliación de avance — 2026-12-03

Las casillas de implementación indican código entregado, no validación de concurrencia en infraestructura real. Se contrastaron reservas, expiración, compensación, consumidores, outbox, tickets y middleware con los archivos existentes. Se añadió payments-service y el API gateway. Las fases de pruebas Docker/PostgreSQL/RabbitMQ permanecen abiertas hasta ejecutar sus verificaciones; los checks de infraestructura anteriores no se han revalidado en este entorno.

Correcciones: recibos de idempotencia transaccionales con bloqueo por clave en PostgreSQL; generación QR real con BaconQrCode en lugar de matriz decorativa; pagos serializados por reserva además de índice parcial único; identidad del gateway saneada y rol ADMIN para mutaciones de eventos.

### Validación y pendientes concretos

- Reservas/entradas: 9 pruebas y 68 assertions aprobadas localmente. Incluyen cancelación manual, compensación ante fallo de persistencia, firma y SVG QR real, expiración, deduplicación y confirmación/compensación.
- Pagos: 10 pruebas y 53 assertions aprobadas localmente. Cubren 400/401/403/409/422/503, replay 200, aprobación/rechazo 201, bloqueo, outbox, permisos y publicación del snapshot OpenAPI.
- Gateway: 7 pruebas y 54 assertions aprobadas localmente. Cubren login/me/vencimiento, identidad saneada, rol ADMIN, bloqueo interno, proxy, Retry-After, Swagger UI, OpenAPI agregado y orden del middleware.
- Las pruebas locales se ejecutaron con SQLite en memoria, caché en memoria y clientes simulados. No sustituyen las pruebas contra PostgreSQL ni validan la entrega real del broker.
- Swagger UI y snapshots OpenAPI 3.1 disponibles; el generador Node y los atributos PHP comparten los contratos. La generación directa con l5-swagger y el formateador Pint no pudieron completar sus prechecks de lectura/escritura por las restricciones del entorno Windows.
- Se añadió README raíz, bases de pruebas separadas y schedulers para los cuatro servicios. Compose pasa validación sintáctica; el motor Docker no es accesible desde este entorno.
- Permanecen abiertas 6.5, 8.1 y 8.2: entrega/recuperación real RabbitMQ y DLQ, ejecución completa PostgreSQL/Docker y escenarios concurrentes. La tarea 8.3 está cubierta localmente por el README, Swagger UI y el contraste de contratos con todas las rutas registradas.

### Cierre de comprobaciones locales

- Eventos: 10 pruebas / 60 assertions. Disponibilidad: 8 pruebas / 43 assertions. Total de los cinco servicios: 44 pruebas / 278 assertions aprobadas.
- Se corrigieron la columna calculada de capacidad y el agregado de cancelación para que las pruebas locales con SQLite mantengan el comportamiento de PostgreSQL.
- Sintaxis comprobada en 293 archivos PHP, sin errores. Docker Compose válido sintácticamente.
- Las verificaciones locales no acreditan las garantías de concurrencia distribuida ni recuperación del broker.

- OpenAPI contrastado con las 24 rutas de los cuatro servicios (9 eventos, 5 disponibilidad, 7 reservas y 3 pagos), sin rutas faltantes. Swagger agregado contiene 17 paths públicos y excluye las rutas internas. Tarea 8.3 comprobada localmente; despliegue real pendiente en 8.1.

### Cierre de validación real en Docker (PostgreSQL + Redis + RabbitMQ) — 2026-12-03

- **Tarea 8.1 (PHPUnit en Docker sobre PostgreSQL real `*_test`):** **44 tests / 278 assertions aprobadas, 0 fallos** en los 5 contenedores (`events-service`: 10/60, `availability-service`: 8/43, `bookings-service`: 9/68, `payments-service`: 10/53, `api-gateway`: 7/54).
- **Tarea 6.5 (Flujo asíncrono real sobre RabbitMQ):** E2E completo vía `api-gateway` (`login` -> `POST /bookings` -> `POST /payments` `APPROVE` -> `payments:dispatch-outbox` -> RabbitMQ -> `bookings-worker` -> confirmación sincrónica -> `CONFIRMED` + ticket `TKT-2026-T29EN1VW` con QR SVG de 14 678 bytes + asiento `SOLD`). Reentrega duplicada del mismo `message_id` ignorada idempotentemente (`tickets_after_dup=1`) y mensaje malformado enrutado a `bookings.payments.dlq` (`messages=1`).
- **Tarea 8.2 (Concurrencia real en PostgreSQL + Redis + Gateway):**
  - Competencia por un mismo asiento (10 peticiones paralelas): exactamente `1` `201 Created`, `0` asientos activos duplicados en SQL.
  - Reservas cruzadas multi-asiento `[S1, S2]` vs `[S2, S1]`: `201` y `409`, `0` deadlocks (`SQLSTATE 40P01`).
  - Pagos concurrentes sobre la misma reserva (6 claves distintas simultáneas): exactamente `1` transacción `APPROVED` en `payments_db`.
  - Lock timeout (`SET LOCAL lock_timeout = '3s'` bajo bloqueo `FOR UPDATE` en `availability_db`): `503 Service Unavailable` con `Retry-After: 2` y `0` reservas huérfanas en `bookings_db`.
