# Centro de Operaciones IA · 18 de diciembre de 2026

Entrega incremental sobre las ramas de seguridad P0 y catálogo de lecturas. Sin despliegue ni escrituras operativas. La bóveda compartida Vogel no estuvo disponible.

## Activación

1. Validar la fase 1 en el stack de staging identificado en fasa_189. Mantener vacío el registro de escrituras confirmables.
2. Aplicar las migraciones de P0 y luego `2026-12-18-120200_CreateChatbotDrafts` y `2026-12-18-120300_CreateChatbotUsage` antes de actualizar la aplicación. El registro de consumo se aplica también al widget existente. Las migraciones evitan eliminar historial al revertir.
3. Revisar la [configuración privada de proveedor, tarifa y moneda](architecture/CHATBOT_CONSUMO.md). La conexión se aprovisiona en servidor. Las tarifas son estimaciones y no generan cobros.
4. Para validar la pantalla en staging tras P0, usar `ai.workspaceEnabled = true`. El valor predeterminado es falso. Para ocultar el Centro, volver a false sin borrar conversaciones ni consumo. Solo accede un usuario de empresa activa con IA habilitada y `chatbot.usar`. El Superadministrador global queda excluido.

## Recorrido y contrato HTTP

Desde `/inicio`, abrir Inteligencia Artificial, o usar «Abrir Centro» en el asistente. El widget conserva el identificador de conversación y una clave de pantalla permitida. Ese dato orienta la selección de lecturas y nunca concede acceso. La aplicación conserva un solo orquestador y un solo compositor con texto, voz y respuestas en streaming.

Bajo `mantenimiento/chatbot` se conservan historial y mensajes. Los POST usan CSRF y los mismos límites del chatbot.

- GET `espacio?offset=0` lista 30 conversaciones propias por página y los borradores y pendientes activos. «Retomar» abre el texto sin enviarlo. El historial recupera primero la ventana más reciente y ordena los mensajes visibles cronológicamente.
- POST `borradores` recibe `conversationId`, `content`, `state` (borrador, pendiente o archivado), `id` y `revision`. Para una nueva entrada ambos números valen cero. Una edición concurrente obsoleta se rechaza. Guardar un texto jamás invoca al proveedor. El evento `screen_events` actualiza la lista.
- POST `resolver` recibe `type` y `query`. Ver [contrato de búsqueda](architecture/AGENTIC_ENTITY_LOOKUP.md). El operador selecciona un registro para incorporar su referencia al texto. El agente conserva las comprobaciones de permiso y alcance.
- GET `consumo` muestra las últimas 100 consultas personales y el perfil del proveedor. No devuelve claves ni destinos.
- Las respuestas del turno pueden incluir tablas de equipos, órdenes y últimas lecturas construidas con campos permitidos del resultado real. El contenido generado por el modelo no define las tablas. El historial anterior conserva texto, sin reconstruir tablas a partir de resultados históricos.

## Estado de validación

Se verificaron en forma aislada 50 archivos PHP con lint y 183 pruebas PHP aprobadas con 970 aserciones. Se omitió la prueba concurrente InnoDB. Las 969 pruebas de frontend pasaron y la reconstrucción informó `BUILD_SYNC=OK`. La suite PHP completa registró 3406 pruebas, 53 omitidas y los mismos tres problemas documentados en [P0](BITACORA_2026-12-18_AGENTE_P0.md).

Faltan validación MariaDB, proveedor real, acceso HTTP real y revisión de escritorio y móvil en fasa_189. SSH no resolvió el host. El [catálogo](architecture/AGENTIC_READ_CATALOG.md) identifica las pruebas de paridad pendientes. El alcance de esta entrega cubre la consulta y organización personal. Quedan para entregas posteriores adjuntos privados y análisis multimodal, mapas, gráficos, generación de documentos y formularios específicos de las operaciones de negocio.
