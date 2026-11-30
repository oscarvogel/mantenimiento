# Bitácora — pedido del video de TSA: ver lo cargado y separar Tramos de Liquidación (30/11/2026)

**Fecha:** 30/11/2026
**Origen:** video de WhatsApp reenviado por Oscar (grabación de la pantalla de
`vogelconsultoria.com.ar/mantenimiento/viajes/operativos/74`, usuario `carlos.tsa`).
**Alcance:** módulo **Viajes → Viajes operativos**, pantalla de detalle del viaje.
**Destino de las pruebas:** `fasa_189` / Docker / Coolify (`mantenimiento-staging`).
**Producción:** se publicó al cierre, con autorización explícita del usuario (ver §8).

---

## 1. Qué se pidió

El video no tiene texto: el requerimiento está hablado. Se transcribió el audio
(52 s) con `mcode-tools connector call connector__matrix__listen_audio`:

> «Vio que, por ejemplo, acá, bueno, está el número de viaje, carga de combustible,
> gastos, todo lo que se le va cargando. Y después, en general, tiene todo el listado.
> ¿Habría posibilidad por ahí de, pensaba yo, de que por ejemplo yo toco acá y si bien
> aparece para cargar, pero que acá abajo aparezca eh como lo que se va cargando en el
> momento o solamente esa parte que uno está cargando ahora? Por ejemplo, solo la carga
> de combustible o la carga de los gastos y demás. O por ahí eh capaz de tratar de
> diferenciar un poco más esto, tipo de los la parte de los tramos con la de los la
> liquidación con. Porque por ahí a la hora, viste, de de de buscar así, es como que es
> medio un poquito engorroso. Yo no más pregunto no más como por para que quede más
> práctico por ahí a la hora de de hablar con los choferes o cargar así rápido y eso.»

Son dos pedidos, ambos **operativos y de usabilidad** (no son de modelo de datos):

- **P1**: al tocar «Cargar combustible» / «Cargar gasto», ver **lo que ya se cargó**
  (acumulado), y no sólo el movimiento que se está cargando en ese momento.
- **P2**: **distinguir mejor la parte de los Tramos de la de la Liquidación**, porque
  a la hora de buscar un dato —o de hablar con el chofer— el recorrido de la pantalla
  es engorroso.

## 2. Método (para que el análisis sea auditable)

1. Se extrajeron los fotogramas del video (ffmpeg) para ver la pantalla.
2. El audio se transcribió con `mcode-tools connector call connector__matrix__listen_audio`
   (mismo método que en `docs/BITACORA_2026-11-12_PEDIDOS_VIDEOS_VIAJES_OPERATIVOS.md`).
3. Cada punto se contrastó contra el **código ejecutable**, no contra la documentación.
4. La implementación se validó en el staging de `fasa_189` (Docker/Coolify), con
   verificación HTTP real y captura en escritorio y en móvil.

## 3. Estado actual verificado en el código

| Punto | Estado real | Evidencia |
|---|---|---|
| Los botones de carga están **arriba** | Sí | `TripOperationsDetailPage.vue:827-848` («Cargar combustible», «Cargar gasto», «Cargar haber», «Diario de bordo», «Caja del chofer») |
| El detalle de lo cargado existe, pero **al final** de la página | Sí | `TripOperationsDetailPage.vue:1360-1429` (paneles «Combustible», «Gastos», «Caja del chofer») |
| El read model **ya trae** cada movimiento con su detalle | Sí | `CodeIgniterOperationalTripReadModel.php:566-688` (`fuelDetails`, `expenseDetails`, `cashMovementDetails`, `otherEarningDetails`) |
| El modal de carga muestra **sólo el formulario** | Sí | `TripOperationsDetailPage.vue:1583` (antes: sin resumen de lo ya cargado) |
| Hay una sola pantalla larga, sin mapa de secciones | Sí | El recorrido va de «Datos generales» a «Paradas operativas» sin ningún índice |
| Tramos y Liquidación se distinguen **sólo** por el título | Sí | `TripOperationsDetailPage.vue:1057` y `:1171` |

### Causa raíz de P1 (no se ve lo que ya se cargó)

El detalle de las cargas **existe y es correcto**, pero está en tres paneles al final
de la pantalla, debajo de los Tramos, del resumen de costos, de la Liquidación y del
cierre. El operador que carga un combustible tiene que recorrer toda la página para
saber qué cargó antes: de ahí «es medio un poquito engorroso».

El backend no era el problema: `GetOperationalTrip` ya devuelve `fuel`, `expenses`,
`cashMovements` y `otherEarnings` con fecha, importe, tramo y concepto. **El gap es
de presentación**, no de modelo de datos: por eso el cambio no toca dominio,
aplicación ni esquema.

### Causa raíz de P2 (tramos y liquidación se mezclan)

La pantalla grew sin mapa: en un recorrido largo no hay forma de saltar al bloque
que se necesita, y los dos bloques con nombres parecidos («Tramos» y «Liquidación del
chofer») no tienen ninguna señal visual de que son cosas distintas.

## 4. Decisiones

| # | Decisión | Por qué |
|---|---|---|
| 1 | **Sin migración ni cambio de dominio/aplicación**: todo es presentación | El dato ya está en el read model; agregarlo al modelo sería duplicarlo |
| 2 | El resumen de lo cargado va **debajo de los botones de carga**, no al final | El operador carga y mira en el mismo lugar, sin recorrer la pantalla |
| 3 | Resumen **por tipo** (combustible, gasto, haber, caja) + las **últimas 6 cargas** | Da el total de un vistazo y el detalle reciente; el resto queda en las tablas de abajo, a un clic |
| 4 | La carga de combustible **sin precio** se muestra como tal, sin importe inventado | Regla de la spec: mientras no tiene precio cuenta para el consumo y no para el costo (§16) |
| 5 | El modal de cada tipo de carga muestra **lo que ya hay cargado de ese tipo** | Es el pedido literal: «que acá abajo aparezca lo que se va cargando» |
| 6 | Mapa de secciones pegado debajo del encabezado, con **alto medido** | El encabezado de la app cambia de alto según el ancho; se mide con `ResizeObserver` en vez de estimar |
| 7 | Etiquetas **«Recorrido»** en Tramos y **«Chofer»** en Liquidación | Diferencia visual explícita entre las dos partes, como pedía el usuario |

## 5. Implementación

Sin migración, sin cambio de dominio, sin cambio de aplicación.

### Frontend — `frontend/src/pages/operations/TripOperationsDetailPage.vue`

| Bloque | Qué hace |
|---|---|
| `loadedCharges` (`:750`) | Normaliza `fuel`, `expenses`, `otherEarnings` y `cashMovements` en **una sola lista**, ordenada de lo más reciente a lo más viejo, con tipo, detalle, tramo e importe |
| `chargeSummary` (`:799`) | Total por tipo (importe, cantidad, litros, pendientes sin precio) |
| `recentCharges` (`:812`) | Las 6 cargas más recientes |
| `loadedSummaryText()` (`:815`) | Texto del modal: «Ya cargaste 2 cargas de combustible por $ 50.000,00 (150,00 L)» |
| `sectionNav` / `jumpTo()` (`:826-836`) | Mapa de secciones: Cargas · Tramos · Liquidación · Cierre |
| `measureHeader()` (`:839`) | Mide el encabezado para pegar el mapa justo debajo (con `ResizeObserver` y fallback `4.5rem`) |
| Panel «Cargas del viaje» (`:981`) | 4 fichas (total por tipo) + lista de las últimas cargas + enlace «Ver el detalle de todas» |
| Mapa de secciones (`:975`) | Barra pegajosa con los 4 bloques |
| Anclas | `viaje-cargas`, `viaje-tramos`, `viaje-liquidacion`, `viaje-cierre`, `viaje-cargas-detalle` |
| Etiquetas de bloque | «Recorrido» en Tramos (`:1057`), «Chofer» en Liquidación (`:1171`) |
| Resumen en los modales (`:1583`, `:1605`, `:1630`, `:1677`) | El acumulado del tipo que se está cargando |

### Pruebas — `frontend/tests/operations/TripOperationsDetailPage.test.js`

| Test | Qué cubre |
|---|---|
| «muestra arriba lo que ya está cargado, con el total de cada tipo» | Fichas por tipo, litros, carga sin precio y tramo |
| «el modal de carga muestra lo que ya se cargó de ese tipo» | Texto del acumulado en los modales de combustible y de gasto |
| «ofrece un mapa para llegar a cada bloque de la pantalla» | Los 4 chips y que cada ancla exista |
| «distingue de una vez la parte de los tramos de la de la liquidación» | Etiquetas «Recorrido» y «Chofer» |

## 6. Verificación

- `npm run test` (frontend completo) → **OK (122 archivos, 825 pruebas, 0 fallos)**.
- `php vendor/bin/phpunit` (suite completa) → **2614 pruebas, 9796 aserciones, 1 error
  preexistente y ajeno al cambio**: `ArchivoRespaldoBucketsTest::testRechazaUnEnlaceSimbolicoQueSaleDeWritable`
  (`symlink(): Permission denied` — Windows sin permiso de symlink; no se tocó PHP).
- `npm run build` → OK, `ENCODING_QA=OK` en fuente y en build. El build es
  **determinista** (dos corridas seguidas dan el mismo resultado).
- Verificación HTTP real y captura en escritorio y móvil contra el staging de
  `fasa_189` (ver §8).

## 7. Observación para el cliente (fuera de alcance de este cambio)

La pantalla tiene **tres** bloques de números que se pisan entre sí: «Resumen
económico» (comisión, combustible, gastos, margen), «Resumen de costos» (combustible,
gastos, consumo, caja) y ahora el nuevo «Cargas del viaje». El pedido era ver lo
cargado y no perderse, no fusionar los resúmenes: por eso esta bitácora lo deja
anotado y **no lo cambió**. Si se quiere, en una segunda etapa se pueden dejar **dos
franjas**: una de «recorrido» (datos, tramos, consumos) y otra de «chofer»
(liquidación, caja), que es el mismo criterio que se aplicó con las etiquetas.

## 8. Publicación

- Rama: `feat/viajes-cargas-visibles-navegacion` · PR **#609**
  (`https://github.com/oscarvogel/mantenimiento/pull/609`).
- Commits: `d6a768b3` (implementación) + `677f7657` (offset de scroll, ver §9).
- **Merge a `main`:** `7dc6c38c`, el 30/11/2026 a las 18:58 UTC (15:58 ART).
  CI de `main` en verde (`run 46490081961`).
- Deploy a staging: `fasa_189` / Coolify (`mantenimiento-staging`,
  `bdqictyu4q5xkfuh6aoh7sr8`), con el procedimiento de
  `docs/BITACORA_2026-10-24_DEPLOY_STAGING_RAMA_AUTOTRAC.md`: PAT temporal de
  Sanctum **dentro** del contenedor `coolify`, `PATCH` de `git_branch`/`git_commit_sha`
  y `POST /start` con `force` e `instant_deploy`.
- **Reapuntado a `main`:** `git_branch=main`, `git_commit_sha=7dc6c38c`, redeploy
  completo. Contenedor `bdqictyu4q5xkfuh6aoh7sr8-20261130T185937`, imagen
  `bdqictyu4q5xkfuh6aoh7sr8:7dc6c38c9b1ef26d97af0677def9671441b2e787`, `healthy`.
  El PAT se borró al terminar (fila `personal_access_tokens` 93 y sus archivos);
  quedan solo los 6 tokens preexistentes de otras herramientas.
- **Producción (Ferozo):** publicada el 30/11/2026 a las 16:15 ART. Sin migraciones
  y sin cambios de PHP: solo 6 archivos de `assets/dashboard` (el manifest, el CSS,
  el `main` y los tres `profile`). Control previo por FTPS: el manifest de
  producción era idéntico al de `main` anterior (`0e012426`), **sin drift**. Cada
  archivo se subió a un temporal, se releyó y se renombró, con el manifest al final;
  verificación byte a byte, `MISMATCHES=0`, sin temporales remotos. Respaldo local
  del manifest previo en `dist/backup-pre-viajes-cargas-20261130/`.

### Gates HTTP en staging (`DEPLOY_COOLIFY.md` §5)

| Chequeo | Resultado |
|---|---|
| `/login` | **200** |
| `/.env` | **403** |
| `/app` | **403** |
| `/vendor` | **403** |
| `/writable` | **403** |
| `migrate:status` | sin pendientes (última `2026-11-28-100000`) |
| Bundle servido | contiene `Cargas del viaje`, `Ya cargaste` y `viaje-liquidacion` |

### Gates HTTP en producción (Ferozo)

| Chequeo | Resultado |
|---|---|
| `/mantenimiento/login` | **200** |
| `/.env` · `/.env.example` · `/app` · `/vendor` · `/writable` | **403** en los cinco |
| `/favicon.ico` | **200** |
| `/migrate.php` | **404** (el runner no quedó en el servidor) |
| `/assets/dashboard/.vite/manifest.json` | SHA-256 idéntico al local |
| Bundle `main-yTHRb37B.js` (1.209.604 B) | HTTP 200 y contiene `Cargas del viaje`, `Ya cargaste`, `viaje-liquidacion`, `Recorrido` y `Chofer` |
| CSS y los tres `profile` nuevos | HTTP 200 |
| Log de producción del 30/11 | sin archivo: ninguna entrada de error |

### Verificación con datos reales (usuario `demo@mantenimiento.local`)

Viaje **#1** de la empresa demo (empresa 7): 1 carga de combustible ($ 50.000) y
1 gasto ($ 20.000). El panel «Cargas del viaje» muestra las cuatro fichas con esos
totales y las dos cargas con fecha, tramo e importe. El mapa de secciones queda
**pegado justo debajo del encabezado** (`navTop = 80 = headerBottom`), sin taparlo.

Para ver los modales (los viajes de staging están todos finalizados, y con el viaje
cerrado no se habilitan los botones de carga) se pasó el viaje **#3** de
`EN_CURSO` a `FINALIZADO` **solo en staging**, se opened el modal «Cargar
combustible» y se comprobó que dice:

> «Ya cargaste 2 cargas de combustible por $ 696.725,00 (480,50 L).»

Después se restauró el estado original (`FINALIZADO`). **El estado de la base de
staging quedó como estaba.**

En **móvil** (390×844) el mapa de secciones se ve entero, las fichas del panel de
cargas quedan en dos columnas y los bloques «Tramos» (Recorrido) y «Liquidación del
chofer» (Chofer) se leen sin ambigüedad.

## 9. Defecto encontrado en la verificación visual y corregido

El primer deploy (`d6a768b3`) se vio **en el navegador**, no sólo en las pruebas: al
tocar un chip del mapa, el bloque destino quedaba **tapado** por el encabezado
pegajoso y por la propia barra del mapa. La causa es que `scrollIntoView` no descuenta
lo que está pegado arriba.

**Corrección** (`677f7657`): se miden el alto del encabezado y el de la barra del
mapa (`ResizeObserver`, con fallback) y se publican como la variable
`--trip-scroll-offset`; los bloques con ancla llevan
`scroll-mt-[calc(var(--trip-scroll-offset))]`. Además se corrigió el nombre del
`ref` del mapa (`sectionNavEl`), que Vue advertía como «non-ref value».

Verificado en el navegador después del segundo deploy: al tocar «Liquidación», el
bloque queda con su título en `y = 146` y el borde inferior del mapa en `y = 134`:
**queda libre, no tapado**. Antes quedaba en `y = 0`, debajo del encabezado.

## 10. Estado final en staging

```text
rama      : main @ 7dc6c38c9b1ef26d97af0677def9671441b2e787
contenedor: bdqictyu4q5xkfuh6aoh7sr8-20261130T185937
imagen    : bdqictyu4q5xkfuh6aoh7sr8:7dc6c38c9b1ef26d97af0677def9671441b2e787
salud     : healthy
```

Staging quedó **apuntando a `main`** (`git_branch=main`, `git_commit_sha=7dc6c38c`),
por lo que ya no depende de la rama del PR. Eso permite borrar la rama sin romper el
próximo rebuild.


