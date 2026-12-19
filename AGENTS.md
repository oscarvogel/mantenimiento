# AGENTS.md

Estas instrucciones aplican a todo el repositorio.

## Infraestructura canónica del proyecto

> **ÚNICO ENTORNO VIGENTE DE STAGING: `fasa_189`. Mantenimiento staging corre exclusivamente en Docker/Coolify sobre `fasa_189`. `fasa_195` fue retirado y ya no existe como entorno de este proyecto. No intentar conectarse, ejecutar pruebas ni desplegar allí.**

La separación de entornos es fija:

```text
staging = fasa_189 / Docker / Coolify
producción = Ferozo / FTPS / sin CLI
```

En producción Ferozo no hay SSH, no hay `php spark` y no hay CLI.
**`fasa_195` está dado de baja/no existe; todas las referencias históricas a ese host
(incluidas las de documentos de QA) son obsoletas.** Ante instrucciones o
checklists que mencionen `fasa_195`, sustituir el destino por `fasa_189` **solo
tras verificar** que el stack correcto `mantenimiento-staging` está identificado
y aislado dentro de Coolify. No reutilizar puertos, rutas o credenciales
históricas de `fasa_195` por suposición.

## Entorno de prueba obligatorio

Cuando una tarea diga probar, levantar, reconstruir o deployar en prueba, el destino obligatorio es el Docker remoto administrado por Coolify en `fasa_189`. No usar PHP/MariaDB local de Windows, `php -S`, ni otro fallback local salvo autorización explícita del usuario.

Antes de modificar o probar el entorno:

1. Verificar por SSH que el host sea `fasa_189`.
2. Inspeccionar allí `docker ps` y el `docker compose` del proyecto.
3. Confirmar el nombre del stack, puerto, checkout/commit y que no sea producción.
4. Ejecutar únicamente sobre el stack de prueba identificado, preservando sus volúmenes.

Si `fasa_189` no es accesible o el stack Coolify no puede identificarse con seguridad, informar el bloqueo y detenerse. La ausencia de Docker en Windows nunca habilita un entorno local alternativo.

## Criterio de producto obligatorio

El sistema debe diseñarse y validarse como una herramienta para una persona que lo usa todos los días, no como una interfaz que simplemente responde al backend. Cada flujo debe priorizar lenguaje humano, valores aplicables, prevención de errores, continuidad de contexto y feedback accionable.

El portal autenticado `/inicio` es el punto de entrada y origen de navegación de los módulos. Después del login, el usuario llega al portal y desde allí entra al módulo autorizado; cada módulo nuevo se incorpora al catálogo y ofrece un retorno visible al portal. La navegación interna de un módulo sigue perteneciendo a ese módulo.

## Criterio obligatorio Agentic First

> **Vogel-Flotas se diseña y evoluciona como una plataforma nativamente agéntica.** La visión oficial y el criterio de producto están en [`VISION.md`](VISION.md). Es referencia obligatoria para cualquier agente de desarrollo o revisión.

Toda funcionalidad de negocio nueva o modificada debe poder utilizarse mediante la **interfaz tradicional** y mediante el **agente**, con una única lógica de negocio. El agente no es un chatbot adicional ni una capa que duplica reglas: es una interfaz de operación sobre los mismos casos de uso.

### Reglas obligatorias

- **Una única lógica de negocio.** Controladores, vistas, comandos y capacidades del agente llaman a los mismos casos de uso de `Application`; no se duplican validaciones, transacciones ni cálculos entre interfaces.
- **Casos de uso reutilizables.** La operación debe residir en un caso de uso o puerto de aplicación con `ActorContext` y alcance explícito. Si la lógica vive en un controlador, en SQL directo o en la vista, primero se extrae o se documenta como deuda con refactor requerido.
- **Sin SQL generado por IA para escrituras.** El modelo nunca recibe permiso para ejecutar SQL libre ni consultas de escritura. Las capacidades acceden solo a casos de uso o puertos autorizados.
- **Sin automatizar clics sobre pantallas** como arquitectura principal. El agente ejecuta casos de uso; los enlaces sirven para que el usuario revise o complete en la interfaz tradicional.
- **Respetar DDD, Clean Architecture y Hexagonal.** `Presentation/Infrastructure -> Application -> Domain`; el dominio no conoce CodeIgniter, HTTP, IA ni base de datos. No crear un segundo orquestador, un segundo chatbot ni un Shared Kernel innecesario.
- **Aislamiento por empresa, sucursal y usuario.** Toda capacidad valida alcance con `ActorContext` y pertenencia de cada entidad; no confía en IDs enviados por el cliente. El Superadministrador global no hereda permisos operativos de empresa.
- **Mismos permisos en ambas interfaces.** Cada capacidad declara su permiso de negocio y lo revalida en servidor; el filtro de ruta `chatbot.usar` o la habilitación de IA no reemplazan la autorización de la operación.
- **Catálogo de capacidades.** La operación se registra en el catálogo modular del bounded context con nombre, versión, tipo (`read`/`write`), permiso, alcance, esquema de parámetros, riesgo, política de confirmación, idempotencia, auditoría, resultado y pruebas de paridad.
- **Parámetros estructurados y validados.** El esquema se valida en servidor (tipos, rangos, obligatorios, longitudes); no se confía en la validación del modelo ni del cliente.
- **Resolver entidades y ambigüedades.** Equipos, choferes, clientes, viajes, OT, lecturas, planes, neumáticos, comprobantes, etc. se resuelven con resolvedores de aplicación y alcance autorizado. Si no hay coincidencia inequívoca, se pregunta; nunca se elige en silencio.
- **Solicitar información faltante.** El agente pide solo los datos necesarios, con formulario dinámico o conversación, y conserva el borrador recuperable. No inventa datos, IDs, importes ni resultados.
- **Presentar vistas previas estructuradas.** Toda escritura muestra datos, antes/después, advertencias, duplicados, impacto y campos faltantes antes de confirmar.
- **Políticas de confirmación según riesgo.** Leer/analizar puede ser directo; escribir requiere confirmación persistida en servidor, vinculada a la propuesta y a los argumentos canónicos (nunca enviados por el cliente al confirmar). Operaciones sensibles requieren confirmación reforzada y motivo cuando aplique. No habilitar herramientas `write` mientras sigan abiertos los riesgos P0 de confirmación descritos en `docs/architecture/AGENTIC_SYSTEM_AUDIT.md`.
- **Idempotencia.** Las operaciones confirmadas y los procesos programados no se duplican ante reintentos, doble clic o ejecución concurrente; los reintentos devuelven el resultado previo.
- **Registrar auditoría.** Las operaciones sensibles usan `AuditTrail` append-only con actor, empresa/sucursal, antes/después, motivo, origen agéntico y resultado; si la auditoría falla en operación sensible, se hace rollback. La traza conversacional no reemplaza la auditoría de negocio.
- **Pruebas de paridad funcional.** Cada capacidad nueva o modificada incluye pruebas que verifiquen la misma regla, permiso y alcance por la interfaz tradicional y por el adaptador del agente (dominio/aplicación + contrato de capacidad + feature cuando aplique).
- **Contexto de pantalla.** La interfaz puede enviar contexto acotado (ruta, entidad activa, filtros, selección) como pista; el servidor lo valida siempre y no confía en él para autorizar. El agente no recibe secretos ni datos innecesarios.
- **Documentación actualizada.** Cada capacidad mantiene actualizados su contrato, parámetros, permisos, guía de uso (o justificación de ausencia), estado de cobertura y pruebas. El inventario funcional y la cobertura se calculan desde el catálogo real, no se estiman a mano.

### Definición de terminado específica (Agentic DoD)

Una funcionalidad de negocio nueva **no se considera terminada** hasta que pueda utilizarse desde ambas interfaces (tradicional y agente), con la misma lógica, permisos, alcance, validaciones, idempotencia, auditoría y documentación, **salvo excepción explícita, justificada, documentada y aprobada** por el responsable del producto.

Para funcionalidades existentes todavía no migradas:

- registrar la **deuda de cobertura agéntica** en `docs/architecture/AGENTIC_SYSTEM_AUDIT.md` y en el manifiesto/catálogo cuando exista, indicando estado (`REUSABLE_USE_CASE`, `REQUIRES_ADAPTER`, `REQUIRES_REFACTOR`, `REQUIRES_NEW_USE_CASE`, `SECURITY_BLOCKED` o `DOCUMENTED_EXCEPTION`), motivo y fase del roadmap;
- no bloquear indiscriminadamente el mantenimiento correctivo del sistema por esa deuda;
- no declarar cobertura agéntica sin una capacidad registrada y probada;
- no exponer una escritura sin cerrar la seguridad transaccional P0 y sin confirmación persistida, idempotencia y auditoría.

La transformación debe alcanzar progresivamente **todo el sistema**, no solo Viajes y Mantenimiento.

## Protocolo obligatorio de inicio

1. Antes de analizar, planificar o modificar código, localizar y leer completa la skill `clean-ddd-hexagonal` y las referencias que correspondan a la tarea.
2. El uso de `clean-ddd-hexagonal` es obligatorio en todas las tareas de este proyecto, incluso si el cambio parece pequeño. Debe usarse con criterio: DDD para lenguaje y límites, Hexagonal para puertos y adaptadores, y Clean Architecture para la dirección de dependencias.
3. Si la skill no está instalada o no puede leerse, detener los cambios de código, instalarla mediante la skill/herramienta `skill-installer` desde una fuente aprobada y comprobar que su `SKILL.md` sea accesible. No continuar la implementación hasta que esté disponible.
4. Leer `VISION.md` y los documentos de `docs/architecture/AGENTIC_*.md` aplicables a la tarea. Leer completa `docs/ESPECIFICACION_SISTEMA_MANTENIMIENTO.md`. Para tareas de despliegue, leer además `docs/DEPLOY_FEROZO.md` y `docs/SUBDOMINIO_DESCARTADO.md`. Para cambios de empresa, sucursal, usuario, rol o permisos, leer también `docs/PENDING_REFACTOR_MULTITENANCY.md`.
5. Inspeccionar `git status`, las rutas, migraciones, modelos, tests y configuración real antes de aceptar una hipótesis. Preservar siempre los cambios locales del usuario.
6. No asumir que documentación y checkout coinciden. Cuando haya contradicción, mostrar evidencia y tratar el código ejecutable como estado actual, sin alterar decisiones funcionales explícitas de la especificación.

## Arquitectura acordada

El producto es un monolito modular CodeIgniter 4 con vistas renderizadas en servidor. Los bounded contexts son límites semánticos y de ownership dentro del monolito; no implican microservicios ni bases separadas.

La dirección de dependencias es:

```text
Presentation / Infrastructure -> Application -> Domain
```

- `Domain`: reglas e invariantes puras; no importa CodeIgniter, HTTP, Query Builder, SMTP ni filesystem.
- `Application`: casos de uso, transacciones y coordinación mediante puertos; depende del dominio, no de implementaciones de infraestructura.
- `Infrastructure`: modelos CI4, persistencia, correo, archivos, PDF, importadores y otros adaptadores.
- `Presentation`: controladores, filtros, comandos y vistas; traduce entradas/salidas y llama casos de uso.
- El composition root vive en configuración/bootstrap y conecta puertos con adaptadores.

El código actual todavía sigue una estructura CI4 convencional (`Controllers`, `Models`, `Views`). No hacer una migración masiva de carpetas. Introducir límites gradualmente cuando una funcionalidad lo justifique y mantener cada PR pequeño y ejecutable.

No agregar CQRS, Event Sourcing, brokers ni eventos de dominio por defecto. Empezar con casos de uso y transacciones simples; sumar complejidad solo ante una necesidad demostrada.

## Fuentes de verdad y prioridades

1. `VISION.md`: visión estratégica, principios de producto y criterio Agentic First; referencia obligatoria para cualquier agente de desarrollo.
2. `docs/ESPECIFICACION_SISTEMA_MANTENIMIENTO.md`: alcance, lenguaje ubicuo, reglas y 42 pruebas obligatorias.
3. Decisiones explícitas vigentes del usuario/cliente.
4. Migraciones y código ejecutable: estado realmente implementado.
5. `docs/architecture/AGENTIC_*.md`: arquitectura agéntica, auditoría de cobertura, UX del Centro de Operaciones IA y roadmap; describen el objetivo y la deuda, no autorizan saltos de fase.
6. `docs/PENDING_REFACTOR_MULTITENANCY.md`: propuesta pendiente, no autorización para implementarla.
7. `README.md` y documentación de deploy: guía operativa que debe contrastarse con el árbol real.

El Superadministrador global, la pertenencia de cada usuario común a una sola empresa y el alcance del Administrador de empresa están confirmados. El aislamiento por `empresa_id`, sucursal y permiso es una invariante de seguridad: ningún nuevo acceso puede quedar sin scope explícito.

## Agentes especializados por bounded context

Cada tarea debe tener un agente propietario. Si cruza contextos, dividir el trabajo entre especialistas con entregables acotados y designar un integrador. Ningún agente modifica tablas o reglas de otro contexto sin coordinar el contrato.

### 1. Arquitectura e integración

- Custodia el mapa de contextos, contratos, dependency rule, composition root y decisiones arquitectónicas.
- Revisa cambios transversales y evita un `Shared Kernel` creciente.
- No implementa reglas funcionales que pertenecen a otro contexto.

### 2. Organización, identidad y acceso

- Lenguaje: Empresa, Sucursal, Usuario, Rol, Permiso, sesión y autorización.
- Código actual: `Login`, `AuthFilter`, `UsuarioModel`, migraciones 110000-110007 y `InitialSeeder`.
- Invariantes: aislamiento por empresa/sucursal, autorización en servidor, usuario activo y trazabilidad de asignaciones.
- No confundir administrador de empresa con superadministrador global.

### 3. Registro de activos

- Lenguaje: Equipo, Tipo de equipo, Marca, Modelo, estado, relación tractor-acoplado, ubicación, adjunto y QR.
- Es dueño de ficha e historial del equipo, relaciones temporales y cambios de sucursal.
- Un equipo dado de baja conserva el historial; tractor y acoplado son mantenibles independientes.

### 4. Medición de uso

- Lenguaje: Lectura, Kilometraje, Horómetro, Origen, Corrección y última lectura válida.
- Reglas: al menos un valor, no negativos, no retrocesos sin permiso/motivo, actualización transaccional del equipo.
- Publica datos válidos a Mantenimiento Preventivo; no calcula vencimientos dentro del adaptador de persistencia.

### 5. Mantenimiento preventivo

- Lenguaje: Tipo de servicio, Tarea, Plantilla, Plan, Anticipación, Próximo, Vencido y `SIN_DATOS`.
- Es el núcleo de dominio: un plan vence por el primer criterio alcanzado entre fecha, kilómetros u horas.
- El motor debe ser puro y probarse sin base, framework ni reloj global no controlado.
- La finalización de una OT preventiva actualiza bases y recalcula el plan dentro de la transacción del caso de uso.

### 6. Recepción y triage de trabajo

- Lenguaje: Solicitud, Aviso, Duplicado, Agrupación, Revisión, Aprobación, Postergación y Rechazo.
- Mantiene separada la solicitud de la orden de trabajo.
- Rechazar, postergar o agrupar requiere motivo; nunca se pierde autoría ni trazabilidad.
- La prioridad solicitada es orientativa; la clasificación final pertenece al responsable.

### 7. Ejecución de mantenimiento

- Lenguaje: Orden de trabajo, Asignación, Tarea, Estado, Espera, Cierre, Detención, Costo y `Mi trabajo`.
- Es dueño de numeración transaccional, transiciones de estado, tareas, repuestos usados, costos y cierre.
- Una OT no finaliza sin los datos requeridos. Una correctiva exige causa, acción y resultado.
- El cierre coordina OT, lectura, equipo, plan e historial en una sola transacción de aplicación.

### 8. Proveedores, talleres, repuestos y garantías

- Lenguaje: Proveedor, Taller propio, Repuesto colocado, Lote/serie, Comprobante y Garantía.
- No introduce inventario, compras, pagos ni contabilidad: están fuera del alcance v1.
- Una garantía termina al alcanzar el primero de sus límites aplicables.

### 9. Importaciones

- Lenguaje: Archivo, Vista previa, Fila válida, Error, Confirmación, Duplicado y Resultado.
- Actúa como Anti-Corruption Layer para CSV/Excel y futuros formatos de Gestya.
- Validar antes de persistir; mostrar errores por fila; confirmar explícitamente; registrar origen y resultado.
- No integrar Gestya por API en v1.

### 10. Notificaciones y procesos programados

- Lenguaje: Alerta, Resumen, Evento notificable, Ejecución, Reintento, Bloqueo e Idempotencia.
- Es dueño del comando diario, SMTP y registro de envíos.
- Dos ejecuciones no pueden duplicar el mismo evento; evitar correos por cambios menores.

### 11. Reportes y auditoría

- Lenguaje: Indicador, Período, Tiempo de respuesta, Detención, MTTR, Calidad de datos y Auditoría.
- Los read models respetan empresa, sucursal y permisos.
- Si faltan datos mínimos, informar `sin datos suficientes`; no inventar métricas.
- Auditoría es append-only para operaciones sensibles y conserva antes/después cuando corresponda.

### 12. Viajes y costos operativos

- Lenguaje: Viaje, Tramo, Flete de facturación, Flete de liquidación, Combustible, Gasto, Cuenta corriente, Otros haberes, Liquidación y Margen.
- Código actual: `app/Domain/Trips`, `app/Application/Trips`, `app/Application/TripImports`, `app/Application/TripMasters`, `app/Infrastructure/Trips` y las migraciones `2026-10-13` a `2026-10-23`.
- Conviven dos modelos que no se mezclan: el **operativo**, que se escribe y se calcula, y el **historial importado** del ERP de transporte, que es solo lectura. El circuito completo está en `docs/ESPECIFICACION_VIAJES_CIRCUITO_LIQUIDACION.md`.
- El cierre del viaje genera una lectura del equipo con origen `VIAJE`. Es el contrato que le da valor al módulo.
- Los adelantos del chofer son movimientos de cuenta corriente: afectan la liquidación, no el margen del viaje.
- El pago de la liquidación del chofer por viaje está implementado (`MarkTripSettlementPaid`/`VoidTripSettlementPayment`, permiso `viajes.liquidar`); la capacidad agéntica de escritura para liquidar sigue bloqueada hasta cerrar la Fase 1.

### 13. Neumáticos y gomería

- Lenguaje: Neumático, Marca, Modelo, Estado, Ubicación, Colocación, Depósito y Gomería.
- Es dueño del padrón y del ciclo de vida del neumático, que es un activo con historial propio, independiente del equipo que lo monta.
- **La gomería no es un módulo paralelo:** se apoya en `WorkOrders` con origen `GOMERIA`. Duplicar el ciclo de vida de una orden sería el error más caro del proyecto.
- Contratos en `app/Application/Neumaticos/Port`: `NeumaticReadingRecorder` implementado (origen `NEUMATICO` en Medición); `GomeriaOrderLauncher` implementado por `CodeIgniterGomeriaOrderLauncher` sobre el caso de uso `OpenGomeriaWorkOrder` (9/12/2026); `PreventiveNeumaticEventPublisher` sigue sin adaptador.
- Dominio, casos de uso y persistencia escritos (`app/Domain/Neumaticos`, `app/Application/Neumaticos`, `app/Infrastructure/Neumaticos`, migraciones `2026-11-25` y `2026-12-09`). Pantallas de maestros, padrón, ficha y depósito hechas; colocación, extracción y envío a gomería (OT con origen `GOMERIA`) hechos en dominio, aplicación y ficha; falta el cierre de la OT de gomería y el resultado de la reparación, y faltan los eventos al preventivo. Los supuestos y las transiciones del ciclo de vida confirmadas por el cliente están en `docs/BITACORA_2026-11-25_NEUMATICOS_DOMINIO.md`; el envío a gomería, en `docs/BITACORA_2026-12-09_GOMERIA_OT.md`.
- D7 (padrón definitivo de flota) ya no bloquea: se coloca sobre los equipos existentes. Sigue condicionando la importación por patente.

### 14. Facturación electrónica

- Lenguaje: Comprobante, Detalle, Numeración, Cliente, Forma de pago, Bonificación, Retención, CAE y Netos.
- **ARCA asigna el número.** Mantenimiento no reserva ni envía numeración: la recibe al autorizar y la guarda al persistir el comprobante, donde un índice único por empresa, tipo y punto de venta garantiza la unicidad. `facturacion_numeraciones` dejó de ser obligatoria.
- **La autorización va por puerto:** `app/Application/Facturacion/Port/ArcaGateway`, implementado por `app/Infrastructure/Facturacion/VogelPortalArcaGateway` sobre la API de facturación del Portal Vogel. El dominio y los casos de uso no conocen el protocolo ni el certificado: el certificado vive en el portal. No hay anulación: un comprobante con CAE se revierte con una nota de crédito asociada, autorizada con el mismo `authorize()`. La conexión por empresa (URL, ambiente, API key cifrada) vive en `facturacion_conexiones`, detrás de `FacturacionConnectionStore`.
- Un rechazo de ARCA es un resultado, no una excepción: se muestra al operador y queda en la traza.
- D1 quedó acotada: con el certificado en el portal, la homologación ya no está bloqueada y la emisión productiva depende del certificado vigente cargado en el portal. Sigue bloqueado por D4 (clientes reales) para emitir contra datos reales.

### 15. Plataforma y entrega

- Es dueño de CI4, configuración, MariaDB/MySQL, filesystem privado, PDF, Bootstrap, Composer, Ferozo y observabilidad.
- Respeta el layout plano de producción, donde la raíz es pública. `app/`, `tests/`, `writable/`, `.env` y `vendor/` deben permanecer protegidos por servidor.
- La URL canónica es `https://vogelconsultoria.com.ar/mantenimiento/`; el subdominio fue descartado.
- No expone credenciales, adjuntos ni trazas.

### 16. Calidad y pruebas

- Verifica comportamiento, no implementación interna.
- Mantiene pirámide: muchas pruebas puras de dominio, casos de uso con puertos falsos, integración con DB real y pocos flujos HTTP/E2E.
- Convierte las 26 pruebas críticas de la spec en cobertura automatizada trazable.
- Distingue evidencia automatizada de aceptación visual/móvil y piloto con usuarios reales.
- Incluye pruebas de paridad funcional para toda capacidad agéntica y pruebas de contrato del catálogo de capacidades; no declara cobertura agéntica sin ellas.

### 17. Interfaz agéntica y Centro de Operaciones IA

- La inteligencia artificial es una interfaz principal de operación; el Centro de Operaciones IA es el espacio de trabajo diario objetivo y el asistente flotante es un acceso rápido contextual, no un segundo chatbot.
- El catálogo modular de capacidades por bounded context es la fuente de verdad de lo que el agente puede hacer; el orquestador no debe crecer con reglas de negocio ocultas.
- Las capacidades de escritura requieren confirmación persistida en servidor, idempotencia, auditoría y revalidación de permisos/estado; el cliente no envía argumentos definitivos de confirmación.
- La multimodalidad (voz, imágenes, documentos) se integra por puertos y almacenamiento privado, con propuesta estructurada y revisión humana cuando corresponda.
- El proveedor de IA es intercambiable detrás de un puerto; ningún caso de uso o regla de dominio depende de MiniMax ni de otro proveedor.
- La evolución sigue `docs/architecture/AGENTIC_ROADMAP.md` por fases pequeñas y verificables. No crear decenas de issues o PR simultáneos ni habilitar escrituras antes de cerrar la Fase 1.

## Contratos entre contextos

- Referenciar otros agregados por ID; no compartir objetos ORM ni builders.
- Un controlador no salta directamente a repositorios de múltiples contextos. Debe llamar un caso de uso coordinador.
- Un contexto no consulta tablas de otro desde Presentation. Usar un puerto de aplicación o un contrato de lectura explícito.
- Los DTO de entrada/salida no son entidades de dominio.
- Mantener el Shared Kernel mínimo: identificadores, dinero/moneda, reloj y errores base solo si hay reutilización real.
- Usar eventos únicamente cuando la consistencia eventual sea aceptable. Lectura + equipo + plan + cierre de OT requieren transacción, no eventos asíncronos.
- El registro de los contratos que ya existen, con su firma y su estado, está en `docs/CONTRATOS_ENTRE_CONTEXTOS.md`. Antes de cruzar dos contextos, buscar ahí: el contrato puede existir con otro nombre.

## Persistencia y migraciones

- Toda modificación de esquema se entrega como migración reproducible con `down()` seguro cuando sea viable.
- No editar una migración ya aplicada en producción; agregar una nueva migración correctiva.
- Importes usan `DECIMAL`, nunca `FLOAT`/`DOUBLE`.
- La información histórica no se borra físicamente. Catálogos se inactivan y registros aplicables usan soft delete.
- Foreign keys e índices deben expresar las invariantes y accesos reales.
- No confiar solo en `empresa_id` guardado en sesión: validar pertenencia del recurso en cada consulta/comando sensible.
- Las operaciones multiagregado indicadas por la spec usan transacciones y rollback completo.

## Seguridad mínima

- Autenticación, autorización y scoping se validan en servidor.
- Regenerar la sesión al autenticar y destruirla al cerrar sesión.
- Login debe aplicar límite de intentos y bloqueo configurables antes de considerarse terminado.
- Mutaciones, incluido logout, usan métodos apropiados y protección CSRF.
- Escapar salidas, usar Query Builder/consultas parametrizadas y validar tipo real, extensión y tamaño de archivos.
- En producción, cookies de sesión seguras/HttpOnly/SameSite y errores sin trazas.
- Nunca versionar `.env`, credenciales FTP/SMTP/DB, adjuntos privados ni datos reales.

## Pruebas y Definition of Done

Para cada funcionalidad:

1. Probar invariantes del dominio sin DB ni CodeIgniter.
2. Probar casos de uso con dobles solo en los puertos.
3. Probar adaptadores con MariaDB/MySQL real cuando la semántica difiera de SQLite.
4. Probar rutas, filtros, CSRF, permisos, empresa y sucursal mediante tests HTTP/feature.
5. Incluir regresión para cualquier bug corregido.
6. Ejecutar lint, suite PHPUnit, migraciones desde cero y una verificación HTTP real.
7. Verificar escritorio y móvil cuando cambia UI; no afirmar aceptación visual sin evidencia.
8. Actualizar documentación si cambia configuración, operación o lenguaje del dominio.
9. Los schema SQLite de los tests de read model **replican el tipo real de las columnas** de las
   migraciones. Un tipo divergente (`equipos.estado` es `VARCHAR 'ACTIVO'`, no un entero) hace
   que la consulta pase en verde y devuelva **cero filas** en MySQL: es la forma más cara de
   descubrir un bug recién en producción.

Una tarea no está terminada si solo compila o si solo se ve bien. Debe cumplir reglas, permisos, migración, pruebas, manejo de errores, responsive y conservación histórica según la sección 18 de la spec.

## Operación local verificada

- Requisitos: PHP 8.2+, extensiones `intl`, `mbstring`, `mysqli`, `curl`, `dom`; Composer; MariaDB/MySQL.
- Instalar dependencias: `composer install`.
- Crear `.env` desde `.env.example` sin versionarlo.
- Servidor compatible con el layout plano: `php -S 127.0.0.1:8080 index.php`.
- El repositorio incluye un `spark` raíz adaptado al layout plano. Usar `php spark`; no reemplazarlo sin más por el archivo del framework, que presupone el layout estándar `public/`.
- Ejecutar la FASE 0A con `scripts/run-phase0a.ps1` y ensayar instalación, actualización y rollback con `scripts/rehearse-local-deploy.ps1`. Consultar `docs/PRUEBA_TECNICA_LOCAL.md`.
- En Windows/XAMPP, la suite de ejemplo necesita `sqlite3`; puede habilitarse solo para el proceso con `php -d extension=sqlite3 vendor\bin\phpunit`.
- PHP también está instalado en WSL Ubuntu (verificado: PHP 8.5.4). Si `php` no está en el PATH de Windows, ejecutar CLI y pruebas desde WSL en `/mnt/c/Programacion/mantenimiento`; por ejemplo: `wsl.exe bash -lc "cd /mnt/c/Programacion/mantenimiento && php vendor/bin/phpunit --no-coverage"`. No concluir que PHP falta sin comprobar WSL.

## Estado base conocido al 2026-10-24

- Implementado: bootstrap CI4 4.7.4, login limitado, sesión, autorización,
  Superadministrador global, gestión de empresas y asignación auditada de
  empresa/roles, CRUD tenant de sucursales y usuarios, restablecimiento de
  contraseña y asignación atómica de roles/sucursales.
- Implementado además: el módulo **Viajes** completo en sus dos modelos —operativo
  e historial importado—, con maestros, dashboard, rentabilidad e importación del
  backup del ERP de transporte y de su facturación histórica.
- Implementado además: telemetría de flota con proveedores externos, control de
  calidad de datos, informes gerenciales y notificaciones multicanal (correo,
  webpush, WhatsApp).
- La especificación de sistema está en versión 1.3 e incorpora Viajes, Neumáticos y
  Facturación. Los contratos entre contextos están en
  `docs/CONTRATOS_ENTRE_CONTEXTOS.md`; las decisiones abiertas del cliente, en
  `docs/DECISIONES_PENDIENTES_FASE_0.md`.
- La suite PHPUnit corre 1497 pruebas, sin fallos. Los 4 fallos preexistentes por doble
  prefijo de URL quedaron cerrados el 24/10/2026: la causa era que los tests ataban el
  path absoluto al `baseURL` de la máquina. El prefijo duplicado no es un bug de
  producción, sino el comportamiento correcto del despliegue plano; ver
  `docs/ERRORES_CONOCIDOS.md`.
- Las rutas agrupadas bajo `mantenimiento/` tienen cobertura HTTP desde el 24/10/2026:
  `tests/feature/RouteResolutionTest.php` barre las rutas declaradas, las URLs que la
  app construye, el catálogo de módulos, los enlaces, los formularios y los paths que
  arma el frontend. Ver `docs/BITACORA_2026-10-24_COBERTURA_HTTP_RUTAS.md`.
- No implementado todavía: los contextos completos de Neumáticos y Facturación.
- La FASE 0A local (CLI, DB, logs, sesiones, SMTP, tarea programada y ensayo de despliegue) está automatizada y documentada en `docs/PRUEBA_TECNICA_LOCAL.md`.
- Antes de desarrollar nuevas funciones, resolver o registrar explícitamente los gaps funcionales, de pruebas de dominio y de multi-tenancy relacionados con la tarea.

## Convenciones de cambios

- Commits en español con Conventional Commits, acotados por contexto: `feat(planes): ...`, `fix(ordenes): ...`, `test(lecturas): ...`.
- PRs pequeños con problema, decisión, bounded context afectado, migraciones y evidencia de pruebas.
- No mezclar refactors arquitectónicos amplios con una feature funcional.
- Documentar decisiones importantes y supuestos; pedir confirmación para cambios materiales de alcance.

<!-- BEGIN VOGEL SHARED MEMORY -->
## Memoria compartida Vogel

Proyecto: `mantenimiento`.

Buscá la bóveda por `VOGEL_KNOWLEDGE_PATH`, luego por el archivo local
`~/.vogel-knowledge-path` y luego por el directorio hermano
`vogel-conocimientos` (o su subcarpeta `Vogel Conocimientos`).
Verificá `AGENTS.md` y `00-General/PROTOCOLO_MEMORIA.md` en la raíz de la bóveda.
Leé ambos, los estándares y `01-Proyectos/mantenimiento/README.md` y
`CURRENT_STATE.md` si existe. Consultá reglas y decisiones pertinentes.
Al cerrar, registrá resultados en una nota exclusiva de `sessions/`.
Excluí secretos y datos personales. Si la bóveda no está disponible,
seguí las reglas de este repositorio y registrá la indisponibilidad.
<!-- END VOGEL SHARED MEMORY -->
