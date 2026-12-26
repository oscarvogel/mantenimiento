# Especificación funcional y técnica

## Sistema de gestión de mantenimiento de equipos

**Versión:** 1.4  
**Fecha:** 17 de diciembre de 2026  
**Estado:** Documento base para desarrollo  
**Objetivo:** definir la primera versión operativa del sistema y evitar interpretaciones ambiguas de alcance.

> **Cambio de alcance 1.4 (17 de diciembre de 2026).** Se formaliza el criterio **Agentic First**: toda funcionalidad de negocio nueva o modificada debe poder operarse desde la interfaz tradicional y desde el agente, con una única lógica de negocio, mismos permisos y alcance, confirmación persistida e idempotencia en escrituras y pruebas de paridad. La visión oficial está en `VISION.md`; la arquitectura, auditoría, UX y roadmap están en `docs/architecture/AGENTIC_*.md`; el criterio obligatorio de desarrollo está en `AGENTS.md`. Esta versión **no modifica las reglas de negocio vigentes** de los módulos existentes.

> **Cambio de alcance 1.3 (24 de octubre de 2026).** Se reconcilia la especificación con el módulo de Viajes ya
> implementado. 5.13 pasa a describir los dos modelos que conviven —el modelo operativo y el historial importado—
> con sus tablas reales; 2.2 saca de "fuera de alcance" la cuenta corriente por viaje y la liquidación del chofer, que
> ya existen, y deja solo la aprobación y el pago; 15 marca el estado real de las etapas. El detalle está en
> `CONTRATOS_ENTRE_CONTEXTOS.md` y `DECISIONES_PENDIENTES_FASE_0.md`.

> **Cambio de alcance 1.2 (6 de octubre de 2026).** Se incorporan tres dominios que la versión 1.1 excluía: neumáticos y gomería (secciones 5.12, 6.11, 11), viajes, combustible y gastos operativos (5.13, 6.12, 11) y facturación electrónica (5.14, 6.13, 11). El detalle del cambio, el mapa de contextos y los contratos entre ellos están en `PLAN_AMPLIACION_NEUMATICOS_VIAJES_FACTURACION.md`. La ampliación fue solicitada por el cliente.

**Criterio de diseño:** la versión 1.1 incorpora el contraste realizado con sistemas CMMS y de mantenimiento de flotas consolidados, además de problemas de adopción informados por usuarios de mantenimiento. Se prioriza un circuito simple, móvil y trazable antes que una acumulación de funciones administrativas.

---

## 1. Objetivo del sistema

Desarrollar una aplicación web para administrar el mantenimiento preventivo y correctivo de una flota compuesta por:

- Camiones y tractores.
- Acoplados y semirremolques.
- Máquinas.
- Vehículos livianos.
- Otros tipos de equipo que puedan incorporarse posteriormente.

El sistema deberá permitir conocer qué mantenimientos están próximos o vencidos, emitir órdenes de trabajo, registrar los trabajos y repuestos utilizados y consultar el historial completo de cada equipo.

La solución debe admitir varias sucursales y aproximadamente cinco o seis usuarios en la primera etapa, sin establecer límites artificiales que impidan su crecimiento.

---

## 2. Alcance de la primera versión

### 2.1 Funciones incluidas

1. Empresas y sucursales.
2. Usuarios, roles y acceso por sucursal.
3. Catálogo general de equipos.
4. Tipos de equipo configurables.
5. Relación temporal entre tractores y acoplados.
6. Registro manual de kilometraje y horómetro.
7. Importación básica de equipos y lecturas mediante CSV o Excel.
8. Tipos de servicio, tareas y plantillas de mantenimiento.
9. Planes preventivos por fecha, kilómetros, horas o una combinación de criterios.
10. Cálculo de mantenimientos próximos y vencidos.
11. Órdenes de trabajo para taller propio o proveedor externo.
12. Impresión y generación de PDF de órdenes de trabajo.
13. Registro de diagnóstico, trabajos realizados, repuestos y costos.
14. Información básica para seguimiento de garantías.
15. Historial de mantenimiento por equipo.
16. Panel de control y reportes básicos.
17. Alertas por correo electrónico.
18. Archivos adjuntos.
19. Auditoría de operaciones importantes.
20. Solicitudes de mantenimiento o fallas separadas de las órdenes de trabajo.
21. Revisión, aprobación, postergación, agrupación y rechazo justificado de solicitudes.
22. Asignación de responsable y seguimiento de tiempos de atención.
23. Comentarios y novedades cronológicas dentro de solicitudes y órdenes.
24. Acceso rápido desde teléfono para informar una falla con fotografía.
25. Identificación del equipo mediante código QR como facilidad de acceso, sin requerir una aplicación nativa.
26. Neumáticos como activo con ciclo de vida propio, ubicación por posición, gomería y depósito.
27. Viajes por unidad con odómetro, tramos, combustible y gastos, que actualizan la lectura del equipo de forma automática.
28. Facturación electrónica de ventas con autorización ante ARCA —el número lo asigna ARCA y se guarda al autorizar, con unicidad por empresa, tipo y punto de venta— e ingresos por unidad.
29. Costo operativo por equipo y costo de mantenimiento por equipo, en la misma consulta.

### 2.2 Fuera de alcance

No forman parte de esta primera versión:

- Integración directa con Gestya u otros sistemas mediante API.
- Gestión integral de choferes y documentación del personal.
- GPS, telemetría o captura automática de lecturas.
- Alertas por WhatsApp.
- Aplicación móvil nativa.
- Trabajo sin conexión u operación offline.
- Portal para proveedores externos.
- Presupuestos y autorizaciones de reparación avanzadas.
- Costos presupuestados versus reales avanzados.
- Gestión comercial de clientes: existe el padrón canónico que comparten los viajes y las importaciones, pero no hay módulo de clientes con saldo, límite de crédito ni cobranzas.
- Cuentas corrientes de proveedores, cobranzas, cheques, bancos y caja.
- Nómina de choferes y pagos bancarios.
- Aprobación y pago de liquidaciones de chofer: el importe a liquidar se calcula, se muestra y queda guardado al cerrar el viaje, pero no se aprueba ni se paga desde el sistema.
- Integración con un sistema contable o de facturación externo al sistema. La facturación electrónica de 5.14 es la del sistema propio.

El inventario que sí se incluye es exclusivamente el de depósitos de neumáticos (5.12). El resto de inventario, compras y cuentas corrientes de proveedores siguen fuera de alcance.

Estas funciones podrán desarrollarse posteriormente mediante presupuestos separados.

### 2.3 Circuito funcional completo

El siguiente diagrama resume el recorrido principal que debe soportar la primera versión:

```mermaid
flowchart TD
    A["Equipo registrado"] --> B["Plan asignado"]
    B --> C["Lectura de uso"]
    C --> D["Evaluar vencimiento"]
    D --> E{"¿Requiere intervención?"}
    E -->|No| C
    E -->|Sí| F["Aviso de mantenimiento"]
    F --> G{"Revisión responsable"}
    G -->|Aprobar| H["Orden de trabajo"]
    G -->|Postergar| D
    G -->|Descartar| I["Cerrar con motivo"]
    H --> J["Ejecutar y finalizar"]
    J --> K["Historial y nuevo vencimiento"]
    K --> C
```

Una orden también podrá originarse directamente por una falla, una inspección, una garantía o una carga manual, sin esperar un vencimiento preventivo.

### 2.4 Principios operativos obligatorios

1. **La solicitud no es una orden.** Una falla, observación o pedido debe poder registrarse rápidamente y luego ser revisado antes de consumir recursos del taller.
2. **La carga de campo debe ser breve.** Informar una falla no debe exigir completar datos propios de planificación, costos o cierre.
3. **No generar órdenes masivas sin revisión.** Los vencimientos crean avisos accionables; una regla configurable puede agrupar avisos del mismo equipo y evitar duplicados.
4. **El técnico trabaja desde una lista personal.** Debe ver primero sus órdenes asignadas, prioridad, equipo, ubicación y bloqueo actual.
5. **El cierre debe producir datos útiles.** No se admitirá finalizar con una observación vacía o genérica: se requiere trabajo realizado, resultado, lecturas aplicables y causa cuando sea correctivo.
6. **Las notificaciones deben ser accionables.** Se priorizan resúmenes y cambios relevantes; no se enviará un correo por cada modificación menor.
7. **El sistema debe funcionar correctamente en navegador móvil.** La primera versión no incluye aplicación nativa ni modo sin conexión.

---

## 3. Decisiones técnicas

### 3.1 Arquitectura propuesta

- PHP 8.2 o superior. El alojamiento actual dispone de PHP 8.4 FPM.
- CodeIgniter 4.
- MySQL o MariaDB.
- Aplicación monolítica con vistas renderizadas en servidor.
- Bootstrap 5 para la interfaz.
- JavaScript liviano o Alpine.js para interacciones puntuales.
- Composer utilizado durante el desarrollo; el despliegue debe incluir `vendor/` cuando el servidor no permita ejecutarlo.
- Dompdf o alternativa compatible para PDF.
- PhpSpreadsheet o alternativa compatible para Excel/CSV.
- SMTP autenticado para correos.
- Tareas programadas de Ferozo para el proceso diario de alertas.

No se desarrollará un frontend separado ni una API completa en esta etapa. La estructura interna deberá permitir incorporar una API en el futuro.

```mermaid
flowchart TD
    U["Usuario web"] --> W["Aplicación CodeIgniter"]
    W --> DB[("MySQL / MariaDB")]
    W --> FS["Adjuntos privados"]
    W --> SMTP["Servidor SMTP"]
    CRON["Tarea programada"] --> W
    W --> PDF["Órdenes PDF"]
```

### 3.2 Requisitos del alojamiento conocidos

- `public_html` como directorio público.
- Uso de `.htaccess` y URL rewriting.
- PHP 8.4 FPM.
- Zona horaria `America/Argentina/Buenos_Aires`.
- Memoria PHP: 512 MB.
- Tiempo máximo de ejecución web: 60 segundos.
- Tamaño máximo de subida y POST: 128 MB.
- Panel Ferozo con tareas programadas.

### 3.3 Organización sugerida

Separar la aplicación por dominios funcionales, aunque continúe siendo un monolito:

```text
App
├── Empresas y sucursales
├── Usuarios y permisos
├── Equipos
├── Lecturas
├── Planes de mantenimiento
├── Órdenes de trabajo
├── Repuestos y garantías
├── Proveedores y talleres
├── Importaciones
├── Alertas
├── Neumáticos y gomería
├── Viajes y costos operativos
├── Facturación
├── Reportes
└── Auditoría
```

---

## 4. Roles y permisos

### 4.1 Roles iniciales

| Rol | Permisos principales |
|---|---|
| Administrador | Acceso completo, configuración, usuarios, catálogos, auditoría y anulaciones. |
| Responsable de mantenimiento | Equipos, lecturas, planes, órdenes, trabajos, repuestos, garantías y reportes. |
| Técnico u operador | Consultar trabajo asignado, cargar lecturas, iniciar, actualizar y cerrar tareas u órdenes según autorización. |
| Solicitante | Informar fallas o necesidades, adjuntar evidencia y consultar el estado de sus solicitudes. |
| Consulta | Visualizar paneles, equipos, órdenes e historial sin modificar información. |
| Liquidador de choferes | Consultar viajes, ver e imprimir la liquidación del chofer y marcar o revertir su pago. No edita ni anula viajes ni ve datos de la empresa. |

### 4.2 Reglas de acceso

- Un usuario puede estar habilitado para una o varias sucursales.
- El administrador puede consultar todas las sucursales autorizadas.
- Los listados y reportes deben respetar las sucursales asignadas al usuario.
- Las acciones críticas deben verificarse en el servidor, no solamente ocultarse en la interfaz.
- Como mínimo, anular órdenes, modificar una orden finalizada y cambiar lecturas históricas requieren permiso específico.

---

## 5. Modelo de datos propuesto

Todas las tablas principales deberán utilizar claves primarias numéricas o UUID de manera coherente. Deben incluir `created_at`, `updated_at` y, cuando corresponda, `deleted_at`, `created_by` y `updated_by`.

Los importes se almacenarán con `DECIMAL`, nunca con tipos de punto flotante. Las fechas y horas se guardarán de forma consistente y se presentarán en la zona horaria de Argentina.

### 5.1 Organización y seguridad

| Tabla | Finalidad | Campos esenciales |
|---|---|---|
| `empresas` | Identifica la organización propietaria de los datos y permite crecer a un esquema multiempresa. | id, razon_social, nombre_fantasia, cuit, email, telefono, estado |
| `sucursales` | Representa bases, talleres o ubicaciones operativas. | id, empresa_id, codigo, nombre, direccion, email_alertas, estado |
| `usuarios` | Credenciales y datos de acceso. | id, nombre, email, password_hash, activo, ultimo_acceso |
| `roles` | Define perfiles de permisos. | id, nombre, descripcion |
| `permisos` | Define acciones autorizables. | id, clave, descripcion |
| `usuario_roles` | Permite asignar uno o más roles a un usuario. | usuario_id, rol_id |
| `rol_permisos` | Relaciona roles con permisos. | rol_id, permiso_id |
| `usuario_sucursales` | Limita la información visible y editable por sucursal. | usuario_id, sucursal_id |

**Motivo del diseño:** separar roles, permisos y sucursales evita permisos escritos rígidamente en el código y permite ampliar perfiles sin modificar el modelo.

### 5.2 Equipos

| Tabla | Finalidad | Campos esenciales |
|---|---|---|
| `tipos_equipo` | Catálogo configurable de camiones, acoplados, máquinas, livianos y futuros tipos. | id, nombre, controla_km, controla_horas, activo |
| `marcas` | Normaliza las marcas para filtros y reportes. | id, nombre, activo |
| `modelos` | Modelos asociados opcionalmente a una marca y tipo. | id, marca_id, tipo_equipo_id, nombre, activo |
| `equipos` | Ficha principal de cada unidad mantenible. | id, empresa_id, sucursal_id, tipo_equipo_id, codigo, patente, marca_id, modelo_id, anio, chasis, motor, km_actual, horas_actuales, estado, fecha_alta, fecha_baja, observaciones |
| `equipo_adjuntos` | Fotografías, manuales y documentos relacionados con el equipo. | id, equipo_id, tipo, nombre_original, ruta_privada, mime_type, tamanio, descripcion |
| `equipo_relaciones` | Conserva la vinculación temporal entre tractor y acoplado. | id, equipo_principal_id, equipo_relacionado_id, tipo_relacion, desde, hasta, usuario_id, observaciones |
| `equipo_sucursal_historial` | Conserva los cambios de sucursal. | id, equipo_id, sucursal_origen_id, sucursal_destino_id, fecha_movimiento, usuario_id, observaciones |

**Motivo del diseño:** se utiliza una sola entidad `equipos` porque todos los elementos poseen historial y mantenimiento. Los datos particulares se controlan por tipo y pueden ampliarse sin crear procesos duplicados para cada clase.

### 5.3 Lecturas de uso

| Tabla | Finalidad | Campos esenciales |
|---|---|---|
| `lecturas_equipo` | Conserva todas las lecturas de kilómetros y horómetro. | id, equipo_id, fecha_lectura, kilometraje, horometro, origen, referencia_importacion_id, usuario_id, observaciones, anulada |
| `lecturas_equipo_evidencias` | Conserva la foto, la detección cruda de IA, el valor confirmado y el método de carga. | id, empresa_id, lectura_id, archivo_path, mime_type, km_detectado_ia, confianza_ia, estado_ia, km_confirmado, metodo_carga, observacion_ia |
| `lecturas_equipo_evidencias_revisiones` | Registra la revisión humana de una discrepancia de IA, una por evidencia. | id, empresa_id, evidencia_id, lectura_id, motivo, observacion, revisado_por, revisado_at |

**Motivo del diseño:** `km_actual` y `horas_actuales` en `equipos` facilitan los listados, pero `lecturas_equipo` es la fuente del historial y permite auditar cambios e importaciones.

Reglas:

- Una lectura puede contener kilometraje, horómetro o ambos.
- Al menos uno debe estar informado.
- No se aceptan valores negativos.
- No se aceptan retrocesos respecto de la última lectura válida, salvo permiso especial y justificación obligatoria.
  - **Excepción: lectura histórica de viaje (20/11/2026, decisión del usuario).** Al cerrar un viaje se
    genera una lectura con origen `VIAJE` y la fecha de regreso. Si su km es menor al odómetro actual
    **y** existe una lectura vigente posterior con km igual o mayor (el camión ya hizo otro viaje), se
    guarda como lectura histórica: no es corrección, no pide motivo y **no modifica el odómetro
    actual**. Sin una lectura posterior que la cubra, sigue siendo un retroceso y aplica la regla
    general. No aplica a lecturas manuales, de OT ni de importación.
- Un salto de kilometraje implausible (más de 3 veces el odómetro anterior y más de 2.000 km de diferencia, regla `SaltoKilometrico`) se rechaza en todos los orígenes, incluido el QR público `QR_ANONIMO`, aun si el operador confirma el aviso de salto grande. El aviso con confirmación sigue aplicando a saltos plausibles mayores a 5.000 km.
- La telemetría es una propuesta de solo lectura y no modifica el odómetro por sí sola. Un operador con permiso `lecturas.cargar` puede aceptar manualmente el kilometraje de la última instantánea de telemetría desde el Control de lecturas; genera una lectura con origen `TELEMETRIA`, fecha de observación, usuario y referencia de la fuente, actualiza el equipo y reevalúa los planes en la misma transacción. Se rechaza si la telemetría falta, está ausente, es menor o igual al km actual, es anterior a la última lectura o produce un salto implausible.
- Una lectura histórica corregida debe quedar auditada.
- Al confirmar la lectura se actualizan los valores actuales del equipo dentro de la misma transacción.
- Una detección de IA menor al kilometraje actual se descarta: no se precarga, se pide carga manual y se conserva el valor crudo para auditoría.
- Las discrepancias de IA generan una alerta: `ADVERTENCIA` aislada y `CRITICA` por reincidencia (3 en 30 días por equipo o 5 en 7 días por empresa). El destinatario es el Responsable de mantenimiento; si no existe, el Administrador. En una alerta crítica se incluyen ambos.
- La revisión de una discrepancia requiere motivo (`FALSO_POSITIVO_IA`, `LECTURA_CORREGIDA`, `REVISAR_MODELO` u `OTRO`), usuario, fecha y, para `OTRO`, observación.
- La pantalla de control de lecturas muestra la tasa de discrepancia de IA por empresa y los equipos con más fallas en los últimos 90 días. Si no hay base suficiente, informa `SIN DATOS SUFICIENTES`.

### 5.4 Catálogo de mantenimiento

| Tabla | Finalidad | Campos esenciales |
|---|---|---|
| `tipos_servicio` | Agrupa trabajos frecuentes, por ejemplo service de motor o inspección. | id, codigo, nombre, descripcion, activo |
| `tareas_mantenimiento` | Catálogo reutilizable de tareas concretas. | id, codigo, nombre, descripcion, procedimiento, duracion_estimada_min, requiere_repuesto, requiere_control, requiere_foto, activo |
| `tipo_servicio_tareas` | Define qué tareas integran un tipo de servicio y su orden. | tipo_servicio_id, tarea_id, orden, obligatoria, observaciones |
| `plantillas_mantenimiento` | Configuración reutilizable por tipo, marca o modelo. | id, nombre, tipo_equipo_id, marca_id, modelo_id, descripcion, activo |
| `plantilla_items` | Servicios e intervalos incluidos en una plantilla. | id, plantilla_id, tipo_servicio_id, intervalo_km, intervalo_horas, intervalo_dias, anticipacion_km, anticipacion_horas, anticipacion_dias, prioridad |

**Motivo del diseño:** separar servicios, tareas y plantillas permite reutilizar configuraciones. Por ejemplo, un service puede incluir varias tareas y aplicarse a todos los equipos de un modelo sin cargarlas individualmente.

### 5.5 Planes preventivos

| Tabla | Finalidad | Campos esenciales |
|---|---|---|
| `planes_mantenimiento` | Configura el mantenimiento periódico concreto de un equipo. | id, equipo_id, tipo_servicio_id, origen_plantilla_id, intervalo_km, intervalo_horas, intervalo_dias, anticipacion_km, anticipacion_horas, anticipacion_dias, base_km, base_horas, base_fecha, proximo_km, proximas_horas, proxima_fecha, prioridad, activo, observaciones |
| `plan_repuestos_sugeridos` | Lista opcional de repuestos habituales para preparar el trabajo. | id, plan_id, codigo, descripcion, cantidad, observaciones |

**Motivo del diseño:** cada equipo puede heredar una plantilla, pero el plan queda materializado para permitir excepciones individuales sin alterar los demás equipos.

#### Relaciones centrales del mantenimiento

Este esquema no reemplaza las migraciones, pero muestra las dependencias que el programador debe preservar:

```mermaid
erDiagram
    EQUIPOS ||--o{ LECTURAS_EQUIPO : registra
    EQUIPOS ||--o{ PLANES_MANTENIMIENTO : posee
    TIPOS_SERVICIO ||--o{ PLANES_MANTENIMIENTO : define
    PLANES_MANTENIMIENTO ||--o{ ORDENES_TRABAJO : origina
    EQUIPOS ||--o{ ORDENES_TRABAJO : recibe
    ORDENES_TRABAJO ||--o{ ORDEN_TAREAS : contiene
    ORDENES_TRABAJO ||--o{ ORDEN_REPUESTOS : utiliza
    PROVEEDORES ||--o{ ORDENES_TRABAJO : atiende
```

#### Regla de vencimiento combinado

Un plan puede utilizar uno o varios criterios:

- Fecha.
- Kilometraje.
- Horómetro.

Si se configuran varios criterios, el mantenimiento se considera vencido cuando se alcanza **cualquiera** de ellos. No se debe esperar a que todos estén vencidos.

Estados calculados:

- `SIN_DATOS`: falta una lectura necesaria para evaluar el plan.
- `AL_DIA`: ningún criterio ingresó en su rango de aviso.
- `PROXIMO`: al menos un criterio ingresó en su anticipación.
- `VENCIDO`: al menos un criterio alcanzó o superó su próximo valor.

Ejemplo:

```text
Próximo service: 100.000 km o 01/12/2026
Lectura actual: 98.500 km
Fecha actual: 05/12/2026
Resultado: VENCIDO por fecha, aunque todavía no llegó a 100.000 km.
```

Cuando una orden preventiva se finaliza, el sistema debe actualizar las bases del plan con la fecha y las lecturas de salida de la orden y recalcular sus próximos vencimientos.

#### Flujo de carga de una lectura

```mermaid
flowchart TD
    A["Ingresar km y/o horas"] --> B{"¿Hay algún valor?"}
    B -->|No| X["Rechazar"]
    B -->|Sí| C{"¿Valores válidos?"}
    C -->|No| X
    C -->|Sí| D{"¿Retrocede la lectura?"}
    D -->|No| E["Guardar lectura"]
    D -->|Sí| F{"¿Permiso y motivo?"}
    F -->|No| X
    F -->|Sí| E
    E --> G["Actualizar equipo"]
    G --> H["Reevaluar planes"]
```

#### Decisión del estado de un plan

```mermaid
flowchart TD
    A["Obtener plan y última lectura"] --> B{"¿Faltan datos necesarios?"}
    B -->|Sí| S["SIN_DATOS"]
    B -->|No| C{"¿Algún criterio venció?"}
    C -->|Sí| V["VENCIDO"]
    C -->|No| D{"¿Algún criterio está en anticipación?"}
    D -->|Sí| P["PROXIMO"]
    D -->|No| O["AL_DIA"]
```

### 5.6 Proveedores y talleres

| Tabla | Finalidad | Campos esenciales |
|---|---|---|
| `proveedores` | Catálogo de talleres y proveedores de repuestos. | id, empresa_id, razon_social, cuit, es_taller, es_proveedor, email, telefono, direccion, especialidad, activo, observaciones |
| `talleres_propios` | Identifica talleres internos asociados a una sucursal. | id, sucursal_id, nombre, responsable, email, telefono, activo |

**Motivo del diseño:** una orden debe distinguir claramente si el trabajo se realiza internamente o por un tercero, sin implementar todavía compras ni cuentas corrientes.

### 5.7 Solicitudes, fallas y avisos

| Tabla | Finalidad | Campos esenciales |
|---|---|---|
| `solicitudes_mantenimiento` | Registra una falla, inspección, observación o necesidad antes de decidir si corresponde una orden. | id, numero, empresa_id, sucursal_id, equipo_id, origen, titulo, descripcion, prioridad_solicitada, criticidad_operativa, equipo_puede_operar, solicitante_usuario_id, solicitante_nombre, fecha_solicitud, estado, responsable_revision_id, fecha_revision, decision, motivo_decision, solicitud_padre_id |
| `solicitud_adjuntos` | Conserva fotografías, videos cortos o documentos que ayuden a identificar el problema. | id, solicitud_id, nombre_original, ruta_privada, mime_type, tamanio, descripcion |
| `solicitud_comentarios` | Registra aclaraciones y novedades sin sobrescribir la descripción original. | id, solicitud_id, usuario_id, comentario, fecha, es_interno |
| `avisos_plan` | Materializa o registra el evento de un plan próximo/vencido para revisión, agrupación e idempotencia. | id, plan_id, equipo_id, estado_calculado, criterio_disparador, fecha_deteccion, valor_actual, valor_objetivo, estado_gestion, orden_id, fecha_resolucion |

**Motivo del diseño:** los productos maduros distinguen el problema o recordatorio del trabajo autorizado. Esta separación evita dos extremos frecuentes: que nadie registre fallas porque el formulario es largo, o que cada aviso genere automáticamente una orden y oculte los problemas importantes entre duplicados.

Estados de solicitud recomendados:

- `NUEVA`.
- `EN_REVISION`.
- `APROBADA`.
- `POSTERGADA`.
- `AGRUPADA`.
- `RECHAZADA`.
- `CONVERTIDA_OT`.

Reglas:

- La carga rápida requiere solamente equipo, título o descripción, condición operativa y, opcionalmente, fotografía.
- La prioridad final la define el responsable; la indicada por el solicitante es orientativa.
- Antes de crear una solicitud se deben mostrar posibles duplicados abiertos del mismo equipo.
- El responsable puede agrupar solicitudes relacionadas; nunca deben eliminarse ni perder su autoría.
- Aprobar no obliga a crear la orden inmediatamente: puede dejarse programada con responsable y fecha objetivo.
- Rechazar, postergar o agrupar requiere un motivo.
- La solicitud debe conservar un enlace a la orden resultante y la orden a sus solicitudes de origen.

```mermaid
flowchart TD
    A["Falla, inspección o aviso preventivo"] --> B["Solicitud o aviso"]
    B --> C{"¿Existe duplicado abierto?"}
    C -->|Sí| D["Vincular o agrupar"]
    C -->|No| E["Revisión responsable"]
    D --> E
    E --> F{"Decisión"}
    F -->|Aprobar| G["Planificar y crear OT"]
    F -->|Postergar| H["Nueva fecha o condición"]
    F -->|Rechazar| I["Cerrar con motivo"]
```

### 5.8 Órdenes de trabajo

| Tabla | Finalidad | Campos esenciales |
|---|---|---|
| `ordenes_trabajo` | Encabezado y estado de cada intervención. | id, numero, empresa_id, sucursal_id, equipo_id, origen, plan_id, prioridad, criticidad, responsable_usuario_id, fecha_apertura, fecha_objetivo, fecha_programada, fecha_inicio, fecha_finalizacion, tipo_taller, taller_propio_id, proveedor_id, chofer_momento, km_ingreso, horas_ingreso, km_salida, horas_salida, falla_informada, diagnostico, causa_codigo, resultado_codigo, estado, motivo_espera, equipo_fuera_servicio, inicio_detencion, fin_detencion, costo_mano_obra, costo_repuestos, otros_costos, costo_total, costo_sin_monto_motivo, observaciones |
| `costos_conceptos` | Catálogo de conceptos de costo de la empresa, con su importe de lista. | id, empresa_id, nombre, categoria, unidad, importe_unitario, permite_editar_importe, activo, created_at, created_by, updated_at, updated_by |
| `tipo_servicio_costos_conceptos` | Plantilla de conceptos que llega precargada al cierre de cada tipo de servicio. | id, empresa_id, tipo_servicio_id, concepto_id, cantidad, orden |
| `orden_costos` | Snapshot de los costos aplicados a una orden: no se reescribe si el catálogo cambia. | id, empresa_id, orden_id, concepto_id, categoria, nombre, cantidad, importe_unitario, importe, origen_precio, created_at, created_by |
| `orden_solicitudes` | Vincula una orden con una o varias solicitudes o avisos que serán atendidos juntos. | orden_id, solicitud_id, es_principal |
| `orden_tareas` | Trabajos solicitados y resultado de cada tarea. | id, orden_id, tarea_id, descripcion_solicitada, trabajo_realizado, estado, responsable, fecha_inicio, fecha_fin, observaciones |
| `orden_repuestos` | Repuestos utilizados en la intervención. | id, orden_id, orden_tarea_id, codigo, descripcion, marca, numero_serie_lote, cantidad, precio_unitario, proveedor_id, comprobante, fecha_colocacion, garantia_fecha, garantia_km, garantia_horas, repuesto_retirado, observaciones |
| `orden_adjuntos` | Facturas, fotografías, presupuestos y comprobantes. | id, orden_id, tipo, nombre_original, ruta_privada, mime_type, tamanio, descripcion |
| `orden_estado_historial` | Auditoría funcional de cambios de estado. | id, orden_id, estado_anterior, estado_nuevo, fecha, usuario_id, comentario |

**Motivo del diseño:** el encabezado concentra los datos generales; tareas, repuestos, adjuntos e historial son relaciones uno a muchos y no deben almacenarse como texto o JSON dentro de la orden.

#### Numeración

- El número debe ser único dentro de la empresa.
- Formato sugerido: `OT-AAAA-000001`.
- La generación debe ser transaccional para evitar duplicados.

#### Orígenes posibles

- Preventivo próximo.
- Preventivo vencido.
- Correctivo.
- Inspección.
- Garantía.
- Carga manual.

#### Estados y transiciones

```mermaid
stateDiagram-v2
    [*] --> BORRADOR
    BORRADOR --> EMITIDA: autorizar
    BORRADOR --> CANCELADA: cancelar
    EMITIDA --> EN_PROCESO: iniciar
    EMITIDA --> CANCELADA: cancelar
    EN_PROCESO --> EN_ESPERA_REPUESTOS: suspender
    EN_ESPERA_REPUESTOS --> EN_PROCESO: reanudar
    EN_PROCESO --> FINALIZADA: cerrar
    FINALIZADA --> EN_PROCESO: reabrir con permiso
    CANCELADA --> [*]
    FINALIZADA --> [*]
```

Reglas:

- Una orden finalizada no se elimina.
- Para finalizar se requieren fecha, lecturas de salida y al menos un trabajo realizado.
- En una orden correctiva se requiere causa, acción realizada y resultado; se evitarán cierres con textos genéricos como “listo” o “reparado”.
- Las lecturas de salida no pueden ser inferiores a las de ingreso.
- Al finalizar, se registra una nueva lectura del equipo si corresponde.
- Si la orden está relacionada con un plan, se recalcula el próximo vencimiento.
- Una orden cancelada requiere motivo.
- Reabrir una orden finalizada requiere permiso especial, motivo y auditoría.
- El costo total debe calcularse como mano de obra + repuestos + otros costos.
- El chofer se registra como texto histórico opcional; no implica desarrollar la gestión completa de choferes.
- Debe registrarse quién tiene asignada la orden y la fecha objetivo.
- El estado de espera exige un motivo: repuesto, proveedor, autorización, disponibilidad del equipo u otro.
- Cuando el equipo quede detenido, se deben guardar inicio y fin de detención para no inferir indisponibilidad a partir de datos incompletos.
- Una orden puede resolver varias solicitudes del mismo equipo, pero no puede cerrar solicitudes ajenas sin dejar el vínculo y el resultado.

#### Valorización del costo (07/12/2026)

Un costo de `0.00` no puede ser ambiguo: o la orden salió sin costo, o nadie lo informó. Para que
el gasto por camión se pueda valorizar, el costo se carga por **conceptos**:

- Cada empresa mantiene un **catálogo de conceptos** con nombre, categoría (`MANO_OBRA`,
  `REPUESTO`, `OTRO`), unidad e importe unitario de lista. Un concepto se inactiva, no se borra.
- Cada **tipo de servicio** tiene una plantilla de conceptos con su cantidad, que llega precargada
  al cierre para que la carga sea breve.
- Al cerrar, la orden guarda un **snapshot** por línea: concepto, nombre, categoría, cantidad,
  importe unitario, importe y `origen_precio` (`LISTA`, `AJUSTADO` o `INFORMADO`). Cambiar el
  catálogo después no modifica las órdenes ya cerradas.
- El nombre, la categoría y el importe de lista salen siempre del catálogo; el operador solo elige
  concepto, cantidad y —si el concepto lo permite— el importe unitario. El servidor recalcula el
  total y no acepta un `costo_total` enviado por el cliente.
- El importe se calcula con aritmética entera y se redondea una sola vez, al centavo.
- Con el catálogo habilitado, cerrar sin conceptos, sin importes y sin motivo **se rechaza**: el
  motivo queda en `ordenes_trabajo.costo_sin_monto_motivo`.
- La regla del cierre sin costo es única y la comparten el cierre preventivo y el correctivo.
- La moneda es ARS en la primera versión; no hay conversión.
- Todo el circuito exige `costos_conceptos.ver`; las escrituras, `costos_conceptos.editar`. Los
  permisos se crean sin asignar a ningún rol: sin ellos, el cierre se comporta como siempre.

#### Origen y autorización de una orden

```mermaid
flowchart TD
    A{"Origen de necesidad"}
    A -->|Plan próximo o vencido| B["Aviso automático"]
    A -->|Falla o inspección| C["Aviso manual"]
    A -->|Garantía| D["Reclamo relacionado"]
    B --> E["Revisión responsable"]
    C --> E
    D --> E
    E --> F{"Decisión"}
    F -->|Aprobar| G["Crear OT numerada"]
    F -->|Postergar| H["Programar nuevo control"]
    F -->|Rechazar| I["Cerrar con motivo"]
```

#### Cierre consistente de una orden

El cierre debe ejecutarse dentro de una única transacción. Si falla cualquier paso, no debe quedar una orden finalizada con lecturas o planes desactualizados.

```mermaid
flowchart TD
    A["Solicitar finalización"] --> B["Validar tareas y lecturas"]
    B --> C{"¿Datos completos?"}
    C -->|No| X["Informar errores"]
    C -->|Sí| D["Iniciar transacción"]
    D --> E["Guardar trabajos, repuestos y costos"]
    E --> F["Registrar lectura de salida"]
    F --> G["Actualizar valores del equipo"]
    G --> H["Recalcular plan relacionado"]
    H --> I["Marcar OT finalizada"]
    I --> J["Confirmar transacción"]
```

### 5.9 Garantías

La información de garantía se registra inicialmente en `orden_repuestos`. Puede vencer por fecha, kilómetros u horas.

Un repuesto se considera potencialmente en garantía mientras no se haya alcanzado ninguno de los límites configurados. Si tiene más de un límite, la garantía finaliza al cumplirse el primero.

No se implementará en esta etapa un circuito jurídico o comercial de reclamos. Sí debe poder:

- Identificar el equipo y orden donde se colocó.
- Consultar proveedor, fecha, comprobante, serie o lote.
- Detectar garantías próximas a vencer.
- Abrir una nueva orden con origen `GARANTIA` relacionada con la colocación anterior.

Si se implementa esa relación, agregar `orden_repuesto_origen_id` en la nueva orden o una tabla `reclamos_garantia`.

### 5.10 Importaciones

| Tabla | Finalidad | Campos esenciales |
|---|---|---|
| `importaciones` | Encabezado y auditoría de cada archivo procesado. | id, tipo, archivo, origen, fecha, usuario_id, estado, filas_totales, filas_validas, filas_error, resumen |
| `importacion_errores` | Errores detallados por fila. | id, importacion_id, numero_fila, campo, valor, mensaje |

**Motivo del diseño:** la importación debe ser verificable y reversible conceptualmente; no debe insertar datos sin informar qué filas fallaron.

Proceso mínimo:

1. Descargar una plantilla.
2. Subir archivo.
3. Validar encabezados, formatos y referencias.
4. Mostrar vista previa y errores por fila.
5. Confirmar importación.
6. Procesar dentro de una transacción o en lotes controlados.
7. Registrar origen, archivo, usuario y resultado.

Los duplicados deben detectarse mediante claves configuradas:

- Equipos: empresa + código interno; patente como validación adicional cuando exista.
- Lecturas: equipo + fecha/hora + valores + origen, con advertencia antes de duplicar.

```mermaid
flowchart TD
    A["Subir archivo"] --> B["Validar estructura"]
    B --> C{"¿Encabezados válidos?"}
    C -->|No| X["Rechazar archivo"]
    C -->|Sí| D["Validar filas y duplicados"]
    D --> E["Mostrar vista previa"]
    E --> F{"Confirmar importación"}
    F -->|No| G["Cancelar sin cambios"]
    F -->|Sí| H["Procesar datos"]
    H --> I["Registrar resultado y errores"]
```

### 5.11 Alertas y auditoría

| Tabla | Finalidad | Campos esenciales |
|---|---|---|
| `configuracion_alertas` | Define destinatarios y reglas por empresa o sucursal. | id, empresa_id, sucursal_id, tipo_alerta, destinatarios, anticipacion, activo |
| `ejecuciones_programadas` | Registra inicio, fin y resultado de cada proceso automático. | id, proceso, fecha_inicio, fecha_fin, estado, resumen, detalle_error |
| `notificaciones` | Evita duplicados y conserva qué se envió y a quién. | id, tipo, entidad_tipo, entidad_id, clave_evento, destinatario, fecha_envio, estado, error |
| `auditoria` | Registra operaciones sensibles. | id, usuario_id, accion, entidad, entidad_id, valores_anteriores, valores_nuevos, ip, user_agent, fecha |

**Motivo del diseño:** las alertas deben ser idempotentes. Ejecutar dos veces el proceso no puede enviar el mismo aviso dos veces para el mismo evento.

#### Elegibilidad de mensajes WhatsApp dirigidos al chofer

Un mensaje de WhatsApp dirigido al chofer de una unidad solo se genera y se envía si, al momento de
la generación **y** otra vez inmediatamente antes del envío, existe una asignación vigente y el
destinatario sigue siendo elegible:

- asignación `rol = CHOFER`, `fecha_desde <= hoy` y `fecha_hasta IS NULL OR fecha_hasta >= hoy`;
- empleado no borrado y `activo = 1`;
- equipo no borrado y `estado = 'ACTIVO'`;
- tipo de equipo con `controla_km = 1`;
- empresa no borrada, activa y con WhatsApp habilitado.

El predicado es único (`DriverNotificationEligibilityPolicy`) y se aplica a todos los tipos dirigidos
al chofer: recordatorio semanal, reclamo manual, resumen de vencimientos, preventivos y acuse de
lectura. Si la entrega ya estaba en cola y deja de cumplir el criterio, se marca `OMITIDA` con un
código estable en `notificacion_whatsapp_entregas.motivo_cancelacion`, el detalle en `ultimo_error` y
una fila de auditoría `notificacion.whatsapp_cancelada`. Los contadores se suman al resumen del ciclo
(`whatsapp_cancelled` y `whatsapp_cancelled_<motivo>`).

#### Confirmación de entregas WhatsApp

Una entrega de WhatsApp en estado `PENDIENTE_CONFIRMACION` (enviada al proveedor pero sin confirmación
definitiva) sólo se consulta al proveedor y cuenta como pendiente en el panel de automatizaciones
mientras `COALESCE(updated_at, created_at)` esté dentro de los últimos 7 días. Una entrega sin confirmar
por más de 7 días **deja de consultarse, conserva su estado y no se reenvía**; tampoco se cuenta como
pendiente. El plazo de 7 días es único y compartido por la cola de entregas y el lector del panel.

El estado truncado `PENDIENTE_CONFIRMACI` que quedó grabado cuando la columna tenía 20 caracteres se
corrige a `PENDIENTE_CONFIRMACION` mediante la migración
`2026-12-26-100000_RepairTruncatedWhatsAppDeliveryStatus`, que amplía la columna antes de reparar el
dato y no modifica `updated_at` ni ninguna otra columna.

---

### 5.12 Neumáticos y gomería

| Tabla | Finalidad | Campos esenciales |
|---|---|---|
| `neumatico_marcas` | Catálogo de marcas de neumático. | id, nombre, activo |
| `neumatico_modelos` | Modelos de neumático. | id, marca_id, nombre, activo |
| `neumatico_tipos_cubierta` | Tipo de cubierta: lisa, taco y otros. | id, descripcion, activo |
| `neumaticos_estados` | Ciclo de vida del neumático: nueva, 1/2 uso, en reparación, reparado, recapada, vulcanizada, descarte, baja definitiva, transferida, p/venta, vendida. | id, codigo, nombre, estado_origen, estado_destino, activo |
| `neumaticos` | Neumático como activo, con identidad propia. | id, empresa_id, sucursal_id, numero, marca_id, modelo_id, tipo_cubierta_id, medida, anio_fabricacion, origen, estado_id, precio, observaciones, created_at, updated_at, deleted_at |
| `neumatico_ubicaciones` | Posición actual del neumático montado en un equipo. | id, neumatico_id, equipo_id, lugar, lado, posicion, boton, fecha_colocacion, km_colocacion, activa |
| `neumatico_colocaciones` | Historial de colocaciones y extracciones. | id, neumatico_id, equipo_id, fecha, km, tipo_movimiento, numero_planilla, origen, lectura_id, observaciones |
| `neumatico_armado_ejes` | Configuración de ejes por equipo para el armado del camión (dueño Neumáticos): cantidad de ejes y tipo de cada uno. La configuración vigente se reemplaza de forma atómica; no guarda historial. | id, empresa_id, equipo_id, eje, tipo (`SIMPLE`/`DOBLE`), created_at, updated_at, created_by, updated_by |
| `depositos` | Depósito de neumáticos. | id, empresa_id, sucursal_id, nombre, ubicacion, activo |
| `deposito_stock` | Existencias por posición de depósito. | id, deposito_id, neumatico_id, cantidad, actualizado_at |
| `deposito_movimientos` | Entradas y salidas por planilla. | id, deposito_id, tipo, fecha, numero_planilla, neumatico_id, cantidad, usuario_id, observaciones |

**Motivo del diseño:** el neumático es un activo con historial propio, independiente del equipo que lo monta, y su
ciclo de vida no es el del vehículo. Por eso no se modela como parte de `equipos` sino como agregado aparte que se
relaciona con `equipos` por ubicación.

**La gomería no tiene tablas propias.** El envío a reparar, la recepción, la reparación y el recapado se registran
como órdenes de trabajo con origen `GOMERIA`, tipo de servicio de gomería y proveedor. Esto mantiene un único
historial por equipo y un único cálculo de costo, en lugar de dos universos separados.

**El rendimiento** —kilómetros entre colocación y extracción— se calcula a partir de `neumatico_colocaciones` y se
informa en la ficha del neumático y del equipo. Si las fechas o los kilometrajes no son válidos, se informa
`sin datos suficientes` en lugar de un número.

**El armado del camión** usa la relación tractor-acoplado vigente para mostrar el tractor y sus semirremolques
enganchados (uno o varios, bitrén) con sus posiciones libres y ocupadas por eje, lado y rueda. La configuración de
ejes por equipo se persiste en `neumatico_armado_ejes` (hasta 10 ejes, cada uno simple o doble); sin configuración
guardada se ofrece una sugerida. Solo se asignan posiciones libres y la asignación reutiliza `MountNeumatic`, por lo
que registra la lectura de km en la unidad y, si el semirremolque no controla km, en el camión/tractor (con el km
informado para la unidad); si ni la unidad ni el camión controlan km, no se asigna. Mueve la cubierta a la sucursal
del equipo y da salida del depósito si corresponde. Las posiciones ocupadas enlazan a la ficha del neumático;
extraer y reemplazar siguen en la ficha.

### 5.13 Viajes y costos operativos

**Motivo del diseño:** el viaje es un evento operativo, no una intervención de mantenimiento. No tiene diagnóstico,
tareas ni repuestos, por lo que no se modela como orden de trabajo. Su valor para este sistema es triple: aporta el
odómetro, aporta el costo por kilómetro y explica la actividad real de cada unidad.

**Conviven dos modelos y no se mezclan.** Hay dos conjuntos de tablas de viaje:

- El **modelo operativo**, que es el circuito vivo: se usa todos los días, se escribe y se calcula.
- El **historial importado**, que es la foto de lo que había en el ERP de transporte: se consulta y no se recalcula.

Nunca se recalcula un viaje importado ni se le agrega un tramo operativo.

#### 5.13.1 Modelo operativo

| Tabla | Finalidad | Campos esenciales |
|---|---|---|
| `viajes_operativos` | Viaje del circuito vivo, con número correlativo por empresa y estado. | id, empresa_id, sucursal_id, numero, estado, fecha_salida_planificada, fecha_regreso_planificada (nullable), fecha_salida_real, fecha_regreso_real, km_salida, km_regreso, observaciones, motivo_cancelacion, created_at, updated_at |
| `viajes_operativos_numeracion` | Último número entregado por empresa. Se bloquea con `FOR UPDATE` al reservar. | empresa_id, ultimo_numero, updated_at |
| `viaje_operativo_asignaciones` | Tractor, acoplado y choferes asignados, con su vigencia. | id, viaje_id, empresa_id, sucursal_id, rol, equipo_id, empleado_id, desde, hasta, motivo, created_at, porcentaje_liquidacion |
| `viaje_operativo_paradas` | Recorrido ordenado: carga, descarga e hitos. | id, viaje_id, empresa_id, sucursal_id, orden, tipo, cliente_id, domicilio_id, ubicacion, fecha_estimada, fecha_real, descripcion_carga, cantidad, unidad_carga_id, observaciones |
| `viaje_operativo_tramos` | Tramo comercial, con los dos fletes. | id, viaje_id, empresa_id, sucursal_id, orden, cliente_id, origen, destino, km, moneda, cotizacion, flete_facturacion, flete_facturacion_ars, moneda_liquidacion, cotizacion_liquidacion, flete_liquidacion, flete_liquidacion_ars, fecha_inicio, fecha_fin, observaciones |
| `viaje_operativo_combustible` | Carga de combustible del viaje, imputable a un tramo. | id, viaje_id, tramo_id, empresa_id, sucursal_id, fecha, litros, destino, importe, moneda, cotizacion, importe_ars, kilometraje, estacion, comprobante, observaciones |
| `viaje_operativo_gastos` | Gasto del viaje, imputable a un tramo, con su pagador. | id, viaje_id, tramo_id, empresa_id, sucursal_id, categoria_id, fecha, importe, moneda, cotizacion, importe_ars, medio_pago_id, pagado_de_caja, pagado_por, comprobante, observaciones |
| `viaje_operativo_caja_movimientos` | Caja del chofer: anticipo, adelanto de sueldo (tipo `RETIRO`) y devolución. | id, viaje_id, empresa_id, sucursal_id, tipo, fecha, importe, moneda, cotizacion, importe_ars, observaciones |
| `viaje_operativo_otros_haberes` | Otros haberes del viaje, con su empleado. | id, viaje_id, empresa_id, sucursal_id, empleado_id, fecha, concepto, importe, moneda, cotizacion, importe_ars, observaciones |

**Los estados del viaje** son `PLANIFICADO`, `EN_CURSO`, `FINALIZADO` y `CANCELADO`. La cancelación sale de
`PLANIFICADO` y exige motivo.

**Dos fletes por tramo.** El `flete_facturacion` es lo que se le cobra al cliente y es el ingreso del viaje. El
`flete_liquidacion` es la base sobre la que se calcula el porcentaje del chofer. No tienen por qué coincidir.
Mientras el viaje está abierto, ambos pueden quedar sin informar y completarse después. Al cerrar, todos los
tramos deben tener los dos fletes.

**Cada flete se carga en su propia moneda.** El `moneda` y la `cotizacion` del tramo son los del flete de
facturación; el flete de liquidación tiene los suyos (`moneda_liquidacion` y `cotizacion_liquidacion`). Así el
flete de liquidación se puede cargar en pesos aunque el de facturación esté en dólares o reales, y el operador no
tiene que convertir a mano. Si no se informa la moneda de liquidación, el tramo hereda la de facturación y el
comportamiento es el de siempre. Cada importe se conserva en su moneda original y se convierte a pesos para
liquidar, facturar y medir el margen.

**El combustible y el gasto pueden imputarse a un tramo.** Si se imputan, suman al margen de ese tramo. Si no,
suman al margen del viaje y se muestran aparte como **costos sin asignar**: no se prorratean solos.

**Cada carga de combustible declara su destino.** `TRACTOR` es el gasoil del camión y es el único que entra al
consumo L/100 km. `CAMARA_FRIA` es el gasoil del equipo de frío y `UREA` es AdBlue: los dos suman al costo y al
margen, pero no al consumo de tracción. La conciliación con el sensor del tanque solo compara cargas `TRACTOR`.

**El reporte de consumos de la tarjeta se importa desde la ficha del viaje.** El operador sube el XLSX, revisa
una vista previa y confirma. Entran sólo las cargas del tractor del viaje dentro de sus fechas; el importe es el
total YER y el odómetro del reporte no se usa. Los duplicados se omiten y ninguna carga se guarda hasta confirmar.

**La caja no es costo del viaje.** Los adelantos, retiros y devoluciones son movimientos entre la empresa y el
chofer: afectan la liquidación, no el margen operativo.

**La fecha estimada de regreso es opcional al iniciar un viaje.** Si todavía no se conoce, el viaje puede guardarse
sin ella. El equipo y los choferes siguen ocupados para la detección de conflictos hasta registrar el regreso real.

**El recorrido que se muestra sale de los tramos.** En el tablero y en el listado de viajes operativos, el origen y el
destino del viaje se toman de sus tramos, que son obligatorios. Las paradas son el itinerario fino: se cuentan y se
muestran aparte, y solo completan el recorrido si el viaje no tiene tramos. Un viaje sin recorrido se informa como
**Sin recorrido**, nunca como `Sin origen → Sin destino`.

#### 5.13.2 Historial importado, solo lectura

| Tabla legacy | Tabla del sistema | Contenido |
|---|---|---|
| `t05_viajes` | `viajes` | Encabezado del viaje, con su clave de origen `(empresa, cuit, dominio, numero_viaje)`. |
| `t06_origenes_destinos_por_viaje` | `viaje_tramos` | Tramos con origen, destino, kilómetros e importe. |
| `t07_cargas_combustible_por_viaje` | `viaje_combustible` | Combustible con su odómetro. |
| `t08_gastos_por_viaje` | `viaje_gastos` | Gastos del viaje. |
| `t11_cuenta_corriente_x_viaje` | `viaje_cuenta_corriente` | Cuenta corriente legacy, **preservada tal cual**: columnas, monedas y cotización originales, sin saldos derivados. |
| `t12_cuenta_corriente_origenes_destinos_por_viaje` | `viaje_cuenta_corriente_tramos` | Ídem, por tramo. |
| `t13_otros_haberes_por_viaje` | `viaje_otros_haberes` | Otros haberes legacy. |

**La cuenta corriente legacy no es el libro operativo.** Se importa para poder consultar la historia, no para
liquidar. El libro del circuito vivo es `viaje_operativo_caja_movimientos`.

#### 5.13.3 Facturación histórica

| Tabla | Finalidad |
|---|---|
| `viajes_facturas` | Comprobante importado del ERP, con su cabecera. |
| `viaje_factura_lineas` | Renglones del comprobante. |
| `viaje_factura_viaje` | Vínculo entre factura y viaje, con su confianza: `ALTA`, `MEDIA` o `BAJA`. |

El ERP legacy no trae una clave directa entre factura y viaje: el vínculo se resuelve por unidad, fecha, ruta e
importe, y queda registrado con su confianza para que una persona lo revise. Solo los vínculos `AUTO` y
`CONFIRMADO` entran en el análisis de rentabilidad.

#### 5.13.4 El cierre de un viaje genera una lectura

Al registrar o cerrar un viaje con kilometraje de regreso informado y fecha de regreso válida, el sistema crea una
`lecturas_equipo` con origen `VIAJE`. Esa lectura es lo que evita depender de la carga manual del odómetro.

El cierre calcula y guarda los snapshots de facturación, costo, comisión, liquidación y margen.

#### 5.13.5 Cálculos derivados

Consumo en litros por cien kilómetros, costo por kilómetro, costo total por equipo en un período, comisión del
chofer por tramo y margen por viaje y por tramo. Son consultas, no datos almacenados, salvo los snapshots del
cierre.

Cuando falta un dato mínimo para calcular un indicador, se informa `sin datos suficientes`: no se inventa un
número.

#### 5.13.6 Resultado gerencial de viajes con mantenimiento

**Gerencial → Resultado de viajes** conserva el margen de viajes existente y agrega el costo de las OT
`FINALIZADA` del período. El cruce es por empresa e **ID del equipo tractor**, nunca por patente o etiqueta.
Incluye camiones con mantenimiento y sin viajes cerrados.

- El margen de viajes no cambia: se publica antes del mantenimiento y se agrega `margen después de mantenimiento`.
- La opción **Incluir repuestos** viene activada. Al desactivarla solo se restan repuestos con desglose
  verificable en ARS. Si la OT no tiene desglose, se mantiene el total documentado y el resultado se marca
  **parcial**; no se estima un repuesto.
- Una OT en cero se informa como **Sin monto / revisar**: el cierre guarda `0` tanto si el operador omitió el
  importe como si cargó un cero, y el modelo no permite distinguirlos. Nunca se presenta como mantenimiento
  gratuito.
- Una OT en moneda extranjera sin `importe_ars` histórico congelado se informa como **sin conversión** y no se
  suma al margen; no se recalcula con la cotización actual.
- Con filtro por cliente o chofer, el mantenimiento del camión se muestra como dato informativo y **no** se
  descuenta del margen filtrado: no es atribuible a ese subconjunto comercial.
- No hay un vínculo verificable entre gastos de viaje y OT. No se deduplica por fecha o importe; la pantalla
  declara la limitación para que una persona revise el comprobante.
- Los contadores de OT sin monto, sin conversión o sin desglose abren un listado filtrado por período y equipo
  con enlace a cada OT. Neumáticos queda fuera de este resultado.

### 5.14 Facturación electrónica

| Tabla | Finalidad | Campos esenciales |
|---|---|---|
| `facturacion_referencias_contables` | Alícuotas de IVA. | id, nombre, porcentaje_iva, porcentaje_iva_no_inscripto, activo |
| `facturacion_formas_pago` | Formas de pago. | id, descripcion, porcentaje, estado |
| `facturacion_bonificaciones` | Bonificaciones por cliente. | id, descripcion, porcentaje, sobre_precio_base, activo |
| `facturacion_retenciones` | Retenciones aplicadas, incluida DGR. | id, descripcion, porcentaje, aplica, activo |
| `facturacion_numeraciones` | Numeración vigente por empresa, tipo y punto de venta. **Dejó de ser obligatoria:** la numeración la asigna ARCA al autorizar (ver abajo); la fila se conserva como referencia histórica del diseño anterior. | id, empresa_id, tipo_comprobante, punto_venta, ultimo_numero, version, actualizado_at |
| `facturacion_conexiones` | Conexión de cada empresa con la API de facturación del Portal Vogel: URL base, ambiente y API key cifrada. Una fila por empresa. | id, empresa_id (único), base_url, ambiente, api_key_cifrada, timeout_segundos, activo, created_at, updated_at |
| `facturacion_clientes` | Clientes del circuito de facturación. | id, empresa_id, codigo, nombre, cuit, email, condicion, limite_credito, saldo, activo |
| `comprobantes_venta` | Encabezado del comprobante y su estado. `observaciones` es el texto enriquecido del usuario (HTML restringido: negrita, cursiva, subrayado y tamaño de letra, hasta 5000 caracteres visibles; el detalle de respuesta de ARCA vive en `comprobantes_venta_estados.detalle` y nunca la reemplaza). | id, empresa_id, cliente_id, tipo_comprobante, punto_venta, numero, fecha, forma_pago_id, bonificacion_id, subtotal, bonificacion, iva, impuestos, dgr, total, estado, cae, cae_vencimiento, fecha_vencimiento_pago, observaciones, anulado, anulacion_motivo, created_at, updated_at |
| `comprobantes_venta_detalle` | Renglones del comprobante. `descripcion` es `TEXT`: texto enriquecido multilínea (negrita, cursiva, subrayado y tamaño de letra) de hasta 5000 caracteres visibles por renglón. | id, comprobante_id, secuencia, descripcion, cantidad, precio_unitario, descuento, importe, equipo_id, origen_descripcion |
| `comprobantes_venta_estados` | Historial de estados y consultas a ARCA. | id, comprobante_id, estado, fecha, detalle |

**Motivo del diseño:** ARCA es la fuente de verdad de la numeración. Mantenimiento no reserva ni envía número:
lo recibe en la respuesta de la autorización y lo guarda al persistir el comprobante, donde un índice único
por empresa, tipo y punto de venta garantiza que dos emisiones simultáneas no obtengan el mismo número. Por
eso `facturacion_numeraciones` dejó de ser obligatoria: ya no hay un recurso de numeración que consumir ni
bloquear del lado de Mantenimiento.

**La autorización ante ARCA va por puerto.** El dominio y los casos de uso no conocen el protocolo ni el certificado:
definen un puerto `ArcaGateway` con las operaciones de autorizar y de consultar el estado por referencia
externa, y el adaptador (`VogelPortalArcaGateway`) vive en infraestructura y habla con la API de facturación
del Portal Vogel, que a su vez habla con ARCA. Esto permite probar el circuito completo de facturación sin
llamar a la autoridad de aplicación. No existe una operación de anulación: un comprobante con CAE se revierte
emitiendo una nota de crédito con el comprobante asociado, que se autoriza con el mismo `authorize()`.

**Detalle y observaciones con texto enriquecido.** La descripción de cada renglón y las observaciones del
comprobante admiten un subconjunto HTML básico (negrita, cursiva, subrayado, tamaño de letra y saltos de línea),
saneado por el value object de dominio `TextoEnriquecido` —única fuente de verdad de la allowlist y de la salida
canónica— y se muestran con formato en la ficha y en el PDF. ARCA (WSFEv1) no recibe descripciones ni
observaciones por ítem: es almacenamiento local, ficha y PDF. El detalle de respuesta de ARCA se guarda solo en
el historial `comprobantes_venta_estados.detalle`; ningún resultado de ARCA (autorizado, rechazado, pendiente o
error) pisa las observaciones del usuario.

**Moneda extranjera: tipo de cambio real obligatorio.** Cuando la moneda no es pesos (USD/EUR), la cotización
es obligatoria y no puede quedar en 1,0000: el formulario deja el campo vacío al pasar a moneda extranjera y el
servidor rechaza tanto el valor vacío como el 1,0000, exigiendo la cotización real en pesos. Un prellenado de
viaje en moneda extranjera conserva la cotización de los tramos.

**Importes en `DECIMAL`, nunca en punto flotante.** En el módulo de facturación el redondeo es parte de la regla: los
importes se guardan con dos decimales y los cálculos intermedios con cuatro, redondeando una sola vez al resultado.

**Relación con el resto del sistema:** el renglón de detalle admite `equipo_id`, de modo que las líneas de concepto
`UNIDAD: <patente>` se asocian al equipo y habilitan el informe de ingresos por unidad comparado con el costo de
mantenimiento de esa misma unidad.

**Barrido automático de comprobantes pendientes.** Los comprobantes en estado `PENDIENTE` con una antigüedad mayor
a N minutos se revisan automáticamente mediante el comando `facturacion:reconciliar-pendientes` y la etapa del ciclo
interno `notificaciones:ciclo:facturacion_pendientes`. N se configura con `facturacion.reconciliacionMinutos` (por
defecto 10 minutos). Por cada pendiente se consulta el estado ante ARCA usando su referencia externa, sin reemitir
nunca el comprobante. Si la consulta sigue en `PENDIENTE`, no se cambia el estado ni se liberan los tramos; si ARCA lo
autoriza, el comprobante pasa a `AUTORIZADO`; si lo rechaza o el portal devuelve `ERROR` definitivo, el comprobante
queda en `RECHAZADO` o `ERROR` y los tramos vinculados se liberan en la misma transacción. PENDIENTE sobre PENDIENTE
solo agrega una novedad al historial cuando cambia el código conocido, para que el barrido repetido no llene el
historial de repeticiones.

**Códigos del estado pendiente y salida segura.** El portal distingue tres situaciones en un pendiente:
`NO_RECIBIDA` (404 con `detail.status = no_recibida`: el portal nunca registró el pedido), `EMISION_INCIERTA`
(el portal reservó un número `cbte_nro` o respondió 409 con `EMISION_ESTADO_INCIERTO`: ARCA pudo haber autorizado y
el código original se normaliza a `EMISION_INCIERTA`) y `EMISION_EN_PROCESO` (409: el portal todavía está
procesando la referencia). Un 404 sin `no_recibida` es `ArcaUnavailableException`, porque no prueba que ARCA no
haya recibido la emisión (URL o proxy mal configurado); una respuesta con `environment` distinto al de la conexión
es `ArcaConfigurationException`. Mientras el estado no sea definitivo, ningún tramo se libera salvo rechazo o error
definitivo con número ausente.

Desde la ficha, un comprobante `PENDIENTE` ofrece dos salidas, ambas con permiso `facturacion.emitir`, CSRF y
auditoría: **reintentar emisión** (`POST /mantenimiento/facturacion/{id}/reintentar`) reconstruye el mismo pedido
(misma referencia, fecha, tipo, punto de venta e importes) con el cliente actual, consulta primero el estado por
referencia y reenvía con `authorize()` cuando el portal responde `NO_RECIBIDA` o `EMISION_INCIERTA`; si la
consulta devuelve `PENDIENTE` con otro código (o sin código) distinto de `REFERENCIA_INCONSISTENTE`, reenvía solo
si pasaron más de diez minutos desde la creación del comprobante (con diez minutos o menos informa que todavía se está
procesando y que hay que esperar). Nunca reenvía con código `REFERENCIA_INCONSISTENTE`. Audita
`facturacion.emision_reintentada` antes de reenviar y, si la consulta ya trae un resultado definitivo, lo aplica sin
reemitir. Si el portal no responde o la emisión queda incierta, el comprobante sigue `PENDIENTE` con una novedad en
el historial y los tramos reservados; una configuración inválida se informa sin descartar ni liberar nada.
**Descartar** (`POST /mantenimiento/facturacion/{id}/descartar`) exige un motivo de 5 a 255 caracteres, que el
comprobante tenga más de diez minutos desde su creación y que el portal confirme `NO_RECIBIDA`; con
`EMISION_INCIERTA`, en proceso, portal caído o configuración inválida no descarta y explica por qué; si el portal ya
tiene un resultado definitivo, lo aplica. El descarte no borra el comprobante: lo pasa a `ERROR` con código
`DESCARTADO`, guarda el motivo en el historial y en la auditoría `facturacion.comprobante_descartado` (antes,
después y motivo) y libera los tramos en la misma transacción. La ficha expone `puedeReintentar`, `puedeDescartar`
(solo con último código `NO_RECIBIDA`) y el ambiente de la conexión para la confirmación.

### 5.15 Interfaz agéntica (Agentic First)

La plataforma incorpora una interfaz agéntica como interfaz principal de operación, sin duplicar reglas ni reemplazar la interfaz tradicional:

- El **catálogo modular de capacidades** por bounded context declara cada operación con parámetros estructurados, permiso, alcance de empresa/sucursal, tipo de operación, riesgo, política de confirmación, idempotencia, auditoría y pruebas de paridad.
- El agente reutiliza los **mismos casos de uso de aplicación y reglas de dominio** que la interfaz tradicional. No puede ejecutar SQL libre ni operaciones de escritura generadas por IA.
- Las lecturas y análisis se ejecutan dentro del alcance autorizado. Las escrituras requieren **vista previa estructurada, confirmación persistida en servidor, vinculación a la propuesta y argumentos canónicos del servidor, idempotencia y auditoría**.
- Las operaciones sensibles requieren confirmación reforzada y motivo cuando corresponda. Las operaciones incompatibles con el agente (autenticación, contraseñas, migraciones, provisión demo, secretos de integración sin diseño específico) quedan bloqueadas o documentadas como excepción.
- El agente resuelve entidades con evidencia, pide aclaraciones ante ambigüedad y pide los datos faltantes; nunca inventa kilometrajes, importes, fechas, IDs ni resultados.
- La experiencia objetivo es el **Centro de Operaciones IA** de pantalla completa, complementado por el asistente flotante contextual; el detalle está en `docs/architecture/AGENTIC_WORKSPACE_UX.md`.
- La evolución se rige por `docs/architecture/AGENTIC_ROADMAP.md`; la cobertura agéntica se calcula desde el inventario/catálogo real (`docs/architecture/AGENTIC_SYSTEM_AUDIT.md`) y no se estima manualmente.
- Una funcionalidad nueva no se considera terminada hasta cumplir la Definition of Done Agentic de `AGENTS.md`, salvo excepción explícita, justificada, documentada y aprobada.

## 6. Pantallas requeridas

### 6.1 Acceso y navegación

- Inicio de sesión.
- Recuperación o restablecimiento administrativo de contraseña.
- Selector de sucursal cuando el usuario tenga más de una.
- Menú visible según permisos.
- Inicio adaptado al rol: el técnico no debe atravesar paneles administrativos para llegar a su trabajo.

### 6.2 Bandeja personal y carga rápida

- Vista `Mi trabajo` con órdenes asignadas, vencidas, de hoy, próximas y en espera.
- Botón persistente `Informar falla` accesible desde teléfono.
- Selección del equipo por búsqueda, código/patente o lectura de QR.
- Formulario breve con descripción, condición operativa y adjunto.
- Aviso de posibles solicitudes duplicadas antes de confirmar.
- Confirmación visible con número y estado de la solicitud.
- Línea de tiempo con comentarios, cambios de estado y responsable.

### 6.3 Panel principal

Indicadores mínimos:

- Mantenimientos vencidos.
- Mantenimientos próximos.
- Órdenes abiertas.
- Equipos detenidos o en mantenimiento.
- Equipos sin lectura reciente.
- Solicitudes nuevas sin revisar.
- Órdenes bloqueadas por repuestos, proveedor o autorización.
- Órdenes con cierre incompleto o datos de baja calidad.

Listas de acción:

- Próximos vencimientos ordenados por urgencia.
- Órdenes demoradas.
- Garantías próximas a vencer.

Filtros:

- Empresa.
- Sucursal.
- Tipo de equipo.
- Estado.
- Rango de fechas.

### 6.4 Equipos

- Listado con búsqueda, filtros y exportación.
- Alta y edición.
- Ficha general.
- Lecturas.
- Planes preventivos.
- Órdenes e historial.
- Repuestos colocados y garantías.
- Adjuntos.
- Relaciones actuales e históricas con otros equipos.
- Código QR imprimible para abrir la ficha o informar una falla.

### 6.5 Mantenimiento

- Tipos de servicio.
- Tareas.
- Plantillas.
- Aplicación de plantilla a varios equipos.
- Planes por equipo.
- Vista de próximos, vencidos y sin datos.

### 6.6 Solicitudes y avisos

- Bandeja de nuevas, en revisión, postergadas y convertidas.
- Búsqueda de duplicados y agrupación.
- Priorización por criticidad, condición operativa y antigüedad.
- Aprobación, rechazo o postergación con motivo.
- Conversión de una o varias solicitudes en orden de trabajo.
- Seguimiento del estado por parte del solicitante.

### 6.7 Órdenes

- Listado y filtros.
- Alta manual o desde un vencimiento.
- Edición según estado.
- Cambio de estado.
- Registro de trabajos y repuestos.
- Adjuntos.
- Vista previa e impresión PDF.
- Historial de cambios.
- Vista `Mi trabajo` para técnicos.
- Inicio/pausa/reanudación con motivo de espera.
- Línea de tiempo de comentarios y novedades.
- Validación guiada del cierre.

### 6.8 Proveedores y talleres

- Listado.
- Alta, edición e inactivación.
- Historial de órdenes atendidas.

### 6.9 Importaciones

- Descarga de plantillas.
- Carga de archivo.
- Vista previa.
- Errores por fila.
- Confirmación.
- Historial de importaciones.

### 6.10 Administración

- Empresas y sucursales.
- Usuarios, roles y permisos.
- Configuración de alertas y destinatarios.
- Parámetros generales.
- Auditoría.

---

### 6.11 Neumáticos y gomería

- Padrón de neumáticos con estado, ubicación, equipo y rendimiento.
- Alta y edición de neumático.
- Ficha del neumático con historial completo de colocaciones, extracciones y cambios de estado.
- Mapa de posiciones y armado del equipo: la pantalla Neumáticos → Armado muestra el camión (tractor) y sus semis vigentes enganchados, con las posiciones ocupadas y libres por eje, lado y rueda. La configuración de ejes por equipo (`neumatico_armado_ejes`: 1 a 10 ejes, SIMPLE o DOBLE) se guarda o se sugiere si no hay guardada; solo se asignan neumáticos a posiciones libres, registrando la lectura de km en la unidad y, si el semirremolque no controla km, en el camión/tractor, y la extracción sigue en la ficha del neumático.
- Depósito con existencias, ingresos y salidas por planilla.
- Bandeja de inconsistencias: neumáticos con ciclo de vida incoherente o ubicación duplicada.
- Rendimiento promedio por marca y modelo.
- Apertura de orden de gomería desde la ficha del neumático.

### 6.12 Viajes y costos operativos

- Listado de viajes con filtros por empresa, sucursal, equipo, chofer y período.
- Alta y cierre de viaje con odómetro de salida y de regreso.
- Carga de tramos, combustible y gastos sobre un viaje.
- Ficha de viaje con resumen de kilómetros, consumo y costo.
- Indicador de consumo y costo por kilómetro por equipo.
- Indicador de costo total por equipo en el período.
- Bandeja de lecturas derivadas pendientes de revisión por incoherencia.
- Exportación de viajes, consumos y costos a Excel o CSV.

### 6.13 Facturación

- Emisión de comprobante con cálculo de netos en vivo.
- Listado de comprobantes con filtros por tipo, cliente, período y estado.
- Ficha de comprobante con detalle, CAE, estado ante ARCA y reimpresión.
- Numeración por empresa, tipo y punto de venta.
- Catálogos de alícuotas, formas de pago, bonificaciones y retenciones.
- Clientes del circuito de facturación con saldo y límite de crédito.
- Informe de ingresos por unidad.
- Consulta del estado de autorización de un comprobante.
- Configuración de facturación por empresa (`facturacion.configurar`): conexión con el Portal
  Vogel —URL base, ambiente, timeout, CUIT del certificado y API key cifrada que nunca se
  muestra—, emisor fiscal (CUIT, razón social, domicilio, condición de IVA, ingresos brutos e
  inicio de actividades) y carga idempotente de las alícuotas estándar de ARCA. Pensada para
  entornos sin CLI (Ferozo): reemplaza al comando de conexión y al seeder.
- Prueba de conexión desde la configuración (`facturacion.configurar`, solo lectura):
  `GET /mantenimiento/facturacion/configuracion/probar` comprueba la configuración guardada
  —conexión activa y clave legible, Portal Vogel con una referencia inexistente y los parámetros
  de exportación, clave de API, empresa/servicio/ambiente, certificado y CUIT devuelto, datos
  obligatorios del emisor y alícuotas activas con código de ARCA— y devuelve un checklist tipado
  con estados `ok`, `error`, `aviso` y `sin_comprobar`. Informa el ambiente (Homologación
  (pruebas) o Producción (facturas reales)) y nunca emite, reserva ni guarda nada; la API key
  nunca aparece en la respuesta. Cada llamada remota usa como máximo el menor entre el timeout
  configurado y 15 segundos, con hasta dos llamadas. Un resultado con errores es HTTP 200; sin
  permiso es 403 y una falla inesperada, 500 con mensaje genérico y registro sin secretos.
- Datos fiscales del cliente receptor editables desde Viajes → Maestros: tipo de documento
  (CUIT/DNI/otro) y condición de IVA de ARCA, validados con la misma regla de documento de la
  emisión. Un cliente sin tipo o sin condición queda «incompleto para facturar» y no puede ser
  receptor; los clientes históricos sin tipo conservan su identificación fiscal libre.


## 7. Orden de trabajo impresa

El PDF debe ser A4, legible en blanco y negro y contener:

- Empresa, sucursal y número de orden.
- Fecha de emisión y programación.
- Equipo, código interno, patente, marca y modelo.
- Kilometraje y horómetro de ingreso.
- Chofer al momento de la intervención, si fue informado.
- Taller propio o proveedor externo.
- Motivo o falla informada.
- Trabajos solicitados.
- Espacio para diagnóstico.
- Lista de tareas.
- Repuestos utilizados.
- Observaciones.
- Fechas de recepción y entrega.
- Firmas del responsable y del taller.

La versión finalizada puede incorporar los trabajos realizados, costos y lecturas de salida.

---

## 8. Alertas por correo

El proceso automático se ejecutará diariamente, inicialmente a las 07:00.

Debe controlar:

- Mantenimientos próximos.
- Mantenimientos vencidos.
- Equipos sin lectura reciente.
- Garantías próximas a vencer.
- Órdenes abiertas durante más tiempo que el umbral configurado.

Formato recomendado: un resumen por sucursal, en lugar de un correo por cada elemento.

Requisitos:

- Enlaces directos a cada registro.
- Registro del resultado de cada ejecución.
- Registro del destinatario y contenido lógico enviado.
- Prevención de envíos duplicados.
- Bloqueo para impedir ejecuciones simultáneas.
- Reintento controlado ante fallas temporales de SMTP.
- Los errores deben quedar registrados aunque no se pueda enviar el correo.
- Permitir preferencias por destinatario o rol y diferenciar resúmenes diarios de alertas críticas.
- No notificar comentarios internos o cambios menores por correo salvo suscripción explícita.

Implementación preferida: comando de CodeIgniter ejecutado por la tarea programada de Ferozo. Como alternativa, endpoint HTTPS protegido, únicamente si el hosting no permite PHP CLI.

```mermaid
flowchart TD
    A["Cron diario 07:00"] --> B{"¿Ya hay una ejecución activa?"}
    B -->|Sí| X["Finalizar sin duplicar"]
    B -->|No| C["Evaluar planes, garantías y órdenes"]
    C --> D["Agrupar novedades por sucursal"]
    D --> E{"¿Evento ya notificado?"}
    E -->|Sí| F["Omitir duplicado"]
    E -->|No| G["Enviar resumen por SMTP"]
    G --> H["Registrar resultado"]
    F --> H
```

---

## 9. Reglas generales de negocio

1. No eliminar físicamente información histórica de mantenimiento.
2. Los catálogos utilizados deben inactivarse, no borrarse.
3. Las operaciones que actualicen orden, lectura y plan deben usar transacciones.
4. Un equipo dado de baja conserva todo su historial.
5. Un acoplado y un tractor tienen historiales de mantenimiento independientes.
6. No puede existir más de una relación activa incompatible para el mismo acoplado.
7. Un mantenimiento vence por el primer criterio alcanzado.
8. Los valores actuales de uso se derivan de la última lectura válida.
9. Las correcciones sensibles requieren motivo y auditoría.
10. Los adjuntos no deben ser accesibles mediante una URL pública predecible.
11. Todos los listados deben paginarse y filtrar del lado del servidor.
12. Los reportes deben respetar permisos y sucursales autorizadas.
13. Las solicitudes duplicadas deben vincularse o agruparse, no copiarse silenciosamente.
14. La prioridad del solicitante no reemplaza la clasificación del responsable.
15. Todo estado de espera debe incluir un motivo visible.
16. La interfaz de campo debe minimizar campos y clics; la información administrativa se completa durante la revisión o cierre.
17. Los indicadores no deben calcularse si faltan los datos mínimos; deben mostrar `sin datos suficientes` en lugar de inventar un valor.
18. Un viaje solo genera lectura si tiene kilometraje de regreso informado y fecha de regreso válida.
19. La lectura derivada de un viaje nunca puede hacer retroceder el odómetro vigente del equipo; si lo haría, se rechaza con motivo visible.
20. Un viaje se conserva aunque su odómetro o sus fechas sean incoherentes: se registra la inconsistencia para revisión, no se descarta en silencio.
21. Un neumático conserva su historial completo y no se borra físicamente: se da de baja.
22. Un neumático tiene una sola ubicación activa.
23. La fecha de extracción no puede ser anterior a la de colocación, y el rendimiento solo se informa si ambos kilometrajes son válidos.
24. La gomería se registra siempre como orden de trabajo, nunca como un registro suelto.
25. El número de comprobante lo asigna ARCA al autorizar y se guarda al persistir el comprobante, con unicidad por empresa, tipo y punto de venta garantizada por un índice único.
26. Un comprobante autorizado con CAE no se modifica ni se anula: se emite una nota de crédito.
27. Un comprobante con CAE vencido no se reimprime sin autorización vigente.
28. Un viaje `PLANIFICADO` o `EN_CURSO` se puede editar. Al cerrarlo, todos sus tramos deben tener flete de
    facturación y de liquidación; mientras está abierto, ambos fletes pueden quedar pendientes.

---

## 10. Seguridad y calidad

- Contraseñas almacenadas con hash seguro provisto por el framework.
- Protección CSRF en formularios.
- Validación y autorización en servidor.
- Consultas parametrizadas mediante Query Builder/Modelos.
- Escape de salida para evitar XSS.
- Sesiones seguras y expiración por inactividad.
- Límite de intentos de inicio de sesión.
- Validación de tipo, tamaño y extensión real de adjuntos.
- Archivos privados fuera de `public_html` cuando el hosting lo permita; de lo contrario, carpeta protegida y descarga mediante controlador autorizado.
- Variables sensibles fuera del repositorio mediante `.env`.
- Copias de seguridad de base de datos y adjuntos.
- Registro de errores sin exponer trazas al usuario final.

---

## 11. Reportes de la primera versión

1. Mantenimientos próximos y vencidos.
2. Historial de mantenimiento por equipo.
3. Órdenes por estado, período, sucursal, equipo y proveedor.
4. Costos de mantenimiento por equipo y período.
5. Repuestos colocados por equipo.
6. Garantías vigentes y próximas a vencer.
7. Equipos sin lecturas recientes.
8. Tiempo de detención por equipo, calculado desde las órdenes cuando existan fechas válidas.
9. Solicitudes por estado, antigüedad, prioridad y equipo.
10. Tiempo desde solicitud hasta revisión y desde aprobación hasta cierre.
11. Motivos de espera y órdenes bloqueadas.
12. Calidad de datos: órdenes cerradas sin causa codificada, sin tiempos válidos o con observaciones insuficientes.
13. Consumo y costo por kilómetro por equipo en el período.
14. Costo total por equipo: combustible, gastos de viaje, mantenimiento y repuestos.
15. Ingresos por unidad, facturados y cobrados.
16. Margen por unidad: ingresos facturados menos costo operativo y de mantenimiento.
17. Rendimiento de neumáticos por marca, modelo y período de uso.
18. Neumáticos con ciclo de vida incoherente, ubicación duplicada o sin rendimiento calculable.
19. Viajes con odómetro o fechas inconsistentes.
20. Comprobantes pendientes de autorización, anulados y con CAE por vencer.

Indicadores como MTBF, MTTR o cumplimiento preventivo solo se mostrarán cuando su definición y datos mínimos estén validados. En la primera versión:

- `MTTR`: promedio de tiempo real de reparación de correctivos con inicio y fin válidos; no equivale automáticamente al tiempo total que la orden permaneció abierta.
- `Cumplimiento preventivo`: trabajos preventivos completados dentro del umbral acordado dividido por trabajos preventivos vencidos en el período.
- `Tiempo de respuesta`: tiempo entre la solicitud y su primera revisión.
- Los equipos sin horas de operación o sin fallas clasificadas no participan de métricas que requieran esos datos.

Los listados principales deben exportarse a Excel o CSV. No se requiere un constructor de reportes personalizado.

---

## 12. Entregables esperados

- Código fuente versionado en Git.
- Archivo `.env.example` sin credenciales.
- Migraciones de base de datos.
- Seeders para roles, permisos, estados y catálogos iniciales.
- Aplicación desplegable en el hosting Ferozo.
- Manual breve de instalación y actualización.
- Manual básico de usuario.
- Plantillas de importación.
- Plantilla PDF de orden de trabajo.
- Configuración documentada de la tarea programada.
- Pruebas automatizadas de las reglas críticas.
- Procedimiento de copia de seguridad y recuperación.

---

## 13. Pruebas mínimas obligatorias

El programador deberá cubrir, al menos, los siguientes casos:

1. Vencimiento únicamente por fecha.
2. Vencimiento únicamente por kilómetros.
3. Vencimiento únicamente por horómetro.
4. Vencimiento combinado donde vence primero la fecha.
5. Vencimiento combinado donde vencen primero los kilómetros.
6. Estado próximo según cada tipo de anticipación.
7. Plan sin lectura suficiente marcado como `SIN_DATOS`.
8. Rechazo de lectura inferior sin autorización.
9. Actualización transaccional de lectura actual.
10. Finalización de orden y recálculo del plan.
11. Imposibilidad de finalizar una orden incompleta.
12. Detección de orden cancelada o finalizada como no editable normalmente.
13. Numeración única ante dos altas simultáneas.
14. Prevención de duplicados en importación.
15. Prevención de correos duplicados al ejecutar dos veces el proceso.
16. Restricción de datos por sucursal.
17. Restricción de acciones por permiso.
18. Descarga autorizada de adjuntos privados.
19. Creación rápida de solicitud desde teléfono.
20. Detección y agrupación de solicitudes duplicadas.
21. Conversión trazable de una o varias solicitudes a una orden.
22. Asignación y visualización de `Mi trabajo` por técnico.
23. Rechazo de cierre correctivo sin causa, acción y resultado.
24. Registro obligatorio de motivo al poner una orden en espera.
25. Cálculo de detención solamente con fechas válidas.
26. Prevención de una tormenta de notificaciones ante ejecuciones o cambios repetidos.
27. Un viaje con km de regreso y fecha válida genera una lectura del equipo con origen `VIAJE`.
28. Un viaje sin km de regreso no genera lectura.
29. Un viaje con fecha de regreso anterior a la de salida se conserva y queda marcado para revisión.
30. Un viaje cuyo odómetro haría retroceder el equipo se rechaza con motivo.
31. El consumo en litros por cien kilómetros se calcula solo con km y litros válidos.
32. El costo por kilómetro no se informa sin datos suficientes.
33. Un neumático que cambia de estado por una transición no permitida es rechazado.
34. Un neumático no puede tener dos ubicaciones activas.
35. El rendimiento no se informa si la extracción es anterior a la colocación.
36. La entrada al depósito no puede dejar existencias negativas.
37. Una gomería crea una orden de trabajo con origen `GOMERIA` y queda en el historial del equipo.
38. El número asignado por ARCA al autorizar se guarda al persistir el comprobante: dos emisiones concurrentes no obtienen el mismo número (unicidad por empresa, tipo y punto de venta).
39. Un comprobante con CAE no puede modificarse ni anularse; requiere nota de crédito.
40. Un comprobante con CAE vencido no se reimprime.
41. El cálculo de netos con bonificación, IVA y retención redondea una sola vez al resultado.
42. Los listados de viajes, consumos, cheques y comprobantes respetan empresa y sucursal.

---

## 14. Criterios de aceptación

La primera versión se considerará entregada cuando:

- Un administrador pueda configurar sucursales, usuarios y permisos.
- Se puedan registrar todos los tipos de equipo definidos.
- Se puedan cargar e importar lecturas de kilómetros y horas.
- Se puedan crear plantillas y aplicarlas a equipos.
- El sistema clasifique correctamente planes al día, próximos, vencidos y sin datos.
- Se pueda crear una orden preventiva o correctiva.
- Se pueda informar una falla desde el teléfono en pocos pasos y seguir su estado.
- El responsable pueda revisar, agrupar, postergar, rechazar o convertir solicitudes en órdenes.
- Cada técnico disponga de una bandeja clara con su trabajo asignado.
- Se pueda imprimir la orden y guardar su PDF.
- Se puedan registrar tareas, diagnóstico, repuestos, costos y garantías.
- Al finalizar una orden se actualicen el historial, las lecturas y el plan relacionado.
- Se pueda consultar el historial completo de un equipo.
- El panel muestre información accionable por sucursal.
- El proceso programado envíe un resumen por correo sin duplicaciones.
- Los roles y restricciones por sucursal funcionen correctamente.
- Los reportes y exportaciones acordados estén disponibles.
- Existan copias de seguridad documentadas y una instalación reproducible.
- Un piloto con equipos, planes y órdenes reales haya sido completado por usuarios finales antes del despliegue general.
- Toda funcionalidad nueva o modificada cumpla el criterio Agentic First y la Definition of Done de `AGENTS.md` (interfaz tradicional + agente, mismos permisos, confirmación persistida, idempotencia, auditoría y pruebas de paridad), o cuente con una excepción explícita, justificada, documentada y aprobada.

---

## 15. Etapas sugeridas de desarrollo

Las casillas reflejan el estado al 24 de octubre de 2026.

### Etapa 1 — Base del sistema

- Proyecto, configuración y autenticación.
- Empresas, sucursales, roles y permisos.
- Catálogos generales.

### Etapa 2 — Equipos y lecturas

- Equipos, adjuntos y relaciones.
- Lecturas manuales.
- Importaciones básicas.

### Etapa 3 — Mantenimiento preventivo

- Servicios, tareas y plantillas.
- Planes y motor de vencimientos.
- Panel de próximos y vencidos.

### Etapa 4 — Órdenes de trabajo

- Solicitudes, avisos, revisión y agrupación.
- Flujo completo de órdenes.
- Tareas, repuestos, costos y garantías.
- PDF e impresión.

### Etapa 5 — Alertas, reportes y cierre

- Correos y tarea programada.
- Reportes y exportaciones.
- Auditoría, pruebas, documentación y despliegue.

### Etapa 6 - Viajes y costos operativos

- [ ] Migración de flota, choferes y odómetro. Bloqueada por D5, D6 y D7.
- [x] Viajes con tramos, combustible y gastos.
- [x] Cierre de viaje que genera lectura del equipo.
- [x] Consumo y costo por kilómetro.
- [x] Importación del historial y de la facturación histórica, con análisis de rentabilidad.
- [ ] Aprobación y pago de liquidaciones del chofer.

El detalle del circuito económico —tramos con dos fletes, imputación de costos por tramo, cuenta corriente y otros
haberes, liquidación del chofer y margen por viaje y por tramo— está en
`ESPECIFICACION_VIAJES_CIRCUITO_LIQUIDACION.md`.

### Etapa 7 - Neumáticos y gomería

- Padrón, ciclo de vida y ubicación.
- Depósito con ingresos y salidas.
- Gomería como orden de trabajo.
- Rendimiento por neumático.

### Etapa 8 - Facturación electrónica

- Comprobantes, detalle y cálculo de netos.
- Número asignado por ARCA al autorizar, guardado al persistir el comprobante con unicidad por empresa, tipo y punto de venta.
- Puerto de autorización ante ARCA e integración con el certificado.
- Ingresos por unidad y margen por unidad.

Las etapas 6 a 8 dependen de datos que no se pueden deducir del sistema existente. Antes de arrancarlas deben confirmarse: la situación del certificado de ARCA, el alcance de cobranzas, el padrón de flota con su ficha técnica, las sucursales reales y la fuente actual del historial de mantenimiento. El detalle está en `PLAN_AMPLIACION_NEUMATICOS_VIAJES_FACTURACION.md`.

Plazo comercial estimado para la primera versión: **8 a 10 semanas**, sujeto a disponibilidad de datos, validaciones y devoluciones del cliente.

```mermaid
flowchart LR
    E1["1. Base"] --> E2["2. Equipos"]
    E2 --> E3["3. Planes"]
    E3 --> E4["4. Órdenes"]
    E4 --> E5["5. Alertas y cierre"]
    E5 --> E6["6. Viajes"]
    E6 --> E7["7. Neumáticos"]
    E7 --> E8["8. Facturación"]
```

---

## 16. Supuestos y puntos a confirmar antes de programar

Estas definiciones no impiden iniciar el proyecto, pero deben confirmarse durante el relevamiento inicial:

1. Nombre de la empresa y listado inicial de sucursales.
2. Cantidad aproximada de equipos a importar.
3. Archivo real disponible desde Gestya u otro sistema.
4. Formato definitivo de numeración de órdenes.
5. Logo y datos que deben aparecer en el PDF.
6. Destinatarios y anticipaciones iniciales de los correos.
7. Plazo para considerar una lectura como desactualizada.
8. Plazo para considerar una orden como demorada.
9. Moneda de los costos; inicialmente se asumirá ARS. **Confirmado el 07/12/2026:** ARS en la primera versión, sin conversión.
10. Si los costos son obligatorios u opcionales al finalizar. **Cerrado el 07/12/2026:** son obligatorios por concepto; cerrar sin costo exige motivo escrito (`costo_sin_monto_motivo`). Ver §5.8, «Valorización del costo».
11. Política de conservación y tamaño máximo de adjuntos.
12. Credenciales SMTP y dominio/subdominio de despliegue.

Toda ampliación que modifique de forma material este alcance debe documentarse y aprobarse antes de desarrollarse.

---

## 17. Estrategia de adopción y puesta en marcha

La implementación no debe comenzar con la carga masiva de toda la empresa. Se realizará un piloto controlado con datos reales:

1. Designar un responsable interno del proyecto con capacidad para validar datos y reglas.
2. Seleccionar entre 5 y 10 equipos representativos.
3. Cargar sus lecturas, planes y últimos mantenimientos reales.
4. Ejecutar el circuito completo con al menos un preventivo y un correctivo.
5. Pedir a solicitantes y técnicos que utilicen el sistema desde sus teléfonos.
6. Medir cantidad de pasos, campos abandonados, cierres incompletos y duplicados.
7. Corregir el flujo antes de importar el resto de los equipos.
8. Capacitar por rol con ejemplos del trabajo real, no mediante una explicación general del sistema.

El piloto se considera aprobado cuando un usuario puede informar una falla, el responsable convertirla en orden y el técnico cerrarla sin asistencia del programador, conservando datos suficientes para reconstruir qué ocurrió.

---

## 18. Definición de terminado por funcionalidad

> **Agentic First (v1.4):** además de los criterios de esta sección, rige la Definition of Done específica de `AGENTS.md` («Criterio obligatorio Agentic First»). Las funcionalidades existentes aún no migradas registran su deuda de cobertura agéntica sin bloquear indiscriminadamente el mantenimiento correctivo.

Una funcionalidad se considera terminada únicamente cuando:

- Cumple sus reglas de negocio.
- Aplica permisos y validaciones del lado del servidor.
- Incluye migración o cambio de esquema reproducible.
- Posee pruebas para sus casos críticos.
- Funciona en escritorio y móvil mediante diseño responsive.
- Maneja errores con mensajes comprensibles.
- No rompe información histórica.
- Está documentada cuando requiere configuración u operación especial.
