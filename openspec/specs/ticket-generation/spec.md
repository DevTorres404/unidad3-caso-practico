# Especificación: `ticket-generation`

## 1. Propósito y Servicio Propietario

- **Propósito:** Emitir entradas digitales únicas e inmutables con código QR simulado por cada asiento perteneciente a una reserva confirmada, permitiendo su consulta por parte del usuario y anulándolas cuando el evento es cancelado.
- **Servicio propietario:** `bookings-service` (módulo acotado `Tickets` dentro de `bookings-service`, persistido en `bookings_db` para mantener la topología de 4 microservicios principales).
- **Disparador principal:** Confirmación exitosa de una reserva (`Booking` transiciona a `CONFIRMED` tras `payment.approved` y confirmación sincrónica de asientos, según REQ-BKG-06).
- **Middleware obligatorio:** `CorrelationIdMiddleware`, `RequestLoggingMiddleware`, `ForceJsonResponseMiddleware`, `RequireUserContextMiddleware`, `EnsureResourceOwnerMiddleware` (matriz normativa en `service-communication` §3.1).

## 2. Entidades de Dominio, Máquina de Estados e Invariantes

### Entidad principal: `Ticket`
- `id` (UUID)
- `booking_id` (UUID)
- `booking_item_id` (UUID, único)
- `event_id` (UUID)
- `user_id` (UUID)
- `seat_id` (UUID)
- `section_name` (string)
- `row_label` (string)
- `seat_number` (entero)
- `ticket_code` (string único legible, ej. `TKT-2026-XXXXXXXX`)
- `qr_payload` (string firmado HMAC-SHA256 o Base64 estructurado con `ticket_code`, `event_id`, `seat_id`, `issued_at`)
- `qr_svg_data_uri` (string opcional o generado al vuelo en formato `data:image/svg+xml;base64,...`)
- `status` (`ISSUED` | `VOIDED`)
- `issued_at` (timestamp UTC)

### Máquina de estados de `Ticket`
- `ISSUED` -> `VOIDED` (solo si el evento es cancelado posteriormente mediante `event.cancelled`)
- `VOIDED` -> estado terminal

### Invariantes
1. DEBE existir exactamente 1 entrada (`Ticket`) por cada `booking_item_id` de una reserva en estado `CONFIRMED`.
2. NO DEBE emitirse ninguna entrada para reservas en estado `PENDING`, `CANCELLED` o `EXPIRED`.
3. `ticket_code` y `booking_item_id` DEBEN tener restricción `UNIQUE` en `bookings_db`.
4. `qr_payload` DEBE incluir una firma HMAC-SHA256 calculada con una clave secreta de aplicación (`TICKET_SIGNING_SECRET`) para demostrar integridad de la entrada digital simulada.
5. La validación presencial/escaneo físico en recinto queda explícitamente fuera de alcance.
6. `ticket.issued` DEBE publicarse únicamente después de que la confirmación sincrónica de asientos haya respondido `200 OK`, según REQ-BKG-06.

## 3. Requisitos Normativos

- **REQ-TKT-01:** Al confirmarse una reserva (`PENDING` -> `CONFIRMED`) tras la respuesta `200 OK` de `POST /api/v1/internal/seats/confirm`, el servicio DEBE emitir automáticamente una entrada digital por cada asiento incluido en la reserva dentro de la misma transacción de negocio que confirma la reserva.
- **REQ-TKT-02:** La generación de entradas DEBE ser idempotente: si el disparador se ejecuta más de una vez para la misma reserva confirmada, NO DEBE duplicar entradas ni lanzar error no controlado.
- **REQ-TKT-03:** Cada entrada DEBE contener un `ticket_code` único, los datos del evento/localidad/asiento (`section_name`, `row_label`, `seat_number`), un `qr_payload` firmado y una representación QR renderizable por el frontend (SVG o string listo para renderizar).
- **REQ-TKT-04:** Al completar la emisión, el servicio DEBE publicar el evento `ticket.issued` en RabbitMQ (`ticketing.events`) con el sobre estándar de REQ-COM-04 y persistencia en `outbox_messages` según REQ-COM-09.
- **REQ-TKT-05:** El servicio DEBE permitir consultar todas las entradas de una reserva confirmada y el detalle de una entrada por su código. El acceso DEBE estar restringido al usuario propietario o a un usuario con rol `ADMIN`; cualquier otro usuario DEBE recibir `403 Forbidden`. La identidad DEBE provenir del encabezado confiable `X-User-Id` inyectado por el gateway y aplicado por `RequireUserContextMiddleware` y `EnsureResourceOwnerMiddleware`; sin `X-User-Id` DEBE responder `401 Unauthorized`. La consulta de entradas para una reserva en `PENDING`, `CANCELLED` o `EXPIRED` DEBE responder `409 Conflict`.
- **REQ-TKT-06:** Si el evento asociado es cancelado (`event.cancelled`), el servicio DEBE marcar las entradas `ISSUED` de ese evento como `VOIDED` dentro de la compensación definida en REQ-BKG-11.

## 4. Escenarios de Aceptación

### Escenario 1: Emisión automática de entradas tras confirmación de reserva
- **Dado** una reserva `B1` con 2 asientos (`A-1`, `A-2`) que acaba de pasar a `CONFIRMED` tras confirmación sincrónica de asientos
- **Cuando** se ejecuta el flujo de emisión de entradas
- **Entonces** se crean exactamente 2 registros `Ticket` en estado `ISSUED`, cada uno con `ticket_code` único y `qr_payload` firmado, y se publica `ticket.issued`.

### Escenario 2: Idempotencia ante reintento de emisión
- **Dado** que ya se emitieron las 2 entradas para la reserva `B1`
- **Cuando** se reintenta la emisión por entrega duplicada del evento `payment.approved`
- **Entonces** el conteo de entradas para `B1` sigue siendo exactamente 2 y sus `ticket_code` permanecen sin cambios.

### Escenario 3: Consulta de entradas de reserva no confirmada
- **Dado** una reserva `B2` en estado `PENDING`, `CANCELLED` o `EXPIRED`
- **Cuando** el usuario consulta `GET /api/v1/bookings/{B2}/tickets`
- **Entonces** el servicio responde `409 Conflict` indicando que la reserva no cuenta con entradas emitidas.

### Escenario 4: Consulta exitosa por código de entrada
- **Dado** una entrada emitida con `ticket_code = "TKT-2026-AB12CD34"` perteneciente al usuario `U1`
- **Cuando** `U1` consulta `GET /api/v1/tickets/TKT-2026-AB12CD34`
- **Entonces** el servicio responde `200 OK` con el detalle de la entrada, datos del asiento y el `qr_payload` / `qr_svg_data_uri`.

### Escenario 5: Acceso no autorizado a entradas
- **Dado** un usuario autenticado que no es propietario de la entrada ni tiene rol `ADMIN`
- **Cuando** consulta `GET /api/v1/bookings/{bookingId}/tickets` o `GET /api/v1/tickets/{ticketCode}`
- **Entonces** el servicio responde `403 Forbidden`. Sin `X-User-Id`, responde `401 Unauthorized`.

### Escenario 6: Anulación por cancelación de evento
- **Dado** entradas en estado `ISSUED` para el evento `E1`
- **Cuando** `bookings-service` consume `event.cancelled` para `E1`
- **Entonces** todas las entradas `ISSUED` de `E1` pasan a estado `VOIDED` y las reservas `CONFIRMED` afectadas pasan a `CANCELLED` con `cancellation_reason = "EVENT_CANCELLED"`.

## 5. Contratos de API y Eventos

### Endpoints REST
| Método | Ruta | Descripción | Códigos HTTP |
|---|---|---|---|
| `GET` | `/api/v1/bookings/{bookingId}/tickets` | Listar entradas digitales de una reserva confirmada | `200`, `401`, `403`, `404`, `409` |
| `GET` | `/api/v1/tickets/{ticketCode}` | Consultar detalle y QR de una entrada digital | `200`, `401`, `403`, `404` |

### Respuesta ejemplo de `GET /api/v1/bookings/{bookingId}/tickets`
```json
{
  "booking_id": "uuid",
  "tickets": [
    {
      "id": "uuid",
      "ticket_code": "TKT-2026-AB12CD34",
      "event_id": "uuid",
      "section_name": "VIP Norte",
      "row_label": "A",
      "seat_number": 1,
      "status": "ISSUED",
      "qr_payload": "TKT-2026-AB12CD34|event_uuid|seat_uuid|hmac_hex",
      "qr_svg_data_uri": "data:image/svg+xml;base64,...",
      "issued_at": "2026-12-03T15:02:12Z"
    }
  ]
}
```

### Evento RabbitMQ Publicado (Exchange: `ticketing.events`)
- **`ticket.issued`**:
  ```json
  {
    "message_id": "uuid",
    "event_type": "ticket.issued",
    "occurred_at": "2026-12-03T15:02:12Z",
    "correlation_id": "uuid",
    "producer": "bookings-service",
    "payload": {
      "booking_id": "uuid",
      "event_id": "uuid",
      "user_id": "uuid",
      "ticket_codes": ["TKT-2026-AB12CD34", "TKT-2026-EF56GH78"],
      "issued_at": "2026-12-03T15:02:12Z"
    }
  }
  ```

## 6. Criterios de Validación

1. Pruebas PHPUnit verifican que cada asiento confirmado genera exactamente un `Ticket` con código único y firma HMAC válida.
2. Prueba de idempotencia confirma que re-ejecutar el consumidor no duplica registros en `tickets`.
3. Prueba de extremo a extremo (E2E) comprueba que tras `POST /api/v1/payments` (`APPROVE`) y confirmación sincrónica de asientos, el cliente puede recuperar las entradas digitales vía `GET /api/v1/bookings/{bookingId}/tickets` y renderizar el QR en React / Next.js.
4. Pruebas automatizadas verifican `409 Conflict` para reservas `PENDING`, `CANCELLED` y `EXPIRED`, `403 Forbidden` para usuarios no propietarios sin rol `ADMIN` y `401 Unauthorized` sin `X-User-Id`.
5. Prueba de integración verifica que `event.cancelled` anula todas las entradas `ISSUED` del evento.
