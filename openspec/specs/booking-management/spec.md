# Especificación: `booking-management`

## 1. Propósito y Servicio Propietario

- **Propósito:** Administrar el ciclo de vida completo de las reservas de entradas: creación de reservas temporales, asociación usuario-asientos, control de expiración por TTL, confirmación tras pago aprobado con verificación sincrónica de asientos, cancelación manual, por pago rechazado, por fallo de confirmación o por cancelación de evento, y liberación garantizada de asientos.
- **Servicio propietario:** `bookings-service` (Laravel, base de datos `bookings_db` en PostgreSQL).
- **Dependencias:** Invoca síncronamente a `availability-service` para bloquear y confirmar asientos; consume `payment.approved`, `payment.rejected` y `event.cancelled` desde RabbitMQ; publica eventos de estado de reserva y dispara la generación de entradas digitales (`ticket-generation`).
- **Middleware obligatorio:** `CorrelationIdMiddleware`, `RequestLoggingMiddleware`, `ForceJsonResponseMiddleware`, `ValidateInternalServiceTokenMiddleware`, `RequireUserContextMiddleware`, `EnsureResourceOwnerMiddleware`, `IdempotencyKeyMiddleware`, `ValidateEventEnvelopeMiddleware`, `RabbitMqDeduplicationMiddleware`, `RetryAndDlqMiddleware` (matriz normativa en `service-communication` §3.1).

## 2. Entidades de Dominio, Máquina de Estados e Invariantes

### Entidades principales
- **Booking:** `id` (UUID), `user_id` (UUID), `event_id` (UUID), `status` (`PENDING` | `CONFIRMED` | `CANCELLED` | `EXPIRED`), `total_amount_cents` (entero positivo), `currency` (`USD`), `expires_at` (timestamp UTC), `confirmed_at` (timestamp UTC nullable), `cancelled_at` (timestamp UTC nullable), `cancellation_reason` (string nullable), `idempotency_key` (string único), `created_at`, `updated_at`.
- **BookingItem:** `id` (UUID), `booking_id` (UUID), `seat_id` (UUID), `section_id` (UUID), `row_label` (string), `seat_number` (entero), `unit_price_cents` (entero positivo).

Los valores permitidos de `cancellation_reason` son: `USER_CANCELLED`, `PAYMENT_REJECTED`, `EVENT_CANCELLED`, `SEAT_CONFIRMATION_FAILED`, `EXPIRED`.

### Máquina de estados de `Booking`
- `PENDING` -> `CONFIRMED` (solo si el pago es `APPROVED`, la reserva no ha expirado y `POST /api/v1/internal/seats/confirm` responde `200 OK`)
- `PENDING` -> `CANCELLED` (por cancelación explícita del usuario, pago `REJECTED`, fallo de confirmación de asientos o `event.cancelled`)
- `PENDING` -> `EXPIRED` (cuando `NOW() >= expires_at` sin confirmación)
- `CONFIRMED` -> `CANCELLED` (únicamente por `event.cancelled`, con reembolso simulado y anulación de entradas)
- `CANCELLED` -> estado terminal
- `EXPIRED` -> estado terminal

### Invariantes
1. Una reserva DEBE contener al menos 1 asiento y como máximo un límite configurable por solicitud (`MAX_SEATS_PER_BOOKING`, por defecto `10`).
2. `total_amount_cents` DEBE ser igual a la suma exacta de `unit_price_cents` de sus `BookingItem`.
3. El índice único parcial en `booking_items` DEBE impedir que un mismo `seat_id` pertenezca simultáneamente a dos reservas activas (`PENDING` o `CONFIRMED`).
4. Una reserva en estado `EXPIRED` o `CANCELLED` NO DEBE poder transicionar a `CONFIRMED`.
5. Toda solicitud `POST /api/v1/bookings` DEBE ser idempotente mediante el encabezado `Idempotency-Key`.
6. `bookings-service` es la única autoridad de expiración de reservas; `availability-service` NO DEBE liberar asientos mediante un temporizador propio.
7. Ninguna reserva DEBE transicionar a `CONFIRMED` ni emitir entradas sin una respuesta `200 OK` de `POST /api/v1/internal/seats/confirm`.

## 3. Requisitos Normativos

- **REQ-BKG-01:** Al recibir `POST /api/v1/bookings`, `IdempotencyKeyMiddleware` DEBE exigir `Idempotency-Key`; ausente o malformada DEBE responder `400 Bad Request`. El servicio DEBE calcular el hash del payload, validar el DTO (`event_id`, `seat_ids[]`) con errores `422 Unprocessable Entity`, y calcular `expires_at = NOW() + BOOKING_TTL_SECONDS` (por defecto 600 segundos). Misma clave con mismo payload DEBE responder `200 OK` con la respuesta original almacenada; misma clave con payload distinto DEBE responder `409 Conflict`.
- **REQ-BKG-02:** Antes de persistir la reserva en estado `PENDING`, el servicio DEBE solicitar a `availability-service` (`POST /api/v1/internal/seats/reserve`) el bloqueo atómico de los asientos solicitados.
- **REQ-BKG-03:** Si el bloqueo en `availability-service` falla por asiento no disponible o desajuste de propietario con `409 Conflict`, `bookings-service` NO DEBE persistir una reserva activa y DEBE retornar `409 Conflict` con detalle RFC 7807. Si falla por lock timeout o indisponibilidad temporal, DEBE retornar `503 Service Unavailable` con `Retry-After`.
- **REQ-BKG-04:** Si la persistencia local en `bookings_db` falla después de haber bloqueado asientos en `availability-service`, el servicio DEBE ejecutar compensación inmediata llamando a `POST /api/v1/internal/seats/release` con `reason = "COMPENSATION"` y NO DEBE publicar `booking.created`.
- **REQ-BKG-05:** `bookings-service` es la única autoridad para expirar reservas. Su worker programado cada 30 segundos DEBE detectar reservas `PENDING` con `expires_at <= NOW()`, marcarlas como `EXPIRED` con `cancellation_reason = "EXPIRED"` dentro de una transacción con `SELECT FOR UPDATE SKIP LOCKED`, y publicar `booking.expired` para que `availability-service` libere los asientos. `availability-service` NO DEBE ejecutar un temporizador propio de liberación.
- **REQ-BKG-06:** Al consumir `payment.approved`, el servicio DEBE verificar bajo bloqueo pesimista de fila que la reserva está `PENDING` y vigente (`expires_at > NOW()`). A continuación DEBE invocar síncronamente `POST /api/v1/internal/seats/confirm`. Solo si la respuesta es `200 OK`, la reserva DEBE transicionar a `CONFIRMED`, publicar `booking.confirmed` y emitir entradas. Si la respuesta es `409 Conflict`, DEBE transicionar a `CANCELLED` con `cancellation_reason = "SEAT_CONFIRMATION_FAILED"`, publicar `booking.cancelled`, registrar reembolso/compensación simulada y NO DEBE emitir entradas. Si la respuesta es `503 Service Unavailable`, NO DEBE transicionar y el mensaje DEBE reintentarse según REQ-COM-06.
- **REQ-BKG-07:** Si `payment.approved` llega para una reserva que ya está en estado `EXPIRED` o `CANCELLED`, el servicio NO DEBE confirmarla, NO DEBE emitir entradas y DEBE registrar compensación simulada.
- **REQ-BKG-08:** Al consumir `payment.rejected` sobre una reserva `PENDING`, el servicio DEBE transicionar a `CANCELLED` con `cancellation_reason = "PAYMENT_REJECTED"` y publicar `booking.cancelled`. Al recibir `POST /api/v1/bookings/{bookingId}/cancel` sobre una reserva `PENDING`, DEBE transicionar a `CANCELLED` con `cancellation_reason = "USER_CANCELLED"` y publicar `booking.cancelled`.
- **REQ-BKG-09:** El servicio DEBE permitir consultar una reserva por ID y el historial de reservas de un usuario. La identidad DEBE provenir del encabezado confiable `X-User-Id` inyectado por el gateway y aplicado por `RequireUserContextMiddleware` y `EnsureResourceOwnerMiddleware`. Sin `X-User-Id` DEBE responder `401 Unauthorized`; si el recurso no pertenece al usuario y el rol no es `ADMIN`, DEBE responder `403 Forbidden`.
- **REQ-BKG-10:** La ruta interna de consulta de reserva definida en la sección 5 DEBE ser consumida por `payments-service` según REQ-PAY-03. DEBE exigir `X-Internal-Service-Token`, responder `200 OK` con la representación de la reserva, `404 Not Found` si no existe y `403 Forbidden` si el token está ausente o es inválido.
- **REQ-BKG-11:** Al consumir `event.cancelled`, el servicio DEBE cancelar las reservas afectadas. Las reservas `PENDING` DEBEN transicionar a `CANCELLED` con `cancellation_reason = "EVENT_CANCELLED"` y publicar `booking.cancelled`. Las reservas `CONFIRMED` DEBEN transicionar a `CANCELLED` únicamente por este evento, con la misma razón, registro de reembolso/compensación simulada, anulación de entradas y publicación de `booking.cancelled`; sus asientos `SOLD` permanecen `SOLD` para trazabilidad.
- **REQ-BKG-12:** El evento asíncrono `booking.confirmed` permanece como respaldo idempotente para que `availability-service` marque asientos como `SOLD`; NO DEBE utilizarse para autorizar la transición local ni la emisión de entradas.
- **REQ-BKG-13:** Todo evento publicado DEBE usar el sobre estándar de REQ-COM-04 con `event_type` igual al routing key y DEBE persistirse en `outbox_messages` según REQ-COM-09.

## 4. Escenarios de Aceptación

### Escenario 1: Creación exitosa de reserva temporal
- **Dado** un usuario autenticado y dos asientos disponibles (`A-1`, `A-2`) del evento `E1`
- **Cuando** el usuario envía `POST /api/v1/bookings` con `Idempotency-Key: key-001` y `seat_ids: [A-1, A-2]`
- **Entonces** el servicio bloquea los asientos en `availability-service`, persiste la reserva en estado `PENDING` con `expires_at` a 10 minutos, publica `booking.created` y responde `201 Created`.

### Escenario 2: Reintento idempotente con la misma clave y el mismo payload
- **Dado** que ya se procesó `POST /api/v1/bookings` con `Idempotency-Key: key-001`
- **Cuando** el cliente reenvía exactamente la misma solicitud con `Idempotency-Key: key-001`
- **Entonces** el servicio NO crea una segunda reserva ni vuelve a llamar a `availability-service`, y responde `200 OK` con la respuesta original de la reserva creada.

### Escenario 3: Misma clave con payload distinto
- **Dado** que ya se procesó `Idempotency-Key: key-001` para `seat_ids: [A-1, A-2]`
- **Cuando** el cliente reenvía `Idempotency-Key: key-001` con `seat_ids: [A-3]`
- **Entonces** el servicio responde `409 Conflict` y NO crea una segunda reserva.

### Escenario 4: Confirmación de reserva tras confirmación sincrónica de asientos
- **Dado** una reserva `B1` en estado `PENDING` con `expires_at > NOW()`
- **Cuando** `bookings-service` consume `payment.approved`, bloquea la fila y recibe `200 OK` de `POST /api/v1/internal/seats/confirm`
- **Entonces** `B1` cambia a `CONFIRMED`, se publica `booking.confirmed` y se generan las entradas digitales para cada asiento de `B1`.

### Escenario 5: Fallo de confirmación sincrónica de asientos
- **Dado** una reserva `B1` en estado `PENDING` y vigente
- **Cuando** `POST /api/v1/internal/seats/confirm` responde `409 Conflict` por desajuste de `booking_id`
- **Entonces** `B1` cambia a `CANCELLED` con `cancellation_reason = "SEAT_CONFIRMATION_FAILED"`, se publica `booking.cancelled`, se registra compensación simulada y NO se emiten entradas.

### Escenario 6: Cancelación automática por pago rechazado
- **Dado** una reserva `B2` en estado `PENDING`
- **Cuando** `bookings-service` consume el evento `payment.rejected` para `B2`
- **Entonces** `B2` cambia a `CANCELLED` con `cancellation_reason = "PAYMENT_REJECTED"` y se publica `booking.cancelled`, liberando sus asientos en `availability-service`.

### Escenario 7: Expiración automática por TTL vencido
- **Dado** una reserva `B3` en estado `PENDING` cuyo `expires_at` ya transcurrió
- **Cuando** se ejecuta el worker de expiración de `bookings-service`
- **Entonces** `B3` pasa a estado `EXPIRED` con `cancellation_reason = "EXPIRED"`, se publica `booking.expired` y los asientos vuelven a `AVAILABLE` en `availability-service`.

### Escenario 8: Pago tardío sobre reserva expirada
- **Dado** una reserva `B4` en estado `EXPIRED`
- **Cuando** llega un evento tardío `payment.approved` para `B4`
- **Entonces** el servicio rechaza la transición a `CONFIRMED`, mantiene `B4` en `EXPIRED`, no genera entradas y registra compensación simulada.

### Escenario 9: Compensación por cancelación de evento
- **Dado** reservas `B5` en `PENDING` y `B6` en `CONFIRMED` para el mismo evento
- **Cuando** `bookings-service` consume `event.cancelled`
- **Entonces** ambas pasan a `CANCELLED` con `cancellation_reason = "EVENT_CANCELLED"`, se publica `booking.cancelled` para cada una, `B5` libera sus asientos `RESERVED` en `availability-service`, `B6` registra reembolso simulado, sus entradas pasan a `VOIDED` y sus asientos `SOLD` permanecen `SOLD`.

### Escenario 10: Autorización de consultas y cancelaciones
- **Dado** un usuario autenticado distinto del propietario de la reserva `B7` sin rol `ADMIN`
- **Cuando** consulta `GET /api/v1/bookings/{bookingId}` o solicita `POST /api/v1/bookings/{bookingId}/cancel` para `B7`
- **Entonces** el servicio responde `403 Forbidden`. Si falta `X-User-Id`, responde `401 Unauthorized`.

## 5. Contratos de API y Eventos

### Endpoints REST
| Método | Ruta | Visibilidad | Descripción | Códigos HTTP |
|---|---|---|---|---|
| `POST` | `/api/v1/bookings` | Protegida | Crear reserva temporal (requiere `Idempotency-Key`) | `201`, `200` (replay), `400`, `401`, `409`, `422`, `503` |
| `GET` | `/api/v1/bookings/{bookingId}` | Protegida | Consultar detalle de una reserva y sus ítems | `200`, `401`, `403`, `404` |
| `GET` | `/api/v1/users/{userId}/bookings` | Protegida | Listar reservas de un usuario | `200`, `401`, `403` |
| `POST` | `/api/v1/bookings/{bookingId}/cancel` | Protegida | Cancelar manualmente una reserva `PENDING` | `200`, `401`, `403`, `404`, `409` |
| `GET` | `/api/v1/internal/bookings/{bookingId}` | Interna | Consultar reserva para `payments-service` (REQ-PAY-03) | `200`, `403`, `404` |

### Contrato interno de consulta de reserva

La ruta interna de la tabla anterior es consumida por `payments-service` según REQ-PAY-03. Requiere `X-Internal-Service-Token`; un token ausente o inválido responde `403 Forbidden` antes de acceder a datos. Si la reserva no existe, responde `404 Not Found`.

Response `200 OK`:
```json
{
  "booking_id": "uuid",
  "user_id": "uuid",
  "event_id": "uuid",
  "status": "PENDING",
  "total_amount_cents": 30000,
  "currency": "USD",
  "expires_at": "2026-12-03T15:10:00Z",
  "seat_ids": ["uuid-1", "uuid-2"]
}
```

### Payload de `POST /api/v1/bookings`
```json
{
  "event_id": "uuid",
  "seat_ids": ["uuid-1", "uuid-2"]
}
```

### Idempotencia

`IdempotencyKeyMiddleware` aplica a `POST /api/v1/bookings` con estas reglas deterministas:
- Encabezado ausente o malformado: `400 Bad Request`.
- Misma clave y mismo payload: `200 OK` con la respuesta original almacenada.
- Misma clave y payload distinto: `409 Conflict`.
- Errores de validación del DTO: `422 Unprocessable Entity`.

### Eventos RabbitMQ Publicados (Exchange: `ticketing.events`)

Todos los eventos usan el sobre estándar de REQ-COM-04 (`message_id`, `event_type`, `occurred_at`, `correlation_id`, `producer`, `payload`). Las listas siguientes describen los campos dentro de `payload`; `event_type` es igual al routing key.

- **`booking.created`**:
  ```json
  {
    "message_id": "uuid",
    "event_type": "booking.created",
    "occurred_at": "2026-12-03T15:02:00Z",
    "correlation_id": "uuid",
    "producer": "bookings-service",
    "payload": {
      "booking_id": "uuid",
      "event_id": "uuid",
      "user_id": "uuid",
      "seat_ids": ["uuid-1", "uuid-2"],
      "total_amount_cents": 30000,
      "expires_at": "2026-12-03T15:10:00Z"
    }
  }
  ```
- **`booking.confirmed`**: `payload` con `booking_id`, `event_id`, `user_id`, `seat_ids`, `confirmed_at`.
- **`booking.cancelled`**: `payload` con `booking_id`, `event_id`, `seat_ids`, `reason`, `cancelled_at`; `reason` usa los valores permitidos de `cancellation_reason`.
- **`booking.expired`**: `payload` con `booking_id`, `event_id`, `seat_ids`, `expired_at`.

### Eventos RabbitMQ Consumidos
- `payment.approved`
- `payment.rejected`
- `event.cancelled`

## 6. Criterios de Validación

1. Pruebas PHPUnit verifican creación, cancelación manual, confirmación por `payment.approved` con confirmación sincrónica de asientos, cancelación por `payment.rejected`, cancelación por `event.cancelled` e idempotencia por `Idempotency-Key`.
2. Pruebas automatizadas verifican `400` por clave ausente o malformada, `200` con respuesta original ante clave y payload idénticos y `409` ante la misma clave con payload distinto.
3. Prueba automatizada del worker de expiración confirma transición a `EXPIRED` y publicación de `booking.expired` sin duplicación bajo múltiples workers (`SKIP LOCKED`), sin temporizador de liberación en `availability-service`.
4. Prueba de concurrencia verifica que una reserva expirada nunca puede confirmarse ni permitir doble venta del mismo asiento.
5. Prueba de integración verifica que `CONFIRMED` solo ocurre tras `200 OK` de confirmación de asientos y que `409` produce `CANCELLED` con `cancellation_reason = "SEAT_CONFIRMATION_FAILED"` sin entradas.
6. Prueba de integración verifica la compensación de reservas `PENDING` y `CONFIRMED` ante `event.cancelled`, incluyendo anulación de entradas y reembolso simulado.
7. Pruebas de autorización verifican `401` sin `X-User-Id` y `403` para recursos no propios cuando el rol no es `ADMIN`.
