# Visión estratégica — Vogel-Flotas

> **Estado:** fuente de verdad estratégica del producto.  
> **Fecha de adopción:** 17 de diciembre de 2026.  
> **Ámbito:** todo el repositorio `oscarvogel/mantenimiento` y cualquier módulo futuro de Vogel-Flotas.  
> **Prioridad normativa:** esta visión orienta las decisiones de producto, arquitectura, experiencia de usuario, desarrollo y evolución. Las reglas funcionales vigentes siguen en `docs/ESPECIFICACION_SISTEMA_MANTENIMIENTO.md`; el criterio de desarrollo obligatorio está en `AGENTS.md`.

## 1. Visión oficial

Convertir **Vogel-Flotas** en una plataforma de gestión de flotas **nativamente agéntica**, donde cada usuario pueda realizar toda su jornada laboral desde un único espacio de trabajo inteligente, interactuando mediante lenguaje natural, voz, documentos e imágenes.

El usuario no deberá conocer la estructura del sistema, navegar por múltiples menús ni memorizar procedimientos administrativos. Deberá poder expresar qué necesita hacer, y el sistema deberá comprenderlo, solicitar la información faltante, resolver ambigüedades, presentar resultados y ejecutar las operaciones de manera segura, controlada y auditable.

La inteligencia artificial no será una funcionalidad adicional del sistema: será una de sus principales interfaces de operación.

**El usuario dice qué necesita. Vogel-Flotas sabe cómo hacerlo.**

### Visión central, expresada sin ambigüedad

> **Un usuario debe poder ingresar a Vogel-Flotas por la mañana, abrir el agente y realizar toda su jornada laboral desde esa única pantalla.**

Esto no significa eliminar la interfaz tradicional ni convertirla en un accesorio. Significa que el agente es el centro de trabajo diario y que toda capacidad de negocio real es operable desde él, con la misma lógica, permisos y trazabilidad que desde las pantallas.

## 2. Misión

Dar a cada persona de la flota una interfaz única, confiable y humanamente comprensible para registrar, consultar, decidir y controlar su operación diaria, mientras la plataforma conserva la integridad de los datos, el aislamiento multiempresa, las reglas del dominio y la trazabilidad de cada acción.

La misión se cumple cuando:

- el usuario obtiene respuestas útiles sin conocer menús ni nombres técnicos;
- toda operación de negocio usa los mismos casos de uso y reglas que la interfaz tradicional;
- el agente pide lo que falta en lugar de inventar datos;
- las acciones con impacto se muestran, confirman, ejecutan una sola vez y quedan auditadas;
- el sistema puede explicar qué hizo, con qué datos y con qué autorización.

## 3. Principios de producto

1. **El usuario y su tarea primero.** La interfaz habla el lenguaje del trabajo diario, no el de la base de datos ni el de los formularios. Cada respuesta debe ser accionable y dejar claro el siguiente paso.
2. **Agentic First.** Cada funcionalidad de negocio nueva o modificada se diseña para operar desde la interfaz tradicional y desde el agente. La lógica de negocio es una sola.
3. **Comprender, no adivinar.** El agente debe comprender la intención, resolver entidades con evidencia, pedir aclaraciones cuando hay ambigüedad y pedir información faltante antes de ejecutar. Nunca inventa kilometrajes, importes, fechas, IDs ni resultados.
4. **Seguridad y permisos iguales en todas las interfaces.** La autorización se valida en servidor con el mismo `ActorContext`, permiso, empresa y sucursal que en la interfaz tradicional. La interfaz nunca es la frontera de seguridad.
5. **Autonomía controlada.** Leer y analizar puede ser inmediato dentro del alcance autorizado. Escribir requiere política de riesgo, vista previa, confirmación explícita persistida, idempotencia y auditoría.
6. **Datos determinísticos, explicación humana.** Los cálculos, rankings, vencimientos, netos y márgenes los produce el dominio y los casos de uso existentes. El modelo interpreta, conversa y explica; no reemplaza reglas de negocio ni calcula por intuición.
7. **Continuidad de contexto.** El usuario puede volver más tarde, recuperar una conversación, un borrador, una operación pendiente o una confirmación sin perder el hilo ni repetir datos.
8. **Multimodalidad con revisión humana.** Texto, voz, fotografías y documentos son entradas de primera clase. La extracción automática propone; la persona revisa y confirma cuando corresponde.
9. **Trazabilidad de punta a punta.** Cada operación sensible conserva actor, empresa, sucursal, datos de entrada, resultado, confirmación y antes/después cuando aplica.
10. **Proactividad útil, no ruido.** La plataforma anticipa lo relevante —vencimientos, demoras, anomalías, falta de datos, tareas repetitivas— con reglas explícitas y sin actuar sobre el negocio sin autorización.
11. **Evolución progresiva y sin duplicar el sistema.** Se reutiliza la infraestructura existente, el monolito modular y los casos de uso. No se construye un segundo chatbot paralelo ni se reescribe el sistema de golpe.

## 4. Experiencia de usuario objetivo

### 4.1 Un día en Vogel-Flotas

El usuario inicia sesión y llega al portal `/inicio`, como hoy. Desde cualquier punto puede abrir el **Centro de Operaciones IA**: una pantalla completa con sus conversaciones, alertas, borradores, operaciones pendientes, documentos y accesos a registros relacionados. También conserva el asistente flotante en todas las pantallas como acceso rápido y contextual.

Ejemplos de la jornada objetivo:

- «Registrá 189234 km al camión AB589ZB.» El agente identifica el equipo, consulta la lectura anterior, valida la regla de kilometraje, muestra la vista previa, pide confirmación, registra mediante el caso de uso existente y presenta el resultado con enlace a la ficha.
- «Registrá $1.231.313 de cambio de bomba hidráulica.» El agente identifica o pregunta el equipo, determina los datos que exige el circuito de mantenimiento, detecta órdenes abiertas o posibles duplicados, muestra la vista previa y ejecuta la operación autorizada.
- «Creá un viaje desde Garuhapé hasta São Paulo.» El agente pide los datos obligatorios faltantes, permite completar el borrador por conversación o formulario, valida monedas y cotizaciones, presenta la vista previa y crea el viaje con el caso de uso existente.
- «Comparame la rentabilidad de los camiones de noviembre y diciembre.» El agente consulta información autorizada, usa los cálculos determinísticos del sistema, presenta tablas y gráficos e informa si faltan datos suficientes.
- «Revisá los equipos con mantenimiento vencido y preparame las órdenes de trabajo correspondientes.» El agente identifica los equipos, verifica órdenes existentes, prepara propuestas individuales o agrupadas y pide cada confirmación antes de registrar.

### 4.2 Promesas de experiencia

- El usuario expresa el objetivo en su idioma; el sistema no lo obliga a conocer el nombre de la pantalla ni del permiso.
- Si falta un dato, se pide solo lo necesario, en el momento adecuado, con formato comprensible.
- Si hay dos equipos, clientes o viajes posibles, se muestran opciones y se pide elegir; nunca se elige en silencio.
- Toda operación de escritura muestra una vista previa estructurada antes de confirmar.
- El resultado siempre indica qué pasó, qué se creó o modificó, qué queda pendiente y dónde verlo.
- Después de una operación, la pantalla o el contexto relacionado se actualizan sin obligar al usuario a recargar o repetir el proceso.
- Los errores se explican en lenguaje humano y ofrecen una salida; no exponen trazas, SQL ni detalles internos.
- La interfaz tradicional sigue siendo completa y puede usarse cuando el usuario la prefiera.

## 5. Arquitectura Agentic First

La arquitectura objetivo se detalla en [`docs/architecture/AGENTIC_ARCHITECTURE.md`](docs/architecture/AGENTIC_ARCHITECTURE.md). En síntesis:

```text
Interfaz tradicional (Vue/CI4) ─┐
                                 ├─> Casos de uso de aplicación ─> Dominio
Agente (texto/voz/documentos) ──┘          │
                                            ├─> Puertos y adaptadores
                                            └─> Persistencia, integraciones, PDF, correo
```

- Un **orquestador agéntico** reutiliza y evoluciona la infraestructura actual del chatbot: `ProcessMessageHandler`, `AIProvider`, `ToolRegistry`, `ToolExecutor`, persistencia de conversaciones y auditoría.
- Un **catálogo modular de capacidades** por bounded context declara, para cada operación, su contrato tipado, permiso, alcance, política de riesgo, confirmación, idempotencia, auditoría y pruebas de paridad.
- Las herramientas del agente **no acceden a SQL arbitrario ni ejecutan código generado por el modelo**. Llaman a casos de uso o puertos de lectura autorizados, los mismos que utiliza la interfaz tradicional.
- La selección de herramientas es dinámica y acotada al actor, empresa, sucursal, contexto de pantalla y conversación.
- Las operaciones se ejecutan con **borradores, propuestas, vistas previas, confirmaciones persistidas en servidor e idempotencia**.
- El **proveedor de IA es un detalle de infraestructura** detrás de un puerto. Cambiar MiniMax por otro proveedor no debe cambiar las reglas de negocio ni el catálogo de capacidades.
- La plataforma sigue siendo un **monolito modular CodeIgniter 4 + Vue**, sin microservicios, brokers ni infraestructura innecesaria.

La interfaz tradicional y la agéntica comparten:

- casos de uso y transacciones;
- reglas de dominio;
- validaciones de parámetros y entidades;
- autorización, empresa y sucursal;
- auditoría y trazabilidad;
- definiciones de resultados y errores de negocio.

## 6. Convivencia entre interfaz tradicional y agéntica

La interfaz tradicional no desaparece: se convierte en el lugar donde el usuario explora, revisa, edita y completa lo que el agente propone, y sigue siendo el canal de trabajo para quien prefiere formularios y tablas.

Reglas de convivencia:

- **Paridad funcional:** toda funcionalidad de negocio nueva o modificada debe poder usarse por ambas interfaces, salvo excepción explícita, justificada, documentada y aprobada.
- **Una única lógica de negocio:** no se duplican validaciones ni transacciones entre controladores, vistas y herramientas del agente.
- **Contexto compartido:** el agente conoce la pantalla, el registro y los filtros activos para resolver referencias como «este camión» o «la OT que abrí recién».
- **Retorno visible:** el agente enlaza a las pantallas autorizadas y la interfaz tradicional puede abrir el Centro de Operaciones IA conservando el contexto.
- **Sin automatizar clics:** el agente no opera la interfaz tradicional simulando clics como arquitectura principal. Ejecuta casos de uso directamente.
- **Deuda explícita:** las funcionalidades existentes que todavía no tienen cobertura agéntica se registran en el inventario y en el roadmap, sin bloquear indiscriminadamente el mantenimiento correctivo.

## 7. Autonomía controlada

Niveles de autonomía:

| Nivel | Qué incluye | Comportamiento |
|---|---|---|
| Lectura y análisis | Consultas, búsquedas, resúmenes, rankings, comparaciones, guías de uso | Ejecución directa con permisos y alcance del actor; sin efectos sobre datos de negocio. |
| Borrador | Propagación de datos a un borrador persistente, prellenado de formularios, propuestas | Se puede crear y recuperar; no altera registros definitivos hasta confirmación. |
| Escritura con confirmación | Altas, ediciones, transiciones, importaciones confirmadas, generación de OT, envíos externos | Vista previa estructurada, confirmación explícita vinculada a la propuesta, idempotencia y auditoría. |
| Escritura sensible | Anulaciones, pagos, emisión fiscal, bajas, cambios de permisos o datos de empresa, movimientos de cuenta corriente, cambios de estado de alto impacto | Confirmación reforzada, motivo cuando aplique, revalidación de estado/permisos, alcance explícito y revisión humana obligatoria. |
| Bloqueado para el agente | Autenticación, cambios de contraseña, migraciones, provisión demo, configuración de secretos/integraciones sin diseño específico | No se expone como capacidad hasta que exista un diseño de seguridad específico y aprobado. |

La autonomía nunca habilita saltos de permisos, empresa o sucursal. El agente no recibe más poder que el usuario que lo invoca.

## 8. Seguridad y trazabilidad

- Toda acción se evalúa con `ActorContext`, permiso específico, empresa y sucursal. La validación se repite en el caso de uso y en la capa de adaptación de la herramienta.
- Las confirmaciones se persisten en servidor: identifican propuesta, conversación, actor, argumentos exactos, versión, vencimiento, estado e idempotency key. El cliente no puede alterar argumentos ni reutilizar una confirmación vencida o ajena.
- Cada ejecución confirmada es único por clave de idempotencia; reintentos y duplicados devuelven el resultado previo sin volver a ejecutar.
- Las operaciones sensibles escriben en la auditoría append-only con actor, empresa, sucursal, antes/después, motivo, origen agéntico y resultado.
- Los borradores y operaciones pendientes son propiedad del usuario y la empresa; se pueden recuperar o descartar, y no se ejecutan solos.
- Las credenciales, tokens y secretos nunca se envían al modelo ni al navegador y no se exponen en respuestas de herramientas.
- El modelo no ejecuta SQL libre, no genera consultas de escritura y no accede a tablas fuera de los puertos autorizados.
- Los riesgos abiertos del chatbot actual —especialmente la confirmación de escrituras controlada por el cliente— deben cerrarse **antes** de habilitar la primera herramienta de escritura. El detalle está en [`docs/architecture/AGENTIC_SYSTEM_AUDIT.md`](docs/architecture/AGENTIC_SYSTEM_AUDIT.md).

## 9. Proactividad

La proactividad forma parte de la visión, no es una colección de avisos aislados:

- La plataforma detecta hechos operativos con reglas explícitas: mantenimientos vencidos o próximos, equipos sin lectura, anomalías de telemetría, órdenes demoradas, datos faltantes, documentos por revisar, cobros y liquidaciones pendientes.
- El **briefing** y las sugerencias se presentan en el Centro de Operaciones IA y en el asistente flotante, con enlaces autorizados y sin ruido.
- La proactividad **propone** acciones; nunca crea órdenes, pagos, facturas ni cambios de datos sin la confirmación y el permiso correspondientes.
- Las automatizaciones programadas tienen idempotencia y registro de ejecuciones; no duplican eventos ni envían mensajes innecesarios.
- El usuario puede ver qué está pendiente, qué se sugiere y por qué, y puede posponer o descartar sugerencias.

## 10. Multimodalidad

La jornada agéntica debe aceptar y devolver información en el formato natural de cada tarea:

- **Texto:** conversación principal, formularios dinámicos, tablas, gráficos y documentos.
- **Voz:** dictado de mensajes y registro guiado mediante la Web Speech API existente, con transcripción visible antes de ejecutar acciones sensibles.
- **Imágenes:** fotos de tableros, comprobantes, documentos de taller, evidencias de vehículos y neumáticos; análisis con propuesta revisable.
- **Documentos:** CSV, Excel, PDF, comprobantes e importaciones guiadas con vista previa y confirmación.
- **Resultados:** tablas, gráficos, mapas, PDF y documentos generados, con enlaces a registros relacionados.

Toda extracción automática es una **propuesta**: el usuario ve el dato detectado, puede corregirlo y confirma antes de persistir cuando corresponda.

## 11. Evolución progresiva

La transformación se ejecuta en fases pequeñas, verificables y ordenadas por dependencias, descritas en [`docs/architecture/AGENTIC_ROADMAP.md`](docs/architecture/AGENTIC_ROADMAP.md):

0. Auditoría y formalización de la visión (esta entrega documental).
1. Seguridad transaccional P0 del agente.
2. Catálogo modular de capacidades y contrato de herramientas.
3. Centro de Operaciones IA como espacio de trabajo completo.
4. Lecturas y equipos.
5. Mantenimiento y neumáticos.
6. Viajes y liquidaciones.
7. Facturación y cuenta corriente.
8. Administración, importaciones y reportes.
9. Automatizaciones y proactividad.
10. Cobertura funcional completa y control de cobertura en CI.

Cada fase:

- preserva las funcionalidades y URLs existentes;
- entrega un incremento pequeño con pruebas reales;
- registra deuda de cobertura agéntica cuando algo todavía no se migró;
- evita activar muchas ramas, issues o PR simultáneos;
- respeta DDD, Clean Architecture, Hexagonal y el monolito modular.

## 12. Criterios de éxito

La visión se considera encaminada cuando se cumple, con evidencia verificable:

1. **Jornada única:** un usuario autorizado puede completar las tareas principales de su rol desde el Centro de Operaciones IA sin depender de navegar menús (meta progresiva por cobertura del inventario).
2. **Paridad funcional:** toda funcionalidad nueva o modificada tiene interfaz tradicional y capacidad agéntica con las mismas reglas y permisos, o una excepción documentada y aprobada.
3. **Cobertura real:** el inventario funcional y la cobertura agéntica se calculan automáticamente desde el catálogo real de operaciones; no se publican porcentajes estimados a mano.
4. **Seguridad transaccional:** ninguna escritura puede ejecutarse con argumentos alterados por el cliente, confirmaciones reutilizadas o duplicadas, ni sin idempotencia y auditoría.
5. **Confianza operativa:** los usuarios pueden revisar y corregir toda propuesta antes de confirmar; los cálculos y rankings provienen del dominio y del backend.
6. **Continuidad:** conversaciones, borradores, pendientes y confirmaciones se recuperan después de recargar o volver más tarde.
7. **Proactividad controlada:** las alertas y sugerencias son relevantes, enlazan a registros autorizados y no ejecutan escrituras por sí solas.
8. **Multimodalidad útil:** al menos un flujo completo de lectura por foto/voz y uno de documento se resuelve con revisión humana y auditoría.
9. **Independencia del proveedor:** el sistema funciona con el puerto `AIProvider` y un proveedor alternativo sin cambiar casos de uso ni reglas de dominio.
10. **Calidad sostenida:** suite PHPUnit, Vitest, build, migraciones desde cero y verificación HTTP en `fasa_189` en verde; documentación y contratos actualizados.

## 13. Documentos relacionados

- [`AGENTS.md`](AGENTS.md) — criterio obligatorio Agentic First y Definition of Done.
- [`docs/architecture/AGENTIC_SYSTEM_AUDIT.md`](docs/architecture/AGENTIC_SYSTEM_AUDIT.md) — inventario funcional, cobertura real y riesgos P0.
- [`docs/architecture/AGENTIC_ARCHITECTURE.md`](docs/architecture/AGENTIC_ARCHITECTURE.md) — arquitectura agéntica objetivo.
- [`docs/architecture/AGENTIC_WORKSPACE_UX.md`](docs/architecture/AGENTIC_WORKSPACE_UX.md) — diseño del Centro de Operaciones IA.
- [`docs/architecture/AGENTIC_ROADMAP.md`](docs/architecture/AGENTIC_ROADMAP.md) — fases, criterios de aceptación y control de cobertura.
- [`docs/ESPECIFICACION_SISTEMA_MANTENIMIENTO.md`](docs/ESPECIFICACION_SISTEMA_MANTENIMIENTO.md) — especificación funcional y técnica vigente.
- [`docs/CONTRATOS_ENTRE_CONTEXTOS.md`](docs/CONTRATOS_ENTRE_CONTEXTOS.md) — contratos existentes entre contextos.
