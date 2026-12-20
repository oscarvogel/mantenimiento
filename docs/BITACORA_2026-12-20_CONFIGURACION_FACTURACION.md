# Pantallas de configuración de Facturación y datos fiscales del cliente — 20/12/2026

**Pedido del usuario.** Habilitar en producción (Ferozo, sin SSH ni CLI) lo que hoy solo se
configura por CLI o por SQL: la conexión con el Portal Vogel (H4 del plan de la tajada vertical),
el emisor fiscal y las alícuotas de IVA, más los datos fiscales del receptor en Viajes → Maestros.
Ante la alternativa de un camino rápido con SQL/helper, el usuario eligió **«Primero las
pantallas»**.

**Contexto verificado en producción (solo lectura por FTPS).** Facturación ya está desplegada
(`main @ 6c9816a9`, 19/12): están el controlador `FacturacionComprobantes`, la migración de
permisos y los assets con las páginas. El `.env` de producción tiene `encryption.key` y
`CI_ENVIRONMENT=production`. La tarjeta del módulo decía «Próximamente» porque
`GetPlatformModuleCatalog` exige `facturacion.ver|emitir` y la migración crea los permisos **sin
asignar** a ningún rol; además no hay pantalla de administración de roles/permisos (los roles son
globales, sin `empresa_id`). Faltaban también: alícuotas (el seeder solo corre por CLI), emisor
fiscal (no tenía pantalla), datos fiscales de clientes (columnas nuevas sin UI) y la conexión
(solo existía el comando `facturacion:conexion`).

## Decisión

- **Pantalla única «Configuración de facturación»** bajo permiso `facturacion.configurar`
  (permiso que ya creaba la migración), con tres secciones en la misma página: conexión con el
  Portal Vogel, emisor fiscal y alícuotas de IVA.
- **La conexión reemplaza al comando CLI** con las mismas validaciones: URL `https://` válida y
  sin espacios, ambiente `homologacion|produccion`, timeout entero ≥ 1 (default 60), CUIT emisor
  opcional de 11 dígitos normalizado a dígitos. La API key se cifra con el `encrypter` de la
  instalación en el mismo formato que descifra el gateway
  (`base64_encode($encrypter->encrypt($key))`); nunca se muestra ni se audita. Si ya hay clave
  guardada, el campo vacío la conserva.
- **La vista de la conexión es enmascarada**: la lectura ni siquiera descifra; expone
  `tiene_api_key` (booleano) y el estado, no la clave ni su valor cifrado.
- **Auditoría en la misma transacción** que el guardado: si la auditoría falla, no queda nada
  escrito. Acciones nuevas en `AuditAction`: `facturacion.conexion_guardada`,
  `facturacion.emisor_guardado`, `facturacion.alicuotas_cargadas`.
- **Fuente única de catálogos**: `App\Domain\Facturacion\CatalogoFiscal` (tipos de documento y
  condiciones de IVA de ARCA) la consumen la pantalla de configuración, el read model de
  comprobantes y el maestro de clientes; `App\Domain\Facturacion\AlicuotasIvaEstandar` es la
  única lista de alícuotas estándar (seeder y pantalla).
- **Alícuotas idempotentes**: inserta solo los `codigo_arca` que faltan y nunca pisa una fila
  existente (si el administrador personalizó un porcentaje, se respeta). Audita solo cuando
  insertó alguna.
- **Datos fiscales del cliente en Viajes → Maestros** (`TripMasterCatalog`, catálogo `clientes`):
  se aceptan `identificacion_fiscal_tipo` y `condicion_iva_receptor_id`, validados contra
  `CatalogoFiscal`. Con tipo declarado, el número es obligatorio y se valida con
  `DocumentoFiscal::desde` (misma regla de la emisión) y queda normalizado a dígitos; sin tipo se
  mantiene el texto libre histórico para no romper la edición de clientes viejos. Vacío en
  cualquiera de los dos campos es `null`.
- **Agentic First:** la configuración de la conexión contiene secretos y queda `SECURITY_BLOCKED`
  para el agente (VISION.md §7); emisor y alícuotas quedan `REUSABLE_USE_CASE` con confirmación
  pendiente (Fase 1); la edición fiscal del cliente en Maestros queda `REQUIRES_ADAPTER`. No se
  registraron herramientas `write`.

## Cambios

**Dominio** (`app/Domain/Facturacion/`)

- `CatalogoFiscal.php` — fuente única de `TIPOS_DOCUMENTO` (80 CUIT, 96 DNI, 99 Otro) y
  `CONDICIONES_IVA` (1, 4, 5, 6, 7, 8, 9, 10, 11, 13).
- `AlicuotasIvaEstandar.php` — fuente única de las seis alícuotas estándar (0 %, 2,5 %, 5 %,
  10,5 %, 21 % y 27 %) con su código ARCA y porcentaje `DECIMAL(6,3)`.

**Aplicación** (`app/Application/Facturacion/`)

- `FacturacionAccess::configure(ActorContext): int` — misma regla que ver/emitir/imprimir:
  no superadmin, empresa > 0 y permiso `facturacion.configurar`.
- Puertos nuevos: `Port/FacturacionConnectionSettings` (`vista` enmascarada y `guardar` con
  cifrado), `Port/EmisorFiscalStore` (`find`/`save`), `Port/AlicuotaIvaAdmin`
  (`cargarEstandares`).
- DTOs: `ConexionFacturacionInput` (con `#[\SensitiveParameter]` y `__debugInfo` enmascarado) y
  `ConexionFacturacionVista` (sin clave ni valor cifrado).
- Casos de uso: `GetConfiguracionFacturacion`, `GuardarConexionFacturacion`,
  `GuardarEmisorFiscal`, `CargarAlicuotasIvaEstandar`.
- `AuditAction`: tres casos nuevos (`FACTURACION_CONEXION_GUARDADA`,
  `FACTURACION_EMISOR_GUARDADO`, `FACTURACION_ALICUOTAS_CARGADAS`).
- `Platform/GetPlatformModuleCatalog`: el módulo `billing` queda habilitado también con solo
  `facturacion.configurar`; landing con precedencia `ver` → `emitir` → `configurar`.
- `TripMasters/TripMasterCatalog`: `clientes` acepta y normaliza los dos campos fiscales nuevos;
  documentación de la regla en el propio caso de uso.

**Infraestructura** (`app/Infrastructure/Facturacion/`)

- `CodeIgniterFacturacionConnectionSettings` — vista enmascarada (sin descifrar), upsert por
  `empresa_id`, cifrado con `service('encrypter')`, conserva la clave cifrada existente cuando
  `apiKey` viene `null`, reactiva al actualizar y da error humano sin exponer la clave si el
  encrypter falla.
- `CodeIgniterEmisorFiscalReader` — ahora implementa también `EmisorFiscalStore` con `save()`
  (upsert por `empresa_id`, `activo = 1`, timestamps), reutilizando la misma consulta de lectura.
- `CodeIgniterAlicuotaIvaAdmin` — carga idempotente sin pisar filas existentes.
- `CodeIgniterComprobanteReadModel` — `DOCUMENTOS`/`CONDICIONES_IVA` pasan a consumir
  `CatalogoFiscal`.
- `Config/Services.php`: servicios `facturacionConnectionSettings`, `emisorFiscalStore`,
  `alicuotaIvaAdmin`, `getConfiguracionFacturacion`, `guardarConexionFacturacion`,
  `guardarEmisorFiscal`, `cargarAlicuotasIvaEstandar`.
- `Database/Seeds/FacturacionReferenciasContablesSeeder`: `ALICUOTAS` delega en
  `AlicuotasIvaEstandar` (se mantiene el nombre público y su test).

**Presentación**

- `Controllers/FacturacionConfiguracion.php` — `index`, `saveConnection`, `saveIssuer`,
  `seedRates`; errores de dominio con mensaje humano, sin traza; el input recordado tras un error
  de conexión se filtra para que la API key tipeada no quede en la sesión.
- `Config/Routes.php` — rutas literales `facturacion/configuracion[/conexion|/emisor|/alicuotas]`
  con `['auth', 'permission:facturacion.configurar']`, declaradas antes de `facturacion/(:num)`.
- `Presentation/AppShellPayload.php` — ítem «Configuración» en `billingNavigation` (solo con el
  permiso), mapeo de `facturacion-configuracion` a módulo `billing` y a `$isModulePage`.
- `Controllers/TripMasters.php` — expone `tiposDocumento` y `condicionesIva` en el payload desde
  `CatalogoFiscal`; el `.vue` no duplica la lista.
- `frontend/src/pages/facturacion/ConfiguracionFacturacionPage.vue` y registro en
  `frontend/src/pages/facturacion/index.js` (`facturacionPageComponents['facturacion-configuracion']`;
  el perfil base no se toca).
- `frontend/src/pages/operations/TripMastersPage.vue` — selects «Tipo de documento» y
  «Condición de IVA» (placeholder «Sin definir»), detalle del cliente con ambos datos y estado
  «Listo para facturar / Incompleto para facturar».
- `assets/dashboard/` — bundle regenerado.

**Documentación**

- `docs/architecture/AGENTIC_SYSTEM_AUDIT.md` — filas FAC-08 a FAC-12 en §4.15, totales
  recalculados (290 operaciones, 13 `AGENT_READY`, 4,48 % del inventario; 4,66 % sobre
  elegibles) y §6.4 actualizado (la pantalla ya existe; sigue pendiente asignar permisos).
- `docs/architecture/AGENTIC_ROADMAP.md` — Fase 7: la pantalla tradicional existe pero la
  configuración sigue bloqueada para el agente por contener secretos.
- `docs/PLAN_FACTURACION_TAJADA_VERTICAL.md` — H4 hecho (código) con sus pendientes reales.
- `docs/ESPECIFICACION_SISTEMA_MANTENIMIENTO.md` §6.13 — configuración de facturación y datos
  fiscales del cliente en el maestro.
- `docs/CONTRATOS_ENTRE_CONTEXTOS.md` — ampliación del padrón de clientes desde Maestros de Viajes.

## Pruebas

- **PHPUnit de foco** (WSL, `-c phpunit.dist.xml`, PHP 8.5.4):
  `tests/unit/Application/Facturacion`, `tests/unit/TripMasters/TripMasterCatalogTest.php`,
  `tests/unit/Application/Platform/GetPlatformModuleCatalogTest.php`,
  `tests/feature/FacturacionConfiguracionHttpTest.php`,
  `tests/feature/FacturacionComprobantesHttpTest.php`, `tests/feature/RouteResolutionTest.php`,
  `tests/database/FacturacionConnectionSettingsTest.php`,
  `tests/database/FacturacionEmisorAlicuotaAdminTest.php`,
  `tests/database/FacturacionConnectionStoreTest.php`,
  `tests/database/FacturacionReferenciasContablesSeederTest.php` →
  **OK (254 tests, 1473 assertions)**.
- **Suite PHPUnit completa** (WSL, `-c phpunit.dist.xml`): **OK, 3514 tests, 14539
  assertions, 53 skipped** (los skipped son los tests de base que requieren `DB_TEST_DSN`, como
  el resto de la suite).
- **Vitest completo** (`frontend/`, `npm test`): **143 archivos, 997 pruebas, 0 fallos**.
- **Build** (`npm run build` en `frontend/`): OK; `ENCODING_QA=OK` en source y build.
- **`npm run verify:build-sync`** (desde `frontend/`, con `assets/dashboard` stageado):
  **BUILD_SYNC=OK**.
- **`php -l`** sobre los 29 archivos PHP nuevos/modificados: sin errores de sintaxis.

## Publicación y deploy a producción (Ferozo) — 20/12/2026

- **Merge:** PR #690 (rama `feat/facturacion-configuracion-pantallas`) mergeado a `main` con merge
  commit `71ecbb36`, CI `test` en verde; rama remota borrada (la local se conserva).
- **Deploy:** ejecutado desde el worktree `C:\Programacion\mantenimiento-main` con
  `python scripts\deploy-ferozo.py --yes --credentials ..\.ferozo-credentials --env-file ..\.env`.
  Plan FROM `6c9816a9` TO `71ecbb36`: 43 cambios de runtime, 13 de frontend, **0 migraciones**,
  0 borrados; `UPLOAD_OK files=56 dirs=27 bytes=3013104`. `.deploy/production.json` quedó con
  `git_sha = 71ecbb36…`, `status = ok`.
- **Verificación posterior (solo lectura):**
  - FTPS: manifest de Vite remoto == local (`main-DLKWTEjC.js`), y sha256 remoto == local para
    `FacturacionConfiguracion.php`, `Routes.php`, `CatalogoFiscal.php`, `AlicuotasIvaEstandar.php`,
    `GuardarConexionFacturacion.php`, `GuardarEmisorFiscal.php`, `CargarAlicuotasIvaEstandar.php`,
    `CodeIgniterFacturacionConnectionSettings.php`, `AppShellPayload.php`.
  - HTTP: bundle `main-DLKWTEjC.js` 200 e idéntico al local; `login` 200; `inicio` 302 al login;
    `mantenimiento/mantenimiento/facturacion/configuracion` 302 al login; `.env`,
    `.env.example`, `app/`, `vendor/` y `writable/` 403; `migrate.php` 404.
  - El hosting devolvió un tiempo el challenge WAF HTML («Un momento…») ante ráfagas de
    peticiones y cortó FTPS tras la subida; con pausas se liberó y se pudo verificar.

### Habilitación del módulo para el rol Administrador — 20/12/2026

- **Motivo:** una usuaria con rol «Administrador» de TSA (`mariela@tsa.com.ar`, usuario 7, empresa
  4 activa) no veía «Facturación» en el portal. La migración `AddFacturacionPermissions` crea los
  cuatro permisos **sin asignarlos a ningún rol** y «Administrador» es un rol sin comodines: solo
  tiene lo que figura en `rol_permisos`. La pantalla de superadministrador confirmó «Base de datos
  al día» (179 migraciones registradas), así que faltaba únicamente la asignación.
- **Aplicación:** a pedido del usuario, con un script PHP efímero subido por FTPS al directorio
  público (token aleatorio en query, `hash_equals`, sólo `INSERT IGNORE` en `permisos` y
  `rol_permisos` dentro de una transacción y verificación por consulta). El script lee la base del
  `.env` del servidor, no lleva credenciales escritas y se borra por FTPS en el `finally`.
  Resultado: rol `Administrador` = `rol_id 1`; **4 filas insertadas** en `rol_permisos`;
  `mariela@tsa.com.ar` quedó con `facturacion.ver`, `facturacion.emitir`,
  `facturacion.imprimir` y `facturacion.configurar`.
- **Limpieza verificada:** HTTP 404 para el nombre del script después de borrarlo (dos ejecuciones
  distintas: la primera falló por un bug del propio script efímero — el centinela del token se
  sustituía también en la condición —, se corrigió y la segunda aplicó los permisos). Listado FTPS
  de la raíz sin `tmp-fperm-*` ni `tmp-probe-*`; los archivos locales también se descartaron.
- **Errata de la verificación:** la sonda inicial buscó `maria@tsa.com.ar`, pero el email real es
  `mariela@tsa.com.ar` (por eso devolvió vacío). Una sonda de lectura efímera posterior confirmó
  usuario, rol, empresa y los cuatro permisos efectivos.
- **Efecto colateral observado (no tocado):** las cuentas demo `admin@mantenimiento.local` y
  `demo@mantenimiento.local` también tienen rol Administrador, así que heredaron los cuatro
  permisos. Queda anotado para revisar si esas cuentas deben seguir existiendo en producción.
- **Reverso:** borrar las filas de `rol_permisos` del rol 1 para las cuatro claves
  `facturacion.*` (las filas de `permisos` pertenecen a la migración y no se borran).

### Read model de comprobantes corrupto en producción — 20/12/2026

- **Síntoma:** al habilitar el módulo, al abrir «Comprobantes» aparecía el modal «No se pudieron
  cargar los comprobantes de venta.».
- **Causa:** el log de producción (`writable/logs/log-2026-12-20.log`) registró
  `Falló una operación de facturación: syntax error, unexpected identifier "rechazado"`. El archivo
  `app/Infrastructure/Facturacion/CodeIgniterComprobanteReadModel.php` de producción tenía el final
  duplicado/anexado (resto de una subida vieja truncada), produciendo un parse error en la línea
  468. El mismo daño tenía `app/Database/Seeds/FacturacionReferenciasContablesSeeder.php` (no se
  ejecuta en producción, pero también quedó reemplazado). No era un bug del código de `main`: los
  archivos locales y de la suite están sanos.
- **Auditoría:** se descargaron por FTPS los 84 PHP de Facturación y se compararon contra `main`
  (sólo difirieron el read model corrupto y un archivo extra ajeno a `main`), y se compararon los
  tamaños de los **1.696 PHP de `app/`** de producción contra `main` admitiendo LF o CRLF: sólo 3
  diferencias — los dos archivos corruptos y una línea en blanco de menos en
  `app/Controllers/OperationalTrips.php` (sin efecto semántico). Además hay archivos huérfanos en
  producción que no están en `main`: `app/Application/Facturacion/ComprobanteParaAnular.php` y 10
  vistas PHP viejas en `app/Views/`.
- **Corrección:** reemplazo por FTPS de los dos archivos por la versión de `main`, con hash remoto
  == local verificado y `php -l` OK sobre la copia descargada. **Hallazgo del FTP de Ferozo:** un
  `STOR` sobre el archivo existente respondió `226 Transfer complete` pero no reemplazó el
  contenido; hubo que `DELE` + `STOR` (el archivo se re-subió y quedó verificado por hash).
- **Verificación pendiente:** recargar «Comprobantes» con la sesión de Mariela; si vuelve a fallar,
  revisar el log de producción, que ahora registrará el error real si el fallo es de datos.

## Bugs y hallazgos durante el trabajo

1. **La tarjeta «Facturación» de producción decía «Próximamente» sin ser un bug de código.** El
   módulo existe y está desplegado; `GetPlatformModuleCatalog` lo oculta si el actor no tiene
   `facturacion.ver` ni `facturacion.emitir`, y la migración `AddFacturacionPermissions` crea los
   permisos sin asignarlos. Se descubrió leyendo por FTPS el controlador y la migración de
   producción, y contrastando con el catálogo.
2. **No hay pantalla de roles/permisos por rol.** Los roles son globales (sin `empresa_id`), así
   que asignar los permisos de Facturación en producción sigue siendo una operación SQL del
   responsable; no se inventó una pantalla fuera de alcance.
3. **`facturacion.configurar` existía sin ruta ni pantalla.** Quedó conectado al catálogo del
   portal: con solo ese permiso, el módulo pasa a «Operativo» y la landing abre la configuración,
   sin cambiar la precedencia de `ver`/`emitir`.
4. **La API key tipeada no debe sobrevivir a un error de validación.** El `withInput()` estándar
   la guardaría en el flash `_ci_old_input`; `FacturacionConfiguracion` guarda ese flash
   filtrando `api_key`. Se cubrió con un test HTTP específico.
5. **Un test de la pantalla nueva fallaba por cómo Vue Test Utils expone el `action`.** Se
   corrigió el test para leer `.element.action` (el atributo renderizado incluye la URL base),
   no por eso se relajó la aserción.
6. **El select «Sin definir» del maestro envía cadena vacía.** `TripMasterCatalog::normalize`
   convierte vacíos a `null` antes de validar, por lo que editar un cliente histórico sin tocar
   los campos fiscales guarda `null` en ambos y conserva su `identificacion_fiscal` de texto
   libre; con tipo declarado, el número se exige y se normaliza con `DocumentoFiscal::desde`.
7. **`verify:build-sync` requiere el árbol stageado y correrse desde `frontend/`.** Con el árbol
   sucio o invocado desde la raíz reporta drift o falla el build; con `assets/dashboard` stageado
   dio `BUILD_SYNC=OK`. (El propio build deja los assets nuevos en el índice.)
8. **Hallazgo en producción, no tocado:** en la raíz pública de Ferozo quedaron cuatro helpers
   viejos (`op-dbs.php`, `op-search.php`, `op-reabrir-ot-2647.php`, `op-diag.php`). No entran en
   este cambio; se dejan anotados como pendiente de limpieza por el responsable.
9. **404 engañoso al verificar rutas agrupadas en producción (no es un bug del deploy).** En el
   layout plano, `baseURL` incluye `/mantenimiento/` y Apache recorta el directorio físico, así
   que las rutas del grupo `mantenimiento` quedan en URLs con doble prefijo:
   `https://vogelconsultoria.com.ar/mantenimiento/mantenimiento/facturacion/configuracion`. Es la
   URL que genera `base_url('mantenimiento/…')` y la que enlaza el portal; responde 302 al login
   sin sesión, igual que `mantenimiento/mantenimiento/equipos`. Pedir
   `/mantenimiento/facturacion/configuracion` (un solo prefijo) da 404 JSON porque no corresponde
   a ninguna ruta. Para futuras verificaciones, usar la URL generada por la app, no un path
   absoluto armado a mano.
10. **Ráfagas de sondas HTTP/FTPS disparan el challenge WAF y bloqueos temporales de Ferozo.**
    Verificar con peticiones espaciadas y, si aparece el HTML «Un momento…», esperar unos minutos
    antes de reintentar; no interpretarlo como caída de la aplicación.
11. **Dos PHP de producción tenían el final duplicado por una subida vieja truncada** (el read
    model de comprobantes y el seeder de referencias contables). El deploy incremental no los
    detectó porque no cambiaron desde la versión base del deploy. Corregidos por FTPS y
    verificados por hash y `php -l`. En Ferozo, si un `STOR` sobre un archivo existente no cambia
    el contenido pese al `226`, hay que `DELE` + `STOR`.

## Pendientes

- **Permisos `facturacion.*`:** asignados el 20/12/2026 al rol global «Administrador» (`rol_id 1`)
  en producción, que es el único que los tiene. Los roles son globales (sin empresa): cualquier otro
  rol que deba facturar necesita asignación explícita, y todo Administrador de cualquier empresa
  quedó habilitado.
- **Revisar las cuentas demo de producción** (`admin@mantenimiento.local`,
  `demo@mantenimiento.local`): tienen rol Administrador y heredaron los permisos de Facturación.
- **Cargar los datos reales por la pantalla** en producción: conexión con el Portal Vogel y su
  API key (cifrada en el entorno de producción), emisor fiscal de la empresa y alícuotas estándar.
- **Completar datos fiscales de los clientes reales (D4)** desde Viajes → Maestros: sin tipo de
  documento y condición de IVA, un cliente queda «incompleto para facturar».
- **Emisión de homologación en `fasa_189` y piloto con un comprobante real** (H0/H5): falta esa
  emisión; el deploy a producción de las pantallas ya se hizo el 20/12/2026
  (`production.json` = `71ecbb36`, sin migraciones).
- **Verificación visual con sesión real** (escritorio y móvil) de la pantalla de configuración y
  del maestro de clientes: no se hizo; solo pruebas automatizadas (Vitest/jsdom y HTTP).
- **`facturacion_formas_pago` sigue sin uso** en código: fuera de alcance de esta tarea.
- **Agente:** la conexión queda `SECURITY_BLOCKED` y emisor/alícuotas esperan la Fase 1 (P0 de
  confirmación persistida); no se registraron tools `write`.
- **Limpiar los helpers viejos en la raíz pública de producción** (`op-*.php`), con autorización
  del responsable, y evaluar los huérfanos detectados en `app/`
  (`Application/Facturacion/ComprobanteParaAnular.php` y vistas PHP viejas de `app/Views/`).
