# Propuesta de Cambio: `unified-marketplace-auth`

## 1. Contexto y Planteamiento del Problema

La implementación previa (`multitenant-support`) resolvió satisfactoriamente el aislamiento lógico y físico entre organizaciones mediante `tenant_id`, PostgreSQL Row-Level Security (RLS), claves Redis particionadas, sobres RabbitMQ v2 y separación de roles (`USER`, `ADMIN`, `SUPER_ADMIN`). Sin embargo, impuso una experiencia de usuario fragmentada en silos por organización:

1. **Vitrina fragmentada bajo `/t/[tenantSlug]`:** Al ingresar a `/` el comprador es recibido por un selector obligatorio de organizaciones y debe navegar entre escaparates aislados (`/t/luna-live`, `/t/arena-pro`) mediante un `TenantSwitcher` («Cambiar organización»), en lugar de descubrir todos los eventos disponibles en un único catálogo unificado estilo Eventbrite o Passline con identificación clara del organizador.
2. **Identidad de comprador fragmentada por tenant:** Un usuario comprador (`USER`) debe registrarse e iniciar sesión por separado en cada organización (`gateway:tenant:{tenant_id}:user:{email}`), sus sesiones se almacenan aisladas en `butaca.session.v2.<tenantSlug>` y no puede consultar en una sola vista (`/mis-reservas`) todas sus reservas y entradas adquiridas en distintas promotoras.
3. **Flujos de ingreso duplicados y fricción en API:** Existen endpoints y pantallas de login separados (`/t/[tenantSlug]/ingresar` y `/platform/ingresar`), y las peticiones HTTP de compra exigen que el cliente conozca y envíe explícitamente `X-Tenant-Slug` incluso cuando el `event_id` o `booking_id` ya determina de forma unívoca el tenant propietario.
4. **Riesgo de mezcla contextual en espacios administrativos:** Exponer el `TenantSwitcher` o enlaces hacia la tienda pública dentro de las shells administrativas desvía la experiencia de `ADMIN` (organizador dedicado únicamente a sus eventos y ventas) y `SUPER_ADMIN` (operador dedicado únicamente al monitoreo global y gestión de tenants).

El objetivo de `unified-marketplace-auth` es evolucionar la plataforma hacia una **arquitectura de Marketplace Unificado y Autenticación Única**, conservando al 100% la defensa en profundidad multitenant (RLS, `TenantContext`, locks distribuidos e idempotencia por tenant, y bloqueo de compra para `ADMIN`/`SUPER_ADMIN`) mientras se simplifica radicalmente la experiencia del comprador, del organizador y del administrador de plataforma.

## 2. Solución Propuesta

1. **Autenticación Unificada y Comprador Global (`api-gateway`):**
   - Consolidar usuarios y tokens en Redis bajo un espacio de nombres unificado (`gateway:user:{email}` y `gateway:token:{sha256}`), manteniendo los UUID deterministas sembrados para que las reservas y boletos históricos sigan correspondiendo al mismo `user_id`.
   - Convertir al rol `USER` en un **comprador global** (`tenant_id = null`, `tenant_slug = null`) capaz de registrarse (`POST /api/v1/auth/register`) y autenticarse (`POST /api/v1/auth/login`) sin `X-Tenant-Slug` y comprar en cualquier tenant en estado `ACTIVE`.
   - Mantener `ADMIN` vinculado a un `tenant_id`/`tenant_slug` fijo y `SUPER_ADMIN` en ámbito plataforma (`tenant_id = null`), autenticando ambos a través del mismo `POST /api/v1/auth/login` (conservando `POST /api/v1/platform/auth/login` como alias compatible). Si el tenant de un `ADMIN` está `SUSPENDED`, el inicio de sesión retorna `403 tenant-suspended`.

2. **Auto-Resolución de Tenant en `api-gateway` y Lecturas Marketplace Seguras bajo RLS:**
   - Hacer opcional `X-Tenant-Slug` en el gateway: `ResolveTenantMiddleware` conserva precedencia por `X-Tenant-Slug` y subdominio `Host`, pero incorpora auto-resolución contextual por `event_id`, `booking_id`, `payment_id`, `ticket_code` o por el `tenant_id` del token Bearer cuando quien opera es un `ADMIN`.
   - Implementar `MarketplaceController` en `api-gateway` para:
     - `GET /api/v1/events` (sin `X-Tenant-Slug`): consolidar todos los eventos `PUBLISHED` de tenants `ACTIVE` con metadatos del organizador (`tenant: { id, slug, name, branding }`), filtros (`tenant_slug`, `category`, `q`) y paginación.
     - `GET /api/v1/users/{userId}/bookings` (sin `X-Tenant-Slug`): retornar el historial consolidado cross-tenant del comprador enriquecido con información del tenant organizador.
   - Respaldar estas lecturas transversales mediante **5 funciones PostgreSQL `SECURITY DEFINER` de solo lectura y sin PII** (`marketplace_published_events`, `marketplace_event_sections`, `marketplace_event_tenant`, `marketplace_user_bookings`, `marketplace_booking_owner_tenant`) expuestas únicamente en rutas internas protegidas por `X-Internal-Service-Token` (`GET /api/v1/internal/marketplace/*`), sin otorgar `BYPASSRLS` ni debilitar el aislamiento en mutaciones.

3. **Frontend Next.js 16 Unificado y Aislamiento Estricto por Rol:**
   - Unificar la sesión cliente en `butaca.session.v3` (una única sesión por navegador con auto-redirección tras login según rol: `USER` -> `/`, `ADMIN` -> `/admin`, `SUPER_ADMIN` -> `/platform`).
   - Transformar `/` en el catálogo marketplace unificado con tarjetas que exhiben el badge del organizador (`tenant.name`, color de marca) y filtro opcional por organización.
   - Promover las rutas de comprador y organizador al primer nivel (`/eventos/[id]`, `/reservas/[id]`, `/reservas/[id]/entradas`, `/mis-reservas`, `/ingresar`, `/registro`, `/admin/*`), manteniendo `/platform/*` para `SUPER_ADMIN`.
   - Eliminar el componente `TenantSwitcher` y cualquier enlace de tienda/compra en las shells `/admin/*` y `/platform/*`, aplicando guardas estrictas con redirección automática (`ADMIN` -> `/admin`, `SUPER_ADMIN` -> `/platform`) y redirecciones de compatibilidad desde las rutas heredadas `/t/[tenantSlug]/*`.

## 3. Alcance

### Dentro del alcance (In-Scope)
- Actualización normativa en `openspec/specs/tenant-isolation/spec.md` (`REQ-TNT-01`, `REQ-TNT-02`, `REQ-TNT-03`, `REQ-TNT-13`, `REQ-TNT-14`, `REQ-TNT-15` y nuevo `REQ-TNT-16`).
- Migraciones aditivas en `events_db` (`events-service`) y `bookings_db` (`bookings-service`) para crear las 5 funciones `SECURITY DEFINER` de solo lectura del marketplace (con soporte de fallback en pruebas unitarias SQLite).
- Nuevos controladores `InternalMarketplaceController` (en `events-service` y `bookings-service`) y `MarketplaceController` (en `api-gateway`).
- Refactorización de `AuthService`, `AuthController`, `ResolveTenantMiddleware`, `SimulatedBearerAuthMiddleware`, `ProxyController` y seeders/configuración en `api-gateway` (preservando UUIDs deterministas existentes).
- Refactorización de `frontend/` (`session.ts`, `api.ts`, `models.ts`, `intents.ts`, rutas raíz, `/ingresar`, `/admin/*`, `/platform/*`, guardas de rol y redirecciones `/t/[tenantSlug]/*`).
- Actualización de pruebas PHPUnit en los 5 servicios, Vitest y Playwright E2E, OpenAPI/Swagger (`ApiSpec.php`, `scripts/generate-api-contracts.mjs`) y documentación (`README.md`, `docs/arquitectura-y-contenedores.md`).

### Fuera del alcance (Out-of-Scope)
- Carrito multi-tenant en una sola transacción atómica (cada `POST /api/v1/bookings` sigue creando una reserva dentro de un único tenant/evento).
- Cambio de esquema en `availability_db` o `payments_db` (las reservas, bloqueos de asientos, pagos y entradas QR continúan aislados 100% por `tenant_id`).
- Eliminación de PostgreSQL RLS o unificación física de las 4 bases de datos de microservicios.
- Integración con pasarelas de pago reales, proveedores OAuth/OIDC externos o emisión de certificados TLS personalizados.

## 4. Criterios de Éxito

### Funcionales
- Un usuario visitante o `USER` accede directamente a `/` y visualiza eventos `PUBLISHED` de `luna-live` y `arena-pro` en un solo listado con badge de organizador y filtro por organización, excluyendo automáticamente eventos `DRAFT` y tenants `SUSPENDED`.
- Desde `/ingresar`, un único formulario autentica correctamente a `USER` (redirige a `/`), `ADMIN` (redirige a `/admin`) y `SUPER_ADMIN` (redirige a `/platform`), sin selector de organización.
- Un único `USER` autenticado puede comprar entradas en `luna-live` y en `arena-pro` dentro de la misma sesión sin volver a autenticarse y consultar ambas compras consolidadas en `/mis-reservas` (`GET /api/v1/users/{userId}/bookings`).
- Las rutas heredadas `/t/[tenantSlug]/*` redirigen limpiamente hacia las rutas canónicas sin errores 404.

### Aislamiento y Seguridad
- **0 fugas de RLS ni PII:** las funciones `SECURITY DEFINER` del marketplace son de solo lectura, tienen `SET search_path = public, pg_temp`, no exponen `contact_email` ni datos de otros compradores, y los roles `*_app` conservan `NOSUPERUSER NOBYPASSRLS`.
- **Bloqueo estricto de `ADMIN` y `SUPER_ADMIN`:** ninguno puede comprar, cancelar o pagar (`403 role-forbidden-purchase` en gateway y microservicios); en UI carecen de enlaces de compra y de `TenantSwitcher` y son redirigidos automáticamente a `/admin` o `/platform` al visitar rutas ajenas.
- **Integridad de tenant en `ADMIN`:** un `ADMIN` de `luna-live` recibe `403 tenant-mismatch` al enviar `X-Tenant-Slug: arena-pro`, y recibe `403 tenant-suspended` al intentar autenticarse si `luna-live` está suspendido.
- **Protección de rutas internas:** `/api/v1/internal/marketplace/*` rechaza con `403` cualquier solicitud externa o sin `X-Internal-Service-Token` válido.

### Concurrencia y Rendimiento
- Se mantienen al 100% las garantías de `concurrency-control` y `tenant-isolation` (`1` `201 Created`, `N-1` `409 Conflict`, `0` deadlocks, idempotencia particionada por `tenant_id`).
- La auto-resolución de `tenant_id` en el gateway añade como máximo 1 consulta interna ligera por ID indexado por PK, manteniendo el fan-out del catálogo acotado con paginación y caché Redis por tenant intacto.

### Observabilidad y Verificación
- Logs estructurados en gateway y microservicios siguen registrando `correlation_id`, `tenant_id` (cuando se resuelve) y `user_role`.
- 100% de las pruebas PHPUnit (5 servicios contra PostgreSQL real), Vitest (`npm run test`), `lint`/`typecheck`/`build` y Playwright E2E aprueban en el stack Docker.

## 5. Riesgos y Mitigaciones

| Riesgo | Impacto | Mitigación |
|---|---|---|
| Exposición de PII o evasión de RLS mediante las nuevas funciones `SECURITY DEFINER` del marketplace | Crítico | Limitar las 5 funciones a `LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp` de solo lectura; omitir columnas sensibles (`contact_email` del organizador); filtrar `marketplace_user_bookings` estrictamente por `p_user_id`; restringir `EXECUTE` al rol `*_app` y exponerlas solo tras `ValidateInternalServiceTokenMiddleware`. |
| Ruptura de compatibilidad con reservas y boletos sembrados en `bookings_db` y `payments_db` si cambian los UUID de usuarios | Alto | Preservar exactamente los UUID deterministas existentes en `services/api-gateway/config/gateway.php` (`10000000-...-0102`, `20000000-...-0202`, etc.) al migrar `AuthService` a claves `gateway:user:{email}`. |
| Filtración de eventos de un tenant recién suspendido en el catálogo o compra directa por URL `/eventos/{id}` | Alto | `MarketplaceController` obtiene primero los tenants `ACTIVE` desde `TenantRegistryService` para filtrar el catálogo, y `ResolveTenantMiddleware` valida `status === 'ACTIVE'` tras auto-resolver `tenant_id` desde `event_id` o `booking_id` (`403 tenant-suspended`). |
| Un `ADMIN` autenticado sin `X-Tenant-Slug` podría intentar operar recursos de otro tenant mediante `event_id` en URL | Crítico | En `SimulatedBearerAuthMiddleware`, cuando `role === 'ADMIN'`, se valida siempre `resolved_tenant_id === user.tenant_id` (y las rutas `/admin/*` resuelven el tenant desde el token del `ADMIN`, rechazando `403 tenant-mismatch` ante cualquier discrepancia con `X-Tenant-Slug` o recurso). |
| Degradación de disponibilidad si `events-service` o `bookings-service` fallan durante la auto-resolución en gateway | Medio | Aplicar timeouts acotados (`connectTimeout(2)`, `timeout(5)`) y traducir `ConnectionException` a `503 Service Unavailable` RFC 7807 con `Retry-After` sin exponer trazas internas. |
| Desincronización de sesiones previas (`butaca.session.v2.*`) en navegadores existentes | Bajo | Migrar a una nueva clave limpia `butaca.session.v3` en `frontend/src/lib/session.ts`, descartando automáticamente formatos heredados inválidos sin bloquear el renderizado inicial. |
