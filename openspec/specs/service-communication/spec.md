# Especificación: `service-communication`

## 1. Propósito y Servicios Participantes

- **Propósito:** Definir los patrones de comunicación síncrona (REST vía HTTP/JSON) y asíncrona (mensajería vía RabbitMQ), el enrutamiento y autenticación centralizada en el `api-gateway`, los contratos de sobres de eventos, reintentos, manejo de fallos, trazabilidad distribuida y middleware obligatorio entre microservicios.
- **Servicios participantes:** `api-gateway`, `events-service`, `availability-service`, `bookings-service` y `payments-service`.

## 2. Arquitectura de Comunicación

### Comunicación Síncrona (REST)
Se utiliza exclusivamente cuando el invocador requiere una respuesta inmediata para continuar o responder al cliente:
1. `frontend` -> `api-gateway` -> microservicios públicos (`/api/v1/*`).
2. `bookings-service` -> `availability-service` (`POST /api/v1/internal/seats/reserve`): necesario para garantizar el bloqueo atómico antes de devolver `201 Created` al usuario.
3. `payments-service` -> `bookings-service`: consulta interna de reserva definida en `booking-management`, para validar existencia, estado `PENDING` y monto antes de simular el cobro.
4. `bookings-service` -> `availability-service` (`POST /api/v1/internal/seats/confirm`): confirmación sincrónica obligatoria antes de transicionar una reserva a `CONFIRMED`.

### Comunicación Asíncrona (RabbitMQ)
Se utiliza para desacoplar cambios de estado, notificaciones de dominio y flujos de compensación:
- **Broker:** RabbitMQ con exchange tipo `topic` durable llamado `ticketing.events`.
- **Dead-Letter Exchange (DLX):** `ticketing.dlx` con colas `*.dlq` para mensajes que fallen repetidamente.
- **Entrega:** Al menos una vez (`at-least-once`), por lo que todo consumidor DEBE ser idempotente.

## 3. Requisitos Normativos

- **REQ-COM-01 (API Gateway como punto único):** El frontend DEBE comunicarse únicamente con `api-gateway` (`:8000`). De los servicios backend, solo `api-gateway` PUEDE publicar un puerto de host accesible desde fuera del host; los servicios downstream NO DEBEN ser alcanzables desde fuera de `ticketing-net`, salvo los puertos de depuración enlazados exclusivamente a `127.0.0.1`, que se permiten únicamente en desarrollo local y que el frontend NO DEBE utilizar. El `api-gateway` DEBE enrutar las peticiones hacia el microservicio correspondiente, propagar `X-Correlation-Id` e `Idempotency-Key`, y bloquear cualquier acceso externo a rutas `/api/v1/internal/*` respondiendo `403 Forbidden`.
- **REQ-COM-02 (Autenticación simulada centralizada):** El `api-gateway` DEBE exponer los endpoints de autenticación definidos en la sección 6 contra usuarios de prueba simulados, validar tokens Bearer en rutas protegidas (creación/cancelación de reservas, pagos, consulta de tickets y administración de eventos) e inyectar los encabezados internos confiables `X-User-Id` y `X-User-Role` hacia los microservicios downstream únicamente después de validar el token.
- **REQ-COM-03 (Timeouts y manejo de errores síncronos):** Toda llamada HTTP interna entre microservicios DEBE definir timeout de conexión (`<= 2s`) y timeout de lectura (`<= 5s`). Si un servicio downstream no responde o devuelve `5xx`, el llamador DEBE retornar `503 Service Unavailable` con encabezado `Retry-After` en formato RFC 7807 sin dejar estado inconsistente.
- **REQ-COM-04 (Sobre estándar de mensajes RabbitMQ):** Todo evento publicado en `ticketing.events` DEBE incluir el sobre estándar:
  - `message_id` (UUID v4 único; es la clave de deduplicación)
  - `event_type` (DEBE ser igual al routing key)
  - `occurred_at` (ISO-8601 UTC)
  - `correlation_id` (UUID propagado desde la solicitud origen)
  - `producer` (nombre del servicio emisor)
  - `payload` (objeto JSON específico del evento)
- **REQ-COM-05 (Deduplicación en consumidores):** Cada microservicio consumidor DEBE registrar los `message_id` procesados en una tabla `processed_messages` en su propia base de datos dentro de la misma transacción de negocio, descartando con `ACK` los mensajes ya procesados. `processed_messages` DEBE conservar registros durante al menos 7 días y un job de purga DEBE eliminar las filas más antiguas.
- **REQ-COM-06 (Reintentos y Dead-Letter Queue):** Si el procesamiento de un mensaje falla por error transitorio, el consumidor DEBE reintentar hasta 3 veces con backoff (5s, 15s, 30s). Al agotar reintentos o ante error no recuperable, el mensaje DEBE enviarse a `ticketing.dlx` (`*.dlq`) con `NACK(requeue=false)` para inspección sin bloquear la cola principal.
- **REQ-COM-07 (Seguridad interna):** Las rutas `/api/v1/internal/*` DEBEN validar un encabezado compartido `X-Internal-Service-Token` configurado vía variable de entorno en Docker Compose, mediante comparación en tiempo constante. Un token ausente o inválido DEBE responder `403 Forbidden`.
- **REQ-COM-08 (Formato uniforme de error RFC 7807):** Todos los microservicios y el `api-gateway` DEBEN emitir respuestas de error con `Content-Type: application/problem+json` incluyendo `type`, `title`, `status`, `detail`, `instance`, `correlation_id` y, cuando aplique, `errors`.
- **REQ-COM-09 (Outbox transaccional):** `events-service`, `bookings-service` y `payments-service` DEBEN persistir cada evento de dominio en una tabla `outbox_messages` dentro de la misma transacción de base de datos que el cambio de estado de dominio. `outbox_messages` DEBE tener los campos `id`, `message_id`, `event_type`, `routing_key`, `correlation_id`, `payload` (JSONB), `created_at`, `published_at` (nullable) y `attempts`. Un job de relay DEBE publicar mediante RabbitMQ publisher confirms y DEBE marcar `published_at` solo después de recibir la confirmación del broker. La garantía de entrega se mantiene en `at-least-once`; los consumidores DEBEN deduplicar según REQ-COM-05.
- **REQ-COM-10 (Middleware obligatorio):** La matriz de la sección 3.1 es normativa. Cada servicio DEBE ejecutar los middlewares indicados para el ámbito que le corresponda, en el orden definido en `design.md` §6.5.

### 3.1. Middleware obligatorio

| Middleware | Servicio | Ámbito | Comportamiento exigido |
|---|---|---|---|
| `CorrelationIdMiddleware` | api-gateway + todos los servicios | Todo HTTP | aceptar o generar `X-Correlation-Id`, propagarlo a las llamadas downstream e incluirlo en la respuesta y en los logs |
| `RequestLoggingMiddleware` | api-gateway + todos los servicios | Todo HTTP | log estructurado con método, ruta, estado, latencia, `correlation_id` y `user_id` cuando exista; nunca registrar secretos ni cuerpos |
| `ForceJsonResponseMiddleware` | api-gateway + todos los servicios | Todas las rutas de API | forzar negociación JSON y renderizado RFC 7807 de errores |
| `SimulatedBearerAuthMiddleware` | api-gateway | Rutas protegidas | validar el token Bearer, responder `401`, eliminar `X-User-Id`/`X-User-Role` del cliente e inyectar valores confiables |
| `BlockInternalRoutesMiddleware` | api-gateway | `/api/v1/internal/*` | responder `403` antes de hacer proxy |
| `ValidateInternalServiceTokenMiddleware` | availability, bookings | `/api/v1/internal/*` | comparar en tiempo constante `X-Internal-Service-Token` y responder `403` |
| `RequireUserContextMiddleware` | bookings, payments | Rutas protegidas | exigir `X-User-Id` y responder `401`; nunca confiar en el `user_id` del cuerpo |
| `EnsureResourceOwnerMiddleware` | bookings, payments | Lecturas y cancelaciones de reservas, pagos y entradas | permitir al propietario o a `ADMIN`; en caso contrario responder `403` |
| `IdempotencyKeyMiddleware` | bookings, payments | `POST /api/v1/bookings`, `POST /api/v1/payments` | exigir la clave, calcular el hash del payload, repetir respuestas idénticas y responder `409` si el payload difiere |
| `ValidateEventEnvelopeMiddleware` | Consumidores de availability y bookings | Consumidores RabbitMQ | validar los campos obligatorios del sobre; los mensajes malformados van a DLQ sin reencolado |
| `RabbitMqDeduplicationMiddleware` | Consumidores de availability y bookings | Consumidores RabbitMQ | insertar `message_id` en `processed_messages` dentro de la misma transacción de negocio y confirmar duplicados con ACK |
| `RetryAndDlqMiddleware` | Consumidores de availability y bookings | Consumidores RabbitMQ | reintentar hasta 3 veces con backoff y luego `NACK(requeue=false)` hacia `ticketing.dlx` |

## 4. Escenarios de Aceptación

### Escenario 1: Enrutamiento y propagación de trazabilidad vía API Gateway
- **Dado** un cliente autenticado con token Bearer válido
- **Cuando** envía `GET /api/v1/events` al `api-gateway` sin `X-Correlation-Id`
- **Entonces** el `api-gateway` genera un UUID en `X-Correlation-Id`, lo reenvía a `events-service`, lo incluye en los logs de ambos servicios y lo devuelve en el encabezado de respuesta.

### Escenario 2: Bloqueo de rutas internas desde el exterior
- **Dado** un cliente externo
- **Cuando** intenta acceder a `POST http://localhost:8000/api/v1/internal/seats/reserve`
- **Entonces** el `api-gateway` rechaza la solicitud con `403 Forbidden` en formato RFC 7807 sin reenviarla a `availability-service`.

### Escenario 3: Entrega duplicada de evento RabbitMQ
- **Dado** que `bookings-service` ya procesó `payment.approved` con `message_id = M1`
- **Cuando** RabbitMQ reentrega el mismo mensaje `M1`
- **Entonces** `bookings-service` detecta `M1` en `processed_messages`, no ejecuta ninguna mutación adicional y envía `ACK` al broker.

### Escenario 4: Caída temporal de un microservicio en llamada síncrona
- **Dado** que `availability-service` no está disponible temporalmente
- **Cuando** un usuario envía `POST /api/v1/bookings`
- **Entonces** `bookings-service` vence el timeout en `<= 5s`, no persiste ninguna reserva huérfana y responde `503 Service Unavailable` con encabezado `Retry-After` y formato RFC 7807.

### Escenario 5: Mensaje malformado enrutado a DLQ
- **Dado** un mensaje con sobre inválido publicado en `ticketing.events` con routing key `payment.approved`
- **Cuando** `bookings-service` aplica `ValidateEventEnvelopeMiddleware` y falla la validación
- **Entonces** el mensaje se rechaza con `NACK(requeue=false)` y termina en `bookings.payments.dlq` sin reencolado infinito.

### Escenario 6: Publicación con outbox y publisher confirm
- **Dado** un cambio de estado de dominio en `bookings-service` que debe publicar `booking.created`
- **Cuando** la transacción de negocio confirma y el relay publica el mensaje
- **Entonces** la fila `outbox_messages` se creó en la misma transacción y `published_at` solo se actualiza después del publisher confirm de RabbitMQ.

## 5. Topología de Colas y Routing Keys (RabbitMQ)

| Exchange | Routing Key | Productor | Cola Consumidora | Consumidor |
|---|---|---|---|---|
| `ticketing.events` | `event.seats.initialized` | `events-service` | `availability.events.q` | `availability-service` |
| `ticketing.events` | `event.cancelled` | `events-service` | `availability.events.q`, `bookings.events.q` | `availability-service`, `bookings-service` |
| `ticketing.events` | `booking.created` | `bookings-service` | No declarada (fuera del MVP) | Ninguno en el MVP |
| `ticketing.events` | `booking.confirmed` | `bookings-service` | `availability.bookings.q` | `availability-service` |
| `ticketing.events` | `booking.cancelled` | `bookings-service` | `availability.bookings.q` | `availability-service` |
| `ticketing.events` | `booking.expired` | `bookings-service` | `availability.bookings.q` | `availability-service` |
| `ticketing.events` | `payment.approved` | `payments-service` | `bookings.payments.q` | `bookings-service` |
| `ticketing.events` | `payment.rejected` | `payments-service` | `bookings.payments.q` | `bookings-service` |
| `ticketing.events` | `ticket.issued` | `bookings-service` | No declarada (fuera del MVP) | Ninguno en el MVP |

`booking.created` y `ticket.issued` se publican, pero no se declara ninguna cola de auditoría en `definitions.json`; las colas `audit.bookings.q` y `audit.tickets.q` quedan fuera del MVP.

## 6. Contratos de API del Gateway

### 6.1. `POST /api/v1/auth/login`

- **Visibilidad:** pública.
- **Códigos HTTP:** `200 OK` credenciales válidas; `401 Unauthorized` credenciales inválidas; `422 Unprocessable Entity` error de validación.
- **Middleware aplicable:** `CorrelationIdMiddleware`, `RequestLoggingMiddleware`, `ForceJsonResponseMiddleware`.

Request:
```json
{ "email": "user1@ticketing.test", "password": "password" }
```

Response `200 OK`:
```json
{
  "token": "simulated-opaque-token",
  "token_type": "Bearer",
  "expires_in": 3600,
  "user": { "id": "uuid", "email": "user1@ticketing.test", "role": "USER" }
}
```

### 6.2. `GET /api/v1/auth/me`

- **Visibilidad:** protegida; requiere encabezado `Authorization: Bearer <token>`.
- **Códigos HTTP:** `200 OK` token válido; `401 Unauthorized` token ausente o inválido.
- **Middleware aplicable:** `CorrelationIdMiddleware`, `RequestLoggingMiddleware`, `ForceJsonResponseMiddleware`, `SimulatedBearerAuthMiddleware`.

Response `200 OK` con el mismo objeto `user` del login:
```json
{ "id": "uuid", "email": "user1@ticketing.test", "role": "USER" }
```

### 6.3. Política del token simulado

El token es un token opaco simulado mapeado a los usuarios sembrados en el `api-gateway`. El gateway NO reenvía los encabezados `X-User-Id` ni `X-User-Role` proporcionados por el cliente: los elimina antes de procesar la solicitud y solo inyecta valores confiables después de validar el token Bearer. Los servicios downstream NO DEBEN confiar en esos encabezados desde ninguna fuente distinta del gateway o de la red interna.

## 7. Criterios de Validación

1. Pruebas de integración verifican que todas las rutas públicas operan a través de `api-gateway`, que `/api/v1/internal/*` devuelve `403`, que entre los servicios backend solo `api-gateway` publica un puerto accesible desde fuera del host y que los puertos de depuración `8001`–`8004`, las bases de datos, Redis y RabbitMQ solo escuchan en `127.0.0.1`.
2. Pruebas automatizadas verifican la propagación de `X-Correlation-Id`, el formato `application/problem+json` ante errores `400`, `401`, `403`, `404`, `409`, `422` y `503`, y la presencia de `Retry-After` en `503`.
3. Prueba de mensajería confirma que la reentrega de un mismo `message_id` es ignorada idempotentemente y que un mensaje corrupto llega a la cola DLQ correspondiente.
4. Pruebas de integración verifican que `outbox_messages` y el cambio de estado de dominio se confirman en la misma transacción y que `published_at` solo se escribe tras publisher confirm.
5. Pruebas automatizadas verifican la ejecución de cada middleware de la sección 3.1 y del orden definido en `design.md` §6.5.
6. Pruebas de autenticación verifican los contratos de login y `me` de esta sección, la eliminación de `X-User-Id`/`X-User-Role` del cliente y la inyección de valores confiables solo tras validar el token.
