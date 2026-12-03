# Butaca · Frontend

React 19, Next.js 16 App Router, TypeScript estricto, Tailwind CSS y ESLint. Node 24 y npm; versiones exactas en package-lock.json.

## Desarrollo

Desde frontend/: ejecutar npm ci y npm run dev. Abrir http://localhost:4200. Rutas iniciales: / (sitio público) y /admin (base administrativa). Son pantallas de inicio; las plantillas aún no se han integrado y no hay autenticación ni operaciones de negocio.

## API

El navegador utilizará /api/v1/* del mismo origen. Next.js lo reenvía únicamente al gateway. API_GATEWAY_URL usa http://localhost:8000 por defecto; ver .env.example. No usar los puertos de microservicios. El destino se fija durante next build: reconstruir si cambia en producción.

## Verificación y producción

npm run lint, npm run typecheck y npm run build. npm start sirve el build en el puerto 4200. Desde la raíz: docker compose up -d --build frontend. Docker ejecuta Next.js standalone en 3000, expuesto en 4200. La ejecución del contenedor requiere validación independiente.

## Plantillas

- Público: ../mouckup/react-ticketing-website-template/
- Administración: ../mouckup/shadcn-dashboard-landing-template/ (la edición Next.js actual vive en la raíz del repositorio).

Las fuentes originales, licencias y commits se conservan en mouckup/. La adaptación funcional y visual está pendiente en openspec/changes/mvp-ticketing-platform/tasks-frontend.md. /admin deberá protegerse con sesión y rol ADMIN antes de habilitar operaciones.

El build local usa la salida estándar de Next.js. Docker activa NEXT_STANDALONE=1 para generar el paquete standalone en Linux, evitando depender de permisos para enlaces simbólicos en Windows.

## Validación de la nueva base (2026-12-03)

ESLint y comprobación de tipos correctos; Docker Compose validado con docker compose config --quiet. npm reportó 0 vulnerabilidades al instalar la base. next build compila y verifica tipos, pero no completa la generación de páginas en este entorno Windows por EPERM al crear directorios en .next/server/app (también después de limpiar .next). La imagen Docker y el paquete standalone no se han ejecutado ni validado.
Verificación HTTP en desarrollo: / y /admin responden 200 con el contenido esperado.
