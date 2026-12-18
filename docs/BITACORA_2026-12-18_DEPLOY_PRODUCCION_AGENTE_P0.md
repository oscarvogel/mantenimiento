# Bitácora — Deploy a producción del agente P0 (#670: confirmaciones auditadas)

**Fecha:** 18/12/2026
**PR:** [#670](https://github.com/oscarvogel/mantenimiento/pull/670) (merge `fa4916c2`) + fix de assets `0520d571`
**Producción:** Ferozo / FTPS, sin SSH ni CLI · **Destino:** `main @ 0520d571` (antes: `0244d6da`)
**Staging:** `fasa_189` / Docker / Coolify, stack `mantenimiento-staging` (`bdqictyu4q5xkfuh6aoh7sr8`)

---

## 1. Validación en staging (previa)

- Deploy de `main@0520d571` vía API de Coolify (PAT temporal creado dentro del
  contenedor `coolify`, revocado al terminar): contenedor
  `bdqictyu4q5xkfuh6aoh7sr8-20261218T201724`, healthy.
- Respaldo previo de la base de staging:
  `/home/fasa/backups/mantenimiento/pre-agente-p0-20261218-171701.sql.gz`
  (8,9 MB, gzip verificado, SHA-256 `625dabfe…`).
- `php spark migrate` sobre el esquema existente: aplicadas
  `2026-12-17-120000_CreateChatbotConfirmations` y
  `2026-12-17-235500_CreateChatbotRequestLimits` (batch 80). Rollback del batch
  y re-aplicación de prueba: OK.
- Migraciones desde cero en MariaDB 11 efímero: 173 migraciones, tablas
  `chatbot_confirmaciones`/`chatbot_limites` creadas, 3 FKs.
- Smoke HTTP con usuario demo: login 200/303, `/inicio` 200, crear conversación
  200, mensaje con `toolCalls` del cliente → **422**, confirmar id inexistente →
  **404**, filas en `chatbot_limites` (limiter funcionando contra MariaDB real).

## 2. Backup productivo (Ferozo)

Helper PHP efímero (`backup.php`, token `X-Migrate-Token`, borrado y verificado 404):

- `dist/ferozo-backup-agente-p0-20261218.sql` — 104.425.833 bytes, 153 tablas,
  SHA-256 `c68e0760702203931e9c51243a956fe321bd2fda56ef24ddb03831869225d765`.
- Los intentos de dump completo en una sola petición se cortaron a los ~60 s de
  Ferozo; se descargó por chunks de tablas. **Salteados los datos de
  `telematia_buckets`** (61.608 filas; su `SELECT` fila a fila devuelve 500 en
  el hosting): quedó su estructura (`SKIPPED_LARGE_DATA` en el dump). Este
  deploy no toca esa tabla.

## 3. Pasada 1 — esquema (con el código viejo corriendo)

Se subieron las dos migraciones nuevas y el portón `migrate.php`:

- Estado previo: última aplicada `2026-12-14-100000`; únicas pendientes las dos
  del P0.
- Aplicación: `OK: migraciones aplicadas` (2026-12-18T21:02:03Z). Portón borrado
  (404) y `/login` 200.

## 4. Pasada 2 — código y assets

`scripts/deploy-assets-quirurgico.py` desde un clon limpio de `main@0520d571`,
con los 17 archivos PHP del diff `0244d6da..0520d571` (9 nuevos, 8 modificados):

- **Incidente:** el STOR de FTPS sobre un archivo existente cuyo contenido nuevo
  es más corto no trunca en este hosting: `SendMessageCommand.php` quedó con la
  cola del archivo viejo y el script abortó al verificar (antes del manifest,
  sin tocar bundles). Se reparó con delete + upload + hash verificado, y se
  aplicó el mismo delete+upload verificado a los 7 archivos modificados
  restantes antes de reintentar. Respaldos completos en
  `.deploy/assets-20261218-180401-0520d571/` y `-180504-` (workspace local).
- Bundles: 9 nuevos subidos, manifest último (`remoto = local`), 22 bundles con
  HTTP 200, 9 huérfanos respaldados y borrados.

## 5. Verificación posterior

| Chequeo | Resultado |
|---|---|
| `/login` · `/favicon.ico` | **200** |
| `/.env` · `/.env.example` · `/app` · `/vendor` · `/writable` | **403** |
| `/migrate.php` · `/backup.php` | **404** (helpers borrados) |
| `/inicio` · `/viajes/operativos` sin sesión | **302** al login |
| `/mantenimiento/mantenimiento/chatbot/historial` sin sesión | **302** (ruta doble prefijo vigente, invariante Ferozo) |
| Bundle viejo `chatbot-uMQickG_.js` | **404** |
| Bundle nuevo `chatbot-DrAHS11d.js` | **200** |
| Archivos PHP publicados | hash remoto = local (verificado al subir) |
| Log del día en producción | solo errores Wialon de la madrugada, previos al deploy |

El registro de capacidades confirmables sigue vacío en producción: ninguna
escritura queda habilitada por este deploy.

## 6. Rollback

1. **Código/assets:** manifest y huérfanos respaldados en
   `.deploy/assets-20261218-180504-0520d571/`; archivos PHP previos en
   `.deploy/assets-20261218-180401-0520d571/archivos/`. **Ojo:** al re-subir
   archivos con contenido más corto, borrar primero el remoto (bug de truncado
   del STOR descripto en §4).
2. **Esquema:** `down()` de confirmaciones se niega si hay filas; el código
   anterior no lee las tablas nuevas, pueden quedar. Datos pre-deploy
   completos en el backup de §2 (salvo `telematia_buckets`, no tocada).

## 7. Pendientes

- Prueba de concurrencia con dos conexiones MariaDB
  (`ConfirmationStoreTest::testMariaDbOverlappingConfirmationsExecuteOnce`, el
  caso omitido en CI): la imagen de staging es `--no-dev` y no corre PHPUnit.
  En producción no es alcanzable hoy porque no hay capacidades confirmables.
- Verificación visual con sesión real en producción (no se inició sesión con
  credenciales productivas): escritorio/móvil del widget nuevo.
- #671 (fase 2) y #672 (fase 3) siguen Draft; #672 quedó en conflicto tras el
  merge de #670 y ambas necesitan rebase + rebuild de assets.
