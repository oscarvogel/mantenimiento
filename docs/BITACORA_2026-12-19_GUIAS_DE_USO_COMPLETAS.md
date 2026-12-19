# Bitácora — Catálogo completo de guías de uso del asistente

**Fecha:** 19/12/2026
**PR:** [#677](https://github.com/oscarvogel/mantenimiento/pull/677) (merge `153cff5f`)
**Alcance:** conocimiento procedural del asistente. Sin migraciones, sin cambios de frontend ni de permisos.

## Motivo

Probando el Centro en producción, Carlos preguntó dónde se da de alta un chofer nuevo y el asistente no supo responder: el catálogo de guías solo cubría Viajes (crear, cargar datos, finalizar) y una nota de medición por QR. Oscar: «la IA no sirve así, tiene que saber todo».

## Cambio

Nuevos proveedores de guías en `app/Infrastructure/Chatbot/Guides/` (uno por módulo, registrados en `StaticUsageGuideCatalog`):

| Módulo | Guías |
|---|---|
| Mantenimiento | Empleados (alta, gestión) · Equipos (alta, ficha) · Lecturas (cargar, corregir) · Planes (asignar, generar OT) · Órdenes (correctivo, ciclo/cierre, importar documento) · Proveedores · Importaciones (general, choferes) · Administración (usuarios, sucursales) |
| Neumáticos | Alta en padrón · Colocación/extracción/gomería · Depósito |
| Facturación | Emitir comprobante · Consultar/imprimir |
| Automatizaciones | Consultar seguimiento |
| Gerencial | Tablero de flota · Costo teórico por km |
| Reportes | Consultar/exportar · Confiabilidad de telemetría |
| Combustible | Consultar cargas/conciliación · Precios faltantes |

Total: **32 guías** (antes 4). Cada una con pasos, datos requeridos, precondiciones y bloqueos reales de la pantalla correspondiente, verificados contra Vue/rutas/controladores vigentes.

Mejora de infraestructura de test: `UsageGuideRouteConsistencyTest` ahora resuelve los grupos de rutas (prefijo completo + permiso heredado del grupo), lo que además corrigió el `routePath` de la guía de medición preexistente a `mantenimiento/lecturas/control` (link real completo).

## Verificación

- Tests: consistencia de rutas/permiso para las 32 guías, listado por módulo y herramientas del executor; focalizado del chatbot 97 tests OK. CI verde en #677.
- Staging (`153cff5f`): la pregunta original de Carlos («¿En qué solapa doy de alta un chofer nuevo?») ahora se responde con la guía de Empleados (menú Mantenimiento → Empleados/choferes → Nuevo empleado, permiso y estado Activo), con medición registrada. Consumo sigue 200 para el demo admin.
- Producción: 16 archivos PHP subidos con delete previo + hash verificado (sin cambios de assets); gates HTTP OK. Rollback: re-subir `StaticUsageGuideCatalog.php` y `MeasurementUsageGuides.php` previos desde `b475ddac` y borrar los proveedores nuevos.

## Límites (sigue sin ser «todo»)

- Las guías explican cómo hacer cada tarea en su pantalla; no agregan herramientas de datos nuevos (por ejemplo, VTV no tiene datos en el sistema) ni habilitan escrituras del agente.
- Guías no cubiertas en este incremento: Solicitudes (su ruta GET no declara permiso y no pasa el test de consistencia), las pantallas de Telemetría en vivo y el detalle de cada maestro chico (localidades, monedas, etc.).
