# Bitácora 2026-12-22 — Facturación: detalle enriquecido, observaciones y tipo de cambio obligatorio

Rama: `feat/facturacion-detalle-enriquecido` (worktree `.worktrees/facturacion-detalle-enriquecido`),
publicada por PR a `main`.

## Qué se hizo

1. **Texto enriquecido por renglón y observaciones (5000 caracteres visibles).**
   - Nuevo value object de dominio `App\Domain\Facturacion\TextoEnriquecido`, única fuente de verdad de la
     allowlist HTML (`strong`, `em`, `u`, `<br>`, `span` solo con `font-size` de la escala
     10/12/14/16/18/24/32 px; mapeo de `<font size>` heredado y de keywords CSS; bloques → `<br>`;
     `script`/`style`/`iframe`/etc. descartados con su contenido), de la salida canónica determinista e
     idempotente y de `lineas()` para el PDF. Sin dependencias nuevas: `DOMDocument` con
     `libxml_use_internal_errors` restaurado.
   - `DetalleComprobante`: la descripción es un `TextoEnriquecido`; se elimina el límite de 255 y la
     validación pasa a vacío/largo sobre el texto visible (5000). `descripcion()` devuelve el HTML canónico.
   - `Comprobante`: las observaciones del usuario son un `?TextoEnriquecido` opcional (`crearBorrador()`
     valida los 5000 caracteres; la reconstitución no valida longitud para no romper lecturas legadas).
   - Aplicación: `ComprobanteEmisionInput`/`EmitirComprobanteCommand` suman `observaciones`;
     `PrepararEmisionComprobante` sanea descripciones y observaciones y pasar el HTML canónico al comando;
     `EmitirComprobante` lo pasa a `crearBorrador()` (la emisión desde viaje hereda todo);
     `AplicadorResultadoArca::resumen()` toma el mensaje del último estado del historial;
     `GetComprobanteFicha` ya no anula las observaciones y lee `resultado.detalle` del historial.
   - Migración `2026-12-22-100000_AddTextoEnriquecidoToComprobantesVenta`: amplía
     `comprobantes_venta_detalle.descripcion` a `TEXT NOT NULL` y limpia solo las observaciones que
     coinciden exactamente con un `comprobantes_venta_estados.detalle` del mismo comprobante (el detalle
     de ARCA no se pierde: queda en el historial). `down()` rechaza si hay descripciones de más de
     255 caracteres y no revierte la limpieza (documentado en el docblock).
   - Read model de ficha: `observaciones` y `descripcion` vuelven como HTML canónico saneado.
     Los tres esquemas SQLite inline de tests pasaron a `descripcion TEXT NOT NULL`.
   - PDF: el generador consume `TextoEnriquecido::lineas()` (no parsea HTML), aplica Arial
     `''`/`B`/`I`/`U` combinados con el tamaño escalado desde px (base 8 pt en la tabla, 7.5 pt en
     observaciones), alinea por línea base, corta por palabras (y por caracteres la palabra más ancha),
     y parte renglones largos entre páginas respetando el margen inferior de 44 mm, repitiendo el
     encabezado de tabla; las columnas numéricas van solo en el primer fragmento. Las observaciones se
     imprimen con formato antes de los totales, que siguen anclados al pie de la última página.
   - Frontend: `richText.js` (misma allowlist canónica con parser DOM), `RichTextEditor.vue`
     (`contenteditable` + barra de formato + hidden con el nombre del campo, contador `N / 5000`,
     pegado como texto plano, `execCommand` guardado para jsdom) y `RichTextView.vue` (nodos seguros,
     sin `v-html`). `ComprobanteFormPage` usa el editor en cada renglón y suma el panel «Observaciones»;
     `ComprobanteFichaPage` renderiza descripción y observaciones con el visor.
   - Controlador: `store()` lee `observaciones` sin `trim` y `renglones()` ya no recorta la descripción;
     `oldFormInput()` expone `observaciones` para el reenvío tras un error.

2. **Tipo de cambio obligatorio en moneda extranjera.**
   - Formulario: al pasar a USD/EUR el campo queda vacío (salvo la cotización real de un prellenado de
     viaje en esa moneda, que se conserva, y la conversión de precios del prellenado no cambia);
     `cotizacionValida` exige tasa > 0 y ≠ 1,0000 para habilitar el envío, con aviso visible.
     La etiqueta es «Tipo de cambio» y el campo conserva `name="cotizacion"`.
   - Servidor: en moneda distinta de `PES`, cotización vacía o normalizada a `1.0000` se rechazan con
     mensajes que piden el tipo de cambio real. Con tasa válida la emisión es la de siempre.

3. **Documentación.** §5.14 de la especificación (columnas de observaciones/descripción como texto
   enriquecido, párrafo de moneda extranjera y de que ARCA no recibe descripciones ni observaciones),
   fila FAC-04 del audit agéntico (parámetros con HTML restringido; sigue `REUSABLE_USE_CASE` con la
   escritura bloqueada hasta cerrar P0, sin capacidades nuevas) y esta bitácora.

## Hallazgos (bugs previos) y cómo se encontraron

- **Las observaciones del usuario se pisaban con el detalle de ARCA.** `Comprobante::autorizar()` y
  `limpiarResultadoSinCae()` copiaban `$detalle` a `$this->observaciones`, y `GetComprobanteFicha`
  además anulaba las observaciones cuando había resultado, leyendo el detalle desde ahí. Se encontró
  leyendo el agregado y la ficha al relevar la tarea; se corrigió en el dominio (el detalle vive solo
  en `EstadoComprobante`), en `AplicadorResultadoArca::resumen()` y en la ficha (detalle desde el
  último elemento del historial), con regresión en dominio, aplicación, read model e HTTP. La migración
  limpia en datos las filas ya escritas que coinciden con un detalle del historial.
- **`1.0000` precargado en moneda extranjera.** El formulario inicializaba la cotización en `1.0000` y
  al elegir dólares ese valor quedaba como si fuera una tasa real (el servidor sí exigía una cotización
  no vacía, pero el valor venía puesto). Se corrigió en el formulario (arranca/vacía el campo) y se
  endureció el servidor (rechaza `1.0000` en USD/EUR). Casos cubiertos en JS, en el preparador y en HTTP.
- **Límite de 255 y campo de una línea.** La descripción era un `<input maxlength="255">`, la columna
  `VARCHAR(255)` y el dominio validaba sobre el largo crudo. Ahora es `TEXT`, cuadro multilínea con
  formato y límite de 5000 caracteres visibles en las tres capas (editor, aplicación, dominio).
- **PDF sin formato y sin salto de fila.** El generador imprimía la descripción con un `MultiCell`
  plano asumiendo que el renglón entraba en la página (`asegurarEspacio($alto + 2)`): un renglón largo
  no se partía entre páginas y las observaciones se imprimían como texto plano junto a la etiqueta.
  Ahora hay renderizador por runs con fragmentos multipágina.

## Pruebas corridas y resultados

Resultados reales de las corridas en este worktree (sin commit):

- Comando acotado de PHP (dominio, aplicación e infraestructura de Facturación, HTTP de comprobantes,
  `RouteResolutionTest` y las tres migraciones indicadas): **OK — 339 tests, 1903 assertions**
  (PHPUnit 10.5.64, PHP 8.5.4 vía WSL).
- Suite PHP completa: **OK — 3657 tests, 15445 assertions, 53 skipped** (los skipped son preexistentes
  del entorno, sin fallos). La suite completa corrió después del último ajuste del VO e incluye el
  comando acotado anterior.
- Lint PHP sobre los archivos tocados (23): **sin errores** (`No syntax errors detected` en todos).
- `npm test` en `frontend/` (completo, sobre el estado final): **147 archivos, 1067 tests, todos en verde**.
  La corrida acotada previa a `src/pages/facturacion` dio 5 archivos / 51 tests en verde.
- `npm run build` en `frontend/`: **OK** (`ENCODING_QA=OK` en origen y en build; Vite compiló
  1214 módulos y regeneró `assets/dashboard/`, que es donde el repo versiona el bundle).
- `npm run verify:build-sync` en `frontend/` (con `assets/dashboard` stageado): **`BUILD_SYNC=OK
  los bundles versionados coinciden con el source`**.
- Verificación de la migración contra **MariaDB 11.8.6 real** (base descartable en WSL con las
  columnas reales: `comprobantes_venta.observaciones TEXT NULL`,
  `comprobantes_venta_detalle.descripcion VARCHAR(255) NOT NULL`,
  `comprobantes_venta_estados.detalle TEXT NULL`, charset utf8mb4): **OK — 5 tests, 18
  assertions** (script descartable en `build/tmp-verif`, fuera del repo versionado; la base y el
  usuario se eliminaron al terminar). Cubre: `up()` dos veces idempotente y `DATA_TYPE=text`, `IS_NULLABLE=NO`; limpieza
  solo de la observación idéntica al detalle de ARCA (el historial no se toca); `down()` a
  `VARCHAR(255)` conservando acentos/ñ; `down()` rechazado con una descripción de 300 caracteres
  sin cambiar el tipo; `up()` posterior conserva las descripciones.

Comandos de la tarea:

```
wsl.exe bash -lc "cd /mnt/c/Programacion/mantenimiento/.worktrees/facturacion-detalle-enriquecido && php vendor/bin/phpunit -c phpunit.dist.xml --no-coverage tests/unit/Domain/Facturacion tests/unit/Application/Facturacion tests/unit/Infrastructure/Facturacion tests/feature/FacturacionComprobantesHttpTest.php tests/feature/RouteResolutionTest.php tests/database/AddTextoEnriquecidoToComprobantesVentaMigrationTest.php tests/database/CreateComprobantesVentaDetalleMigrationTest.php tests/database/AddFechasServicioToComprobantesVentaMigrationTest.php"
wsl.exe bash -lc "cd /mnt/c/Programacion/mantenimiento/.worktrees/facturacion-detalle-enriquecido && php vendor/bin/phpunit -c phpunit.dist.xml --no-coverage"
wsl.exe bash -lc "cd /mnt/c/Programacion/mantenimiento/.worktrees/facturacion-detalle-enriquecido && find app tests -name '*.php' -newer TAREA_FACTURACION_DETALLE_ENRIQUECIDO.md -print0 | xargs -0 -n1 php -l"
npm test            (en frontend/)
npm run build       (en frontend/)
```

## Pendientes

- Aplicar la migración `2026-12-22-100000_AddTextoEnriquecidoToComprobantesVenta` en staging
  (`fasa_189`/Coolify) y en producción (Ferozo) en el despliegue; en producción no hay CLI: el
  deploy habitual la incluye en el orden de migraciones (`migrate.php`). El `modifyColumn` a
  `TEXT NOT NULL` y la limpieza de observaciones ya se verificaron contra MariaDB 11.8.6 real
  (ver «Pruebas corridas y resultados»). Al cierre de esta bitácora el deploy a producción queda
  pendiente: el `.env` local no trae `MIGRATE_TOKEN` de producción, así que el orquestador
  `scripts/deploy-ferozo.py` se aborta en el preflight (`PREFLIGHT_MIGRATE_TOKEN=FALTA`) hasta
  correrlo con `--env-file` apuntando al `.env` de producción.
- Verificación visual en navegador real del editor (contenteditable/`execCommand` varían por navegador),
  del PDF multipágina con un renglón de ~5000 caracteres y de la ficha en móvil: los tests automatizados
  cubren el saneado, el payload y el contenido del PDF, no la aceptación visual.
- Factura E / WSFEX sigue pendiente (fuera de alcance; `TIPOS_EMITIBLES` no se tocó).
- Percepción de Misiones y demás pendientes de facturación de las decisiones abiertas siguen como estaban.
- La capacidad agéntica de emisión sigue bloqueada hasta cerrar la Fase 1 (P0 de confirmación); solo se
  actualizaron los parámetros documentados de FAC-04.
