# Especificación: `concurrency-control`

## 1. Propósito y Servicios Participantes

- **Propósito:** Definir los mecanismos técnicos obligatorios para prevenir condiciones de carrera, reservas duplicadas, ventas dobles, pagos duplicados y deadlocks en escenarios de alta demanda concurrente.
- **Servicios participantes:** Transversal a `availability-service`, `bookings-service` y `payments-service`, con soporte de PostgreSQL y Redis. Los middleware obligatorios se rigen por `service-communication` §3.1 y REQ-COM-10.

## 2. Invariantes de Consistencia

1. **Exclusividad de asiento:** En ningún instante pueden existir dos reservas activas (`PENDING` o `CONFIRMED`) ni dos ventas (`SOLD`) sobre el mismo `seat_id`.
2. **Orden determinista de bloqueo:** Toda transacción que bloquee múltiples filas de `seats` DEBE ordenar los `seat_id` ascendentemente antes de ejecutar `SELECT ... FOR UPDATE`, eliminando la posibilidad de deadlocks circulares (A->B vs B->A).
3. **Defensa en profundidad:** El bloqueo distribuido en Redis es una capa de optimización/coordinación rápida; la garantía definitiva de consistencia DEBE residir siempre en las transacciones ACID, bloqueos pesimistas y restricciones de unicidad de PostgreSQL.
4. **Expiración segura:** `bookings-service` es la única autoridad de expiración. La expiración de una reserva y una confirmación de pago concurrente sobre la misma reserva DEBEN serializarse mediante bloqueo de fila (`SELECT ... FOR UPDATE`) sobre `bookings.id`. `availability-service` NO DEBE liberar asientos mediante un temporizador propio; solo puede reclamar un asiento expirado durante una nueva reserva con actualización condicional por `current_booking_id` y `reserved_until < NOW()`.
5. **Idempotencia estricta:** Los reintentos de red o dobles envíos con la misma `Idempotency-Key` NUNCA deben generar efectos secundarios duplicados.

## 3. Requisitos Normativos

- **REQ-CON-01 (Transacciones y bloqueo pesimista):** `availability-service` DEBE ejecutar el bloqueo de asientos dentro de una transacción PostgreSQL utilizando `SELECT * FROM seats WHERE event_id = :eventId AND id IN (:sortedSeatIds) ORDER BY id ASC FOR UPDATE`. Un asiento no disponible o con propietario distinto DEBE responder `409 Conflict`.
- **REQ-CON-02 (Índices únicos en PostgreSQL):**
  - En `availability_db`: índice único en `(event_id, section_id, row_label, seat_number)`.
  - En `bookings_db`: índice único parcial en `booking_items (seat_id)` (o tabla de asignaciones activas `active_seat_locks`) donde el estado de la reserva sea activo (`PENDING` o `CONFIRMED`), además de índice único en `bookings (idempotency_key)`.
  - En `payments_db`: índice único en `payment_transactions (idempotency_key)` e índice único parcial en `payment_transactions (booking_id) WHERE status = 'APPROVED'`.
- **REQ-CON-03 (Bloqueos distribuidos en Redis):** Cuando Redis esté disponible, los servicios DEBEN adquirir un lock distribuido antes de invocar bloqueos pesados en base de datos (`lock:seat:{seatId}` con TTL de 5 segundos y `lock:payment:booking:{bookingId}` con TTL de 10 segundos), liberándolo en un bloque `finally` solo si el token propietario coincide (script Lua atómico). Si Redis no está disponible, el servicio DEBE degradar de forma segura apoyándose en PostgreSQL sin comprometer consistencia.
- **REQ-CON-04 (Control de reservas temporales y expiración):** `bookings-service` DEBE asignar `expires_at` al crear cada reserva y ejecutar un worker periódico usando `SELECT id FROM bookings WHERE status = 'PENDING' AND expires_at <= NOW() FOR UPDATE SKIP LOCKED LIMIT 100` para evitar contención entre múltiples instancias del worker. `availability-service` NO DEBE ejecutar un worker de expiración; su reclamo de asientos solo DEBE ocurrir durante el procesamiento de una nueva reserva con actualización condicional por `booking_id` y `reserved_until`.
- **REQ-CON-05 (Idempotencia en endpoints mutables):** `POST /api/v1/bookings` y `POST /api/v1/payments` DEBEN requerir `Idempotency-Key` mediante `IdempotencyKeyMiddleware`. Un encabezado ausente o malformado DEBE responder `400 Bad Request`. El servicio DEBE persistir el hash de la solicitud y la respuesta serializada en `idempotency_records` con TTL mínimo de 24 horas. Misma clave y mismo payload DEBEN responder `200 OK` con la respuesta almacenada; misma clave y payload distinto DEBEN responder `409 Conflict`.
- **REQ-CON-06 (Tiempo de espera acotado en locks):** Las conexiones PostgreSQL en operaciones de reserva DEBEN configurar `SET LOCAL lock_timeout = '3s'` para evitar colas indefinidas bajo contención extrema. Un lock timeout o la indisponibilidad temporal de PostgreSQL DEBEN responder `503 Service Unavailable` con encabezado `Retry-After`.
- **REQ-CON-07 (Métricas de contención):** Los servicios DEBEN registrar logs estructurados con `correlation_id` ante conflictos `409`, timeouts de lock y replays de idempotencia para trazabilidad y diagnóstico.

## 4. Escenarios de Aceptación

### Escenario 1: N usuarios compitiendo por el mismo asiento
- **Dado** un asiento `S1` en estado `AVAILABLE`
- **Cuando** 50 solicitudes concurrentes `POST /api/v1/bookings` intentan reservar `S1` con distintas `Idempotency-Key`
- **Entonces** exactamente 1 solicitud retorna `201 Created`, las 49 restantes retornan `409 Conflict`, y en `availability_db` y `bookings_db` existe exactamente 1 reserva activa para `S1`.

### Escenario 2: Prevención de deadlock en reservas cruzadas multi-asiento
- **Dado** dos asientos disponibles `S1` y `S2`
- **Cuando** el usuario A solicita `[S1, S2]` simultáneamente con el usuario B solicitando `[S2, S1]`
- **Entonces** ambos ordenan internamente los IDs como `[S1, S2]`, no ocurre ningún deadlock en PostgreSQL, exactamente uno obtiene `201 Created` y el otro obtiene `409 Conflict`.

### Escenario 3: Solicitudes simultáneas sobre asientos disjuntos
- **Dado** 100 asientos distintos disponibles en un evento
- **Cuando** 50 usuarios solicitan concurrentemente pares de asientos disjuntos
- **Entonces** las 50 solicitudes retornan `201 Created` sin falsos conflictos y manteniendo baja latencia.

### Escenario 4: Pagos duplicados simultáneos
- **Dado** una reserva `B1` en estado `PENDING`
- **Cuando** llegan 10 peticiones simultáneas `POST /api/v1/payments` para `B1` con la misma `Idempotency-Key`
- **Entonces** se registra exactamente 1 transacción `APPROVED`, la primera respuesta es `201 Created`, las demás son `200 OK` con la transacción original, y no se emiten entradas duplicadas.

### Escenario 5: Expiración concurrente con nueva reserva y pago tardío
- **Dado** una reserva `B1` sobre `S1` que alcanza `expires_at` y el worker de `bookings-service` la marca como `EXPIRED`
- **Cuando** llega un intento de pago para `B1` y otro usuario solicita reservar `S1`
- **Entonces** el pago es rechazado con `409 Conflict`, se registra compensación simulada, no se emiten entradas y el nuevo usuario puede reclamar `S1` mediante actualización condicional sin duplicidad.

### Escenario 6: Lock timeout bajo contención extrema
- **Dado** una transacción de reserva que supera `SET LOCAL lock_timeout = '3s'`
- **Cuando** PostgreSQL aborta la espera de bloqueo
- **Entonces** `bookings-service` responde `503 Service Unavailable` con encabezado `Retry-After` y no persiste reserva huérfana.

## 5. Contratos Técnicos de Concurrencia

### Encabezados HTTP Obligatorios / Estándar
| Encabezado | Uso | Obligatorio en |
|---|---|---|
| `Idempotency-Key` | Identificador único por intención de operación del cliente | `POST /api/v1/bookings`, `POST /api/v1/payments` |
| `X-Correlation-Id` | Trazabilidad distribuida end-to-end | Todas las solicitudes (generado por `api-gateway` si no viene) |
| `X-Internal-Service-Token` | Autenticación de llamadas internas | Todas las rutas `/api/v1/internal/*` |

### Claves de Redis
- Lock de asiento: `lock:seat:{seatId}` (TTL `5s`)
- Lock de pago por reserva: `lock:payment:booking:{bookingId}` (TTL `10s`)
- Caché de idempotencia: `idempotency:{service}:{idempotencyKey}` (TTL `24h`, respaldado en PostgreSQL)

## 6. Criterios de Validación

1. Suite automatizada de pruebas de concurrencia en PHPUnit ejecuta los 6 escenarios anteriores y verifica cero registros duplicados en SQL (`GROUP BY seat_id HAVING COUNT(*) > 1` retorna 0 filas).
2. Inspección de logs de PostgreSQL confirma `0` errores de deadlock (`SQLSTATE 40P01`) bajo prueba de reservas cruzadas.
3. Prueba automatizada confirma que `availability-service` no tiene worker de expiración y que el reclamo condicional solo ocurre durante una nueva reserva.
4. Pruebas de idempotencia y lock timeout verifican `400`, `200`, `409` y `503` con `Retry-After` según REQ-CON-05 y REQ-CON-06.
