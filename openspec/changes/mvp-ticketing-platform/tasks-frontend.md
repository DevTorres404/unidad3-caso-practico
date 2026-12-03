# Plan de Tareas — Frontend (`mvp-ticketing-platform`)

Este documento detalla las tareas de la aplicación demostrativa en React / Next.js (`frontend/`), diseñada para interactuar exclusivamente a través del `api-gateway` (`http://localhost:8000/api/v1`) y demostrar de extremo a extremo los flujos implementados en el backend.

## Estado actual — 2026-12-03

Se eliminó la implementación anterior y se inicializó una aplicación nueva con React, Next.js App Router, TypeScript estricto, Tailwind CSS y ESLint. Incluye rutas base `/` y `/admin`, proxy al gateway y Dockerfile. Las funcionalidades de negocio y la adaptación visual de las plantillas están pendientes. Los resultados de pruebas de la implementación anterior no validan esta nueva base.

Las dos plantillas originales se conservan en `mouckup/`; sus fuentes y commits se documentan en `mouckup/README.md`.

## Fase 1: Inicialización, Arquitectura React / Next.js y Contenedorización
- [x] 1.1 Inicializar `frontend/` con React, Next.js App Router, TypeScript estricto, Tailwind CSS, ESLint y alias `@/*`; rutas base pública `/` y administrativa `/admin`.
- [x] 1.2 Crear `frontend/Dockerfile` multi-stage Node 24 con salida standalone de Next.js; integrar Compose en puerto 4200 y proxy `/api/v1/*` exclusivamente al gateway. Ejecución del contenedor pendiente de validar.
- [ ] 1.3 Definir los modelos/interfaces TypeScript alineados con los contratos de `openspec/specs/` (`Event`, `Section`, `Seat`, `Booking`, `PaymentTransaction`, `Ticket`, `ProblemDetails`).
- [ ] 1.4 Implementar cliente HTTP compartido en `src/lib/api/`:
  - Autenticación: adjunta el token Bearer en rutas protegidas y redirige al login ante `401 Unauthorized`.
  - Correlación: propaga/lee `X-Correlation-Id` para trazabilidad en depuración.
  - Errores: normaliza respuestas RFC 7807 (`application/problem+json`) en notificaciones claras para el usuario (especialmente `409 Conflict` por asiento ya reservado).

## Fase 2: Autenticación Simulada y Navegación Base
- [ ] 2.1 Implementar servicio de autenticación (`POST /api/v1/auth/login`, `GET /api/v1/auth/me`, manejo de sesión en memoria/`localStorage`) y protección de rutas mediante sesión.
- [ ] 2.2 Construir la vista de inicio de sesión simulado con selector rápido de usuarios de prueba (`user1@ticketing.test`..`user4@ticketing.test`, `admin@ticketing.test`) para agilizar demostraciones y pruebas multi-usuario.
- [ ] 2.3 Implementar layout principal (barra de navegación con usuario activo, enlaces a Catálogo de Eventos, Mis Reservas y cierre de sesión, más sistema global de alertas/toasts).

## Fase 3: Catálogo de Eventos y Disponibilidad de Asientos
- [ ] 3.1 Implementar cliente de eventos (`GET /api/v1/events`, `GET /api/v1/events/{eventId}`) y la vista de catálogo de eventos con filtros por categoría (`CONCERT`, `SPORTS`, `SHOW`), búsqueda textual (`q`) y paginación.
- [ ] 3.2 Implementar cliente de disponibilidad (`GET /api/v1/events/{eventId}/seats`, `GET /api/v1/events/{eventId}/availability/summary`).
- [ ] 3.3 Construir la vista de detalle de evento con selector de localidades (`VIP`, `GENERAL`, `TRIBUNA`), resumen de disponibilidad en tiempo real y mapa visual interactivo de asientos por fila y número (`row_label`, `seat_number`), diferenciando claramente los estados `AVAILABLE`, `RESERVED`, `SOLD` y `SELECTED`.
- [ ] 3.4 Implementar validación de selección en cliente (mínimo 1 asiento, máximo `MAX_SEATS_PER_BOOKING`, cálculo en vivo del monto total y botón de actualización manual de disponibilidad).

## Fase 4: Flujo de Reserva Temporal y Pago Simulado
- [ ] 4.1 Implementar cliente de reservas (`POST /api/v1/bookings`, `GET /api/v1/bookings/{bookingId}`, `POST /api/v1/bookings/{bookingId}/cancel`, `GET /api/v1/users/{userId}/bookings`) generando un UUID único en el encabezado `Idempotency-Key` por cada intención de reserva.
- [ ] 4.2 Construir la vista de checkout de reserva temporal mostrando los asientos bloqueados, el monto total, un temporizador visual en cuenta regresiva basado en `expires_at` y la acción de cancelación manual.
- [ ] 4.3 Implementar manejo de estado cuando el temporizador llega a `0` (notificación de reserva expirada y retorno automático al mapa de asientos).
- [ ] 4.4 Implementar cliente de pagos (`POST /api/v1/payments`, `GET /api/v1/payments/{paymentId}`) con generación estable de `Idempotency-Key` por intento de cobro (evitando dobles envíos por doble clic) y bloqueo de botón durante el procesamiento.
- [ ] 4.5 Construir el panel de pago simulado permitiendo elegir método (`SIMULATED_CARD`, `SIMULATED_WALLET`, `SIMULATED_TRANSFER`) y modo de simulación (`APPROVE`, `REJECT`, `AUTO`) para demostrar ambos flujos (confirmación y compensación/liberación).

## Fase 5: Entradas Digitales QR e Historial de Usuario
- [ ] 5.1 Implementar cliente de entradas (`GET /api/v1/bookings/{bookingId}/tickets`, `GET /api/v1/tickets/{ticketCode}`) con sondeo breve (polling acotado) tras `payment.approved` hasta que la reserva transicione a `CONFIRMED` y emita las entradas.
- [ ] 5.2 Construir la vista de confirmación y entradas digitales mostrando cada `Ticket` con `ticket_code`, localidad, fila, número de asiento, estado (`ISSUED` / `VOIDED`) y el código QR renderizado (`qr_svg_data_uri`).
- [ ] 5.3 Construir la vista `Mis Reservas` listando el historial del usuario con estado (`PENDING`, `CONFIRMED`, `CANCELLED`, `EXPIRED`), acceso directo a pagar reservas vigentes o visualizar entradas de reservas confirmadas.

## Fase 6: Verificación E2E de Interfaz y Demostración de Concurrencia
- [ ] 6.1 Escribir pruebas unitarias de componentes y cliente HTTP (cálculo de selección, manejo de errores RFC 7807, generación de `Idempotency-Key` y temporizador de expiración).
- [ ] 6.2 Ejecutar verificación manual y/o automatizada del flujo completo de 12 pasos contra el backend en Docker (camino feliz con `APPROVE`, rechazo con `REJECT` verificando liberación de asiento, y expiración por TTL).
- [ ] 6.3 Validar en dos sesiones de navegador simultáneas (dos usuarios de prueba distintos) el intento concurrente sobre el mismo asiento, comprobando que el segundo usuario recibe el mensaje claro de conflicto (`409`) y ve el mapa actualizado.

## Plantillas y administración
- [x] Descargar los dos repositorios completos en `mouckup/`, conservando sus licencias y commits de origen.
- [ ] Adaptar `react-ticketing-website-template` al sitio público y contratos OpenSpec.
- [ ] Adaptar el dashboard Next.js de `shadcn-dashboard-landing-template` a `/admin`.
- [ ] Implementar protección de administración por sesión y rol ADMIN, respaldada por autorización en el gateway.
- [ ] Implementar administración de eventos y localidades según los endpoints definidos, sin añadir funcionalidades comerciales fuera de alcance.

## Validación de la nueva base (2026-12-03)

ESLint y comprobación de tipos correctos; Docker Compose validado con docker compose config --quiet. npm reportó 0 vulnerabilidades al instalar la base. next build compila y verifica tipos, pero no completa la generación de páginas en este entorno Windows por EPERM al crear directorios en .next/server/app (también después de limpiar .next). La imagen Docker y el paquete standalone no se han ejecutado ni validado.
Verificación HTTP en desarrollo: / y /admin responden 200 con el contenido esperado.
