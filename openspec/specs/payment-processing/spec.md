# Especificación: `payment-processing`

## 1. Propósito y Servicio Propietario

- **Propósito:** Recibir solicitudes de pago para reservas temporales, simular la aprobación o rechazo de transacciones económicas sin integraciones externas reales, registrar el historial transaccional, notificar el resultado de forma asíncrona y garantizar estrictamente que una misma operación no se procese dos veces.
- **Servicio propietario:** `payments-service` (Laravel, base de datos `payments_db` en PostgreSQL).
- **Dependencias:** Consulta de forma síncrona la ruta interna definida en `booking-management` para verificar vigencia, estado `PENDING` y monto antes de simular el cobro; publica `payment.approved` y `payment.rejected` en RabbitMQ (`ticketing.events`).
- **Middleware obligatorio:** `CorrelationIdMiddleware`, `RequestLoggingMiddleware`, `ForceJsonResponseMiddleware`, `RequireUserContextMiddleware`, `EnsureResourceOwnerMiddleware`, `IdempotencyKeyMiddleware` (matriz normativa en `service-communication` §3.1).

## 2. Entidades de Dominio, Máquina de Estados e Invariantes

### Entidad principal: `PaymentTransaction`
- `id` (UUID)
- `booking_id` (UUID)
- `user_id` (UUID)
- `amount_cents` (entero positivo)
- `currency` (`USD`)
- `payment_method` (`SIMULATED_CARD` | `SIMULATED_WALLET` | `SIMULATED_TRANSFER`)
- `status` (`PENDING` | `APPROVED` | `REJECTED`)
- `provider_reference` (string único simulado, ej. `SIM-TXN-...`)
- `failure_reason` (string nullable, ej. `INSUFFICIENT_FUNDS`, `CARD_DECLINED`, `SIMULATED_REJECTION`)
- `idempotency_key` (string único)
- `processed_at` (timestamp UTC nullable)
- `created_at`, `updated_at`

### Máquina de estados de `PaymentTransaction`
- `PENDING` -> `APPROVED` (estado terminal)
- `PENDING` -> `REJECTED` (estado terminal)

### Invariantes
1. `idempotency_key` DEBE ser único en `payment_transactions` (índice único en PostgreSQL).
2. Un mismo `booking_id` NO DEBE tener más de una transacción en estado `APPROVED` (garantizado por índice único parcial `WHERE status = 'APPROVED'`).
3. `amount_cents` DEBE ser mayor a `0` y coincidir con el `total_amount_cents` de la reserva asociada.
4. Ninguna operación de pago DEBE invocar pasarelas financieras reales; todo procesamiento es simulado y determinista o configurable para pruebas.
5. La identidad del usuario DEBE provenir del encabezado confiable `X-User-Id` inyectado por el gateway; el campo `user_id` del cuerpo NO DEBE utilizarse para autorizar.

## 3. Requisitos Normativos

- **REQ-PAY-01:** El servicio DEBE exigir el encabezado `Idempotency-Key` en toda solicitud `POST /api/v1/payments`. Si falta o está malformado, DEBE responder `400 Bad Request` con formato RFC 7807.
- **REQ-PAY-02:** Antes de simular el cobro, el servicio DEBE verificar la existencia previa de `idempotency_key` en Redis y PostgreSQL. Misma clave con mismo payload DEBE responder `200 OK` con la transacción original sin reprocesar ni emitir un evento duplicado. Misma clave con payload distinto DEBE responder `409 Conflict`.
- **REQ-PAY-03:** El servicio DEBE validar que la reserva existe, está en estado `PENDING`, no ha expirado y que el monto coincide con `total_amount_cents`, consultando la ruta interna definida en `booking-management`. Una reserva expirada, cancelada o inexistente DEBE responder `409 Conflict`. Un token interno ausente o inválido en la llamada saliente se registra como fallo de integración y DEBE responder `503 Service Unavailable` con `Retry-After`; un lock timeout o indisponibilidad temporal de `bookings-service` DEBE responder `503 Service Unavailable` con `Retry-After`.
- **REQ-PAY-04:** El servicio DEBE soportar la simulación controlada del resultado del pago mediante un campo opcional `simulation_mode` (`AUTO` | `APPROVE` | `REJECT`):
  - `APPROVE`: aprueba la transacción de forma determinista.
  - `REJECT`: rechaza la transacción de forma determinista con `failure_reason = "SIMULATED_REJECTION"`.
  - `AUTO`: utiliza una tasa configurable de aprobación (ej. `PAYMENT_SIMULATION_APPROVAL_RATE=0.85`) y latencia simulada opcional (`PAYMENT_SIMULATION_LATENCY_MS`).
- **REQ-PAY-05:** Al concluir la simulación, el servicio DEBE persistir el estado final (`APPROVED` o `REJECTED`) y publicar `payment.approved` o `payment.rejected` en RabbitMQ (`ticketing.events`) mediante `outbox_messages` según REQ-COM-09. Un pago rechazado DEBE responder `201 Created` con `status: "REJECTED"`.
- **REQ-PAY-06:** Si una reserva ya posee un pago `APPROVED`, cualquier nuevo intento de pago para el mismo `booking_id` con otra `Idempotency-Key` DEBE ser rechazado con `409 Conflict`.
- **REQ-PAY-07:** El servicio DEBE exponer consultas de detalle por transacción y historial por reserva. La identidad DEBE provenir del encabezado confiable `X-User-Id` inyectado por el gateway y aplicado por `RequireUserContextMiddleware` y `EnsureResourceOwnerMiddleware`. Sin `X-User-Id` DEBE responder `401 Unauthorized`; si el recurso no pertenece al usuario y el rol no es `ADMIN`, DEBE responder `403 Forbidden`.
- **REQ-PAY-08:** Todo evento publicado DEBE usar el sobre estándar de REQ-COM-04 con `event_type` igual al routing key.

Los errores de validación de DTO DEBEN responder `422 Unprocessable Entity`.

## 4. Escenarios de Aceptación

### Escenario 1: Pago simulado aprobado
- **Dado** una reserva `B1` en estado `PENDING` por `30000` centavos
- **Cuando** el cliente envía `POST /api/v1/payments` con `Idempotency-Key: pay-001`, `booking_id: B1`, `amount_cents: 30000`, `payment_method: "SIMULATED_CARD"` y `simulation_mode: "APPROVE"`
- **Entonces** el servicio registra la transacción en estado `APPROVED`, publica `payment.approved` y responde `201 Created`.

### Escenario 2: Pago simulado rechazado
- **Dado** una reserva `B2` en estado `PENDING`
- **Cuando** el cliente envía `POST /api/v1/payments` con `Idempotency-Key: pay-002` y `simulation_mode: "REJECT"`
- **Entonces** el servicio registra la transacción en estado `REJECTED` con `failure_reason`, publica `payment.rejected` y responde `201 Created` con `status: "REJECTED"`.

### Escenario 3: Solicitud de pago duplicada con la misma `Idempotency-Key`
- **Dado** que el pago `pay-001` para `B1` ya fue procesado con estado `APPROVED`
- **Cuando** el cliente envía nuevamente `POST /api/v1/payments` con `Idempotency-Key: pay-001` y el mismo payload
- **Entonces** el servicio responde `200 OK` con la transacción original, NO crea una segunda transacción ni vuelve a publicar `payment.approved`.

### Escenario 4: Misma `Idempotency-Key` con payload distinto
- **Dado** que ya se procesó `Idempotency-Key: pay-001` para `amount_cents: 30000`
- **Cuando** el cliente reenvía `Idempotency-Key: pay-001` con `amount_cents: 40000`
- **Entonces** el servicio responde `409 Conflict` y NO crea una segunda transacción.

### Escenario 5: Dos solicitudes simultáneas de pago para la misma reserva con distintas claves
- **Dado** una reserva `B3` en estado `PENDING`
- **Cuando** llegan dos solicitudes concurrentes `POST /api/v1/payments` para `B3` con `pay-A` y `pay-B` en modo `APPROVE`
- **Entonces** el bloqueo distribuido en Redis y el índice único parcial en `payments_db` garantizan que solo una transacción quede `APPROVED` y la otra reciba `409 Conflict`.

### Escenario 6: Intento de pago sobre reserva expirada
- **Dado** una reserva `B4` en estado `EXPIRED`
- **Cuando** el cliente intenta enviar `POST /api/v1/payments` para `B4`
- **Entonces** el servicio rechaza la operación con `409 Conflict` indicando que la reserva ya no está vigente y no publica `payment.approved`.

### Escenario 7: Acceso no autorizado a pagos
- **Dado** un usuario autenticado que no es propietario de la transacción ni tiene rol `ADMIN`
- **Cuando** consulta `GET /api/v1/payments/{paymentId}` o `GET /api/v1/bookings/{bookingId}/payments`
- **Entonces** el servicio responde `403 Forbidden`. Sin `X-User-Id`, responde `401 Unauthorized`.

## 5. Contratos de API y Eventos

### Endpoints REST
| Método | Ruta | Descripción | Códigos HTTP |
|---|---|---|---|
| `POST` | `/api/v1/payments` | Procesar pago simulado (requiere `Idempotency-Key`) | `201`, `200` (replay), `400`, `401`, `409`, `422`, `503` |
| `GET` | `/api/v1/payments/{paymentId}` | Consultar estado y detalle de una transacción | `200`, `401`, `403`, `404` |
| `GET` | `/api/v1/bookings/{bookingId}/payments` | Listar transacciones asociadas a una reserva | `200`, `401`, `403` |

### Payload de `POST /api/v1/payments`
```json
{
  "booking_id": "uuid",
  "amount_cents": 30000,
  "currency": "USD",
  "payment_method": "SIMULATED_CARD",
  "simulation_mode": "APPROVE"
}
```

### Idempotencia

`IdempotencyKeyMiddleware` aplica a `POST /api/v1/payments` con estas reglas deterministas:
- Encabezado ausente o malformado: `400 Bad Request`.
- Misma clave y mismo payload: `200 OK` con la respuesta original almacenada.
- Misma clave y payload distinto: `409 Conflict`.
- Errores de validación del DTO: `422 Unprocessable Entity`.

### Eventos RabbitMQ Publicados (Exchange: `ticketing.events`)
- **`payment.approved`**:
  ```json
  {
    "message_id": "uuid",
    "event_type": "payment.approved",
    "occurred_at": "2026-12-03T15:02:10Z",
    "correlation_id": "uuid",
    "producer": "payments-service",
    "payload": {
      "payment_id": "uuid",
      "booking_id": "uuid",
      "user_id": "uuid",
      "amount_cents": 30000,
      "provider_reference": "SIM-TXN-20261203-0001",
      "processed_at": "2026-12-03T15:02:10Z"
    }
  }
  ```
- **`payment.rejected`**:
  ```json
  {
    "message_id": "uuid",
    "event_type": "payment.rejected",
    "occurred_at": "2026-12-03T15:02:10Z",
    "correlation_id": "uuid",
    "producer": "payments-service",
    "payload": {
      "payment_id": "uuid",
      "booking_id": "uuid",
      "user_id": "uuid",
      "failure_reason": "SIMULATED_REJECTION",
      "processed_at": "2026-12-03T15:02:10Z"
    }
  }
  ```

## 6. Criterios de Validación

1. Pruebas PHPUnit cubren aprobación, rechazo, validación de monto/reserva y replay idempotente con `Idempotency-Key`.
2. Pruebas automatizadas verifican `400` por clave ausente o malformada, `200` con transacción original ante clave y payload idénticos y `409` ante la misma clave con payload distinto.
3. Prueba de concurrencia con 10 solicitudes simultáneas sobre el mismo `booking_id` (tanto con misma clave como con claves distintas) garantiza exactamente 1 transacción `APPROVED` en `payments_db`.
4. Prueba de integración confirma publicación de `payment.approved` y `payment.rejected` hacia RabbitMQ con el sobre estándar y su posterior consumo por `bookings-service`.
5. Pruebas de autorización verifican `401` sin `X-User-Id` y `403` para recursos no propios cuando el rol no es `ADMIN`.
6. Prueba de rechazo confirma `201 Created` con `status: "REJECTED"` y `failure_reason`.
