# Contratos entre contextos

**Fecha:** 05/11/2026 (actualizado 17/12/2026 con la visión Agentic First)
**Estado:** Fase 0 — alcance y contratos, con seguimiento de Automatizaciones.
**Origen:** `docs/PLAN_AMPLIACION_NEUMATICOS_VIAJES_FACTURACION.md` §2.4.
**Nota Agentic First (17/12/2026):** las capacidades del agente deben reutilizar estos contratos y casos de uso; el catálogo modular y las reglas de confirmación/idempotencia están en `docs/architecture/AGENTIC_ARCHITECTURE.md` y el inventario de cobertura en `docs/architecture/AGENTIC_SYSTEM_AUDIT.md`. Ver `VISION.md`.

---

## 1. La regla

**Nadie lee tablas de otro contexto desde Presentación.** Todo cruce pasa por un puerto de
aplicación o un contrato de lectura explícito. Un contexto se referencia por ID; no se
comparten modelos ORM, builders ni entidades.

Este documento es el registro de esos contratos: quién inicia, quién responde, cuál es la
firma exacta y quién falta implementar el adaptador.

---

## 2. Dónde vive cada contrato

Se aplica la convención de `app/Application/<Contexto>/Port/`, con dos variantes:

| Variante | Cuándo | Ejemplo |
|---|---|---|
| **Puerto del consumidor** | El consumidor dispara una acción y necesita que el proveedor la ejecute con su propia semántica. El puerto vive en el `Application` del **consumidor** y el adaptador delega al caso de uso del proveedor. | `TripReadingRecorder` → llama a `RegisterReadingHandler` de Measurement. |
| **Contrato del proveedor** | El proveedor expone una capacidad de lectura que varios consumidores necesitan. El puerto vive en el `Application` del **proveedor** y todos lo consumen por la misma interfaz. | `EquipmentByPlateLookup` → responde Assets, lo usan Viajes, Neumáticos y Facturación. |

Se eligió así para no triplicar la misma consulta y para no filtrar la semántica del
proveedor (el origen de una lectura, por ejemplo) hacia el consumidor.

**Los nombres de las interfaces son en inglés**, como el resto del código. El plan usa
nombres en español; la equivalencia está en la tabla siguiente para que la traza se pueda
seguir.

---

## 3. Registro de contratos

| Plan (nombre en español) | Interfaz real | Archivo | Responde | Estado |
|---|---|---|---|---|
| `EquipoPorPatenteQuery` | `EquipmentFleetLookup` | `app/Application/Assets/Port/EquipmentFleetLookup.php` | Assets | **Implementado.** Resuelve por id y por patente. |
| — (nuevo) | `EmployeeDirectoryLookup` | `app/Application/Employees/Port/EmployeeDirectoryLookup.php` | Employees | **Implementado.** Resuelve el chofer. |
| `RegistrarLecturaCommand` (Viajes) | `TripReadingRecorder` | `app/Application/Trips/Port/TripReadingRecorder.php` | Measurement | **Implementado y en uso.** |
| `RegistrarLecturaCommand` (Neumáticos) | `NeumaticReadingRecorder` | `app/Application/Neumaticos/Port/NeumaticReadingRecorder.php` | Measurement | **Implementado** (`MeasurementNeumaticReadingRecorder`). Colocar y extraer registran la lectura con origen `NEUMATICO` dentro de la misma transacción. `MountNeumatic` puede registrar la lectura en el equipo destino o en el tractor cuando el semi no controla km (`MountNeumaticCommand.readingEquipmentId`, opcional). |
| — (nuevo) | `EquipmentFleetCatalog` | `app/Application/Assets/Port/EquipmentFleetCatalog.php` | Assets (lectura) | **Implementado** por `CodeIgniterEquipmentFleetLookup`. Equipos activos (`estado = 'ACTIVO'`, sin baja) con el scope de sucursal, para elegir dónde colocar un neumático. Separado de `EquipmentFleetLookup` para no obligar a Viajes a implementar métodos que no usa. |
| — (nuevo, 21/12/2026) | `EquipmentAssemblyCatalog` | `app/Application/Assets/Port/EquipmentAssemblyCatalog.php` | Assets (lectura) | **Implementado** por `CodeIgniterEquipmentFleetLookup`. Compone el camión (tractores activos) y sus semis vigentes (`equipo_relaciones` `TRACTOR_ACOPLADO`, `hasta IS NULL`, en ambas direcciones y bitrén) con `km_actual`, `controla_km` y scope de sucursal. El rol tractor/semi sigue deduciéndose del nombre del tipo de equipo (deuda anotada en §4.1). |
| — (nuevo) | `NeumaticBranchScope` | `app/Application/Neumaticos/Port/NeumaticBranchScope.php` | Organización (lectura) | **Implementado.** Neumáticos confirma que la sucursal es de la empresa y está activa (`CodeIgniterNeumaticBranchScope`). No escribe en `sucursales`. |
| — (nuevo) | `NeumaticRegistryReadModel` | `app/Application/Neumaticos/Port/NeumaticRegistryReadModel.php` | Organización e Identidad (lectura) | **Implementado.** El padrón y la ficha leen el nombre de la sucursal (`sucursales`) y el del usuario de la bitácora (`usuarios`) para mostrarlos. Solo lectura, siempre con la empresa del actor. |
| — (nuevo) | `NeumaticDepositReadModel` | `app/Application/Neumaticos/Port/NeumaticDepositReadModel.php` | Organización e Identidad (lectura) | **Implementado.** La pantalla del depósito lee el nombre de la sucursal del depósito y el del usuario de cada movimiento. Solo lectura, con la empresa y las sucursales del actor. |
| `CostoOperativoPorEquipoQuery` | `OperationalCostByEquipmentQuery` | `app/Application/Trips/Port/OperationalCostByEquipmentQuery.php` | Viajes | **Contrato escrito. Falta adaptador.** |
| `AbrirOrdenGomeriaCommand` | `GomeriaOrderLauncher` + `LaunchGomeriaOrderCommand` | `app/Application/Neumaticos/Port/GomeriaOrderLauncher.php` | WorkOrders | **Implementado.** `CodeIgniterGomeriaOrderLauncher` traduce al caso de uso `OpenGomeriaWorkOrder`; la OT se crea con origen `GOMERIA` y el vínculo en `orden_neumaticos`. |
| Consulta de OTs de gomería de un neumático | `GomeriaOrderHistory` | `app/Application/Neumaticos/Port/GomeriaOrderHistory.php` | WorkOrders (lectura) | **Implementado** por `CodeIgniterNeumaticGomeriaOrderHistory`. La ficha lee número, fecha y estado de las OT vinculadas, siempre con la empresa del actor. No escribe. |
| Publicación de eventos de preventivo | `PreventiveNeumaticEventPublisher` | `app/Application/Neumaticos/Port/PreventiveNeumaticEventPublisher.php` | PreventiveMaintenance | **Contrato escrito. Falta adaptador.** |
| `ArcaGateway` (especificación §5.14) | `ArcaGateway` | `app/Application/Facturacion/Port/ArcaGateway.php` | ARCA (vía Portal Vogel) | **Implementado por `VogelPortalArcaGateway`** (`app/Infrastructure/Facturacion/`), sobre la API `automatizaciones_arca`. ARCA asigna el número; no hay anulación. |
| Parámetros de exportación de Factura E (23/12/2026) | `ExportacionParametrosReader` | `app/Application/Facturacion/Port/ExportacionParametrosReader.php` | Portal Vogel (catálogos de exportación) | **Implementado por `VogelPortalArcaGateway`** sobre `GET /api/v1/facturacion/exportacion/parametros`. Lo consume `ObtenerParametrosExportacion`; nunca expone la API key. |
| Conexión de facturación por empresa | `FacturacionConnectionStore` | `app/Application/Facturacion/Port/FacturacionConnectionStore.php` | Facturación (persistencia propia) | **Implementado** por `CodeIgniterFacturacionConnectionStore`. Lee `facturacion_conexiones` por `empresa_id` y `activo = 1`, y descifra la API key con el `encrypter` del proyecto. |
| `NotificarEvento` | `NotifiableEventPublisher` | `app/Application/Notifications/Port/NotifiableEventPublisher.php` | Notifications | **Ya existía. Implementado.** |
| `AcuseLecturaWhatsApp` (nuevo) | `ReadingReceiptNotifier` | `app/Application/Measurement/Port/ReadingReceiptNotifier.php` | Notifications | **Implementado.** Lo dispara `PublicEquipmentReadings` después del commit. |
| Tools del chatbot | `ToolRegistry` | `app/Application/Chatbot/Port/ToolRegistry.php` | Chatbot | **Ya existía. Implementado.** |
| Guías de uso del chatbot | `UsageGuideCatalog` + `UsageGuideLinkBuilder` | `app/Application/Chatbot/Guide/Port/UsageGuideCatalog.php` y `app/Application/Chatbot/Guide/Port/UsageGuideLinkBuilder.php` | Chatbot (mismo contexto) | **Implementado.** Catálogo estático por proveedores (`TripsUsageGuides`), casos de uso `ListUsageGuides` y `GetUsageGuide`, link con `site_url()`; el modelo elige la guía y el backend controla permiso/módulo. No consulta Viajes en tiempo de ejecución ni escribe. |
| — (nuevo, #530) | `BillableLegLookup` | `app/Application/CustomerAccounts/Port/BillableLegLookup.php` | Viajes (lectura) | **Implementado.** Cuenta corriente lee tramo, cliente, flete estimado y estado del viaje; bloquea el tramo al formalizar. No escribe en Viajes. |
| — (nuevo, #589) | `TripCommercialForecast` | `app/Application/Trips/Port/TripCommercialForecast.php` | Cuenta corriente de clientes | **Implementado** por `CustomerAccountsTripCommercialForecast`. Viajes avisa, dentro de su transacción, que cambió lo que un tramo le va a cobrar al cliente; la cuenta corriente actualiza la deuda prevista. Viajes no sabe qué hace con el aviso. |
| — (nuevo) | `ViajesDeclaradosReader` | `app/Application/Telematic/Port/ViajesDeclaradosReader.php` | Viajes (lectura) | **Implementado.** Telemetría lee los viajes en curso y finalizados con su tractor y los litros declarados por el chofer, para conciliarlos con el sensor del tanque. No escribe en Viajes. |
| — (nuevo) | `LecturaKmVigenteReader` | `app/Application/PreventiveMaintenance/Port/LecturaKmVigenteReader.php` | Medición (lectura) | **Implementado.** Preventivo lee la lectura que define el odómetro actual y su fecha, para anclar el GPS. No escribe lecturas. |
| — (nuevo, rediseño del portal) | `FleetAvailabilityReadModel` | `app/Application/Platform/Port/FleetAvailabilityReadModel.php` | Registro de activos + Ejecución de mantenimiento (lectura) | **Implementado** por `CodeIgniterFleetAvailabilityReadModel`. El portal lee los equipos activos (`estado = 'ACTIVO'`, sin borrar) con su sucursal actual y sus OT abiertas (estado distinto de `FINALIZADA` y `CANCELADA`, la misma regla que `hasOpenOrders`), y los clasifica con `EquipmentAvailability` en Operativo, En taller o Detenido. Solo lectura, con la empresa y las sucursales del actor y `equipos.ver`. No escribe en ningún contexto. |
| — (nuevo) | `OdometroGpsReader` | `app/Application/PreventiveMaintenance/Port/OdometroGpsReader.php` | Telemetría (lectura) | **Implementado.** Preventivo lee el odómetro del GPS para estimar el km actual y anticipar el service. |
| Módulo de Combustible: lectura de las cargas del viaje | `FuelPanelReader` | `app/Application/Trips/Port/FuelPanelReader.php` | Viajes (lectura, mismo contexto) | **Implementado.** El módulo de Combustible de la plataforma lee `viaje_operativo_combustible`, la misma tabla que usa la conciliación: módulo y tabla no pueden discrepar. No cruza de contexto. |
| Módulo de Combustible: conciliación con el sensor | `GetConciliacionCombustible` | `app/Application/Telematic/GetConciliacionCombustible.php` | Telemetría (lectura) | **Implementado.** La consume el módulo de Combustible (`viajes/combustible`) además de Gerencial. Exige `gerencial.flota.ver`: sin ese permiso el módulo muestra lo declarado y no inventa una comparación. No escribe nada. |
| Módulo de Combustible: monedas y cotizaciones | `PendingFuelPriceRepository::currencies()` | `app/Application/Trips/Port/PendingFuelPriceRepository.php` | Viajes (lectura, mismo contexto) | **Implementado.** El módulo usa el catálogo de monedas de la empresa para cargar una carga en la moneda en que se pagó. Sin `viajes.operar` el módulo no ofrece cargar nada. |
| Alta de conceptos desde el viaje | `TripConceptCatalog` | `app/Application/Trips/Port/TripConceptCatalog.php` | Viajes (escritura, mismo contexto) | **Implementado.** El alta en línea del viaje escribe en `viajes_conceptos`, el mismo catálogo que administra Maestros de Viajes: el concepto nuevo y el concepto del maestro son la misma fila y comparten la misma regla de dominio (`TripConcept`). No cruza de contexto. |
| Cancelación de mensajes al chofer desvinculado (#593) | `PendingDriverNotifications` | `app/Application/Employees/Port/PendingDriverNotifications.php` | Notifications (escritura de cancelación) | **Implementado.** Empleados cierra la asignación y Notifications marca `OMITIDA` las entregas `PENDIENTE`/`REINTENTO` del chofer para esa unidad. No toca entregas ya aceptadas ni notificaciones internas. |
| Elegibilidad de destinatarios chofer (#594) | `DriverNotificationEligibilityReader` | `app/Application/Notifications/Port/DriverNotificationEligibilityReader.php` | Employees + Assets + Organization (lectura) | **Implementado.** Notifications lo usa al generar y al despachar cualquier mensaje al chofer. El criterio único vive en `DriverNotificationEligibilityPolicy`; ningún adaptador replica el predicado. |
| Destinatario del resumen diario por usuario | `UserNotificationEmailPolicy` + `NotificationDeliveryQueue::schedule(..., ?string $deliveryEmail = null)` | `app/Application/Notifications/UserNotificationEmailPolicy.php` y `app/Application/Notifications/Port/NotificationDeliveryQueue.php` | Notifications → Organization (lectura directa preexistente de `usuarios.email_notificaciones` bajo `NotificationRecipientResolver`, sin nuevo puerto de Organization) y Presentation (ABM tenant) | **Implementado.** La política resuelve la precedencia `email_notificaciones → email`; el resolver de infraestructura lee esos campos directamente bajo el contrato `NotificationRecipientResolver` (sin nuevo puerto de Organization). La cola guarda el efectivo en `notificacion_entregas.destinatario`. `usuarios.email` sigue siendo exclusivamente la credencial de ingreso. |
| Resultado de viajes con mantenimiento (#630) | `MaintenanceCostReadModel` | `app/Application/Gerencial/Port/MaintenanceCostReadModel.php` | WorkOrders (lectura) | **Implementado.** Gerencial lee las OT finalizadas por fecha y equipo con sus costos y snapshot histórico; no calcula márgenes ni repuestos. El dominio de WorkOrders clasifica monto, moneda y desglose. No escribe en Viajes ni en OT. |
| Conceptos de costo del cierre (07/12/2026) | `CostConceptCatalog` | `app/Application/WorkOrders/Port/CostConceptCatalog.php` | WorkOrders (lectura y escritura, mismo contexto) | **Implementado** por `CodeIgniterCostConceptCatalog`. Lo consumen el cierre preventivo (`CodeIgniterPreventiveOrderClosure`, del circuito de mantenimiento), el cierre correctivo y la pantalla de catálogo. Scopeado por empresa: un concepto de otra empresa se responde como inexistente. |
| Tramos facturables de un viaje (12/12/2026) | `TramoFacturableReader` | `app/Application/Facturacion/Port/TramoFacturableReader.php` | Viajes (lectura) | **Implementado** por `App\Infrastructure\Trips\CodeIgniterTramoFacturableReader`. Facturación lee los tramos con su cliente, datos fiscales, moneda, cotización, flete en su moneda y en ARS, y estado de vínculo; la pantalla explica por qué un tramo no se puede facturar. No escribe en Viajes. |
| Vínculo comprobante ↔ tramo (12/12/2026) | `ComprobanteViajeRepository` | `app/Application/Facturacion/Port/ComprobanteViajeRepository.php` | Facturación (persistencia propia) | **Implementado** por `CodeIgniterComprobanteViajeRepository`. Único (`empresa_id`, `tramo_id`); `liberarPorComprobante` devuelve el tramo a facturable cuando ARCA rechaza un pendiente. `vincular` recibe la moneda del comprobante y guarda el neto en esa moneda. |
| Estado de facturación de un viaje (12/12/2026) | `EstadoFacturacionDeViaje` | `app/Application/Facturacion/Port/EstadoFacturacionDeViaje.php` | Facturación (lectura) | **Implementado** por `CodeIgniterEstadoFacturacionDeViaje`. Viajes lo consume para mostrar, por tramo, el comprobante que lo facturó y para el indicador del listado. El agregado es regla de Viajes (`EstadoFacturacionDeViajeResumen`). |
| Comprobante autorizado vinculado a un tramo (23/12/2026) | `LegAuthorizedInvoiceLookup` | `app/Application/CustomerAccounts/Port/LegAuthorizedInvoiceLookup.php` | Facturación (lectura), lo consume Cuenta corriente de clientes | **Implementado** por `CodeIgniterLegAuthorizedInvoiceLookup`. Revalida en servidor que el comprobante vinculado siga autorizado, no anulado y con número, y devuelve los datos canónicos mapeados para confirmar la formalización con factura electrónica (#662). No escribe en Facturación. |
| Estado comercial de los tramos de un viaje (23/12/2026) | `TripClosingAccountState` | `app/Application/Trips/Port/TripClosingAccountState.php` | Cuenta corriente de clientes (lectura), lo consume Viajes | **Implementado** por `CustomerAccountsTripClosingAccountState` sobre `CustomerAccountReadModel::tripLegs()`. Viajes lee, por tramo de un viaje finalizado, el estado comercial (`FORMALIZADO`, `PENDIENTE`, `SIN_CLIENTE`, `NO_COBRABLE`), el comprobante autorizado vinculado y el importe sugerido a formalizar (`InvoiceChargeShare`). Sin permiso `clientes.cc.ver` el caso de uso no lo consulta. No escribe en Cuenta corriente ni en Facturación. |

---

## 4. Firmas

### 4.1 `EquipmentFleetLookup` — responde Assets

```php
public function equipment(int $companyId, int $equipmentId): ?array;
public function equipmentByPlate(int $companyId, string $plate): ?array;
// devuelven id, branchId, label, plate, code, tractor y trailer.
// Null si la unidad no existe en la empresa o esta dada de baja.

public function activeTrailers(int $companyId, array $equipmentIds): array;
// Semirremolques vigentes enganchados a cada tractor, indexados por tractor.
```

El consumidor nunca ve el modelo de `equipos`. El `scope` de empresa se aplica dentro del
adaptador: una patente que pertenece a otra empresa se responde como `null`, no como un
error.

**`activeTrailers` es lo que permite que el formulario de viaje preseleccione el
acoplado.** La relación tractor-acoplado es temporal (`equipo_relaciones.hasta IS NULL`): un
semirremolque no puede estar enganchado a dos tractores a la vez, pero un tractor puede
llevar varios (bitrén). La ficha de equipo deja crear la relación desde cualquiera de las
dos partes, así que el adaptador devuelve el semirremolque tanto si el tractor es el
equipo principal como si es el relacionado, y descarta la parte que no sea semirremolque.

**El rol físico de la unidad** (tractor o acoplado) se deduce hoy del nombre del tipo de
equipo. Es una regla de negocio sobre texto libre: renombrar un tipo la cambia en silencio.
Vive en el contexto que es dueño del catálogo, pero la forma definitiva es un atributo
explícito en `tipos_equipo`, con su carga de datos y su pantalla. Queda anotado como deuda
en §6.

### 4.1.1 `EmployeeDirectoryLookup` — responde Employees

```php
public function driver(int $companyId, int $employeeId): ?array;
// devuelve id, label y active. Null si la persona no existe o fue dada de baja.
```

Lo consume Viajes al asignar el chofer y al imputar otros haberes.

### 4.1.2 `EquipmentAssemblyCatalog` — responde Assets

```php
interface EquipmentAssemblyCatalog
{
    /** @param list<int>|null $branchIds null = todas las sucursales de la empresa */
    public function activeTractors(int $companyId, ?array $branchIds): array;
    // devuelve [{id, branchId, label, plate, code, kmActual, controlsKm}]

    /** @param list<int> $tractorIds @param list<int>|null $branchIds */
    public function activeTrailersByTractor(int $companyId, array $tractorIds, ?array $branchIds): array;
    // devuelve [tractorId => [{id, branchId, label, plate, code, kmActual, controlsKm}]]

    /** @param list<int>|null $branchIds */
    public function assemblyEquipmentById(int $companyId, int $equipmentId, ?array $branchIds): ?array;
    // devuelve {id, branchId, label, plate, code, kmActual, controlsKm, tractor, trailer}
}
```

Lo consume Neumáticos para la pantalla de Armado: `activeTractors` alimenta el
selector de camiones; `activeTrailersByTractor` muestra los semirremolques vigentes
enganchados (la relación `equipo_relaciones` con `tipo_relacion = 'TRACTOR_ACOPLADO'`
y `hasta IS NULL`, aceptada en ambas direcciones porque la ficha la crea desde el
tractor o desde el semi; un tractor puede llevar varios semis —bitrén— y un semi no
se muestra en dos tractores); `assemblyEquipmentById` valida que el equipo a
configurar o asignar sea tractor o semi activo dentro del scope.

`kmActual` sale de `equipos.km_actual` (nullable) y `controlsKm` de
`tipos_equipo.controla_km`. El scope de sucursal es el del actor: `$branchIds === null`
son todas las de la empresa, una lista vacía no devuelve nada y una relación se omite
si cualquiera de las dos unidades está fuera del scope o dada de baja. El rol
tractor/semi se deduce del nombre del tipo de equipo con el criterio ya vigente en el
adaptador (`isTractor`/`isTrailer`), deuda anotada en §4.1. Adaptador:
`CodeIgniterEquipmentFleetLookup` (el mismo que implementa `EquipmentFleetLookup` y
`EquipmentFleetCatalog`).

### 4.2 `TripReadingRecorder` — responde Measurement (ya implementado)

```php
public function record(ActorContext $actor, int $equipmentId, DateTimeImmutable $at, int $kilometers, string $reference): void;
```

El adaptador existente (`CodeIgniterTripReadingRecorder`) no escribe en `lecturas_equipo`:
delega en el caso de uso `RegisterReadingHandler` de Measurement, con origen `VIAJE`. Es el
comportamiento que la especificación exige en §5.13.

### 4.3 `NeumaticReadingRecorder` — responde Measurement

```php
public function record(ActorContext $actor, int $equipmentId, DateTimeImmutable $at, int $kilometers, string $reference): void;
```

**Dependencia declarada:** `EquipmentReading` hoy reconoce `MANUAL`, `ORDEN_TRABAJO`,
`IMPORTACION`, `CARGA_RAPIDA`, `ALTA_INICIAL`, `QR_ANONIMO` y `VIAJE`. No tiene un origen
para eventos de neumático. Hay que agregar `NEUMATICO` a ese dominio **antes** de
implementar el adaptador, y esa adición es un cambio de dominio, no de infraestructura.

**Resuelto el 25/11/2026:** `EquipmentReading::TIRE = 'NEUMATICO'`. `RegisterReadingHandler`
acepta ese origen con `neumaticos.operar` (sin `lecturas.cargar`), y lo trata como a `VIAJE`: un
km menor al actual del equipo, cubierto por una lectura posterior, queda como lectura histórica
y no baja el odómetro (decisión del usuario: las planillas atrasadas se pueden cargar). El
permiso de neumáticos no habilita ningún otro origen.

**Lectura en el tractor (21/12/2026, ronda 2 del armado):** `MountNeumaticCommand.readingEquipmentId`
(opcional, `null` por defecto) permite que la lectura de la colocación se registre en un equipo
distinto del destino. Desde el Armado se usa cuando el semirremolque destino no controla km y el
camión sí: la colocación queda en el semi y la lectura, en el tractor. `MountNeumatic` valida que
ese equipo exista, esté activo y dentro del alcance del actor; si no coincide con el destino y no
cumple, rechaza sin persistir. Sin el parámetro, la lectura sigue siendo del equipo destino.

### 4.4 `OperationalCostByEquipmentQuery` — responde Viajes

```php
public function byEquipment(int $companyId, int $equipmentId, DateTimeImmutable $from, DateTimeImmutable $to): ?array;
// fuel, expenses, driverSettlement, total, kilometers, costPerKilometer, trips
```

Es costo **operativo**, no de mantenimiento: no entra en el `costo_total` de una orden de
trabajo. Se informa por separado. `costPerKilometer` es `null` sin kilómetros válidos, nunca
`0` inventado.

### 4.5 `GomeriaOrderLauncher` — responde WorkOrders

```php
public function launch(ActorContext $actor, LaunchGomeriaOrderCommand $command): GomeriaOrderResult;
// GomeriaOrderResult: id y número de la orden creada
```

`LaunchGomeriaOrderCommand` lleva empresa, sucursal, equipo, neumático, motivo, kilometraje,
fecha y el empleado que reporta. El actor viaja aparte para que el comando siga siendo un DTO.
El adaptador (`CodeIgniterGomeriaOrderLauncher`) abre una orden normal con origen `GOMERIA` y
tipo de servicio de gomería, no un circuito paralelo, y registra el vínculo en
`orden_neumaticos` dentro de la misma transacción. La sucursal de la OT la resuelve WorkOrders
desde `equipos.sucursal_id` y valida que el equipo pertenezca a la empresa y al alcance del actor;
la sucursal del comando no decide, para que el historial siga al equipo aunque el neumático se
haya movido a un depósito de otra sucursal.

La lectura complementaria es `GomeriaOrderHistory`: la ficha del neumático pide a WorkOrders las
OT de gomería vinculadas (número, fecha y estado) en lugar de consultar `ordenes_trabajo` desde
Neumáticos.

### 4.6 `PreventiveNeumaticEventPublisher` — responde PreventiveMaintenance

```php
public function placed(int $companyId, int $equipmentId, int $neumaticId, DateTimeImmutable $at, int $kilometers): void;
public function removed(int $companyId, int $equipmentId, int $neumaticId, DateTimeImmutable $at, int $kilometers): void;
public function retreaded(int $companyId, int $neumaticId, DateTimeImmutable $at): void;
```

Rotación y recapado **se planifican**: el plan preventivo decide cuándo actuar, el preventivo
no inventa una orden. Por eso se publica el hecho y no se abre la orden.

### 4.7 `ArcaGateway` — responde la autoridad de aplicación

```php
public function authorize(ComprobanteParaAutorizar $comprobante): AutorizacionResult;
public function statusByReference(int $companyId, string $externalReference): AutorizacionResult;
```

**Implementado el 10/12/2026** por `VogelPortalArcaGateway`, sobre la API de facturación del Portal Vogel
(`POST /api/v1/facturacion/emitir`, `GET /api/v1/facturacion/por-referencia/{referencia}`): el certificado de
ARCA vive en el portal y Mantenimiento nunca habla con WSFEv1 directamente. La conexión de cada empresa
(URL base, ambiente, API key cifrada) se resuelve con `FacturacionConnectionStore` desde
`facturacion_conexiones`.

ARCA asigna el número: `authorize()` no recibe número y lo devuelve en `AutorizacionResult::numero`. La
consulta de estado es por referencia externa, porque ante un timeout la emisión pudo haber llegado: el
caller consulta con la misma referencia y **nunca** reintenta `authorize()` con otra, porque eso generaría
un segundo CAE. No hay operación de anulación ni de baja: un comprobante con CAE se revierte con una nota de
crédito con comprobante asociado (`CbtesAsoc`), autorizada con el mismo `authorize()`.

Un rechazo de ARCA **no es una excepción**: es un `AutorizacionResult` con `estado = RECHAZADO`, `aprobado =
false`, código, mensaje y observaciones, porque hay que mostrarlo al operador y guardarlo en la traza. El
estado `PENDIENTE` cubre el "todavía no sabemos" (HTTP 409 del portal, o un 404 en la consulta por
referencia: la emisión pudo no haber llegado). Solo son excepciones la configuración
(`ArcaConfigurationException`: sin conexión activa, HTTP 400/401/403) y la indisponibilidad
(`ArcaUnavailableException`: timeout, HTTP 503, respuesta ilegible); en ambos casos el mensaje nunca
contiene la API key.

Los importes viajan ya calculados y como string decimal (`"1210.00"`): el cálculo de netos es del contexto y
ARCA no recalcula.

**Factura E (tipo 19, 23/12/2026):** para `tipoComprobante = 19` el payload agrega el bloque `exportacion`
(`tipo_expo`, `dst_cmp`, `domicilio_cliente`, `cuit_pais_cliente`/`id_impositivo` solo si existen, `forma_pago`,
`incoterms`, `incoterms_ds`, `idioma_cbte`, `fecha_pago` y `permiso_existente`), envía `items` con la descripción en
texto plano, cantidad, precio, unidad de medida, código opcional y bonificación, y fuerza `iva = []` y `tributos = []`
sin enviar `fch_serv_*` aunque el concepto sea 2 o 3. `ComprobanteParaAutorizar` exige moneda `DOL`, IVA y tributos en
cero, neto igual a total y el DTO `ExportacionParaAutorizar` con al menos un ítem.

### 4.7 bis `ExportacionParametrosReader` — parámetros de exportación del Portal Vogel (23/12/2026)

```php
public function parameters(int $companyId): ParametrosExportacion;
```

Lo consume `ObtenerParametrosExportacion` para la pantalla de Factura E. El adaptador `VogelPortalArcaGateway`
resuelve la conexión de la empresa con `FacturacionConnectionStore` y llama a
`GET {baseUrl}/api/v1/facturacion/exportacion/parametros?environment={ambiente}` con `Accept: application/json` y
`X-API-Key` en el header (nunca en el body ni en excepciones). Respuesta 200 -> `ParametrosExportacion` con
`countries`, `units`, `incoterms`, `languages` (listas de `{codigo, descripcion}`) y `dolQuotation` como string.
HTTP 400/401/403 -> `ArcaConfigurationException`; 422/5xx, transporte o forma inválida -> `ArcaUnavailableException`
con detalle saneado. El servicio está registrado en `app/Config/Services.php` como
`exportacionParametrosReader` / `obtenerParametrosExportacion`.

### 4.8 `ReadingReceiptNotifier` — responde Notifications

```php
public function notify(int $companyId, int $equipmentId, int $readingId): void;
```

Lo consume Medición al registrar una lectura pública exitosa. El adaptador resuelve el chofer
vigente, el teléfono, el modo piloto y la instancia; arma el mensaje e inserta la entrega en
`notificacion_whatsapp_entregas` con `tipo_evento = equipo.lectura_registrada`. No envía de forma
sincrónica: el ciclo de notificaciones despacha y reintenta. El contrato completo está en
`docs/superpowers/specs/2026-11-05-acuse-lectura-whatsapp-design.md`.

**Implementado el 05/11/2026.** El adaptador es `CodeIgniterReadingReceiptNotifier` y el disparo
vive en `PublicEquipmentReadings::store()`, después del commit y sin poder revertir la lectura.

### 4.9 `AutomationOverviewReader` — reporte de lectura de Notifications

```php
public function forCompany(int $companyId, ?array $branchIds): array;
```

Lo consume el módulo Automatizaciones. Es un contrato de lectura de Notifications: agrega
notificaciones, entregas por correo/Web Push/WhatsApp y la configuración de informes de la
empresa. La sincronización de telemetría se informa a nivel empresa desde
`integraciones_telemetria`; con `branchIds` restringido se oculta por no ser atribuible a una
sucursal y se declara en `limitations`. No lee las tablas globales de ejecución ni de bloqueo.
**Implementado el 05/11/2026.** El adaptador es `CodeIgniterAutomationOverviewReader`; la
recuperación del ciclo usa `AutomationExecutionRecorder` y `automatizacion_etapas`.

---

### 4.10 `AuditTrail` — auditoría transversal de cambios

```php
public function record(AuditEntry $entry): void;
```

Lo consumen los casos de uso y adaptadores que ejecutan operaciones sensibles. La entrada
declara el alcance (`GLOBAL`, `EMPRESA` o `SUCURSAL`), la empresa y sucursal afectadas, el
actor, la entidad, los valores anteriores y nuevos, el motivo y el contexto de la petición.

Reglas del contrato:

- Se escribe en la misma transacción que la operación sensible. Si la escritura falla, la
  operación hace rollback (fail-closed).
- `empresa_id` es la empresa afectada, no la del actor. `sucursal_id` solo existe en alcance
  `SUCURSAL`.
- `actor_empresa_id` distingue al superadministrador global, que no pertenece a una empresa.
- Los valores se sanitizan antes de persistirse: contraseñas, tokens, secretos y certificados
  se reemplazan por `***`.
- La tabla `auditoria` es append-only: no se actualiza ni se borra.

**Implementado el 06/11/2026.** El adaptador es `CodeIgniterAuditTrail`. Organización ya lo
invoca para empresas, sucursales, usuarios, roles y restablecimiento de contraseña. Las
operaciones de identidad dejaron de escribir en `usuario_acceso_historial`; esa tabla se
conserva con sus filas históricas.


### 4.11 `BillableLegLookup` — responde Viajes, lo consume Cuenta corriente de clientes

```php
/** @param list<int>|null $branchIds */
public function findForUpdate(int $companyId, ?array $branchIds, int $legId): ?BillableLeg;
```

Devuelve el tramo con su cliente, sucursal, flete de facturación estimado (moneda,
cotización y ARS) y si el viaje está `FINALIZADO`. Respeta empresa y sucursales del actor y
bloquea la fila del tramo (`FOR UPDATE` en MySQL) para que dos formalizaciones simultáneas
se ordenen. El flete estimado es solo sugerencia: la deuda la fija la cotización del
evento de formalización (#530). Adaptador: `CodeIgniterBillableLegLookup`.

### 4.11 bis `TripCommercialForecast` — lo llama Viajes, responde Cuenta corriente de clientes

```php
interface TripCommercialForecast
{
    public function legChanged(ActorContext $actor, int $companyId, int $legId): void;
    public function tripChanged(ActorContext $actor, int $companyId, int $tripId): void;
}
```

Puerto de Viajes (#589). `CreateTrip` y `CancelTrip` avisan por viaje; `AddTripLeg`,
`UpdateTripLeg` y `CancelTripLeg`, por tramo. El aviso va **dentro** de la transacción del
caso de uso de Viajes: si la cuenta corriente falla, el cambio del viaje se revierte. El
aviso no dice qué cambió: `LegForecastReconciler` vuelve a leer el tramo con
`BillableLegLookup` y decide (crear, reemplazar, cancelar o nada), así repetirlo es
idempotente. La cuenta corriente no valida sus propios permisos en el aviso: es la
consecuencia de una operación de Viajes ya autorizada. Adaptador:
`App\Infrastructure\Trips\CustomerAccountsTripCommercialForecast`.

---

### 4.12 `ViajesDeclaradosReader` — responde Viajes, lo consume Telemetría

```php
interface ViajesDeclaradosReader
{
    /** @return list<ViajeDeclarado> */
    public function viajesEntre(int $empresaId, ?array $sucursalIds, DateTimeImmutable $desde, DateTimeImmutable $hasta): array;
}
```

Puerto del consumidor: vive en `Application/Telematic/Port` porque la conciliación de
combustible es de Telemetría, y el adaptador `App\Infrastructure\Trips\CodeIgniterViajesDeclaradosReader`
es de Viajes porque es quien conoce sus tablas. Devuelve solo viajes `EN_CURSO` y
`FINALIZADO` con salida real que se superponen con el período; los litros son la suma de las
cargas vigentes (sin `deleted_at`) con destino `TRACTOR` -el gasoil de la cámara fría y la urea no se
declaran contra el tanque del camión- y el tractor es la primera asignación `TRACTOR`. Cada
consulta del adaptador lleva `empresa_id`, también las de asignaciones, combustible y equipos.
`$sucursalIds` en null son todas las de la empresa; una lista vacía no devuelve nada. Un viaje
con regreso anterior a la salida queda afuera: Viajes lo conserva para revisión (regla 20).

### 4.13 `LecturaKmVigenteReader` — responde Medición, lo consume Preventivo

```php
interface LecturaKmVigenteReader
{
    /** @param list<int> $equipoIds @return array<int, LecturaKmVigente> */
    public function vigentes(int $empresaId, array $equipoIds): array;
}
```

Puerto del consumidor: vive en `Application/PreventiveMaintenance/Port` porque el service
estimado por GPS es de Preventivo, y el adaptador `App\Infrastructure\Measurement\CodeIgniterLecturaKmVigenteReader`
es de Medición. La lectura vigente es la más reciente no anulada cuyo km es el odómetro actual
del equipo: una lectura histórica de viaje, que no mueve el odómetro, no cuenta. Un equipo sin
una lectura que respalde su odómetro (por ejemplo, cargado por importación) no aparece. La
consulta lleva `empresa_id` en las dos tablas.

### 4.14 `OdometroGpsReader` — responde Telemetría, lo consume Preventivo

```php
interface OdometroGpsReader
{
    /** @return list<OdometroGps> */
    public function odometros(int $empresaId, int $equipoId, DateTimeImmutable $desde, DateTimeImmutable $hasta): array;
}
```

Puerto del consumidor en `Application/PreventiveMaintenance/Port`; el adaptador
`App\Infrastructure\Telematic\SerieOdometroGpsReader` lee `SerieMuestrasReader` (muestras y
buckets, recortados por empresa) y devuelve solo el odómetro. No interpreta: anclar el GPS a la
lectura y validar la diferencia es regla de Preventivo (`EstimacionKmGps`). El odómetro del GPS
tiene otra base que el del camión, por eso Preventivo solo usa diferencias.

### 4.15 `PendingDriverNotifications` — responde Notifications, lo consume Employees

```php
public function cancelForAssignment(
    int $companyId,
    int $equipmentId,
    int $employeeId,
    int $assignmentId,
    string $reason,
): int;
```

Lo consume `UnassignDriver` (#593) dentro de la misma transacción que cierra la asignación y
escribe la auditoría. El adaptador `CodeIgniterPendingDriverNotifications` marca `OMITIDA` las
entregas de WhatsApp `PENDIENTE`/`REINTENTO` del chofer para esa unidad, con el motivo en
`ultimo_error` y `proximo_intento = null`.

Reglas del contrato:

- Solo cancela entregas **no enviadas**. `ACEPTADA` y `PENDIENTE_CONFIRMACION` ya salieron y no
  se tocan.
- Solo toca tipos cuyo destinatario es el chofer: recordatorio semanal, reclamo manual, resumen
  de vencimientos, preventivos y acuse de lectura. No toca resúmenes de usuarios ni avisos
  internos de responsables.
- Filtra siempre por `empresa_id`, `equipo_id` y `empleado_id`.
- Es idempotente: una segunda cancelación no encuentra filas pendientes y devuelve `0`.

### 4.16 `DriverNotificationEligibilityReader` — responde Employees/Assets/Organization, lo consume Notifications

```php
public function evaluate(
    int $companyId,
    int $equipmentId,
    int $employeeId,
    string $today, // Y-m-d en la zona horaria de la empresa
): DriverNotificationEligibility;

public function findCurrentDriver(
    int $companyId,
    int $equipmentId,
    string $today,
): ?int;
```

El adaptador `CodeIgniterDriverNotificationEligibilityReader` carga los hechos y delega la decisión en
`App\Domain\Notifications\DriverNotificationEligibilityPolicy`. Es el **único** predicado que decide si
un chofer puede recibir un mensaje de una unidad: lo usan la generación (recordatorio semanal,
vencimientos, preventivos, acuse de lectura y reclamo manual) y el despacho (`due()` y
`revalidateBeforeSend()`).

Criterios, en orden de evaluación:

1. Asignación `rol = CHOFER` y `fecha_desde <= hoy`.
2. `fecha_hasta IS NULL OR fecha_hasta >= hoy` (una asignación que termina hoy sigue vigente hoy).
3. Empleado no borrado y `activo = 1`.
4. Equipo no borrado y `estado = 'ACTIVO'`.
5. Tipo de equipo con `controla_km = 1`.
6. Empresa no borrada, `estado = 1` y WhatsApp habilitado.

Cuando falla, devuelve un código estable (`CHOFER_SIN_ASIGNACION`, `ASIGNACION_NO_INICIADA`,
`ASIGNACION_CERRADA`, `EMPLEADO_INACTIVO`, `EMPLEADO_ELIMINADO`, `EQUIPO_INACTIVO`,
`EQUIPO_ELIMINADO`, `TIPO_SIN_KILOMETRAJE`, `EMPRESA_INACTIVA`, `EMPRESA_ELIMINADA`,
`WHATSAPP_EMPRESA_DESHABILITADO`) y un texto humano. La entrega se marca `OMITIDA`, el código se
persiste en `notificacion_whatsapp_entregas.motivo_cancelacion`, el texto en `ultimo_error` y se
registra `notificacion.whatsapp_cancelada` en `auditoria`.

`findCurrentDriver()` devuelve el empleado de la asignación **más reciente ya iniciada** que pasa el
predicado, o `null`. No retrocede a una asignación anterior si la más reciente está bloqueada.

### 4.17 `MaintenanceCostReadModel` — responde WorkOrders, lo consume Gerencial (#630)

```php
/**
 * @param list<int>|null $branchIds null = todas las autorizadas; [] = ninguna
 * @param list<int>|null $equipmentIds null = todos los equipos con OT; [] = ninguno
 * @return list<array<string,mixed>>
 */
public function orders(
    int $companyId,
    ?array $branchIds,
    string $from,
    string $to,
    ?array $equipmentIds = null,
    ?int $branchId = null,
    ?int $equipmentId = null,
): array;
```

Puerto del consumidor en `Application/Gerencial/Port`; adaptador
`App\Infrastructure\Gerencial\CodeIgniterMaintenanceCostReadModel`. Devuelve las OT
`FINALIZADA` por `fecha_finalizacion` con sus costos crudos (`costo_mano_obra`,
`costo_repuestos`, `otros_costos`, `costo_total`) y el snapshot histórico de moneda
(`moneda_original`, `importe_original`, `tipo_cambio_ars`, `importe_ars`). El read model
no decide qué es un monto verificable ni resta repuestos: esa regla vive en
`App\Domain\WorkOrders\WorkOrderMaintenanceCost` y `MaintenanceCostSummary`.

Reglas del contrato:

- Filtra siempre por `empresa_id`, estado `FINALIZADA`, rango de finalización y scope de
  sucursales. `$equipmentIds` y `$equipmentId` permiten acotar por ID de equipo, nunca por
  patente.
- Excluye `origen = 'GOMERIA'`: neumáticos es un rubro separado y no se suma a este
  resultado.
- No calcula ni estima conversiones: si falta `importe_ars` en moneda extranjera, el
  consumidor informa `SIN_CONVERSION` y no suma el importe original como ARS.
- Las OT anuladas y abiertas no entran. Un cero persistido se conserva como cero para que
  el dominio lo clasifique como `SIN_MONTO`; no se convierte en costo confirmado.

El caso de uso `GetTripsResultWithMaintenance` conserva el margen de viajes existente y
agrega `margin_after_maintenance`. En una vista filtrada por cliente o chofer no resta el
mantenimiento del camión al margen filtrado: lo publica como dato informativo.

### 4.18 `CostConceptCatalog` — responde WorkOrders (07/12/2026)

```php
/** @return list<array{id:int,nombre:string,categoria:string,unidad:string,importe_unitario:string,permite_editar_importe:bool,activo:bool}> */
public function list(int $companyId, bool $onlyActive = true): array;

public function find(int $companyId, int $conceptId): ?array;

/** @param list<int> $conceptIds @return array<int,array<string,mixed>> */
public function findMany(int $companyId, array $conceptIds): array;

/** @param array<string,mixed> $data */
public function create(int $companyId, int $actorUserId, array $data): int;

/** @param array<string,mixed> $data */
public function update(int $companyId, int $conceptId, int $actorUserId, array $data): void;

public function setActive(int $companyId, int $conceptId, int $actorUserId, bool $active): void;

/** @return list<array{concepto_id:int,nombre:string,categoria:string,unidad:string,importe_unitario:string,cantidad:string,permite_editar_importe:bool,activo:bool}> */
public function template(int $companyId, int $serviceTypeId): array;

/** @param list<array{concepto_id:int,cantidad:string}> $lines */
public function replaceTemplate(int $companyId, int $serviceTypeId, array $lines): void;
```

Contrato del proveedor, en `Application/WorkOrders/Port`; adaptador
`App\Infrastructure\WorkOrders\CodeIgniterCostConceptCatalog`.

Reglas del contrato:

- Todo acceso está scopeado por `empresa_id`. Un concepto de otra empresa se responde como
  inexistente, nunca como un error.
- El catálogo se inactiva, no se borra: `setActive(false)` conserva la fila y el snapshot de las
  órdenes ya cerradas.
- `template()` devuelve los conceptos de un tipo de servicio en el orden en que se definieron, con
  el nombre y el importe **vigentes** del catálogo. Lo que se congela al cerrar es otra cosa:
  `orden_costos` guarda su propio nombre, importe unitario e importe.
- Quien traduce filas del formulario a líneas de dominio es `OrderCostLinesResolver`, no el
  adaptador: un concepto inexistente, inactivo o que no admite cambio de importe se rechaza antes
  de llegar a la orden.
- El cierre preventivo lo consume desde `CodeIgniterPreventiveOrderClosure` (circuito de
  mantenimiento) y el correctivo desde `CorrectiveWorkOrders`. Ninguno lee `costos_conceptos` ni
  `tipo_servicio_costos_conceptos` por su cuenta.
- Los importes viajan como cadena con escala (`DECIMAL`), no como punto flotante. La aritmética
  vive en `App\Domain\WorkOrders\OrderCostLine`.
- Todo el circuito exige `costos_conceptos.ver`; las escrituras, `costos_conceptos.editar`. Los
  permisos se crean sin asignar a ningún rol.

### 4.19 `TramoFacturableReader` — responde Viajes, lo consume Facturación (12/12/2026)

```php
/** @param list<int>|null $branchIds */
public function tramosDeViaje(int $companyId, int $viajeId, ?array $branchIds = null): array;
// array<int, TramoFacturable> indexado por id de tramo

/** @param list<int> $tramoIds @return array<int, TramoFacturable> */
public function porIds(int $companyId, array $tramoIds): array;
```

Puerto del consumidor en `Application/Facturacion/Port`; adaptador
`App\Infrastructure\Trips\CodeIgniterTramoFacturableReader`. Facturación necesita datos que
solo conoce Viajes: cliente del tramo, datos fiscales, moneda, cotización, flete de facturación en
su moneda y en pesos, si el tramo está cerrado y si ya tiene comprobante.

`TramoFacturable` expone como string decimal (nunca float):

- `moneda`: código de Viajes (`ARS`, `USD`, `EUR`, etc., mayúsculas).
- `cotizacion`: escala 6.
- `fleteFacturacion`: flete de facturación en la moneda del tramo, escala 4.
- `fleteFacturacionArs`: equivalente en pesos, escala 4.
- `monedaArca(): ?string`: mapea `ARS → PES`, `USD → DOL`, `EUR → EUR`; cualquier otra devuelve
  `null`.
- `montoFacturable(string $monedaComprobante): string`: en `PES` devuelve `fleteFacturacionArs`;
  si la moneda coincide con `monedaArca()` (no nula) devuelve `fleteFacturacion`; cualquier otro
  par es error de programación (`DomainException`).
- `importeNeto(string $monedaComprobante): string`: neto half-up a escala 2 derivado del monto
  facturable a escala 4 en la moneda del comprobante.

Reglas del contrato:

- Filtra siempre por `empresa_id` en tramos, viaje y cliente. Un id de otra empresa se comporta
  como inexistente.
- Devuelve los tramos **no anulados** en `tramosDeViaje`, incluso los que no se pueden facturar: cada
  uno trae `puedeFacturar` y `motivoBloqueo` en lenguaje humano. La pantalla no adivina el motivo.
  `porIds`, que alimenta la ficha histórica de la factura, también resuelve un tramo anulado después
  de facturarse, para no perder su descripción.
- `puedeFacturar` exige viaje no cancelado, `fecha_fin` cargada, sin vínculo vigente
  (`comprobantes_venta_viajes` con comprobante `AUTORIZADO` o `PENDIENTE`), `flete_facturacion_ars`
  mayor a cero y cliente con `DocumentoFiscal` válido más condición de IVA.
- Regla de moneda del comprobante: `DOL`/`EUR` solo cuando **todos** los tramos elegidos están
  cargados en esa moneda (`USD` → `DOL`, `EUR` → `EUR`), tienen flete positivo en ella y comparten
  la misma cotización normalizada half-up a 4 decimales; si no, se factura en `PES` con
  `flete_facturacion_ars` y cotización `1.0000`. `EmitirFacturaDeViaje` revalida la regla en
  servidor porque el formulario es editable.
- El importe del vínculo (`importe_facturado`, escala 2) se deriva de `importeNeto(moneda)`, no
  del precio editado en la pantalla.
- `comprobanteReferencia` permite aceptar el reintento de la misma emisión: si el tramo ya está
  vinculado al comprobante de esa referencia, se reutiliza; con otra referencia se bloquea.

### 4.20 `ComprobanteViajeRepository` — persistencia de Facturación (12/12/2026)

```php
/** @param list<TramoFacturable> $tramos */
public function vincular(int $companyId, int $comprobanteId, array $tramos, string $monedaComprobante): void;
public function liberarPorComprobante(int $companyId, int $comprobanteId): int;
/** @param list<int> $tramoIds @return array<int, EstadoTramoFacturado> */
public function estadoPorTramos(int $companyId, array $tramoIds): array;
/** @return list<array{viaje_id:int,tramo_id:int,cliente_id:int,importe_facturado:string}> */
public function porComprobante(int $companyId, int $comprobanteId): array;
```

`vincular` guarda en `importe_facturado` (escala 2) el neto del flete del tramo en la moneda del
comprobante: en `PES` el equivalente en pesos (`flete_facturacion_ars`), en `DOL`/`EUR` el flete
del tramo en su propia moneda. Nunca el importe editado en pantalla.

No cruza de contexto: es la persistencia de `comprobantes_venta_viajes`. La tabla tiene único
(`empresa_id`, `tramo_id`), que impide facturar dos veces el mismo tramo. `vincular` es idempotente
para el mismo comprobante y falla si el tramo pertenece a otro. `liberarPorComprobante` la llama
`ConsultarEstadoComprobante` dentro de la misma transacción cuando ARCA deja el comprobante en
`RECHAZADO` o `ERROR`: el tramo vuelve a ser facturable. Adaptador:
`CodeIgniterComprobanteViajeRepository`.

### 4.21 `EstadoFacturacionDeViaje` — responde Facturación, lo consume Viajes (12/12/2026)

```php
/** @param list<int> $tramoIds @return array<int, EstadoTramoFacturado> */
public function porTramos(int $companyId, array $tramoIds): array;

/** @param list<int> $viajeIds @return array<int, array{autorizados:int, pendientes:int}> */
public function resumenPorViajes(int $companyId, array $viajeIds): array;
```

Contrato del proveedor en `Application/Facturacion/Port`; adaptador
`App\Infrastructure\Facturacion\CodeIgniterEstadoFacturacionDeViaje`. Lee solo tablas de
Facturación: el vínculo guarda `viaje_id`, así que no consulta Viajes. El **agregado** del viaje
(`no_facturable`, `sin_facturar`, `parcial`, `facturado`, `en_proceso`) es una regla de Viajes y
vive en `Application/Trips/EstadoFacturacionDeViajeResumen`; el adaptador no la decide. En el
listado, el indicador se calcula con los conteos y la cantidad de tramos activos que ya trae la
fila; no hay filtro por estado de facturación en esta versión. `GetOperationalTrip` enriquece cada
tramo con su comprobante y `ListOperationalTrips` agrega `facturacion_estado`/`facturacion_label`
por fila visible.

### 4.22 `LegAuthorizedInvoiceLookup` — responde Facturación, lo consume Cuenta corriente de clientes (23/12/2026)

```php
public function findLinked(int $companyId, int $legId, int $comprobanteId): ?LegAuthorizedInvoice;
```

Contrato del consumidor en `Application/CustomerAccounts/Port`; adaptador
`App\Infrastructure\CustomerAccounts\CodeIgniterLegAuthorizedInvoiceLookup`. Busca el
vínculo (`empresa_id`, `tramo_id`, `comprobante_id`) en `comprobantes_venta_viajes` y devuelve
el comprobante solo si `comprobantes_venta.estado = 'AUTORIZADO'`, `anulado = 0` y `numero`
no nulo. Mapea tipo (1/6/11/19 a `FACTURA_A`/`B`/`C`/`E`) y moneda (`PES`→`ARS`, `DOL`→`USD`,
`EUR`→`EUR`) con el mismo helper que la cola (`AuthorizedInvoiceMapping`); si la tabla no
existe, el tipo o la moneda no se mapean, el total no es positivo o falta cotización en
moneda no ARS, devuelve `null`. El DTO `LegAuthorizedInvoice` expone `comprobanteId`, `tipo`,
`numeroDocumento` (`%04d-%08d`), `fecha` (`Y-m-d`), `moneda` y `cotizacion` (null para ARS).
`FormalizeLegCharge` lo usa solo cuando el comando trae `invoiceComprobanteId`; la
revalidación ocurre dentro de la transacción y no consulta ni escribe otras tablas.

### 4.23 `TripClosingAccountState` — responde Cuenta corriente de clientes, lo consume Viajes (23/12/2026)

```php
/** @param list<int>|null $branchIds @return array<int,array<string,mixed>> */
public function legsForTrip(int $companyId, ?array $branchIds, int $tripId): array;
```

Contrato del consumidor en `Application/Trips/Port`; adaptador
`App\Infrastructure\Trips\CustomerAccountsTripClosingAccountState`, que delega en
`CustomerAccountReadModel::tripLegs($companyId, $branchIds, $tripId)`. Devuelve las filas
indexadas por `tramo_id`, en el orden del recorrido (`viaje_tramos.orden`, `id`), con la misma
forma de fila que la cola de cierre (`estado_comercial`, `comprobante`, `cliente_facturacion_id`,
estado del viaje) pero sin filtrar por estado comercial ni por búsqueda; solo viajes finalizados
de la empresa y las sucursales del actor. El adaptador devuelve `[]` si la empresa, el viaje o
las sucursales no son válidos. Lo consume `GetTripClosingSummary` para el panel **Cierre del
viaje** (`GET /viajes/operativos/{id}/cierre`): solo consulta el contrato si el actor no es
Superadministrador y tiene `clientes.cc.ver`; `puede_formalizar` se informa aparte con
`clientes.cc.formalizar`. El importe sugerido usa la regla pura
`Domain\CustomerAccounts\InvoiceChargeShare::suggested()`, la misma que la cola de cierre.
No escribe en Cuenta corriente ni en Facturación.

## 5. Lo que falta implementar

| Adaptador | Contexto que lo aporta | Bloqueado por |
|---|---|---|
| `NeumaticReadingRecorder` → `RegisterReadingHandler` | Measurement | **Implementado** el 25/11/2026. D7 no lo bloquea: se coloca sobre los equipos que ya existen. |
| `OperationalCostByEquipmentQuery` → read model de viajes | Viajes | D5 (una o cuatro empresas) |
| `GomeriaOrderLauncher` → caso de uso de órdenes | WorkOrders | **Implementado** el 9/12/2026 con `OpenGomeriaWorkOrder`. |
| `PreventiveNeumaticEventPublisher` → plan preventivo | PreventiveMaintenance | Fase 3 |
| `ArcaGateway` → API del Portal Vogel | Facturación | **Implementado el 10/12/2026** por `VogelPortalArcaGateway`. D1 quedó acotada: el certificado vive en el portal; la homologación ya no está bloqueada y la emisión productiva depende del certificado vigente cargado en el portal. |

---

## 6. Deuda que este registro deja registrada

### 6.1 Resuelta: el acoplamiento de tablas de Viajes

`CodeIgniterTripFleetLookup` (infraestructura de Viajes) consultaba las tablas `equipos` y
`empleados` directamente. Funcionaba y estaba probado, pero ataba el contexto de Viajes al
esquema de otros dos contextos: un cambio de columna en `equipos` habría roto el adaptador
sin que ningún test lo señalara.

**Resuelto el 24/10/2026.** Ahora:

- `app/Application/Assets/Port/EquipmentFleetLookup.php` es el puerto que responde por el
  equipo, con su implementación `CodeIgniterEquipmentFleetLookup`.
- `app/Application/Employees/Port/EmployeeDirectoryLookup.php` responde por el chofer, con su
  implementación `CodeIgniterEmployeeDirectoryLookup`.
- `CodeIgniterTripFleetLookup` traduce el resultado al formato que espera el caso de uso de
  Viajes y no toca ninguna tabla que no sea de Viajes. Expone también la **patente** del
  equipo, que la importación del reporte de consumos usa para comparar el camión del viaje.

El cableado está en `app/Config/Services.php`, en `createTrip`, `addTripOtherEarning`,
`previewTripFuelConsumption` y `confirmTripFuelConsumption`.

### 6.2 Abierta: el rol físico de la unidad se deduce de texto libre

El rol tractor o acoplado se deduce del **nombre del tipo de equipo**, con una expresión
regular sobre el texto del catálogo:

```php
preg_match('/acoplado|semirremolque|remolque|batea/', $tipo)
preg_match('/camion|tractor|chasis|cabina|utilitario|pickup/', $tipo)
```

Es una regla de negocio sobre un dato que puede cambiar de nombre. Renombrar "Semirremolque" a
"Remolque sider" cambia la clasificación en silencio: el equipo deja de poder asignarse como
acoplado y el viaje no se puede cerrar con esa asignación.

Ahora vive en el contexto que es dueño del catálogo, que es donde corresponde, pero la forma
definitiva es un **atributo explícito en `tipos_equipo`** (`es_tractor`, `es_acoplado`), con su
carga de datos para el padrón existente y su pantalla de catálogo.

**Pendiente.** No se hizo en este corte porque implica una migración con carga de datos sobre
las unidades reales, y el padrón definitivo de flota todavía no está confirmado (D7).

---

## 7. Recibos y cobranzas de clientes (#536)

Adaptado a #588/#589 el 02/12/2026: el recibo es el documento; cada medio es un cobro de la
capa de cobranzas de #588. Mismo contexto (Cuenta corriente de clientes).

| Contrato | Archivo | Quién lo usa | Estado |
|---|---|---|---|
| `CustomerPaymentLedger` | `app/Application/CustomerAccounts/CustomerPaymentLedger.php` | Cobro suelto (#588) y recibo (#536); a futuro el rechazo de cheques (#537) | **Implementado.** Único camino por el que un cobro entra, se acredita, se imputa o sale del libro. Sin permisos propios: cada caso de uso autoriza con el suyo. |
| `ReceiptSettlement` | `app/Application/CustomerAccounts/ReceiptSettlement.php` | Casos de uso del recibo | **Implementado.** Confirma (un cobro por medio), verifica/acepta medios pendientes, imputa lo disponible por moneda y anula revirtiendo cada cobro. |
| `CustomerReceiptRepository` | `app/Application/CustomerAccounts/Port/CustomerReceiptRepository.php` | Cuenta corriente (escritura) | **Implementado.** Documento del recibo: numeración bloqueada, medios, cheques, imputaciones pedidas, adjuntos y vínculo `pago_id`. No escribe en el libro. |
| `CustomerReceiptReadModel` | `app/Application/CustomerAccounts/Port/CustomerReceiptReadModel.php` | Cuenta corriente (lectura) | **Implementado.** Listado, detalle, formulario y recibos del cliente; importes por moneda derivados de los cobros. |
| `CustomerReceiptPdfRenderer` | `app/Application/CustomerAccounts/Port/CustomerReceiptPdfRenderer.php` | Plataforma (PDF) | **Implementado** con FPDF. Comprobante interno, no fiscal. |
| Tabla `cliente_cheques` | `2026-12-02-190000_CreateCustomerReceipts` | Cuenta corriente → Tesorería (#537) | **Preparada.** Identidad y estado del cheque separados del medio. Un rechazo anula el cobro del medio con `CustomerPaymentLedger::annul`. |
| Columnas `conciliado_at`, `conciliado_por`, `cuenta_destino` | `cliente_recibo_medios` | Cuenta corriente → Tesorería (#538) | **Preparadas.** Una transferencia conciliada bloquea la anulación del recibo. |

La política de acreditación por medio está en `docs/RECIBOS_COBRANZAS_CLIENTES.md` §2.

---

## 8. Ampliación coordinada: datos fiscales del receptor en `clientes` (11/12/2026)

Facturación necesita el tipo de documento y la condición de IVA del receptor para autorizar
comprobantes ante ARCA. En lugar de crear `facturacion_clientes`, amplía el padrón compartido
`clientes` con dos columnas **nullables**:

| Columna | Tipo | Uso |
|---|---|---|
| `identificacion_fiscal_tipo` | `INT NULL` | Código de documento de ARCA: 80 CUIT, 96 DNI, 99 otro. |
| `condicion_iva_receptor_id` | `INT NULL` | Condición de IVA del receptor (1, 4, 5, 6, 7, 8, 9, 10, 11, 13). |

El **número de documento no se duplica**: sigue siendo `clientes.identificacion_fiscal`, que ya
usan Viajes, la cuenta corriente y el PDF de recibos. Normalizar ese texto libre a dígitos y
rechazar un documento inválido para el tipo declarado es responsabilidad del caso de uso de
emisión de Facturación (H2), no de la migración.

- Migración: `2026-12-11-100000_AddDatosFiscalesReceptorToClientes` (aditiva, con `down()`).
- Contrato: el contexto de clientes conserva la propiedad del padrón; Facturación solo lee y
  completa estos dos atributos. El importador de clientes y los lectores actuales no cambian
  porque ambas columnas admiten NULL.
- Consecuencia: un cliente sin CUIT o sin condición de IVA no puede ser receptor hasta que se
  carguen los datos (bloqueante D4 del plan de facturación).
- `comprobantes_venta.cliente_id` referencia `clientes` con clave foránea compuesta
  (`empresa_id`, `cliente_id`), igual que los recibos de cobranza, para impedir asociar un
  comprobante a un cliente de otra empresa.
- **Edición desde Maestros de Viajes (20/12/2026):** el padrón ahora se completa desde
  `Viajes → Maestros` (`TripMasterCatalog::normalize('clientes')`), que acepta
  `identificacion_fiscal_tipo` y `condicion_iva_receptor_id` y los valida contra la fuente
  única de códigos de ARCA (`App\Domain\Facturacion\CatalogoFiscal`, la misma que consumen la
  pantalla de configuración de Facturación y `CodeIgniterComprobanteReadModel`). Si viene tipo
  de documento, el número se valida con `DocumentoFiscal::desde` (la misma regla de la emisión)
  y se guarda normalizado a dígitos; sin tipo, el número queda como texto libre histórico para
  no romper la edición de clientes viejos. Vacío en cualquiera de los dos campos nuevos es
  `null`. El controlador `TripMasters::index` expone `tiposDocumento` y `condicionesIva` en el
  payload: el `.vue` no duplica la lista.
- **Datos de exportación del cliente (23/12/2026, Factura E):** el mismo padrón suma cinco
  columnas nullable para el receptor del exterior:

  | Columna | Tipo | Uso |
  |---|---|---|
  | `pais_exportacion_codigo` | `VARCHAR(10) NULL` | Código numérico de país destino (`dst_cmp`, 1..10 dígitos). |
  | `pais_exportacion_nombre` | `VARCHAR(100) NULL` | Nombre del país destino para la ficha y el PDF. |
  | `domicilio_exportacion` | `VARCHAR(300) NULL` | Domicilio del receptor en el exterior (si falta se usa `direccion`). |
  | `cuit_pais_cliente` | `VARCHAR(11) NULL` | CUIT/identificador del país (solo dígitos, hasta 11). |
  | `id_impositivo_extranjero` | `VARCHAR(50) NULL` | Identificador impositivo extranjero alternativo. |

  - Migración: `2026-12-23-100000_AddDatosExportacionToClientes` (nullable, con `down()`).
  - Contrato de lectura: `ClienteFiscalReader` / `CodeIgniterClienteFiscalReader` leen esas
    columnas junto con `direccion` y las exponen en `ClienteFiscal` (`paisExportacionCodigo`,
    `paisExportacionNombre`, `domicilioExportacion`, `direccion`, `cuitPaisCliente`,
    `idImpositivoExtranjero`). El caso de uso `EmitirComprobante` arma `Exportacion::desde` con
    esos datos y exige condición de IVA 9 (Cliente del Exterior); el read model expone además
    `puede_facturar_exportacion` en `searchClientes()` y `cliente()`.
  - Escritura: `TripMasterCatalog::normalizarDatosExportacion` valida código de país (dígitos
    1..10), nombre (<=100), domicilio (<=300), CUIT país (dígitos 1..11) e identificador
    impositivo (<=50); el repositorio de Viajes lista `clientes` con `SELECT *`, por lo que ya
    devuelve las columnas nuevas.
  - Comprobantes: la migración `2026-12-23-100100_AddExportacionToComprobantesVenta` agrega las
    columnas de exportación en `comprobantes_venta` y de detalle en `comprobantes_venta_detalle`
    (unidad de medida, código y bonificación).
