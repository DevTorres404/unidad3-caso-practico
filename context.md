# Contexto del Proyecto: Sistema de Venta y Reserva de Entradas

## 1. Información general

**Nombre del proyecto:** Sistema de Venta y Reserva de Entradas para Eventos.

**Tipo de sistema:** Plataforma web de gestión, reserva y venta de entradas.

**Arquitectura:** Microservicios.

**Backend:** Laravel.

**Frontend:** React + Next.js + TypeScript (sitio público y administración).

**Base de datos:** PostgreSQL.

**Infraestructura:** Docker.

**Especificación y planificación:** OpenSpec.

## 2. Descripción del proyecto

El proyecto consiste en desarrollar una plataforma web que permita administrar eventos, gestionar localidades y facilitar la reserva y compra de entradas de manera virtual.

Los usuarios podrán consultar los eventos disponibles, visualizar las localidades, seleccionar asientos, realizar reservas temporales y confirmar sus compras mediante un sistema de pagos simulado.

El sistema estará desarrollado bajo una arquitectura de microservicios, donde cada servicio tendrá responsabilidades específicas y podrá operar de manera independiente.

Se utilizarán datos simulados para representar eventos, usuarios, localidades, asientos y transacciones, sin necesidad de integrar plataformas comerciales externas.

## 3. Objetivo general

Desarrollar un sistema backend basado en una arquitectura de microservicios utilizando Laravel, que permita gestionar eventos, controlar la disponibilidad de asientos, procesar reservas y simular pagos, garantizando la integridad de las operaciones ante solicitudes concurrentes.

## 4. Objetivos específicos

- Implementar microservicios independientes para la gestión de eventos, disponibilidad, reservas y pagos.
- Diseñar mecanismos de comunicación entre servicios mediante API REST y mensajería asíncrona.
- Implementar un sistema de reservas temporales que permita controlar la disponibilidad de los asientos.
- Desarrollar un módulo de pagos simulados para confirmar o rechazar transacciones.
- Implementar mecanismos de concurrencia que eviten la duplicación de reservas y ventas.
- Evaluar el rendimiento y la latencia del sistema mediante pruebas de carga.

## 5. Arquitectura del sistema

El sistema estará compuesto por cuatro microservicios principales y un API Gateway.

### 5.1. Microservicio de eventos

Responsable de administrar la información de los eventos y sus localidades.

Funciones:
- Registrar eventos.
- Actualizar y eliminar eventos.
- Consultar eventos disponibles.
- Administrar localidades y categorías.
- Definir la distribución y capacidad de los asientos.

### 5.2. Microservicio de disponibilidad

Responsable de controlar el estado de los asientos asociados a cada evento.

Funciones:
- Consultar asientos disponibles.
- Consultar asientos reservados.
- Consultar asientos vendidos.
- Actualizar el estado de los asientos.
- Evitar que un mismo asiento sea asignado a diferentes usuarios.

### 5.3. Microservicio de reservas

Responsable de administrar las solicitudes de reserva de entradas.

Funciones:
- Crear reservas temporales.
- Asociar usuarios con asientos.
- Controlar el vencimiento de las reservas.
- Confirmar reservas después de un pago aprobado.
- Cancelar reservas.
- Liberar asientos cuando una reserva expire.

### 5.4. Microservicio de pagos

Responsable de simular el procesamiento de las transacciones económicas.

Funciones:
- Recibir solicitudes de pago.
- Simular pagos aprobados o rechazados.
- Registrar las transacciones.
- Notificar el resultado del pago.
- Evitar el procesamiento duplicado de una misma operación.

### 5.5. API Gateway

Será el punto de entrada para las solicitudes del frontend.

Funciones:
- Enrutar solicitudes hacia los microservicios.
- Centralizar determinados aspectos de autenticación.
- Gestionar las respuestas de los servicios.
- Facilitar la comunicación entre el frontend y el backend.

## 6. Flujo principal de negocio

El proceso de compra seguirá esta secuencia:

1. El usuario ingresa a la plataforma.
2. Consulta los eventos disponibles.
3. Selecciona un evento.
4. Consulta la disponibilidad de localidades y asientos.
5. Selecciona uno o varios asientos.
6. Solicita una reserva temporal.
7. El sistema verifica la disponibilidad y bloquea los asientos durante un periodo determinado.
8. El usuario realiza el pago simulado.
9. El microservicio de pagos procesa la transacción.
10. Si el pago es aprobado, se confirma la reserva.
11. El sistema registra la venta y emite las entradas digitales.
12. Si el pago es rechazado o la reserva expira, los asientos vuelven a estar disponibles.

## 7. Problema técnico principal: concurrencia

Uno de los principales desafíos será garantizar que un asiento no pueda ser reservado o vendido simultáneamente por diferentes usuarios.

Por ejemplo, cuando varios usuarios intentan reservar el mismo asiento durante un evento de alta demanda, el sistema debe garantizar que únicamente una solicitud consiga adquirirlo.

Para solucionar este problema se contemplan los siguientes mecanismos:

- Transacciones de base de datos.
- Bloqueos pesimistas mediante `SELECT FOR UPDATE`.
- Restricciones de unicidad en PostgreSQL.
- Control de reservas temporales.
- Bloqueos distribuidos mediante Redis cuando sean necesarios.
- Operaciones idempotentes para evitar solicitudes duplicadas.
- Control de expiración y liberación de reservas.

La implementación deberá priorizar la consistencia de los datos y evitar que existan reservas o ventas duplicadas.

## 8. Tecnologías

| Tecnología | Responsabilidad |
|---|---|
| Laravel | Desarrollo de los microservicios. |
| PHP | Lenguaje de programación backend. |
| PostgreSQL | Persistencia de información. |
| Redis | Caché y coordinación de operaciones temporales. |
| RabbitMQ | Comunicación asíncrona mediante mensajes. |
| Docker | Contenedorización y ejecución de servicios. |
| Swagger / OpenAPI | Documentación de las API. |
| Postman | Pruebas de endpoints. |
| OpenSpec | Especificación y organización del desarrollo. |

## 9. Datos simulados

El proyecto utilizará información ficticia para representar el funcionamiento de una plataforma comercial de venta de entradas.

Se contemplan los siguientes datos:

- Eventos de conciertos, deportes y espectáculos.
- Organizadores ficticios.
- Usuarios de prueba.
- Localidades VIP, general y tribuna.
- Asientos identificados por filas y números.
- Reservas temporales.
- Transacciones de pago simuladas.
- Entradas digitales con códigos QR.

No se requiere integrar una pasarela de pagos real ni utilizar servicios comerciales externos.

## 10. Pruebas y evaluación

Se realizarán pruebas funcionales y técnicas para comprobar el comportamiento del sistema.

### Pruebas funcionales

- Registro y consulta de eventos.
- Consulta de disponibilidad.
- Creación y cancelación de reservas.
- Procesamiento de pagos simulados.
- Confirmación de compras.
- Emisión de entradas digitales.

### Pruebas de concurrencia

- Múltiples usuarios intentando reservar el mismo asiento.
- Solicitudes simultáneas para diferentes asientos.
- Intentos de pago duplicados.
- Expiración de reservas mientras existen nuevas solicitudes.

### Pruebas de rendimiento

- Medición del tiempo de respuesta de los endpoints.
- Medición de latencia entre microservicios.
- Evaluación del comportamiento bajo diferentes niveles de carga.
- Identificación de cuellos de botella.
- Comparación del rendimiento con diferentes configuraciones de infraestructura.

## 11. Alcance y limitaciones

El proyecto se concentrará en el desarrollo backend y en la implementación de una arquitectura distribuida funcional.

Se incluirán los procesos principales de administración de eventos, disponibilidad, reservas, pagos simulados y emisión de entradas.

Las siguientes funcionalidades quedan fuera del alcance inicial:

- Integración con pasarelas de pago reales.
- Venta de entradas mediante proveedores externos.
- Validación física de entradas en establecimientos.
- Aplicaciones móviles nativas.
- Integración con sistemas comerciales de organizadores.

El frontend tendrá como propósito facilitar la interacción y demostrar los flujos implementados en el backend.

## 12. Organización del desarrollo con OpenSpec

OpenSpec será utilizado para definir los requisitos, capacidades y cambios del sistema antes de implementar las funcionalidades.

Las especificaciones iniciales contemplarán:

1. `event-management`: administración de eventos y localidades.
2. `seat-availability`: gestión de disponibilidad de asientos.
3. `booking-management`: creación y administración de reservas.
4. `payment-processing`: procesamiento de pagos simulados.
5. `ticket-generation`: emisión de entradas digitales.
6. `concurrency-control`: prevención de reservas duplicadas.
7. `service-communication`: comunicación entre microservicios.

Cada funcionalidad deberá contar con sus requisitos, escenarios de aceptación y criterios de validación correspondientes.

## 13. Criterio de desarrollo

El desarrollo deberá priorizar:

- Separación de responsabilidades entre microservicios.
- Código modular y mantenible.
- Validación de datos mediante DTOs o mecanismos equivalentes.
- Manejo centralizado y consistente de errores.
- Documentación de endpoints.
- Persistencia independiente por servicio.
- Comunicación confiable entre servicios.
- Seguridad e integridad de las transacciones.
- Pruebas automatizadas.
- Medición de rendimiento y latencia.

**Resultado esperado:** una plataforma backend distribuida capaz de administrar eventos y procesar reservas y ventas de entradas, demostrando el funcionamiento de los microservicios y la resolución del problema de concurrencia en operaciones de alta demanda.
## 14. Plantillas del frontend

Se conservan dos mockups en `mouckup/`: `react-ticketing-website-template` para el sitio público y `shadcn-dashboard-landing-template` para administración. Fuentes, licencias y commits en `mouckup/README.md`. La nueva base Next.js vive en `frontend/`; la adaptación de ambas plantillas y las funcionalidades de negocio están pendientes.
