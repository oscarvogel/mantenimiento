# Consumo del Centro de Operaciones IA

Aplicar la migración `2026-12-18-120300_CreateChatbotUsage` antes de actualizar el chatbot. La tabla conserva el historial aunque cambien las tarifas. La reversión rechaza eliminar registros existentes.

La consulta de consumo y costos (`ChatUsage::overview`, solapa «Consumo y proveedor») solo está disponible para administradores de empresa (permiso `roles.editar`); el resto de los usuarios con `chatbot.usar` no ve la solapa ni puede consultar el endpoint. El registro de consumo se genera igual para todos los turnos.

Cada turno admitido por `ProcessMessageHandler` queda registrado en `chatbot_consumo` antes de invocar al proveedor. La fila pasa de `pending` a `ok` o `error`. Una interrupción abrupta puede dejar el turno pendiente de revisión. La vista muestra las últimas 100 consultas del usuario de la empresa activa, con fechas UTC. La tabla excluye mensajes, respuestas, claves y URL.

- `calls` cuenta las llamadas al proveedor, incluidas las rondas de herramientas. `prompt_bytes` suma el tamaño JSON de mensajes y definiciones ofrecidas en cada ronda. `duration_ms` mide el tiempo del turno completo.
- `tokens` acumula los totales informados. Si alguna ronda carece de medición, el total y el importe quedan sin determinar. Una respuesta local sin proveedor registra cero tokens y costo cero.
- `cost` es una estimación decimal basada en la tarifa plana configurada por millón de tokens. El cálculo usa enteros con 12 decimales de precisión monetaria. Una tarifa ausente, inválida o fuera de rango, o la falta de moneda, deja el importe externo sin determinar. No sumar monedas diferentes ni usar este dato para facturar automáticamente.
- La tarifa plana no discrimina entrada, salida, caché ni descuentos. Para contratos con tarifas diferenciadas, dejar la tarifa vacía hasta incorporar el desglose del proveedor.

## Configuración privada

Definir en el servidor `ai.currency` con tres letras y `ai.costPerMillion` con hasta seis enteros y seis decimales separados por punto. Para emplear una cuenta propia de una empresa, configurar las variables `ai.company.42.provider`, `ai.company.42.model`, `ai.company.42.apiKey`, `ai.company.42.currency` y `ai.company.42.costPerMillion`, reemplazando 42 por el identificador real. El servidor elige la empresa a partir del actor autenticado. Solo admite `openai` y `minimax` en perfiles privados, con destinos fijos. No se heredan claves, destinos ni precios compartidos para estos perfiles.

Las credenciales se aprovisionan fuera del navegador. La conexión sigue sujeta a IA habilitada y al permiso `chatbot.usar`. La interfaz informa el origen de la configuración. Para validar sin red, usar `tests/integration/Chatbot/ChatUsageTest.php` con SQLite en memoria. Falta contrastar medición real y esquema MariaDB en staging.
