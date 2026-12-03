# Especificación: `event-management`

## 1. Propósito y Servicio Propietario

- **Propósito:** Administrar el ciclo de vida completo de los eventos, sus organizadores ficticios, las localidades/categorías (`VIP`, `GENERAL`, `TRIBUNA`) y la definición estructural de la distribución y capacidad de los asientos.
- **Servicio propietario:** `events-service` (Laravel, base de datos `events_db` en PostgreSQL).
- **Consumidores principales:** `api-gateway` (consultas públicas y administración) y `availability-service` (inicialización de inventario de asientos mediante eventos asíncronos).
- **Middleware obligatorio:** `CorrelationIdMiddleware`, `RequestLoggingMiddleware`, `ForceJsonResponseMiddleware` (matriz normativa en `service-communication` §3.1).

## 2. Entidades de Dominio, Máquina de Estados e Invariantes

### Entidades principales
- **Event:** `id` (UUID), `organizer_id` (UUID), `title`, `description`, `category` (`CONCERT` | `SPORTS` | `SHOW`), `venue_name`, `venue_address`, `starts_at` (ISO-8601 UTC), `ends_at` (ISO-8601 UTC), `status` (`DRAFT` | `PUBLISHED` | `CANCELLED` | `COMPLETED`), `created_at`, `updated_at`.
- **Organizer:** `id` (UUID), `name`, `contact_email` (datos simulados).
- **Section (Localidad):** `id` (UUID), `event_id` (UUID), `name`, `category` (`VIP` | `GENERAL` | `TRIBUNA`), `price_cents` (entero positivo), `currency` (`USD`), `rows_count` (entero positivo), `seats_per_row` (entero positivo), `capacity` (calculado: `rows_count * seats_per_row`).

### Máquina de estados de `Event`
- `DRAFT` -> `PUBLISHED` | `CANCELLED`
- `PUBLISHED` -> `CANCELLED` | `COMPLETED`
- `CANCELLED` -> estado terminal (no admite transiciones)
- `COMPLETED` -> estado terminal (no admite transiciones)

### Invariantes
1. `ends_at` DEBE ser estrictamente posterior a `starts_at`.
2. Un evento `PUBLISHED` DEBE tener al menos una localidad (`Section`) con `capacity > 0`.
3. La combinación `(event_id, name)` en `sections` DEBE ser única.
4. No se PUEDE reducir `rows_count` ni `seats_per_row` ni eliminar una localidad si el evento ya está en estado `PUBLISHED` y existen asientos generados en `availability-service` (debe cancelarse el evento o gestionarse en estado `DRAFT`).
5. Cada asiento definido por una localidad se identifica de forma determinista por `(row_label, seat_number)` donde `row_label` inicia en `A`, `B`, ... y `seat_number` inicia en `1..seats_per_row`.

## 3. Requisitos Normativos

- **REQ-EVT-01:** El servicio DEBE permitir registrar nuevos eventos con datos validados mediante DTO/FormRequest, asignando por defecto el estado `DRAFT` salvo que se indique explícitamente la publicación tras cumplir los invariantes.
- **REQ-EVT-02:** El servicio DEBE permitir consultar el catálogo de eventos disponibles (`status = PUBLISHED`) con soporte de paginación y filtros por `category`, rango de fechas (`from`, `to`) y búsqueda textual (`q`).
- **REQ-EVT-03:** El servicio DEBE permitir consultar el detalle de un evento específico incluyendo todas sus localidades, precios y capacidad total configurada.
- **REQ-EVT-04:** El servicio DEBE permitir actualizar metadatos de un evento y gestionar sus localidades (`VIP`, `GENERAL`, `TRIBUNA`) definiendo `rows_count`, `seats_per_row` y `price_cents`.
- **REQ-EVT-05:** El servicio DEBE soportar la cancelación lógica de eventos. NO DEBE eliminar físicamente un evento que ya haya sido publicado; en su lugar DEBE transicionar a `CANCELLED` y publicar el evento `event.cancelled`. Para un evento `DRAFT`, la eliminación lógica DEBE responder `204 No Content` sin publicar `event.cancelled`. Para un evento `PUBLISHED`, DEBE responder `200 OK` después de transicionar a `CANCELLED` y publicar `event.cancelled`.
- **REQ-EVT-06:** Cuando un evento pase a estado `PUBLISHED` o se cree una nueva localidad en un evento publicado, el servicio DEBE publicar el evento `event.seats.initialized` en RabbitMQ (`ticketing.events`) con la definición completa de filas y asientos para que `availability-service` materialice el inventario.
- **REQ-EVT-07:** Todas las respuestas de error DEBEN seguir el formato estándar RFC 7807 (`application/problem+json`).
- **REQ-EVT-08:** El servicio DEBERÍA utilizar caché en Redis con TTL corto (ej. 60 segundos) para el listado público de eventos, invalidándolo ante cualquier creación, actualización o cancelación.
- **REQ-EVT-09:** Un scheduler DEBE marcar como `COMPLETED` los eventos en estado `PUBLISHED` con `ends_at < NOW()`. Esta transición NO DEBE publicar ningún evento de asientos ni involucrar a `availability-service`.

Todo evento publicado por este servicio DEBE usar el sobre de REQ-COM-04 y persistirse en `outbox_messages` según REQ-COM-09.

## 4. Escenarios de Aceptación

### Escenario 1: Registro exitoso de evento y localidad
- **Dado** un organizador simulado existente en `events_db`
- **Cuando** un cliente envía `POST /api/v1/events` con título, categoría `CONCERT`, recinto y fechas válidas (`starts_at < ends_at`)
- **Entonces** el servicio responde `201 Created` con el evento en estado `DRAFT`
- **Y cuando** se envía `POST /api/v1/events/{eventId}/sections` con categoría `VIP`, `rows_count: 5`, `seats_per_row: 10`, `price_cents: 15000`
- **Entonces** el servicio responde `201 Created` con `capacity: 50`.

### Escenario 2: Publicación de evento y emisión de inventario inicial
- **Dado** un evento en estado `DRAFT` con al menos una localidad configurada
- **Cuando** se envía `PUT /api/v1/events/{eventId}` con `status: "PUBLISHED"`
- **Entonces** el servicio responde `200 OK` con el evento en estado `PUBLISHED`
- **Y** publica un mensaje en RabbitMQ con routing key `event.seats.initialized` cuyo `payload` contiene el `event_id`, las localidades y los identificadores `(row_label, seat_number)`.

### Escenario 3: Rechazo por fechas inválidas
- **Dado** una solicitud `POST /api/v1/events` donde `ends_at <= starts_at`
- **Cuando** el servicio valida el DTO de entrada
- **Entonces** responde `422 Unprocessable Entity` con formato RFC 7807 indicando el error en el campo `ends_at` y no persiste ningún registro.

### Escenario 4: Intento de publicar un evento sin localidades
- **Dado** un evento en estado `DRAFT` sin localidades asociadas
- **Cuando** se solicita cambiar su estado a `PUBLISHED`
- **Entonces** el servicio responde `422 Unprocessable Entity` indicando que el evento requiere al menos una localidad antes de publicarse.

### Escenario 5: Eliminación lógica de evento en borrador
- **Dado** un evento en estado `DRAFT`
- **Cuando** se envía `DELETE /api/v1/events/{eventId}`
- **Entonces** el servicio marca el evento como `CANCELLED`, no publica `event.cancelled` y responde `204 No Content`.

### Escenario 6: Cancelación de evento ya publicado
- **Dado** un evento en estado `PUBLISHED`
- **Cuando** se envía `DELETE /api/v1/events/{eventId}`
- **Entonces** el servicio no borra el registro físicamente, cambia su estado a `CANCELLED`, publica `event.cancelled` con el sobre estándar y responde `200 OK`.

### Escenario 7: Consulta paginada con filtros
- **Dado** que existen eventos simulados de categorías `CONCERT`, `SPORTS` y `SHOW` en estados `DRAFT` y `PUBLISHED`
- **Cuando** un usuario consulta `GET /api/v1/events?category=CONCERT&page=1&per_page=10`
- **Entonces** el servicio responde `200 OK` devolviendo únicamente eventos `PUBLISHED` de categoría `CONCERT` con metadatos de paginación.

### Escenario 8: Finalización automática de eventos pasados
- **Dado** un evento en estado `PUBLISHED` con `ends_at < NOW()`
- **Cuando** ejecuta el scheduler de finalización
- **Entonces** el evento pasa a `COMPLETED`, no se publica ningún evento de asientos y no se modifica el inventario en `availability-service`.

## 5. Contratos de API y Eventos

### Endpoints REST
| Método | Ruta | Descripción | Códigos HTTP |
|---|---|---|---|
| `GET` | `/api/v1/events` | Listar eventos `PUBLISHED` (filtros: `category`, `from`, `to`, `q`, `page`, `per_page`) | `200` |
| `POST` | `/api/v1/events` | Crear un nuevo evento | `201`, `422` |
| `GET` | `/api/v1/events/{eventId}` | Obtener detalle de evento y sus localidades | `200`, `404` |
| `PUT` | `/api/v1/events/{eventId}` | Actualizar evento o cambiar estado (`DRAFT` -> `PUBLISHED`) | `200`, `404`, `409`, `422` |
| `DELETE` | `/api/v1/events/{eventId}` | Eliminar lógicamente un `DRAFT` (`204`) o cancelar un `PUBLISHED` (`200` tras `CANCELLED`) | `204` para `DRAFT`, `200` para `PUBLISHED`, `404` |
| `GET` | `/api/v1/events/{eventId}/sections` | Listar localidades de un evento | `200`, `404` |
| `POST` | `/api/v1/events/{eventId}/sections` | Crear localidad (`VIP`, `GENERAL`, `TRIBUNA`) | `201`, `404`, `409`, `422` |
| `PUT` | `/api/v1/events/{eventId}/sections/{sectionId}` | Actualizar localidad (solo en `DRAFT`) | `200`, `404`, `409`, `422` |
| `DELETE` | `/api/v1/events/{eventId}/sections/{sectionId}` | Eliminar localidad (solo en `DRAFT`) | `204`, `404`, `409` |

### Eventos RabbitMQ (Exchange: `ticketing.events`)
- **`event.seats.initialized`**:
  ```json
  {
    "message_id": "uuid",
    "event_type": "event.seats.initialized",
    "occurred_at": "2026-12-03T15:00:00Z",
    "correlation_id": "uuid",
    "producer": "events-service",
    "payload": {
      "event_id": "uuid",
      "sections": [
        {
          "section_id": "uuid",
          "name": "VIP Norte",
          "category": "VIP",
          "price_cents": 15000,
          "rows_count": 5,
          "seats_per_row": 10
        }
      ]
    }
  }
  ```
- **`event.cancelled`**:
  ```json
  {
    "message_id": "uuid",
    "event_type": "event.cancelled",
    "occurred_at": "2026-12-03T15:00:00Z",
    "correlation_id": "uuid",
    "producer": "events-service",
    "payload": {
      "event_id": "uuid",
      "reason": "Cancelado por el organizador"
    }
  }
  ```

## 6. Criterios de Validación

1. Pruebas de integración PHPUnit verifican CRUD completo de eventos y localidades, reglas de validación de fechas y transiciones de estado.
2. Prueba automatizada confirma que al publicar un evento se emite `event.seats.initialized` con el sobre estándar y la estructura exacta esperada en `payload`.
3. Prueba de caché verifica que `GET /api/v1/events` sirve desde Redis tras la primera consulta y se invalida tras una actualización.
4. Prueba automatizada confirma que `DELETE /api/v1/events/{eventId}` responde `204` para `DRAFT` y `200` para `PUBLISHED`, publicando `event.cancelled` solo en el segundo caso.
5. Prueba automatizada confirma que el scheduler transiciona a `COMPLETED` eventos `PUBLISHED` con `ends_at < NOW()` sin publicar eventos de asientos.
6. La documentación Swagger/OpenAPI expone y valida todos los endpoints públicos a través del `api-gateway`.
