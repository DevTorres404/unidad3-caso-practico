# Datos de demostración

Los seeders están preparados para los cuatro servicios de negocio y el gateway.
No se ejecutan al copiar estos archivos, compilar el frontend ni validar su sintaxis.

El conjunto incluye 3 organizadores, 9 eventos (publicados, borrador, cancelado y
finalizado), 27 localidades, 960 asientos, 25 reservas con 50 detalles, 17 pagos,
18 entradas y 4 compensaciones. Hay reservas pendientes, confirmadas, canceladas,
vencidas y pagos rechazados. Las entradas contienen un QR firmado con la clave
configurada en bookings-service; las de eventos cancelados están anuladas.

El gateway conserva sus 5 cuentas de demostración: `admin@ticketing.test` y
`user1@ticketing.test` a `user4@ticketing.test`, contraseña `password`.
Cada usuario tiene reservas y pagos relacionados con su identificador real.

`ticketing-demo.json` y `DemoDataset.php` son las fuentes compartidas. Después de
editarlas, `node scripts/sync-demo-seed-data.mjs` copia únicamente los archivos
a los servicios: no carga Laravel ni accede a bases de datos.

Para una carga manual posterior, con contenedores y migraciones ya preparados,
el script `scripts/seed-demo.ps1` invoca los cinco seeders con la misma fecha UTC.
No inicia contenedores, no ejecuta migraciones y no borra datos. Sus UUID son
estables; una repetición conserva los registros existentes y su estado actual.
Las reservas pendientes duran 10 minutos desde la carga inicial. No se reinician
al repetir la carga.

Las tablas outbox y de mensajes procesados contienen ejemplos históricos. Los
outbox se guardan como publicados para evitar que los consumidores reproduzcan
la simulación. No se generan tokens de sesión, trabajos fallidos ni errores falsos.
