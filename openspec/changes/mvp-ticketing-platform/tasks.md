# Plan de Tareas — Índice General (`mvp-ticketing-platform`)

Las especificaciones en `openspec/specs/` son la línea base que este cambio implementa; la carpeta del cambio no necesita duplicar deltas de especificación.

El plan de implementación se divide en dos documentos independientes para facilitar el desarrollo paralelo y la trazabilidad por capa:

1. **Backend e Infraestructura:** [tasks-backend.md](./tasks-backend.md)
   - Fase 1: Repositorio e Infraestructura Docker
   - Fase 1B: Middleware transversal
   - Fase 2: Microservicio de Eventos (`events-service`)
   - Fase 3: Microservicio de Disponibilidad (`availability-service`) y Concurrencia
   - Fase 4: Microservicio de Reservas (`bookings-service`) y Expiración TTL
   - Fase 5: Microservicio de Pagos (`payments-service`) e Idempotencia
   - Fase 6: Emisión de Entradas Digitales y Mensajería Asíncrona
   - Fase 7: API Gateway y Documentación Swagger/OpenAPI
   - Fase 8: Pruebas Funcionales, de Concurrencia (PHPUnit) y Documentación

2. **Frontend (React / Next.js):** [tasks-frontend.md](./tasks-frontend.md)
   - Fase 1: Inicialización, Arquitectura React / Next.js y Contenedorización
   - Fase 2: Autenticación Simulada y Navegación Base
   - Fase 3: Catálogo de Eventos y Disponibilidad de Asientos
   - Fase 4: Flujo de Reserva Temporal y Pago Simulado
   - Fase 5: Entradas Digitales QR e Historial de Usuario
   - Fase 6: Verificación E2E de Interfaz y Demostración de Concurrencia

## Dependencia de Integración
- El desarrollo de las Fases 1–3 de Frontend puede avanzar en paralelo una vez definidos los contratos de `openspec/specs/`.
- La integración E2E de Frontend (Fase 6) depende de tener levantado el `api-gateway` y los 4 microservicios del Backend (Fases 1–7 de `tasks-backend.md`).

## Trazabilidad por fase

| Fase | Documento | Especificaciones principales | REQ principales |
|---|---|---|---|
| Backend 1 | `tasks-backend.md` | `service-communication` | REQ-COM-01, REQ-COM-07 |
| Backend 1B | `tasks-backend.md` | `service-communication` | REQ-COM-04, REQ-COM-05, REQ-COM-06, REQ-COM-08, REQ-COM-09, REQ-COM-10 |
| Backend 2 | `tasks-backend.md` | `event-management`, `service-communication` | REQ-EVT-01 a REQ-EVT-09, REQ-COM-09 |
| Backend 3 | `tasks-backend.md` | `seat-availability`, `concurrency-control` | REQ-AVL-01 a REQ-AVL-09, REQ-CON-01, REQ-CON-02, REQ-CON-06 |
| Backend 4 | `tasks-backend.md` | `booking-management`, `concurrency-control` | REQ-BKG-01 a REQ-BKG-13, REQ-CON-04, REQ-CON-05 |
| Backend 5 | `tasks-backend.md` | `payment-processing`, `service-communication` | REQ-PAY-01 a REQ-PAY-08, REQ-COM-09 |
| Backend 6 | `tasks-backend.md` | `ticket-generation`, `booking-management` | REQ-TKT-01 a REQ-TKT-06, REQ-BKG-06, REQ-BKG-11, REQ-BKG-12 |
| Backend 7 | `tasks-backend.md` | `service-communication` | REQ-COM-01, REQ-COM-02, REQ-COM-08, REQ-COM-10 |
| Backend 8 | `tasks-backend.md` | Todas las anteriores | REQ-COM-01 a REQ-COM-10 y REQ-CON-01 a REQ-CON-07 |
| Frontend 1 | `tasks-frontend.md` | `service-communication` | REQ-COM-01, REQ-COM-02, REQ-COM-08 |
| Frontend 2 | `tasks-frontend.md` | `service-communication` | REQ-COM-02 |
| Frontend 3 | `tasks-frontend.md` | `event-management`, `seat-availability` | REQ-EVT-02, REQ-EVT-03, REQ-AVL-02 |
| Frontend 4 | `tasks-frontend.md` | `booking-management`, `payment-processing` | REQ-BKG-01, REQ-BKG-02, REQ-BKG-09, REQ-PAY-01, REQ-PAY-02, REQ-PAY-03 |
| Frontend 5 | `tasks-frontend.md` | `ticket-generation`, `booking-management` | REQ-TKT-01, REQ-TKT-02, REQ-TKT-03, REQ-TKT-05, REQ-BKG-09 |
| Frontend 6 | `tasks-frontend.md` | Todas las anteriores | Flujo E2E y requisitos de concurrencia e idempotencia |
