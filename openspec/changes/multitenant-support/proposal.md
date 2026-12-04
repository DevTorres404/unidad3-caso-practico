# Propuesta de Cambio: `multitenant-support`

## 1. Contexto y Planteamiento del Problema

El MVP actual (`mvp-ticketing-platform`) implementa una plataforma distribuida de venta y reserva de entradas con alta integridad transaccional y control de concurrencia, pero opera bajo un modelo **single-tenant**: todos los organizadores, eventos, asientos, reservas, pagos, entradas, claves Redis, eventos RabbitMQ y usuarios de prueba comparten un único espacio lógico global.

En un escenario SaaS realista donde múltiples promotoras, recintos o ligas deportivas operan sobre la misma infraestructura compartida, carecer de aislamiento multitenant produce riesgos críticos:

- **Fuga de datos entre clientes:** cualquier consulta de catálogo, administración de eventos (`ADMIN`) o consulta por UUID podría exponer información de otra organización.
- **Colisión de claves de negocio y concurrencia:** identificadores como `contact_email`, `idempotency_key`, `ticket_code`, claves de caché de catálogo o locks en Redis compiten globalmente entre organizaciones independientes.
- **Reuso indebido de credenciales y entradas:** un token Bearer o un código QR firmado no está vinculado criptográficamente a un inquilino específico.
- **Contaminación en procesos asíncronos:** consumidores RabbitMQ y schedulers (`bookings:expire`, `events:complete-past`, `*:dispatch-outbox`) no aíslan el contexto de inquilino por mensaje o lote.
- **Falta de separación estricta de roles y visibilidad operativa:** sin control estricto por rol en backend y UI, administradores podrían ejecutar compras de entradas o carecer de vistas de ventas/boletos acotadas a su tenant, y los operadores de plataforma no tendrían observabilidad consolidada multi-tenant sin debilitar RLS.

El objetivo de este cambio es incorporar **soporte multitenant de extremo a extremo** en los 5 servicios Laravel 12, las 4 bases PostgreSQL 16, Redis 7, RabbitMQ 3.13 y el frontend Next.js 16, manteniendo intactas las garantías de concurrencia ACID, el patrón *database-per-service*, el límite de exposición en red y la política de datos simulados.

## 2. Solución Propuesta

Adoptar una estrategia de **Base de Datos Compartida por Microservicio + columna obligatoria `tenant_id` (UUID) + PostgreSQL Row-Level Security (RLS)** como defensa en profundidad, respaldada por aislamiento explícito en cada capa del sistema:

1. **Registro, Resolución de Tenants y Separación Estricta de Roles en `api-gateway` y Microservicios:**
   - Catálogo de tenants persistido en Redis (consistente con la autenticación simulada existente) con al menos dos tenants de demostración reproducibles (`luna-live` y `arena-pro`) con UUIDs deterministas.
   - Resolución en `ResolveTenantMiddleware` por encabezado `X-Tenant-Slug` o subdominio `Host` (`{slug}.localhost`), eliminando cualquier `X-Tenant-Id` entrante manipulado por clientes externos e inyectando `X-Tenant-Id` y `X-Tenant-Slug` confiables hacia los servicios downstream.
   - Vinculación estricta de usuarios y tokens Bearer a un único `tenant_id` (`403 tenant_mismatch` si un token del tenant A intenta operar contra el tenant B), definiendo 3 experiencias estrictamente separadas: `USER` (cliente comprador del tenant), `ADMIN` (organizador del tenant) y `SUPER_ADMIN` (monitor de plataforma, `superadmin@platform.local`).
   - **Prohibición de compra en backend (defensa en profundidad):** tanto `api-gateway` como `bookings-service` y `payments-service` rechazan con `403 Forbidden` (`role-forbidden-purchase`) cualquier intento de `ADMIN` o `SUPER_ADMIN` sobre `POST /api/v1/bookings`, `POST /api/v1/bookings/{id}/cancel` y `POST /api/v1/payments`; asimismo `USER` recibe `403` en `/api/v1/admin/*` y `/api/v1/platform/*`, y `ADMIN` recibe `403` en `/api/v1/platform/*`.
   - **Visibilidad de ventas y boletos del organizador (`ADMIN`):** endpoints dedicados `GET /api/v1/admin/bookings` y `GET /api/v1/admin/events/{eventId}/tickets` (enrutados por `api-gateway` hacia `bookings-service` bajo `X-Tenant-Id`, rol `ADMIN` y RLS) para inspeccionar todas las reservas y boletos emitidos/anulados exclusivamente de su propio tenant.
2. **Aislamiento de Persistencia con PostgreSQL RLS (Defensa en Profundidad):**
   - Incorporar `tenant_id UUID NOT NULL` en todas las tablas de negocio y soporte de `events_db`, `availability_db`, `bookings_db` y `payments_db`.
   - Actualizar restricciones únicas, índices únicos parciales y claves primarias compuestas (`(tenant_id, ...)`), incluyendo `idempotency_records`, `processed_messages` y `payment_booking_locks`.
   - Habilitar `ENABLE ROW LEVEL SECURITY` y `FORCE ROW LEVEL SECURITY` con políticas basadas en `SET LOCAL app.current_tenant_id = '<uuid>'`, ejecutando las conexiones de aplicación bajo un rol PostgreSQL `NOSUPERUSER NOBYPASSRLS` para garantizar cumplimiento real en el motor.
3. **Aislamiento en Aplicación, Concurrencia y Redis:**
   - Introducir `TenantContext`, `RequireTenantContextMiddleware` y global scopes Eloquent en los 4 microservicios.
   - Prefijar todas las claves Redis con `tenant_id` (`gateway:tenant:{tenant_id}:*`, `events:tenant:{tenant_id}:catalog:*`, `seat:lock:{tenant_id}:{seat_id}`, `payment:lock:{tenant_id}:{booking_id}`, `idempotency:{service}:tenant:{tenant_id}:{key}`) y particionar `pg_advisory_xact_lock` y el `request_hash` de idempotencia por `tenant_id`.
4. **Propagación en Mensajería Asíncrona, Workers, Schedulers y Códigos QR:**
   - Extender el sobre canónico de RabbitMQ y `outbox_messages` con `tenant_id` obligatorio, validado en `ValidateEventEnvelopeMiddleware` y aplicado en `TenantConsumerContextMiddleware` (con limpieza garantizada en `finally`).
   - Refactorizar schedulers (`bookings:expire`, `events:complete-past`, `*:dispatch-outbox`, `*:purge-processed-messages`) para descubrir tenants pendientes mediante funciones PostgreSQL `SECURITY DEFINER` acotadas y ejecutar cada tenant en su propia transacción RLS.
   - Vincular los códigos QR al tenant firmando `{tenant_id}|{ticket_code}|{event_id}|{seat_id}|{issued_at}|{hmac}` en `TicketGeneratorService`.
5. **Consola de Monitoreo Global `SUPER_ADMIN` con Agregación Compatible con RLS:**
   - Gestión de tenants (`GET /api/v1/platform/tenants`, `POST /api/v1/platform/tenants`, `PATCH /api/v1/platform/tenants/{tenantId}`) y monitoreo operativo (`GET /api/v1/platform/metrics/overview` y `GET /api/v1/platform/tenants/{tenantId}/metrics`) en `api-gateway`.
   - Fan-out interno con `X-Internal-Service-Token` hacia `GET /api/v1/internal/platform/metrics` en los 4 microservicios, respaldado por funciones PostgreSQL `SECURITY DEFINER` de solo lectura acotadas que retornan únicamente conteos y sumas agrupados por `tenant_id` (eventos, asientos, reservas, boletos, transacciones e ingresos aprobados por moneda), sin exponer PII ni debilitar RLS.
6. **Integración Multitenant y Espacios de Trabajo Separados por Rol en Frontend (`frontend/`):**
   - Selector inicial de tenants en `/` conectado a `GET /api/v1/tenants` y enrutamiento contextual bajo `/t/[tenantSlug]/...` (con soporte opcional de subdominio).
   - Propagación automática de `X-Tenant-Slug` en `src/lib/api.ts`, sesiones aisladas por tenant en `src/lib/session.ts` (`butaca.session.v2.<tenantSlug>`), sesión independiente de plataforma (`butaca.platform.session.v2`) y claves de intención aisladas en `src/lib/intents.ts`.
   - Tres espacios de trabajo exclusivos: `USER` en `/t/[tenantSlug]/*` (flujo de compra y «Mis reservas»/«Mis entradas»); `ADMIN` únicamente en `/t/[tenantSlug]/admin/*` (Eventos, `/t/[tenantSlug]/admin/ventas` y pestaña «Boletos vendidos» en `/t/[tenantSlug]/admin/eventos/[id]`, redirigiendo fuera de rutas de compra); `SUPER_ADMIN` únicamente en `/platform/*` (KPIs globales, tabla en vivo de tenants, detalle por tenant y acciones crear/suspender/activar).

## 3. Alcance

### Dentro del alcance (In-Scope)
- Especificación normativa completa en `openspec/specs/tenant-isolation/spec.md` (`REQ-TNT-01` a `REQ-TNT-15`).
- Cambios en `api-gateway`, `events-service`, `availability-service`, `bookings-service`, `payments-service`, sus workers y schedulers, scripts de inicialización/seeders y `frontend/`.
- Migraciones aditivas/reconstructivas en las 4 bases PostgreSQL con `tenant_id`, índices compuestos, políticas RLS, roles PostgreSQL no superusuario (`*_app`) y funciones `SECURITY DEFINER` acotadas de descubrimiento (schedulers) y agregación de métricas (plataforma).
- Endpoints de ventas y boletos para `ADMIN` (`GET /api/v1/admin/bookings`, `GET /api/v1/admin/events/{eventId}/tickets`), middleware de bloqueo de compras para `ADMIN`/`SUPER_ADMIN` en gateway y microservicios, y consola de monitoreo global `SUPER_ADMIN` (`/api/v1/platform/metrics/*`, `/api/v1/internal/platform/metrics`, frontend `/platform/*`).
- Seeders reproducibles para al menos 2 tenants activos (`luna-live` y `arena-pro`) con organizadores, eventos, localidades, asientos, reservas históricas, usuarios independientes y cuenta `SUPER_ADMIN` (`superadmin@platform.local`).
- Actualización de documentación OpenAPI/Swagger (`/api/docs`) reflejando `X-Tenant-Slug`, endpoints `/api/v1/tenants*`, `/api/v1/admin/*`, `/api/v1/platform/*` y errores RFC 7807 multitenant y de roles.
- Suite automatizada de pruebas de aislamiento cruzado, bloqueo de roles, agregación segura `SUPER_ADMIN` y concurrencia en PHPUnit (contra PostgreSQL real con RLS activo) y pruebas frontend con Vitest y Playwright.

### Fuera del alcance (Out-of-Scope)
- Aprovisionamiento de una base de datos física separada por tenant (*database-per-tenant*) o esquemas PostgreSQL dinámicos por tenant (*schema-per-tenant*).
- Facturación SaaS, planes de suscripción, cuotas de uso, límites de tasa comerciales o pasarelas de pago reales.
- Gestión de dominios personalizados con emisión automatizada de certificados TLS/SSL (ACME/Let's Encrypt).
- Federación de identidad empresarial (SSO/SAML/OIDC externo) o migración de datos entre tenants.
- Validación presencial de entradas o aplicaciones móviles nativas (se mantienen las restricciones base del proyecto).

## 4. Criterios de Éxito

### Funcionales
- Un usuario `USER` puede seleccionar `luna-live` o `arena-pro` en el frontend (o vía `X-Tenant-Slug` / subdominio en API) y completar de extremo a extremo el flujo de compra (catálogo -> mapa de asientos -> reserva temporal -> pago simulado -> emisión de entradas QR) con datos completamente independientes por tenant.
- Un organizador `ADMIN` puede gestionar eventos de su tenant y consultar todas las ventas y boletos emitidos/anulados en `/t/[tenantSlug]/admin/ventas` y en la sección «Boletos vendidos» de `/t/[tenantSlug]/admin/eventos/[id]` (`GET /api/v1/admin/bookings` y `GET /api/v1/admin/events/{eventId}/tickets`), estrictamente acotados a su tenant y sin acceso a flujos de compra.
- Un operador `SUPER_ADMIN` (`superadmin@platform.local`) puede administrar tenants (`GET/POST/PATCH /api/v1/platform/tenants*`) y monitorear KPIs globales y métricas detalladas por tenant (`GET /api/v1/platform/metrics/overview` y `GET /api/v1/platform/tenants/{tenantId}/metrics`) desde la consola `/platform/*`.
- Los endpoints de descubrimiento (`GET /api/v1/tenants`), administración de tenant (`/api/v1/admin/*`) y plataforma (`/api/v1/platform/*`) funcionan y están documentados en OpenAPI/Swagger.

### Aislamiento y Seguridad
- **0 fugas de lectura o escritura entre tenants:** pruebas automatizadas contra PostgreSQL real demuestran que ningún usuario ni `ADMIN` del tenant A puede leer, modificar, reservar, pagar, cancelar ni consultar ventas/boletos del tenant B (`403` en gateway ante `tenant_mismatch`, `404` en microservicios downstream).
- **Separación estricta de roles y 0 compras privilegiadas:** `ADMIN` y `SUPER_ADMIN` reciben `403 Forbidden` (`role-forbidden-purchase`) en `POST /api/v1/bookings`, `POST /api/v1/bookings/{id}/cancel` y `POST /api/v1/payments` tanto en `api-gateway` como en `bookings-service` y `payments-service` (y redirección en UI); `USER` recibe `403` en `/api/v1/admin/*` y `/api/v1/platform/*`; `ADMIN` recibe `403` en `/api/v1/platform/*`.
- **Agregación `SUPER_ADMIN` sin PII ni debilitamiento de RLS:** las métricas multi-tenant se obtienen exclusivamente mediante funciones PostgreSQL `SECURITY DEFINER` de solo lectura que retornan conteos y sumas agrupados por `tenant_id`, manteniendo `NOSUPERUSER NOBYPASSRLS` en los roles `*_app` y cero acceso a filas individuales de negocio.
- **RLS verificable a nivel de motor:** una consulta SQL sin cláusula `WHERE tenant_id` ejecutada con el rol de aplicación retorna exclusivamente filas del tenant activo en `app.current_tenant_id`, y retorna `0` filas / error `SQLSTATE 42501` en escritura si la variable de sesión no está fijada.
- **0 suplantación de encabezados:** `X-Tenant-Id` enviado por un cliente externo es ignorado y reemplazado siempre por el `api-gateway`.
- **0 validación cruzada de QR:** un `qr_payload` emitido en `luna-live` falla la verificación HMAC bajo `arena-pro`.

### Concurrencia y Rendimiento
- Se mantienen al 100% los criterios de `concurrency-control`: `1` `201 Created` y `N-1` `409 Conflict` ante contención sobre el mismo asiento dentro de un tenant, `0` deadlocks (`SQLSTATE 40P01`) en reservas cruzadas multi-asiento y `1` pago `APPROVED` por reserva.
- **0 contención cruzada de idempotencia:** solicitudes simultáneas con la misma `Idempotency-Key` en dos tenants distintos se completan en paralelo sin bloqueos ni falsos `409 Conflict`.

### Observabilidad y Verificación
- Todos los logs HTTP, de workers y de schedulers incluyen `tenant_id` junto con `correlation_id`.
- 100% de las suites PHPUnit (funcionales, concurrencia y aislamiento multitenant) y Vitest/Playwright aprueban contra el stack Docker manteniendo el límite de exposición (`api-gateway:8000` único backend público; servicios `:8001`–`:8004`, DBs, Redis y RabbitMQ en `127.0.0.1`).

## 5. Riesgos y Mitigaciones

| Riesgo | Impacto | Mitigación |
|---|---|---|
| El usuario PostgreSQL por defecto de Docker (`POSTGRES_USER`) es `SUPERUSER` y omite RLS silenciosamente | Crítico | Crear roles dedicados `events_app`, `availability_app`, `bookings_app` y `payments_app` con `NOSUPERUSER NOBYPASSRLS`, activar `FORCE ROW LEVEL SECURITY` y validar RLS en pruebas PHPUnit contra PostgreSQL real. |
| Fuga de `TenantContext` en procesos de larga duración (`availability-worker`, `bookings-worker`, schedulers o PHP-FPM con estado estático) | Crítico | Limpiar `TenantContext::clear()` siempre en un bloque `finally` al término de cada solicitud HTTP, mensaje RabbitMQ y lote de scheduler; usar exclusivamente `SET LOCAL` (alcance de transacción) en PostgreSQL, nunca `SET` de sesión. |
| Fuga de caché Redis o invalidación cruzada entre tenants | Alto | Estandarizar todas las claves Redis con `tenant_id` explícito (`events:tenant:{tenant_id}:*`, `seat:lock:{tenant_id}:*`, `payment:lock:{tenant_id}:*`, `idempotency:{app}:tenant:{tenant_id}:*`) y cubrir con pruebas automatizadas. |
| Colisión de `pg_advisory_xact_lock` o `idempotency_records` entre tenants que envían la misma `Idempotency-Key` | Medio | Incluir `tenant_id` en el texto pasado a `hashtextextended()`, en la clave primaria compuesta `(tenant_id, idempotency_key)` y en el cálculo del `request_hash`. |
| Degradación de consultas al añadir `tenant_id` a tablas con alta contención | Medio | Colocar `tenant_id` como columna líder en todos los índices compuestos y parciales (`(tenant_id, event_id, status)`, `(tenant_id, expires_at) WHERE status = 'PENDING'`, etc.). |
| Incompatibilidad de pruebas locales en SQLite con sentencias RLS específicas de PostgreSQL | Medio | Condicionar sentencias DDL/DML específicas de PostgreSQL (`SET LOCAL`, `ENABLE ROW LEVEL SECURITY`) a `driver === 'pgsql'`, manteniendo global scopes Eloquent activos en SQLite y ejecutando la verificación obligatoria de RLS en el stack PostgreSQL Docker (`*_test`). |
| Exposición de PII o debilitamiento de RLS al agregar métricas multi-tenant para `SUPER_ADMIN` | Crítico | Prohibir `BYPASSRLS` y consultas abiertas multi-tenant en los roles `*_app`; encapsular la lectura únicamente en funciones PostgreSQL `SECURITY DEFINER` de solo lectura con `SET search_path = public, pg_temp` que devuelvan exclusivamente conteos y sumas `GROUP BY tenant_id`, invocadas solo por `GET /api/v1/internal/platform/metrics` tras validar `X-Internal-Service-Token` y rol `SUPER_ADMIN` en gateway. |
| Dependencia exclusiva de la interfaz para impedir compras de `ADMIN` o `SUPER_ADMIN` | Alto | Aplicar defensa en profundidad obligatoria en backend: `api-gateway` (`SimulatedBearerAuthMiddleware` / `EnsureCustomerRoleMiddleware`) y `bookings-service`/`payments-service` (`RequireCustomerRoleMiddleware`) rechazan con `403 role-forbidden-purchase` cualquier mutación de compra/cancelación/pago con `X-User-Role !== 'USER'`. |
