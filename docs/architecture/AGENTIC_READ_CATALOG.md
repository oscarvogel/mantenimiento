# Catálogo de lecturas del agente

Ejecutar `php scripts/chatbot-capabilities.php` desde la raíz para obtener el manifiesto JSON versionado de las herramientas activas. El comando no abre una conexión ni llama al proveedor. El briefing es un endpoint independiente. Los identificadores coinciden con el [inventario](AGENTIC_SYSTEM_AUDIT.md).

Cada módulo aporta definiciones en `app/Infrastructure/Chatbot/Tools/*Capabilities.php`. Registrar el módulo en `StaticToolRegistry` y su adaptador en `ToolExecutor`. El selector de Application reduce la oferta por permiso, intención y contexto. Las consultas ambiguas mantienen las lecturas permitidas. El ejecutor vuelve a controlar los argumentos y permisos. El acceso a la empresa con IA se verifica en la entrada HTTP.

El estado heredado AGENT_READY identifica las lecturas ya operativas. Las pruebas de contrato abarcan todas las definiciones. La lista de paridad solo incluye las comprobaciones directas de este cambio. Sigue pendiente ampliar las pruebas comparativas de las otras lecturas y validar selección y latencia con un proveedor real en staging. Ninguna lectura genera eventos de mutación.

## EQP-01

Pedí buscar un equipo por patente, chasis o código. Si hay sugerencias, confirmá la identificación antes de consultar la ficha.

## EQP-03

Con el equipo identificado, preguntá por su estado, sucursal, marca o modelo.

## LEC-02

Preguntá por la última lectura del equipo. Si faltan datos, revisá el historial desde la ficha.

## MPP-03

Pedí los servicios de un equipo y, si hace falta, filtrá por vencidos o próximos.

## MPP-04

Pedí los equipos con planes vencidos, próximos, al día o sin datos. La consulta devuelve hasta 20 equipos.

## SOL-03

Pedí las órdenes por estado, fechas, equipo u origen. La consulta devuelve hasta 25 órdenes.

## SOL-05

Elegí una orden de la lista y consultá sus tareas, costos disponibles y estado.

## VIA-01

Preguntá por la cuenta corriente de un chofer por nombre o apellido. Con un único chofer devuelve saldo, pendientes y enlace; con varios devuelve candidatos con saldo para elegir uno. Quedan fuera del saldo los viajes abiertos, los viajes sin liquidar, los adelantos sin viaje, los ajustes, los pagos parciales y los descuentos en el viaje siguiente.

## ACC-11

Preguntá qué alertas siguen vigentes. Podés indicar la gravedad.

## ACC-12

Preguntá qué atender primero para ver las prioridades operativas.

## ACC-13

Pedí los equipos con más riesgo para revisar los motivos de cada recomendación.

## ACC-15

Pedí las guías disponibles para un módulo y elegí la tarea a consultar.

## ACC-16

Solicitá los pasos de una guía por su clave. Su disponibilidad depende de los permisos de la operación.
