# Auditoría, Endurecimiento y Validación de Orquestación Segura con Docker Compose

Este documento consolida la auditoría técnica, las decisiones de endurecimiento aplicadas sobre la plataforma transaccional multitenant **Butaca** (microservicios Laravel 12, Queue Workers, PostgreSQL 16 con RLS, Redis 7, RabbitMQ 3.13 y Next.js standalone), la evidencia medida en despliegue limpio (**Fases 1 a 5**) y la plantilla estructurada para el **Informe Técnico PDF** exigido en la Guía de Trabajo Autónomo (Unidad 4).

---

## 1. Diagnóstico Inicial de Vulnerabilidades y Riesgos Mitigados (Fase 1.1)

Durante la revisión de configuraciones típicas de desarrollo y estados previos a la contenerización endurecida se identificaron seis vectores de riesgo que fueron eliminados por completo:

1. **Credenciales y secretos codificados como valores por defecto:** presencia de valores fallback (`${VAR:-secreto}`) para `APP_KEY`, contraseñas de PostgreSQL (`*_DB_PASSWORD`, `*_DB_APP_PASSWORD`), contraseña de Redis, credenciales de RabbitMQ, secretos de firma QR (`TICKET_SIGNING_SECRET`) y token interno (`INTERNAL_SERVICE_TOKEN`) en archivos de orquestación o scripts SQL (`init-rls-roles.sql`).
2. **Imágenes monolíticas pesadas con herramientas de compilación en runtime:** inclusión de compiladores (`gcc`, `g++`, `make`, `autoconf`), cabeceras de desarrollo (`postgresql-dev`, `libzip-dev`, `libpng-dev`, `linux-headers`) y binario `composer` dentro del contenedor de ejecución, incrementando el tamaño a **1.34 GB** y ampliando la superficie de ataque ante ejecución remota.
3. **Permisos excesivos en el sistema de archivos o ejecución privilegiada:** ejecución de procesos PHP/Nginx/Workers como `root` o cesión completa de propiedad (`--chown`) sobre todo `/var/www/html` (`app/`, `config/`, `routes/`, `vendor/`), permitiendo que una vulnerabilidad de escritura modifique código ejecutable en caliente.
4. **Exposición innecesaria de motores de datos al host:** publicación de puertos `5432` (PostgreSQL), `6379` (Redis), `5672`/`15672` (RabbitMQ) o puertos individuales de microservicios hacia la interfaz de red del anfitrión (`0.0.0.0`), exponiendo motores internos fuera de la frontera del API Gateway.
5. **Uso de bind mounts de código fuente y topología de red plana:** montaje directo del árbol del proyecto desde el host (acoplando permisos/latencia y rompiendo la inmutabilidad del artefacto) y comunicación en una única red compartida sin aislamiento entre capa pública (*edge*), lógica interna (*backend*) y persistencia (*data*).
6. **Condiciones de carrera al arranque y ausencia de recuperación verificada:** inicio simultáneo de servicios Laravel y Queue Workers antes de que PostgreSQL, Redis y RabbitMQ aceptaran conexiones autenticadas, o falta de proceso `init` (`PID 1`) para cosechar procesos huérfanos y permitir reinicio limpio ante fallos abruptos.

---

## 2. Tabla Comparativa de Endurecimiento: Antes vs. Después (Fases 1 a 4)

| Dimensión / Criterio | Antes (Configuración Base / Desarrollo) | Después (Arquitectura Endurecida en Producción) | Impacto Verificado |
| --- | --- | --- | --- |
| **Tamaño de imagen PHP/Laravel** | `1.33 GB – 1.34 GB` (etapa única / builder con `$PHPIZE_DEPS`, `gcc`, `-dev` y `composer`) | **`296 MB – 297 MB`** (`docker/php/Dockerfile` multi-stage de 3 etapas sobre `php:8.3-fpm-alpine`) | **Reducción del 77.9 %** (`>1.04 GB` menos por imagen y cero compiladores en runtime). |
| **Contexto de build (`.dockerignore`)** | Contexto sin filtrar (riesgo de filtrar `.git`, `.env`, `docs`, `tests` o cachés locales) | `.dockerignore` estricto que excluye `.git`, `.env*` (excepto `.env.example`), `vendor`, `node_modules`, `docs`, `openspec` y logs | Contexto transferido al demonio Docker de solo `~640–953 KB` por servicio. |
| **Usuario de ejecución (Fase 2.2)** | `root` (`UID 0`) o usuario genérico con propiedad sobre todo el código | Usuario y grupo del sistema dedicados **`appuser:appgroup` (`UID 10001` / `GID 10001`)** en API, microservicios, workers y schedulers; `node` (`UID 1000`) en frontend; `no-new-privileges:true` | Aislamiento total sin privilegios de superusuario en los 18 contenedores. |
| **Permisos de sistema de archivos** | `--chown` recursivo sobre todo `/var/www/html` (código y `vendor/` modificables) | Código fuente (`/var/www/html`, `app/`, `vendor/`) propiedad de `root:root` en solo lectura (`a+rX,go-w`); escritura restringida exclusivamente a `storage/` y `bootstrap/cache/` (`ug+rwX,o-rwx`) | `touch /var/www/html/app/hack.php` y `vendor/hack.php` rechazados con `Permission denied`. |
| **Gestión de secretos (`env_file`)** | Valores por defecto codificados en `compose.yaml`, `definitions.json` y `init-rls-roles.sql` | Bloque `env_file` explícito (`path: .env`, `required: true`), validación `${VAR:?}` sin secretos fallback, `\getenv` en PostgreSQL, generación dinámica de hash SHA-256 en `docker/rabbitmq/entrypoint.sh` y `.env.example` documentado sin secretos reales | `docker compose config` aborta de forma segura si falta `.env` o cualquier credencial requerida. |
| **Segmentación de redes (Fase 1.4)** | Red única por defecto sin separación de capas | 3 redes `bridge` aisladas: `edge-net` (entrada HTTP), `backend-net` (`internal: true`) y `data-net` (`internal: true`) | Motores de datos y microservicios internos sin salida directa ni exposición externa; resolución privada por DNS. |
| **Cierre de puertos (Fase 3)** | `ports:` abiertos en `5432`, `6379`, `5672`/`15672` y microservicios (`8001–8004`) | Cero `ports:` en los 4 PostgreSQL, Redis, RabbitMQ y microservicios internos (solo `expose:`); únicamente `api-gateway` (`:8000`) y `frontend` (`:4200`) publican al host | `localhost:6379` y puertos `5432` del proyecto cerrados desde el host; comunicación interna 100 % operativa. |
| **Persistencia de datos (Fase 1.4)** | Contenedores efímeros o bind mounts locales | 6 volúmenes nombrados gestionados por Docker (`events_db_data`, `availability_db_data`, `bookings_db_data`, `payments_db_data`, `redis_data` con AOF `--appendonly yes`, `rabbitmq_data`) | Supervivencia verificada de Tenants, Reservas, Pagos, Boletos QR y tokens Bearer tras `docker compose down` y `up -d`. |
| **Healthchecks y orden de arranque (Fase 4)** | Sin sondas o `depends_on` simple por inicio de contenedor | `healthcheck` activo en los 18 servicios (`pg_isready -U ... -d ...`, `redis-cli ping` autenticado, `rabbitmq-diagnostics ping`, `GET /api/health`, `pgrep`) + `depends_on` con `condition: service_healthy` | Arranque determinista sin errores de conexión prematura; migraciones y seeders idempotentes antes de `healthy`. |
| **Resiliencia ante caídas (Fase 4.3)** | Sin política uniforme o `PID 1` sin gestor `init` | `init: true` (`/sbin/docker-init`) + `restart: unless-stopped` en los 18 servicios | Recuperación automática verificada (`RestartCount=1` → estado `healthy`) tras muerte abrupta `SIGKILL` del worker. |

---

## 3. Evidencia Medida en Validación de Despliegue Limpio (Fases 1 a 5)

Las siguientes mediciones y salidas fueron obtenidas ejecutando una validación integral de extremo a extremo sobre una copia limpia del repositorio (sin `.git`, sin `.env` previo, sin `vendor/` ni `node_modules/` locales), creando `.env` desde `.env.example` y levantando la arquitectura completa con `docker compose up -d --build`.

### 3.1 Bloqueo preventivo sin `.env` (Fase 1.3 — Cero secretos fallback)

Al ejecutar `docker compose config` antes de copiar `.env.example` a `.env`, la orquestación rechaza el arranque exigiendo explícitamente las variables de entorno:

```text
error while interpolating services.api-gateway.environment.APP_KEY: required variable APP_KEY is missing a value: Set APP_KEY in .env (copy .env.example to .env)
error while interpolating services.api-gateway.environment.INTERNAL_SERVICE_TOKEN: required variable INTERNAL_SERVICE_TOKEN is missing a value: Set INTERNAL_SERVICE_TOKEN in .env (copy .env.example to .env)
error while interpolating services.api-gateway.environment.REDIS_PASSWORD: required variable REDIS_PASSWORD is missing a value: Set REDIS_PASSWORD in .env (copy .env.example to .env)
Exit code: 1
```

### 3.2 Reducción medida de tamaño de imágenes Multi-Stage (Fase 2.1 y 2.3)

```text
REPOSITORY:TAG                                            SIZE
ticketing-php:local (imagen previa sin multi-stage)       1.33GB
ticketing-builder-measure:temp (etapa builder/vendor)     1.34GB
ticketing-api-gateway:local (runtime final endurecido)    296MB
ticketing-events-service:local (runtime final)            296MB
ticketing-availability-service:local (runtime final)      296MB
ticketing-payments-service:local (runtime final)          296MB
ticketing-bookings-service:local (runtime final)          297MB
ticketing-frontend:local (Next.js standalone non-root)    310MB
```

### 3.3 Verificación Non-Root (`UID/GID 10001`) y permisos mínimos de escritura (Fase 2.2 y 2.3)

```text
[api-gateway]     whoami=appuser | id=uid=10001(appuser) gid=10001(appgroup) groups=10001(appgroup)
[events-service]  whoami=appuser | id=uid=10001(appuser) gid=10001(appgroup) groups=10001(appgroup)
[bookings-worker] whoami=appuser | id=uid=10001(appuser) gid=10001(appgroup) groups=10001(appgroup)
[frontend]        whoami=node    | id=uid=1000(node) gid=1000(node) groups=1000(node)

drwxr-sr-x    1 root     root          4096 /var/www/html
drwxr-xr-x   14 root     root          4096 /var/www/html/app
drwxr-xr-x    1 root     root          4096 /var/www/html/vendor
drwxrwx---    1 appuser  appgroup      4096 /var/www/html/bootstrap/cache
drwxrwx---    1 appuser  appgroup      4096 /var/www/html/storage

Write test /var/www/html/hack.php              (exit=1): touch: /var/www/html/hack.php: Permission denied
Write test /var/www/html/app/hack.php          (exit=1): touch: /var/www/html/app/hack.php: Permission denied
Write test /var/www/html/vendor/hack.php       (exit=1): touch: /var/www/html/vendor/hack.php: Permission denied
Write test /var/www/html/storage/logs/health.tmp (exit=0): STORAGE_WRITE_OK
```

Verificación adicional del rol PostgreSQL de aplicación inicializado mediante `\getenv` (`init-rls-roles.sql`):

```text
    rolname    | rolsuper | rolcreaterole | rolcreatedb | rolbypassrls
---------------+----------+---------------+-------------+--------------
 bookings_user | t        | t             | t           | t
 bookings_app  | f        | f             | f           | f
```

### 3.4 Estado `healthy` de los 18 contenedores, cierre de puertos `5432`/`6379` y consumo (`stats`) (Fases 3, 4 y 5.2)

- **18/18 contenedores en estado `healthy`** tras `docker compose up -d --build`.
- **Únicos contenedores con mapeo `ports:` al host:** `api-gateway` (`8000/tcp`) y `frontend` (`3000/tcp` → `:4200`).
- **Verificación de cierre de puertos de datos:**
  - `docker compose port events-db 5432` → sin mapeo al host (`0`).
  - `docker compose port redis 6379` → sin mapeo al host (`0`).
  - Sondeo TCP desde el host a `127.0.0.1:6379` → `TcpTestSucceeded = False` (conexión rechazada).
- **Queue Workers activos en logs:**
  ```text
  bookings-worker-1      | Listening on RabbitMQ queue: bookings.payments.q
  bookings-worker-1      | Listening on RabbitMQ queue: bookings.events.q
  availability-worker-1  | Listening on RabbitMQ queue: availability.events.q
  availability-worker-1  | Listening on RabbitMQ queue: availability.bookings.q
  ```
- **Consumo medido en reposo operativo (`docker compose stats --no-stream`):**
  - Servicios web Laravel (`api-gateway`, `events`, `availability`, `bookings`, `payments`): `~84.2 – 85.9 MiB` RAM cada uno (`CPU 0.01% – 0.02%`).
  - Queue Workers (`bookings-worker`, `availability-worker`): `~29.2 – 30.0 MiB` RAM (`CPU 0.00%`).
  - Schedulers (`4x *-scheduler`): `~29.2 – 58.3 MiB` RAM.
  - PostgreSQL 16 (`4x *-db`): `~36.1 – 60.9 MiB` RAM.
  - Redis 7 AOF: `~7.7 MiB` RAM.
  - RabbitMQ 3.13: `~171.8 MiB` RAM.
  - Frontend Next.js standalone: `~67.6 MiB` RAM.

### 3.5 Prueba de caída abrupta y recuperación automática (Fase 4.3)

Simulación de fallo abrupto (`SIGKILL` al proceso consumidor PHP bajo `/sbin/docker-init`):

```text
Before crash: Status=running Health=healthy RestartCount=0
Command:      docker compose exec -T bookings-worker sh -c "pkill -9 -f 'artisan rabbitmq:consume'"
After crash:  Status=running Health=healthy RestartCount=1
```

### 3.6 Prueba Funcional End-to-End y Persistencia tras Destrucción de Contenedores (Fase 5.3)

1. **Autenticación (`POST /api/v1/auth/login`):** usuario `user1@luna-live.test` (`role=USER`), emisión de token Bearer en Redis AOF.
2. **Consulta multitenant (`X-Tenant-Slug: luna-live`):** selección del evento `Festival Noche Indie & Rock Latino` (`28beee62-3d9d-56c2-9e24-72ac97ef005a`) y asiento libre `A-1` (`c313c74f-4fc7-527a-91e5-17d7c3ae5455`).
3. **Creación de reserva (`POST /api/v1/bookings` con `Idempotency-Key`):** reserva `7dbb0b71-886d-40eb-96bc-cf2090b13a03` creada en estado `PENDING` por `8500` centavos (`85.00 USD`) con bloqueo atómico en `availability-service`.
4. **Procesamiento de pago y confirmación por Queue Worker (`POST /api/v1/payments`):** pago `01a28450-7f0d-752b-b6bf-87936d7fd361` en estado `APPROVED` → publicación de evento `payment.approved` en RabbitMQ → consumo asíncrono por `bookings-worker` → transición de reserva a **`CONFIRMED`** (`2026-12-17T14:03:17+00:00`) y emisión del boleto digital **`TKT-2026-TFBXYHJP`** con payload QR firmado con HMAC-SHA256 de **6 segmentos** vinculados al `tenant_id`.
5. **Destrucción y recreación completa (`docker compose down` seguido de `docker compose up -d --wait`):**
   ```text
   BEFORE DOWN/UP -> Booking 7dbb0b71-886d-40eb-96bc-cf2090b13a03 status=CONFIRMED confirmed_at=2026-12-17T14:03:17+00:00 | Ticket code=TKT-2026-TFBXYHJP qr_segments=6
   AFTER DOWN/UP  -> Booking 7dbb0b71-886d-40eb-96bc-cf2090b13a03 status=CONFIRMED confirmed_at=2026-12-17T14:03:17+00:00 | Ticket code=TKT-2026-TFBXYHJP qr_segments=6
   ```
   Tanto el token Bearer en `redis_data` como los registros multitenant de eventos, asientos vendidos, pagos, reservas y boletos QR en `*_db_data` sobrevivieron íntegramente a la eliminación y recreación de los 18 contenedores.

---

## 4. Guía y Plantilla Lista para el Informe Técnico PDF (Sección 4.2 — Máximo 10 Páginas)

Para elaborar el entregable **Informe Técnico en formato PDF (máx. 10 páginas)** alineado al 100 % con los 5 criterios de la rúbrica (10 puntos), utilizar la siguiente estructura obligatoria:

> [!IMPORTANT]
> **Regla obligatoria de Revisión Cruzada Asimétrica (Fase 5 de la Guía):**
> El **Revisor** (quien despliega este proyecto en su máquina) y el **Estudiante verificado** (a quien el autor le audita y despliega su proyecto) **NO pueden ser la misma persona**. Están prohibidos los intercambios recíprocos en pareja (`A ↔ B`); debe cumplirse una cadena asimétrica de al menos tres estudiantes (ejemplo: `A → B → C → A`). Omitir cualquiera de los nombres o repetir la misma persona invalida el Criterio 5 de la rúbrica.

### 4.1 Portada y Ficha de Verificación Cruzada (Página 1 — Obligatoria)

| Campo Obligatorio | Datos a Completar |
| --- | --- |
| **Institución / Facultad / Carrera** | Universidad Estatal Península de Santa Elena (UPSE) – FACSISTEL – Ingeniería en Software (Séptimo Semestre) |
| **Asignatura / Unidad** | Framework Programación Web – Unidad 4: Contenerización de aplicaciones web y estandarización de entornos aislados (Docker) |
| **Proyecto** | Endurecimiento y Orquestación Segura de Backend Transaccional Multitenant en Laravel y PostgreSQL (*Butaca*) |
| **Autor del proyecto** | `[Nombre completo del estudiante autor]` |
| **Revisor (quien desplegó mi proyecto en máquina ajena)** | `[Nombre completo del compañero A — distinto al estudiante verificado]` |
| **Estudiante verificado (a quien le realicé la verificación)** | `[Nombre completo del compañero B — obligatoriamente distinto al revisor]` |
| **Repositorio Git y Commit evaluado** | `https://github.com/DevTorres404/unidad3-caso-practico` (`[hash corto del commit]`) |

### 4.2 Sección A – Auditoría y Endurecimiento Propio (Páginas 2 a 5)

Incluir en esta sección:
- [ ] Resumen ejecutivo de vulnerabilidades iniciales detectadas y Tabla Comparativa **Antes vs. Después** (Sección 2 de este documento), destacando la reducción medida de imagen de **`1.34 GB` a `296 MB` (-77.9 %)**.
- [ ] Diagrama de arquitectura de redes (`edge-net`, `backend-net`, `data-net`), puertos (`:8000` y `:4200` únicos expuestos), usuarios (`appuser` UID `10001`, `node` UID `1000`) y volúmenes nombrados (disponible en `README.md`).
- [ ] Captura legible de consola con verificación `non-root` (`whoami` e `id` en `api-gateway` y `bookings-worker`) y rechazo de escritura `Permission denied` sobre `/var/www/html/app`.
- [ ] Captura legible demostrando que `localhost:5432` y `localhost:6379` están cerrados en el host (`docker compose port` + `nc -zv` / `Test-NetConnection`), mientras la API responde en `:8000/api/health`.
- [ ] Capturas legibles de `docker compose ps` (18 servicios `healthy`), `docker compose stats --no-stream` y prueba de caída abrupta (`pkill -9 -f 'artisan rabbitmq:consume'`) mostrando `RestartCount=1` y recuperación automática a `healthy`.

### 4.3 Sección B – Evidencia de Despliegue Propio en Máquina Ajena (Páginas 6 a 8)

Solicitar al **Revisor** capturas tomadas en su equipo (donde sea visible su **nombre de usuario / hostname distinto** en el prompt de terminal):
- [ ] Clonación limpia (`git clone`), creación de `.env` desde `.env.example` y ejecución de `docker compose up -d --build`.
- [ ] Salida completa de `docker compose ps` (todos los servicios en `healthy` y sin puertos `5432`/`6379` publicados), `docker compose logs --tail=30 bookings-worker availability-worker` y `docker compose stats --no-stream`.
- [ ] Ejecución exitosa del flujo E2E en su máquina (login Bearer + contexto Tenant `luna-live` → `POST /api/v1/bookings` → `POST /api/v1/payments` → confirmación asíncrona `CONFIRMED` con boleto QR en `bookings-worker` → persistencia verificada tras `docker compose down` y `docker compose up -d`).

### 4.4 Sección C – Plantilla de Acta de Verificación Realizada a un Compañero (Páginas 9 a 10)

Completar esta tabla al auditar el repositorio del **Estudiante verificado** en máquina limpia, acompañada de las capturas de consola respectivas:

| # | Criterio Verificado (Fases 1 a 5) | Cumple (Sí / No) | Evidencia / Observación Técnica Registrada |
| --- | --- | --- | --- |
| **1** | **Repositorio y gestión de secretos (Fase 1):** incluye `.env.example` documentado, inyecta variables con `env_file` y no expone `.env` ni credenciales reales en Git. | `[Sí / No]` | `[Ej. Verificado git status/compose.yaml; levanta copiando .env.example a .env sin secretos codificados]` |
| **2** | **Persistencia y red privada (Fase 1.4):** define red `bridge` personalizada, elimina bind mounts de código en perfil endurecido y declara volúmenes nombrados para PostgreSQL y Redis. | `[Sí / No]` | `[Ej. Volúmenes verificados con docker volume ls; sin bind mounts de código fuente]` |
| **3** | **Multi-stage build y `.dockerignore` (Fase 2.1):** `Dockerfile` separado en etapas builder (`composer --no-dev`) y runtime liviano con `.dockerignore` completo. | `[Sí / No]` | `[Ej. Imagen final de ___ MB sin composer ni paquetes -dev]` |
| **4** | **Ejecución sin `root` y permisos mínimos (Fase 2.2–2.3):** `whoami`/`id` confirman usuario no privilegiado tanto en API como en Queue Worker; escritura limitada a `storage/` y `bootstrap/cache/`. | `[Sí / No]` | `[Ej. UID ___ en API y Worker; escritura en app/ bloqueada]` |
| **5** | **Cierre de puertos `5432` y `6379` (Fase 3):** PostgreSQL y Redis carecen de `ports:` al host (usan solo `expose:` / red interna); conexión a `localhost:5432` y `localhost:6379` rechazada desde el host. | `[Sí / No]` | `[Ej. nc/Test-NetConnection rechaza 5432 y 6379; API conecta por DNS interno]` |
| **6** | **Healthchecks, `service_healthy` y auto-reinicio (Fase 4):** sondas activas en BD (`pg_isready`), Redis (`redis-cli ping`) y API; `depends_on` con `condition: service_healthy`; `restart` recupera contenedor ante caída simulada. | `[Sí / No]` | `[Ej. Todos en estado healthy; RestartCount incrementa y recupera servicio]` |
| **7** | **Despliegue limpio y flujo E2E con persistencia (Fase 5):** levanta con un solo `docker compose up -d --build`, procesa creación/transición autenticada con Tenant + Job en cola y conserva datos tras `down` y `up -d`. | `[Sí / No]` | `[Ej. Registro ID ___ creado, procesado por Worker y consultado intacto tras down/up]` |

**Dictamen final del verificador:** `[Aprobado sin observaciones / Aprobado con observaciones menores / Requiere correcciones]`  
**Fecha y firma/identificación del verificador:** `[Fecha — Nombre completo del autor como verificador]`
