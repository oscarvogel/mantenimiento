# Seguridad transaccional del agente · 18/12/2026

**Fase 1 en revisión.** El registro de capacidades confirmables está vacío en `Services`. Solo hay propuestas de prueba. Crear viajes y registrar lecturas, reparaciones o gastos siguen en `SECURITY_BLOCKED`. El catálogo, los borradores, el Centro de Operaciones, los costos y la configuración de proveedores quedan para fases posteriores.

## Contrato del chatbot

- Mensaje y streaming rechazan llamadas o argumentos del cliente, incluidos `toolCalls` y `confirmedToolCalls`. Admiten texto UTF-8 de hasta 16 000 bytes y el identificador opcional de una conversación propia. El despacho directo se limita a herramientas de lectura autorizadas.
- El widget presenta la vista previa del servidor. El POST de confirmación acepta por formulario el identificador opaco `confirmation_id` de 64 caracteres hexadecimales y la acción opcional `action` con valor `confirm` por defecto, `cancel` o `correct`. Mantiene CSRF. Corregir invalida la propuesta y requiere otra vista previa.
- Ante 422 se corrige la entrada. Ante 409 se solicita una propuesta nueva. Un 403 indica falta de acceso, un 404 indica que la propuesta no está disponible y un 429 exige esperar antes de reintentar.

## Persistencia y límites

Aplicar las migraciones aditivas `2026-12-17-120000_CreateChatbotConfirmations` y `2026-12-17-235500_CreateChatbotRequestLimits` antes de servir el código nuevo. El limitador requiere su tabla incluso para mensajes de lectura. El rollback de confirmaciones protege el historial y rechaza eliminar una tabla con registros.

El servidor guarda los argumentos canónicos, la versión y permiso de la capacidad, una huella de la vista previa, el alcance y una clave de idempotencia propia. La vigencia predeterminada es de 600 segundos en UTC (`ai.confirmationTtlSeconds`). Al decidir, bloquea la fila por empresa y actor, revalida conversación, sucursal y permisos, y comprueba la vista previa antes de ejecutar. Reconfirmar el mismo identificador ejecutado devuelve el resultado guardado tras verificar el acceso.

La transacción incluye la decisión, la ejecución, el resultado y los registros de AuditTrail. Un fallo de auditoría revierte la operación. La traza usa hashes del identificador, los argumentos y el resultado. Cada futura capacidad debe compartir la transacción, revalidar sus entidades, auditar los cambios de negocio y probar paridad con el caso de uso tradicional. La idempotencia de una propuesta no deduplica dos propuestas distintas.

Los límites por minuto son 60 por usuario (`ai.rateLimitPerMinute`) y 300 por empresa (`ai.companyRateLimitPerMinute`). El proveedor tiene un presupuesto de tiempo compartido por solicitud (`ai.timeoutSeconds`, 30 por defecto) y 1 MiB por respuesta. El orquestador admite hasta cuatro rondas de ocho llamadas.

## Evidencia y condiciones pendientes

- PHP 8.4 con SQLite en memoria y HTTP simulado. Pasaron 113 pruebas del agente con 589 aserciones. Se omitió una prueba de concurrencia que requiere MariaDB. Pasó el lint de 26 archivos PHP.
- Suite PHP completa de 3388 pruebas con 53 omitidas. Se reprodujeron también en la base `10ca31a5` los tres problemas observados con la misma URL local. Windows denegó el enlace simbólico de `ArchivoRespaldoBucketsTest`, `WorkOrderCostLinesHttpTest` difirió en la codificación de una tilde al imprimir y `ReadingControlPayloadTest` esperaba otra URL base.
- Frontend con 965 pruebas aprobadas en 140 archivos, compilación correcta y `BUILD_SYNC=OK`.
- Pendiente validar en el stack aislado de staging de `fasa_189` las migraciones desde cero y sobre esquema existente, la concurrencia InnoDB, el rollback, HTTP real y el widget en escritorio y móvil. SSH no estuvo disponible. No hubo despliegue.
- Para `ConfirmationStoreTest::testMariaDbOverlappingConfirmationsExecuteOnce` usar una base desechable exclusiva con `CHATBOT_TEST_DB` terminado en `_test`, `CHATBOT_TEST_HOST`, `CHATBOT_TEST_USER`, `CHATBOT_TEST_PASSWORD` y puerto opcional `CHATBOT_TEST_PORT`. Nunca usar la base operativa del stack.
- La bóveda compartida Vogel no estuvo disponible para registrar la sesión.
