# Bitácora — Chatbot como guía de uso: primera entrega Viajes (issue #175)

**Fecha:** 16/12/2026
**Rama:** `feat/chatbot-guia-viajes`
**Alcance:** guía operativa de Viajes para crear un viaje, cargar tramos/datos y finalizarlo. La IA no crea ni modifica nada: sólo explica pasos, datos, estados previos y bloqueos, y ofrece un enlace autorizado cuando corresponde.

**Decisión de diseño (16/12/2026, Oscar):** el chatbot es **IA-first**. El modelo interpreta la pregunta, consulta el índice de guías y elige qué guía corresponde. El backend **no** decide la intención con aliases, anchors, puntajes ni umbrales. El backend sí controla permisos, disponibilidad del módulo y armado del link: la IA nunca construye URLs ni recibe el link de una pantalla que el actor no puede usar.

**Corrección 3 (16/12/2026) — hallazgos de la prueba con el modelo real en staging:**

1. **Mensajes `tool` huérfanos al rearmar el historial.** El `assistant` con `tool_calls`
   del turno se armaba sólo en memoria y no se persistía, mientras los mensajes `tool` sí
   quedaban guardados; en el turno siguiente el proveedor rechazaba el `tool` sin su
   `assistant` (`tool result's tool id ... not found`). `ProcessMessageHandler::toProviderMessages`
   reconstruye ahora, por cada tramo de mensajes `tool` consecutivos, un único mensaje
   `assistant` con `tool_calls` (`id`, nombre y argumentos tomados de la metadata persistida
   en cada `tool`). Si un `tool` no tiene id, genera uno estable y usa el mismo en ambos.
   Cubre también el historial cortado que empieza con `tool` y los `tool` guardados por los
   atajos determinísticos (`finishDeterministic`). Sin migraciones.
2. **La IA podía escribir URLs que ninguna tool devolvió.** Se agregó el guardián puro
   `app/Application/Chatbot/Support/AssistantLinkGuard.php`: recibe el texto final y las URLs
   permitidas (todas las strings URL dentro de `links`, a cualquier profundidad, en los
   resultados de tools del historial cargado más los del turno), deja intactos los links
   Markdown y URLs sueltas con coincidencia exacta, degrada a texto un link Markdown con URL
   no permitida y elimina las URLs sueltas no permitidas. Se aplica antes de persistir
   `Message::assistant(...)` en el flujo principal, en `executeConfirmedToolCalls` y en los
   atajos determinísticos (`finishDeterministic`). Como el streaming ya mostró los chunks,
   `StreamingResponse::sendFinal` y `Chatbot::sendMessageStream` emiten `event: final` con
   el contenido saneado antes de `done`, y `ChatWidget.vue` reemplaza el texto en curso por
   ese contenido (lógica en `chatSse.js`, con test Vitest). El build de `assets/dashboard`
   se regeneró.
3. **El modelo forzaba una guía de Viajes cuando no correspondía** (por ejemplo "¿dónde
   registro los km del camión?" o "¿cómo hago una nota de crédito?"). Se ajustó el
   `SYSTEM_PROMPT` (sección GUÍAS DE USO): elegir una guía sólo si su `when_to_use` describe
   lo que el usuario quiere hacer; si ninguna corresponde, decir que todavía no hay guía para
   eso sin ofrecer otras guías ni links. Se separó `forbidden`/`available=false` (sugerir
   pedir acceso) de `not_found` (decir que no hay guía, sin sugerir acceso). Se aclaró
   `whenToUse` de `viajes.finalizar` (no es para registrar lecturas de km u horas fuera del
   cierre de un viaje) y de `viajes.cargar_datos` (los haberes del viaje no son comprobantes
   de facturación como notas de crédito o facturas).

---

## 1. Diseño

### 1.1 Capas

```text
Presentation  -> Controller HTTP del chat (sin cambios de contrato)
Infrastructure -> StaticUsageGuideCatalog + TripsUsageGuides
                  SiteUrlUsageGuideLinkBuilder
                  ListUsageGuidesTool y GetUsageGuideTool, registradas en
                  StaticToolRegistry y ToolExecutor
Application   -> UsageGuide (DTO), UsageGuideCatalog, UsageGuideLinkBuilder,
                  UsageGuideAccess, ListUsageGuides y GetUsageGuide
Domain        -> ToolDefinition / ToolHandler existentes (sin cambios de reglas)
```

`ListUsageGuides` y `GetUsageGuide` no reciben puertos de escritura ni acceso a base de
datos: sólo leen el catálogo de guías, consultan la disponibilidad de módulos con
`GetPlatformModuleCatalog` (a través de `UsageGuideAccess`) y, al devolver una guía
permitida, construyen el link con `site_url()`. No modifican viajes ni datos.

### 1.2 Catálogo y extensión por módulo

- `App\Application\Chatbot\Guide\UsageGuide` contiene `key`, `module`, `title`,
  `whenToUse`, `summary`, `steps`, `requiredData`, `preconditions`, `commonBlocks`,
  `menuPath`, `routePath`, `routeLabel`, `permission` y `relatedKeys`; agrega
  `actionPermission` opcional para cuando la pantalla destino tiene un filtro distinto
  del permiso de la acción. No hay campos de matching (`aliases`, `anchors`,
  `actionTerms`).
- `whenToUse` es una o dos frases en lenguaje natural escritas para el modelo: para qué
  sirve la guía y en qué se diferencia de las parecidas (crear un viaje nuevo vs. cargar
  datos a uno que ya existe).
- `UsageGuideCatalog` devuelve todas las guías. `StaticUsageGuideCatalog` arma la lista
  con proveedores `UsageGuideProvider`; el primero es `TripsUsageGuides`.
- `UsageGuideLinkBuilder` traduce `routePath` a URL absoluta. `SiteUrlUsageGuideLinkBuilder`
  usa `site_url()` igual que `ChatbotEntityLinkBuilder`; no hay dominios fijos en código ni
  tests.

**Cómo sumar otro módulo sin tocar el núcleo del chat:**

1. Crear una clase en `app/Infrastructure/Chatbot/Guides/` que implemente
   `UsageGuideProvider` y devuelva sus `UsageGuide` (por ejemplo `WorkOrdersUsageGuides`).
2. Registrar el proveedor en el constructor de `StaticUsageGuideCatalog`, en la lista
   `$providers` (el núcleo del chat, los casos de uso y las tools no cambian).
3. Cada guía se describe con contenido verificado contra el código real (pasos, datos,
   estado previo, bloqueos y textos de pantalla) y un `whenToUse` claro que le indique al
   modelo cuándo usarla y en qué se diferencia de las guías parecidas. No hay aliases,
   anchors, listas de verbos, puntajes ni umbrales: la comprensión del lenguaje la resuelve
   el modelo, no una tabla en backend.
4. Cada guía debe apuntar a una ruta GET existente y declarar exactamente el permiso del
   filtro de esa ruta. El test `UsageGuideRouteConsistencyTest` valida ambos valores,
   `whenToUse` no vacío y el resto del contenido mínimo.
5. Si la acción exige un permiso adicional distinto del filtro de la pantalla, declararlo en
   `actionPermission` (como en Viajes para cargar datos/finalizar).

### 1.3 Índice, consulta y permisos

Dos tools de solo lectura (`ToolDefinition::read`, permiso `chatbot.usar`):

1. **`listar_guias_de_uso`** (`ListUsageGuidesTool` → `ListUsageGuides`), parámetro opcional
   `module`. Devuelve el índice de guías:

   ```php
   ['guides' => [
       ['key', 'module', 'title', 'when_to_use', 'available'],
       ...
   ]]
   ```

   `available` es `true` sólo si el módulo está disponible para el actor en
   `GetPlatformModuleCatalog`, tiene el permiso de pantalla (`permission`) y el de acción
   (`actionPermission` o `permission`). El índice nunca trae pasos ni links. Sirve para que
   el modelo elija la guía según `when_to_use` y el contexto de la conversación.

2. **`consultar_guia_de_uso`** (`GetUsageGuideTool` → `GetUsageGuide`), parámetro obligatorio
   `guide_key`. Devuelve:
   - `status: found` + la guía completa (`guide`) + `links.guide` si el actor puede usarla;
   - `status: forbidden` + `title` + mensaje "existe, pero tu usuario no tiene permiso;
     pedí acceso a un administrador", sin pasos ni link;
   - `status: not_found` si la clave no existe o está vacía, sin inventar nada.

Control de acceso antes de devolver `found`:

1. El módulo debe estar `available` en `GetPlatformModuleCatalog` (Viajes no está disponible
   para Superadministrador global; requiere empresa, no superadmin y `viajes.ver` o
   `viajes.maestros.ver`).
2. El actor debe tener `permission` (permiso de la pantalla destino / ruta).
3. El actor debe tener `actionPermission` si está definido (`viajes.operar` para cargar datos
   y para finalizar).

Un actor con `viajes.ver` y sin `viajes.operar` obtiene `available=false` en las tres guías y
`forbidden` al consultarlas; un actor sin permisos de viajes o Superadministrador también,
siempre sin link.

### 1.4 Tool y prompt

- Tools `listar_guias_de_uso` y `consultar_guia_de_uso` (`ToolDefinition::read`, permiso
  `chatbot.usar`), registradas en `StaticToolRegistry` y cableadas en `ToolExecutor`.
- `ProcessMessageHandler::SYSTEM_PROMPT` amplía ALCANCE a "Uso del sistema y navegación" y
  Viajes, y reemplaza la sección GUÍAS DE USO por reglas que dejan la decisión al modelo:
  consultar primero el índice, elegir según `when_to_use` y el contexto, preguntar si hay
  más de una guía posible, no inventar pasos si ninguna corresponde, decir
  `available=false`/`forbidden`/`not_found` y sugerir pedir acceso, y con `found` explicar
  los pasos con las palabras del asistente mostrando el link como
  `[route_label](URL de links.guide)`. Nunca afirmar el estado de un viaje puntual sin datos
  de una tool; las guías no crean ni modifican nada.
- El widget ya renderiza links Markdown seguros; no se tocó frontend.

---

## 2. Fuentes en código

### 2.1 `viajes.crear` — Crear un viaje

Ruta: `GET viajes/operativos/nuevo` (`app/Config/Routes.php:43`, filtro `viajes.operar`).
Alta: `POST viajes/operativos` (`app/Config/Routes.php:47`).
Guía: `app/Infrastructure/Chatbot/Guides/TripsUsageGuides.php:35-81`.

| Contenido de la guía | Fuente |
|---|---|
| Entrada por Viajes → Operación → Viajes operativos y botón «Nuevo viaje» | `frontend/src/ui/navigationGroups.js:7`; `frontend/src/components/AppSidebar.vue:31-44`; `frontend/src/pages/operations/TripOperationsIndexPage.vue:73-76`; `app/Presentation/AppShellPayload.php:38-46` |
| Descripción del alta: viaje aprobado, al guardar En curso | `frontend/src/pages/operations/TripOperationsCreatePage.vue:252`; `app/Application/Trips/CreateTrip.php:102-112`; `app/Controllers/OperationalTrips.php:199-201` |
| Paso 2: tractor/camión, semirremolques, sucursal y autocompletado | `frontend/src/pages/operations/TripOperationsCreatePage.vue:259-275`; `:170-186`; `:279-300` |
| Paso 3: fecha real de salida y odómetro real de salida | `frontend/src/pages/operations/TripOperationsCreatePage.vue:303-311`; `:120-125`; `app/Application/Trips/CreateTripCommand.php:38-39` |
| Paso 4: choferes y % de liquidación | `frontend/src/pages/operations/TripOperationsCreatePage.vue:314-333`; `app/Application/Trips/CreateTripCommand.php:41-44`; `:128-152` |
| Paso 5: tramos, campos y fletes opcionales | `frontend/src/pages/operations/TripOperationsCreatePage.vue:341-378`; `app/Application/Trips/CreateTripCommand.php:46-49`; `app/Application/Trips/AddTripLegCommand.php:58-77` |
| Paso 6: observaciones, «Iniciar viaje» y confirmación | `frontend/src/pages/operations/TripOperationsCreatePage.vue:335-338`; `:380-383`; `app/Controllers/OperationalTrips.php:193-205` |
| Precondición: tractor no acoplado / semirremolque válido | `app/Application/Trips/CreateTrip.php:41-60` |
| Precondición: chofer activo, cliente/monedas/localidades disponibles | `app/Application/Trips/CreateTrip.php:62-69`; `:169-194`; `app/Application/Trips/AddTripLegCommand.php:131-165` |
| Precondición: sin conflicto de ocupación | `app/Application/Trips/CreateTrip.php:71-80` |
| Bloqueo «Elegí otra unidad, otro chofer u otra fecha.» | `app/Application/Trips/CreateTrip.php:78-80` |
| Bloqueo «Asigná al menos un chofer al viaje.» | `app/Application/Trips/CreateTripCommand.php:42-44` |
| Bloqueo «Agregá al menos un tramo con origen, destino, cliente y fletes.» | `app/Application/Trips/CreateTripCommand.php:47-49` |
| Bloqueo «Ingresá el odómetro real de salida.» | `app/Application/Trips/CreateTripCommand.php:39`; `:110-121` |
| Bloqueo acoplado como tractor / equipo no semirremolque | `app/Application/Trips/CreateTrip.php:44-46`; `:55-57` |
| Bloqueo cliente inexistente o inactivo | `app/Application/Trips/CreateTrip.php:172-174` |
| Bloqueo «No tenés permiso para iniciar viajes.» | `app/Application/Trips/CreateTrip.php:147-149` |

### 2.2 `viajes.cargar_datos` — Cargar tramos y datos a un viaje

Link al listado: `GET viajes/operativos` (`app/Config/Routes.php:42`, filtro `viajes.ver`).
Acciones: `POST` de tramos/combustible/gastos/caja/haberes/diario
(`app/Config/Routes.php:57-89`), todas con filtro `viajes.operar`.
Guía: `app/Infrastructure/Chatbot/Guides/TripsUsageGuides.php:83-132`.

| Contenido de la guía | Fuente |
|---|---|
| Entrada al listado de viajes operativos | `frontend/src/pages/operations/TripOperationsIndexPage.vue:73-82`; `app/Presentation/AppShellPayload.php:44-46` |
| Paso 2: sección Tramos, campos, fletes opcionales y «Agregar tramo» | `frontend/src/pages/operations/TripOperationsDetailPage.vue:1272-1410`; `:1381-1409`; `app/Application/Trips/AddTripLeg.php:62-79`; `app/Application/Trips/AddTripLegCommand.php:58-77` |
| Paso 3: editar tramo («Editar» / «Guardar tramo») y fletes obligatorios al cerrar | `frontend/src/pages/operations/TripOperationsDetailPage.vue:1362`; `:1840`; `app/Application/Trips/FinishTrip.php:44-50` |
| Paso 4: «Cargar combustible», campos y «Guardar combustible»; importe vacío → «Combustible sin precio» | `frontend/src/pages/operations/TripOperationsDetailPage.vue:1167-1170`; `:1856-1877`; `:1632-1635`; `:1619`; `app/Controllers/OperationalTrips.php:437-457` |
| Paso 5: «Cargar gasto», campos y «Guardar gasto» | `frontend/src/pages/operations/TripOperationsDetailPage.vue:1175-1178`; `:1879-1902`; `app/Controllers/OperationalTrips.php:583-609` |
| Paso 6: «Cargar haber», campos y «Guardar haber» | `frontend/src/pages/operations/TripOperationsDetailPage.vue:1179-1182`; `:1904-1925`; `app/Controllers/OperationalTrips.php:634-652` |
| Paso 7: «Diario de bordo», etapa, franquicia 48 h y cálculo automático | `frontend/src/pages/operations/TripOperationsDetailPage.vue:1183-1186`; `:1497-1543`; `:1927-1949`; `app/Controllers/OperationalTrips.php:658-690` |
| Paso 8: «Caja del chofer», tipos y «Guardar movimiento» | `frontend/src/pages/operations/TripOperationsDetailPage.vue:1187-1190`; `:1951-1967`; `app/Controllers/OperationalTrips.php:696-711` |
| Paso 9: «Importar consumos» con vista previa y confirmación | `frontend/src/pages/operations/TripOperationsDetailPage.vue:1171-1174`; `:1098-1163`; `:1971-1995`; `app/Controllers/OperationalTrips.php:470-577` |
| Precondición: sólo Planificado o En curso; finalizado/cancelado sólo lectura | `app/Application/Trips/AddTripLeg.php:58-60`; `app/Application/Trips/GetOperationalTrip.php:94-101`; `frontend/src/pages/operations/TripOperationsDetailPage.vue:1632`; `:1649`; `:1662` |
| Precondición: viaje de la empresa/sucursal autorizada | `app/Application/Trips/AddTripLeg.php:33-36`; `:54-57` |
| Bloqueo «No se pueden agregar tramos a un viaje cerrado o cancelado.» | `app/Application/Trips/AddTripLeg.php:58-60` |
| Bloqueo cliente faltante | `app/Application/Trips/AddTripLegCommand.php:44-46`; `:61`; `app/Application/Trips/AddTripLeg.php:44-49` |
| Bloqueo localidad de origen/destino faltante | `app/Application/Trips/AddTripLegCommand.php:67-68`; `app/Application/Trips/AddTripLeg.php:112-118` |
| Bloqueo importe/km negativos | `app/Application/Trips/AddTripLegCommand.php:60-66`; `:131-142` |
| Bloqueo moneda extranjera sin cotización | `app/Application/Trips/AddTripLegCommand.php:118-120`; `:144-155` |
| Bloqueo de permisos «No tenés permiso para cargar tramos de viajes.» | `app/Application/Trips/AddTripLeg.php:101-109` |
| Bloqueo fletes faltantes (también al cerrar) | `app/Application/Trips/FinishTrip.php:44-50` |

### 2.3 `viajes.finalizar` — Finalizar un viaje

Link al listado: `GET viajes/operativos` (`app/Config/Routes.php:42`, filtro `viajes.ver`).
Acciones: `POST viajes/operativos/(:num)/iniciar` (`:55`) y `POST .../cerrar` (`:56`), filtro `viajes.operar`.
Guía: `app/Infrastructure/Chatbot/Guides/TripsUsageGuides.php:134-178`.

| Contenido de la guía | Fuente |
|---|---|
| Entrada al listado y ficha del viaje | `frontend/src/pages/operations/TripOperationsIndexPage.vue:73-76`; `app/Config/Routes.php:42`; `:54` |
| Paso 2: si está Planificado, «Registrar salida real» / «Iniciar viaje» | `frontend/src/pages/operations/TripOperationsDetailPage.vue:1572-1587`; `app/Controllers/OperationalTrips.php:391-402`; `app/Application/Trips/StartTrip.php:23-43`; `app/Domain/Trips/Trip.php:176-188` |
| Paso 3: «Cerrar viaje», fecha y odómetro de regreso, sugerencias | `frontend/src/pages/operations/TripOperationsDetailPage.vue:1593-1607`; `:1589-1591`; `app/Application/Trips/GetOperationalTrip.php:204-245` |
| Paso 4: resumen de km/litros/consumo, advertencias y fletes faltantes | `frontend/src/pages/operations/TripOperationsDetailPage.vue:1609-1623`; `app/Application/Trips/FinishTrip.php:44-50` |
| Paso 5: «Cerrar y generar lectura» y confirmación «¿Cerrar el viaje #N?» / «Cerrar viaje» | `frontend/src/pages/operations/TripOperationsDetailPage.vue:214-233`; `:1624`; `app/Controllers/OperationalTrips.php:408-423`; `app/Domain/Trips/Trip.php:246-264` |
| Paso 6: genera lectura del equipo y mensaje de cierre | `app/Application/Trips/FinishTrip.php:52-61`; `app/Controllers/OperationalTrips.php:419` |
| Precondición: estado En curso | `app/Domain/Trips/Trip.php:248-250`; `app/Application/Trips/GetOperationalTrip.php:98-100` |
| Precondición: odómetro de regreso ≥ salida y fecha ≥ salida | `app/Domain/Trips/Trip.php:254-259`; `frontend/src/pages/operations/TripOperationsDetailPage.vue:180-183`; `:207` |
| Bloqueo «Solo se puede cerrar un viaje en curso.» | `app/Domain/Trips/Trip.php:248-250` |
| Bloqueo fletes faltantes | `app/Application/Trips/FinishTrip.php:44-50` |
| Bloqueo odómetro obligatorio | `app/Controllers/OperationalTrips.php:412-415` |
| Bloqueo odómetro de regreso menor al de salida | `app/Domain/Trips/Trip.php:254-256`; `frontend/src/pages/operations/TripOperationsDetailPage.vue:182` |
| Bloqueo fecha de regreso anterior a la salida | `app/Domain/Trips/Trip.php:257-259` |
| Avisos que no bloquean (sin tramos/combustible/gastos/sin precio) | `frontend/src/pages/operations/TripOperationsDetailPage.vue:1616-1621` |
| Bloqueo anular un viaje finalizado | `app/Domain/Trips/Trip.php:266-277` |
| Bloqueo de permisos «No tenés permiso para cerrar viajes.» | `app/Application/Trips/FinishTrip.php:65-72` |

---

## 3. Tools, prompt y pruebas

- Registro de las tools: `app/Infrastructure/Chatbot/Tools/StaticToolRegistry.php:123-141`.
- Ejecución en `ToolExecutor`: `app/Infrastructure/Chatbot/Tools/ToolExecutor.php:66-79`.
- Prompt: `app/Application/Chatbot/Handler/ProcessMessageHandler.php:31-33` y `:60-67`.
- Pruebas:
  - `tests/unit/Application/Chatbot/Guide/ListUsageGuidesTest.php`: el índice lista las tres
    guías sin pasos ni links, `available` correcto para operario (`viajes.ver` +
    `viajes.operar`), solo lectura (`viajes.ver`), sin permisos de viajes y
    Superadministrador; filtro por módulo; dependencias sólo de lectura.
  - `tests/unit/Application/Chatbot/Guide/GetUsageGuideTest.php`: `found` con link sólo si
    puede usar la guía; `forbidden` sin link ni pasos para solo lectura, sin permisos y
    Superadministrador; `not_found` para clave inexistente o vacía; dependencias sólo de
    lectura.
  - `tests/unit/Application/Chatbot/Guide/UsageGuideRouteConsistencyTest.php`: cada
    `routePath` existe como GET con filtro igual a `permission`, y `whenToUse` y el resto del
    contenido no están vacíos.
  - `tests/unit/Infrastructure/Chatbot/Guides/SiteUrlUsageGuideLinkBuilderTest.php`: el link
    sale de `site_url()` sin dominio fijo.
  - `tests/unit/Infrastructure/Chatbot/Tools/UsageGuideToolsTest.php`: ambas tools son `read`
    en `StaticToolRegistry`, están cableadas en `ToolExecutor`, el índice no trae links y
    `forbidden`/`not_found` no traen links.
  - `tests/unit/Application/Chatbot/ProcessMessageHandlerTest.php`: las dos tools se exponen
    al modelo para un actor con `chatbot.usar`.
  - `tests/unit/Application/Chatbot/ProcessMessageHistoryAndGuardTest.php`: reconstrucción del
    `assistant` con `tool_calls` antes de los `tool` (historial normal, dos tools en el mismo
    turno, historial cortado que empieza con `tool` y atajos determinísticos), y descarte de
    una URL alterada devuelta por el proveedor conservando sólo la devuelta por la tool.
  - `tests/unit/Application/Chatbot/Support/AssistantLinkGuardTest.php`: link permitido
    intacto, link Markdown no permitido degradado a texto, URL suelta no permitida eliminada,
    texto sin URLs sin cambios y recolección de URLs sólo desde `links`.
  - `frontend/src/pages/operations/components/ChatWidget.sse.test.js`: `event: final`
    reemplaza el texto acumulado por chunks y `done` conserva el contenido final.

## 4. Pendientes y fuera de alcance

- La comprensión del lenguaje por el modelo se valida en staging con el modelo real, no con
  tests unitarios de frases.
- Guías de otros módulos (OT, lecturas, planes, etc.): sólo requieren un proveedor nuevo con
  buenos `whenToUse` y registrarlo en `StaticUsageGuideCatalog`.
- La IA no ejecuta acciones ni consulta el estado de un viaje puntual.
- No hay links con contexto de un viaje puntual (`viajes/operativos/{id}`).
- No se tocaron migraciones ni permisos.
- Corrección 3 tocó frontend (`ChatWidget.vue` y `chatSse.js`) y regeneró
  `assets/dashboard`; el backend suma el guardián puro, la reconstrucción del historial y el
  evento SSE `final`.
