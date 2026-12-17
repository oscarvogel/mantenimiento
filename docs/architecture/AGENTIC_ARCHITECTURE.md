# Arquitectura agéntica objetivo — Vogel-Flotas

> **Estado:** documento de arquitectura; no autoriza implementación por sí solo.  
> **Fecha:** 17 de diciembre de 2026.  
> **Base auditada:** `main` @ `0244d6da` (ver SHA exacto en `AGENTIC_SYSTEM_AUDIT.md`).  
> **Prioridad normativa:** `VISION.md`, `AGENTS.md`, `docs/ESPECIFICACION_SISTEMA_MANTENIMIENTO.md`, contratos vigentes y código ejecutable.  
> **Relacionados:** [`AGENTIC_SYSTEM_AUDIT.md`](AGENTIC_SYSTEM_AUDIT.md), [`AGENTIC_WORKSPACE_UX.md`](AGENTIC_WORKSPACE_UX.md), [`AGENTIC_ROADMAP.md`](AGENTIC_ROADMAP.md).

## 1. Objetivo y restricciones

La arquitectura debe permitir que **todas las operaciones de negocio** sean invocables por el agente con la misma lógica, permisos, validaciones y trazabilidad que la interfaz tradicional, sin construir un segundo chatbot ni duplicar reglas.

Restricciones:

- Mantener el **monolito modular CodeIgniter 4 + Vue 3/Vite + MySQL/MariaDB**.
- Respetar la dirección de dependencias: `Presentation / Infrastructure -> Application -> Domain`.
- No introducir microservicios, brokers, CQRS, Event Sourcing ni frameworks adicionales sin necesidad demostrada.
- No permitir SQL generado por IA ni acceso directo del modelo a la base.
- No automatizar clics sobre pantallas como mecanismo principal.
- Reutilizar y evolucionar la infraestructura actual del chatbot (`Chatbot` controller, `ProcessMessageHandler`, `AIProvider`, `ToolRegistry`, `ToolExecutor`, persistencia, streams y auditoría) en lugar de crear un chatbot paralelo.
- Mantener el aislamiento por empresa, sucursal, permiso y usuario en cada capa.
- La IA es un detalle reemplazable detrás de un puerto; el dominio y los casos de uso no conocen al proveedor.

## 2. Vista general

```mermaid
flowchart LR
    subgraph UI["Interfaz tradicional (Vue / CI4)"]
        P1["Pantallas y formularios"]
        P2["Asistente flotante"]
        P3["Centro de Operaciones IA"]
    end

    subgraph Agent["Contexto Chatbot / Agente"]
        ORQ["Orquestador conversacional\n(ProcessMessageHandler evolucionado)"]
        CTX["Gestor de contexto\ny resolución de entidades"]
        CAT["Catálogo modular\nde capacidades"]
        SEL["Selector de capacidades\nrelevantes"]
        SEC["Política de riesgo,\nconfirmación e idempotencia"]
        AUD["Auditoría y trazabilidad\nagéntica"]
    end

    subgraph App["Application"]
        UC["Casos de uso existentes\ny nuevos casos coordinadores"]
        PORTS["Puertos de aplicación"]
    end

    subgraph Domain["Domain"]
        DOM["Reglas, invariantes,\nvalue objects, agregados"]
    end

    subgraph Infra["Infrastructure"]
        ADAPT["Repositorios CI4,\nread models, archivos,\nPDF, SMTP, ARCA, telemetría"]
        AI["AIProvider\n(MiniMax / alternativo)"]
    end

    P1 --> UC
    P2 --> ORQ
    P3 --> ORQ
    ORQ --> SEL
    CAT --> SEL
    ORQ --> CTX
    ORQ --> SEC
    SEC --> AUD
    SEC --> UC
    ORQ --> UC
    CTX --> PORTS
    UC --> PORTS
    UC --> DOM
    PORTS --> ADAPT
    ORQ --> AI
```

**Dirección de dependencias:** el orquestador y los adaptadores de herramientas viven en `Application`/`Infrastructure` y dependen de casos de uso y puertos. El dominio no importa CodeIgniter, HTTP, IA ni base de datos. La interfaz tradicional y el agente convergen en los mismos casos de uso.

## 3. Orquestador central

El orquestador reutiliza el flujo actual de `ProcessMessageHandler` y lo separa en responsabilidades explícitas:

1. **Cargar contexto autorizado:** usuario, empresa, sucursales, permisos, contexto de pantalla, conversación y borradores relacionados.
2. **Interpretar la entrada:** texto, transcripción de voz, adjuntos, imágenes o documentos. El proveedor IA interpreta intención y propone capacidades, pero no ejecuta reglas.
3. **Seleccionar capacidades relevantes:** filtradas por permiso del actor, módulo habilitado, empresa, contexto y política de riesgo. No se envían al modelo todas las herramientas del sistema.
4. **Resolver entidades y ambigüedades:** usar resolvedores determinísticos y pedir aclaración cuando haya más de una coincidencia o falta de identidad inequívoca.
5. **Construir o recuperar un borrador:** si faltan datos, pedir solo los necesarios y conservar el estado en servidor.
6. **Validar y previsualizar:** ejecutar validaciones de aplicación/dominio en modo seguro cuando sea posible, detectar duplicados/órdenes abiertas y armar una **vista previa estructurada**.
7. **Confirmar y ejecutar:** crear una confirmación persistida en servidor, ejecutar la operación a través del caso de uso dentro de su transacción, con idempotencia y auditoría.
8. **Presentar resultado estructurado y actualizar contexto:** devolver mensaje humano, datos, enlaces autorizados, eventos de refresco de pantalla y siguiente paso.

### Reglas del orquestador

- El modelo puede elegir herramientas y redactar explicaciones; **no** calcula reglas de negocio, no arma SQL, no inventa URLs ni IDs.
- Los resultados de herramientas conservan la estructura de datos del backend; los renderers de UI deciden tablas, gráficos, mapas o documentos.
- El historial de conversación reconstruye `assistant` + `tool_calls` de forma consistente (ya resuelto para el flujo actual) y mantiene un límite de rondas de herramientas.
- El orquestador debe ser independiente del proveedor y tolerar errores de proveedor sin afectar la integridad de datos.
- Los atajos determinísticos existentes (lecturas explícitas, prioridades, salud de equipos) se conservan solo cuando aportan estabilidad; cualquier nuevo comportamiento de comprensión de intención debe residir en el modelo, no en un árbol de reglas oculto.

## 4. Catálogo modular de capacidades

El catálogo es la fuente de verdad de lo que el agente puede hacer. **Reemplaza al registro plano de herramientas** como concepto de gobernanza, aunque pueda implementarse inicialmente sobre `ToolRegistry`.

### 4.1 Paquete de capacidades por bounded context

Cada contexto publica un paquete (módulo) de capacidades, por ejemplo:

| Bounded context | Paquete de capacidades |
|---|---|
| Registro de activos (`Assets`) | buscar equipo, ficha, crear/editar/trasladar/baja, relaciones, adjuntos, QR, catálogos |
| Medición (`Measurement`) | última lectura, historial, registrar lectura, carga rápida, corregir lectura, evidencia y revisión |
| Mantenimiento preventivo (`PreventiveMaintenance`) | planes, servicios, tareas, plantillas, vencimientos, generar aviso/OT |
| Recepción y triage (`WorkRequests`) | listar/crear/revisar solicitudes, agrupar, adjuntar evidencia |
| Ejecución (`WorkOrders`) | listar/consultar OT, crear correctiva, iniciar, esperar, reanudar, cerrar, imprimir, costos |
| Empleados / choferes (`Employees`) | listar/crear/editar/baja, asignar/desvincular chofer, importar asignaciones |
| Vencimientos (`Expirations`) | próximos vencimientos, tipos, alta/renovación/retiro |
| Proveedores (`Providers`) | listar/crear/editar/estado |
| Importaciones (`Importations`) | historial, vista previa, plantillas, confirmar/cancelar |
| Viajes (`Trips`) | viaje operativo, tramos, combustible, gastos, caja, haberes, diario, cierre, liquidación, PDFs |
| Combustible / telemetría (`Telematic`) | panel, conciliación, cargas sin precio, tablero, consumo, diagnóstico |
| Neumáticos (`Neumaticos`) | maestros, padrón, ficha, ciclo de vida, depósito, gomería |
| Cuenta corriente y cobranzas (`CustomerAccounts`) | cierre comercial, estados de cuenta, cargos, cobranzas, recibos, imputaciones |
| Facturación (`Facturacion`) | listar/consultar/emitir comprobantes, estado ARCA, PDF, vínculo con viajes |
| Gerencial y reportes (`Gerencial`, `Reports`) | tablero de flota, resultado de viajes, costo teórico, reportes, exportaciones |
| Notificaciones y proactividad (`Notifications`) | centro, preferencias, alertas, briefing, automatizaciones |
| Organización / administración (`Organization`, `Identity`) | empresas, sucursales, usuarios, roles, permisos (operaciones sensibles y bloqueadas según política) |
| Conocimiento de uso (`Chatbot/Guide`) | catálogo de guías y pasos autorizados por módulo |

Los paquetes se declaran en código versionado; el inventario funcional de `AGENTIC_SYSTEM_AUDIT.md` es la referencia para no dejar operaciones huérfanas.

### 4.2 Contrato de una capacidad

Cada capacidad debe declarar, como mínimo:

```json
{
  "name": "registrar_lectura",
  "version": "1.0",
  "bounded_context": "Measurement",
  "type": "write",
  "title": "Registrar lectura",
  "description": "Registra kilometraje u horómetro de un equipo.",
  "permission": "lecturas.cargar",
  "scope": ["empresa", "sucursal", "usuario"],
  "parameters": {
    "equipment_id": { "type": "integer", "required": true },
    "kilometers": { "type": "integer", "minimum": 0, "required": false },
    "hours": { "type": "number", "minimum": 0, "required": false },
    "recorded_at": { "type": "datetime", "required": true },
    "notes": { "type": "string", "max_length": 500, "required": false }
  },
  "entity_resolvers": ["equipo_por_id_o_identificador"],
  "risk": "medium",
  "confirmation": "required",
  "preview_renderer": "lectura.preview",
  "use_case": "App\\Application\\Measurement\\RegisterReadingHandler",
  "idempotency": "actor+conversation+operation_key",
  "audit_events": ["lectura.registrada", "agente.operacion_confirmada"],
  "result_renderers": ["lectura.result", "equipment.link"],
  "screen_refresh": ["equipment.detail", "reading.control"],
  "parity_tests": ["Measurement.RegistrarLectura.AgentParity"]
}
```

El contrato debe validar:

- esquema de parámetros en servidor (tipos, rangos, obligatorios, longitudes);
- permiso y alcance con `ActorContext`, sin confiar en filtros de UI;
- pertenencia de todas las entidades referenciadas;
- política de confirmación y nivel de riesgo;
- disponibilidad de caso de uso y adaptador;
- pruebas de paridad funcional entre interfaz tradicional y agente.

### 4.3 Selección dinámica de herramientas

En vez de exponer todo el catálogo al modelo en cada mensaje:

1. Filtrar por permisos efectivos del `ActorContext` y habilitación de IA de la empresa.
2. Filtrar por contexto de pantalla y conversación (por ejemplo, si el usuario está en la ficha de un equipo, priorizar capacidades de ese equipo y entidades relacionadas).
3. Agrupar por intención y bounded context; exponer al modelo un subconjunto relevante y de tamaño acotado.
4. Mantener un catálogo de capacidades siempre disponibles de solo lectura para navegación, alertas y guías.
5. Registrar en auditoría qué capacidades se ofrecieron y cuáles se invocaron.

La selección puede empezar simple (filtro por permisos + palabras clave de módulo/contexto) y evolucionar sin cambiar el contrato de las capacidades.

## 5. Resolución de entidades y ambigüedad

La resolución de entidades es responsabilidad de la aplicación, no del modelo:

- **Equipos:** por ID interno, código, patente o chasis, siempre dentro de la empresa y sucursales autorizadas. Las coincidencias parciales nunca se convierten en identidad confirmada; se ofrecen sugerencias.
- **Choferes/empleados:** por ID o nombre dentro de la empresa; si hay homónimos o inactivos, pedir aclaración.
- **Clientes:** por ID, razón social o identificación fiscal según el contexto (padrón compartido), respetando el alcance del módulo.
- **Viajes, tramos, OT, lecturas, planes, neumáticos, comprobantes, recibos:** por ID explícito o referencia contextual recuperada de la conversación y de la pantalla activa.
- **Localidades, monedas, conceptos, marcas, modelos:** por catálogo del contexto, con búsqueda y opciones.
- **Ambigüedad:** si hay cero coincidencias exactas, explicar y ofrecer opciones; si hay más de una, preguntar cuál. Nunca elegir por probabilidad ni por conveniencia.
- **Datos faltantes:** devolver una lista estructurada de campos faltantes y un formulario dinámico cuando corresponda.

Los resolvedores deben ser reutilizables por la interfaz tradicional (autocompletado, combos) y por el agente (herramientas de resolución). Deben vivir en `Application` o en puertos de lectura autorizados, no dentro del prompt.

## 6. Gestión de contexto y recuperación de conversaciones

### 6.1 Contexto de pantalla

La interfaz envía al agente un contexto estructurado y acotado:

```json
{
  "route": "mantenimiento/equipos/25",
  "screen": "equipment-detail",
  "module": "maintenance",
  "active_entity": { "type": "equipment", "id": 25, "label": "AD738EA" },
  "filters": { "tab": "historial" },
  "selection": [],
  "allowed_actions": ["registrar_lectura", "consultar_planes", "crear_ot_correctiva"]
}
```

Reglas:

- El contexto de pantalla es una **pista**, no una autorización. El servidor valida siempre entidades y permisos.
- No se envían secretos, tokens, adjuntos completos ni datos personales innecesarios al proveedor.
- El contexto se refresca al navegar; si el usuario cambia de pantalla, la conversación conserva el hilo pero el agente debe pedir confirmación si la referencia es dudosa.
- La conversación guarda el contexto mínimo necesario para recuperar la jornada.

### 6.2 Persistencia y recuperación

Se conservan las tablas actuales (`conversaciones`, `mensajes`) y se agregan (en la fase correspondiente, con migraciones aditivas) estructuras para:

- **Borradores:** operación propuesta con campos completados y faltantes, entidad resuelta, versión y estado (`BORRADOR`, `LISTO_PARA_CONFIRMAR`, `CONFIRMADO`, `DESCARTADO`, `VENCIDO`), asociados a conversación, actor y empresa.
- **Operaciones pendientes:** acciones propuestas que esperan aclaración o datos.
- **Confirmaciones:** propuesta inmutable con hash de argumentos, actor, conversación, empresa/sucursal, permiso requerido, versión de capacidad, fecha de creación y vencimiento, estado (`PENDIENTE`, `CONFIRMADA`, `EJECUTADA`, `CANCELADA`, `VENCIDA`), idempotency key y resultado asociado.
- **Ejecuciones idempotentes:** registro único por `(empresa_id, actor_id, idempotency_key)` con resultado almacenado para reintentos.
- **Eventos de auditoría agéntica:** quién propuso, quién confirmó, qué se ejecutó, con qué resultado y qué antes/después.

La recuperación de conversación debe mostrar el hilo reciente y los borradores/pendientes recuperables, sin re-ejecutar automáticamente nada. El usuario puede retomar o descartar.

## 7. Vistas previas y confirmaciones persistidas en servidor

### 7.1 Vista previa estructurada

Toda operación de escritura debe producir una vista previa con:

- tipo de operación y contexto (módulo, entidad principal, empresa/sucursal);
- datos que se van a crear/modificar y su **antes/después** cuando aplique;
- validaciones ya ejecutadas y advertencias (duplicados, órdenes abiertas, inconsistencias de lectura, saldos, monedas);
- datos faltantes o ambiguos que impiden ejecutar;
- impacto esperado (por ejemplo, «generará lectura del equipo», «cambiará el estado a FINALIZADA», «enviará correo/WhatsApp»);
- acciones permitidas: confirmar, corregir un campo, cambiar entidad, cancelar.

La vista previa se genera desde el backend con la misma lógica que la interfaz tradicional; no se arma con texto libre del modelo.

### 7.2 Flujo de confirmación seguro (objetivo de Fase 1)

```mermaid
sequenceDiagram
    actor U as Usuario
    participant UI as UI / Agente
    participant O as Orquestador
    participant S as Servicio de confirmaciones
    participant UC as Caso de uso
    participant DB as Persistencia / Auditoría

    U->>UI: Pide registrar lectura
    UI->>O: Mensaje + contexto de pantalla
    O->>O: Resuelve entidad y valida parámetros
    O->>S: Crea propuesta de capacidad con argumentos canónicos
    S->>DB: Guarda propuesta/confirmación PENDIENTE (hash, expiración)
    S-->>UI: Vista previa + confirmation_id
    U->>UI: Confirma
    UI->>S: POST confirmación (confirmation_id + idempotency_key)
    S->>DB: Verifica actor/empresa/conversación, estado, expiración y hash
    S->>UC: Ejecuta con argumentos guardados en servidor (no del cliente)
    UC->>DB: Transacción + auditoría
    S->>DB: Marca EJECUTADA + resultado
    S-->>UI: Resultado estructurado + refresco de pantalla
```

Reglas no negociables:

- El cliente **nunca** envía los argumentos definitivos de una confirmación ni el nombre libre de la herramienta. Envía `confirmation_id` y, como máximo, una acción de confirmar/cancelar/corregir (que genera nueva propuesta).
- La confirmación se vincula a conversación, actor, empresa/sucursal, capacidad y versión; no se puede usar desde otra conversación ni por otro usuario.
- Los argumentos se congelan en servidor al crear la propuesta y se validan al confirmar; si el estado de los datos cambió de forma incompatible, se informa y se pide nueva vista previa.
- Vencimiento configurable y de un solo uso. Reintentos con la misma `idempotency_key` devuelven el resultado previo sin re-ejecutar.
- Toda revalidación de permisos, estado de entidad, empresa y sucursal ocurre dentro del caso de uso o en el servicio de confirmaciones antes de ejecutar.
- La auditoría registra propuesta, confirmación, ejecución y resultado; un fallo de auditoría en operaciones sensibles hace rollback (fail-closed).
- Cancelar o descartar no ejecuta nada y deja traza.

## 8. Autorización y alcance

La autorización es de doble barrera:

1. **Filtro de presentación:** las rutas del agente exigen `chatbot.usar` y la habilitación de IA de la empresa (`CompanyAiAccess`).
2. **Dominio/aplicación:** cada capacidad declara un permiso de negocio (`equipos.editar`, `lecturas.cargar`, `viajes.operar`, `ordenes.cerrar`, etc.). El caso de uso y el adaptador de capacidad validan permiso, empresa y sucursal con `ActorContext`.

Reglas adicionales:

- El agente de un usuario nunca tiene más permisos que ese usuario.
- El Superadministrador global no hereda permisos operativos de una empresa; si alguna operación global se expone en el futuro, requiere alcance explícito y política propia.
- Las herramientas no confían en `empresa_id` ni `sucursal_id` enviados por el cliente; los derivan del `ActorContext` y validan pertenencia de cada entidad.
- La habilitación de IA por empresa se valida en cada endpoint del agente, no solo en la UI.
- Los datos de otras empresas se responden como inexistentes, no como errores que filtren su existencia.

## 9. Idempotencia, concurrencia y auditoría

- **Idempotencia:** toda operación confirmada tiene clave única generada en servidor; el caso de uso o la capa de confirmaciones impide doble ejecución ante reintentos, doble clic o red inestable. Se debe revisar que los casos de uso existentes ya idempotentes (por ejemplo, generación de OT desde aviso, acuse de lectura, importaciones) conserven sus garantías.
- **Concurrencia:** las operaciones con estados (OT, planes, viajes, recibos, comprobantes, liquidaciones) usan locks/transacciones y revalidan estado antes de ejecutar. Si el registro cambió entre la vista previa y la confirmación, se rechaza con mensaje claro y nueva vista previa.
- **Auditoría:** usar `AuditTrail` (`auditoria` append-only) para operaciones sensibles y el historial de mensajes del chatbot para traza conversacional. La auditoría de conversaciones (`docs/chatbot-audit-api.md`) sigue siendo solo lectura y respeta el alcance de empresa/global. Sanitizar argumentos y resultados para no persistir secretos.
- **Errores:** un error de negocio se devuelve como resultado estructurado comprensible para el usuario y queda en la traza; un error técnico no expone detalles internos.
- **Acciones compuestas:** una operación de múltiples pasos se modela como un caso de uso coordinador o como varias propuestas confirmables ligadas a un mismo borrador; nunca como una cadena de clics ni como ejecución parcial silenciosa. Si un paso falla, la transacción o el plan de compensación debe quedar explícito.

## 10. Operaciones de múltiples pasos y acciones compuestas

Ejemplo: «Revisá los equipos con mantenimiento vencido y preparame las órdenes de trabajo correspondientes».

1. El agente llama a la capacidad de lectura de planes vencidos (ya existente en el backend).
2. Filtra equipos con alcance autorizado y verifica órdenes/aviso existentes para evitar duplicados.
3. Propone una operación compuesta con una lista de borradores individuales o agrupados.
4. El usuario revisa cada propuesta o el conjunto y confirma las que correspondan.
5. Cada confirmación ejecuta el caso de uso `GeneratePreventiveOrderFromNotice` (o el que corresponda) con su idempotencia; el resultado se devuelve por ítem y se actualiza la pantalla.

No se ejecutan escrituras masivas por una sola frase sin vista previa y confirmación explícita. Las operaciones compuestas muestran progreso, parcialidad y errores por ítem.

## 11. Resultados estructurados, documentos y actualización de pantallas

Cada capacidad devuelve un resultado estructurado, no solo texto:

```json
{
  "type": "reading.registered",
  "status": "success",
  "entities": { "equipment": { "id": 25, "code": "AB589ZB" }, "reading": { "id": 1540 } },
  "data": { "kilometers": 189234, "previous_km": 189000 },
  "warnings": [],
  "links": { "equipment": "/mantenimiento/equipos/25" },
  "next_actions": ["consultar_planes_equipo"],
  "screen_events": ["equipment.detail.refresh", "reading.control.refresh"]
}
```

- El modelo redacta la respuesta humana a partir de estos datos; no inventa campos.
- Los link builders construyen y validan URLs autorizadas; el modelo no arma URLs.
- La UI puede renderizar tablas, gráficos, mapas, PDF y documentos generados (por ejemplo, resúmenes o comprobantes) a partir de los datos estructurados.
- Después de una escritura, el resultado incluye eventos de refresco; la UI actualiza la pantalla activa o invalida cachés de datos sin recargar la conversación.
- Los documentos generados se almacenan en el almacenamiento privado existente y se sirven por controladores autorizados.

## 12. Multimodalidad e independencia del proveedor

### 12.1 Entradas multimodales

- **Voz:** se conserva `ChatVoiceButton` (Web Speech API) para transcripción; el texto transcripto se muestra en el compositor y sigue el flujo normal.
- **Imágenes y documentos:** se suben por el almacenamiento privado existente (con validación de tipo, extensión, tamaño y autorización). El adaptador de análisis (por ejemplo, `MiniMaxOdometerImageAnalyzer` actual o el documento de taller) implementa un puerto de aplicación y devuelve una **propuesta estructurada** con confianza y observaciones.
- El dominio y los casos de uso reciben datos estructurados validados; no reciben el binario ni el prompt.

### 12.2 Puerto de proveedor

- Mantener `App\Application\Chatbot\Port\AIProvider` como contrato de proveedor.
- Añadir al puerto, cuando corresponda, capacidad de mensajes multimodales y streaming, sin filtrar el proveedor en los casos de uso.
- El adaptador concreto (`MiniMaxProvider` y futuros) solo traduce mensajes y herramientas al protocolo del proveedor.
- El sistema debe poder deshabilitar IA por empresa/configuración sin romper la interfaz tradicional.

## 13. Reutilización y evolución de la infraestructura actual

| Componente actual | Decisión |
|---|---|
| `app/Controllers/Chatbot.php` | Evolucionar endpoints existentes; agregar endpoints de workspace, borradores, pendientes y confirmaciones con contratos explícitos. |
| `ProcessMessageHandler` | Mantener como núcleo del orquestador; extraer responsabilidades de confirmación, contexto y selección a clases de aplicación dedicadas. |
| `ToolDefinition` / `StaticToolRegistry` | Evolucionar hacia catálogo de capacidades versionado; conservar compatibilidad de registro de lecturas y migrar gradualmente herramientas existentes. |
| `ToolExecutor` | Mantener como despachador de adaptadores; eliminar composición de infraestructura dentro del registro y hacer que las herramientas dependan de casos de uso/puertos autorizados. |
| `AIProvider` / `MiniMaxProvider` | Conservar como adaptador de proveedor; no acoplar reglas de negocio. |
| Persistencia `conversaciones`, `mensajes` | Conservar; agregar tablas aditivas para borradores, pendientes, confirmaciones y ejecuciones idempotentes. |
| `ChatWidget` / `ChatLauncher` / `LazyChatWidget` | Conservar como acceso rápido contextual; extender para contexto de pantalla, adjuntos, vistas previas, borradores y eventos de refresco. |
| `ChatbotAudit` / `CodeIgniterChatAuditReader` | Conservar auditoría de solo lectura; integrar la trazabilidad de operaciones agénticas con `AuditTrail`. |
| `UsageGuideCatalog` / guías | Conservar como conocimiento de uso; ampliar por módulo sin tocar el núcleo. |

**Prohibido:** crear un segundo botón/chat paralelo, un segundo orquestador con reglas distintas o herramientas que consulten tablas directamente saltando el contrato de su contexto.

## 14. Contratos con la interfaz tradicional

- Ambas interfaces usan los mismos casos de uso y DTO; no duplicar validaciones.
- La interfaz tradicional puede consumir el mismo catálogo de capacidades para formularios dinámicos y acciones sugeridas.
- El contrato de contexto de pantalla y eventos de refresco debe documentarse y probarse.
- Las vistas previas y resultados deben tener renderers reutilizables (Vue) y una representación estructurada para el agente.
- Cualquier operación nueva debe registrarse en el inventario y declarar paridad funcional en pruebas.

## 15. Errores y recuperación

- **Errores de validación:** explicar qué falta o qué es inválido, campo por campo; conservar el borrador para corregir.
- **Ambigüedad de entidad:** mostrar opciones concretas con identificador y contexto; no continuar hasta resolver.
- **Conflicto de estado:** «El equipo cambió desde la vista previa»; ofrecer regenerar vista previa.
- **Error de permiso:** mensaje claro sin filtrar datos ajenos; sugerir pedir acceso.
- **Error de proveedor IA:** degradación controlada; no ejecutar operaciones; los borradores y confirmaciones pendientes permanecen recuperables.
- **Timeout o error de red en confirmación:** el cliente reintenta con la misma idempotency key; el servidor responde con el resultado existente o el estado pendiente.
- **Recuperación de conversación:** al recargar, restaura mensajes recientes, borradores y pendientes del usuario/empresa.

## 16. Fuera de alcance de este documento

Este documento no crea migraciones, endpoints, pantallas ni dependencias. Define la arquitectura objetivo y las reglas para implementar en fases posteriores. Las decisiones de detalle de esquema, nombres de tablas y contratos de transportes se validarán en las fases de seguridad (Fase 1) y catálogo (Fase 2) con pruebas y aprobación correspondientes.
