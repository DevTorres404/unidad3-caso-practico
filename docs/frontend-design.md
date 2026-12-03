# Butaca · Frontend React / Next.js

## Arquitectura y estado

El frontend se reinició con React, Next.js App Router y TypeScript estricto. Tailwind CSS y ESLint forman parte de la base. Hay dos áreas en una sola aplicación: sitio público en / y administración en /admin, cada una con su propia plantilla de referencia. Las pantallas iniciales solo indican el alcance pendiente; no muestran métricas, reservas ni ventas ficticias.

## Plantillas seleccionadas

| Área | Referencia local | Fuente |
| --- | --- | --- |
| Pública: catálogo, evento, asientos y compra | mouckup/react-ticketing-website-template/ | https://github.com/cenksari/react-ticketing-website-template |
| Administración: eventos y localidades | mouckup/shadcn-dashboard-landing-template/ | https://github.com/shadcnstore/shadcn-dashboard-landing-template |

La referencia administrativa fue seleccionada desde https://www.shadcn.io/awesome/item/shadcn-dashboard-landing-template. En el commit descargado, la edición Next.js está en la raíz del repositorio. Fuentes, commits y licencias: mouckup/README.md.

## Criterios para la adaptación

- Usar las plantillas elegidas como dirección visual de cada área; la adaptación de componentes está pendiente.
- Mantener textos en español, precios USD y horas de Ecuador (America/Guayaquil).
- Implementar componentes React, rutas App Router y cliente HTTP compartido; toda operación pasa por /api/v1 hacia el gateway.
- Proteger operaciones administrativas con sesión y rol ADMIN, con autorización real en backend. La ruta inicial /admin no ofrece operaciones.
- Mantener límites de 1 a 10 asientos, selección sin bloqueo hasta reservar, expiración basada en expires_at e idempotencia según OpenSpec.
- Distinguir carga, vacío, error, conflicto y confirmación; acompañar colores de asiento con etiquetas accesibles.
- No considerar vigentes los resultados de compilación o pruebas de la implementación eliminada. Validar nuevamente cada funcionalidad al implementarla.

## Pendiente

Adaptación visual de ambos mockups, autenticación, catálogo con API, disponibilidad, reservas, pagos simulados, QR, historial y administración de eventos/localidades. Plan en openspec/changes/mvp-ticketing-platform/tasks-frontend.md.
