# Propuesta de Cambio: `mvp-ticketing-platform`

## 1. Contexto y Planteamiento del Problema

Las plataformas de venta y reserva de entradas enfrentan picos extremos de demanda en eventos populares (conciertos, deportes y espectáculos). En estos escenarios, múltiples usuarios intentan reservar simultáneamente los mismos asientos, lo que en arquitecturas monolíticas o mal coordinadas provoca:

- **Condiciones de carrera y doble asignación:** dos usuarios consiguen reservar o comprar el mismo asiento.
- **Bloqueos indefinidos de inventario:** usuarios que inician una compra y abandonan el flujo sin liberar los asientos.
- **Pagos duplicados:** reintentos de red o envíos simultáneos que procesan múltiples cobros sobre una misma reserva.
- **Acoplamiento fuerte:** fallos en un módulo (por ejemplo, pagos) degradan la consulta del catálogo de eventos.

El objetivo de este cambio es construir el MVP completo del **Sistema de Venta y Reserva de Entradas para Eventos**, demostrando una arquitectura backend distribuida en microservicios con **Laravel**, **PostgreSQL** (base de datos por servicio), **Redis**, **RabbitMQ**, **Docker** y un frontend demostrativo en **React / Next.js**, garantizando consistencia estricta bajo alta concurrencia.

## 2. Solución Propuesta

Implementar una plataforma compuesta por:

1. **Cuatro microservicios independientes en Laravel** con persistencia aislada en PostgreSQL:
   - `events-service`: administración de eventos, organizadores ficticios, localidades (`VIP`, `GENERAL`, `TRIBUNA`) y distribución de asientos.
   - `availability-service`: fuente de verdad del estado de cada asiento (`AVAILABLE`, `RESERVED`, `SOLD`) con bloqueo pesimista `SELECT FOR UPDATE` ordenado por `seat_id` y coordinación en Redis.
   - `bookings-service`: gestión de reservas temporales con TTL (`BOOKING_TTL_SECONDS=600`), worker de expiración (`FOR UPDATE SKIP LOCKED`), compensación ante fallos y módulo interno de emisión de entradas digitales con código QR (`ticket-generation`).
   - `payments-service`: procesamiento simulado de pagos (`APPROVE`, `REJECT`, `AUTO`), registro de transacciones, notificación asíncrona e idempotencia estricta.
2. **Un `api-gateway` en Laravel**: enrutamiento centralizado, autenticación simulada con usuarios de prueba, propagación de `X-Correlation-Id` e `Idempotency-Key`, bloqueo de rutas internas y documentación agregada Swagger/OpenAPI.
3. **Comunicación híbrida:** REST síncrono para operaciones que requieren bloqueo inmediato y RabbitMQ (`ticketing.events` + `ticketing.dlx`) para eventos de dominio y compensación con deduplicación en consumidores.
4. **Un frontend demostrativo en React / Next.js**: interfaz funcional para recorrer el flujo completo de compra (catálogo -> mapa de asientos -> reserva temporal con temporizador -> pago simulado -> visualización de entradas con QR).
5. **Suite de verificación:** pruebas automatizadas funcionales y de concurrencia con PHPUnit + documentación interactiva Swagger/OpenAPI 3.1.

## 3. Alcance

### Dentro del alcance (In-Scope)
- Infraestructura completa contenedorizada con Docker Compose (`events-service`, `availability-service`, `bookings-service`, `payments-service`, `api-gateway`, `frontend`, 4 instancias/bases PostgreSQL, Redis y RabbitMQ).
- Implementación completa de las 7 especificaciones en `openspec/specs/`:
  - `event-management`
  - `seat-availability`
  - `booking-management`
  - `payment-processing`
  - `ticket-generation`
  - `concurrency-control`
  - `service-communication`
- Seeders reproducibles de datos simulados (conciertos, deportes, espectáculos, organizadores, usuarios de prueba, localidades `VIP`/`GENERAL`/`TRIBUNA` y asientos por fila y número).
- Validación mediante DTOs/FormRequests, manejo centralizado de errores RFC 7807 y documentación OpenAPI/Swagger.
- Pruebas automatizadas funcionales y de concurrencia con PHPUnit.

### Fuera del alcance (Out-of-Scope)
- Integración con pasarelas de pago reales (Stripe, MercadoPago, etc.).
- Venta de entradas mediante proveedores o distribuidores externos.
- Validación física o escaneo presencial de entradas en recintos.
- Aplicaciones móviles nativas (iOS / Android).
- Integración con sistemas comerciales externos de organizadores.
- Colecciones de Postman y pruebas de carga/benchmarks externos (k6 / Artillery); la verificación se cubre mediante PHPUnit y Swagger/OpenAPI.

## 4. Criterios de Éxito

### Funcionales
- El flujo completo de 12 pasos (consulta de eventos -> disponibilidad -> selección -> reserva temporal -> pago simulado -> confirmación -> emisión de entradas QR -> liberación en rechazo/expiración) opera de extremo a extremo tanto vía API (Swagger/OpenAPI) como desde el frontend React / Next.js.
- Todos los endpoints públicos están documentados en Swagger/OpenAPI y cubiertos por pruebas automatizadas PHPUnit.

### Concurrencia e Integridad
- **0 reservas o ventas duplicadas:** ante 50 solicitudes concurrentes por el mismo asiento, exactamente 1 tiene éxito (`201 Created`) y 49 reciben `409 Conflict`.
- **0 deadlocks:** solicitudes cruzadas multi-asiento (`[S1, S2]` vs `[S2, S1]`) se resuelven sin errores `SQLSTATE 40P01`.
- **0 cobros duplicados:** múltiples envíos simultáneos de pago (con misma o distinta `Idempotency-Key`) producen exactamente 1 transacción `APPROVED` por reserva.
- **Expiración consistente:** las reservas vencidas liberan sus asientos automáticamente y no pueden confirmarse de forma tardía.

### Observabilidad y Verificación
- Suite PHPUnit pasando al 100% en todos los microservicios (funcionales, integración y concurrencia) y especificaciones Swagger/OpenAPI generadas sin errores.

## 5. Riesgos y Mitigaciones

| Riesgo | Impacto | Mitigación |
|---|---|---|
| Deadlocks en reservas multi-asiento bajo alta contención | Alto | Ordenar siempre `seat_ids` ascendentemente antes de `SELECT ... FOR UPDATE` y aplicar `SET LOCAL lock_timeout = '3s'`. |
| Inconsistencia entre `bookings-service` y `availability-service` ante fallo parcial | Alto | Compensación inmediata (`release`) si falla la persistencia local de la reserva, respaldada por TTL de asiento (`reserved_until`) y eventos asíncronos. |
| Entrega duplicada de mensajes en RabbitMQ | Medio | Tabla `processed_messages` por servicio consumidor y operaciones de confirmación/liberación/emisión estrictamente idempotentes. |
| Carrera entre expiración de reserva y pago aprobado tardío | Alto | Bloqueo de fila (`SELECT FOR UPDATE`) sobre `bookings.id` en ambos flujos; si `status != PENDING`, el pago tardío no confirma la reserva y registra evento de compensación. |
| Indisponibilidad temporal de Redis | Medio | Redis actúa como capa rápida de lock/caché; las restricciones de unicidad y `SELECT FOR UPDATE` en PostgreSQL mantienen la consistencia garantizada. |
