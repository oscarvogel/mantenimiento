# Roadmap agéntico — Vogel-Flotas

> **Estado:** planificación estratégica; no crea issues ni PR por sí solo.  
> **Fecha:** 17 de diciembre de 2026.  
> **Base:** `VISION.md`, `docs/architecture/AGENTIC_SYSTEM_AUDIT.md`, `docs/architecture/AGENTIC_ARCHITECTURE.md`, `docs/architecture/AGENTIC_WORKSPACE_UX.md`.  
> **Regla de ejecución:** fases pequeñas, verificables y ordenadas por dependencias. No abrir decenas de issues o PR simultáneos; cada fase se divide en entregas acotadas con pruebas, migraciones aditivas cuando corresponda y verificación en `fasa_189` antes de afirmar aceptación.

## Resumen de fases

| Fase | Nombre | Objetivo principal | Depende de |
|---|---|---|---|
| 0 | Auditoría y formalización de la visión | Fuente de verdad y diagnóstico real | — |
| 1 | Seguridad transaccional | Cerrar P0 de confirmaciones, argumentos, idempotencia y auditoría antes de writes | 0 |
| 2 | Catálogo modular de capacidades | Contrato de capacidades, selección, resolvedores, borradores/pendientes | 1 |
| 3 | Centro de Operaciones IA | Pantalla completa como centro de trabajo y widget contextual | 2 |
| 4 | Lecturas y equipos | Registrar/consultar/corregir lecturas y operar activos desde el agente | 2, 3 |
| 5 | Mantenimiento y neumáticos | Solicitudes, OT, planes, costos, neumáticos y gomería | 4 |
| 6 | Viajes y liquidaciones | Viaje operativo completo, combustible, gastos, caja, cierre y liquidación | 4 |
| 7 | Facturación y cuenta corriente | Comprobantes, ARCA, clientes, recibos, cuentas corrientes | 6 |
| 8 | Administración, importaciones y reportes | Gestión tenant/global controlada, importaciones, reportes, gerencial | 2, 4 |
| 9 | Automatizaciones y proactividad | Alertas, briefing, reglas proactivas y procesos programados seguros | 5, 6, 7, 8 |
| 10 | Cobertura funcional completa | Cerrar deuda restante y control de cobertura en CI | 4–9 |

---

## Fase 0 — Auditoría y formalización de la visión

**Estado:** completada por esta entrega documental (sin implementación de producto).

**Entregables:**

- `VISION.md` como fuente de verdad estratégica.
- Actualización de `AGENTS.md` con criterio Agentic First y Definition of Done.
- `docs/architecture/AGENTIC_SYSTEM_AUDIT.md` con inventario real, cobertura medida, seguridad P0, deuda e issues/PR.
- `docs/architecture/AGENTIC_ARCHITECTURE.md`, `AGENTIC_WORKSPACE_UX.md` y este roadmap.
- Actualización de documentación e índices (`README.md`, especificación, contratos/arquitectura relacionados) y registro en la bóveda de conocimiento.

**Criterios de aceptación:**

- SHA auditado, conteos de pantallas/operaciones/casos de uso y cobertura calculados desde el inventario real, sin porcentajes inventados.
- Riesgos P0 documentados con evidencia de código y propuesta de resolución.
- Sin cambios de código de runtime, UI, migraciones, datos, dependencias ni despliegues.
- Un único PR documental, rama específica y sin merge automático.

**Pruebas:** revisión de enlaces documentales, consistencia de conteos contra el inventario y ausencia de contradicciones con la especificación vigente.

**Riesgos:** que la visión quede como documento aislado; mitigación: `AGENTS.md` la vuelve obligatoria y el roadmap la conecta con el DoD.

---

## Fase 1 — Seguridad transaccional (P0)

**Objetivo:** cerrar todos los riesgos comprobados en `AGENTIC_SYSTEM_AUDIT.md` §5 antes de habilitar cualquier herramienta de escritura.

**Alcance mínimo:**

1. Propuestas/confirmaciones persistidas en servidor: id de confirmación, conversación, actor, empresa/sucursal, capacidad y versión, argumentos canónicos, hash, estado, vencimiento e idempotency key.
2. Endpoints de confirmación que acepten `confirmation_id` (y cancelación/corrección) y **no** argumentos/nombre libre del cliente. Cualquier ruta legacy que acepte `confirmedToolCalls`/`toolCalls` debe quedar inutilizada para escrituras o adaptada al nuevo contrato.
3. Revalidación en servidor de actor, conversación, empresa, sucursal, permiso, estado de entidad, versión de capacidad y expiración al confirmar.
4. Ejecución única por idempotency key; reintentos devuelven el resultado previo; no reejecución ni duplicados.
5. Auditoría `AuditTrail` append-only para propuesta, confirmación, ejecución y resultado, con fail-closed.
6. Validación de esquema de parámetros, reglas de negocio y pertenencia de entidades en la capa de aplicación.
7. Rate limiting efectivo por usuario/empresa usando la configuración `ai.rateLimitPerMinute` o equivalente; límites de tamaño/tiempo.
8. Corregir la política de escritura: una herramienta `isWrite` nunca se ejecuta automáticamente aunque tenga `confirmationRequired=false`; exigir política explícita y revisable.
9. Mantener el aislamiento de conversaciones y auditoría; revisar bypass de Superadministrador y decidir política explícita.

**Entregables:** migración aditiva de confirmaciones/ejecuciones idempotentes (cuando se apruebe), casos de uso de confirmación, cambios en `ProcessMessageHandler`/`Chatbot`/`ToolExecutor`, frontend de confirmación (si aplica en la fase) y pruebas.

**Pruebas:**

- pruebas unitarias de aplicación con dobles de puertos: argumento alterado, confirmación ajena, vencida, cancelada, repetida, permiso revocado, entidad de otra empresa/sucursal, cambio de estado entre preview y confirmación, fallo de auditoría (rollback), replay concurrente;
- pruebas feature HTTP de los endpoints de confirmación (CSRF, permiso, 403/404/409/422);
- pruebas de integración con MariaDB real de única ejecución;
- test de contrato que prohíbe ejecutar writes con argumentos provenientes del cliente.

**Riesgos:** romper clientes existentes; mitigación: mantener endpoints actuales para lecturas y compatibilidad controlada, feature flag para writes, degradación segura. No habilitar writes hasta que todas las pruebas P0 estén verdes.

**Dependencias:** Fase 0 aprobada.

---

## Fase 2 — Catálogo modular de capacidades

**Objetivo:** convertir las herramientas actuales en un catálogo gobernable por bounded context, reutilizando los casos de uso existentes y preparando el terreno para todas las lecturas y escrituras.

**Alcance:**

- Definir el contrato de capacidad (§4 de `AGENTIC_ARCHITECTURE.md`) y su registro por contexto.
- Migrar las 12 herramientas de lectura actuales al catálogo con metadatos completos (permiso, scope, esquema, riesgo, resultado, pruebas, guía asociada).
- Implementar selección dinámica por permisos/contexto; medir tamaño de prompt y latencia.
- Resolvedores de entidades reutilizables (equipo, chofer, cliente, viaje, OT, lectura, plan, neumático, comprobante).
- Borradores y operaciones pendientes persistentes (parte de la base creada en Fase 1).
- Estructura de resultados con `screen_events` y enlaces generados por backend.
- Herramientas de lectura para guías por módulo y contexto.
- Pruebas de contrato para cada capacidad y el catálogo.

**Criterios de aceptación:**

- El catálogo cubre las 12 capacidades actuales sin regresiones funcionales.
- Una capacidad nueva puede agregarse sin tocar el núcleo del orquestador.
- El catálogo permite generar un manifiesto legible por CI con estado, permiso y pruebas.
- No hay acceso directo a tablas desde herramientas de agente; cada capacidad usa caso de uso o puerto autorizado.

**Pruebas:** unitarias de catálogo, selección, resolvedores y contratos; feature de endpoints; regresión de guías y links.

**Riesgos:** sobreingeniería del catálogo; mitigación: implementación mínima sobre `ToolRegistry`/`ToolDefinition` y evolución incremental. Riesgo de regresión en tools actuales; mitigación: tests de paridad y pruebas con el modelo real en `fasa_189`.

**Dependencias:** Fase 1 (para writes y confirmaciones), aunque el catálogo de lecturas puede comenzar en paralelo acotado una vez aprobada la Fase 0.

---

## Fase 3 — Centro de Operaciones IA

**Objetivo:** convertir la pantalla del agente en el espacio de trabajo diario descrito en `AGENTIC_WORKSPACE_UX.md`.

**Alcance:**

- Registrar la página `chatbot` en el perfil frontend y habilitar el módulo IA en `/inicio` cuando la empresa tenga IA y el usuario `chatbot.usar`.
- Pantalla completa responsive con barra lateral de conversaciones/pendientes/borradores/automatizaciones, centro conversacional y panel de contexto.
- Composer multimodal: texto, voz, adjuntos/fotos/documentos; estados de carga/análisis/error; streaming unificado.
- Vistas previas estructuradas, formularios dinámicos, tablas, gráficos, mapas y documentos generados según resultados.
- Contexto de pantalla enviado desde widget y centro; eventos de refresco de pantalla tras operaciones.
- Mantener el asistente flotante como acceso rápido y agregar «Abrir en pantalla completa» conservando conversación/contexto.
- Alertas, acciones sugeridas, actividad reciente y accesos a registros relacionados con permisos.
- Accesibilidad y verificación visual escritorio/móvil en `fasa_189`.

**Criterios de aceptación:**

- Un usuario autorizado puede iniciar sesión, abrir el centro, recuperar conversaciones y borradores, y volver a `/inicio` o a registros relacionados.
- Escritorio y móvil cumplen navegación, foco, contraste, teclado y estados vacíos/error/carga.
- No se duplica el widget ni el orquestador; ambos comparten contratos y persistencia.
- No hay regresiones en el shell, portal o pantallas existentes.

**Pruebas:** Vitest de componentes/páginas, tests feature de rutas/contexto, verificación visual en `fasa_189` con evidencia (capturas escritorio y móvil).

**Riesgos:** complejidad de UI y rendimiento; mitigación: componente de página dividido en subcomponentes, carga diferida, paginación y virtualización si hace falta. Riesgo de mezclar UI con reglas; mitigación: el frontend solo renderiza resultados/vistas previas del backend.

**Dependencias:** Fase 2.

---

## Fase 4 — Lecturas y equipos

**Objetivo:** dar cobertura agéntica completa al circuito de lecturas y activos, incluyendo escrituras confirmadas e idempotentes.

**Capacidades objetivo:** (todas las operaciones del inventario de los módulos Equipos y Medición, priorizando las de `REUSABLE_USE_CASE` y luego las que requieren refactor).

- **Lecturas:** consultar última lectura (ya existe), historial, registrar lectura individual, carga rápida/lote, corregir lectura con motivo, revisar evidencia IA, reclamar lectura y aceptar telemetría; refactorizar la lectura pública QR y su análisis de imagen para usar puertos/casos de uso reutilizables.
- **Equipos:** búsqueda y ficha (ya existen), listado con filtros, crear con lectura inicial, editar, trasladar, baja, relaciones, adjuntos/foto, QR y catálogos de marcas/modelos/tipos; portal operativo e incidencia.
- **Contexto de pantalla:** ficha de equipo y control de lecturas.
- **Resolución de entidades:** equipo por código/patente/chasis, sucursal, tipo, marca/modelo, adjunto.

**Criterios de aceptación:**

- El flujo «Registrá 189234 km al camión AB589ZB» funciona de punta a punta con vista previa, confirmación persistida, reglas de dominio, auditoría y refresco de pantalla, sin regresiones en la interfaz tradicional.
- Crear/editar/trasladar/baja de equipo y las lecturas sensibles requieren permiso, confirmación y motivo cuando aplica.
- Las operaciones de solo lectura respetan empresa/sucursal y no exponen datos ajenos.
- Cada capacidad tiene prueba de paridad (misma regla por UI y por agente).

**Pruebas:** unit/application con dobles; database real para transacciones de lectura y equipos; feature HTTP; E2E/visual de flujos en `fasa_189` con datos demo seguros.

**Riesgos:** la lectura pública QR y `CorrectiveWorkOrders` tienen lógica/SQL en controladores; extraer con pruebas de regresión antes de exponer. Mitigación: refactor previo por operación, sin big-bang. Riesgo de duplicar lecturas; mitigación: idempotencia y unicidad aplicada en Measurement.

**Dependencias:** Fases 2 y 3.

---

## Fase 5 — Mantenimiento y neumáticos

**Objetivo:** cubrir preventivo, solicitudes, OT, costos y ciclo de vida de neumáticos/gomería desde el agente.

**Capacidades objetivo:**

- **Preventivo:** listar planes/servicios/tareas/plantillas, consultar vencimientos, asignar/crear/editar planes, generar avisos u OT (reutilizando `GeneratePreventiveOrderFromNotice`), costos por concepto.
- **Solicitudes y OT:** listar/crear/revisar solicitudes, listar/consultar OT (ya existen), registrar correctiva, iniciar, esperar repuestos, reanudar, cancelar, cerrar preventiva/correctiva, imprimir OT; extraer `CorrectiveWorkOrders` a casos de uso de aplicación.
- **Neumáticos:** maestros, padrón, ficha, edición, estados, colocar, extraer, enviar a gomería (ya existe caso de uso), depósito y movimientos.
- **Proveedores:** CRUD con casos de uso extraídos del controlador actual.
- **Vencimientos:** consultar próximos, tipos y altas/renovaciones/retiros (extraer lógica de controlador).
- **Operaciones compuestas:** flujo «equipos con mantenimiento vencido → propuestas de OT individuales/agrupadas» con confirmación por ítem y deduplicación.

**Criterios de aceptación:**

- Los flujos de mantenimiento y neumáticos completos se pueden realizar desde el agente con las mismas reglas y permisos.
- No se duplican órdenes al reintentar ni al confirmar dos veces.
- Las operaciones de alto riesgo (baja, cancelación, anulación, envío a gomería, cierre) muestran vista previa y piden confirmación/motivo.
- No hay lógica de negocio nueva en controladores.

**Pruebas:** unit/application de cada caso de uso extraído, database real para transacciones (cierre OT, gomería, solicitudes), feature HTTP de paridad agéntica y regresión de suites existentes de WorkOrders/Neumaticos.

**Riesgos:** contratos entre contextos (WorkOrders↔Neumaticos, PreventiveMaintenance↔Measurement) y transacciones multiagregado; mitigación: respetar `CONTRATOS_ENTRE_CONTEXTOS.md` y transacciones existentes. Deuda de `PreventiveNeumaticEventPublisher` y cierre de gomería: coordinar antes de exponer esas acciones.

**Dependencias:** Fase 4.

---

## Fase 6 — Viajes y liquidaciones

**Objetivo:** cubrir el circuito operativo de viajes, combustible, gastos, caja, haberes, diario, cierre y liquidaciones, además del historial legacy.

**Capacidades objetivo:**

- Viajes operativos: crear/iniciar/editar/cancelar/cerrar, tramos (alta/edición/corrección/anulación), PDF resumen, resultado empresa, tablero y listado.
- Combustible/gastos/caja/haberes/diario de bordo: altas, ediciones, eliminaciones con confirmación, importación de consumos con vista previa/confirmación, módulo Combustible y conciliación.
- Maestros de Viajes y localidades.
- Liquidación del chofer: consultar, PDF, marcar/restituir pago con permiso `viajes.liquidar` y confirmación/motivo.
- Historial legacy: dashboard, detalle y rentabilidad (solo lectura).
- Refactor de lo que hoy está en controlador o no idempotente (precio de combustible, borradores de importación, etc.).

**Criterios de aceptación:**

- El flujo «Creá un viaje desde Garuhapé hasta São Paulo» funciona con borrador persistente, formularios dinámicos, validación de monedas/cotizaciones, vista previa, confirmación y creación mediante `CreateTrip`.
- El cierre de viaje genera la lectura del equipo con origen `VIAJE` y respeta la transacción existente.
- Las eliminaciones/correcciones/anulaciones de costos y tramos requieren confirmación/motivo y auditoría; no se pueden duplicar por reintentos.
- Los reportes gerenciales de viajes usan cálculos determinísticos y marcan datos insuficientes.

**Pruebas:** suites existentes de Trips (dominio/aplicación/HTTP) más pruebas de paridad agéntica; database real para importación, cierre, liquidación y pagos; E2E en `fasa_189` con viaje demo.

**Riesgos:** gran superficie funcional (~55 operaciones), impacto económico alto y reglas de moneda/redondeo; mitigación: dividir en entregas pequeñas por subcircuito (alta/cierre → tramos → combustible/gastos/caja → liquidación → maestros/legacy), con pruebas de regresión y revisión de negocio. No habilitar operaciones de pago/liquidación sin confirmación reforzada.

**Dependencias:** Fase 4 (lecturas/equipos para cierre de viaje); puede solaparse parcialmente con Fase 5 sin tocar los mismos contextos.

---

## Fase 7 — Facturación y cuenta corriente

**Objetivo:** cubrir cobranzas, recibos, cuentas corrientes y facturación electrónica con máxima trazabilidad y controles de riesgo.

**Capacidades objetivo:**

- Cuenta corriente: cierre comercial, formalizar/no cobrable/reabrir, cuentas y estados de cuenta, cobros y acreditaciones/anulaciones, saldos iniciales, excepciones de deuda prevista.
- Recibos: listar/formulario/borrador/confirmar/anular/descartar/acreditar medio/imputar/imprimir/adjuntos.
- Facturación: listar, formulario, buscar clientes, emitir/facturar viaje, consultar estado ARCA, ficha, PDF; manejar rechazos como resultado y nunca reintentar con nueva referencia tras estado incierto.
- Resolver la configuración de conexión ARCA (la pantalla tradicional existe desde el 20/12/2026; sigue bloqueada para el agente por contener secretos) solo con diseño de seguridad y auditoría específicos.

**Criterios de aceptación:**

- Ninguna operación de dinero o fiscal se ejecuta sin confirmación reforzada, vista previa, idempotencia y auditoría.
- Emitir un comprobante con CAE o registrar un pago/recibo produce un único resultado ante reintentos; los rechazos se muestran y quedan en traza.
- Los permisos específicos (`clientes.cc.*`, `clientes.recibos.*`, `facturacion.*`) se aplican igual que en la UI; el agente no amplía alcance por empresa/sucursal.
- Las operaciones bloqueadas por diseño (anulación de comprobante con CAE) no se ofrecen; se ofrece el camino correcto (nota de crédito) cuando esté implementado.

**Pruebas:** unit/domain y application existentes de CustomerAccounts/Facturacion, database real para recibos/cobros/comprobantes, feature HTTP de paridad, pruebas de idempotencia y concurrencia en confirmaciones y emisión.

**Riesgos:** impacto fiscal y financiero, integración externa ARCA con latencia/timeouts, datos reales sensibles (D4). Mitigación: ejecutar primero en homologación con datos demo, mantener confirmación humana y no exponer configuración de secretos al modelo. Revisar los riesgos abiertos de H2/H3 en la bóveda.

**Dependencias:** Fase 6 (viajes/tramos/cierre comercial) y Fase 1.

---

## Fase 8 — Administración, importaciones y reportes

**Objetivo:** incorporar de forma controlada las operaciones administrativas, importaciones y analítica gerencial.

**Capacidades objetivo:**

- **Administración tenant:** sucursales y usuarios (listar/crear/editar/asignar acceso), con confirmación reforzada; restablecer contraseña permanece bloqueado para el agente.
- **Superadministración:** panel global, empresas, perfiles de presentación, asignaciones globales y auditoría; operaciones destructivas (migraciones, demo, semillas) permanecen bloqueadas/documentadas. WhatsApp pruebas/piloto solo en entorno no productivo y con confirmación explícita, o fuera del agente.
- **Importaciones:** historial, carga, vista previa, confirmación/cancelación, plantillas; clientes y viajes históricos; biblioteca preventiva; asignaciones de choferes.
- **Reportes y gerencial:** reportes de mantenimiento y telemetría, exportaciones, tablero de flota, resultado de viajes, costo teórico por km, automatizaciones (solo lectura).
- **Telemetría:** tablero, consumo, diagnóstico, refresco manual e integraciones (configuración de credenciales de integración permanece bloqueada hasta diseño de secretos).

**Criterios de aceptación:**

- Cada operación administrativa tiene permiso de negocio explícito y confirmación; las globales están protegidas por superadmin.
- Importaciones muestran errores por fila, permiten corregir/cancelar y no persisten sin confirmación.
- Reportes devuelven datos estructurados y respetan empresa/sucursal; cuando faltan datos lo informan.
- No se exponen secretos ni operaciones de infraestructura al agente.

**Pruebas:** tests de aplicación existentes y nuevos de paridad; feature HTTP; database real para importaciones y auditoría; revisión de seguridad de permisos globales.

**Riesgos:** superficie administrativa amplia y sensible; mitigación: priorizar por valor operativo, mantener bloqueados los secretos/migraciones/contraseñas y revisar con el cliente cada capacidad global antes de habilitarla.

**Dependencias:** Fases 2 y 4; puede entregarse en incrementos por módulo sin bloquear fases 5–7.

---

## Fase 9 — Automatizaciones y proactividad

**Objetivo:** convertir el briefing y los avisos actuales en proactividad gobernada, útil y sin ruido.

**Alcance:**

- Catálogo de eventos notificables y reglas proactivas con umbrales explícitos y auditables.
- Briefing ampliado por rol/módulo; sugerencias accionables ligadas a capacidades disponibles y permisos.
- Panel de automatizaciones: estado de procesos, últimas ejecuciones, fallos y entregas (solo lectura), con acciones seguras de reintento si se aprueban.
- Recordatorios y resúmenes existentes (lecturas, WhatsApp, correo, webpush) reutilizando idempotencia de Notifications.
- Detección de anomalías y recomendaciones (por ejemplo consumo, mantenimiento, cobranzas) siempre como propuesta; nunca escritura automática.
- Revisión de la proactividad del agente al abrir el Centro y en el widget.

**Criterios de aceptación:**

- Dos ejecuciones del mismo proceso no duplican avisos ni mensajes; toda ejecución queda registrada.
- Las sugerencias solo ofrecen acciones autorizadas y con vista previa/confirmación cuando escriben.
- El usuario puede descartar/posponer sugerencias; no hay tormenta de notificaciones.
- Las reglas proactivas tienen pruebas de dominio/aplicación y evidencia de no duplicación.

**Pruebas:** unit/application de reglas y eventos, database real de idempotencia de entregas, feature de briefing/automatizaciones, pruebas de carga básica del ciclo.

**Riesgos:** ruido, falsos positivos y acciones no deseadas; mitigación: reglas conservadoras, revisión con usuarios reales, límites de frecuencia y ausencia de escrituras automáticas.

**Dependencias:** Fases 5, 6, 7 y 8 (datos y capacidades que alimentan la proactividad).

---

## Fase 10 — Cobertura funcional completa

**Objetivo:** cerrar la deuda de cobertura agéntica restante, completar paridad en todas las operaciones y sostenerla con control automático en CI.

**Alcance:**

- Revisar el inventario de `AGENTIC_SYSTEM_AUDIT.md` y cerrar cada operación en estado distinto de `AGENT_READY` o justificar `DOCUMENTED_EXCEPTION`.
- Resolver los refactors pendientes de controladores con lógica de negocio/SQL directo y los casos de uso sin `ActorContext`.
- Completar las excepciones documentadas (por ejemplo, canales públicos anónimos, autenticación, cron interno) y mantenerlas aprobadas.
- Incorporar el mecanismo de control de cobertura en CI descrito abajo.
- Verificación final de jornada completa por rol (administrativo, mantenimiento, viajes, gerencial) en `fasa_189`.

**Criterios de aceptación:**

- El manifiesto de capacidades cubre el 100 % de las operaciones de negocio inventariadas o marca cada excepción con justificación aprobada y fecha de revisión.
- CI falla si una operación nueva no declara capacidad, permiso, riesgo, pruebas de paridad y guía/documentación cuando corresponde.
- La cobertura publicada en CI coincide con el inventario real; no hay porcentajes escritos a mano.
- Suite completa, migraciones desde cero y verificación HTTP en verde.

**Pruebas:** el propio job de cobertura en CI, pruebas de contrato del catálogo, suite completa y E2E de flujos representativos por rol.

**Riesgos:** deuda acumulada y fatiga de alcance; mitigación: el roadmap ya distribuye módulos en fases previas y el control de CI impide nueva deuda sin bloquear el mantenimiento correctivo de operaciones existentes.

**Dependencias:** Fases 4–9.

---

## Control de cobertura agéntica en CI (propuesta futura)

No se implementa en esta entrega; se adopta en Fase 2 (catálogo) y se endurece en Fase 10.

### 1. Fuente única de verdad: manifiesto de capacidades

- El catálogo modular expone un manifiesto versionado (por ejemplo `docs/architecture/agentic-capabilities.json` o un comando de aplicación que lo genera) con una entrada por operación/capacidad:
  - `id` estable (coincide con el inventario y el catálogo),
  - módulo / bounded context,
  - tipo (`read`, `write`, `process`),
  - permiso y alcance,
  - estado (`AGENT_READY`, `REUSABLE_USE_CASE`, `REQUIRES_ADAPTER`, `REQUIRES_REFACTOR`, `REQUIRES_NEW_USE_CASE`, `DOCUMENTED_EXCEPTION`, `SECURITY_BLOCKED`),
  - caso de uso/adaptador,
  - referencias a pruebas de paridad,
  - issue/PR de deuda cuando no esté listo.
- El inventario `AGENTIC_SYSTEM_AUDIT.md` referencia los mismos IDs; la fuente de verdad operativa es el manifiesto, y la documentación se actualiza en el mismo cambio.

### 2. Verificaciones en CI (sin bloquear deuda histórica indiscriminadamente)

1. **Cobertura declarada:** toda ruta/operación de negocio nueva o modificada debe tener ID en el manifiesto; el job detecta endpoints sin capacidad declarada.
2. **Paridad funcional:** cada capacidad `write` debe tener al menos una prueba de paridad/contrato que verifique la misma regla por UI/caso de uso y por adaptador agéntico; las excepciones requieren aprobación explícita registrada.
3. **Seguridad de escritura:** ninguna capacidad `write` puede estar `AGENT_READY` si no declara confirmación persistida, idempotencia, permiso, scope, auditoría y política de riesgo; el job falla si hay una herramienta `isWrite` ejecutable sin esas garantías.
4. **Sin SQL libre:** análisis estático que prohíbe que adaptadores de herramientas del agente llamen directamente al Query Builder/consultas SQL; solo permiten casos de uso/puertos autorizados.
5. **Cálculo de cobertura:** el job calcula porcentajes exclusivamente desde el manifiesto y el inventario real y los publica como artefacto/resumen de CI; no se aceptan números editados a mano en documentación sin respaldo.
6. **Enlaces y documentación:** tests existentes de rutas/enlaces (`RouteResolutionTest`) y verificación de que cada capacidad declara guía de uso o justifica su ausencia.
7. **Política de gradualidad:** las operaciones existentes en deuda se listan y reportan sin romper la CI de mantenimiento correctivo; el gate bloqueante aplica a funcionalidades nuevas/modificadas y a fases que declaren cierre de cobertura.

### 3. Indicadores del reporte de CI

- total de operaciones inventariadas;
- cantidad por estado de cobertura;
- porcentaje `AGENT_READY` sobre operaciones elegibles (excluyendo `DOCUMENTED_EXCEPTION` y `SECURITY_BLOCKED` justificadas);
- deuda por módulo y por bounded context;
- capacidades con pruebas de paridad vencidas o faltantes;
- fecha del último cálculo y commit auditado.

---

## Orden de ejecución sugerido para issues/PR (sin crearlos aún)

1. **Fase 1:** un PR de diseño/seguridad P0 + un PR de implementación con migración aditiva y pruebas (no habilitar writes hasta merge y validación en `fasa_189`).
2. **Fase 2:** un PR de contrato/catálogo de capacidades + migración incremental de las 12 lecturas actuales.
3. **Fase 3:** PR de página `chatbot` y shell del Centro (frontend) + PR de backend de borradores/pendientes/contexto.
4. **Fases 4–8:** un PR pequeño por subcircuito o módulo (por ejemplo: lecturas; equipos; planes/OT; neumáticos; viaje alta/cierre; combustible/gastos/caja; maestros/legacy; cuenta corriente; recibos; facturación; administración/importaciones/reportes). Cada uno con pruebas y documentación de capacidades actualizadas.
5. **Fase 9:** PR de proactividad/briefing ampliado y automatizaciones.
6. **Fase 10:** PR del job de cobertura en CI y cierre de deuda restante.

No mezclar refactors arquitectónicos amplios con features ni abrir varios PR que toquen los mismos contextos en paralelo.
