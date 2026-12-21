# Bitácora 21/12/2026 — Armado del camión y sus neumáticos por posición

**Contexto:** Neumáticos y gomería (especificación §5.12 y §6.11); interacción con Assets
(`EquipmentAssemblyCatalog`) y reutilización de `MountNeumatic`. Rama
`feat/neumaticos-armado-camion` sobre `main` @ `5c838162`.
**Origen:** `TAREA_ARMADO_NEUMATICOS.md` y decisiones confirmadas por Oscar el 21/12/2026.

---

## 1. Qué se hizo

Se agregó la pantalla **Neumáticos → Armado** para ver el camión (tractor activo) y sus
semirremolques vigentes enganchados, con sus posiciones ocupadas y libres por eje, lado y
rueda. La pantalla permite configurar por unidad los ejes (1 a 10, cada uno `SIMPLE` o
`DOBLE`), persistir esa configuración y asignar un neumático disponible a una posición
libre reutilizando `MountNeumatic`.

- El **dominio** (`NeumaticAxleLayout`) es puro: valida ejes contiguos, tipos, máximo 10,
  sugiere tractor (1 simple + 2 dobles) y semi (3 dobles), decide `allows()` y enumera las
  posiciones con las etiquetas humanas de `NeumaticPosition`.
- **Aplicación:** `GetNeumaticAssembly`, `SaveNeumaticAxleConfiguration` y
  `AssignNeumaticOnTruck`; puertos `NeumaticAxleConfigurationRepository`,
  `NeumaticAssemblyReadModel` y `EquipmentAssemblyCatalog` (Assets, lectura).
- **Infraestructura:** adaptadores CodeIgniter para configuración, read model y catálogo
  de composición; migración `neumatico_armado_ejes`.
- **Presentación:** rutas bajo `neumaticos/armado`, controlador `NeumaticAssembly`, página
  Vue `TireAssemblyPage.vue`, navegación del módulo y guía de uso `neumaticos.armado`.
- **Documentación:** especificación §5.12 y §6.11, contratos entre contextos, auditoría
  agéntica (filas NEU-16 a NEU-18 y totales), `CHANGELOG.md` y esta bitácora.
- Se regeneraron los bundles versionados de `assets/dashboard` para el cambio de frontend.

## 2. Decisiones tomadas

| Tema | Decisión | Motivo |
|---|---|---|
| Configuración de ejes | Tabla `neumatico_armado_ejes` por `(empresa_id, equipo_id, eje)` con `tipo` `SIMPLE`/`DOBLE`; la configuración vigente se reemplaza completa en la transacción del caso de uso. | Persistencia pedida por el cliente sin historial de configuraciones; el único por equipo/eje evita duplicados. |
| Configuración sugerida | No se persiste sola: tractor 3 ejes (1 simple, 2 dobles), semi 3 ejes dobles. | El operador decide si guarda; la pantalla indica que es sugerida. |
| Asignación | Solo en posiciones libres; las ocupadas muestran neumático, estado y enlace a la ficha. Extraer/reemplazar sigue en la ficha. | Decisión de producto del 21/12/2026. |
| Km por unidad | Campo editable precargado con `equipos.km_actual` (nullable), obligatorio y entero ≥ 0 para asignar. Fecha/hora la toma el reloj de `MountNeumatic`. | Un km por unidad y sin botón ni fecha en esta pantalla. |
| Una sola regla de colocación | `AssignNeumaticOnTruck` valida composición del camión y configuración de ejes y delega todo lo demás en `MountNeumatic`; no abre transacción propia ni duplica validaciones de estado, ocupación, depósito, sucursal, lectura o permisos. | Evita un bypass y mantiene paridad con la ficha; verificado con tests de paridad. |
| Rol tractor/semi | `EquipmentAssemblyCatalog` reutiliza el criterio por nombre de tipo ya existente (`isTractor`/`isTrailer`); no se cambia por un atributo nuevo. | Deuda ya anotada en contratos y auditoría; fuera de alcance. |
| Relación tractor-acoplado | Se lee `equipo_relaciones` con `TRACTOR_ACOPLADO`, `hasta IS NULL`, en ambas direcciones y filtrando activos, no borrados y sucursales del actor. Un tractor puede tener varios semis (bitrén). | La relación se crea desde cualquiera de las dos fichas; se ordenan los semis por patente/código ya resueltos. |
| Orden de semis | Se ordena el resultado del adaptador por patente, código e id del semirremolque resuelto. | La consulta original ordenaba por el lado `er` y en relaciones inversas ordenaba por el tractor; se corrigió durante las pruebas. |
| Disponibles | `NeumaticAssemblyReadModel::available` filtra por empresa, sucursal del actor, estado montable (`NeumaticStatus::canBeMounted`) y ausencia de colocación activa, ordenando por número. | Misma regla de estados montables del dominio y scope de sucursal. |
| Eliminados en `neumaticos` | La migración real `CreateNeumaticosTables` no define `deleted_at` (el neumático no se borra: se da de baja por estado, decisión ya documentada en la migración); no se agregó un filtro inexistente. | No se cambió el esquema ni se inventó una columna. |
| Permisos | Ver armado exige `neumaticos.ver`; configurar y asignar exigen `neumaticos.operar` y CSRF. El Superadministrador global no opera neumáticos. | Mismo patrón de los demás casos de uso de Neumáticos. |
| Auditoría agéntica | Se sumaron 3 filas a §4.14: NEU-16 (`REQUIRES_ADAPTER`), NEU-17 y NEU-18 (`REUSABLE_USE_CASE`). El documento ya tenía 290 operaciones (incluidas las 5 filas FAC del 20/12); con las 3 nuevas queda en 293, 13 `AGENT_READY`, 155 `REUSABLE_USE_CASE` y 83 `REQUIRES_ADAPTER`. | Se recalcularon porcentajes: 4,44 % del inventario y 4,61 % sobre 282 elegibles. No se habilitaron tools `write` ni se tocó P0. |

## 3. Arquitectura, migración y archivos

### Migración

`app/Database/Migrations/2026-12-21-100000_CreateNeumaticoArmadoEjes.php`:
- `neumatico_armado_ejes`: `id` PK autoincremental, `empresa_id`, `equipo_id`, `eje`
  (`TINYINT`), `tipo` (`VARCHAR(6)`, sin ENUM), `created_at`, `updated_at`, `created_by`,
  `updated_by`.
- Único `(empresa_id, equipo_id, eje)` (también sirve de índice por equipo).
- FK compuesta `(empresa_id, equipo_id)` a `equipos(empresa_id, id)` `RESTRICT`;
  `created_by`/`updated_by` a `usuarios(id)` `SET NULL`. Helper `fk()` para SQLite.
- `down()` elimina la tabla con `dropTable(..., true)`.

### Archivos nuevos principales

- Dominio y puertos: `app/Domain/Neumaticos/NeumaticAxleLayout.php`,
  `app/Application/Neumaticos/Port/NeumaticAxleConfigurationRepository.php`,
  `app/Application/Neumaticos/Port/NeumaticAssemblyReadModel.php`,
  `app/Application/Assets/Port/EquipmentAssemblyCatalog.php`.
- Aplicación: `GetNeumaticAssembly.php`, `SaveNeumaticAxleConfiguration.php`,
  `AssignNeumaticOnTruck.php`.
- Infraestructura: `CodeIgniterNeumaticAxleConfigurationRepository.php`,
  `CodeIgniterNeumaticAssemblyReadModel.php`.
- Presentación: `app/Controllers/NeumaticAssembly.php`,
  `frontend/src/pages/operations/TireAssemblyPage.vue` y su test.
- Soporte de tests: `tests/_support/Neumaticos/InMemoryNeumaticAssembly.php`,
  `tests/_support/Neumaticos/RecordingNeumaticReadings.php`.
- Tests nuevos: dominio `NeumaticAxleLayoutTest`; aplicación
  `GetNeumaticAssemblyTest`, `SaveNeumaticAxleConfigurationTest`,
  `AssignNeumaticOnTruckTest`, `NeumaticAssemblyParityTest` y
  `AssignNeumaticOnTruckParityTest`; migración `CreateNeumaticoArmadoEjesMigrationTest`;
  persistencia/read model `tests/database/Neumaticos/NeumaticAssemblyPersistenceTest.php`;
  HTTP `tests/feature/NeumaticAssemblyHttpTest.php`.

### Archivos modificados

- `app/Infrastructure/Assets/CodeIgniterEquipmentFleetLookup.php` (implementa
  `EquipmentAssemblyCatalog`, reutiliza isTractor/isTrailer, ordena semis),
  `app/Config/Services.php`, `app/Config/Routes.php`,
  `app/Infrastructure/Chatbot/Guides/TiresUsageGuides.php`,
  `app/Presentation/AppShellPayload.php`.
- `frontend/src/pages/operations/index.js`, `frontend/src/ui/navigationIcons.js`,
  `frontend/src/ui/navigationIcons.test.js`, `tests/unit/Application/Chatbot/Guide/ListUsageGuidesTest.php`,
  `tests/unit/Application/AppShell/GetAppShellContextTest.php`,
  `tests/_support/Neumaticos/NeumaticSchema.php`.
- `docs/ESPECIFICACION_SISTEMA_MANTENIMIENTO.md`, `docs/CONTRATOS_ENTRE_CONTEXTOS.md`,
  `docs/architecture/AGENTIC_SYSTEM_AUDIT.md`, `CHANGELOG.md`.
- `assets/dashboard` regenerado por el build.

## 4. Pruebas realmente ejecutadas

Todas desde WSL Ubuntu (PHP 8.5.4, PHPUnit 10.5.64); frontend con Node/npm de Windows.

- **PHPUnit completo** (`wsl.exe bash -lc 'cd /mnt/c/Programacion/mantenimiento && php vendor/bin/phpunit -c phpunit.dist.xml --no-coverage'`):
  **OK** — `Tests: 3584, Assertions: 15082, Skipped: 53` (corrida final 5:47.848;
  corrida idéntica previa 2:37.788).
- **`php -l`** sobre todos los PHP nuevos/modificados (tracked modificados y untracked): sin errores de sintaxis.
- **Vitest completo** (`cd frontend && npm test`): **144 archivos, 1009 tests OK**
  (incluye `TireAssemblyPage.test.js` 12 tests y `navigationIcons.test.js` 8 tests).
- **Build** (`cd frontend && npm run build`): `ENCODING_QA=OK` en source y build; Vite
  construyó 1208 módulos.
- **`npm run verify:build-sync`**: `BUILD_SYNC=OK los bundles versionados coinciden con el
  source`. El script compara cambios no staged; para ejecutarlo se stagearon
  temporalmente solo los archivos de `assets/dashboard` y se desestagearon después (sin
  commit), dejando el árbol de trabajo con los bundles regenerados.
- **Cobertura de casos límite:**
  - Dominio: sugeridos tractor/semi, ejes 1..10, vacío, huecos, duplicados, tipo inválido,
    `allows` simple/doble y botón opcional, posiciones y etiquetas.
  - Aplicación: camión inexistente/de otra empresa/inactivo/fuera de sucursal sin filtrar
    datos; sin permiso y Superadministrador; camión sin semi, uno y varios (bitrén);
    configurada/sugerida; ocupada/fuera de configuración; guardar configuración que dejaría
    un ocupante afuera (mensaje con neumático y posición, sin borrar colocaciones ni tocar la
    anterior); reutilización de `MountNeumatic` y paridad de resultado/mensajes con estado
    no montable, posición ocupada, sucursal, depósito y lectura; error de lectura de
    Medición con rollback (simulado en puerto, sin modificar Medición).
  - Persistencia SQLite con migraciones reales y tipos reales de columna: migración up/down,
    único y FK; catálogo con relación en ambas direcciones, activos/no borrados, bitrén,
    scope de sucursal y `km_actual`/`controla_km`; read model de colocaciones activas y
    disponibles por estado/sucursal; guardado/reemplazo transaccional; asignación real en
    tractor y semi con branch, depósito, movimiento y lectura.
  - HTTP: servicios cableados, anónimo redirigido, usuario sin permiso 403, viewer con
    payload sin botones y enlaces a ficha, camión ajeno redirigido con error humano, CSRF
    ausente rechazado en ambos POST, viewer 403 en ambos POST, operador configurando y
    asignando con éxito y mensajes, configuración inválida y posición ocupada que quedaría
    fuera rechazadas con mensaje de dominio, validación de ruta/permiso por verbo.
  - Frontend: render sin camión/sin camiones, camión y semi, ocupadas/libres, fuera de
    configuración sin asignar, viewer sin operar, editor de ejes con CSRF, modal con hidden
    y selector, km precargado, sin disponibles, unidad sin control de km, reapertura de
    errores con `oldInput`, sin botón extraer.

## 5. Limitaciones y pendientes (para validación del orquestador)

- **No se ejecutó contra MariaDB real ni staging/producción** (no hay acceso en esta
  tarea). La migración y la persistencia se probaron con SQLite replicando tipos reales;
  queda pendiente correr la migración `2026-12-21-100000_CreateNeumaticoArmadoEjes` y el
  flujo de asignación/guardado en MariaDB de staging (`fasa_189`) cuando el orquestador lo
  valide.
- **No se hizo verificación visual/escritorio/móvil real** ni captura de pantalla; solo
  tests automatizados de Vue y `verify:build-sync`. Queda pendiente la revisión visual y de
  responsive.
- **Control de `controla_km` en Medición:** la UI oculta la asignación y avisa cuando el
  tipo no controla km; si se fuerza el POST, la regla existente de
  `Equipment::recordUsage`/Medición rechaza la lectura con `El tipo de equipo no controla
  kilometraje.` y el rollback de `MountNeumatic` no deja colocación. No se tocó Medición;
  el test de aplicación simula el fallo del puerto de lectura para verificar el rollback.
  La integración con el adaptador real de Medición no se corrió en esta suite.
- **Tabla `neumaticos`:** no tiene `deleted_at` en la migración real (no se borra
  físicamente); por eso el read model de disponibles no agregó un filtro por esa columna.
- **P0 / interfaz agéntica:** no se habilitaron tools `write`, no se modificaron
  confirmaciones P0 ni se tocó el catálogo de herramientas; las guías solo explican el
  flujo.
- No se hizo commit ni push. Los `TAREA*.md` preexistentes quedaron sin tocar.

## 6. Cobertura de `AGENTIC_SYSTEM_AUDIT.md`

El archivo de auditoría ya estaba en 290 operaciones al iniciar (el texto de la tarea
mencionaba 285, pero el documento incluye las 5 filas FAC-08…FAC-12 del 20/12). Se
actualizaron encabezado, tabla de cobertura y filas §4.14:
- Total: 293 operaciones; `AGENT_READY` 13; `REUSABLE_USE_CASE` 155 (+2);
  `REQUIRES_ADAPTER` 83 (+1); `REQUIRES_REFACTOR` 29; `REQUIRES_NEW_USE_CASE` 2;
  `SECURITY_BLOCKED` 5; `DOCUMENTED_EXCEPTION` 6.
- Cobertura: 4,44 % del inventario y 4,61 % sobre 282 operaciones elegibles.
- Filas nuevas: NEU-16 (ver armado, `REQUIRES_ADAPTER`), NEU-17 (configurar ejes,
  `REUSABLE_USE_CASE`), NEU-18 (asignar desde armado, `REUSABLE_USE_CASE`, reutiliza
  `MountNeumatic`).
