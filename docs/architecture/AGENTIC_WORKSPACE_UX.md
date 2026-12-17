# Centro de Operaciones IA — diseño de experiencia

> **Estado:** diseño de producto y UX; no implementa ni modifica la interfaz.  
> **Fecha:** 17 de diciembre de 2026.  
> **Base auditada:** `main` @ `0244d6da` / `0244d6da` (ver `AGENTIC_SYSTEM_AUDIT.md`).  
> **Relacionados:** [`VISION.md`](../../VISION.md), [`AGENTIC_ARCHITECTURE.md`](AGENTIC_ARCHITECTURE.md), [`AGENTIC_ROADMAP.md`](AGENTIC_ROADMAP.md).

## 1. Estado actual verificado

El sistema ya cuenta con una base aprovechable, pero **todavía no tiene un Centro de Operaciones IA de pantalla completa**:

- **Asistente flotante global:** `ApplicationShell.vue` monta `LazyChatWidget.vue`, que carga `ChatWidget.vue`. Se abre desde un botón flotante (`ChatLauncher.vue`) en cualquier pantalla; también se muestra como panel maximizable dentro del viewport, no como espacio de trabajo completo.
- **Historial y persistencia:** `ChatWidget.vue` guarda el id de conversación en `localStorage` (`mantenimiento.chatbot.conv`), recupera hasta 50 mensajes con `/mantenimiento/chatbot/historial` y muestra los últimos 10. Las tablas `conversaciones` y `mensajes` ya persisten la conversación.
- **Entrada de texto y voz:** existe compositor de texto y `ChatVoiceButton.vue` con Web Speech API (`es-AR`) que envía la transcripción como mensaje. No hay adjuntos, fotos ni documentos en el compositor del chat.
- **Confirmaciones:** `ChatToolConfirm.vue` muestra nombre y argumentos JSON crudos y emite confirmar/cancelar; el widget postea `toolCalls` a `/mantenimiento/chatbot/mensajes`. No hay vista previa estructurada, borradores persistentes, vencimiento ni confirmación ligada a una propuesta del servidor (ver riesgo P0 en `AGENTIC_SYSTEM_AUDIT.md`).
- **Streaming:** existen endpoint SSE (`/mantenimiento/chatbot/mensajes/stream`), `chatSse.js` y tests del parser; el widget principal usa el endpoint JSON `/mensajes`. Hay que unificar el modo de transporte al evolucionar.
- **Briefing proactivo:** `ChatWidget` consulta `/mantenimiento/chatbot/briefing` y muestra hasta 3 ítems, contadores y sugerencias rápidas (`GetProactiveAssistantBriefing`). Es un buen antecedente del panel proactivo.
- **Rutas y menú IA:** existen las rutas `/mantenimiento/chatbot` (`Chatbot::index`, `page: 'chatbot'`), pero **no hay componente de página `chatbot` registrado en el perfil base de Vue**: `main.js` cae al dashboard cuando la clave no existe. El portal `/inicio` muestra el módulo «Inteligencia Artificial» en `FUTURE_MODULES` pero `GetPlatformModuleCatalog` no lo habilita (queda como «Próximamente» sin landing). El acceso real hoy es el widget flotante y los endpoints de API.
- **Auditoría:** `ChatAuditPage.vue` forma parte de la administración (`Usuarios → Historial del chatbot` y secciones de Superadmin), consume `/mantenimiento/chatbot/auditoria` y es solo lectura.
- **Guías de uso:** existen 4 guías estáticas (3 de Viajes y 1 de Medición/QR) expuestas por tools de lectura.

Conclusión: **no se debe crear un segundo chatbot**. El Centro de Operaciones IA debe evolucionar el widget, la persistencia y los endpoints actuales hacia una pantalla completa con contexto, artefactos y operaciones persistentes.

## 2. Principio rector

La pantalla principal del agente debe ser un **espacio de trabajo**, no un chat ampliado. El usuario debe poder:

1. conversar o dictar una instrucción;
2. ver y corregir la propuesta antes de ejecutar;
3. recuperar borradores, pendientes y conversaciones;
4. visualizar resultados ricos (tablas, gráficos, mapas, documentos);
5. navegar a registros relacionados respetando permisos;
6. mantener el asistente flotante como acceso rápido desde cualquier pantalla.

El Centro de Operaciones IA debe convivir con la interfaz tradicional: no reemplaza el portal `/inicio` ni los módulos; se convierte en el punto de trabajo diario y ofrece siempre camino de vuelta al portal y a los registros.

## 3. Estructura de la pantalla completa

### 3.1 Disposición general (escritorio)

```text
┌─────────────────────────────────────────────────────────────────────────────┐
│ Cabecera: marca · nombre del espacio · selector de contexto · usuario        │
├───────────────┬───────────────────────────────────┬─────────────────────────┤
│ Barra lateral │ Conversación activa + composer    │ Panel de contexto        │
│ (conversaciones,│                                 │ (operaciones pendientes, │
│ fijadas,      │  Mensajes / propuestas /          │ borradores, actividad,   │
│ pendientes,   │  vistas previas / artefactos      │ registros relacionados,  │
│ borradores,   │                                   │ alertas sugeridas)       │
│ automatizaciones)│  ┌─────────────────────────────┐ │                         │
│               │  │ Composer multimodal          │ │                         │
│               │  └─────────────────────────────┘ │                         │
└───────────────┴───────────────────────────────────┴─────────────────────────┘
```

- **Cabecera:** retorno visible a `/inicio`, nombre del espacio, indicador de empresa/sucursal/contexto de pantalla actual (sin datos sensibles innecesarios), selector de conversación y estado de conexión/IA.
- **Barra lateral:**
  - Nueva conversación.
  - Conversaciones recientes con búsqueda y agrupación por fecha.
  - Conversaciones fijadas.
  - **Pendientes** (operaciones que esperan datos, aclaración o confirmación).
  - **Borradores** recuperables (viaje, lectura, OT, compra/venta de cuenta corriente, etc.).
  - **Automatizaciones** y alertas recientes con enlace a `/automatizaciones` si el usuario tiene permiso.
  - Estado de habilitación de IA por empresa.
- **Centro (conversación):**
  - hilo de mensajes con roles claros (usuario/asistente/sistema/tool resumido);
  - tarjetas de herramientas y resultados plegables;
  - vistas previas estructuradas antes de confirmar;
  - estados de carga, streaming, error y reintento;
  - adjuntos y miniaturas con estado de carga/análisis;
  - enlaces autorizados a registros y documentos.
- **Panel derecho de contexto (plegable):**
  - contexto activo: pantalla/registro desde donde se abrió el asistente;
  - **operaciones pendientes** con estado y vencimiento;
  - **borradores** con último cambio y acción «retomar»;
  - **actividad reciente** del usuario/empresa relacionada;
  - **alertas y acciones sugeridas** (proactividad);
  - **registros relacionados** (equipo, OT, viaje, cliente, comprobante, lectura);
  - **automatizaciones** relevantes y estado de los últimos envíos, solo lectura.
- **Composer multimodal:**
  - campo de texto con envío por Enter/Shift+Enter;
  - botón de voz con transcripción visible y editable antes de enviar;
  - botón de adjunto (foto, PDF, CSV/XLSX, documento) con validación de tipo/tamaño y finalidad;
  - chips de contexto («equipo AB589ZB», «viaje #15», «pantalla: ficha de equipo»);
  - acciones rápidas contextuales (no genéricas) según permisos;
  - indicador de que una acción requiere confirmación.

### 3.2 Móvil y tableta

- La conversación ocupa la pantalla; la barra lateral y el panel de contexto se abren como cajones (drawer) o pestañas.
- El composer queda fijo al pie respetando áreas seguras y teclado virtual.
- Las vistas previas y confirmaciones se presentan como hojas modales de pantalla completa con resumen claro y acción principal.
- La voz y la cámara/foto son accesos prioritarios en móvil, reutilizando los patrones táctiles existentes (`min-h-10`, botones táctiles, tema claro/oscuro).
- El retorno al portal `/inicio` y a la pantalla de origen es visible en todo momento.

## 4. Contenidos y componentes requeridos

| Bloque | Descripción | Origen de datos | Reutilización |
|---|---|---|---|
| Conversaciones e historial | Listado, búsqueda, recuperación, fijado, renombrar/eliminar según política | `conversaciones`, `mensajes`; endpoints actuales a ampliar | `ChatWidget`, nueva página `chatbot` registrada en perfil |
| Entrada de texto | Mensaje libre con envío y streaming | `/mensajes` o `/mensajes/stream` | Compositor actual + SSE unificado |
| Entrada por voz | Transcripción editable antes de enviar | Web Speech API | `ChatVoiceButton.vue` |
| Adjuntos y fotografías | Subida privada, vista previa, análisis IA, vínculo a operación | Almacenamiento privado existente + puertos de análisis | Adaptar subida de evidencias/adjuntos |
| Documentos | PDF/CSV/XLSX, importaciones y guías | Importaciones, adjuntos privados, PDF existentes | Visor y descarga autorizada |
| Operaciones pendientes | Lista de propuestas que esperan aclaración/datos/confirmación | Nuevas tablas/endpoints de pendientes (Fase 1-2) | `ChatToolConfirm` evolucionado |
| Borradores recuperables | Tarjetas con estado, datos faltantes y acción retomar/descartar | Nuevas tablas/endpoints de borradores | Formularios dinámicos y vistas existentes |
| Confirmaciones | Vista previa estructurada, consecuencias, confirmar/cancelar | Confirmación persistida en servidor | Sustituye el `ChatToolConfirm` de argumentos crudos |
| Formularios dinámicos | Campos faltantes o correcciones sin salir del chat | Esquema de la capacidad + DTO | Componentes de formulario y validación del repo |
| Tablas | Resultados de listados, comparaciones y movimientos | Resultados estructurados | Tablas y estilos existentes |
| Gráficos | Tendencias, comparaciones, composición de costos | Resultados estructurados / read models | Librerías ya usadas en frontend (sin dependencias nuevas) |
| Mapas | Ubicación de equipos/telemetría cuando aplique | Telemetría existente | `FleetTelemetryMap.vue` / Leaflet |
| Documentos generados | PDF de OT, viaje, liquidación, recibo, comprobante | Generadores de PDF existentes | Servir por controlador autorizado y vista previa |
| Alertas | Críticas, advertencias, informativas; enlaces autorizados | Notificaciones / briefing existente | `GetProactiveAssistantBriefing`, centro de notificaciones |
| Acciones sugeridas | Próximos pasos contextuales, no genéricos | Respuesta de capacidad / briefing | Chips de acciones rápidas existentes |
| Actividad reciente | Últimos cambios/operaciones propias y relacionadas | Auditoría/notificaciones/read models | Panel nuevo con permisos |
| Automatizaciones | Estado de procesos programados y entregas | `GetAutomationOverview` | Pantalla `/automatizaciones` y resumen en panel |
| Accesos a registros relacionados | Equipo, OT, viaje, lectura, cliente, comprobante, neumático | `links` construidos por backend | `ChatbotEntityLinkBuilder` y `AssistantLinkGuard` |

## 5. Navegación y convivencia con la interfaz tradicional

- **Punto de entrada:** `/inicio` sigue siendo el portal autenticado. El módulo «Inteligencia Artificial» debe figurar en el catálogo cuando la empresa tenga IA habilitada y el usuario `chatbot.usar`, con landing al Centro de Operaciones IA (hoy figura «Próximamente» y la ruta `mantenimiento/chatbot` no tiene página registrada).
- **Asistente flotante:** permanece en todas las pantallas como acceso rápido y contextual; al abrirse desde una pantalla envía el contexto de esa pantalla al agente. Permite «Abrir en pantalla completa» conservando conversación y contexto.
- **Centro de Operaciones IA:** ruta de pantalla completa (por ejemplo `/mantenimiento/chatbot`, con página registrada y navegación activa). Debe ofrecer retorno visible a `/inicio`.
- **Interfaz tradicional:** todas las pantallas existentes siguen accesibles; el agente enlaza solo a rutas existentes y autorizadas (el guardián de links ya implementado debe conservarse).
- **Sin navegación por clics simulados:** las acciones del agente se ejecutan por casos de uso; los enlaces llevan al usuario a la pantalla tradicional para revisar o completar.
- **Contexto de pantalla:** el shell y cada página exponen un contexto compacto (ruta, entidad activa, filtros relevantes) que el widget y el centro envían al abrir o continuar una conversación.
- **Actualización tras operación:** después de confirmar una operación, el resultado incluye eventos de refresco para la pantalla activa y los registros relacionados. Si el usuario está en el Centro, se actualizan las tarjetas de contexto; si está en una pantalla tradicional con el widget, la pantalla se refresca o invalida sus datos.

## 6. Flujos funcionales obligatorios

Los siguientes flujos definen el comportamiento esperado del espacio de trabajo. No se implementan en esta entrega; se usarán como criterios de aceptación de las fases 4 a 8.

### 6.1 Registro de kilometraje

**Usuario:** «Registrá 189234 km al camión AB589ZB.»

1. El orquestador interpreta intención de registro de lectura y resuelve `AB589ZB` contra equipos de la empresa y sucursales del actor usando el resolvedor de entidades.
2. Si hay una coincidencia exacta única, carga la última lectura y los datos del equipo (tipo, controla km/horas, sucursal).
3. Valida la lectura con las reglas del dominio existentes (`RegisterReadingHandler`, `OdometroSinMillon`, `SaltoKilometrico`, no retrocesos sin permiso/motivo). Si el valor es sospechoso, explica el motivo y pide corrección.
4. Arma una **vista previa estructurada**: equipo, patente, fecha, kilometraje nuevo, lectura anterior, diferencia, sucursal, impacto en planes preventivos si corresponde.
5. Crea una confirmación persistida; muestra «Confirmar registro» y «Cancelar».
6. Al confirmar, ejecuta el caso de uso existente `RegisterReadingHandler` con origen manual, en transacción, con permiso `lecturas.cargar`, empresa/sucursal y auditoría. Revalida que el equipo y la lectura sigan siendo válidos.
7. Presenta el resultado con enlace a la ficha del equipo (`/mantenimiento/equipos/{id}`), al historial/control de lecturas y la indicación de planes afectados. Dispara refresco de la pantalla activa.
8. Si no hay coincidencia inequívoca (sin resultados, varios equipos o sugerencias parciales), **no** ejecuta ni propone argumentos inventados: muestra opciones y pide elegir.

### 6.2 Registro de mantenimiento

**Usuario:** «Registrá $1.231.313 de cambio de bomba hidráulica.»

1. El agente identifica que falta el equipo y pregunta «¿Sobre qué equipo fue?» mostrando búsqueda por código/patente con sugerencias; si el usuario venía de la ficha de un equipo, puede proponerlo como opción explícita para confirmar.
2. Con el equipo resuelto, consulta el contexto de mantenimiento: tipos de servicio, planes asociados y órdenes abiertas para el equipo, y si existe una orden correctiva abierta o un trabajo reciente compatible.
3. Determina los datos que exige el circuito de mantenimiento (por ejemplo fecha del servicio, trabajo realizado, kilometraje/horómetro si el tipo controla km/horas, costo y concepto, repuestos/evidencia si aplican) usando las reglas del caso de uso existente; pide solo los faltantes en formulario dinámico o conversación.
4. Si detecta posible duplicado (orden abierta del mismo equipo/servicio o trabajo similar reciente), lo muestra y permite continuar con otro registro, asociar/actualizar la orden existente si el caso de uso lo permite, o cancelar. No crea automáticamente una duplicada.
5. Prepara una vista previa según el circuito real:
   - alta de trabajo correctivo ya realizado (`CorrectiveWorkOrders::create`), o
   - cierre de OT correctiva existente, o
   - cierre de OT preventiva si corresponde,
   mostrando equipo, fecha, trabajo, costos por concepto, lectura que se generará y advertencias.
6. Pide confirmación explícita con riesgo alto. Al confirmar, ejecuta el caso de uso extraído/refactorizado correspondiente (hoy parte de la lógica vive en el controlador; ver Fase 5 y deuda en el audit) registrando costos, lectura asociada, adjunto si se aportó y auditoría en una transacción.
7. Devuelve número de OT, resumen de costos, lectura registrada y enlaces a la OT y al equipo; refresca la ficha y la bandeja de órdenes.

### 6.3 Creación de viaje

**Usuario:** «Creá un viaje desde Garuhapé hasta São Paulo.»

1. El agente detecta intención de alta de viaje operativo y reutiliza el caso de uso `CreateTrip` (no inventa un circuito paralelo).
2. Pide los datos obligatorios que faltan según el caso de uso y el dominio:
   - empresa/sucursal si el actor tiene varias;
   - tractor y semirremolques (resueltos por patente/código, validando relación temporal y disponibilidad);
   - chofer(es) activos y porcentaje de liquidación cuando corresponda;
   - fecha real de salida y odómetro de salida;
   - tramos con origen, destino, cliente y fletes de facturación/liquidación cuando correspondan;
   - moneda y cotización si el tramo usa moneda extranjera.
   Las localidades se resuelven contra el catálogo geográfico existente (Garuhapé, São Paulo u otra coincidencia) y se piden aclaraciones si hay varias.
3. Mantiene un **borrador persistente** que el usuario puede completar por conversación o mediante formulario dinámico prellenado; el borrador se puede recuperar después.
4. Valida con las mismas reglas del dominio (conflictos de ocupación de unidad/chofer, monedas y cotizaciones, fletes obligatorios, coherencia de fechas/odómetro) antes de mostrar la vista previa. Si el caso de uso actual exige todos los datos al crear, el borrador y la vista previa se construyen con validaciones de dominio reutilizadas.
5. Presenta una vista previa completa: viaje, tractor/acoplados, choferes, tramos, origen/destino, clientes, fletes, monedas/cotizaciones, odómetro de salida y advertencias.
6. Confirma con `CreateTrip` mediante confirmación persistida e idempotente; devuelve el viaje creado (estado en curso/planificado según el caso de uso) y enlaces a ficha, listado y PDF.
7. Si el usuario cancela o falta un dato obligatorio, conserva el borrador y no crea nada.

### 6.4 Consulta gerencial

**Usuario:** «Comparame la rentabilidad de los camiones de noviembre y diciembre.»

1. El agente interpreta intención analítica y selecciona capacidades de lectura de Viajes/Gerencial/Reportes autorizadas por los permisos del actor (`viajes.ver`, `viajes.economico.ver`, `gerencial.flota.ver`, `reportes.ver` según corresponda).
2. Verifica el rango de fechas (noviembre y diciembre del año en curso o el que el usuario indique) y el alcance empresa/sucursal.
3. Consulta los read models/casos de uso determinísticos existentes (por ejemplo `GetClosedTripResults`, `GetTripsResultWithMaintenance`, `TripProfitability`, `GetTableroFlota`). El modelo **no** calcula márgenes ni compara importes por su cuenta.
4. Devuelve resultados estructurados con tabla comparativa y datos para gráfico (ingresos, costos, margen por unidad, mantenimiento si aplica, cantidad de viajes y cobertura).
5. Si faltan datos mínimos (sin viajes cerrados en el período, costos sin conversión, clientes incompletos, moneda sin cotización), lo informa explícitamente como «sin datos suficientes» o con la advertencia correspondiente; no inventa métricas.
6. Presenta el resultado en el panel central con tabla y gráfico, y ofrece acciones de solo lectura: cambiar período, filtrar por unidad, exportar el reporte existente o abrir el tablero relacionado. No escribe datos.

### 6.5 Operación compuesta

**Usuario:** «Revisá los equipos con mantenimiento vencido y preparame las órdenes de trabajo correspondientes.»

1. El agente usa la capacidad de lectura existente de planes vencidos (`listar_equipos_por_estado_plan` o equivalente) con el alcance autorizado.
2. Para cada equipo candidato verifica si ya existe una orden abierta o un aviso ya convertido, usando los casos de uso/read models de WorkOrders y PreventiveMaintenance, para evitar duplicados.
3. Construye una **propuesta compuesta**: lista de equipos con plan vencido, servicio, vencimiento, advertencias, si ya tiene OT abierta y qué acción propone (generar OT individual o agrupar si el circuito lo permite).
4. Muestra la propuesta en una tabla accionable con selección por ítem y resumen de impacto; no crea órdenes todavía.
5. Pide confirmación de la selección (o confirmación por lote claramente delimitada). Cada ítem se ejecuta con el caso de uso existente `GeneratePreventiveOrderFromNotice`, idempotente, con su propia confirmación/resultado; si un ítem falla, informa el error sin ocultar los demás resultados.
6. Devuelve las OT creadas con número y enlace, los equipos omitidos con motivo y las advertencias; actualiza las pantallas relacionadas. El usuario puede revisar las OT antes de iniciar el trabajo.

## 7. Proactividad y alertas en el espacio

- **Briefing al abrir:** tarjeta superior o lateral con cabeza de resumen (crítica/advertencia/informativa), hasta 3 ítems y contador de restantes, con enlaces autorizados. Reutiliza `GetProactiveAssistantBriefing`.
- **Alertas contextuales:** si el usuario está en una ficha, mostrar solo alertas relacionadas con esa entidad y con acción sugerida.
- **Sugerencias accionables:** chips que corresponden a capacidades reales disponibles; si un permiso falta, no se muestra la acción.
- **Centro de pendientes:** borradores y confirmaciones vencidas o próximas a vencer deben ser visibles; el usuario puede retomar, descartar o posponer.
- **Sin ruido:** no repetir alertas ya reconocidas; no interrumpir con modales no solicitados; la proactividad vive en el panel y en el briefing.

## 8. Accesibilidad, lenguaje y confianza

- **Lenguaje humano:** mensajes en español rioplatense, sin nombres internos de tablas, herramientas o códigos de error. Los datos técnicos quedan en detalles expandibles o auditoría.
- **Transparencia:** distinguir claramente «propuesta», «confirmado», «ejecutado correctamente», «no ejecutado» y «requiere tu decisión».
- **Prevención de errores:** deshabilitar doble envío; mostrar vencimiento de la confirmación; destacar acciones irreversibles o de alto impacto; pedir motivo cuando la regla lo exige.
- **Accesibilidad:** navegación por teclado, focus visible, roles ARIA (`log`, `dialog`, `status`, `alert`), contraste compatible con temas claro/oscuro existentes, textos alternativos en adjuntos y estados no dependientes solo del color.
- **Responsive:** verificar escritorio y móvil en staging `fasa_189` con evidencia antes de afirmar aceptación visual.
- **Rendimiento:** carga diferida del Centro (como ya hace `LazyChatWidget`), paginación de historial, streaming cancelable y límites de tamaño de adjuntos.

## 9. Evolución desde el widget actual

1. **Registrar la página `chatbot`** en el perfil base y resolver el landing del módulo IA cuando corresponda; mantener el widget flotante como acceso rápido.
2. **Unificar transporte** (JSON/SSE) y hacer que el widget y el centro compartan un cliente de conversación.
3. **Reemplazar la confirmación de argumentos crudos** por vista previa estructurada y confirmación persistida en servidor (Fase 1 + 2). Mientras exista la actual, no habilitar herramientas de escritura.
4. **Agregar contexto de pantalla** al abrir el widget y exponer eventos de refresco.
5. **Incorporar borradores, pendientes y panel de contexto**; persistencia y recuperación.
6. **Sumar adjuntos, voz mejorada y documentos** con revisión humana.
7. **Registrar pantalla completa** en el perfil y convertirla progresivamente en el centro de trabajo diario, manteniendo `/inicio` como portal.

## 10. Fuera de alcance de este documento

No se modifica ninguna vista, componente, ruta, CSS, bundle ni migración en esta entrega. Este documento fija el diseño objetivo y los criterios para las fases 3 y siguientes de `AGENTIC_ROADMAP.md`.
