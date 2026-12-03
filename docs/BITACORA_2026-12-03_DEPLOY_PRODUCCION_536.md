# Bitácora — Deploy quirúrgico a producción de recibos multimoneda (#536)

**Fecha:** 03/12/2026
**Issue:** [#536](https://github.com/oscarvogel/mantenimiento/issues/536)
**PR:** [#619](https://github.com/oscarvogel/mantenimiento/pull/619) (merge `2eb6fc5e`) · **Corrección de bundles:** [#621](https://github.com/oscarvogel/mantenimiento/pull/621) (merge `25931db3`)
**Producción:** Ferozo / FTPS, sin SSH ni CLI · **Destino:** `main @ 25931db3`

---

## 1. Punto de partida

Producción estaba en `5f2f4f26` (deuda prevista #589, 02/12/2026). `origin/main`
avanzó con el merge de #619 (recibos multimoneda #536) y un commit de docs.

**Hallazgo antes de desplegar:** `main` tenía `BUILD_SYNC=FAIL`. El commit
`42e96d7b` cambió `frontend/src/pages/operations/CustomerReceiptsPage.vue`
(arreglo móvil de la fila «Desde / Hasta» y aviso al confirmar) **sin regenerar**
`assets/dashboard`. El bundle versionado no tenía `flex-wrap` ni `basis-40`; el
build real sí. Desplegar así habría publicado el front viejo.

Se corrigió en el PR #621: `npm run build` desde `main @ c229d65e`, solo
`assets/dashboard`, con `npm run verify:build-sync` = `BUILD_SYNC=OK`.

## 2. Control previo de drift

Dry-run de `scripts/deploy-assets-quirurgico.py` desde un worktree limpio de
`main @ 25931db3`, con los 54 archivos de `app/` del diff `5f2f4f26..main`:

```text
Archivos puntuales a subir : 54
Bundles en manifest nuevo  : 22
A subir (nuevos)           : 5
Huérfanos a borrar         : 5
Avisos de drift            : 0
```

Los 17 archivos existentes coincidían con versiones recientes del repo; los 37
nuevos y la migración no existían en producción.

## 3. Pasada 1 — esquema (con el código viejo corriendo)

Se subió la migración `2026-12-02-190000_CreateCustomerReceipts.php` y el portón
`migrate.php`, y se consultó el estado con `X-Migrate-Token`.

- Aplicadas en producción: **154**. En el repo: 153.
- Única pendiente: **`2026-12-02-190000`**.
- Las dos aplicadas que no están en el repo (`2026-08-06-110008`,
  `2026-08-14-110050`) son marcadores históricos conocidos.

Se aplicó: `OK: migraciones aplicadas.` (2026-12-03T10:57:10Z), portón borrado y
**404**. `/login` siguió respondiendo **200**.

La migración es aditiva: 6 tablas (`cliente_recibos`, `cliente_recibo_medios`,
`cliente_cheques`, `cliente_recibo_imputaciones`, `cliente_recibo_adjuntos`,
`cliente_recibos_numeracion`) y 6 permisos `clientes.recibos.*`.

## 4. Pasada 2 — código y assets

`scripts/deploy-assets-quirurgico.py --yes --archivos <54 archivos de app/>`
desde el worktree limpio de `main @ 25931db3`, con finales de línea del repo.

```text
PHP subidos y verificados : 53 (la migración ya estaba de la pasada 1)
Bundles nuevos            : main-CauzB8-S.css, main-kN67m1Qk.js,
                            profile-DFEtngJb.js, profile-D_alZYOF.js,
                            profile-DzUJ0YnP.js
Manifest                  : remoto = local
Huérfanos borrados        : main-3aP69XcX.css, main-D5PMXCIa.js,
                            profile-BzBPJVFL.js, profile-CLjAh69r.js,
                            profile-DndKmRY8.js (respaldados)
Respaldo local            : .deploy/assets-20261203-080013-25931db3/
```

## 5. Verificación posterior

| Chequeo | Resultado |
|---|---|
| Archivos de `app/`, manifest y 22 bundles por FTPS | **77/77 byte a byte** |
| `/login` · `/favicon.ico` | **200** |
| `/` · `/inicio` · `/clientes/recibos` · `/clientes/cuenta-corriente` · `/viajes/operativos` | **302** al login |
| `/.env` · `/.env.example` · `/app` · `/vendor` · `/writable` | **403** |
| `/migrate.php` | **404** |
| Bundle servido `main-kN67m1Qk.js` | contiene «Nuevo recibo», «Recibos de cobranza», «Confirmar y numerar» y `flex flex-wrap items-center gap-2 lg:col-span-6` |
| Bundle viejo `main-D5PMXCIa.js` | **404** |
| Historial de migraciones | `2026-12-02-190000` presente |

No se creó ningún recibo ni se modificó ningún saldo: el circuito queda
disponible para el primer uso real.

## 6. Rollback

1. **Código:** subir el manifest de
   `.deploy/assets-20261203-080013-25931db3/manifest.json`, los bundles de
   `huerfanos/` a `/assets/dashboard/assets/` y los 17 archivos de `archivos/` a
   su ruta. Los 37 archivos nuevos y la migración pueden quedar: el código
   anterior no los usa.
2. **Esquema:** el `down()` se niega si ya hay recibos. Con el código anterior
   las tablas nuevas no se leen, así que pueden quedar.

## 7. Staging: intento fallido y reapunte a `main` (03/12/2026)

El primer intento de deploy de staging falló a las 11:14:

```text
fatal: Remote branch staging not found in upstream origin
Deployment failed: Command execution failed (exit code 128)
```

La aplicación `mantenimiento-staging` (`bdqictyu4q5xkfuh6aoh7sr8`) había quedado
con `git_branch=staging`, una rama que no existe en el repo (solo hay
`staging/...`). El pendiente de la bitácora era justamente reapuntarla a `main`.

Corrección por la API de Coolify, con un PAT temporal creado dentro de
`coolify-db` y borrado al terminar (el token nunca salió del host):

```text
PATCH git_branch=main, git_commit_sha=HEAD   -> 200
deployment_uuid                              -> u05irkx9emzxhwnusiploars
estado                                       -> finished (11:47:05)
contenedor                                   -> bdqictyu4q5xkfuh6aoh7sr8-20261203T113217
salud                                        -> healthy
```

**Nota operativa:** en `fasa_189` la API de Coolify escucha en el puerto **8000**
del host (el 8080 del contenedor). El `127.0.0.1:8080` de bitácoras anteriores no
responde desde el host.

Verificación de staging:

| Chequeo | Resultado |
|---|---|
| `/login` | **200** |
| `/.env` · `/app` · `/vendor` · `/writable` | **403** |
| `/clientes/recibos` · `/clientes/cuenta-corriente` | **302** al login |
| Bundle servido `main-B4dnrhlm.js` | contiene «Nuevo recibo», «Confirmar y numerar», «Recibos de cobranza» y `flex flex-wrap items-center gap-2 lg:col-span-6` |
| `php spark migrate:status` | **0 pendientes** (última `2026-12-02-190000`, batch 73) |

## 8. Pendiente

- **Verificación visual con sesión** (escritorio y móvil): no se inició sesión
  en producción ni en staging.
- Observaciones ajenas a #536, para un arreglo aparte: el concepto del
  movimiento del libro se guarda como «Cobro ARS 400000.00» y un documento
  anulado sigue mostrando «Pendiente de cobro» (ver bitácora de #536, §6 ter).
