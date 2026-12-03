# Especificación: `seat-availability`

## 1. Propósito y Servicio Propietario

- **Propósito:** Mantener la fuente de verdad sobre el estado de cada asiento asociado a un evento (`AVAILABLE`, `RESERVED`, `SOLD`), exponer consultas de disponibilidad y ejecutar transiciones atómicas de estado garantizando que un mismo asiento nunca sea asignado simultáneamente a dos usuarios.
- **Servicio propietario:** `availability-service` (Laravel, base de datos `availability_db` en PostgreSQL).
- **Dependencias:** Consume `event.seats.initialized` y `event.cancelled` desde `events-service`; recibe solicitudes síncronas internas desde `bookings-service` y consume eventos de confirmación, cancelación y expiración desde RabbitMQ.
- **Middleware obligatorio:** `CorrelationIdMiddleware`, `RequestLoggingMiddleware`, `ForceJsonResponseMiddleware`, `ValidateInternalServiceTokenMiddleware`, `ValidateEventEnvelopeMiddleware`, `RabbitMqDeduplicationMiddleware`, `RetryAndDlqMiddleware` (matriz normativa en `service-communication` §3.1).

## 2. Entidades de Dominio, Máquina de Estados e Invariantes

### Entidad principal: `Seat`
- `id` (UUID)
- `event_id` (UUID)
- `section_id` (UUID)
- `section_name` (string)
- `section_category` (`VIP` | `GENERAL` | `TRIBUNA`)
- `price_cents` (entero positivo)
- `row_label` (string, ej. `A`, `B`, `C`)
- `seat_number` (entero positivo, ej. `1`, `2`, `10`)
- `status` (`AVAILABLE` | `RESERVED` | `SOLD`)
- `current_booking_id` (UUID nullable)
- `reserved_by_user_id` (UUID nullable)
- `reserved_until` (timestamp UTC nullable)
- `event_cancelled` (BOOLEAN, por defecto `false`)
- `updated_at` (timestamp UTC)

### Máquina de estados de `Seat`
- `AVAILABLE` -> `RESERVED` (al crear una reserva temporal válida)
- `RESERVED` -> `SOLD` (cuando se confirma el pago de la reserva propietaria `current_booking_id`)
- `RESERVED` -> `AVAILABLE` (cuando la reserva es cancelada, rechazada por pago o reclamada expirada durante una nueva reserva)
- `SOLD` -> estado terminal. `event.cancelled` NO modifica el estado de los asientos `SOLD`; permanecen `SOLD` para trazabilidad.

### Invariantes
1. La tupla `(event_id, section_id, row_label, seat_number)` DEBE ser única en `seats`.
2. Un asiento en estado `RESERVED` DEBE tener `current_booking_id IS NOT NULL` y `reserved_until IS NOT NULL`.
3. Un asiento en estado `AVAILABLE` DEBE tener `current_booking_id IS NULL` y `reserved_until IS NULL`.
4. Un asiento en estado `SOLD` DEBE mantener el `current_booking_id` que originó la venta y NO DEBE poder volver a reservarse.
5. Una solicitud de reserva multi-asiento DEBE ser todo-o-nada (atómica): si al menos un asiento del lote no está `AVAILABLE` ni es elegible para reclamo condicional de expiración, ninguno de los asientos solicitados cambia de estado.
6. Un asiento con `event_cancelled = true` NO DEBE ser elegible para nuevas reservas.

## 3. Requisitos Normativos

- **REQ-AVL-01:** El servicio DEBE materializar los asientos de un evento de forma idempotente al consumir el evento `event.seats.initialized`, creando todos los asientos en estado `AVAILABLE`.
- **REQ-AVL-02:** El servicio DEBE permitir consultar los asientos de un evento filtrables por `status` (`AVAILABLE`, `RESERVED`, `SOLD`) y `section_id`, además de un resumen agregado de disponibilidad por localidad.
- **REQ-AVL-03:** El servicio DEBE exponer un endpoint interno `POST /api/v1/internal/seats/reserve` que reserve uno o varios asientos de forma atómica usando transacción PostgreSQL con `SELECT ... FOR UPDATE` ordenado ascendentemente por `id` (para prevenir deadlocks). Un asiento no disponible o con propietario distinto DEBE responder `409 Conflict`; un token interno ausente o inválido DEBE responder `403 Forbidden`.
- **REQ-AVL-04:** `availability-service` NO DEBE ejecutar un temporizador propio de liberación de asientos. Solo mientras procesa una nueva reserva, DEBE poder reclamar un asiento `RESERVED` con `reserved_until < NOW()` mediante actualización condicional que exige que `current_booking_id` siga siendo el booking expirado. Si la condición no se cumple, DEBE responder `409 Conflict` sin modificar el asiento.
- **REQ-AVL-05:** El servicio DEBE exponer `POST /api/v1/internal/seats/confirm` y `POST /api/v1/internal/seats/release` para confirmar asientos (`RESERVED` -> `SOLD`) y liberarlos (`RESERVED` -> `AVAILABLE`), validando estrictamente que el `booking_id` coincida con `current_booking_id`. Un desajuste DEBE responder `409 Conflict`. El evento asíncrono `booking.confirmed` DEBE actuar únicamente como respaldo idempotente de la confirmación.
- **REQ-AVL-06:** El servicio NO DEBE permitir que un endpoint interno (`/api/v1/internal/*`) sea accedido directamente desde clientes externos a través del `api-gateway`.
- **REQ-AVL-07:** Las operaciones de confirmación y liberación DEBEN ser idempotentes: recibir dos veces la misma operación para el mismo `booking_id` DEBE resultar en `200 OK` sin error ni corrupción de estado.
- **REQ-AVL-08:** Al consumir `event.cancelled`, el servicio DEBE marcar el evento como cancelado (`event_cancelled = true`) y bloquear nuevas reservas para ese `event_id`. NO DEBE liberar asientos `RESERVED` en este handler ni liberar silenciosamente asientos `SOLD`; los `RESERVED` se liberan al consumir los eventos `booking.cancelled` derivados y los `SOLD` permanecen `SOLD` para trazabilidad.
- **REQ-AVL-09:** Toda llamada a `/api/v1/internal/*` DEBE validar `X-Internal-Service-Token` mediante `ValidateInternalServiceTokenMiddleware` con comparación en tiempo constante; un token ausente o inválido DEBE responder `403 Forbidden` antes de ejecutar lógica de negocio.

## 4. Escenarios de Aceptación

### Escenario 1: Consulta de asientos disponibles, reservados y vendidos
- **Dado** un evento publicado con 50 asientos en `VIP` (30 `AVAILABLE`, 15 `RESERVED`, 5 `SOLD`)
- **Cuando** un usuario consulta `GET /api/v1/events/{eventId}/seats?status=AVAILABLE&section_id={vipId}`
- **Entonces** el servicio responde `200 OK` con exactamente los 30 asientos disponibles y sus coordenadas `(row_label, seat_number)` y `price_cents`.

### Escenario 2: Reserva atómica exitosa de múltiples asientos
- **Dado** que los asientos `A-1` y `A-2` están en estado `AVAILABLE`
- **Cuando** `bookings-service` invoca `POST /api/v1/internal/seats/reserve` con `booking_id`, `seat_ids: [A-1, A-2]` y `expires_at`
- **Entonces** el servicio bloquea las filas con `SELECT FOR UPDATE`, actualiza ambos a `RESERVED`, asigna `current_booking_id` y `reserved_until`, y responde `200 OK`.

### Escenario 3: Reserva parcial rechazada (atomicidad todo-o-nada)
- **Dado** que `A-1` está `AVAILABLE` y `A-2` está `RESERVED` (vigente) por otro usuario
- **Cuando** `bookings-service` solicita reservar `[A-1, A-2]`
- **Entonces** el servicio revierte la transacción, deja `A-1` en estado `AVAILABLE` y responde `409 Conflict` detallando el `seat_id` no disponible.

### Escenario 4: Competencia concurrente por el mismo asiento
- **Dado** que el asiento `B-5` está `AVAILABLE`
- **Cuando** 20 solicitudes simultáneas intentan reservar `B-5` para distintos `booking_id`
- **Entonces** exactamente 1 solicitud recibe `200 OK` y las otras 19 reciben `409 Conflict`, quedando `B-5` asociado a un único `current_booking_id`.

### Escenario 5: Confirmación y liberación idempotentes
- **Dado** que el asiento `A-1` está `RESERVED` con `current_booking_id = B1`
- **Cuando** llega la misma confirmación para `B1` dos veces consecutivas
- **Entonces** el asiento pasa a `SOLD` en la primera ejecución y la segunda ejecución responde `200 OK` sin error.

### Escenario 6: Rechazo de liberación con `booking_id` incorrecto
- **Dado** que el asiento `A-1` está `RESERVED` con `current_booking_id = B1`
- **Cuando** llega una solicitud de liberación tardía con `booking_id = B0`
- **Entonces** el servicio NO libera el asiento `A-1` y responde `409 Conflict`.

### Escenario 7: Reclamo condicional durante una nueva reserva
- **Dado** que `A-3` está `RESERVED` con `current_booking_id = B0` y `reserved_until < NOW()`
- **Cuando** una nueva reserva intenta reclamar `A-3` con `booking_id = B1`
- **Entonces** la actualización condicional verifica `current_booking_id = B0` y `reserved_until < NOW()`, asigna `A-3` a `B1` y responde `200 OK`; si `B0` ya fue confirmado, responde `409 Conflict`.

### Escenario 8: Cancelación de evento con asientos vendidos
- **Dado** un evento con asientos `SOLD` y `RESERVED`, y que `events-service` publicó `event.cancelled`
- **Cuando** `availability-service` consume `event.cancelled`
- **Entonces** marca `event_cancelled = true`, bloquea nuevas reservas y mantiene los asientos `SOLD` como `SOLD`; cuando luego consume cada `booking.cancelled`, libera los `RESERVED` correspondientes verificando `current_booking_id`.

## 5. Contratos de API y Eventos

### Endpoints REST
| Método | Ruta | Visibilidad | Descripción | Códigos HTTP |
|---|---|---|---|---|
| `GET` | `/api/v1/events/{eventId}/seats` | Pública (vía Gateway) | Listar asientos filtrables por `status` y `section_id` | `200`, `404` |
| `GET` | `/api/v1/events/{eventId}/availability/summary` | Pública (vía Gateway) | Totales de asientos `AVAILABLE`, `RESERVED`, `SOLD` por localidad | `200`, `404` |
| `POST` | `/api/v1/internal/seats/reserve` | Interna | Reservar lote de asientos con `SELECT FOR UPDATE` | `200`, `403`, `404`, `409`, `422` |
| `POST` | `/api/v1/internal/seats/confirm` | Interna | Confirmar asientos reservados (`RESERVED` -> `SOLD`) | `200`, `403`, `409`, `422` |
| `POST` | `/api/v1/internal/seats/release` | Interna | Liberar asientos reservados (`RESERVED` -> `AVAILABLE`) | `200`, `403`, `409`, `422` |

Todas las rutas internas requieren `X-Internal-Service-Token` y son gestionadas por `ValidateInternalServiceTokenMiddleware`. La validación de campos de entrada DEBE responder `422 Unprocessable Entity`.

### Payload de `POST /api/v1/internal/seats/reserve`
```json
{
  "event_id": "uuid",
  "booking_id": "uuid",
  "user_id": "uuid",
  "seat_ids": ["uuid-1", "uuid-2"],
  "expires_at": "2026-12-03T15:10:00Z"
}
```

### Payload de `POST /api/v1/internal/seats/confirm`
```json
{
  "booking_id": "uuid",
  "seat_ids": ["uuid-1", "uuid-2"],
  "confirmed_at": "2026-12-03T15:02:10Z"
}
```

### Payload de `POST /api/v1/internal/seats/release`
```json
{
  "booking_id": "uuid",
  "seat_ids": ["uuid-1", "uuid-2"],
  "reason": "PAYMENT_REJECTED"
}
```

Los valores permitidos de `reason` son: `PAYMENT_REJECTED`, `BOOKING_EXPIRED`, `BOOKING_CANCELLED`, `EVENT_CANCELLED`, `COMPENSATION`. Confirmación y liberación son idempotentes: repeticiones con el mismo `booking_id` responden `200 OK`; un `booking_id` distinto del propietario actual responde `409 Conflict`; un token ausente o inválido responde `403 Forbidden`.

### Eventos RabbitMQ Consumidos (Exchange: `ticketing.events`)
- `event.seats.initialized`: crea el inventario de asientos en `availability_db`.
- `booking.confirmed`: confirma asientos a `SOLD` como respaldo asíncrono idempotente.
- `booking.cancelled` y `booking.expired`: liberan a `AVAILABLE` solo los asientos en estado `RESERVED` verificando `current_booking_id`; los asientos `SOLD` no cambian.
- `event.cancelled`: marca el evento como cancelado, bloquea nuevas reservas y conserva los asientos `SOLD`.

## 6. Criterios de Validación

1. Pruebas PHPUnit verifican transiciones de estado válidas e inválidas y la atomicidad todo-o-nada en lotes multi-asiento.
2. Prueba de concurrencia (múltiples procesos/peticiones paralelas sobre el mismo asiento) confirma 1 éxito y N-1 respuestas `409 Conflict`, sin deadlocks ni doble asignación en `availability_db`.
3. Prueba de consumo de RabbitMQ verifica la inicialización idempotente de asientos ante entrega duplicada de `event.seats.initialized`.
4. Pruebas automatizadas verifican que no existe temporizador de liberación en `availability-service` y que el reclamo solo ocurre durante una reserva con actualización condicional por `booking_id` y `reserved_until`.
5. Pruebas automatizadas verifican `200` en reintentos de confirmación y liberación, `409` por desajuste de `booking_id` y `403` por token ausente o inválido.
6. Prueba de `event.cancelled` confirma que se bloquean nuevas reservas y que los asientos `SOLD` permanecen `SOLD`.
