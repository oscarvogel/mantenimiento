# Bitácora 2026-12-22 — Deploy a producción del PR #699 (facturación: detalle enriquecido y tipo de cambio)

## Merge

- PR [#699](https://github.com/oscarvogel/mantenimiento/pull/699) (`feat/facturacion-detalle-enriquecido` →
  `main`), commit de la feature `6ed6745f`, **merge commit `581924b2`**. CI `Issue 15 check / test` en
  verde (`18:10:03` a `18:13:43` UTC: sintaxis PHP, PHPUnit, Vitest, `verify:build-sync`, self-tests de
  assets y deploy). Rama remota borrada tras el merge.
- Suites locales en el worktree antes del PR: PHPUnit **3657 tests / 15445 assertions / 53 skipped**;
  Vitest **147 archivos / 1067 tests**; `verify:build-sync` = `BUILD_SYNC=OK`; migración verificada
  contra MariaDB 11.8.6 real (5 tests, 18 assertions). Detalle en
  `docs/BITACORA_2026-12-22_FACTURACION_DETALLE_ENRIQUECIDO.md`.

## Plan y ejecución del deploy (Ferozo, FTPS)

Ejecutado desde el checkout principal (`main` limpio: los `TAREA*.md` y las bitácoras untracked se
apartaron a `.deploy/untracked-archivo-20261222` y se restauraron al terminar) con:

```
python scripts\deploy-ferozo.py --yes ^
  --credentials .ferozo-credentials ^
  --env-file .deploy\env-prod-tmp-20261222 ^
  --state-file .deploy\production.json
```

El `.env` de producción se descargó por FTPS solo para el deploy (token de migración de 64
caracteres), se truncó y se envió a la papelera al terminar.

- **Plan** `FROM 507f413c TO 581924b2`: 1 migración
  (`2026-12-22-100000_AddTextoEnriquecidoToComprobantesVenta`), 44 archivos de runtime subidos,
  25 archivos del build del dashboard publicados. `PREFLIGHT_MIGRATE_TOKEN=OK`,
  `PREFLIGHT_CREDENTIALS=OK`.
- **Ejecución:** PHPUnit por WSL, Vitest y build del frontend en verde; `UPLOAD=OK`;
  `MIGRATION_STATUS_HTTP=200`; **`MIGRATIONS=OK`** (migración aplicada en producción).
- **Incidente conocido al cierre:** igual que el 21/12, tras migrar el script abortó con
  `ERROR: migrate.php sigue accesible (HTTP 401)` porque `remove_remote_file()` resuelve
  `paths.mantenimiento_dir` absoluto en una cuenta FTPS enraizada en la app. No llegó a correr sus
  smoke tests ni a guardar el estado. Se borró `/migrate.php` por FTPS (`DELETE` 250 OK) y se
  guardó el estado a mano: `.deploy/production.json` = `581924b2...`, `status=ok`,
  `deployed_at=2026-12-22T18:29:03Z`.
- **Bug del tooling pendiente** (no corregido en este deploy): `scripts/deploy-ferozo.py` debe usar
  la ruta relativa a la raíz FTP (`/migrate.php`) o un `paths.mantenimiento_dir` vacío en esta
  cuenta; requiere tarea/PR con prueba.

## Verificación de producción

Evidencia obtenida con pausas (script `.deploy/verify-699-20261222.py`):

| Check | Resultado |
| --- | --- |
| `GET /mantenimiento/login` | 200 (`Ingreso - Mantenimiento`) |
| `GET /mantenimiento/favicon.ico` | 200 |
| `GET /mantenimiento/assets/dashboard/.vite/manifest.json` | 200, SHA-256 igual al local |
| `main.js` del manifest (`assets/main-CxucMdI9.js`) | 200, SHA-256 igual al local (1.505.333 bytes) |
| `GET /mantenimiento/mantenimiento/facturacion` | 302 al login |
| `GET /mantenimiento/mantenimiento/facturacion/emitir` | 302 al login |
| `GET /mantenimiento/.env` | 403 |
| `GET /mantenimiento/app/` | 403 |

- Las rutas del grupo `mantenimiento` van con doble prefijo (`/mantenimiento/mantenimiento/facturacion`);
  `/mantenimiento/facturacion` a secas da 404, comportamiento conocido (§ prefijo de rutas, bitácora
  del 20/12).
- `migrate.php` se eliminó por FTPS (`DELETE /migrate.php` respondió OK). **Pendiente de re-chequeo
  HTTP:** `vendor/`, `writable/` y `migrate.php` devolvieron la página intersticial anti-bot del
  hosting (`Un momento…`, HTTP 200) tras la ráfaga de pedidos del deploy, así que su código real
  (esperado 403/403/404) no se pudo volver a leer en el momento del cierre. En el deploy anterior
  (21/12) esos tres caminos respondían 403/403/404 y `.htaccess` no cambió en este deploy. Se
  reintenta más tarde con pausa larga.
- Sin verificación visual autenticada (requiere credenciales reales): editor de texto enriquecido,
  PDF multipágina y ficha en móvil quedan para revisión de Oscar.
