# Bitácora — los campos del modal de movimiento se borran entre sí (30/11/2026)

**Fecha:** 30/11/2026
**Origen:** mensaje de Carlos (operador de TSA) sobre el modal de carga de la pantalla
`viajes/operativos/{id}` (mismo video del 30/11 que motivó el panel de cargas).
**Alcance:** módulo **Viajes → Viajes operativos**, modales de movimiento
(combustible, gasto, haber, caja del chofer).
**Destino de las pruebas:** `fasa_189` / Docker / Coolify (`mantenimiento-staging`).
**Producción:** publicada a Ferozo el 30/11/2026, con autorización explícita de Oscar.

---

## 1. Qué se reportó

> «Esto también me está pasando. O sea, yo coloco los litros, escribo el importe y se
> me borran los litros, o voy a escribir otra cosa y se borra arriba, así como que…
> como que si una cosa borrara a otra, parece. Esto me pasa Carlos, ¿será que es solo
> de visualización o algo más?»

## 2. Método

1. Se reprodujo el síntoma leyendo el **código de Vue instalado**, no por intuición:
   `frontend/node_modules/@vue/runtime-core/dist/runtime-core.cjs.js` (`patchProps`) y
   `frontend/node_modules/@vue/runtime-dom/dist/runtime-dom.cjs.js` (`patchDOMProp`).
2. Se localizaron **todos** los inputs de los cuatro modales atados a un valor
   constante (`:value="editingEntry?.… ?? …"`), que son los candidatos al borrado.
3. Se corrigió con estado propio y `v-model`, y se **verificó que las pruebas nuevas
   fallan con el código anterior** y pasan con el arreglo.
4. Se validó en el staging de `fasa_189` (Docker/Coolify) con verificación HTTP real y
   comprobación **en el navegador** de que el defecto ya no se reproduce.
5. Se publicó a producción con `scripts/deploy-assets-quirurgico.py` (bundles + manifest,
   sin migraciones y sin tocar PHP).

## 3. Causa raíz

Vue repinta el `value` del input en cada render cuando el valor que viene por props
difiere del que está en el DOM:

```js
// runtime-core: patchProps
if ("value" in newProps) { hostPatchProp(el, "value", oldProps.value, newProps.value, namespace) }

// runtime-dom: patchDOMProp
const oldValue = el.value            // lo que el operador escribió
const newValue = value == null ? "" : String(value)   // el valor constante del :value
if (oldValue !== newValue || !("_value" in el)) { el.value = newValue }
```

Los campos con valor propio estaban atados a una **constante** (el dato del
movimiento en edición, o un valor por defecto):

| Modal | Campos atados a constante |
|---|---|
| Combustible | `litros`, `destino`, `kilometraje`, `estacion`, `tramo_id`, `comprobante`, `observaciones`, `fecha` |
| Gasto | `cantidad`, `fecha`, `medio_pago_id`, `tramo_id`, `pagado_por`, `comprobante`, `observaciones` |
| Haber | `empleado_id`, `fecha`, `cantidad`, `concepto`, `observaciones` |
| Caja | `tipo`, `fecha`, `observaciones` |

Al escribir en el **importe** (o en la moneda, que también tienen estado) se dispara un
re-render, y en ese render Vue reescribe **todos** los campos atados a constante con su
valor original: los litros volvían a `''` y el importe «se llevaba» lo tipeado. Lo
mismo pasaba con los `<select>`: el destino, el medio de pago o el tipo de movimiento
volvían al valor por defecto.

`importe`, `moneda` y `cotizacion` **no** se rompían: ya tenían estado propio
(`entryMoney`) con `@input`/`@change`, y el valor del DOM coincidía con el del estado.

El mismo mecanismo rompía el cálculo por concepto: `applyConceptToForm` escribía el
importe calculado **en el DOM**, y al siguiente render el estado viejo lo pisaba
(`entryMoney.amount` seguía vacío).

**No es un problema de modelo de datos**: por eso el cambio no toca dominio,
aplicación, esquema ni migraciones.

## 4. Qué cambió

Todo en `frontend/src/pages/operations/TripOperationsDetailPage.vue`:

1. **Borrador reactivo `entryDraft`**: un estado por campo del modal
   (`litros`, `kilometraje`, `estacion`, `tramoId`, `comprobante`, `cantidad`,
   `medioPagoId`, `pagadoPor`, `empleadoId`, `concepto`, `tipo`, `observaciones`,
   `fechaHora`, `fechaDia`, `destino`).
2. **`fillEntryDraft(type, entry)`**: carga el borrador al abrir el modal, con el
   movimiento en edición o con los valores por defecto (cantidad 1, destino `TRACTOR`,
   tipo `ANTICIPO`, pagado por `CAJA`, fecha y hora actual).
3. **`v-model` en los cuatro formularios**: el valor del DOM y el del estado quedan
   siempre iguales, así que Vue no repinta nada y lo tipeado no se pierde.
4. **`applyConceptToForm(kind, conceptId)`**: deja de manipular el DOM. Calcula el
   importe sobre el estado (`cantidad × importe unitario`), deja el concepto libre en
   blanco y actualiza la moneda con la del concepto. El importe que el concepto no
   permite editar pasa a ser `:readonly` en vez de `readOnly` por DOM.

De paso se corrige una inconsistencia que tenía el mismo origen: antes, al elegir un
concepto en otra moneda, el `<select>` de moneda **mostraba** esa moneda pero el estado
seguía en `ARS`, así que la cotización que se enviaba no correspondía con la moneda
elegida. Ahora estado y pantalla coinciden.

## 5. Respuesta para Carlos

Es **solo de visualización**: el formulario se envía al servidor con los valores que
están en pantalla en el momento de guardar, así que **nada se guardaba mal**. Lo que se
perdía era el dato recién tipeado, antes de llegar al botón Guardar: si el operador
cargaba los litros, escribía el importe y recién ahí miraba la pantalla, ya no los
tenía delante.

## 6. Pruebas

Tres pruebas de regresión nuevas en `frontend/tests/operations/TripOperationsDetailPage.test.js`
(modal de combustible, de gasto y de caja). Comprobado que **fallan con el código
anterior**:

| Prueba | Fallo con el código anterior |
|---|---|
| «no borra lo que ya cargué en otro campo del modal de combustible» | `expected '' to be '320.5'` (los litros borrados) |
| «no borra lo que ya cargué en otro campo del modal de gasto» | `expected '1' to be '2'` (la cantidad pisada) |
| «no borra lo que ya cargué en otro campo del modal de caja» | `expected 'ANTICIPO' to be 'RETIRO'` (el tipo reiniciado) |

Resto de la evidencia:

| Corrida | Resultado |
|---|---|
| `npm run test` (suite frontend) | **837 pruebas**, 123 archivos, sin fallos |
| `php -d extension=sqlite3 vendor/bin/phpunit --no-coverage` | 2624 pruebas, 52 omitidas, **1 error preexistente y ajeno** (`ArchivoRespaldoBucketsTest::testRechazaUnEnlaceSimbolicoQueSaleDeWritable`: `symlink(): Permission denied` en Windows; no se tocó PHP) |
| `npm run build` | `ENCODING_QA=OK` (source y build), build determinista |
| `npm run verify:build-sync` | `BUILD_SYNC=OK` (los bundles de `assets/dashboard` van en el mismo commit) |
| CI del PR (`pull_request`, run `46515969843`) | **verde** |

## 7. Entrega

- Rama: `fix/viajes-modal-campos-no-se-borran` (base `c736aa42`, `origin/main`).
- Commit: `832b422d` — `fix(viajes): los campos del modal de movimiento no se borran entre sí`.
- PR: <https://github.com/oscarvogel/mantenimiento/pull/613> → **mergeado** a `main` el
  30/11/2026 21:45 UTC (18:45 ART), commit `c8c57d91`.
- Bundles versionados (`assets/dashboard`): manifest, `main` y los tres `profile`, en el
  mismo commit que el source.

## 8. Deploy a staging (`fasa_189` / Coolify)

Procedimiento de `docs/BITACORA_2026-10-24_DEPLOY_STAGING_RAMA_AUTOTRAC.md`: PAT
temporal de Sanctum **dentro** del contenedor `coolify` (`abilities: ["root"]`,
`team_id: 0`, con expiración a 2 horas), `PATCH` de `git_branch`/`git_commit_sha` y
`POST /start` con `force` e `instant_deploy`.

```text
rama      : fix/viajes-modal-campos-no-se-borran @ 832b422d681634d416dee94679788830287a412b
contenedor: bdqictyu4q5xkfuh6aoh7sr8-20261130T212532
imagen    : bdqictyu4q5xkfuh6aoh7sr8:832b422d681634d416dee94679788830287a412b
salud     : healthy
```

Gates HTTP: `/login` **200**; `/.env`, `/app`, `/vendor`, `/writable` **403**.

**Verificación en el navegador (escritorio 1280×900).** En staging todos los viajes
están `FINALIZADO` y con el viaje cerrado no se habilitan los botones de carga, así que
el viaje #3 (empresa 7) se pasó a `EN_CURSO` **solo en la base de staging**, se abrió
el modal «Cargar combustible» y se escribieron, en este orden: `litros` 480,5 →
`importe` 150000 → `kilometraje` 145000 → `estacion` YPF → `comprobante` A-1 →
`destino` «Cámara fría». Resultado en pantalla:

```text
Litros 480,5 · Importe 150000 · Destino Cámara fría · Odómetro 145000
Estación YPF · Comprobante A-1 · Equivalente: $ 150.000,00
```

Los seis valores conviven: **el defecto no se reproduce**. Después se restauró el
estado original (`FINALIZADO`): los 5 viajes de staging quedaron como estaban.

Al mergear, staging se reapuntó a `main` (`git_branch=main`,
`git_commit_sha=c8c57d91224bf82c2fadf113812f1417469ec581`) y se redesplegó, para que
staging no dependa de la rama del PR.

## 9. Publicación en producción (Ferozo)

**Autorización:** Oscar, 30/11/2026 («ok podes subir esto a produccion a ferozo»).

Publicación **solo de assets**: sin migraciones y sin cambios de PHP.

```powershell
py -3 scripts\deploy-assets-quirurgico.py --yes      # desde main @ c8c57d91
```

Control previo por FTPS (el script baja el manifest que sirve producción HOY, no usa
copias locales viejas) y plan:

```text
Bundles en manifest nuevo : 22
A subir (nuevos)          : 4   + main-BeUfk6zN.js + profile-BDwJOseo.js
                               + profile-CMb758St.js + profile-CdAAnqqx.js
Huerfanos a borrar al final: 4  - main-MjbQb9dk.js + profile-CZ3uoody.js
                               + profile-CbuEkXlE.js + profile-CwOsf-_v.js
```

Ejecución: los 4 bundles nuevos subidos, el **manifest al final** y verificado idéntico
al local (SHA-256 `DC36C9DCB79D45A4…`), los **22 bundles respondieron 200** y, solo
después de esa verificación, los 4 huérfanos respaldados y borrados. Respaldo local en
`.deploy/assets-20261130-185226-c8c57d91/`.

Gates HTTP en producción (`https://vogelconsultoria.com.ar/mantenimiento/`):

| Chequeo | Resultado |
|---|---|
| `/login` · `/` · `/inicio` | **200** |
| `/.env` · `/.env.example` · `/app` · `/vendor` · `/writable` | **403** en los cinco |
| `/favicon.ico` | **200** |
| `/migrate.php` | **404** (el runner no quedó en el servidor) |
| `assets/dashboard/.vite/manifest.json` | SHA-256 idéntico al local |
| Bundle `main-BeUfk6zN.js` (1.212.931 B) | HTTP 200 y **byte a byte el commiteado** (SHA-256 `55B796C43F58C338…`) |

En el bundle publicado el campo de litros ya no está atado a una constante:

```js
e("input",{"onUpdate:modelValue":J[5]||(J[5]=F=>L.litros=F),type:"number",min:"0.01",…
```

## 10. Notas y deuda que quedan anotadas

- **Staging y producción no sirven el mismo byte.** El build del contenedor
  (`node:22-alpine`) reparte los chunks de otra forma que el build del CI, así que
  staging sirve `main-BddrACdJ.js` y producción `main-BeUfk6zN.js` para el mismo
  source. **Es previo a este cambio** (ya pasaba con `main` en `c736aa42`, sin estos
  cambios) y no lo introduce este trabajo: el código fuente es el mismo. Queda
  anotado para cuando se quiera unificar.
- **`EmployeeFormModal.vue` tiene el mismo patrón** (inputs atados a constantes del
  empleado). Hoy **no** se reproduce: ese modal no tiene estado reactivo atado a los
  inputs, así que escribir no dispara un re-render. Es un riesgo latente, no un
  defecto activo.
- La pantalla tiene tres bloques de números que se pisan («Resumen económico»,
  «Resumen de costos» y «Cargas del viaje»). Fusionarlos en dos franjas («recorrido» /
  «chofer») es una segunda etapa que requiere acuerdo.

## 11. Estado final

```text
main              : c8c57d91 (PR #613 mergeado)
producción        : bundles de c8c57d91 publicados; manifest verificado; 22 bundles 200
staging           : main @ c8c57d91 (se reapuntó después del merge)
base de staging   : viajes 1..5 en FINALIZADO, como estaban
PAT de Coolify    : PAT temporal borrado (fila de personal_access_tokens + archivo)
```
