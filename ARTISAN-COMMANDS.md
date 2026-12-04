# Comandos Artisan — Migraciones, Seeders y Reinicio de Bases de Datos

> Ejecutar desde la raíz del proyecto (`unidad3-caso-practico/`) en PowerShell.

## 1. Migraciones

> **Nota sobre roles PostgreSQL y RLS:** en tiempo de ejecución, la conexión predeterminada `pgsql` utiliza los roles restringidos `*_app` (`NOSUPERUSER NOBYPASSRLS`) para hacer cumplir Row-Level Security. Todo comando DDL (`migrate`, `migrate:fresh`, `migrate:rollback`) debe ejecutarse explícitamente con `--database=pgsql_admin` (que usa los roles dueños `*_user`).

### Correr migraciones en todos los microservicios
```powershell
foreach ($svc in @('ticketing-events-service','ticketing-availability-service','ticketing-bookings-service','ticketing-payments-service')) {
    docker exec $svc php artisan migrate --database=pgsql_admin --force
}
```

### Correr migraciones por servicio
```powershell
docker exec ticketing-events-service php artisan migrate --database=pgsql_admin --force
docker exec ticketing-availability-service php artisan migrate --database=pgsql_admin --force
docker exec ticketing-bookings-service php artisan migrate --database=pgsql_admin --force
docker exec ticketing-payments-service php artisan migrate --database=pgsql_admin --force
```

### Ver estado de migraciones
```powershell
docker exec ticketing-events-service php artisan migrate:status --database=pgsql_admin
docker exec ticketing-availability-service php artisan migrate:status --database=pgsql_admin
docker exec ticketing-bookings-service php artisan migrate:status --database=pgsql_admin
docker exec ticketing-payments-service php artisan migrate:status --database=pgsql_admin
```

### Revertir el último lote (`rollback`)
```powershell
docker exec ticketing-events-service php artisan migrate:rollback --database=pgsql_admin --force
docker exec ticketing-availability-service php artisan migrate:rollback --database=pgsql_admin --force
docker exec ticketing-bookings-service php artisan migrate:rollback --database=pgsql_admin --force
docker exec ticketing-payments-service php artisan migrate:rollback --database=pgsql_admin --force
```

---

## 2. Seeders Multitenant y Credenciales Demo

El flujo recomendado para inicializar migraciones y datos demo de ambos inquilinos (`luna-live` y `arena-pro`) es:

```powershell
.\scripts\seed-demo.ps1
```

Credenciales sembradas (contraseña: `password`, acceso unificado en `/ingresar`):
- **Comprador global (`USER`):** `user1@luna-live.test`, `user2@luna-live.test`, `user1@arena-pro.test`, `user2@arena-pro.test` (`tenant_id = null`, compra en cualquier organización activa)
- **Organizador `luna-live` (`ADMIN`):** `admin@luna-live.test` (panel `/admin`, alcance exclusivo `luna-live`)
- **Organizador `arena-pro` (`ADMIN`):** `admin@arena-pro.test` (panel `/admin`, alcance exclusivo `arena-pro`)
- **Plataforma (`SUPER_ADMIN`):** `superadmin@platform.local` (consola `/platform`; `/platform/ingresar` redirige a `/ingresar`)

Ejecución manual paso a paso:
```powershell
foreach ($svc in @('ticketing-events-service','ticketing-availability-service','ticketing-bookings-service','ticketing-payments-service','ticketing-api-gateway')) {
    docker exec $svc php artisan db:seed --force
}
```

---

## 3. Eliminar y Reiniciar Bases de Datos

### Borrar todas las tablas, volver a migrar y resembrar (`migrate:fresh`)
```powershell
docker exec ticketing-events-service php artisan migrate:fresh --database=pgsql_admin --force
docker exec ticketing-availability-service php artisan migrate:fresh --database=pgsql_admin --force
docker exec ticketing-bookings-service php artisan migrate:fresh --database=pgsql_admin --force
docker exec ticketing-payments-service php artisan migrate:fresh --database=pgsql_admin --force

# Sembrar nuevamente datos demo multitenant (luna-live, arena-pro y plataforma)
.\scripts\seed-demo.ps1
```

### Vaciar solo reservas/pagos y liberar asientos (sin borrar eventos)
```powershell
docker exec ticketing-bookings-db psql -U bookings_user -d bookings_db -c "TRUNCATE TABLE tickets, booking_items, bookings, idempotency_records, outbox_messages, compensation_records, processed_messages CASCADE;"
docker exec ticketing-payments-db psql -U payments_user -d payments_db -c "TRUNCATE TABLE payment_transactions, payment_booking_locks, idempotency_records, outbox_messages;"
docker exec ticketing-availability-db psql -U availability_user -d availability_db -c "UPDATE seats SET status = 'AVAILABLE', current_booking_id = NULL, reserved_by_user_id = NULL, reserved_until = NULL, event_cancelled = FALSE;"
```

### Eliminar volúmenes de Docker por completo (reset total)
```powershell
# Si estás usando docker-compose.yml (stack único):
docker compose down -v
docker compose up -d

# Si estás usando los 4 stacks agrupados (docker/stacks/):
.\scripts\docker-stacks.ps1 down
docker compose down -v
.\scripts\docker-stacks.ps1 up
```

---

## 4. Stacks agrupados en Docker Desktop

Los comandos `docker exec ticketing-...` de las secciones anteriores funcionan igual tanto con `docker-compose.yml` como con los 4 stacks agrupados en `docker/stacks/` porque mantienen los mismos nombres de contenedor y volúmenes (`unidad3-caso-practico_*`).

```powershell
# Levantar los 4 grupos en orden (respetando healthchecks)
.\scripts\docker-stacks.ps1 up

# Ver estado de los 4 grupos y los 18 contenedores
.\scripts\docker-stacks.ps1 status

# Reiniciar todos los grupos
.\scripts\docker-stacks.ps1 restart

# Bajar los 4 grupos (sin borrar volúmenes)
.\scripts\docker-stacks.ps1 down
```

---

## 5. Qué hace cada contenedor (por grupo)

### `01-infra` — Infraestructura y Bases de Datos (6)
| Contenedor | Puerto local | Responsabilidad |
| --- | --- | --- |
| `ticketing-events-db` | `5432` | Base de datos PostgreSQL 16 exclusiva de `events-service`. |
| `ticketing-availability-db` | `5433` | Base de datos PostgreSQL 16 exclusiva de `availability-service`. |
| `ticketing-bookings-db` | `5434` | Base de datos PostgreSQL 16 exclusiva de `bookings-service`. |
| `ticketing-payments-db` | `5435` | Base de datos PostgreSQL 16 exclusiva de `payments-service`. |
| `ticketing-redis` | `6379` | Almacén de usuarios/tokens del gateway, caché del catálogo de eventos y locks distribuidos (asientos y pagos). |
| `ticketing-rabbitmq` | `5672` / `15672` | Message broker asíncrono (exchange `ticketing.events` + DLX `ticketing.dlx`) y panel de administración web en `:15672`. |

### `02-microservices` — APIs de negocio en Laravel (4)
| Contenedor | Puerto local | Responsabilidad |
| --- | --- | --- |
| `ticketing-events-service` | `8001` | CRUD de eventos, organizadores y secciones; publica `event.seats.initialized` y `event.cancelled`. |
| `ticketing-availability-service` | `8002` | Consulta de disponibilidad y operaciones internas atómicas (`reserve`, `confirm`, `release`) sin sobreventa. |
| `ticketing-bookings-service` | `8003` | Ciclo de vida de reservas (TTL, cancelación, confirmación) y emisión/entrega de entradas con código QR firmado. |
| `ticketing-payments-service` | `8004` | Validación interna de reservas y simulación de pagos; publica `payment.approved` o `payment.rejected`. |

### `03-workers-schedulers` — Procesos en segundo plano (6)
| Contenedor | Comando | Responsabilidad |
| --- | --- | --- |
| `ticketing-availability-worker` | `rabbitmq:consume-availability` | Consume eventos de catálogo y reservas para materializar asientos o actualizar su estado. |
| `ticketing-bookings-worker` | `rabbitmq:consume-bookings` | Consume resultados de pago y cancelaciones de eventos para confirmar/cancelar reservas y emitir tickets. |
| `ticketing-events-scheduler` | `schedule:work` | Despacha outbox de eventos (cada 5s) y marca eventos pasados como `COMPLETED` (cada minuto). |
| `ticketing-availability-scheduler` | `schedule:work` | Purga diariamente los registros antiguos de `processed_messages`. |
| `ticketing-bookings-scheduler` | `schedule:work` | Expira reservas vencidas (cada 30s), despacha outbox (cada 5s) y purga `processed_messages` (diario). |
| `ticketing-payments-scheduler` | `schedule:work` | Despacha outbox de pagos hacia RabbitMQ (cada 5s). |

### `04-entry-frontend` — Punto de entrada y Web (2)
| Contenedor | Puerto | Responsabilidad |
| --- | --- | --- |
| `ticketing-api-gateway` | `8000` | Único punto de entrada HTTP al backend: valida Bearer tokens en Redis, bloquea `/internal*`, inyecta `X-User-Id`/`X-User-Role` y enruta al microservicio correspondiente. |
| `ticketing-frontend` | `4200` | Aplicación web Next.js 16 / React 19 que consume el backend únicamente a través del `api-gateway`. |
